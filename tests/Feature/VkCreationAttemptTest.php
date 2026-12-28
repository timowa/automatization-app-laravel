<?php

declare(strict_types=1);

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Jobs\CreateVkPostJob;
use App\Jobs\CreateVkProductJob;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkCreationAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    \Illuminate\Support\Facades\Storage::fake('vk-loop-stories');
    Queue::fake();
    $offer = Offer::factory()->create();
    VkUser::factory()->create(['agent_id' => $offer->agent_id]);
    $this->task = PublicationTask::factory()
        ->for(Publication::factory()->forOffer($offer))
        ->ofType(PublicationTaskType::VK_POST)
        ->withStatus(PublicationTaskStatus::QUEUED)
        ->create();
    $this->api = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $this->api);
});

it('allows just one worker to claim the initial attempt and each flood retry', function (): void {
    $first = new VkCreationAttempt($this->task);
    $duplicate = new VkCreationAttempt($this->task->fresh());
    expect($first->claim())->toBeTrue()
        ->and($duplicate->claim())->toBeFalse()
        ->and($duplicate->claim(1))->toBeFalse();

    $first->markRetry(1);
    expect($duplicate->claim(1))->toBeTrue()
        ->and($first->claim(1))->toBeFalse();
});

it('recovers a confirmed post ID after the local post write failed', function (): void {
    $this->task->update(['result' => ['vk_creation' => ['post' => 871]]]);
    $this->app->call([new CreateVkPostJob($this->task->id), 'handle']);

    $post = VkWallPost::query()->where('task_id', $this->task->id)->sole();
    expect((int) $post->post_id)->toBe(871)
        ->and($this->task->fresh()->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and(array_column($this->api->calls, 'method'))->not->toContain('wallPost');
});

it('does not resubmit a post after a timeout left the outcome unknown', function (): void {
    $this->api->setFailNext('RuntimeException', 'Operation timed out');
    $job = new CreateVkPostJob($this->task->id);
    $this->app->call([$job, 'handle']);
    expect($this->task->fresh()->error)->toBe(VkCreationAttempt::UNCERTAIN);

    $calls = $this->api->calls;
    $this->task->refresh()->update(['status' => PublicationTaskStatus::QUEUED, 'error' => null]);
    $this->app->call([$job, 'handle']);
    expect($this->task->fresh()->error)->toBe(VkCreationAttempt::UNCERTAIN)
        ->and($this->api->calls)->toBe($calls);
});

function vkDependentCreationTask(PublicationTask $parent, PublicationTaskType $type): PublicationTask
{
    $post = VkWallPost::factory()->forOffer($parent->publication->offer_id)->forTask($parent->id)->create();
    $parent->update(['status' => PublicationTaskStatus::SUCCESS, 'external_id' => $post->id]);

    return PublicationTask::factory()->for($parent->publication)->ofType($type)
        ->dependsOn($parent)->withStatus(PublicationTaskStatus::QUEUED)->create();
}

it('restores a story receipt without sending a second story', function (PublicationTaskType $type, string $job): void {
    $task = vkDependentCreationTask($this->task, $type);
    $task->update(['result' => ['vk_creation' => ['story' => now()->toDateTimeString()]]]);
    $this->app->call([new $job($task->id), 'handle']);
    expect($task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and($this->api->calls)->toBe([]);
    $this->assertDatabaseCount('vk_loop_stories', $type === PublicationTaskType::VK_LOOP_STORY ? 1 : 0);
})->with([
    [PublicationTaskType::VK_STORY, App\Jobs\CreateVkStoriesJob::class],
    [PublicationTaskType::VK_LOOP_STORY, App\Jobs\CreateVkLoopStoryJob::class],
]);

it('restores confirmed products and blocks unconfirmed groups even after retry', function (): void {
    $task = vkDependentCreationTask($this->task, PublicationTaskType::VK_CREATE_PRODUCT);
    $groups = App\Models\ChannelGroup::factory()->count(3)->create();
    $task->update(['result' => ['vk_creation' => [
        'product_'.$groups[0]->group_id => 123,
        'product_'.$groups[1]->group_id => null,
    ]]]);
    foreach (range(1, 2) as $run) {
        $task->update(['status' => PublicationTaskStatus::QUEUED]);
        $this->app->call([new App\Jobs\CreateVkProductJob($task->id), 'handle']);
        expect($task->refresh()->status)->toBe(PublicationTaskStatus::FAILED)
            ->and($task->error)->toContain(VkCreationAttempt::UNCERTAIN);
    }
    $this->assertDatabaseHas('vk_products', ['task_id' => $task->id, 'product_id' => 123]);
    $this->assertDatabaseCount('vk_products', 2);
    expect(collect($this->api->calls)->where('method', 'createProductsBatch')->pluck('group_id')->all())
        ->toBe([(int) $groups[2]->group_id]);
});

it('logs the reason product creation failed to the VK product channel', function (bool $hasToken, string $reason): void {
    $task = vkDependentCreationTask($this->task, PublicationTaskType::VK_CREATE_PRODUCT);
    if ($hasToken) {
        $this->task->update(['external_id' => null]);
    } else {
        $task->publication->offer->agent->vkUser->update(['is_token_available' => false]);
    }

    Log::shouldReceive('channel')->once()->with('vk-products')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with($reason, Mockery::on(
        static fn (array $context): bool => $context['task_id'] === $task->id
            && ($hasToken
                ? ($context['exception'] ?? null) instanceof App\Exceptions\NotFoundException
                    && $context['exception']->getMessage() === $reason
                : ! isset($context['exception'])),
    ));
    Log::shouldReceive('channel')->once()->with('job')->andReturnSelf();
    Log::shouldReceive('warning')->once()->with(
        $hasToken ? 'VK: Ошибка создания товаров по офферу' : 'VK: Создание товара — выполнение остановлено',
        ['task_id' => $task->id],
    );

    $this->app->call([new CreateVkProductJob($task->id), 'handle']);

    expect($task->refresh()->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($task->error)->toBe($reason);
})->with([
    'missing post' => [true, 'Пост не найден'],
    'unavailable token' => [false, 'Нет доступа к странице. Агенту нужно заново подключить ВКонтакте.'],
]);

it('retries only missing images with a bounded delay and ignores duplicate delivery', function (): void {
    $this->task->update(['type' => PublicationTaskType::VK_UPLOAD_IMAGES]);
    $offer = $this->task->publication->offer;
    App\Models\OfferImage::factory()->count(2)->create(['offer_id' => $offer->id, 'media_id' => null]);
    $api = Mockery::mock(FakeVkApiService::class)->makePartial();
    $api->shouldReceive('uploadWallPhoto')->times(4)->andReturn(91, null, null, 92);
    $this->app->instance(VkApiService::class, $api);
    $this->freezeSecond();
    $this->app->call([new App\Jobs\UploadVkImagesJob($this->task->id), 'handle']);
    foreach ([10, 60] as $index => $base) {
        Queue::assertPushed(App\Jobs\UploadVkImagesJob::class, $index + 1);
        $retry = Queue::pushed(App\Jobs\UploadVkImagesJob::class)->last();
        expect($retry->delay->timestamp - now()->timestamp)->toBeBetween($base, $base + 3);
        $this->travelTo($retry->delay);
        $this->app->call([$retry, 'handle']);
        $this->app->call([$retry, 'handle']);
    }
    Queue::assertPushed(App\Jobs\UploadVkImagesJob::class, 2);
    expect($this->task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and($offer->images()->pluck('media_id')->sort()->values()->all())->toBe([91, 92]);
});

it('uploads long galleries in batches and releases the post only once after the last batch', function (): void {
    $this->task->update(['type' => PublicationTaskType::VK_UPLOAD_IMAGES]);
    $post = PublicationTask::factory()->for($this->task->publication)->ofType(PublicationTaskType::VK_POST)
        ->dependsOn($this->task)->withStatus(PublicationTaskStatus::WAITING)->create();
    $offer = $this->task->publication->offer;
    App\Models\OfferImage::factory()->count(7)->create(['offer_id' => $offer->id, 'media_id' => null]);
    $api = Mockery::mock(FakeVkApiService::class)->makePartial();
    $api->shouldReceive('uploadWallPhoto')->times(9)->andReturn(1, null, 3, 2, 4, 5, null, 6, 7);
    $this->app->instance(VkApiService::class, $api);
    $job = new App\Jobs\UploadVkImagesJob($this->task->id);
    foreach ([2, 3, 5, 6] as $count) {
        $this->app->call([$job, 'handle']);
        $this->app->call([$job, 'handle']);
        expect($offer->images()->whereNotNull('media_id')->count())->toBe($count)
            ->and($post->refresh()->status)->toBe(PublicationTaskStatus::WAITING);
        $job = Queue::pushed(App\Jobs\UploadVkImagesJob::class)->last();
    }
    $this->app->call([$job, 'handle']);
    expect($offer->images()->whereNotNull('media_id')->count())->toBe(7)
        ->and($this->task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS);
    Queue::assertPushed(App\Jobs\UploadVkImagesJob::class, 4);
    Queue::assertPushed(CreateVkPostJob::class, 1);
});

it('stops automatic loop retries on lost save confirmation', function (): void {
    $offer = $this->task->publication->offer;
    VkWallPost::factory()->forOffer($offer->id)->forTask($this->task->id)->create();
    $loop = App\Models\VkLoopStory::factory()->create(['offer_id' => $offer->id]);
    $this->mock(App\Services\Vk\Stories\VkStoriesGenerator::class)
        ->shouldReceive('generate')->once()->andReturnUsing(\Tests\Fixtures\VkStoryImage::temporary(...));
    $api = Mockery::mock(FakeVkApiService::class)->makePartial();
    $api->shouldReceive('storiesPost')->once()->andThrow(new App\Exceptions\VkStorySaveOutcomeUnknownException);
    $this->app->instance(VkApiService::class, $api);
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->is_active)->toBeFalse()->and($loop->last_published_at)->toBeNull();
});

it('releases the creation reservation after an explicit VK rate limit refusal', function (): void {
    $this->api->setFailNext('VKApiException', 'Too many requests per second', 6);
    $this->app->call([new CreateVkPostJob($this->task->id), 'handle']);
    Queue::assertPushed(CreateVkPostJob::class, 1);
    expect($this->task->refresh()->status)->toBe(PublicationTaskStatus::PROCESSING);
    $this->app->call([new CreateVkPostJob($this->task->id, 1), 'handle']);
    $this->app->call([new CreateVkPostJob($this->task->id, 1), 'handle']);
    expect($this->task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and(collect($this->api->calls)->where('method', 'wallPost'))->toHaveCount(2);
    $this->assertDatabaseCount('vk_posts', 1);
});

it('does not retry a story when the previous worker stopped during save', function (): void {
    $task = vkDependentCreationTask($this->task, PublicationTaskType::VK_STORY);
    $task->update(['result' => ['vk_creation' => ['story' => null]]]);
    $this->app->call([new App\Jobs\CreateVkStoriesJob($task->id), 'handle']);
    expect($task->refresh()->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($task->error)->toBe(VkCreationAttempt::UNCERTAIN)
        ->and($this->api->calls)->toBe([]);
});

it('continues past an exhausted early photo and releases the post once', function (): void {
    $this->task->update(['type' => PublicationTaskType::VK_UPLOAD_IMAGES]);
    $post = PublicationTask::factory()->for($this->task->publication)->ofType(PublicationTaskType::VK_POST)
        ->dependsOn($this->task)->withStatus(PublicationTaskStatus::WAITING)->create();
    $offer = $this->task->publication->offer;
    App\Models\OfferImage::factory()->count(4)->create(['offer_id' => $offer->id]);
    $api = Mockery::mock(FakeVkApiService::class)->makePartial();
    $api->shouldReceive('uploadWallPhoto')->times(6)->andReturn(null, 2, 3, null, null, 4);
    $this->app->instance(VkApiService::class, $api);

    $job = new App\Jobs\UploadVkImagesJob($this->task->id);
    for ($batch = 0; $batch < 4; $batch++) {
        $this->app->call([$job, 'handle']);
        $this->app->call([$job, 'handle']);
        $job = Queue::pushed(App\Jobs\UploadVkImagesJob::class)->last();
    }

    expect($offer->images()->orderBy('id')->pluck('media_id')->all())->toBe([null, 2, 3, 4])
        ->and($offer->images()->whereNull('media_id')->sole()->vk_failed_task_id)->toBe($this->task->id)
        ->and($this->task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and($post->refresh()->status)->toBe(PublicationTaskStatus::QUEUED);
    Queue::assertPushed(CreateVkPostJob::class, 1);
});
