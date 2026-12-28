<?php

declare(strict_types=1);

namespace App\Services\Posting;

use App\Enums\ScenarioType;
use App\Helpers\ScenarioVkPostTemplateResolver;
use App\Models\Offer;
use App\Services\Vk\WallPost\VkPostContextFactory;
use App\Services\Vk\WallPost\VkPostGenerator;

final readonly class PostText
{
    public function __construct(
        private VkPostContextFactory $contexts,
        private ScenarioVkPostTemplateResolver $templates,
        private VkPostGenerator $generator,
    ) {}

    public function forOffer(Offer $offer, ScenarioType $scenario): string
    {
        return $this->generator->generate($this->contexts->getContext($offer->id), $this->templates->resolve($scenario));
    }
}
