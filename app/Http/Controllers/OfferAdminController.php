<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ReceiveOfferWebhookAction;
use App\Actions\RetryOfferFailedTasksAction;
use App\Enums\City;
use App\Enums\Deal;
use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Services\OfferHealthStatusResolver;
use App\Services\OfferSnapshots;
use App\Services\Posting\ChannelResultPresenter;
use App\Services\PublicationTaskErrorPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;

class OfferAdminController extends Controller
{
    /**
     * @var array<string, string>
     */
    private const SORTABLE = [
        'health' => 'offers.skip_reason',
        'code' => 'offers.code',
        'agent' => 'agents.name',
        'scenario' => 'publications.scenario',
        'id' => 'offers.id',
        'offer_id' => 'offers.offer_id',
        'status' => 'current_status',
        'price' => 'offers.price',
        'area' => 'offers.area',
        'kitchen_area' => 'offers.kitchen_area',
        'living_area' => 'offers.living_area',
        'city' => 'offers.city',
        'address' => 'offers.location',
        'deal' => 'offers.deal',
        'category' => 'offers.category',
        'rooms' => 'offers.rooms',
        'rooms_offered' => 'offers.rooms_offered',
        'floor' => 'offers.floor',
        'floors_total' => 'offers.floors_total',
        'commission' => 'offers.commission',
        'deposit' => 'offers.deposit',
        'created_at' => 'offers.created_at',
    ];

    public function index(Request $request, OfferHealthStatusResolver $healthResolver, ChannelResultPresenter $channels): View
    {
        $sort = (string) $request->input('sort', 'created_at');
        $dir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        if (! array_key_exists($sort, self::SORTABLE)) {
            $sort = 'created_at';
            $dir = 'desc';
        }

        // Без параметра status — по умолчанию «актив»; пустой status (Все) — без фильтра.
        $statusFilter = $request->has('status')
            ? $request->input('status')
            : (string) OfferStatus::ACTIVE->value;
        $hideDuplicates = $request->boolean('hide_duplicates', true);

        $query = OfferSnapshots::forList()
            ->leftJoin('agents', 'agents.id', '=', 'offers.agent_id')
            ->leftJoin('publications', fn ($join) => $join->on('publications.offer_id', '=', 'offers.id')->where('publications.channel', 'vk'))
            ->with(['agent', 'publication.tasks', 'publications.tasks']);

        if ($hideDuplicates) {
            $query->where(fn ($query) => $query
                ->whereNull('offers.skip_reason')
                ->orWhere('offers.skip_reason', '!=', ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE));
        }

        if ($request->filled('agent_id')) {
            $query->where('offers.agent_id', (int) $request->input('agent_id'));
        }

        if ($request->filled('city')) {
            $query->where('offers.city', (int) $request->input('city'));
        }

        if ($request->filled('deal')) {
            $query->where('offers.deal', (int) $request->input('deal'));
        }

        if ($statusFilter === OfferHealthStatusResolver::STATUS_DRAFT) {
            $query->where('offers.is_draft', true);
        } elseif ($statusFilter !== null && $statusFilter !== '') {
            $query->whereRaw('COALESCE(current_offer.status, offers.status) = ?', [(int) $statusFilter]);
        }

        if ($request->filled('code')) {
            $query->where('offers.code', 'like', '%'.$request->string('code')->toString().'%');
        }

        $query->orderBy(self::SORTABLE[$sort], $dir);
        if ($sort !== 'id') {
            $query->orderByDesc('offers.id');
        }

        $offers = $query->paginate(50)->withQueryString();

        $rows = $offers->getCollection()->map(function (Offer $offer) use ($healthResolver, $channels): array {
            $health = $healthResolver->resolve($offer, (bool) $offer->has_newer_offer);

            return [
                'offer' => $offer,
                'health' => $health,
                'currentStatus' => $offer->current_status === null ? null : OfferStatus::tryFrom((int) $offer->current_status),
                'channels' => $channels->present($offer),
                'scenario' => $offer->publication?->scenario?->label() ?? '',
            ];
        });

        $offers->setCollection($rows);

        $filters = [
            'agent_id' => $request->input('agent_id'),
            'city' => $request->input('city'),
            'deal' => $request->input('deal'),
            'status' => $statusFilter,
            'code' => $request->input('code'),
            'hide_duplicates' => $hideDuplicates,
        ];

        return view('offers-list', [
            'offers' => $offers,
            'agents' => Agent::query()->orderBy('name')->get(['id', 'name', 'phone']),
            'cities' => City::cases(),
            'deals' => Deal::cases(),
            'statuses' => OfferStatus::cases(),
            'filters' => $filters,
            'sort' => $sort,
            'dir' => $dir,
            'sortUrl' => function (string $column) use ($filters, $sort, $dir): string {
                $nextDir = ($sort === $column && $dir === 'asc') ? 'desc' : 'asc';
                if ($sort !== $column) {
                    $nextDir = 'asc';
                }

                return '/offers?'.http_build_query(array_filter([
                    ...$filters,
                    'status' => $filters['status'] ?? '',
                    'sort' => $column,
                    'dir' => $nextDir,
                ], fn ($value, $key) => $key === 'status' || ($value !== null && $value !== ''), ARRAY_FILTER_USE_BOTH));
            },
        ]);
    }

