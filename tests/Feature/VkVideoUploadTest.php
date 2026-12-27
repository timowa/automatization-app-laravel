<?php

declare(strict_types=1);

use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Jobs\AttachVkVideoJob;
use App\Jobs\UploadVkVideoJob;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Vk\Video\ProcessVkVideo;
use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoTransport;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    config(['vk-video.enabled' => true, 'vk-video.directory' => $directory]);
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

it('uploads both webhook videos, saves one choice across retries and shares uploads only within an agent', function (): void {
    $sources = [
        'clipDownloadUrl' => 'https://abakan.brokerplus.ru/media/video/b3fb9c4fbc132015c9d1882bfa98fa42b22a747e0b0bd44556973d097312532b.mp4',
        'horizontalVideoDownloadUrl' => 'https://abakan.brokerplus.ru/media/video/b8bbddf334f31477b04e711ebb4fab93a23468d5ce53fa0cdaf612885f9026e0.mp4',
    ];
    $data = array_replace($this->offerData, $sources, [
        'id' => 53663, 'code' => '419-193',
        'photos' => array_map(fn (int $id) => ['url' => "https://abakan.brokerplus.ru/images/test-{$id}.jpg", 'type' => 'интерьер'], range(1, 10)),
    ]);
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    $offer = Offer::sole();
    $task = $offer->publication->tasks()->where('type', PublicationTaskType::VK_POST->value)->sole();
    VkWallPost::create(['offer_id' => $offer->id, 'task_id' => $task->id, 'owner_id' => 55552, 'post_id' => 42]);
    $offer->publication->tasks()->update(['status' => 'success']);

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
        $this->transport->shouldReceive('checkUploadAddress')->once()->with($address);
        $this->transport->shouldReceive('transfer')->once()->with($address, Mockery::type('string'))
            ->andReturn(['video_id' => $video, 'size' => strlen($this->fixture)]);
        $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, $video)
            ->andReturn(array_replace(playableVkVideo(), ['id' => $video]));
        foreach (['ready', 'reserved', 'confirming', 'cleanup', 'complete'] as $phase) {
            $processor->execute($upload->id);
            expect(DB::table('vk_video_uploads')->where('id', $upload->id)->value('phase'))->toBe($phase);
            $this->travel(61)->seconds();
        }
        if ($index === 0) {
            $this->artisan('vk:dispatch-videos')->assertSuccessful();
            Queue::assertNotPushed(AttachVkVideoJob::class);
        }
    }

    $this->transport->shouldReceive('attachToPost')->once()->with('synthetic-52', 55552, 42, Mockery::on(fn ($id) => in_array($id, [192, 193], true)))
        ->andThrow(new VideoOperationFailed('response_lost', true));
    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    $job = Queue::pushed(AttachVkVideoJob::class)->sole();
    app()->call([$job, 'handle']);
    $selection = DB::table('vk_post_videos')->sole();
    expect($selection->upload_id)->not->toBeNull()->and($selection->attached_at)->toBeNull();
    $selectedVideo = (int) DB::table('vk_video_uploads')->where('id', $selection->upload_id)->value('video_id');
    $this->transport->shouldReceive('attachToPost')->once()->with('synthetic-52', 55552, 42, $selectedVideo);
    $this->travel(11)->minutes();
    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    app()->call([Queue::pushed(AttachVkVideoJob::class)->last(), 'handle']);
    app()->call([$job, 'handle']);
    expect(DB::table('vk_post_videos')->sole()->attached_at)->not->toBeNull();

    $this->postJson('/offer', ['offers' => [$data, array_replace($data, ['id' => 53664, 'code' => '419-194'])]])->assertOk();
    $this->assertDatabaseCount('vk_video_uploads', 2);
    expect(DB::table('vk_video_sources')->distinct()->count('offer_id'))->toBe(2);

    $second = Agent::factory()->create(['phone' => '79990000053']);
    VkUser::factory()->for($second)->create(['vk_user_id' => 55553, 'vk_token' => 'synthetic-53']);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['agent' => ['phone' => '+'.$second->phone]])]])->assertOk();
    $this->assertDatabaseCount('vk_video_uploads', 4);
    $secondUploads = DB::table('vk_video_uploads')->where('agent_id', $second->id)->where('owner_id', 55553)->get();
    expect($secondUploads)->toHaveCount(2);
    $this->travel(11)->minutes();
    $this->transport->shouldReceive('checkAccess')->times(4)->with('synthetic-53', 55553);
    foreach ($secondUploads as $index => $upload) {
        $video = 292 + $index;
        $address = $this->uploadUrl.'&video='.$video;
        $this->transport->shouldReceive('download')->once()->with(Crypt::decryptString($upload->source_url), Mockery::type('string'), config('vk-video.max_bytes'))
            ->andReturnUsing(fn ($url, $part) => file_put_contents($part, $this->fixture));
        $this->transport->shouldReceive('reserve')->once()->with('synthetic-53', (int) $upload->id)
            ->andReturn(['owner_id' => 55553, 'video_id' => $video, 'upload_url' => $address]);
        $this->transport->shouldReceive('checkUploadAddress')->once()->with($address);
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

function videoStep(TestCase $test): void
{
    $jobCount = Queue::pushed(UploadVkVideoJob::class)->count();
    $test->artisan('vk:dispatch-videos')->assertSuccessful();
    expect(Queue::pushed(UploadVkVideoJob::class))->toHaveCount($jobCount + 1);
    $job = Queue::pushed(UploadVkVideoJob::class)->last();
    expect($job->connection)->toBe('vk-video')->and($job->queue)->toBe('vk-video');
    expect(serialize($job))->not->toContain('synthetic', 'abakan.brokerplus.ru', 'upload.vk.com');
    app()->call([$job, 'handle']);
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
    $test->transport->shouldReceive('checkUploadAddress')->once()->with($test->uploadUrl);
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
    DB::table('publication_tasks')->where('type', PublicationTaskType::VK_POST->value)->update(['status' => 'failed']);
    $this->transport->shouldReceive('download')->once()->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    $this->transport->shouldReceive('checkAccess')->times(4)->with('synthetic-52', 55552);
    $this->transport->shouldReceive('reserve')->once()->andReturn([
        'owner_id' => 55552, 'video_id' => 192, 'upload_url' => $this->uploadUrl,
    ]);
    $this->transport->shouldReceive('checkUploadAddress')->times(3)->with($this->uploadUrl);
    $sends = 0;
    $this->transport->shouldReceive('transfer')->times(3)->with($this->uploadUrl, Mockery::type('string'))
        ->andReturnUsing(function () use (&$sends, $thirdSucceeds): array {
            expect(videoWork()->upload_url)->toBeNull()->and((int) videoWork()->video_id)->toBe(192);
            if (++$sends < 3 || ! $thirdSucceeds) {
                throw new VideoOperationFailed('transfer_not_started', true);
            }

            return ['video_id' => 192, 'size' => strlen($this->fixture)];
        });

    videoStep($this);
    expect(videoWork()->phase)->toBe('ready');
    videoStep($this);
    expect(videoWork()->phase)->toBe('reserved');
    foreach ([60, 180] as $attempt => $delay) {
        $next = now()->addSeconds($delay)->toDateTimeString();
        videoStep($this);
        $row = videoWork();
        expect($row->phase)->toBe('reserved')->and($row->next_at)->toBe($next)
            ->and((int) $row->attempts)->toBe($attempt + 1)
            ->and(Crypt::decryptString($row->upload_url))->toBe($this->uploadUrl);
        $this->travel($delay + 1)->seconds();
    }

    videoStep($this);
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
    Queue::assertNotPushed(UploadVkVideoJob::class);
    expectVideoTransfer($this);
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(playableVkVideo());

    DB::table('publication_tasks')->where('type', PublicationTaskType::VK_POST->value)->update(['status' => 'failed']);
    foreach (['ready', 'reserved', 'confirming', 'cleanup', 'complete'] as $phase) {
        videoStep($this);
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
    $this->assertDatabaseCount('vk_video_sources', 6);

    DB::table('vk_video_uploads')->update(['phase' => 'complete', 'next_at' => null, 'video_id' => 192, 'confirmed_at' => now()]);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['price' => 19000])]])->assertOk();
    $this->assertDatabaseCount('vk_video_uploads', 1);
    $this->assertDatabaseCount('vk_video_sources', 12);
    expect(videoWork()->phase)->toBe('complete');
    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    Queue::assertNotPushed(UploadVkVideoJob::class);
});

