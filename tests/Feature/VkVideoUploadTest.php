<?php

declare(strict_types=1);

use App\Actions\RetryOfferFailedTasksAction;
use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Jobs\AttachVkVideoJob;
use App\Jobs\CheckPublicationVideosJob;
use App\Jobs\DeleteVideosFromArchivePost;
use App\Jobs\UploadPublicationVideoJob;
use App\Jobs\UploadVkVideoJob;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Scenarios\TaskDispatcher;
use App\Services\Ok\AgentOkAuthorization;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\Video\ProcessVkVideo;
use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoSettings;
use App\Services\Vk\Video\VkVideoTransport;
use App\Services\Vk\VkApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->queueManager = Queue::getFacadeRoot();
    Queue::fake()->except([CallQueuedListener::class]);
    Http::preventStrayRequests();
    $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'vk-video-test-'.Str::uuid();
    config(['vk-video.directory' => $directory]);
    app(VkVideoSettings::class)->save(true, false);
    $this->agent = Agent::factory()->create(['id' => 52, 'phone' => '79990000052']);
    $this->vk = VkUser::factory()->for($this->agent)->create(['vk_user_id' => 55552, 'vk_token' => 'synthetic-52']);
    $this->transport = Mockery::mock(VkVideoTransport::class);
    $this->app->instance(VkVideoTransport::class, $this->transport);
    $this->url = 'https://abakan.brokerplus.ru/media/photo-reel/54366/test.mp4?signature=synthetic';
    $this->uploadUrl = 'https://upload.vk.com/video?secret=synthetic';
    $this->fixture = file_get_contents(base_path('tests/Fixtures/vk-video.mp4'));
    $this->offerData = [
        'id' => 54366, 'code' => '219-99261231', 'url' => 'https://abakan.brokerplus.ru/arenda-kvartir/219-99261231',
        'agent' => ['phone' => '+'.$this->agent->phone],
        'location' => ['city' => 'Абакан', 'address' => 'ул. Пушкина, 164'],
        'deal' => 'сдача', 'category' => 'квартира', 'price' => 32000, 'status' => 'актив', 'stage' => 3,
        'rooms' => 2, 'floor' => null, 'floors' => 5, 'totalArea' => '45.0', 'kitchenArea' => 6,
        'livingArea' => 20, 'ceilingHeight' => 2.8, 'deposit' => null, 'commission' => null,
        'videos' => null, 'photos' => [], 'panoramaReels' => [],
        'clipDownloadUrl' => null, 'horizontalVideoDownloadUrl' => null, 'originalReelDownloadUrl' => null,
        'originalOverviewDownloadUrl' => null, 'photoReelDownloadUrl' => null,
    ];
    $this->withToken(config('app.api_key'));
});

afterEach(function (): void {
    File::deleteDirectory(config('vk-video.directory'));
});

it('enqueues video checks only after the post succeeds and other publication work finishes', function (): void {
    $data = array_replace($this->offerData, [
        'clipDownloadUrl' => $this->url,
        'horizontalVideoDownloadUrl' => $this->url.'&second=1',
        'photoReelDownloadUrl' => $this->url,
    ]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    $publication = Offer::sole()->publication;
    $post = $publication->tasks()->where('type', PublicationTaskType::VK_POST)->sole();
    $check = $publication->tasks()->where('type', PublicationTaskType::VK_CHECK_VIDEOS)->sole();
    expect($check->dependent_task_id)->toBe($post->id);
    Queue::assertNotPushed(CheckPublicationVideosJob::class);
    $this->assertDatabaseCount('vk_video_uploads', 0);

    $post->update(['status' => 'success']);
    app(TaskDispatcher::class)->dispatch($publication->id);
    Queue::assertNotPushed(CheckPublicationVideosJob::class);

    finishVkVideoChecks();
    Queue::assertPushed(CheckPublicationVideosJob::class, 1);
    $children = $publication->tasks()->where('type', PublicationTaskType::VK_UPLOAD_VIDEO)->orderBy('id')->get();
    expect($children)->toHaveCount(2)
        ->and($children->pluck('dependent_task_id')->all())->toBe([$check->id, $check->id])
        ->and($children->map(fn ($task) => $task->status->value)->all())->toBe(['queued', 'waiting']);
    Queue::assertPushed(UploadPublicationVideoJob::class, 1);

    $legacy = new UploadVkVideoJob($children[1]->result['upload_id']);
    app()->call([unserialize(serialize($legacy)), 'handle']);
    Queue::assertPushed(UploadPublicationVideoJob::class, 1);

    foreach ($children as $index => $child) {
        $videoId = 192 + $index;
        $uploadId = $child->result['upload_id'];
        $address = $this->uploadUrl.'&video='.$videoId;
        $source = Crypt::decryptString(DB::table('vk_video_uploads')->find($uploadId)->source_url);
        $this->transport->shouldReceive('download')->once()->with($source, Mockery::type('string'), config('vk-video.max_bytes'))
            ->andReturnUsing(fn ($url, $path) => file_put_contents($path, $this->fixture));
        $this->transport->shouldReceive('checkAccess')->twice()->with('synthetic-52', 55552);
        $this->transport->shouldReceive('reserve')->once()->with('synthetic-52', $uploadId)
            ->andReturn(['owner_id' => 55552, 'video_id' => $videoId, 'upload_url' => $address]);
        $this->transport->shouldReceive('transfer')->once()->with($address, Mockery::type('string'))
            ->andReturn(['video_id' => $videoId, 'size' => strlen($this->fixture)]);
        $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, $videoId)
            ->andReturn(array_replace(playableVkVideo(), ['id' => $videoId]));

        $job = Queue::pushed(UploadPublicationVideoJob::class)->last();
        foreach (['ready', 'reserved', 'confirming', 'cleanup', 'complete'] as $phase) {
            app()->call([$job, 'handle']);
            expect(DB::table('vk_video_uploads')->find($uploadId)->phase)->toBe($phase);
            if ($index === 0 && $phase !== 'complete') {
                expect($children[1]->fresh()->status->value)->toBe('waiting');
                Queue::assertPushed(UploadPublicationVideoJob::class, 1);
            }
            $this->travel(61)->seconds();
        }
        expect($child->fresh()->status->value)->toBe('success')
            ->and($child->fresh()->external_id)->toBe((string) $videoId);
    }
    Queue::assertPushed(UploadPublicationVideoJob::class, 2);
});

