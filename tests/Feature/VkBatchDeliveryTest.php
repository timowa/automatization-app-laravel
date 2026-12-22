<?php

declare(strict_types=1);

use App\Enums\PublicationTaskStatus as Status;
use App\Enums\PublicationTaskType as Type;
use App\Jobs\ArchiveVkProductJob;
use App\Jobs\CreateVkRepostJob;
use App\Jobs\EditVkProductJob;
use App\Models\ChannelGroup;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkProduct;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkBatchDelivery;
use App\Services\Vk\VkCreationAttempt;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use VK\Exceptions\VKClientException;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    $this->offer = Offer::factory()->create();
    VkUser::factory()->create(['agent_id' => $this->offer->agent_id]);
    $this->pub = Publication::factory()->forOffer($this->offer)->create();
    $this->task = PublicationTask::factory()->for($this->pub)->withStatus(Status::QUEUED)->create();
    $this->api = Mockery::mock(FakeVkApiService::class)->makePartial();
    $this->app->instance(VkApiService::class, $this->api);
});

it('confirms products by both identifiers and retries only rejected items', function (Type $type, string $job, string $method): void {
    $this->task->update(['type' => $type]);
    $products = VkProduct::factory()->count(2)->sequence(['group_id' => 101], ['group_id' => 102])->create([
        'offer_id' => $this->offer->id, 'agent_id' => $this->offer->agent_id,
        'task_id' => $this->task->id, 'product_id' => 555, 'is_archived' => false,
    ]);
    $archive = $type === Type::VK_ARCHIVE_PRODUCT;
    $this->api->shouldReceive($method)->twice()->andReturnUsing(
        function (array $items): array {
            if (count($items) === 2) {
                return [
                    ['group_id' => 101, 'product_id' => 555, 'response' => false],
                    ['group_id' => 101, 'product_id' => 777, 'response' => 1],
                    ['group_id' => 102, 'product_id' => 555, 'response' => 1],
                ];
            }
            expect($items)->toBe([['group_id' => 101, 'product_id' => 555]]);

            return [$items[0] + ['response' => 1]];
        }
    );
    $this->app->call([new $job($this->task->id), 'handle']);
    expect($this->task->refresh()->status)->toBe(Status::FAILED)
        ->and($products[0]->refresh()->is_archived)->toBeFalse()
        ->and($products[1]->refresh()->is_archived)->toBe($archive);
    $this->artisan('publication:task-repeat', ['taskId' => $this->task->id])->assertSuccessful();
    $this->app->call([new $job($this->task->id), 'handle']);
    expect($this->task->refresh()->status)->toBe(Status::SUCCESS)
        ->and($products[0]->refresh()->is_archived)->toBe($archive);
})->with([
    [Type::VK_ARCHIVE_PRODUCT, ArchiveVkProductJob::class, 'archiveProductsBatch'],
    [Type::VK_EDIT_PRODUCT, EditVkProductJob::class, 'editProductsBatch'],
]);

it('keeps a failed archive chunk active even when the remaining chunk succeeds', function (): void {
    $this->task->update(['type' => Type::VK_ARCHIVE_PRODUCT]);
    VkProduct::factory()->count(26)->create([
        'offer_id' => $this->offer->id, 'agent_id' => $this->offer->agent_id,
        'task_id' => $this->task->id, 'is_archived' => false,
    ]);
    $this->api->shouldReceive('archiveProductsBatch')->twice()->andReturnUsing(function (array $items): array {
        if (count($items) === 25) {
            throw new RuntimeException('Timeout');
        }

        return [$items[0] + ['response' => 1]];
    });
    $this->app->call([new ArchiveVkProductJob($this->task->id), 'handle']);
    expect($this->task->refresh()->status)->toBe(Status::FAILED)
        ->and(VkProduct::where('is_archived', false)->count())->toBe(25);
});