it('waits without a transfer attempt and reconciles a lost upload response before cleanup', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $work = videoWork();
    videoStep($this);
    expect(videoWork()->phase)->toBe('download')->and((int) videoWork()->attempts)->toBe(0);
    $this->travel(11)->minutes();

    expectVideoTransfer($this, lostResponse: true);
    $this->transport->shouldReceive('lookup')->twice()->with('synthetic-52', 55552, 192)
        ->andReturn(['id' => 192, 'owner_id' => 55552, 'processing' => 1], playableVkVideo());
    foreach (['ready', 'reserved', 'transferring', 'transferring', 'cleanup'] as $phase) {
        videoStep($this);
        expect(videoWork()->phase)->toBe($phase);
        $this->travel(61)->seconds();
    }
    DB::table('vk_video_recipients')->insert(['upload_id' => $work->id, 'channel' => 'test']);
    $file = File::files(config('vk-video.directory'))[0]->getPathname();
    videoStep($this);
    expect(is_file($file))->toBeTrue();
    DB::table('vk_video_recipients')->where('channel', 'test')->update(['confirmed_at' => now()]);
    $this->travel(6)->minutes();
    videoStep($this);
    expect(is_file($file))->toBeFalse();
});

it('cancels the old assignment before sending to a changed account', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $this->vk->update(['vk_user_id' => 55553]);
    videoStep($this);
    expect(videoWork()->phase)->toBe('cancelled')->and(videoWork()->error_code)->toBe('assignment_or_access_changed');
});

