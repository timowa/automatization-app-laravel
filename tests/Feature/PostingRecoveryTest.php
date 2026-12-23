<?php

declare(strict_types=1);

use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus as Status;
use App\Enums\PublicationTaskType as Type;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Jobs\CreateVkPostJob;
use App\Jobs\CreateVkRepostJob;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Ok\OkPublicationAccess;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Timowae\OkSdk\Exception\ApiException;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    \Illuminate\Support\Facades\Storage::fake('vk-loop-stories');
    Queue::fake();
    $this->offer = Offer::factory()->create();
    $this->vk = VkUser::factory()->create(['agent_id' => $this->offer->agent_id]);
    $this->pub = Publication::factory()->forOffer($this->offer)->create(['state' => 'tasks']);
    $this->api = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $this->api);
});

it('shows the failed ancestor and repairs only the next missing transition once', function (): void {
    $root = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_UPLOAD_IMAGES)
        ->withStatus(Status::FAILED)->create(['error' => 'Нет фото']);
    $post = PublicationTask::factory()->for($this->pub)->dependsOn($root)->create();
    $repost = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_REPOST)->dependsOn($post)->create();
    $response = $this->withSession(['is_admin' => true])->getJson("/offers/{$this->offer->id}/tasks")->assertOk();
    expect($response->json('tasks.2.error'))->toContain("№{$root->id}", 'Нет фото');
    $this->artisan('posting:recover')->assertSuccessful();
    Queue::assertNothingPushed();
    $root->update(['status' => Status::SUCCESS, 'error' => null]);
    $this->artisan('posting:recover')->assertSuccessful();
    $this->artisan('posting:recover')->assertSuccessful();
    expect($post->refresh()->status)->toBe(Status::QUEUED)->and($repost->refresh()->status)->toBe(Status::WAITING);
    Queue::assertPushed(CreateVkPostJob::class, 1);
    $post->update(['status' => Status::SUCCESS]);
    $this->artisan('posting:recover')->assertSuccessful();
    Queue::assertPushed(CreateVkRepostJob::class, 1);
    Queue::assertCount(2);
});

it('rejects cycles and dependencies on another publication', function (): void {
    $a = PublicationTask::factory()->for($this->pub)->create();
    $b = PublicationTask::factory()->for($this->pub)->dependsOn($a)->create();
    $a->update(['dependent_task_id' => $b->id]);
    $other = PublicationTask::factory()->withStatus(Status::SUCCESS)->create();
    $foreign = PublicationTask::factory()->for($this->pub)->dependsOn($other)->create();
    $this->artisan('posting:recover')->assertSuccessful();
    $dependencies = new PublicationTaskDependencyResolver;
    expect($dependencies->blocker($a->refresh()))->toContain('связь')
        ->and($foreign->refresh()->status)->toBe(Status::WAITING);
    Queue::assertNothingPushed();
});

it('blocks unavailable accounts and only retries work that is still current', function (): void {
    $this->vk->update(['is_token_available' => false]);
    $task = PublicationTask::factory()->for($this->pub)->withStatus(Status::QUEUED)->create();
    $this->app->call([new CreateVkPostJob($task->id), 'handle']);
    expect($task->refresh()->error)->toContain('подключить ВКонтакте')->and($this->api->calls)->toBe([]);
    $this->artisan('publication:task-repeat', ['taskId' => $task->id])->assertFailed();
    $this->vk->update(['is_token_available' => true]);
    Offer::factory()->create(['code' => $this->offer->code, 'status' => OfferStatus::ARCHIVE->value]);
    $this->artisan('publication:task-repeat', ['taskId' => $task->id])->assertFailed();
    $this->withSession(['is_admin' => true])->postJson("/offers/{$this->offer->id}/retry")->assertUnprocessable();
    Queue::assertNothingPushed();
});

it('scopes an OK refusal to the account and action and ignores late refusals after reconnection', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $account = $this->offer->agent->okAccount()->create(['access_token' => 'test', 'expires_at' => now()->subHour()]);
    $pub = Publication::factory()->forOffer($this->offer)->create(['channel' => 'ok']);
    $task = PublicationTask::factory()->for($pub)->ofType(Type::OK_POST)->create(['operation' => 'post', 'destination' => 'profile']);
    $gate = app(PostingTaskGate::class);
    expect($gate->reason($task))->toBe(OkPublicationAccess::RECONNECT);
    $account->update(['refresh_token' => 'refresh']);
    expect($gate->reason($task->fresh()))->toBeNull();
    $access = new OkPublicationAccess;
    $error = new ApiException('mediatopic.post', 10, 200, apiMessage: 'PUBLISH_TO_STREAM');
    $access->record($task, $error);
    $other = PublicationTask::factory()->for($pub)->ofType(Type::OK_PRODUCT)->create(['operation' => 'product', 'destination' => '321']);
    expect($gate->reason($task->fresh()))->toBe(OkPublicationAccess::RECONNECT)
        ->and($gate->reason($other))->toBeNull();
    $account->update(['denied_actions' => null, 'access_token' => 'new']);
    $access->record($task, $error);
    expect($gate->reason($task->fresh()))->toBeNull();
});

