<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\Enums\ScenarioType;
use App\Models\Agent;
use App\Models\Offer;
use App\Services\Posting\ChannelSender;
use InvalidArgumentException;
use RuntimeException;

final class OkPostingChannel implements ChannelSender
{
    private const POST = 'post';

    private const PROFILE = 'profile';

    public function __construct(
        private readonly OkProfilePublisher $publisher,
        private readonly OkGroupTargets $targets,
    ) {}

    public function connected(Agent $agent): bool
    {
        return $agent->okAccount()->exists();
    }

    public function supports(string $operation): bool
    {
        return in_array($operation, [self::POST, 'reshare', 'product', 'close', 'moment'], true);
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
            if (! $this->supports($operation) || ! in_array($destination, $this->targets->groups($offer), true)) {
                throw new InvalidArgumentException('Unsupported OK group action or destination.');
            }
            $id = $operation === 'reshare' ? $dependencies[self::POST] : $this->targets->productId($offer, $destination);

            return $this->publisher->publishGroupAction($offer, $account, $key, $destination, $operation, $id);
        }
        if ($destination !== self::PROFILE) {
            throw new InvalidArgumentException('Unsupported OK profile destination.');
        }

        return $this->publisher->publish($offer, $account, $key, ScenarioType::from($scenario));
    }
}