it('stops after the worker disappeared during reservation', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    DB::table('vk_video_uploads')->update(['phase' => 'reserving', 'lease_until' => now()->addMinute()]);
    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    Queue::assertNotPushed(UploadVkVideoJob::class);
    $this->travel(2)->minutes();
    videoStep($this);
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
    $this->transport->shouldReceive('checkUploadAddress')->times(6)->with(Mockery::type('string'));
    $this->transport->shouldReceive('transfer')->times(6)->andReturnUsing(function (string $url, string $path): array {
        expect(file_get_contents($path))->toBe($this->fixture);
        $id = (int) substr($url, strrpos($url, '=') + 1);

        return ['video_id' => $id + 192, 'size' => strlen($this->fixture)];
    });
    $this->transport->shouldReceive('lookup')->times(6)->andReturnUsing(
        fn (string $token, int $owner, int $video): array => array_replace(playableVkVideo(), ['id' => $video]),
    );
    $this->travel(11)->minutes();

    foreach (DB::table('vk_video_uploads')->pluck('id') as $id) {
        foreach (range(1, 5) as $step) {
            app()->call([new UploadVkVideoJob($id), 'handle']);
            $this->travel(61)->seconds();
        }
    }

    expect(DB::table('vk_video_uploads')->where('phase', 'complete')->count())->toBe(6);
    expect(File::files(config('vk-video.directory')))->toBe([]);
});

it('does not enroll a draft, a late duplicate, an internal plan or a disabled channel', function (): void {
    $data = $this->offerData;
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    $this->assertDatabaseCount('vk_video_uploads', 0);
    $data['photos'] = [['url' => 'https://abakan.brokerplus.ru/photo.jpg', 'type' => 'интерьер']];
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    $data['photoReelDownloadUrl'] = $this->url;
    $this->postJson('/offer', ['offers' => [$data]])->assertOk();
    $this->postJson('/offer', ['offers' => [array_replace($data, ['status' => 'снято'])]])->assertOk();
    $this->assertDatabaseCount('vk_video_uploads', 0);

    config(['posting.channels.vk.enabled' => false]);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['code' => '219-99261232'])]])->assertOk();
    $this->assertDatabaseCount('vk_video_uploads', 0);
    $this->postJson('/offer', ['offers' => [array_replace($data, ['panoramaReels' => null])]])->assertUnprocessable();
});

it('does not steal an active lease and retries dispatch after losing a queue delivery', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $id = videoWork()->id;
    $this->transport->shouldReceive('download')->once()->andReturnUsing(function (string $url, string $path) use ($id): int {
        app()->call([new UploadVkVideoJob($id), 'handle']);

        return file_put_contents($path, $this->fixture);
    });
    $this->travel(11)->minutes();
    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    Queue::assertPushed(UploadVkVideoJob::class, 1);
    $this->travel(16)->minutes();
    videoStep($this);
    expect(videoWork()->phase)->toBe('ready');
});

it('keeps the original video id and file when confirmation times out', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $this->travel(11)->minutes();
    expectVideoTransfer($this, lostResponse: true);
    for ($step = 0; $step < 3; $step++) {
        videoStep($this);
    }
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(null);
    $this->travel(121)->minutes();
    videoStep($this);
    expect(videoWork()->phase)->toBe('review')
        ->and(videoWork()->video_id)->toEqual(192)
        ->and(File::files(config('vk-video.directory')))->toHaveCount(1);

    app()->call([new UploadVkVideoJob(videoWork()->id), 'handle']);
    expect(videoWork()->phase)->toBe('review');
});

