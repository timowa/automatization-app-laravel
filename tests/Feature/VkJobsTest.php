<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\City;
use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\JobResolver;
use App\Helpers\PublicationTaskDependencyResolver;
use App\Helpers\ScenarioVkPostTemplateResolver;
use App\Helpers\VkApiErrorInspector;
use App\Jobs\ArchiveVkProductJob;
use App\Jobs\CreateVkCommentJob;
use App\Jobs\CreateVkLikeJob;
use App\Jobs\CreateVkLoopStoryJob;
use App\Jobs\CreateVkPostJob;
use App\Jobs\CreateVkProductJob;
use App\Jobs\CreateVkRepostJob;
use App\Jobs\CreateVkStoriesJob;
use App\Jobs\EditVkProductJob;
use App\Jobs\EndVkLoopStoryJob;
use App\Jobs\UploadVkImagesJob;
use App\Models\ChannelGroup;
use App\Models\Offer;
use App\Models\OfferImage;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\StandardComment;
use App\Models\VkLoopStory;
use App\Models\VkProduct;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Vk\Comment\CommentTextProvider;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;
use Illuminate\Support\Facades\Storage;
use App\Services\Vk\VkImageAttempts;

class VkJobsTest extends TestCase
{
    use RefreshDatabase;

    private FakeVkApiService $vkApi;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('vk-loop-stories');
        $this->app->instance(VkImageAttempts::class, new VkImageAttempts(0));
        $this->vkApi = new FakeVkApiService;
        Queue::fake();
    }

    private function jobDependencies(): array
    {
        return [
            new PublicationTaskDependencyResolver,
            new TaskDispatcher(new JobResolver),
        ];
    }

    private function commentJobDependencies(): array
    {
        return array_merge($this->jobDependencies(), [new CommentTextProvider]);
    }

    private function postJobDependencies(): array
    {
        return [
            new ScenarioVkPostTemplateResolver,
            new PublicationTaskDependencyResolver,
            new TaskDispatcher(new JobResolver),
        ];
    }

    private function createPostTask(): PublicationTask
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();

        return PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_POST)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();
    }

    private function createPostTaskForCity(int $city): PublicationTask
    {
        $offer = Offer::factory()->create(['city' => $city]);
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();

        return PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_POST)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();
    }

    public function test_city_aliases_and_accepted_group_cities(): void
    {
        $this->assertSame(City::ABAKAN, City::tryFromLabel('Черногорск'));
        $this->assertSame(City::ABAKAN, City::tryFromLabel('Усть-Абакан'));
        $this->assertSame(City::KYZYL, City::tryFromLabel('Кызылский кожуун'));

        $this->assertSame([City::ABAKAN, City::KYZYL], City::ABAKAN->acceptedGroupCities());
        $this->assertSame([City::KYZYL], City::KYZYL->acceptedGroupCities());
    }

    public function test_create_vk_post_job_success(): void
    {
        $task = $this->createPostTask();
        $job = new CreateVkPostJob($task->id);

        $job->handle($this->vkApi, ...$this->postJobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $task->status);
        $this->assertNotNull($task->external_id);
        $this->assertDatabaseHas('vk_posts', ['offer_id' => $task->publication->offer_id]);
    }

    public function test_create_vk_post_job_fails_when_agent_has_no_token(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id, 'vk_token' => '']);
        $publication = Publication::factory()->forOffer($offer)->create();
        $task = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_POST)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkPostJob($task->id);

        $job->handle($this->vkApi, ...$this->postJobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $task->status);
        $this->assertStringContainsString('подключить ВКонтакте', $task->error ?? '');
    }

    public function test_create_vk_post_job_sets_failed_on_vk_api_exception(): void
    {
        $task = $this->createPostTask();
        $this->vkApi->setFailNext('VKApiException', 'VK blocked');

        $job = new CreateVkPostJob($task->id);

        $job->handle($this->vkApi, ...$this->postJobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $task->status);
        $this->assertSame('VK blocked', $task->error);
    }

    public function test_create_vk_post_job_defers_on_flood_control(): void
    {
        $task = $this->createPostTask();
        $this->vkApi->setFailNext('VKApiException', 'Flood control', 9);

        $job = new CreateVkPostJob($task->id);
        $job->handle($this->vkApi, ...$this->postJobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::PROCESSING, $task->status);
        $this->assertNull($task->error);
        Queue::assertPushed(CreateVkPostJob::class);
    }

    public function test_create_vk_post_job_fails_after_repeated_flood_control(): void
    {
        $task = $this->createPostTask();
        $task->update(['status' => PublicationTaskStatus::PROCESSING]);
        $this->vkApi->setFailNext('VKApiException', 'Flood control', 9);

        $job = new CreateVkPostJob($task->id, VkApiErrorInspector::FLOOD_MAX_ATTEMPTS - 1);
        $job->handle($this->vkApi, ...$this->postJobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $task->status);
        Queue::assertNotPushed(CreateVkPostJob::class);
    }

    public function test_create_vk_repost_job_success(): void
    {
        $group = ChannelGroup::factory()->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $repostTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_REPOST)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkRepostJob($repostTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $repostTask = $repostTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $repostTask->status);
        $repostCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createReposts');
        $this->assertCount(1, $repostCalls);
        $this->assertSame([$group->group_id], $repostCalls[array_key_first($repostCalls)]['args'] ?? null);
    }

    public function test_create_vk_repost_job_filters_by_city_mapping(): void
    {
        ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 2]);
        $abakanGroup = ChannelGroup::factory()->create(['city' => 1]);
        $kyzylGroup = ChannelGroup::factory()->create(['city' => 2]);
        $postTask = $this->createPostTaskForCity(2);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $repostTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_REPOST)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkRepostJob($repostTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $repostTask = $repostTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $repostTask->status);

        $repostCalls = array_values(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createReposts'));
        $this->assertCount(1, $repostCalls);
        $this->assertSame([$kyzylGroup->group_id], $repostCalls[0]['args'] ?? null);
    }

    public function test_create_vk_repost_job_abakan_offer_goes_to_all_groups(): void
    {
        $abakanGroup = ChannelGroup::factory()->create(['city' => City::ABAKAN->value]);
        $kyzylGroup = ChannelGroup::factory()->create(['city' => City::KYZYL->value]);
        $postTask = $this->createPostTaskForCity(City::ABAKAN->value);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $repostTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_REPOST)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkRepostJob($repostTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $repostTask = $repostTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $repostTask->status);

        $repostCalls = array_values(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createReposts'));
        $this->assertCount(1, $repostCalls);
        $this->assertEqualsCanonicalizing(
            [$abakanGroup->group_id, $kyzylGroup->group_id],
            $repostCalls[0]['args'] ?? []
        );
    }

    public function test_create_vk_repost_job_skips_when_no_groups_for_city(): void
    {
        $postTask = $this->createPostTaskForCity(City::KYZYL->value);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $repostTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_REPOST)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkRepostJob($repostTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $repostTask = $repostTask->fresh();
        $this->assertSame(PublicationTaskStatus::SKIPPED, $repostTask->status);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createReposts'));
    }

    public function test_create_vk_repost_job_fails_when_user_has_no_posting_rights(): void
    {
        ChannelGroup::factory()->create(['city' => City::KYZYL->value]);
        $postTask = $this->createPostTaskForCity(City::KYZYL->value);
        $vkUser = VkUser::query()->where('agent_id', $postTask->publication->offer->agent_id)->first();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $repostTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_REPOST)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $dependent = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_COMMENT)
            ->dependsOn($repostTask)
            ->create();

        $this->vkApi->noRepostRights = true;
        $job = new CreateVkRepostJob($repostTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $repostTask = $repostTask->fresh();
        $dependent = $dependent->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $repostTask->status);
        $this->assertSame('Нет групп ВКонтакте, в которых агент может сделать репост.', $repostTask->error);
        $this->assertSame(PublicationTaskStatus::WAITING, $dependent->status);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createReposts'));
        $this->assertNotNull($vkUser);
    }

    public function test_create_vk_stories_job_success(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $postTask = $this->createPostTask();
        OfferImage::factory()->create([
            'offer_id' => $postTask->publication->offer_id,
            'original_url' => base_path('storage/app/assets/images/vkstory.png'),
        ]);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $storyTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->storiesPostResponse = ['count' => 1];

        $job = new CreateVkStoriesJob($storyTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $storyTask->status);
    }

    public function test_create_vk_stories_job_skips_when_offer_has_no_photo(): void
    {
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $storyTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkStoriesJob($storyTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $storyTask->status);
        $this->assertStringContainsString('нет фото', (string) $storyTask->error);
        $this->assertStringNotContainsString('Undefined variable', (string) $storyTask->error);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn (array $call): bool => $call['method'] === 'storiesPost'));
    }

    public function test_create_vk_stories_job_fails_when_save_count_is_zero_without_token(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $postTask = $this->createPostTask();
        OfferImage::factory()->create([
            'offer_id' => $postTask->publication->offer_id,
            'original_url' => base_path('storage/app/assets/images/vkstory.png'),
        ]);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $storyTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->storiesPostResponse = [
            'count' => 0,
            'access_token' => 'secret-token',
        ];

        $job = new CreateVkStoriesJob($storyTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $storyTask->status);
        $this->assertStringContainsString('count = 0', (string) $storyTask->error);
        $this->assertStringNotContainsString('secret-token', (string) $storyTask->error);
    }

    public function test_create_vk_stories_job_succeeds_when_items_present_without_count(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $postTask = $this->createPostTask();
        OfferImage::factory()->create([
            'offer_id' => $postTask->publication->offer_id,
            'original_url' => base_path('storage/app/assets/images/vkstory.png'),
        ]);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $storyTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->storiesPostResponse = [
            'items' => [['id' => 42]],
        ];

        $job = new CreateVkStoriesJob($storyTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $storyTask->status);
    }

    public function test_create_vk_stories_job_fails_when_wall_post_deleted(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $postTask = $this->createPostTask();
        OfferImage::factory()->create([
            'offer_id' => $postTask->publication->offer_id,
            'original_url' => base_path('storage/app/assets/images/vkstory.png'),
        ]);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $storyTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->wallPostExistsResult = false;

        $job = new CreateVkStoriesJob($storyTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $storyTask->status);
        $this->assertStringContainsString('удалён', (string) $storyTask->error);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn (array $call): bool => $call['method'] === 'storiesPost'));
    }

    public function test_container_resolves_comment_and_like_jobs(): void
    {
        $commentJob = $this->app->make(CreateVkCommentJob::class, ['taskId' => 1]);
        $likeJob = $this->app->make(CreateVkLikeJob::class, ['taskId' => 1]);

        $this->assertInstanceOf(CreateVkCommentJob::class, $commentJob);
        $this->assertInstanceOf(CreateVkLikeJob::class, $likeJob);
        $this->assertInstanceOf(CommentTextProvider::class, $this->app->make(CommentTextProvider::class));
        $this->assertInstanceOf(VkApiService::class, $this->app->make(VkApiService::class));

        foreach ([CreateVkCommentJob::class, CreateVkLikeJob::class] as $jobClass) {
            $method = new \ReflectionMethod($jobClass, 'handle');
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (! $type instanceof \ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }

                $this->assertInstanceOf($type->getName(), $this->app->make($type->getName()));
            }
        }
    }

    public function test_create_vk_comment_job_success(): void
    {
        $postTask = $this->createPostTask();
        $url = 'https://kyzyl.brokerplus.ru/prodazha-kvartir/53226';
        $postTask->publication->offer->update(['payload' => ['url' => $url]]);
        StandardComment::query()->delete();
        StandardComment::query()->create(['body' => 'Подробнее: {{site_url}}']);

        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $commentTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_COMMENT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkCommentJob($commentTask->id);

        $vkApi = $this->partialMock(FakeVkApiService::class);
        $vkApi->shouldReceive('createComment')
            ->once()
            ->with((int) $post->owner_id, (int) $post->post_id, 'Подробнее: '.$url)
            ->andReturn(['comment_id' => 123]);

        $job->handle($vkApi, ...$this->commentJobDependencies());

        $commentTask = $commentTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $commentTask->status);
        $this->assertNotNull($commentTask->external_id);
    }

    public function test_create_vk_like_job_success(): void
    {
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $likeTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_LIKE)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkLikeJob($likeTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $likeTask = $likeTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $likeTask->status);
    }

    public function test_create_vk_like_job_fails_when_no_token(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id, 'vk_token' => '']);
        $publication = Publication::factory()->forOffer($offer)->create();

        $postTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_POST)
            ->withStatus(PublicationTaskStatus::SUCCESS)
            ->create();

        $post = VkWallPost::factory()->forOffer($offer->id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id]);

        $likeTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_LIKE)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkLikeJob($likeTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $likeTask = $likeTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $likeTask->status);
        $this->assertStringContainsString('подключить ВКонтакте', $likeTask->error ?? '');
    }

    public function test_create_vk_like_job_sets_failed_on_vk_api_exception(): void
    {
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $likeTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_LIKE)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->setFailNext('VKApiException', 'VK like error');

        $job = new CreateVkLikeJob($likeTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $likeTask = $likeTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $likeTask->status);
        $this->assertSame('VK like error', $likeTask->error);
    }

    public function test_create_vk_loop_story_job_creates_loop_story_record(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $postTask = $this->createPostTask();
        OfferImage::factory()->create([
            'offer_id' => $postTask->publication->offer_id,
            'original_url' => base_path('storage/app/assets/images/vkstory.png'),
        ]);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $loopTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_LOOP_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->storiesPostResponse = ['count' => 1];

        $job = new CreateVkLoopStoryJob($loopTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $loopTask = $loopTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $loopTask->status);
        $this->assertDatabaseHas('vk_loop_stories', [
            'offer_id' => $postTask->publication->offer_id,
            'is_active' => true,
        ]);
    }

    public function test_end_vk_loop_story_job_deactivates_loop_story(): void
    {
        $offer = Offer::factory()->create();
        $publication = Publication::factory()->forOffer($offer)->create();
        $loopStory = VkLoopStory::factory()->create([
            'offer_id' => $offer->id,
            'task_id' => PublicationTask::factory()->for($publication)->ofType(PublicationTaskType::VK_LOOP_STORY),
            'is_active' => true,
        ]);

        $postTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_POST)
            ->withStatus(PublicationTaskStatus::SUCCESS)
            ->create();
        $post = VkWallPost::factory()->forOffer($offer->id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id]);

        $task = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_END_LOOP_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new EndVkLoopStoryJob($task->id);

        $job->handle();

        $task = $task->fresh();
        $loopStory = $loopStory->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $task->status);
        $this->assertFalse($loopStory->is_active);
    }

    public function test_create_vk_product_job_success(): void
    {
        ChannelGroup::factory()->count(2)->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkProductJob($productTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $productTask->status);
        $this->assertDatabaseCount('vk_products', 2);

        $uploadCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'uploadMarketPhoto');
        $batchCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createProductsBatch');

        $this->assertCount(2, $uploadCalls);
        $this->assertCount(2, $batchCalls);
    }

    public function test_edit_vk_product_job_success(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();
        $post = VkWallPost::factory()->forOffer($offer->id)->create();
        $parentTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->withStatus(PublicationTaskStatus::SUCCESS)
            ->create();
        $parentTask->update(['external_id' => (string) $post->id]);
        VkProduct::factory()->count(2)->create([
            'offer_id' => $offer->id,
            'agent_id' => $offer->agent_id,
            'task_id' => $parentTask->id,
            'is_archived' => false,
        ]);

        $editTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_EDIT_PRODUCT)
            ->dependsOn($parentTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new EditVkProductJob($editTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $editTask = $editTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $editTask->status);

        $batchCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'editProductsBatch');
        $this->assertCount(1, $batchCalls);
    }

    public function test_edit_vk_product_job_skips_when_products_are_missing(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();
        $post = VkWallPost::factory()->forOffer($offer->id)->create();
        $parentTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->withStatus(PublicationTaskStatus::SUCCESS)
            ->create();
        $parentTask->update(['external_id' => (string) $post->id]);

        $editTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_EDIT_PRODUCT)
            ->dependsOn($parentTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new EditVkProductJob($editTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $editTask = $editTask->fresh();
        $this->assertSame(PublicationTaskStatus::SKIPPED, $editTask->status);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'editProductsBatch'));
    }

    public function test_archive_vk_product_job_success(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();
        $post = VkWallPost::factory()->forOffer($offer->id)->create();
        $parentTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->withStatus(PublicationTaskStatus::SUCCESS)
            ->create();
        $parentTask->update(['external_id' => (string) $post->id]);
        VkProduct::factory()->count(2)->create([
            'offer_id' => $offer->id,
            'agent_id' => $offer->agent_id,
            'group_id' => 100,
            'task_id' => $parentTask->id,
            'is_archived' => false,
        ]);

        $archiveTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_ARCHIVE_PRODUCT)
            ->dependsOn($parentTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new ArchiveVkProductJob($archiveTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $archiveTask = $archiveTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $archiveTask->status);
        $this->assertDatabaseMissing('vk_products', [
            'offer_id' => $offer->id,
            'is_archived' => false,
        ]);

        $batchCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'archiveProductsBatch');
        $this->assertCount(1, $batchCalls);
    }

    public function test_archive_vk_product_job_no_op_when_no_products(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();
        $post = VkWallPost::factory()->forOffer($offer->id)->create();
        $parentTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->withStatus(PublicationTaskStatus::SUCCESS)
            ->create();
        $parentTask->update(['external_id' => (string) $post->id]);
        $archiveTask = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_ARCHIVE_PRODUCT)
            ->dependsOn($parentTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new ArchiveVkProductJob($archiveTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $archiveTask = $archiveTask->fresh();
        $this->assertSame(PublicationTaskStatus::SKIPPED, $archiveTask->status);
    }

    public function test_create_vk_product_job_chunks_large_group_lists(): void
    {
        ChannelGroup::factory()->count(30)->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkProductJob($productTask->id);

        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $productTask->status);
        $this->assertDatabaseCount('vk_products', 30);

        $batchCalls = array_values(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createProductsBatch'));
        $this->assertCount(30, $batchCalls);
    }

    public function test_create_vk_product_job_filters_by_city_mapping(): void
    {
        ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 2]);
        $abakanGroup = ChannelGroup::factory()->create(['city' => 1]);
        $kyzylGroup = ChannelGroup::factory()->create(['city' => 2]);
        $postTask = $this->createPostTaskForCity(2);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $productTask->status);
        $this->assertDatabaseCount('vk_products', 1);
        $this->assertDatabaseHas('vk_products', [
            'offer_id' => $postTask->publication->offer_id,
            'group_id' => $kyzylGroup->group_id,
        ]);

        $batchCalls = array_values(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createProductsBatch'));
        $this->assertCount(1, $batchCalls);
    }

    public function test_create_vk_product_job_abakan_offer_goes_to_all_groups(): void
    {
        $abakanGroup = ChannelGroup::factory()->create(['city' => City::ABAKAN->value]);
        $kyzylGroup = ChannelGroup::factory()->create(['city' => City::KYZYL->value]);
        $postTask = $this->createPostTaskForCity(City::ABAKAN->value);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $productTask->status);
        $this->assertDatabaseCount('vk_products', 2);
        $this->assertDatabaseHas('vk_products', [
            'offer_id' => $postTask->publication->offer_id,
            'group_id' => $abakanGroup->group_id,
        ]);
        $this->assertDatabaseHas('vk_products', [
            'offer_id' => $postTask->publication->offer_id,
            'group_id' => $kyzylGroup->group_id,
        ]);
    }

    public function test_create_vk_product_job_skips_when_no_groups_for_city(): void
    {
        $postTask = $this->createPostTaskForCity(City::KYZYL->value);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::SKIPPED, $productTask->status);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'createProductsBatch'));
    }

    public function test_create_vk_product_job_fails_when_zero_products_created(): void
    {
        ChannelGroup::factory()->count(2)->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->setFailNext('RuntimeException', 'Batch failed', 0, 2);

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $productTask->status);
        $this->assertDatabaseCount('vk_products', 0);
    }

    private function createUploadImagesTask(): PublicationTask
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id]);
        $publication = Publication::factory()->forOffer($offer)->create();

        return PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_UPLOAD_IMAGES)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();
    }

    public function test_upload_vk_images_job_success(): void
    {
        $task = $this->createUploadImagesTask();
        $offer = $task->publication->offer;

        OfferImage::factory()->count(3)->sequence(
            ['sort_order' => 0],
            ['sort_order' => 1],
            ['sort_order' => 2],
        )->create(['offer_id' => $offer->id, 'media_id' => null]);

        $job = new UploadVkImagesJob($task->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $task->status);

        $uploadCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'uploadWallPhoto');
        $this->assertCount(3, $uploadCalls);

        foreach ($offer->fresh()->images as $image) {
            $this->assertNotNull($image->media_id);
        }
    }

    public function test_upload_vk_images_job_no_op_when_all_uploaded(): void
    {
        $task = $this->createUploadImagesTask();
        $offer = $task->publication->offer;

        OfferImage::factory()->count(2)->sequence(
            ['sort_order' => 0, 'media_id' => 100],
            ['sort_order' => 1, 'media_id' => 101],
        )->create(['offer_id' => $offer->id, 'vk_owner_id' => $offer->agent->vkUser->vk_user_id]);

        $job = new UploadVkImagesJob($task->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::SUCCESS, $task->status);

        $uploadCalls = array_filter($this->vkApi->calls, fn ($call) => $call['method'] === 'uploadWallPhoto');
        $this->assertCount(0, $uploadCalls);
    }

    public function test_upload_vk_images_job_fails_after_max_retries(): void
    {
        $task = $this->createUploadImagesTask();
        $offer = $task->publication->offer;

        OfferImage::factory()->count(2)->sequence(
            ['sort_order' => 0],
            ['sort_order' => 1],
        )->create(['offer_id' => $offer->id, 'media_id' => null]);

        $this->vkApi->failNext = true;
        $this->vkApi->failWith = 'RuntimeException';
        $this->vkApi->failMessage = 'Upload failed';

        $job = new UploadVkImagesJob($task->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $task->status);
        $this->assertNotNull($task->error);
    }

    public function test_upload_vk_images_job_continues_after_one_photo_exhausts_its_attempts(): void
    {
        $task = $this->createUploadImagesTask();
        [$failed, $successful, $alreadySaved, $uncertain] = OfferImage::factory()->count(4)->sequence(
            ['sort_order' => 0, 'media_id' => null],
            ['sort_order' => 1, 'media_id' => null],
            ['sort_order' => 2, 'media_id' => 10, 'vk_owner_id' => $task->publication->offer->agent->vkUser->vk_user_id],
            ['sort_order' => 3, 'media_id' => null, 'vk_save_pending' => true],
        )->create(['offer_id' => $task->publication->offer_id])->all();
        $api = \Mockery::mock(FakeVkApiService::class)->makePartial();
        $api->shouldReceive('uploadWallPhoto')->times(3)->with($failed->original_url, \Mockery::type('int'), \Mockery::type('string'), true)->andReturnNull();
        $api->shouldReceive('uploadWallPhoto')->once()->with($successful->original_url, \Mockery::type('int'), \Mockery::type('string'), true)->andReturn(11);

        $job = new UploadVkImagesJob($task->id);
        foreach (range(1, 3) as $delivery) {
            $job->handle($api, ...$this->jobDependencies());
            $job = Queue::pushed(UploadVkImagesJob::class)->last();
        }

        $this->assertSame(PublicationTaskStatus::FAILED, $task->fresh()->status);
        $this->assertStringContainsString('загрузку 2 изображений', $task->fresh()->error);
        $this->assertNull($failed->fresh()->media_id);
        $this->assertSame(11, $successful->fresh()->media_id);
        $this->assertSame(10, $alreadySaved->fresh()->media_id);
        $this->assertTrue($uncertain->fresh()->vk_save_pending);
    }

    public function test_upload_vk_images_job_fails_when_no_token(): void
    {
        $offer = Offer::factory()->create();
        VkUser::factory()->create(['agent_id' => $offer->agent_id, 'vk_token' => '']);
        $publication = Publication::factory()->forOffer($offer)->create();
        $task = PublicationTask::factory()
            ->for($publication)
            ->ofType(PublicationTaskType::VK_UPLOAD_IMAGES)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $job = new UploadVkImagesJob($task->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $task->status);
        $this->assertStringContainsString('подключить ВКонтакте', $task->error ?? '');
    }

    public function test_upload_vk_images_job_defers_on_flood_control(): void
    {
        $task = $this->createUploadImagesTask();
        OfferImage::factory()->create([
            'offer_id' => $task->publication->offer_id,
            'media_id' => null,
        ]);
        $this->vkApi->setFailNext('VKApiException', 'Flood control', 9);

        $job = new UploadVkImagesJob($task->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $task = $task->fresh();
        $this->assertSame(PublicationTaskStatus::PROCESSING, $task->status);
        $this->assertNull($task->error);
        Queue::assertPushed(UploadVkImagesJob::class);
    }

    public function test_create_vk_stories_job_retries_empty_vk_error_then_fails(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $storyTask = $this->queuedStoryTask();
        $this->vkApi->setFailNext('VKApiException', '', 1, 5);

        $job = new CreateVkStoriesJob($storyTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $storyTask->status);
        $this->assertStringContainsString('код 1', (string) $storyTask->error);
        $this->assertStringContainsString('Попытки исчерпаны', (string) $storyTask->error);
        $calls = array_values(array_filter(
            $this->vkApi->calls,
            fn (array $call): bool => $call['method'] === 'storiesPost',
        ));
        $this->assertCount(5, $calls);
    }

    public function test_create_vk_stories_job_retries_http_405_then_fails(): void
    {
        if (! is_file(base_path('storage/app/assets/images/vkstory.png'))
            || ! is_file(base_path('storage/app/assets/fonts/ProximaNova.ttf'))) {
            $this->markTestSkipped('Нет файлов шаблона истории');
        }

        $storyTask = $this->queuedStoryTask();
        $this->vkApi->setFailNext('RuntimeException', 'Invalid http status: 405', 0, 5);

        $job = new CreateVkStoriesJob($storyTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $storyTask = $storyTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $storyTask->status);
        $this->assertStringContainsString('405', (string) $storyTask->error);
        $this->assertStringContainsString('Попытки исчерпаны', (string) $storyTask->error);
    }

    public function test_create_vk_product_job_fails_without_main_photo(): void
    {
        ChannelGroup::factory()->count(2)->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);
        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->marketPhotoIdsSequence = [[], []];

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $productTask->status);
        $this->assertStringContainsString('главного фото', (string) $productTask->error);
        $this->assertStringContainsString('повторить', (string) $productTask->error);
        $this->assertEmpty(array_filter($this->vkApi->calls, fn (array $call): bool => $call['method'] === 'createProductsBatch'));
        $this->assertDatabaseCount('vk_products', 0);
    }

    public function test_create_vk_product_job_fails_when_only_some_groups_have_no_photo(): void
    {
        ChannelGroup::factory()->count(2)->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);
        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->marketPhotoIdsSequence = [[501], []];

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::FAILED, $productTask->status);
        $this->assertDatabaseCount('vk_products', 1);
        $batchCalls = array_values(array_filter(
            $this->vkApi->calls,
            fn (array $call): bool => $call['method'] === 'createProductsBatch',
        ));
        $this->assertCount(1, $batchCalls);
    }

    public function test_create_vk_product_job_defers_on_flood_control(): void
    {
        ChannelGroup::factory()->create();
        $postTask = $this->createPostTask();
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);
        $productTask = PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_CREATE_PRODUCT)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();

        $this->vkApi->setFailNext('VKApiException', 'Flood control', 9);

        $job = new CreateVkProductJob($productTask->id);
        $job->handle($this->vkApi, ...$this->jobDependencies());

        $productTask = $productTask->fresh();
        $this->assertSame(PublicationTaskStatus::PROCESSING, $productTask->status);
        $this->assertNull($productTask->error);
        Queue::assertPushed(CreateVkProductJob::class);
        $this->assertDatabaseCount('vk_products', 0);
    }

    private function queuedStoryTask(): PublicationTask
    {
        $postTask = $this->createPostTask();
        OfferImage::factory()->create([
            'offer_id' => $postTask->publication->offer_id,
            'original_url' => base_path('storage/app/assets/images/vkstory.png'),
        ]);
        $post = VkWallPost::factory()->forOffer($postTask->publication->offer_id)->forTask($postTask->id)->create();
        $postTask->update(['external_id' => (string) $post->id, 'status' => PublicationTaskStatus::SUCCESS]);

        return PublicationTask::factory()
            ->for($postTask->publication)
            ->ofType(PublicationTaskType::VK_STORY)
            ->dependsOn($postTask)
            ->withStatus(PublicationTaskStatus::QUEUED)
            ->create();
    }
}