it('uploads both webhook videos without editing the post and shares uploads only within an agent', function (): void {
    $sources = [
        'clipDownloadUrl' => 'https://abakan.brokerplus.ru/media/video/b3fb9c4fbc132015c9d1882bfa98fa42b22a747e0b0bd44556973d097312532b.mp4',
        'horizontalVideoDownloadUrl' => 'https://abakan.brokerplus.ru/media/video/b8bbddf334f31477b04e711ebb4fab93a23468d5ce53fa0cdaf612885f9026e0.mp4',
    ];
    $data = array_replace($this->offerData, $sources, [
        'id' => 53663, 'code' => '419-193',
        'photos' => array_map(fn (int $id) => ['url' => "https://abakan.brokerplus.ru/images/test-{$id}.jpg", 'type' => 'интерьер'], range(1, 10)),
    ]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    $offer = Offer::sole();
    $task = $offer->publication->tasks()->where('type', PublicationTaskType::VK_POST->value)->sole();
    VkWallPost::create(['offer_id' => $offer->id, 'task_id' => $task->id, 'owner_id' => 55552, 'post_id' => 42]);

    $uploads = DB::table('vk_video_uploads')->orderBy('id')->get();
    expect($uploads->map(fn (object $row) => Crypt::decryptString($row->source_url))->all())->toEqualCanonicalizing(array_values($sources));
    $processor = app(ProcessVkVideo::class);
    $this->transport->shouldReceive('checkAccess')->times(4)->with('synthetic-52', 55552);
    foreach ($uploads as $index => $upload) {
        $video = 192 + $index;
        $address = $this->uploadUrl.'&video='.$video;
        $this->transport->shouldReceive('download')->once()->with(Crypt::decryptString($upload->source_url), Mockery::type('string'), config('vk-video.max_bytes'))
            ->andReturnUsing(fn ($url, $part) => file_put_contents($part, $this->fixture));
        $this->transport->shouldReceive('reserve')->once()->with('synthetic-52', (int) $upload->id)
            ->andReturn(['owner_id' => 55552, 'video_id' => $video, 'upload_url' => $address]);
        $this->transport->shouldReceive('transfer')->once()->with($address, Mockery::type('string'))
            ->andReturn(['video_id' => $video, 'size' => strlen($this->fixture)]);
        $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, $video)
            ->andReturn(array_replace(playableVkVideo(), ['id' => $video]));
        foreach (['ready', 'reserved', 'confirming', 'cleanup', 'complete'] as $phase) {
            $processor->execute($upload->id);
            expect(DB::table('vk_video_uploads')->where('id', $upload->id)->value('phase'))->toBe($phase);
            $this->travel(61)->seconds();
        }
    }
    $this->assertDatabaseCount('vk_post_videos', 0);
    Queue::assertNotPushed(AttachVkVideoJob::class);

    $this->postJson('/offer', ['offers' => [$data, array_replace($data, ['id' => 53664, 'code' => '419-194'])]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_uploads', 2);
    expect(DB::table('vk_video_sources')->distinct()->count('offer_id'))->toBe(2);

    $second = Agent::factory()->create(['phone' => '79990000053']);
    VkUser::factory()->for($second)->create(['vk_user_id' => 55553, 'vk_token' => 'synthetic-53']);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['agent' => ['phone' => '+'.$second->phone]])]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_uploads', 4);
    $secondUploads = DB::table('vk_video_uploads')->where('agent_id', $second->id)->where('owner_id', 55553)->get();
    expect($secondUploads)->toHaveCount(2);
    $this->transport->shouldReceive('checkAccess')->times(4)->with('synthetic-53', 55553);
    foreach ($secondUploads as $index => $upload) {
        $video = 292 + $index;
        $address = $this->uploadUrl.'&video='.$video;
        $this->transport->shouldReceive('download')->once()->with(Crypt::decryptString($upload->source_url), Mockery::type('string'), config('vk-video.max_bytes'))
            ->andReturnUsing(fn ($url, $part) => file_put_contents($part, $this->fixture));
        $this->transport->shouldReceive('reserve')->once()->with('synthetic-53', (int) $upload->id)
            ->andReturn(['owner_id' => 55553, 'video_id' => $video, 'upload_url' => $address]);
        $this->transport->shouldReceive('transfer')->once()->with($address, Mockery::type('string'))
            ->andReturn(['video_id' => $video, 'size' => strlen($this->fixture)]);
        $this->transport->shouldReceive('lookup')->once()->with('synthetic-53', 55553, $video)
            ->andReturn(array_replace(playableVkVideo(), ['owner_id' => 55553, 'id' => $video]));
        foreach (range(1, 5) as $step) {
            $processor->execute($upload->id);
            $this->travel(61)->seconds();
        }
        expect(DB::table('vk_video_uploads')->where('id', $upload->id)->value('phase'))->toBe('complete');
    }
});

