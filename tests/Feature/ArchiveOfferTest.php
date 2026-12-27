<?php

declare(strict_types=1);

use App\Actions\ReceiveOfferWebhookAction;
use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Jobs\CreateVkLoopStoryJob;
use App\Jobs\CreateVkStoriesJob;
use App\Jobs\EndVkLoopStoryJob;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    \Illuminate\Support\Facades\Storage::fake('vk-loop-stories');
    $this->agent = Agent::factory()->has(VkUser::factory(), 'vkUser')->create();
    $this->active = Offer::factory()->for($this->agent)->create(['code' => 'archive-001']);
    $this->publication = Publication::factory()->forOffer($this->active)->withScenario(ScenarioType::SALE)->create();
    $this->api = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $this->api);
});

it('uses the current status for every snapshot and for filtering after an archive webhook', function (): void {
    Queue::fake([App\Jobs\UploadVkImagesJob::class, App\Jobs\ArchiveVkProductJob::class, EndVkLoopStoryJob::class]);
    $this->withToken(config('app.api_key'))->postJson('/offer', ['offers' => [[
        'id' => $this->active->offer_id, 'code' => $this->active->code, 'status' => 'архив', 'stage' => 3,
        'price' => $this->active->price, 'category' => 'квартира', 'deal' => 'продажа',
        'url' => 'https://example.test/1', 'agent' => ['phone' => '+'.$this->agent->phone],
        'location' => ['city' => 'Кызыл', 'address' => 'ул. Калинина, 24'],
    ]]])->assertOk();
    Queue::assertPushed(EndVkLoopStoryJob::class, 1);
    Queue::assertNotPushed(CreateVkStoriesJob::class);
    $this->assertDatabaseMissing('publication_tasks', ['type' => PublicationTaskType::VK_STORY]);
    $this->assertDatabaseHas('publication_tasks', ['type' => PublicationTaskType::VK_POST]);
    expect($this->active->refresh()->status())->toBe(OfferStatus::ACTIVE);

    // Даже более поздний пропуск не меняет последний принятый статус.
    Offer::factory()->create(['code' => $this->active->code, 'skip_reason' => 'Не найден агент']);
    Offer::factory()->create(['code' => $this->active->code, 'skip_reason' => ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE]);
    $this->withSession(['is_admin' => true])->get('/offers?status=1')
        ->assertOk()->assertDontSee('archive-001');
    $archive = $this->get('/offers?status=3&sort=status')->assertOk()->assertSee('archive-001')
        ->assertSee('>архив</span>', false)->assertDontSee('>актив</span>', false);
    expect($archive->viewData('offers')->total())->toBe(3);
    $this->get('/offers?status=&hide_duplicates=0')->assertOk()->assertDontSee('>актив</span>', false);
});

it('does not dispatch pending stories while stopping loops and leaves unrelated and newer cycles alone', function (): void {
    Queue::fake();
    $old = VkLoopStory::factory()->create(['offer_id' => $this->active->id]);
    $archive = Offer::factory()->create(['code' => $this->active->code, 'status' => OfferStatus::ARCHIVE->value]);
    $current = Offer::factory()->create(['code' => $this->active->code]);
    $next = VkLoopStory::factory()->create(['offer_id' => $current->id]);
    $other = VkLoopStory::factory()->create();
    $publication = Publication::factory()->forOffer($archive)->withScenario(ScenarioType::SOLD)->create();
    $stop = PublicationTask::factory()->for($publication)->ofType(PublicationTaskType::VK_END_LOOP_STORY)
        ->withStatus(PublicationTaskStatus::QUEUED)->create();
    $pending = PublicationTask::factory()->for($publication)->ofType(PublicationTaskType::VK_STORY)
        ->withStatus(PublicationTaskStatus::PENDING)->create();

    (new EndVkLoopStoryJob($stop->id))->handle();
    (new EndVkLoopStoryJob($stop->id))->handle();
    expect($old->refresh()->is_active)->toBeFalse()
        ->and($next->refresh()->is_active)->toBeTrue()
        ->and($other->refresh()->is_active)->toBeTrue()
        ->and($stop->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and($pending->refresh()->status)->toBe(PublicationTaskStatus::PENDING)
        ->and($this->api->calls)->toBe([]);
    Queue::assertNothingPushed();
});

it('blocks queued stories and the daily command even before the stop job runs', function (): void {
    $loop = VkLoopStory::factory()->create(['offer_id' => $this->active->id]);
    Offer::factory()->create(['code' => $this->active->code, 'status' => OfferStatus::ARCHIVE->value]);
    foreach ([
        CreateVkStoriesJob::class => PublicationTaskType::VK_STORY,
        CreateVkLoopStoryJob::class => PublicationTaskType::VK_LOOP_STORY,
    ] as $job => $type) {
        $task = PublicationTask::factory()->for($this->publication)->ofType($type)
            ->withStatus(PublicationTaskStatus::QUEUED)->create();
        $this->app->call([new $job($task->id), 'handle']);
        expect($task->refresh()->error)->toContain('архив');
        $this->artisan('publication:task-repeat', ['taskId' => $task->id])->assertFailed();
    }
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->is_active)->toBeFalse()->and($this->api->calls)->toBe([]);
});

it('does not start a new cycle if the object was archived during a story request', function (bool $alreadySent): void {
    $parent = PublicationTask::factory()->for($this->publication)->ofType(PublicationTaskType::VK_POST)
        ->withStatus(PublicationTaskStatus::SUCCESS)->create();
    $post = VkWallPost::factory()->forOffer($this->active->id)->forTask($parent->id)->create();
    $parent->update(['external_id' => $post->id]);
    $task = PublicationTask::factory()->for($this->publication)->ofType(PublicationTaskType::VK_LOOP_STORY)
        ->dependsOn($parent)->withStatus(PublicationTaskStatus::QUEUED)->create();
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()->andReturn(\Tests\Fixtures\VkStoryImage::temporary());
    $api = Mockery::mock(FakeVkApiService::class)->makePartial();
    $api->shouldReceive('storiesPost')->once()->andReturnUsing(function ($id, $path, callable $beforeSave) use ($alreadySent): array {
        if ($alreadySent) {
            $beforeSave();
        }
        Offer::factory()->create(['code' => $this->active->code, 'status' => OfferStatus::ARCHIVE->value]);
        if (! $alreadySent) {
            $beforeSave();
        }

        return ['count' => 1];
    });
    $this->app->instance(VkApiService::class, $api);
    $this->app->call([new CreateVkLoopStoryJob($task->id), 'handle']);
    $this->assertDatabaseMissing('vk_loop_stories', ['is_active' => true]);
    if ($alreadySent) {
        expect($task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS);
    } else {
        expect($task->refresh()->error)->toContain('архив');
        $this->assertDatabaseHas('vk_loop_stories', ['task_id' => $task->id, 'is_active' => false, 'last_published_at' => null]);
    }
})->with([false, true]);

it('rechecks archive status between generating a banner and saving the recurring story', function (): void {
    $loop = VkLoopStory::factory()->create(['offer_id' => $this->active->id]);
    VkWallPost::factory()->forOffer($this->active->id)->create();
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (): string {
            Offer::factory()->create(['code' => $this->active->code, 'status' => OfferStatus::ARCHIVE->value]);

            return \Tests\Fixtures\VkStoryImage::temporary();
        });
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->is_active)->toBeFalse()->and($loop->last_published_at)->toBeNull();
});