it('cancels the whole obsolete branch without touching independent cleanup', function (): void {
    $upload = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_UPLOAD_IMAGES)->withStatus(Status::QUEUED)->create();
    $post = PublicationTask::factory()->for($this->pub)->dependsOn($upload)->create();
    $story = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_STORY)->dependsOn($post)->create();
    $end = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_END_LOOP_STORY)->withStatus(Status::QUEUED)->create();
    Offer::factory()->create(['code' => $this->offer->code, 'status' => OfferStatus::ARCHIVE->value]);
    $this->app->call([new App\Jobs\UploadVkImagesJob($upload->id), 'handle']);
    $this->artisan('posting:recover')->assertSuccessful();
    expect($upload->refresh()->status)->toBe(Status::CANCELLED)
        ->and($post->refresh()->status)->toBe(Status::CANCELLED)
        ->and($story->refresh()->status)->toBe(Status::CANCELLED)
        ->and($end->refresh()->status)->toBe(Status::QUEUED)
        ->and($this->api->calls)->toBe([]);
    $this->withSession(['is_admin' => true])->getJson("/offers/{$this->offer->id}/tasks")
        ->assertJsonPath('tasks.1.status_label', 'Отменено');
    Queue::assertNothingPushed();
});

it('measures all blocked descendants, old queued jobs, overdue loops and uncertain sends separately', function (): void {
    $this->travelTo(now()->setTime(12, 0));
    config(['metrics.stuck_seconds' => 600]);
    $root = PublicationTask::factory()->for($this->pub)->withStatus(Status::FAILED)->create([
        'result' => ['vk_reposts' => ['12345' => null]], 'updated_at' => now()->subMinutes(30),
    ]);
    $post = PublicationTask::factory()->for($this->pub)->dependsOn($root)->create(['updated_at' => now()->subMinutes(20)]);
    PublicationTask::factory()->for($this->pub)->dependsOn($post)->create();
    PublicationTask::factory()->for($this->pub)->withStatus(Status::QUEUED)->create(['updated_at' => now()->subHour()]);
    PublicationTask::factory()->for($this->pub)->withStatus(Status::QUEUED)->create();
    VkLoopStory::factory()->create(['next_attempt_at' => now()->subHour()]);
    $metrics = new App\Services\Monitoring\PrometheusText;
    (new App\Services\Monitoring\TaskMetrics)->publications($metrics);
    expect($metrics->render())->toContain('publication_delays{reason="blocked"} 2',
        'publication_oldest_delay_seconds{reason="blocked"} 1200',
        'publication_delays{reason="unconfirmed"} 1',
        'publication_delays{reason="overdue_loop"} 1',
        'publication_delays{reason="stale_dispatch"} 1')
        ->not->toContain('12345');
    $this->withSession(['is_admin' => true])->getJson("/offers/{$this->offer->id}/tasks")
        ->assertJsonPath('tasks.0.status_label', 'Результат неизвестен');
});

it('keeps the previous story date until access returns and the next scheduled attempt succeeds', function (): void {
    $this->travelTo(now()->setTime(10, 0));
    $this->vk->update(['is_token_available' => false]);
    VkWallPost::factory()->forOffer($this->offer->id)->create();
    $last = now()->subWeek();
    $loop = VkLoopStory::factory()->create(['offer_id' => $this->offer->id, 'last_published_at' => $last]);
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->vk->update(['is_token_available' => true]);
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->last_published_at->equalTo($last))->toBeTrue()
        ->and($loop->next_attempt_at->isTomorrow())->toBeTrue()->and($this->api->calls)->toBe([]);
    $this->travel(1)->day();
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()->andReturn(\Tests\Fixtures\VkStoryImage::temporary());
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->last_published_at->equalTo(now()))->toBeTrue()
        ->and($loop->next_attempt_at->equalTo(now()->addDays(3)))->toBeTrue()
        ->and(array_column($this->api->calls, 'method'))->toBe(['wallPostExists', 'storiesPost']);
});