function videoWork(): object
{
    return DB::table('vk_video_uploads')->sole();
}

function finishVkVideoChecks(): void
{
    $checks = PublicationTask::where('type', PublicationTaskType::VK_CHECK_VIDEOS)
        ->whereIn('status', ['waiting', 'pending', 'queued'])->get();
    foreach ($checks as $check) {
        $check->publication->tasks()->where('id', '!=', $check->id)
            ->whereIn('status', ['waiting', 'pending', 'queued'])->update(['status' => 'success']);
        app(TaskDispatcher::class)->dispatch($check->publication_id);
        app()->call([new CheckPublicationVideosJob($check->id), 'handle']);
    }
}

function videoStep(): void
{
    app(ProcessVkVideo::class)->execute(videoWork()->id);
}

function expectVideoTransfer(TestCase $test, bool $lostResponse = false): void
{
    $test->transport->shouldReceive('download')->once()->with($test->url, Mockery::type('string'), config('vk-video.max_bytes'))
        ->andReturnUsing(function (string $url, string $part) use ($test): int {
            return file_put_contents($part, $test->fixture);
        });
    $test->transport->shouldReceive('checkAccess')->twice()->with('synthetic-52', 55552);
    $test->transport->shouldReceive('reserve')->once()->with('synthetic-52', Mockery::type('int'))->andReturn([
        'owner_id' => 55552, 'video_id' => 192, 'upload_url' => $test->uploadUrl,
    ]);
    $test->transport->shouldReceive('transfer')->once()->with($test->uploadUrl, Mockery::type('string'))
        ->andReturnUsing(function (string $url, string $path) use ($test, $lostResponse): array {
            expect(file_get_contents($path))->toBe($test->fixture)
                ->and(videoWork()->phase)->toBe('transferring');
            if ($lostResponse) {
                throw new VideoOperationFailed('transfer_response_missing');
            }

            return ['video_id' => 192, 'size' => strlen($test->fixture)];
        });
}

function playableVkVideo(): array
{
    return ['id' => 192, 'owner_id' => 55552, 'duration' => 2, 'player' => 'https://vk.com/video_ext.php'];
}

