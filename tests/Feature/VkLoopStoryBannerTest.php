<?php

declare(strict_types=1);

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Jobs\CreateVkLoopStoryJob;
use App\Jobs\EndVkLoopStoryJob;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkImageAttempts;
use App\Services\Vk\VkSharedLock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('vk-loop-stories');
    Http::preventStrayRequests();
    $this->app->instance(VkImageAttempts::class, new VkImageAttempts(0));
    $this->vk = new class extends FakeVkApiService
    {
        public array $sent = [];

        public function storiesPost(string $postId, string $imagePath, ?callable $beforeSave = null): array
        {
            $this->sent[] = [$postId, file_get_contents($imagePath)];

            return parent::storiesPost($postId, $imagePath, $beforeSave);
        }
    };
    $this->app->instance(VkApiService::class, $this->vk);
});

function vkBannerStory(Offer $offer): array
{
    VkUser::factory()->create(['agent_id' => $offer->agent_id]);
    $publication = Publication::factory()->forOffer($offer)->create();
    $postTask = PublicationTask::factory()->for($publication)->ofType(PublicationTaskType::VK_POST)
        ->withStatus(PublicationTaskStatus::SUCCESS)->create();
    $post = VkWallPost::factory()->forOffer($offer->id)->forTask($postTask->id)->create();
    $postTask->update(['external_id' => (string) $post->id]);
    $story = PublicationTask::factory()->for($publication)->ofType(PublicationTaskType::VK_LOOP_STORY)
        ->dependsOn($postTask)->withStatus(PublicationTaskStatus::QUEUED)->create();

    return [$story, $post];
}

function vkBannerStop(Offer $offer): EndVkLoopStoryJob
{
    $task = PublicationTask::factory()
        ->for($offer->publications()->where('channel', 'vk')->firstOrFail())
        ->ofType(PublicationTaskType::VK_END_LOOP_STORY)->withStatus(PublicationTaskStatus::QUEUED)->create();

    return new EndVkLoopStoryJob($task->id);
}

function vkBannerGenerated(mixed $context): string
{
    $file = tempnam(sys_get_temp_dir(), 'vk-banner-test-');
    $image = imagecreatetruecolor(8, 8);
    imagefilledrectangle($image, 0, 0, 7, 7, (int) $context->offerId * 9000);
    imagejpeg($image, $file);

    return $file;
}

it('reuses the first story banner and exact post on days three and six', function (): void {
    [$task, $post] = vkBannerStory(Offer::factory()->create());
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()->andReturnUsing('vkBannerGenerated');
    $this->travelTo(now()->setTime(10, 0));
    $this->app->call([new CreateVkLoopStoryJob($task->id), 'handle']);

    $loop = VkLoopStory::where('task_id', $task->id)->firstOrFail();
    expect($loop->is_active)->toBeTrue();
    expect((int) $loop->banner_post_id)->toBe($post->id);
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($this->vk->sent)->toHaveCount(1);

    $this->travel(3)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->travel(3)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();

    expect($this->vk->sent)->toBe(array_fill(0, 3, $this->vk->sent[0]));
    expect($this->vk->sent[0][0])->toBe($post->getFullId());
    Storage::disk('vk-loop-stories')->assertExists($loop->banner_path);
});

it('keeps a failed first banner and retries the same file on a new run', function (): void {
    [$task] = vkBannerStory(Offer::factory()->create());
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()->andReturnUsing('vkBannerGenerated');
    $this->vk->storiesPostResponse = ['count' => 0];

    $job = new CreateVkLoopStoryJob($task->id);
    $this->app->call([$job, 'handle']);
    $loop = VkLoopStory::where('task_id', $task->id)->firstOrFail();
    expect($loop->is_active)->toBeFalse();
    expect($loop->last_published_at)->toBeNull();
    expect($task->refresh()->status)->toBe(PublicationTaskStatus::FAILED);
    Storage::disk('vk-loop-stories')->assertExists($loop->banner_path);

    $this->vk->storiesPostResponse = ['count' => 1];
    $task->update(['status' => PublicationTaskStatus::QUEUED]);
    $this->app->call([$job, 'handle']);

    expect($loop->refresh()->is_active)->toBeTrue();
    expect($task->refresh()->status)->toBe(PublicationTaskStatus::SUCCESS);
    expect($this->vk->sent)->toBe(array_fill(0, 2, $this->vk->sent[0]));

    $lastPublished = $loop->last_published_at;
    $this->travel(3)->days();
    $this->vk->storiesPostResponse = ['count' => 0];
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->last_published_at->eq($lastPublished))->toBeTrue();
    expect($this->vk->sent)->toBe(array_fill(0, 3, $this->vk->sent[0]));
    Storage::disk('vk-loop-stories')->assertExists($loop->banner_path);
});

it('restores a legacy, corrupted or missing banner before retrying', function (): void {
    [$task] = vkBannerStory(Offer::factory()->create());
    $loop = VkLoopStory::factory()->create(['task_id' => $task->id, 'offer_id' => $task->publication->offer_id]);
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->times(3)->andReturnUsing('vkBannerGenerated');

    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $path = $loop->refresh()->banner_path;
    $disk = Storage::disk('vk-loop-stories');
    $disk->put($path, 'broken');
    $this->travel(3)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $disk->delete($path);
    $this->travel(3)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->travel(3)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();

    expect($this->vk->sent)->toBe(array_fill(0, 4, $this->vk->sent[0]));
    $disk->assertExists($path);
});

