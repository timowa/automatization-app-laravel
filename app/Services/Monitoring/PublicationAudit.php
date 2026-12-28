<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Actions\ReceiveOfferWebhookAction;
use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus as Status;
use App\Enums\PublicationTaskType as Type;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Services\OfferSnapshots;
use App\Services\Posting\PostingTaskGate;
use Generator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class PublicationAudit
{
    public function __construct(private readonly PostingTaskGate $gate) {}

    /** @return Generator<int, array<string, mixed>> */
    public function rows(?Carbon $from, ?Carbon $until, ?int $agent, ?int $publicationId): Generator
    {
        $runs = Publication::query()->with(['tasks', 'offer.agent.vkUser', 'offer.agent.okAccount', 'offer.images'])
            ->when($from, fn ($query) => $query->where('created_at', '>=', $from))
            ->when($until, fn ($query) => $query->where('created_at', '<', $until))
            ->when($agent, fn ($query) => $query->whereRelation('offer', 'agent_id', $agent))
            ->when($publicationId, fn ($query) => $query->whereKey($publicationId));

        foreach ($runs->lazyById(100) as $run) {
            $offer = $run->offer;
            $latest = OfferSnapshots::accepted()->where('snapshot.code', $offer->code)
                ->latest('snapshot.id')->first(['snapshot.id', 'snapshot.agent_id', 'snapshot.status', 'snapshot.price', 'snapshot.deal']);
            $outdated = $latest && ($latest->agent_id !== $offer->agent_id || $latest->status !== $offer->status
                || $latest->price !== $offer->price || $latest->deal !== $offer->deal);
            $expected = $run->metadata['expected_actions'] ?? null;
            $missing = array_diff($expected ?? [], $run->tasks->pluck('action_key')->all());
            $counts = ['required' => count($missing), 'confirmed' => 0, 'skipped' => 0, 'cancelled' => 0];
            $issues = [];
            foreach ($missing as $key) {
                $issues[] = ['task_id' => null, 'type' => $key, 'reason' => 'missing_task'];
            }
            if ($run->state !== 'tasks' || ($run->tasks->isEmpty() && ! $missing)) {
                $issues[] = ['task_id' => null, 'type' => null, 'reason' => match ($run->state) {
                    'skipped' => 'skipped_plan',
                    'tasks' => 'empty_plan',
                    default => 'planning_incomplete',
                }];
            }

            $late = null;
            foreach ($run->tasks as $task) {
                if ($task->status === Status::SKIPPED || $task->status === Status::CANCELLED) {
                    $counts[$task->status->value]++;
                    continue;
                }
                $counts['required']++;
                if ($task->status === Status::SUCCESS && $this->confirmed($task, $offer)) {
                    $counts['confirmed']++;
                    continue;
                }
                $blocker = $this->failedAncestor($task);
                $reason = match (true) {
                    PublicationTask::hasUnconfirmedResult($task->result) => 'verify_remote',
                    $task->status === Status::SUCCESS => 'missing_receipt',
                    $task->type !== Type::VK_END_LOOP_STORY && $outdated => 'superseded',
                    in_array($task->type, [Type::VK_STORY, Type::VK_LOOP_STORY], true)
                        && OfferSnapshots::archivedSince($offer) => 'archived',
                    $blocker !== null => 'blocked',
                    $task->status === Status::WAITING => 'waiting',
                    $task->status !== Status::FAILED => 'in_progress',
                    $this->gate->reason($task) !== null => 'check_access_or_dependency',
                    $offer->images->isEmpty() && in_array($task->type, [
                        Type::VK_STORY, Type::VK_LOOP_STORY, Type::VK_CREATE_PRODUCT, Type::VK_UPLOAD_IMAGES, Type::OK_MOMENT,
                    ], true) => ($late ??= $this->lateImages($offer)) ? 'late_images' : 'no_images',
                    default => 'review_failure',
                };
                $issues[] = [
                    'task_id' => $task->id, 'type' => $task->type->value, 'status' => $task->status->value,
                    'reason' => $reason, 'blocked_by' => $blocker, 'age_seconds' => max(0, now()->timestamp - $task->created_at->timestamp),
                ];
            }

            yield [
                'publication_id' => $run->id, 'channel' => $run->channel, 'scenario' => $run->scenario?->value,
                'offer_id' => $offer->id, 'agent_id' => $offer->agent_id, 'latest_offer_id' => $latest?->id,
                'latest_agent_id' => $latest?->agent_id, 'latest_status' => OfferStatus::tryFrom((int) $latest?->status)?->label(),
                'outdated' => $outdated, 'late_images_offer_id' => $late ?: null, 'plan_recorded' => $expected !== null,
                'counts' => $counts, 'issues' => $issues,
            ];
        }
    }

    private function confirmed(PublicationTask $task, Offer $offer): bool
    {
        if (PublicationTask::hasUnconfirmedResult($task->result)) {
            return false;
        }
        return match ($task->type) {
            Type::VK_CHECK_VIDEOS, Type::OK_CHECK_VIDEOS => true,
            Type::VK_POST => DB::table('vk_posts')->where('task_id', $task->id)->where('offer_id', $offer->id)->where('post_id', '>', 0)->exists(),
            Type::VK_STORY, Type::VK_LOOP_STORY => isset($task->result['vk_creation']['story']),
            Type::VK_REPOST => ! empty($task->result['vk_reposts']),
            Type::VK_CREATE_PRODUCT => DB::table('vk_products')->where('task_id', $task->id)->where('product_id', '>', 0)->exists(),
            Type::VK_EDIT_PRODUCT, Type::VK_ARCHIVE_PRODUCT => ! empty($task->result['vk_products']),
            Type::VK_UPLOAD_IMAGES => $offer->images->isNotEmpty() && $offer->images->every(fn ($image) => $image->media_id > 0),
            Type::VK_END_LOOP_STORY => ! DB::table('vk_loop_stories as loop')->join('offers as o', 'o.id', '=', 'loop.offer_id')
                ->where('o.code', $offer->code)->where('o.id', '<=', $offer->id)->where('loop.is_active', true)->exists(),
            default => filled($task->external_id),
        };
    }

    private function failedAncestor(PublicationTask $task): ?int
    {
        $index = $task->publication->tasks->keyBy('id');
        $seen = [];
        while (($id = $task->dependent_task_id) !== null && ! isset($seen[$id])) {
            $seen[$id] = true;
            $task = $index->get($id);
            if (! $task || $task->status === Status::FAILED) {
                return $id;
            }
        }

        return null;
    }

    private function lateImages(Offer $offer): ?int
    {
        return DB::table('offers')->where('id', '>', $offer->id)
            ->where('skip_reason', ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE)
            ->where($offer->only(['code', 'offer_id', 'agent_id', 'status', 'price', 'stage', 'deal']))
            ->whereExists(fn ($q) => $q->from('offer_images')->whereColumn('offer_images.offer_id', 'offers.id'))
            ->latest('id')->value('id');
    }
}