it('retries only proven pre-send failures with the same allocation and stops at three sends', function (bool $thirdSucceeds): void {
    $this->freezeSecond();
    $data = array_replace($this->offerData, ['clipDownloadUrl' => $this->url]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    $this->transport->shouldReceive('download')->once()->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    $this->transport->shouldReceive('checkAccess')->times(4)->with('synthetic-52', 55552);
    $this->transport->shouldReceive('reserve')->once()->andReturn([
        'owner_id' => 55552, 'video_id' => 192, 'upload_url' => $this->uploadUrl,
    ]);
    $sends = 0;
    $this->transport->shouldReceive('transfer')->times(3)->with($this->uploadUrl, Mockery::type('string'))
        ->andReturnUsing(function () use (&$sends, $thirdSucceeds): array {
            expect(videoWork()->upload_url)->toBeNull()->and((int) videoWork()->video_id)->toBe(192);
            if (++$sends < 3 || ! $thirdSucceeds) {
                throw new VideoOperationFailed('transfer_not_started', true);
            }

            return ['video_id' => 192, 'size' => strlen($this->fixture)];
        });

    videoStep();
    expect(videoWork()->phase)->toBe('ready');
    videoStep();
    expect(videoWork()->phase)->toBe('reserved');
    foreach ([60, 180] as $attempt => $delay) {
        $next = now()->addSeconds($delay)->toDateTimeString();
        videoStep();
        $row = videoWork();
        expect($row->phase)->toBe('reserved')->and($row->next_at)->toBe($next)
            ->and((int) $row->attempts)->toBe($attempt + 1)
            ->and(Crypt::decryptString($row->upload_url))->toBe($this->uploadUrl);
        $this->travel($delay + 1)->seconds();
    }

    videoStep();
    expect(videoWork()->phase)->toBe($thirdSucceeds ? 'confirming' : 'review')
        ->and(videoWork()->upload_url)->toBeNull();
    if (! $thirdSucceeds) {
        expect(videoWork()->error_code)->toBe('transfer_attempts_exhausted')->and(videoWork()->next_at)->toBeNull();
    }
})->with([true, false]);

it('plans, transfers, confirms and cleans each supported video source independently', function (string $field): void {
    $data = array_replace($this->offerData, [$field => $field === 'panoramaReels'
        ? [['title' => 'Обзор', 'downloadUrl' => $this->url]]
        : $this->url]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();

    $offer = Offer::sole();
    expect($offer->publication->scenario)->toBe(ScenarioType::RENT)
        ->and($offer->payload['videos'])->toBe([$this->url]);
    $source = DB::table('vk_video_sources')->sole();
    expect($source->field)->toBe($field)
        ->and($source->title)->toBe($field === 'panoramaReels' ? 'Обзор' : null)
        ->and((int) $source->offer_id)->toBe($offer->id);
    $work = videoWork();
    expect((int) $work->owner_id)->toBe(55552)
        ->and($work->source_url)->not->toContain('synthetic');
    Queue::assertPushed(UploadPublicationVideoJob::class, 1);
    expectVideoTransfer($this);
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(playableVkVideo());

    foreach (['ready', 'reserved', 'confirming', 'cleanup', 'complete'] as $phase) {
        videoStep();
        expect(videoWork()->phase)->toBe($phase);
        $this->travel(61)->seconds();
    }

    expect(videoWork()->video_id)->toEqual(192)->and(videoWork()->confirmed_at)->not->toBeNull()
        ->and(File::files(config('vk-video.directory')))->toBe([]);
    $this->assertDatabaseCount('publications', 1);
})->with([
    'clipDownloadUrl', 'horizontalVideoDownloadUrl', 'originalReelDownloadUrl', 'originalOverviewDownloadUrl',
    'photoReelDownloadUrl', 'panoramaReels',
]);

it('deduplicates across fields and accepted snapshots while preserving occurrences', function (): void {
    $data = $this->offerData;
    foreach (['clipDownloadUrl', 'horizontalVideoDownloadUrl', 'originalReelDownloadUrl',
        'originalOverviewDownloadUrl', 'photoReelDownloadUrl'] as $field) {
        $data[$field] = $this->url;
    }
    $data['panoramaReels'] = [['title' => 'Обзор', 'downloadUrl' => $this->url]];
    $this->postJson('/offer', ['offers' => [$data, $data]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_sources', 6);

    DB::table('vk_video_uploads')->update(['phase' => 'complete', 'next_at' => null, 'video_id' => 192, 'confirmed_at' => now()]);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['price' => 19000])]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_uploads', 1);
    $this->assertDatabaseCount('vk_video_sources', 12);
    expect(videoWork()->phase)->toBe('complete');
    Queue::assertPushed(UploadPublicationVideoJob::class, 2);
});

it('reconciles a lost upload response before cleanup', function (array $readyVideo): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    $work = videoWork();

    expectVideoTransfer($this, lostResponse: true);
    $this->transport->shouldReceive('lookup')->twice()->with('synthetic-52', 55552, 192)
        ->andReturn(array_replace($readyVideo, ['processing' => 1]), $readyVideo);
    foreach (['ready', 'reserved', 'transferring', 'transferring', 'cleanup'] as $phase) {
        videoStep();
        expect(videoWork()->phase)->toBe($phase);
        $this->travel(61)->seconds();
    }
    DB::table('vk_video_recipients')->insert(['upload_id' => $work->id, 'channel' => 'test']);
    $file = File::files(config('vk-video.directory'))[0]->getPathname();
    videoStep();
    expect(is_file($file))->toBeTrue();
    DB::table('vk_video_recipients')->where('channel', 'test')->update(['confirmed_at' => now()]);
    $this->travel(6)->minutes();
    videoStep();
    expect(is_file($file))->toBeFalse();
})->with([
    'regular video' => [fn () => playableVkVideo()],
    'clip without a player URL' => [[
        'id' => 192, 'owner_id' => 55552, 'duration' => 64, 'type' => 'short_video',
        'short_video_info' => ['repeat' => true],
        'privacy_view' => ['category' => 'all', 'is_enabled' => true, 'owners' => []],
    ]],
]);

it('cancels the old assignment before sending to a changed account', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    $this->vk->update(['vk_user_id' => 55553]);
    videoStep();
    expect(videoWork()->phase)->toBe('cancelled')->and(videoWork()->error_code)->toBe('assignment_or_access_changed');
});

