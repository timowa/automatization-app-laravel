<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\DTO\OfferChanged;
use App\Enums\Deal;
use App\Enums\OfferStatus;
use App\Enums\PostingChannel;
use App\Enums\ScenarioType;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Scenarios\Rules\AgentChangedRule;
use App\Scenarios\Rules\FirstArchiveRecordRule;
use App\Scenarios\Rules\PriceDecreasedRule;
use App\Services\Posting\ChannelGroupDirectory;
use App\Services\Posting\ChannelHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final class OkPostingChannel implements ChannelHandler
{
    private const POST = 'post';

    private const PROFILE = 'profile';

    public function __construct(
        private readonly OkProfilePublisher $publisher,
        private readonly ChannelGroupDirectory $directory,
    ) {}

    public function connected(Agent $agent): bool
    {
        return $agent->okAccount()->exists();
    }

    public function supports(string $operation): bool
    {
        return in_array($operation, [self::POST, 'reshare', 'product', 'close', 'moment'], true);
    }

    public function plan(OfferChanged $change, Builder $history): ?array
    {
        $offer = $change->current;
        $deal = $offer->deal();
        $active = $offer->status() === OfferStatus::ACTIVE;
        $priced = $offer->getPrice() > 0;
        $previous = $change->previous !== null && $history->exists();
        $sale = (clone $history)->where('scenario', ScenarioType::SALE->value)->exists();
        $rent = (clone $history)->where('scenario', ScenarioType::RENT->value)->exists();
        $archive = $previous && $offer->status() === OfferStatus::ARCHIVE;
        $firstArchive = $archive && (new FirstArchiveRecordRule)->passes($change);

        $scenario = match (true) {
            $active && ! $sale && ! $rent && $deal === Deal::RENT_OUT && $priced => ScenarioType::RENT,
            $active && ! $sale && ! $rent && $deal === Deal::SALE && $priced => ScenarioType::SALE,
            $active && $deal === Deal::SALE && ! $priced && ! $history->exists() => ScenarioType::ANNOUNCEMENT,
            $active && $priced && $previous && (new PriceDecreasedRule)->passes($change) => ScenarioType::PRICE_CHANGED,
            $active && $priced && $previous && (new AgentChangedRule)->passes($change) => ScenarioType::AGENT_CHANGED,
            $previous && $offer->status() === OfferStatus::BOOKED => ScenarioType::BOOKING,
            $firstArchive && $sale => ScenarioType::SOLD,
            $firstArchive && $rent => ScenarioType::RENT_OUT,
            $archive => ScenarioType::FEEDBACK,
            default => null,
        };

        $cleanup = match ($offer->status()) {
            OfferStatus::REMOVED => ScenarioType::WITHDRAWN,
            OfferStatus::DELAYED => ScenarioType::DELAYED,
            OfferStatus::DELETED => ScenarioType::DELETED,
            default => null,
        };
        $actions = $scenario ? [['id' => self::POST, 'operation' => self::POST, 'destination' => self::PROFILE]] : [];
        $scenario ??= $cleanup;
        if ($scenario === null) {
            return null;
        }
        if ($cleanup === null && $offer->images()->exists()) {
            $actions[] = ['id' => 'moment', 'operation' => 'moment', 'destination' => self::PROFILE, 'depends_on' => [self::POST]];
        }
        foreach ($this->groups($offer) as $group) {
            $reshare = "reshare-$group";
            if ($cleanup === null) {
                $actions[] = ['id' => $reshare, 'operation' => 'reshare', 'destination' => $group, 'depends_on' => [self::POST]];
            }
            if ($active && $priced) {
                $actions[] = ['id' => "product-$group", 'operation' => 'product', 'destination' => $group, 'depends_on' => [$reshare]];
            } elseif (! $active && $this->productId($offer, $group) !== null) {
                $actions[] = ['id' => "close-$group", 'operation' => 'close', 'destination' => $group];
            }
        }

        return $actions ? ['scenario' => $scenario->value, 'actions' => $actions] : null;
    }

    private function groups(Offer $offer): array
    {
        return array_map('strval', $this->directory->idsFor(PostingChannel::OK, $offer->city()));
    }

    private function productId(Offer $offer, string $group): ?string
    {
        $task = PublicationTask::query()
            ->whereHas('publication', fn ($query) => $query->where('channel', 'ok')->where('offer_id', '<', $offer->id)
                ->whereHas('offer', fn ($offers) => $offers->where('code', $offer->code)->where('agent_id', $offer->agent_id)))
            ->where('destination', $group)->whereIn('operation', ['product', 'close'])
            ->where('status', 'success')->orderByDesc('id')->first();

        return $task?->operation === 'product' ? $task->external_id : null;
    }

    private function hasSuccessfulReshare(Offer $offer, string $group, array $dependencies): bool
    {
        if (isset($dependencies["reshare-$group"])) {
            return true;
        }

        // Products planned before the dependency was introduced have no parent on retry.
        return DB::table('publication_tasks as task')
            ->join('publications as publication', 'publication.id', '=', 'task.publication_id')
            ->where('publication.offer_id', $offer->id)->where('publication.channel', 'ok')
            ->where('task.operation', 'reshare')->where('task.destination', $group)
            ->where('task.status', 'success')->exists();
    }

    public function send(Offer $offer, string $operation, string $destination, array $dependencies, string $key, string $scenario): string
    {
        $account = $offer->agent?->okAccount;
        if ($account === null) {
            throw new RuntimeException('OK account is missing.');
        }

        if ($operation === 'moment' && $destination === self::PROFILE) {
            return $this->publisher->moment($offer, $account, $key, $dependencies[self::POST]);
        }
        if ($operation !== self::POST) {
            if (! $this->supports($operation) || ! in_array($destination, $this->groups($offer), true)) {
                throw new InvalidArgumentException('Unsupported OK group action or destination.');
            }
            if ($operation === 'product' && ! $this->hasSuccessfulReshare($offer, $destination, $dependencies)) {
                throw new RuntimeException('Для размещения товара нужен успешный репост в эту группу.');
            }
            $id = $operation === 'reshare' ? $dependencies[self::POST] : $this->productId($offer, $destination);

            return $this->publisher->publishGroupAction($offer, $account, $key, $destination, $operation, $id);
        }
        if ($destination !== self::PROFILE) {
            throw new InvalidArgumentException('Unsupported OK profile destination.');
        }

        return $this->publisher->publish($offer, $account, $key, ScenarioType::from($scenario));
    }
}