    public function tasks(
        Offer $offer,
        PublicationTaskErrorPresenter $errorPresenter,
        ChannelResultPresenter $channels,
        OfferHealthStatusResolver $healthResolver,
    ): JsonResponse {
        $offer->load(['publication.tasks', 'publications.tasks']);

        $result = ['tasks' => $this->serializeTasks($offer, $errorPresenter, $channels->present($offer))];

        if ($offer->is_draft) {
            $health = $healthResolver->resolve($offer, OfferSnapshots::hasNewer($offer));
            $result['empty_message'] = 'Черновик. '.$health['tooltip'];
        }

        return response()->json($result);
    }

    public function status(
        Offer $offer,
        OfferHealthStatusResolver $healthResolver,
        ChannelResultPresenter $channels,
        PublicationTaskErrorPresenter $errorPresenter,
    ): JsonResponse {
        $offer->load(['publication.tasks', 'publications.tasks']);
        $health = $healthResolver->resolve($offer, $offer->is_draft && OfferSnapshots::hasNewer($offer));

        $channelResults = $channels->present($offer);

        return response()->json([
            'status' => $health['status'],
            'tooltip' => $health['tooltip'],
            'channels' => $channelResults,
            'can_retry' => $health['can_retry'],
            'tasks' => $this->serializeTasks($offer, $errorPresenter, $channelResults),
        ]);
    }

    public function retry(
        Offer $offer,
        RetryOfferFailedTasksAction $action,
        ChannelResultPresenter $channels,
        PublicationTaskErrorPresenter $errorPresenter,
    ): JsonResponse {
        try {
            $result = $action->execute($offer);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $offer->refresh()->load(['publication.tasks', 'publications.tasks']);
        $channelResults = $channels->present($offer);

        return response()->json([
            'success' => true,
            'status' => $result['status'],
            'tooltip' => $result['tooltip'],
            'can_retry' => $result['can_retry'],
            'retried' => $result['retried'],
            'channels' => $channelResults,
            'tasks' => $this->serializeTasks($offer, $errorPresenter, $channelResults),
        ]);
    }

    /**
     * @return list<array{id: ?int, channel: string, title: string, status: string, status_label: string, tooltip: string, error: ?string, finished_at: string}>
     */
    private function serializeTasks(Offer $offer, PublicationTaskErrorPresenter $errorPresenter, array $channelResults): array
    {
        $dependencies = new PublicationTaskDependencyResolver;
        $index = $offer->publications->flatMap(fn ($publication) => $publication->tasks)->keyBy('id');
        $tasks = $index
            ->sortBy('id')
            ->values()
            ->map(function ($task) use ($errorPresenter, $dependencies, $index): array {
                $statusLabel = $task->status === PublicationTaskStatus::FAILED && PublicationTask::hasUnconfirmedResult($task->result)
                    ? 'Результат неизвестен' : $this->taskStatusLabel($task->status);
                $blocked = $task->status === PublicationTaskStatus::WAITING ? $dependencies->blocker($task, $index) : null;
                $tooltip = match ($task->status) {
                    PublicationTaskStatus::FAILED => $errorPresenter->present($task->error),
                    PublicationTaskStatus::SUCCESS => 'Успешно',
                    default => $statusLabel,
                };

                return [
                    'id' => $task->id,
                    'channel' => $task->publication->channel,
                    'title' => $task->type->label().($task->destination && $task->destination !== 'profile' ? ' — '.$task->destination : ''),
                    'status' => $task->status->value,
                    'status_label' => $statusLabel,
                    'tooltip' => $blocked ?? $tooltip,
                    'error' => $blocked ?? ($task->error === null ? null : $errorPresenter->present($task->error)),
                    'finished_at' => formatUiDate($task->updated_at ?? $task->created_at),
                ];
            })
            ->all();

        foreach ($offer->publications as $publication) {
            if ($publication->tasks->isNotEmpty()) {
                continue;
            }
            $result = collect($channelResults)->firstWhere('channel', $publication->channel);
            if ($result === null) {
                continue;
            }
            $failed = in_array($result['state'], ['failed', 'planning_failed'], true);
            $tasks[] = [
                'id' => null, 'channel' => $publication->channel,
                'title' => 'Подготовка публикации', 'status' => $result['state'],
                'status_label' => $result['status'], 'tooltip' => $result['reason'] ?? $result['status'],
                'error' => $failed ? $result['reason'] : null,
                'finished_at' => formatUiDate($publication->updated_at),
            ];
        }

        return $tasks;
    }

    private function taskStatusLabel(PublicationTaskStatus $status): string
    {
        return match ($status) {
            PublicationTaskStatus::WAITING => 'Ожидает',
            PublicationTaskStatus::PENDING => 'В очереди',
            PublicationTaskStatus::QUEUED => 'В очереди',
            PublicationTaskStatus::PROCESSING => 'Выполняется',
            PublicationTaskStatus::SUCCESS => 'Успешно',
            PublicationTaskStatus::FAILED => 'Ошибка',
            PublicationTaskStatus::SKIPPED => 'Не требовалось',
            PublicationTaskStatus::CANCELLED => 'Отменено',
        };
    }
}
