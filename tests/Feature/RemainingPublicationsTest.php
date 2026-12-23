<?php

declare(strict_types=1);

use App\Jobs\CreateOkMomentJob;
use App\Jobs\CreateOkPostJob;
use App\Jobs\CreateVkProductJob;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkWallPost;
use App\Services\Ok\AgentOkAuthorization;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\VkApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\RemainingBatch;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    \Illuminate\Support\Facades\Storage::fake('vk-loop-stories');
    $this->travelTo(now()->setDate(2026, 12, 19)->setTime(12, 0));
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true,
        'posting.channels.vk.enabled' => true, 'posting.channels.vk.default' => true]);
    $this->vk = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $this->vk);
    Queue::fake();
    Http::preventStrayRequests();
});

function remainingCheck(array $args = [], int $exit = 0): array
{
    $status = Artisan::call('posting:review-december', $args);
    $output = Artisan::output();
    expect($status)->toBe($exit, $output);
    expect($output)->not->toContain('fake-private', 'private-error', 'brokerplus.ru', 'test-token');

    return $exit === 0 ? json_decode($output, true, flags: JSON_THROW_ON_ERROR) : [];
}

function remainingConfirm(array $args, ?string $code = null, int $exit = 0): array
{
    return remainingCheck($args + ['--apply' => true, '--verified' => true,
        '--confirm' => $code ?? remainingCheck($args)['confirmation']], $exit);
}

it('reads only the eleven reviewed IDs without publishing or changing records', function (): void {
    RemainingBatch::seed();
    DB::enableQueryLog();
    $report = remainingCheck();
    $writes = collect(DB::getQueryLog())->reject(fn ($query) => str_starts_with(strtolower($query['query']), 'select '));
    DB::disableQueryLog();
    expect($writes)->toBeEmpty()
        ->and(array_column($report['publications'], 'blocked'))->toBeEmpty()
        ->and(array_merge(...array_column($report['publications'], 'tasks')))->toBe([367, 368, 425, 426, 430, 432, 433, 434, 478, 480, 485])
        ->and($report['confirmation'])->toBeNull()->and($this->vk->calls)->toBeEmpty();
    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('reconstructs the future cycle from one approved copy and restricts products to missing groups', function (): void {
    RemainingBatch::seed(94);
    $args = ['--publication' => 94, '--story' => '2026-12-21', '--products' => '11:901,12:missing,13:903,14:904,15:905'];
    $code = remainingCheck($args)['confirmation'];
    remainingConfirm($args, $code);
    remainingConfirm($args, $code, 1);
    expect(DB::table('vk_products')->count())->toBe(4)
        ->and(Offer::find(190)->images)->toBeEmpty()
        ->and(VkLoopStory::sole()->last_published_at)->toBeNull()
        ->and(VkLoopStory::sole()->next_attempt_at->toDateTimeString())->toBe('2026-12-21 10:00:00')
        ->and(PublicationTask::find(478)->status->value)->toBe('skipped')
        ->and(PublicationTask::find(480)->status->value)->toBe('pending');
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($this->vk->calls)->toBeEmpty();
    Queue::assertNothingPushed();
    $this->artisan('posting:recover')->assertSuccessful();
    Queue::assertPushed(CreateVkProductJob::class, 1);
    $this->app->call([new CreateVkProductJob(480), 'handle']);
    $this->app->call([new CreateVkProductJob(480), 'handle']);
    expect(PublicationTask::find(480)->status->value)->toBe('success', PublicationTask::find(480)->error ?? '')
        ->and(DB::table('vk_products')->count())->toBe(5)
        ->and(collect($this->vk->calls)->where('method', 'createProductsBatch')->pluck('group_id')->all())->toBe([12])
        ->and(collect($this->vk->calls)->firstWhere('method', 'uploadMarketPhoto')['image_count'])->toBe(10);
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function ($context) {
            expect($context->image)->toBe('https://kyzyl.brokerplus.ru/images/203/1.jpg')
                ->and($context->offerId)->toBe(190)->and($context->postId)->toBe(VkWallPost::sole()->getFullId());

            return \Tests\Fixtures\VkStoryImage::temporary();
        });
    $this->travelTo(now()->setDate(2026, 12, 21)->setTime(10, 0));
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    $this->travel(3)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect(collect($this->vk->calls)->where('method', 'storiesPost'))->toHaveCount(2);
});

it('links an existing OK post without releasing an unwanted Moment', function (): void {
    RemainingBatch::seed(81);
    $args = ['--publication' => 81, '--profile' => '1052', '--post' => '1234567', '--moment' => 'skip'];
    remainingConfirm($args);
    expect((string) PublicationTask::find(433)->external_id)->toBe('1234567')
        ->and(PublicationTask::find(433)->status->value)->toBe('success')
        ->and(PublicationTask::find(434)->status->value)->toBe('cancelled');
    $this->artisan('posting:recover')->assertSuccessful();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('publishes the approved OK pair once on the test agent and delays the first repeat', function (): void {
    RemainingBatch::seed(63);
    $args = ['--publication' => 63, '--profile' => '1052', '--post' => 'send', '--moment' => 'send'];
    $responses = new MockHandler([
        new Response(200, [], '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["one"]}'),
        new Response(200, [], '{"photos":{"one":{"token":"opaque"}}}'),
        new Response(200, [], '"999"'),
        new Response(200, [], '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["two"]}'),
        new Response(200, [], '{"photos":{"two":{"token":"opaque"}}}'),
        new Response(200, [], '{"result":[{"status":"SUCCESS","id":"0_990"}]}'),
    ]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($responses)])));
    Http::fake(['https://kyzyl.brokerplus.ru/*' => fn () => Http::response('photo', 200, ['Content-Type' => 'image/jpeg'])]);
    $this->mock(VkStoriesGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function () {
            $file = tempnam(sys_get_temp_dir(), 'moment');
            file_put_contents($file, 'mock image');

            return $file;
        });
    remainingConfirm($args);
    $this->artisan('posting:recover')->assertSuccessful();
    Queue::assertPushed(CreateOkPostJob::class, 1);
    Queue::assertNotPushed(CreateOkMomentJob::class);
    $this->app->call([new CreateOkPostJob(367), 'handle']);
    Queue::assertPushed(CreateOkMomentJob::class, 1);
    $this->app->call([new CreateOkMomentJob(368), 'handle']);
    $this->app->call([new CreateOkMomentJob(368), 'handle']);
    $moment = PublicationTask::find(368);
    expect($moment->external_id)->toBe('0_990')
        ->and($moment->result['moment_published_at'])->toBe(now()->toIso8601String())
        ->and($moment->result['recovery']['previous_status'])->toBe('waiting');
    $this->travel(1)->minutes();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    expect($responses->count())->toBe(0);
    Http::assertSentCount(2);
});

