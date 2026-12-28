<?php

declare(strict_types=1);

use App\DTO\PublicationAction;
use App\DTO\PublicationPlan;
use App\Enums\Deal;
use App\Enums\PublicationTaskType as Task;
use App\Enums\ScenarioType as Scenario;
use App\Events\OfferCreatedEvent;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\OfferImage;
use App\Models\Publication;
use App\Models\VkUser;
use App\Services\Posting\PlanOfferChannels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $this->agent = Agent::factory()->has(VkUser::factory(), 'vkUser')->create();
    $this->agent->okAccount()->create(['profile_id' => '52', 'access_token' => 'synthetic', 'expires_at' => now()->addMonth()]);
});

it('persists the same scenario with channel-specific dependencies and stable keys', function (
    int $status, Scenario $expected, array $vkKeys, array $okKeys,
): void {
    $previous = Offer::factory()->withAgent($this->agent->id)->create();
    foreach (['vk', 'ok'] as $channel) {
        $run = Publication::factory()->forOffer($previous)->create(['channel' => $channel, 'state' => 'tasks']);
        $run->tasks()->create(['type' => $channel === 'vk' ? Task::VK_POST : Task::OK_POST, 'status' => 'success']);
    }
    $offer = Offer::factory()->withAgent($this->agent->id)->withCode($previous->code)->withStatus($status)->create();
    OfferImage::factory()->for($offer)->create();
    $event = new OfferCreatedEvent($previous->id, $offer->id);
    $planner = app(PlanOfferChannels::class);
    $planner->execute($event);
    $planner->execute($event);

    expect($offer->publications)->toHaveCount(2);
    foreach (['vk' => $vkKeys, 'ok' => $okKeys] as $channel => $keys) {
        $run = $offer->publications->firstWhere('channel', $channel);
        $tasks = $run->tasks()->orderBy('id')->get()->keyBy('action_key');
        if ($keys === []) {
            expect($run->state)->toBe('skipped')->and($tasks)->toBeEmpty();

            continue;
        }
        expect($run->scenario)->toBe($expected)->and($run->metadata['expected_actions'])->toBe($keys)
            ->and($tasks->keys()->all())->toBe($keys);
        foreach ($tasks as $key => $task) {
            $parent = match ($key) {
                'vk_post' => 'vk_upload_images',
                'vk_repost', 'vk_story', 'vk_check_videos' => 'vk_post',
                'moment' => 'post',
                default => null,
            };
            expect($task->dependent_task_id)->toBe($parent === null ? null : $tasks[$parent]->id)
                ->and($task->status->value)->toBe($parent === null ? 'pending' : 'waiting');
        }
    }
    Queue::assertNothingPushed();
})->with([
    'booking' => [2, Scenario::BOOKING, ['vk_upload_images', 'vk_post', 'vk_repost', 'vk_story', 'vk_archive_product', 'vk_end_loop_story', 'vk_check_videos'], ['post', 'moment']],
    'sold' => [3, Scenario::SOLD, ['vk_upload_images', 'vk_post', 'vk_repost', 'vk_archive_product', 'vk_end_loop_story', 'vk_check_videos'], ['post', 'moment']],
    'withdrawn' => [4, Scenario::WITHDRAWN, ['vk_end_loop_story', 'vk_archive_product'], []],
    'delayed' => [6, Scenario::DELAYED, ['vk_end_loop_story', 'vk_archive_product'], []],
    'deleted' => [7, Scenario::DELETED, ['vk_end_loop_story', 'vk_archive_product'], []],
]);

it('ignores future publications and rejected archives when resolving a delayed event', function (): void {
    $first = Offer::factory()->withAgent($this->agent->id)->withDeal(Deal::RENT_OUT->value)->create();
    $snapshots = Offer::factory()->withAgent($this->agent->id)->withCode($first->code)->withStatus(3);
    $snapshots->create(['skip_reason' => 'Некорректный снимок']);
    $current = $snapshots->withDeal($first->deal)->create();
    $future = $snapshots->create();
    Publication::factory()->forOffer($first)->withScenario(Scenario::RENT)->create();
    Publication::factory()->forOffer($future)->withScenario(Scenario::SALE)->create();
    app(PlanOfferChannels::class)->execute(new OfferCreatedEvent($first->id, $current->id));

    expect($current->publication->scenario)->toBe(Scenario::RENT_OUT)
        ->and($current->publications()->where('channel', 'ok')->sole()->state)->toBe('skipped');
});

it('rejects invalid action graphs before persistence', function (string $key, ?string $parent): void {
    expect(fn () => new PublicationPlan(Scenario::SALE, [
        new PublicationAction('post', Task::OK_POST),
        new PublicationAction($key, Task::OK_MOMENT, $parent),
    ]))->toThrow(InvalidArgumentException::class);
})->with([['post', null], ['moment', 'missing'], ['moment', 'moment'], ['', 'post']]);

it('uses only the successful OK history while retaining VK plans after a partial failure', function (): void {
    $previous = Offer::factory()->withAgent($this->agent->id)->create();
    foreach (['vk', 'ok'] as $channel) {
        $run = Publication::factory()->forOffer($previous)->create(['channel' => $channel, 'state' => 'tasks']);
        $run->tasks()->create(['type' => $channel === 'vk' ? Task::VK_POST : Task::OK_POST, 'status' => 'success']);
        $run->tasks()->create(['type' => $channel === 'vk' ? Task::VK_REPOST : Task::OK_REPOST, 'status' => 'failed']);
    }
    $offer = Offer::factory()->withAgent($this->agent->id)->withCode($previous->code)
        ->withPrice($previous->price - 10_000)->create();
    OfferImage::factory()->for($offer)->create();
    app(PlanOfferChannels::class)->execute(new OfferCreatedEvent($previous->id, $offer->id));

    expect($offer->publication->scenario)->toBe(Scenario::PRICE_CHANGED)
        ->and($offer->publications()->where('channel', 'ok')->sole()->scenario)->toBe(Scenario::SALE);
});