it('stops after the worker disappeared during reservation', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    DB::table('vk_video_uploads')->update(['phase' => 'reserving', 'lease_until' => now()->addMinute()]);
    Queue::assertPushed(UploadPublicationVideoJob::class, 1);
    $this->travel(2)->minutes();
    videoStep();
    expect(videoWork()->phase)->toBe('review')->and(videoWork()->error_code)->toBe('reservation_outcome_unknown');
});

it('makes one independent work item per distinct signed URL including legacy nested links', function (): void {
    $data = $this->offerData;
    $fields = ['clipDownloadUrl', 'horizontalVideoDownloadUrl', 'originalReelDownloadUrl',
        'originalOverviewDownloadUrl', 'photoReelDownloadUrl'];
    foreach ($fields as $index => $field) {
        $data[$field] = $this->url.'&variant='.$index;
    }
    $data['panoramaReels'] = [
        ['title' => 'Обзор 1', 'downloadUrl' => $this->url],
        ['title' => 'Обзор 2', 'downloadUrl' => $data['clipDownloadUrl']],
    ];
    $data['videos'] = [$this->url, ['url' => $data['clipDownloadUrl'], 'downloadUrl' => $data['horizontalVideoDownloadUrl']]];
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();

    $this->assertDatabaseCount('vk_video_uploads', 6);
    $this->assertDatabaseCount('vk_video_sources', 10);
    expect(DB::table('vk_video_sources')->where('field', 'videos')->orderBy('occurrence')->pluck('link_key')->all())
        ->toBe([null, 'url', 'downloadUrl']);
    $this->transport->shouldReceive('download')->times(6)->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    $this->transport->shouldReceive('checkAccess')->times(12)->with('synthetic-52', 55552);
    $this->transport->shouldReceive('reserve')->times(6)->andReturnUsing(fn (string $token, int $id): array => [
        'owner_id' => 55552, 'video_id' => $id + 192, 'upload_url' => $this->uploadUrl.'&work='.$id,
    ]);
    $this->transport->shouldReceive('transfer')->times(6)->andReturnUsing(function (string $url, string $path): array {
        expect(file_get_contents($path))->toBe($this->fixture);
        $id = (int) substr($url, strrpos($url, '=') + 1);

        return ['video_id' => $id + 192, 'size' => strlen($this->fixture)];
    });
    $this->transport->shouldReceive('lookup')->times(6)->andReturnUsing(
        fn (string $token, int $owner, int $video): array => array_replace(playableVkVideo(), ['id' => $video]),
    );

    foreach (DB::table('vk_video_uploads')->pluck('id') as $id) {
        foreach (range(1, 5) as $step) {
            app(ProcessVkVideo::class)->execute($id);
            $this->travel(61)->seconds();
        }
    }

    expect(DB::table('vk_video_uploads')->where('phase', 'complete')->count())->toBe(6);
    expect(File::files(config('vk-video.directory')))->toBe([]);
});

it('does not enroll a draft, a late duplicate, an internal plan or a disabled channel', function (): void {
    $data = $this->offerData;
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_uploads', 0);
    $data['photos'] = [['url' => 'https://abakan.brokerplus.ru/photo.jpg', 'type' => 'интерьер']];
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    $data['photoReelDownloadUrl'] = $this->url;
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    $this->postJson('/offer', ['offers' => [array_replace($data, ['status' => 'снято'])]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_uploads', 0);

    config(['posting.channels.vk.enabled' => false]);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['code' => '219-99261232'])]])->assertOk();
    finishVkVideoChecks();
    $this->assertDatabaseCount('vk_video_uploads', 0);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['panoramaReels' => null])]])->assertUnprocessable();
});

it('does not steal an active video lease', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    $id = videoWork()->id;
    $this->transport->shouldReceive('download')->once()->andReturnUsing(function (string $url, string $path) use ($id): int {
        app(ProcessVkVideo::class)->execute($id);

        return file_put_contents($path, $this->fixture);
    });
    Queue::assertPushed(UploadPublicationVideoJob::class, 1);
    $this->travel(16)->minutes();
    videoStep();
    expect(videoWork()->phase)->toBe('ready');
});

it('keeps the original video id and file when confirmation times out', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    expectVideoTransfer($this, lostResponse: true);
    for ($step = 0; $step < 3; $step++) {
        videoStep();
    }
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(null);
    $this->travel(121)->minutes();
    videoStep();
    expect(videoWork()->phase)->toBe('review')
        ->and(videoWork()->video_id)->toEqual(192)
        ->and(File::files(config('vk-video.directory')))->toHaveCount(1);

    app(ProcessVkVideo::class)->execute(videoWork()->id);
    expect(videoWork()->phase)->toBe('review');
});