it('cancels the two obsolete OK actions together without sending', function (): void {
    RemainingBatch::seed(78);
    remainingConfirm(['--publication' => 78, '--post' => 'skip', '--moment' => 'skip']);
    expect(DB::table('publication_tasks')->where('status', 'cancelled')->count())->toBe(2);
    $this->artisan('posting:recover')->assertSuccessful();
    Queue::assertNothingPushed();
});

it('checks the approved profile again in the worker', function (): void {
    RemainingBatch::seed(81);
    remainingConfirm(['--publication' => 81, '--profile' => '1052', '--post' => 'send', '--moment' => 'skip']);
    DB::table('ok_accounts')->update(['profile_id' => '987']);
    $this->artisan('posting:recover')->assertSuccessful();
    $this->app->call([new CreateOkPostJob(433), 'handle']);
    expect(PublicationTask::find(433)->status->value)->toBe('failed')
        ->and(PublicationTask::find(434)->status->value)->toBe('cancelled');
    Http::assertNothingSent();
});

it('requires a separate decision and a matching preview before any change', function (): void {
    RemainingBatch::seed(79);
    $args = ['--publication' => 79, '--story' => 'skip', '--products' => '11:missing'];
    $code = remainingCheck($args)['confirmation'];
    remainingCheck(['--publication' => 1], 1);
    remainingCheck(['--publication' => '0'], 2);
    remainingCheck(['--apply' => true] + $args, 2);
    remainingCheck(['--confirm' => $code] + $args, 2);
    remainingCheck(['--confirm' => $code, '--apply' => true] + $args, 2);
    remainingConfirm([], $code, 1);
    remainingConfirm(['--publication' => 79], $code, 1);
    remainingConfirm(['--products' => '11:777'] + $args, $code, 1);
    remainingConfirm(['--story' => '2026-12-27'] + $args, $code, 1);
    DB::table('offer_images')->where('sort_order', 1)->update(['original_url' => 'https://kyzyl.brokerplus.ru/other.jpg']);
    remainingConfirm($args, $code, 1);
    expect(VkLoopStory::count())->toBe(0)->and(DB::table('vk_products')->count())->toBe(0)
        ->and(DB::table('publication_tasks')->where('status', 'failed')->count())->toBe(2);
    Queue::assertNothingPushed();
});

