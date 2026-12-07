<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\DTO\OfferChanged;
use App\Enums\Deal;
use App\Enums\OfferStatus;
use App\Enums\ScenarioType;
use App\Models\Agent;
use App\Models\Offer;
use App\Services\Posting\ChannelHandler;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use RuntimeException;

final class OkPostingChannel implements ChannelHandler
{
    private const POST = 'post';

    private const PROFILE = 'profile';

    public function __construct(private readonly OkProfilePublisher $publisher) {}

    public function connected(Agent $agent): bool
    {
        return $agent->okAccount()->exists();
    }

    public function supports(string $operation): bool
    {
        return $operation === self::POST;
    }

    public function plan(OfferChanged $change, Builder $history): ?array
    {
        $offer = $change->current;
        $deal = $offer->deal();
        if ($offer->status() !== OfferStatus::ACTIVE || ! in_array($deal, [Deal::SALE, Deal::RENT_OUT], true)) {
            return null;
        }

        if ((clone $history)->whereIn('scenario', [ScenarioType::SALE->value, ScenarioType::RENT->value])->exists()) {
            return null;
        }

        $scenario = match (true) {
            $deal === Deal::RENT_OUT && $offer->getPrice() > 0 => ScenarioType::RENT,
            $deal === Deal::SALE && $offer->getPrice() > 0 => ScenarioType::SALE,
            $deal === Deal::SALE && ! $history->exists() => ScenarioType::ANNOUNCEMENT,
            default => null,
        };

        return $scenario === null ? null : [
            'scenario' => $scenario->value,
            'actions' => [['id' => self::POST, 'operation' => self::POST, 'destination' => self::PROFILE]],
        ];
    }

    public function send(Offer $offer, string $operation, string $destination, array $dependencies, string $key): string
    {
        if (! $this->supports($operation) || $destination !== self::PROFILE) {
            throw new InvalidArgumentException('Unsupported OK publication action.');
        }

        $account = $offer->agent?->okAccount;
        if ($account === null) {
            throw new RuntimeException('OK account is missing.');
        }

        return $this->publisher->publish($offer, $account, $key);
    }
}