it('runs the dedicated queue worker without taking an ordinary job', function (): void {
    Queue::fake()->except([CallQueuedListener::class, UploadVkVideoJob::class]);
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $this->travel(11)->minutes();
    $this->transport->shouldReceive('download')->once()->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    // A worker taking the ordinary queue would try to deserialize this deliberately invalid payload.
    DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
        'available_at' => now()->timestamp, 'created_at' => now()->timestamp,
    ]);

    $this->artisan('vk:dispatch-videos')->assertSuccessful();
    expect(DB::table('jobs')->where('queue', 'vk-video')->count())->toBe(1);
    Queue::swap($this->queueManager);
    $this->artisan('queue:work', ['connection' => 'vk-video', '--queue' => 'vk-video', '--once' => true, '--sleep' => 0])->assertSuccessful();

    expect(videoWork()->phase)->toBe('ready')
        ->and(DB::table('jobs')->where('queue', 'vk-video')->count())->toBe(0)
        ->and(DB::table('jobs')->where('queue', 'default')->count())->toBe(1);
});

it('recovers after the receipt transaction rolls back without sending the bytes again', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $this->travel(11)->minutes();
    expectVideoTransfer($this);
    $this->transport->shouldReceive('lookup')->once()->with('synthetic-52', 55552, 192)->andReturn(playableVkVideo());
    videoStep($this);
    videoStep($this);

    $failOnce = true;
    DB::connection()->beforeExecuting(function (string $sql, array $bindings) use (&$failOnce): void {
        if ($failOnce && str_starts_with($sql, 'update "vk_video_uploads"') && in_array('confirming', $bindings, true)) {
            $failOnce = false;
            throw new RuntimeException('simulated_write_failure');
        }
    });
    expect(fn () => app()->call([new UploadVkVideoJob(videoWork()->id), 'handle']))->toThrow(RuntimeException::class, 'vk_video_worker_failed');
    expect(videoWork()->phase)->toBe('transferring');
    $this->travel(4)->minutes();
    videoStep($this);
    expect(videoWork()->phase)->toBe('cleanup');
    videoStep($this);
    expect(videoWork()->phase)->toBe('complete');
});

it('stops before transfer when video access is revoked after reservation', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $this->travel(11)->minutes();
    $this->transport->shouldReceive('download')->once()->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    $this->transport->shouldReceive('checkAccess')->once()->with('synthetic-52', 55552);
    $this->transport->shouldReceive('reserve')->once()->with('synthetic-52', Mockery::type('int'))->andReturn([
        'owner_id' => 55552, 'video_id' => 192, 'upload_url' => $this->uploadUrl,
    ]);
    $this->transport->shouldReceive('checkAccess')->once()->with('synthetic-52', 55552)
        ->andThrow(new VideoOperationFailed('video_permission_missing'));
    videoStep($this);
    videoStep($this);
    videoStep($this);

    expect(videoWork()->phase)->toBe('review')
        ->and(videoWork()->error_code)->toBe('video_permission_missing')
        ->and(File::files(config('vk-video.directory')))->toHaveCount(1);
    $this->artisan('vk:review-video', ['id' => videoWork()->id, '--recheck' => true])->assertFailed();
});

it('retains the allocation if the upload host is rejected before the first byte', function (): void {
    $this->postJson('/offer', ['offers' => [array_replace($this->offerData, ['photoReelDownloadUrl' => $this->url])]])->assertOk();
    $this->travel(11)->minutes();
    $this->transport->shouldReceive('download')->once()->andReturnUsing(
        fn (string $url, string $part): int => file_put_contents($part, $this->fixture),
    );
    $this->transport->shouldReceive('checkAccess')->times(3)->with('synthetic-52', 55552);
    $this->transport->shouldReceive('reserve')->once()->with('synthetic-52', Mockery::type('int'))->andReturn([
        'owner_id' => 55552, 'video_id' => 192, 'upload_url' => $this->uploadUrl,
    ]);
    $this->transport->shouldReceive('checkUploadAddress')->once()->with($this->uploadUrl)
        ->andThrow(new VideoOperationFailed('host_forbidden'));
    $this->transport->shouldReceive('checkUploadAddress')->once()->with($this->uploadUrl);
    $this->transport->shouldReceive('transfer')->once()->with($this->uploadUrl, Mockery::type('string'))->andReturn([
        'video_id' => 192, 'size' => strlen($this->fixture),
    ]);
    videoStep($this);
    videoStep($this);
    videoStep($this);

    $work = videoWork();
    expect($work->phase)->toBe('review')
        ->and($work->error_code)->toBe('upload_host_not_trusted')
        ->and($work->confirm_until)->toBeNull()
        ->and($work->upload_url)->not->toBeNull()->not->toContain('synthetic');

    $this->artisan('vk:review-video', ['id' => $work->id, '--resume-reserved' => true])->assertSuccessful();
    videoStep($this);
    expect(videoWork()->phase)->toBe('confirming')->and(videoWork()->video_id)->toEqual(192);
});
