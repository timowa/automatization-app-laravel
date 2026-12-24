<?php

declare(strict_types=1);

use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Jobs\UploadVkVideoJob;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\VkUser;
use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoTransport;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