it('rejects unsafe or incomplete recovery decisions', function (int $id, array $options): void {
    RemainingBatch::seed($id);
    remainingCheck(['--publication' => $id] + $options, 1);
    expect(DB::table('publication_tasks')->whereNotNull('result')->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'past' => [96, ['--story' => '2026-12-18']],
    'today' => [96, ['--story' => '2026-12-19']],
    'invalid date' => [96, ['--story' => '2027-02-29']],
    'extra product action' => [96, ['--story' => 'skip', '--products' => 'skip']],
    'no product decision' => [79, ['--story' => 'skip']],
    'same group twice' => [79, ['--story' => 'skip', '--products' => '11:88,11:missing']],
    'outside directory' => [79, ['--story' => 'skip', '--products' => '90:missing']],
    'not five' => [94, ['--story' => 'skip', '--products' => '11:missing']],
    'orphan moment' => [81, ['--post' => 'skip', '--moment' => 'send']],
    'incorrect profile' => [63, ['--post' => 'send', '--profile' => '1012', '--moment' => 'skip']],
    'missing profile' => [78, ['--post' => '123', '--moment' => 'send']],
    'implicit moment' => [63, ['--post' => 'send', '--profile' => '1052']],
    'wrong channel' => [78, ['--story' => 'skip']],
]);

it('stops recovery on changed evidence before the transaction can write', function (Closure $change): void {
    RemainingBatch::seed(79);
    $args = ['--publication' => 79, '--story' => '2026-12-20', '--products' => '11:missing'];
    $code = remainingCheck($args)['confirmation'];
    $change();
    $before = DB::table('publication_tasks')->get()->all();
    remainingConfirm($args, $code, 1);
    expect(DB::table('publication_tasks')->get()->all())->toEqual($before);
    Queue::assertNothingPushed();
})->with([
    'archive' => fn () => DB::table('offers')->where('id', 168)->update(['status' => 3]),
    'wrong agent' => fn () => DB::table('offers')->where('id', 171)->update(['agent_id' => null]),
    'different price' => fn () => DB::table('offers')->where('id', 171)->increment('price'),
    'other external object' => fn () => DB::table('offers')->where('id', 171)->increment('offer_id'),
    'untrusted photo' => fn () => DB::table('offer_images')->where('sort_order', 1)->update(['original_url' => 'https://example.test/1.jpg']),
    'changed status' => fn () => DB::table('publication_tasks')->where('id', 430)->update(['status' => 'processing']),
    'unknown outcome' => fn () => DB::table('publication_tasks')->where('id', 432)->update(['result' => '{"vk_creation":{"product_11":null}}']),
    'wrong parent' => fn () => DB::table('publication_tasks')->where('id', 430)->update(['dependent_task_id' => 427]),
    'existing cycle' => fn () => VkLoopStory::create(['offer_id' => 168, 'task_id' => 430]),
    'different owner' => fn () => DB::table('vk_posts')->increment('owner_id'),
    'missing image' => fn () => DB::table('offer_images')->where('sort_order', 3)->delete(),
    'archived product' => fn () => DB::table('vk_products')->insert(['task_id' => 432, 'agent_id' => 60,
        'offer_id' => 171, 'product_id' => 200, 'group_id' => 11, 'is_archived' => true]),
]);

it('preserves the successful products and post when scheduling only task 485', function (): void {
    RemainingBatch::seed(96);
    $products = DB::table('vk_products')->get()->all();
    $posts = DB::table('vk_posts')->get()->all();
    remainingConfirm(['--publication' => 96, '--story' => '2026-12-23']);
    expect(VkLoopStory::sole()->task_id)->toBe(485)
        ->and(DB::table('vk_products')->get()->all())->toEqual($products)
        ->and(DB::table('vk_posts')->get()->all())->toEqual($posts)
        ->and($this->vk->calls)->toBeEmpty();
    Queue::assertNothingPushed();
});

it('refuses changed photos both in the product worker and in the scheduled story', function (): void {
    RemainingBatch::seed(79);
    remainingConfirm(['--publication' => 79, '--story' => '2026-12-20', '--products' => '11:missing']);
    DB::table('offer_images')->where('sort_order', 2)->update(['original_url' => 'https://kyzyl.brokerplus.ru/other.jpg']);
    $this->artisan('posting:recover')->assertSuccessful();
    $this->app->call([new CreateVkProductJob(432), 'handle']);
    $this->travel(1)->days();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect(VkLoopStory::sole()->is_active)->toBeFalse()
        ->and(PublicationTask::find(432)->status->value)->toBe('failed')
        ->and($this->vk->calls)->toBeEmpty();
});

it('blocks unknown OK receipts and accepts only a matching confirmed external post', function (): void {
    RemainingBatch::seed(81);
    $offer = Offer::find(170);
    $cache = Cache::build(['driver' => 'file', 'path' => storage_path('app/ok-publication-receipts')]);
    $key = hash('sha256', 'publication-task:433|'.$offer->code.'|'.$offer->created_at->toISOString());
    $args = ['--publication' => 81, '--profile' => '1052', '--post' => 'send', '--moment' => 'skip'];
    try {
        $cache->forever($key, true);
        remainingCheck($args, 1);
        $cache->forever($key, '4567');
        remainingCheck($args, 1);
        remainingCheck(['--post' => '4568'] + $args, 1);
        remainingConfirm(['--post' => '4567'] + $args);
        expect((string) PublicationTask::find(433)->external_id)->toBe('4567')
            ->and(PublicationTask::find(433)->result['recovery']['receipt_verified'])->toBeTrue();
        Queue::assertNothingPushed();
    } finally {
        $cache->forget($key);
    }
});

it('rolls back the scheduled cycle, linked product and task marks after a late failure', function (): void {
    RemainingBatch::seed(79);
    $args = ['--publication' => 79, '--story' => '2026-12-27', '--products' => '11:812'];
    $code = remainingCheck($args)['confirmation'];
    DB::statement("CREATE TRIGGER reject_product BEFORE UPDATE ON publication_tasks
        WHEN NEW.id=432 BEGIN SELECT RAISE(ABORT, 'private-error'); END");
    remainingConfirm($args, $code, 1);
    expect(VkLoopStory::count())->toBe(0)->and(DB::table('vk_products')->count())->toBe(0)
        ->and(PublicationTask::find(430)->status->value)->toBe('failed')
        ->and(PublicationTask::find(430)->result)->toBeNull();
    Queue::assertNothingPushed();
});

it('keeps blocked chains visible and never revives a delayed queued job', function (): void {
    RemainingBatch::seed();
    DB::table('jobs')->insert(['queue' => 'default', 'attempts' => 0, 'available_at' => time() + 120,
        'created_at' => time(), 'payload' => json_encode(['data' => ['command' => serialize(new CreateOkPostJob(367))]])]);
    $report = remainingCheck();
    expect($report['publications'][0]['blocked'])->toContain('367')
        ->and($report['publications'][1]['steps'][1]['status'])->toBe('waiting');
    remainingCheck(['--publication' => 63, '--post' => 'skip', '--moment' => 'skip'], 1);
    expect(DB::table('jobs')->count())->toBe(1);
});

it('does not send a product if the approved group changed in the meantime', function (): void {
    RemainingBatch::seed(79);
    remainingConfirm(['--publication' => 79, '--story' => 'skip', '--products' => '11:missing']);
    DB::table('channel_groups')->where('group_id', 11)->delete();
    $this->artisan('posting:recover')->assertSuccessful();
    $this->app->call([new CreateVkProductJob(432), 'handle']);
    expect(PublicationTask::find(432)->status->value)->toBe('failed')
        ->and($this->vk->calls)->toBeEmpty();
});

it('does not duplicate a product that appeared on another snapshot before the worker ran', function (): void {
    RemainingBatch::seed(79);
    remainingConfirm(['--publication' => 79, '--story' => 'skip', '--products' => '11:missing']);
    DB::table('vk_products')->insert(['task_id' => 432, 'agent_id' => 60,
        'offer_id' => 171, 'product_id' => 200, 'group_id' => 11, 'is_archived' => false]);
    $this->artisan('posting:recover')->assertSuccessful();
    $this->app->call([new CreateVkProductJob(432), 'handle']);
    expect(PublicationTask::find(432)->status->value)->toBe('failed')
        ->and(DB::table('vk_products')->count())->toBe(1)
        ->and(collect($this->vk->calls)->pluck('method')->all())->toBe(['wallPostExists']);
});

it('links reviewed products without a job and preserves successful steps', function (): void {
    RemainingBatch::seed(79);
    $success = DB::table('publication_tasks')->where('status', 'success')->get()->all();
    $args = ['--publication' => 79, '--story' => 'skip', '--products' => '11:234,12:345'];
    $preview = remainingCheck($args);
    expect($preview['publications'][0]['steps'][1]['decision'])->toContain('Создать товаров — 0, привязать — 2');
    remainingConfirm($args, $preview['confirmation']);
    $this->artisan('posting:recover')->assertSuccessful();
    expect(PublicationTask::find(432)->status->value)->toBe('success')
        ->and(PublicationTask::find(430)->status->value)->toBe('cancelled')
        ->and(DB::table('publication_tasks')->whereNotIn('id', [430, 432])->get()->all())->toEqual($success);
    Queue::assertNothingPushed();
});

it('pins all four preserved products in the preview for 485', function (): void {
    RemainingBatch::seed(96);
    $args = ['--publication' => 96, '--story' => '2026-12-24'];
    $code = remainingCheck($args)['confirmation'];
    DB::table('vk_products')->where('group_id', 11)->increment('product_id');
    remainingConfirm($args, $code, 1);
    expect(VkLoopStory::count())->toBe(0);
});