it('recovers after the receipt transaction rolls back without sending the bytes again', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    expectVideoTransfer($this);
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(playableVkVideo());
    videoStep();
    videoStep();

    $failOnce = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failOnce): void {
        if ($failOnce && str_starts_with($sql, 'update "vk_video_uploads"') && in_array('confirming', $bindings, true)) {
            $failOnce = false;
            throw new RuntimeException('simulated_write_failure');
        }
    });
    expect(fn () => app(ProcessVkVideo::class)->execute(videoWork()->id))->toThrow(RuntimeException::class, 'simulated_write_failure');
    expect(videoWork()->phase)->toBe('transferring');
    $this->travel(4)->minutes();
    videoStep();
    expect(videoWork()->phase)->toBe('cleanup');
    videoStep();
    expect(videoWork()->phase)->toBe('complete');
});

it('stops before transfer when video access is revoked after reservation', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    $this->transport->shouldReceive('download')->once()->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    $this->transport->shouldReceive('checkAccess')->once()->with('synthetic-52', 55552);
    $this->transport->shouldReceive('reserve')->once()->with('synthetic-52', Mockery::type('int'))->andReturn([
        'owner_id' => 55552, 'video_id' => 192, 'upload_url' => $this->uploadUrl,
    ]);
    $this->transport->shouldReceive('checkAccess')->once()->with('synthetic-52', 55552)
        ->andThrow(new VideoOperationFailed('video_permission_missing'));
    videoStep();
    videoStep();
    videoStep();

    expect(videoWork()->phase)->toBe('review')
        ->and(videoWork()->error_code)->toBe('video_permission_missing')
        ->and(File::files(config('vk-video.directory')))->toHaveCount(1);
    $this->artisan('vk:review-video', ['id' => videoWork()->id, '--recheck' => true])->assertFailed();
});

it('restores a lost file without reserving another VK video', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    expectVideoTransfer($this);
    $this->transport->shouldReceive('download')->once()->with($this->url, Mockery::type('string'), config('vk-video.max_bytes'))
        ->andReturnUsing(fn (string $url, string $part): int => file_put_contents($part, $this->fixture));
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(playableVkVideo());

    videoStep();
    videoStep();
    File::delete(File::files(config('vk-video.directory'))[0]->getPathname());
    foreach (['reserved', 'confirming', 'cleanup', 'complete'] as $phase) {
        videoStep();
        expect(videoWork()->phase)->toBe($phase)->and(videoWork()->video_id)->toEqual(192);
        $this->travel(61)->seconds();
    }
    expect(File::files(config('vk-video.directory')))->toBe([]);
});

it('preserves a legacy reservation without an upload address for manual review', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['clipDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    DB::table('vk_video_uploads')->update([
        'phase' => 'review', 'error_code' => 'reserved_file_missing', 'video_id' => 192, 'next_at' => null,
    ]);
    $this->transport->shouldNotReceive('reserve', 'download', 'transfer');
    videoStep();
    expect(videoWork()->phase)->toBe('review')->and(videoWork()->video_id)->toBe(192);
});

it('requires a successful post even when the processor is called directly', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['clipDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    DB::table('publication_tasks')->where('type', PublicationTaskType::VK_POST->value)->update(['status' => 'failed']);
    $this->transport->shouldNotReceive('download', 'reserve', 'transfer');
    videoStep();
    expect(videoWork()->phase)->toBe('cancelled');
});

it('parks a queued upload until recovery and finishes cleanup during a pause', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['clipDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    $settings = app(VkVideoSettings::class);
    $task = Offer::sole()->publication->tasks()->where('type', PublicationTaskType::VK_UPLOAD_VIDEO)->sole();
    $settings->save(false, false);
    app()->call([Queue::pushed(UploadPublicationVideoJob::class)->first(), 'handle']);
    $this->artisan('posting:recover')->assertSuccessful();
    expect($task->fresh()->status->value)->toBe('waiting')->and(videoWork()->phase)->toBe('download');
    Queue::assertPushed(UploadPublicationVideoJob::class, 1);

    $settings->save(true, false);
    $this->artisan('posting:recover')->assertSuccessful();
    Queue::assertPushed(UploadPublicationVideoJob::class, 2);
    $job = Queue::pushed(UploadPublicationVideoJob::class)->last();
    expectVideoTransfer($this);
    $this->transport->shouldReceive('lookup')->once()->andReturn(playableVkVideo());
    foreach (['ready', 'reserved', 'confirming', 'cleanup'] as $phase) {
        app()->call([$job, 'handle']);
        expect(videoWork()->phase)->toBe($phase);
        $this->travel(61)->seconds();
    }
    $settings->save(false, false);
    app()->call([$job, 'handle']);
    expect(videoWork()->phase)->toBe('complete')->and($task->fresh()->status->value)->toBe('success')
        ->and(File::files(config('vk-video.directory')))->toBe([]);
});