it('stops all snapshots including an inactive one, guards old queued work and leaves the next cycle alone', function (): void {
    $old = Offer::factory()->create();
    $other = Offer::factory()->create();
    [$oldTask] = vkBannerStory($old);
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->times(4)->andReturnUsing('vkBannerGenerated');
    $this->app->call([new CreateVkLoopStoryJob($oldTask->id), 'handle']);
    $next = Offer::factory()->withCode($old->code)->create(['price' => $old->price - 15000]);
    [$nextTask] = vkBannerStory($next);
    [$otherTask] = vkBannerStory($other);
    $queued = PublicationTask::factory()->for($nextTask->publication)
        ->ofType(PublicationTaskType::VK_LOOP_STORY)->dependsOn($nextTask->parentTask)
        ->withStatus(PublicationTaskStatus::QUEUED)->create();
    foreach ([$nextTask, $otherTask] as $task) {
        $this->app->call([new CreateVkLoopStoryJob($task->id), 'handle']);
    }
    $oldLoop = VkLoopStory::where('task_id', $oldTask->id)->firstOrFail();
    $oldLoop->update(['is_active' => false]);
    $nextLoop = VkLoopStory::where('task_id', $nextTask->id)->firstOrFail();
    $otherLoop = VkLoopStory::where('task_id', $otherTask->id)->firstOrFail();
    [$oldPath, $nextPath, $otherPath] = [$oldLoop->banner_path, $nextLoop->banner_path, $otherLoop->banner_path];
    expect($oldPath)->not->toBe($nextPath);
    expect($this->vk->sent[0][0])->not->toBe($this->vk->sent[1][0]);
    expect($this->vk->sent[0][1])->not->toBe($this->vk->sent[1][1]);

    $stop = vkBannerStop($next);
    $stop->handle();
    $this->app->call([new CreateVkLoopStoryJob($queued->id), 'handle']);
    expect($queued->refresh()->status)->toBe(PublicationTaskStatus::FAILED);
    expect($this->vk->sent)->toHaveCount(3);
    expect($nextLoop->refresh()->is_active)->toBeFalse();
    expect($oldLoop->refresh()->banner_path)->toBeNull();
    expect($nextLoop->banner_path)->toBeNull();

    [$future] = vkBannerStory(Offer::factory()->withCode($old->code)->create());
    $this->app->call([new CreateVkLoopStoryJob($future->id), 'handle']);
    $stop->handle();

    $disk = Storage::disk('vk-loop-stories');
    $disk->assertMissing([$oldPath, $nextPath]);
    $disk->assertExists([$otherPath, VkLoopStory::where('task_id', $future->id)->value('banner_path')]);
});

it('retains the path when cleanup fails and repeats cleanup without reactivating', function (): void {
    $offer = Offer::factory()->create();
    [$task] = vkBannerStory($offer);
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()->andReturnUsing('vkBannerGenerated');
    $this->app->call([new CreateVkLoopStoryJob($task->id), 'handle']);
    $loop = VkLoopStory::where('task_id', $task->id)->firstOrFail();
    $disk = Storage::disk('vk-loop-stories');
    $relative = $loop->banner_path;
    $absolute = $disk->path($relative);
    unlink($absolute);
    mkdir($absolute);
    $stop = vkBannerStop($offer);
    $this->app->call([$stop, 'handle']);
    expect($loop->refresh()->is_active)->toBeFalse();
    expect($loop->banner_path)->toBe($relative);
    expect(PublicationTask::find($loop->stopped_by_task_id)->status)->toBe(PublicationTaskStatus::FAILED);

    rmdir($absolute);
    $this->app->call([$stop, 'handle']);
    expect($loop->refresh()->is_active)->toBeFalse();
    expect($loop->banner_path)->toBeNull();
    expect(PublicationTask::find($loop->stopped_by_task_id)->status)->toBe(PublicationTaskStatus::SUCCESS);
});

it('makes a second process wait on the same offer lock', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('Process control is required for the lock test.');
    }

    $lock = app(VkSharedLock::class);
    [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    $pid = pcntl_fork();
    expect($pid)->not->toBe(-1);

    if ($pid === 0) {
        fclose($parent);
        if (fread($child, 1) !== 's') {
            exit(2);
        }
        fwrite($child, 'w');
        $lock->run('vk-loop:shared-offer', static fn () => fwrite($child, 'r'));
        fclose($child);
        exit(0);
    }

    fclose($child);
    stream_set_timeout($parent, 3);

    try {
        $lock->run('vk-loop:shared-offer', function () use ($parent): void {
            fwrite($parent, 's');
            expect(fread($parent, 1))->toBe('w');
            $read = [$parent];
            $write = $except = null;
            expect(stream_select($read, $write, $except, 0, 100000))->toBe(0);
        });

        expect(fread($parent, 1))->toBe('r');
    } finally {
        fclose($parent);
        pcntl_waitpid($pid, $status);
    }
    expect(pcntl_wexitstatus($status))->toBe(0);
});