it('ignores inaccessible groups and repeats only explicitly rejected reposts', function (): void {
    $groups = ChannelGroup::factory()->count(2)->create()->pluck('group_id')->map(fn ($id) => (int) $id)->all();
    $inaccessible = (int) ChannelGroup::factory()->create()->group_id;
    $parent = PublicationTask::factory()->for($this->pub)->withStatus(Status::SUCCESS)->create();
    $post = VkWallPost::factory()->forOffer($this->offer->id)->forTask($parent->id)->create();
    $parent->update(['external_id' => $post->id]);
    $this->task->update(['type' => Type::VK_REPOST, 'dependent_task_id' => $parent->id]);
    $calls = [];
    $this->api->shouldReceive('repostTargetGroups')->with(Mockery::type('int'), [...$groups, $inaccessible])
        ->twice()->andReturn($groups);
    $this->api->shouldReceive('createReposts')->twice()->andReturnUsing(function ($post, $ids) use (&$calls): array {
        $calls[] = $ids;

        return array_map(fn ($id) => ['group_id' => $id,
            'response' => count($ids) === 2 && $id === $ids[1] ? false : ['success' => 1]], $ids);
    });
    $job = new CreateVkRepostJob($this->task->id);
    $this->app->call([$job, 'handle']);
    expect($this->task->refresh()->status)->toBe(Status::FAILED);
    $this->artisan('publication:task-repeat', ['taskId' => $this->task->id])->assertSuccessful();
    $this->app->call([$job, 'handle']);
    expect($this->task->refresh()->status)->toBe(Status::SUCCESS)->and($calls)->toBe([$groups, [$groups[1]]]);
});

it('requires a confirmed repost if no groups are accessible on retry', function (int|bool|null $confirmation, Status $expectedStatus): void {
    $groupId = (int) ChannelGroup::factory()->create()->group_id;
    $parent = PublicationTask::factory()->for($this->pub)->withStatus(Status::SUCCESS)->create();
    $post = VkWallPost::factory()->forOffer($this->offer->id)->forTask($parent->id)->create();
    $parent->update(['external_id' => $post->id]);
    $this->task->update([
        'type' => Type::VK_REPOST,
        'dependent_task_id' => $parent->id,
        'status' => Status::FAILED,
        'result' => ['vk_creation_claimed' => true, 'vk_reposts' => [$groupId => $confirmation]],
    ]);
    $this->api->shouldReceive('repostTargetGroups')->with(Mockery::type('int'), [$groupId])->once()->andReturn([]);
    $this->api->shouldNotReceive('createReposts');

    $this->artisan('publication:task-repeat', ['taskId' => $this->task->id])->assertSuccessful();
    $this->app->call([new CreateVkRepostJob($this->task->id), 'handle']);

    expect($this->task->refresh()->status)->toBe($expectedStatus)
        ->and($this->task->result['vk_reposts'])->toBe([$groupId => $confirmation]);
})->with([
    'post ID' => [123, Status::SUCCESS],
    'confirmation without post ID' => [true, Status::SUCCESS],
    'unconfirmed' => [null, Status::FAILED],
]);

it('leaves an unconfirmed repost blocked on a later delivery', function (): void {
    $attempt = new VkBatchDelivery($this->task);
    expect(fn () => $attempt->reposts([11], fn () => []))->toThrow(RuntimeException::class, VkCreationAttempt::UNCERTAIN);
    $later = new VkBatchDelivery($this->task->fresh());
    expect(fn () => $later->reposts([11], fn () => throw new LogicException('second call')))
        ->toThrow(RuntimeException::class, VkCreationAttempt::UNCERTAIN);
});

it('rejects contradictory execute errors instead of claiming success', function (): void {
    $api = new VkApiService;
    $api->setToken('example');
    $http = new Client(['handler' => new MockHandler([new Response(200, [], json_encode([
        'response' => [['group_id' => 1, 'product_id' => 123, 'response' => 1]],
        'execute_errors' => [['error_code' => 15]],
    ]))])]);
    (new ReflectionProperty(VkApiService::class, 'http'))->setValue($api, $http);
    expect(fn () => $api->archiveProductsBatch([['group_id' => 1, 'product_id' => 123]]))
        ->toThrow(VKClientException::class, 'противоречивые');
});