it('deletes a shared video only after both objects have been archived', function (): void {
    $first = array_replace($this->offerData, ['clipDownloadUrl' => $this->url]);
    $second = array_replace($first, ['id' => 54367, 'code' => '219-99261232']);
    $this->postJson('/offer', ['offers' => [$first, $second]])->assertOk();
    finishVkVideoChecks();
    DB::table('publication_tasks')->update(['status' => 'success']);
    DB::table('vk_video_uploads')->update(['phase' => 'complete', 'video_id' => 192, 'confirmed_at' => now(), 'next_at' => null]);
    app(VkVideoSettings::class)->save(true, true);
    foreach ([$first, $second] as $index => $data) {
        $this->postJson('/offer', ['offers' => [array_replace($data, ['status' => 'архив'])]])->assertOk();
        $task = Offer::latest('id')->firstOrFail()->publication->tasks()->where('type', PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO)->sole();
        if ($index === 1) {
            $this->transport->shouldReceive('checkAccess')->once()->with('synthetic-52', 55552);
            $this->transport->shouldReceive('delete')->once()->with('synthetic-52', 55552, 192);
        }
        app()->call([Queue::pushed(DeleteVideosFromArchivePost::class)->last(), 'handle']);
        expect($task->fresh()->status->value)->toBe($index === 0 ? 'skipped' : 'success')
            ->and(videoWork()->deleted_at !== null)->toBe($index === 1);
    }
});

it('ignores a previously queued attachment without touching the publication', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['clipDownloadUrl' => $this->url])]])->assertOk();
    DB::table('vk_post_videos')->insert(['publication_id' => Offer::sole()->publication->id, 'next_at' => now()]);
    $selection = DB::table('vk_post_videos')->sole();
    $publication = Offer::sole()->publication;
    $before = $publication->getAttributes();
    $tasks = $publication->tasks()->orderBy('id')->get()->toArray();
    $api = new FakeVkApiService;
    app()->instance(VkApiService::class, $api);
    Queue::fake();
    $job = unserialize(serialize(new AttachVkVideoJob($selection->publication_id)));

    app()->call([$job, 'handle']);
    expect(DB::table('vk_post_videos')->sole())->toEqual($selection)
        ->and($publication->fresh()->getAttributes())->toBe($before)
        ->and($publication->tasks()->orderBy('id')->get()->toArray())->toBe($tasks)
        ->and($api->calls)->toBeEmpty();
    Queue::assertNothingPushed();
});

it('plans one independent archive deletion task per video and checks the setting when each job runs', function (): void {
    $data = array_replace($this->offerData, [
        'clipDownloadUrl' => $this->url,
        'horizontalVideoDownloadUrl' => $this->url.'&second=1',
    ]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    $active = Offer::sole();
    $active->publication->tasks()->update(['status' => 'success']);
    foreach (DB::table('vk_video_uploads')->orderBy('id')->pluck('id') as $index => $id) {
        DB::table('vk_video_uploads')->where('id', $id)->update([
            'video_id' => 192 + $index, 'confirmed_at' => now(), 'phase' => 'complete', 'next_at' => null,
        ]);
    }

    $this->postJson('/offer', ['offers' => [array_replace($data, ['status' => 'архив'])]])->assertOk();
    $archive = Offer::latest('id')->firstOrFail();
    $tasks = $archive->publication->tasks()->where('type', PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO)->orderBy('id')->get();
    expect($tasks)->toHaveCount(2)
        ->and($tasks->pluck('destination')->all())->toBe(['video55552_192', 'video55552_193']);

    $jobs = Queue::pushed(DeleteVideosFromArchivePost::class)->values();
    expect($jobs)->toHaveCount(2);
    app()->call([$jobs[0], 'handle']);
    expect($tasks[0]->fresh()->status->value)->toBe('skipped');

    app(VkVideoSettings::class)->save(true, true);
    $this->transport->shouldReceive('checkAccess')->once()->with('synthetic-52', 55552);
    $this->transport->shouldReceive('delete')->once()->with('synthetic-52', 55552, 193);
    app()->call([$jobs[1], 'handle']);
    app()->call([$jobs[1], 'handle']);

    expect($tasks[1]->fresh()->status->value)->toBe('success')
        ->and($tasks[1]->fresh()->external_id)->toBe('video55552_193')
        ->and(DB::table('vk_video_uploads')->whereNotNull('deleted_at')->pluck('video_id')->all())->toBe([193]);

    $visible = collect($this->withSession(['is_admin' => true])->getJson("/offers/{$archive->id}/tasks")
        ->assertOk()->json('tasks'))->keyBy('id');
    expect($visible[$tasks[0]->id]['status'])->toBe('skipped')
        ->and($visible[$tasks[1]->id]['status'])->toBe('success')
        ->and($visible[$tasks[1]->id]['title'])->toContain('video55552_193');
});

it('retries a failed download without reopening an uncertain reservation', function (string $phase): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['clipDownloadUrl' => $this->url])]])->assertOk();
    finishVkVideoChecks();
    $offer = Offer::sole();
    $offer->publication->tasks()->where('type', PublicationTaskType::VK_UPLOAD_VIDEO)->update(['status' => 'failed']);
    DB::table('vk_video_uploads')->update(['phase' => $phase, 'next_at' => null, 'attempts' => 3]);
    app(RetryOfferFailedTasksAction::class)->execute($offer, 'vk');
    expect(videoWork()->phase)->toBe($phase === 'failed' ? 'download' : 'review')
        ->and(videoWork()->next_at !== null)->toBe($phase === 'failed');
    $this->transport->shouldNotReceive('reserve', 'transfer');
    if ($phase === 'failed') {
        $this->transport->shouldReceive('download')->once()->andReturnUsing(
            fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
        );
    }
    app()->call([Queue::pushed(UploadPublicationVideoJob::class)->last(), 'handle']);
    expect(videoWork()->phase)->toBe($phase === 'failed' ? 'ready' : 'review');
})->with(['failed', 'review']);

it('runs both channels through the database worker and releases the same video job until confirmed', function (): void {
    $this->freezeSecond();
    Queue::swap($this->queueManager);
    config([
        'queue.default' => 'database',
        'queue.connections.database.connection' => 'sqlite',
        'queue.connections.database.queue' => 'audit',
        'queue.connections.database.table' => 'jobs',
        'posting.channels.ok.enabled' => true,
        'posting.channels.ok.default' => true,
    ]);
    $this->agent->okAccount()->create(['profile_id' => '52', 'access_token' => 'synthetic', 'expires_at' => now()->addMonth()]);
    $ok = new MockHandler([new Response(200, [], '"101"')]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(
        new Client(['handler' => HandlerStack::create($ok)]),
    ));
    $vk = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $vk);
    expectVideoTransfer($this);
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(playableVkVideo());

    $payload = array_replace($this->offerData, ['clipDownloadUrl' => $this->url, 'photoReelDownloadUrl' => $this->url]);
    $this->postJson('/offer', ['offers' => [$payload, $payload]])->assertOk();
    $this->assertDatabaseCount('jobs', 1);
    $worker = app('queue.worker');
    $options = new WorkerOptions(sleep: 0, maxTries: 3);
    $deliveries = [];
    for ($i = 0; $i < 20 && ($job = DB::table('jobs')->orderBy('id')->first()); $i++) {
        $this->assertSame('audit', $job->queue);
        $this->assertStringNotContainsString('synthetic-52', $job->payload);
        $this->assertStringNotContainsString('signature=synthetic', $job->payload);
        if (json_decode($job->payload, true)['displayName'] === UploadPublicationVideoJob::class) {
            $deliveries[] = $job->attempts;
        }
        $this->travelTo(now()->setTimestamp(max(now()->timestamp, $job->available_at)));
        $worker->runNextJob('database', 'audit', $options);
    }

    $this->assertDatabaseCount('jobs', 0);
    $this->assertDatabaseCount('failed_jobs', 0);
    $this->assertDatabaseCount('publications', 2);
    $this->assertDatabaseCount('vk_posts', 1);
    expect($deliveries)->toBe([0, 1, 2, 3, 4])
        ->and(videoWork()->phase)->toBe('complete')
        ->and(collect($vk->calls)->where('method', 'wallPost'))->toHaveCount(1)
        ->and(collect($vk->calls)->where('method', 'createComment'))->toHaveCount(1)
        ->and($ok->count())->toBe(0);
    $this->assertDatabaseHas('publication_tasks', ['type' => 'ok_post', 'status' => 'success', 'external_id' => '101']);
    $this->assertDatabaseHas('publication_tasks', ['type' => 'vk_upload_video', 'status' => 'success', 'external_id' => '192']);
    expect(DB::table('publication_tasks')->whereNotIn('status', ['success', 'skipped'])->count())->toBe(0);
});

it('never deletes a video when VK is disabled before planning or delivery', function (bool $beforePlanning): void {
    $data = array_replace($this->offerData, ['clipDownloadUrl' => $this->url]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    finishVkVideoChecks();
    app(VkVideoSettings::class)->save(true, true);
    DB::table('vk_video_uploads')->update(['phase' => 'complete', 'video_id' => 192, 'confirmed_at' => now(), 'next_at' => null]);
    config(['posting.channels.vk.enabled' => ! $beforePlanning]);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['status' => 'архив'])]])->assertOk();
    $run = Offer::latest('id')->firstOrFail()->publication;
    $this->transport->shouldNotReceive('checkAccess', 'delete');
    if ($beforePlanning) {
        expect($run->tasks->pluck('type')->all())->toBe([PublicationTaskType::VK_END_LOOP_STORY]);
        Queue::assertNotPushed(DeleteVideosFromArchivePost::class);
    } else {
        config(['posting.channels.vk.enabled' => false]);
        $job = Queue::pushed(DeleteVideosFromArchivePost::class)->sole();
        app()->call([$job, 'handle']);
        expect($run->tasks()->where('type', PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO)->sole()->status->value)->toBe('skipped');
    }
    expect(videoWork()->deleted_at)->toBeNull()->and(videoWork()->phase)->toBe('complete');
})->with([true, false]);
