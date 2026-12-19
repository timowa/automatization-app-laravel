<?php

declare(strict_types=1);

use App\Jobs\UploadVkImagesJob;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Models\VkWallPost;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\DecemberPublicationBatch;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
});

function decemberCommand(array $options = [], int $expected = 0): array
{
    $exit = Artisan::call('posting:cancel-december', ['--json' => true] + $options);
    $output = Artisan::output();
    expect($exit)->toBe($expected, $output);
    expect($output)->not->toContain('private-error-', 'receipt-');

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function decemberApply(string $code, ?int $publication = null, int $exit = 0): array
{
    return decemberCommand(['--apply' => true, '--confirm' => $code]
        + ($publication ? ['--publication' => $publication] : []), $exit);
}

it('previews exactly the reviewed IDs without writes, then cancels one publication and the remaining tasks once', function (): void {
    DecemberPublicationBatch::seed();
    $outside = [367, 368, 425, 426, 430, 432, 433, 434, 478, 480, 485, 506, 533, 539];
    foreach ($outside as $id) {
        PublicationTask::factory()->create(['id' => $id, 'status' => 'failed']);
    }
    $targets = [...range(1, 120), 124, ...range(139, 144), 148, 166, 172, ...range(175, 180),
        ...range(247, 258), 438, 440, 491];
    $preserved = fn () => DB::table('publication_tasks')->whereNotIn('id', $targets)->orderBy('id')->get()->toArray();
    $before = $preserved();
    $posts = DB::table('vk_posts')->get()->all();

    DB::enableQueryLog();
    $all = decemberCommand();
    expect(collect(DB::getQueryLog())->reject(fn ($q) => str_starts_with(strtolower($q['query']), 'select ')))->toBeEmpty();
    DB::disableQueryLog();
    expect($all)->toMatchArray(['selected' => 151, 'would_cancel' => 151, 'changed' => 0, 'already_cancelled' => 0])
        ->and(array_column($all['tasks'], 'task_id'))->toEqualCanonicalizing($targets)
        ->and(array_count_values(array_column($all['tasks'], 'previous_status')))->toEqual(['waiting' => 119, 'failed' => 32])
        ->and(DB::table('publication_task_cancellations')->count())->toBe(0);
    $pilot = decemberCommand(['--publication' => 1]);
    decemberApply($all['confirmation'], 1, 1);
    expect(decemberApply($pilot['confirmation'], 1)['changed'])->toBe(6);
    decemberApply($all['confirmation'], null, 1);
    $rest = decemberCommand();
    expect($rest['would_cancel'])->toBe(145);
    expect(decemberApply($rest['confirmation']))->toMatchArray(['changed' => 145, 'already_cancelled' => 6]);
    $ledger = DB::table('publication_task_cancellations')->orderBy('task_id')->get();
    expect($ledger->pluck('task_id')->all())->toBe($targets)
        ->and($ledger->first()->previous_error)->toBe('private-error-1')
        ->and($ledger->first()->previous_updated_at)->toBe('2026-12-01 09:00:00')
        ->and($ledger->firstWhere('task_id', 30)->dependent_task_id)->toBeNull()
        ->and($ledger->firstWhere('task_id', 440)->dependent_task_id)->toBe(436)
        ->and($ledger->firstWhere('task_id', 491)->reason)->toContain('архив')
        ->and($preserved())->toEqual($before)
        ->and(DB::table('vk_posts')->get()->all())->toEqual($posts)
        ->and(DB::table('publication_tasks')->where('status', 'cancelled')->count())->toBe(151);

    DB::enableQueryLog();
    expect(decemberApply($rest['confirmation']))->toMatchArray(['changed' => 0, 'already_cancelled' => 151])
        ->and(decemberCommand()['confirmation'])->toBeNull();
    expect(collect(DB::getQueryLog())->reject(fn ($q) => str_starts_with(strtolower($q['query']), 'select ')))->toBeEmpty();
    DB::disableQueryLog();
    $this->artisan('posting:recover')->assertSuccessful();
    $this->artisan('publication:task-repeat', ['taskId' => 1])->assertExitCode(1);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('requires explicit apply and a matching preview for the exact selection', function (): void {
    DecemberPublicationBatch::seed(1);
    $this->artisan('posting:cancel-december', ['--publication' => 1])
        ->expectsOutputToContain('Предпросмотр')->expectsOutputToContain('№1 vk_upload_images')
        ->expectsOutputToContain('Код предпросмотра')->assertSuccessful();
    decemberCommand(['--publication' => 0], 2);
    decemberCommand(['--publication' => 94], 1);
    decemberCommand(['--apply' => true], 2);
    decemberCommand(['--confirm' => str_repeat('a', 64)], 2);
    decemberApply(str_repeat('b', 64), 1, 1);
    $code = decemberCommand(['--publication' => 1])['confirmation'];
    DB::table('publication_tasks')->where('id', 1)->update(['error' => 'different']);
    decemberApply($code, 1, 1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(0);
});

it('blocks the whole request on drift and preserves the original rows', function (Closure $change): void {
    DecemberPublicationBatch::seed(1);
    $code = decemberCommand(['--publication' => 1])['confirmation'];
    $change();
    $before = DB::table('publication_tasks')->orderBy('id')->get()->all();
    decemberApply($code, 1, 1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(0)
        ->and(DB::table('publication_tasks')->orderBy('id')->get()->all())->toEqual($before);
    Queue::assertNothingPushed();
})->with([
    'success instead of waiting' => [fn () => DB::table('publication_tasks')->where('id', 3)->update(['status' => 'success'])],
    'already reserved' => [fn () => DB::table('publication_tasks')->where('id', 1)->update(['status' => 'queued'])],
    'task processing' => [fn () => DB::table('publication_tasks')->where('id', 1)->update(['status' => 'processing'])],
    'cancelled outside the review' => [fn () => DB::table('publication_tasks')->where('id', 1)->update(['status' => 'cancelled'])],
    'partial result' => [fn () => DB::table('publication_tasks')->where('id', 6)->update(['result' => '{"vk_products":{"17":11}}'])],
    'uncertain delivery' => [fn () => DB::table('publication_tasks')->where('id', 2)->update(['result' => '{"unconfirmed":true}'])],
    'external id' => [fn () => DB::table('publication_tasks')->where('id', 2)->update(['external_id' => 'receipt-22'])],
    'different type' => [fn () => DB::table('publication_tasks')->where('id', 3)->update(['type' => 'vk_end_loop_story'])],
    'different parent' => [fn () => DB::table('publication_tasks')->where('id', 4)->update(['dependent_task_id' => 1])],
    'missing task' => [fn () => DB::table('publication_tasks')->where('id', 5)->delete()],
    'new child in another publication' => [fn () => PublicationTask::factory()->dependsOn(PublicationTask::findOrFail(2))->create()],
    'new sibling' => [fn () => PublicationTask::factory()->create(['publication_id' => 1])],
    'new archive' => [fn () => Offer::factory()->create(['code' => 'example-4', 'status' => 3])],
    'new pending snapshot' => [fn () => DB::table('offers')->where('id', 4)->update(['posting_pending' => true])],
    'changed price' => [fn () => DB::table('offers')->where('id', 4)->increment('price')],
    'changed agent' => [fn () => DB::table('offers')->where('id', 4)->update(['agent_id' => 77])],
    'wrong channel' => [fn () => DB::table('publications')->where('id', 1)->update(['channel' => 'ok'])],
    'old IDs but recent changes' => [fn () => DB::table('publication_tasks')->where('id', 1)->update(['updated_at' => '2026-12-17 11:48:00'])],
    'post receipt' => [fn () => VkWallPost::factory()->forOffer(4)->forTask(2)->create()],
    'late media' => [fn () => DB::table('offer_images')->insert(['offer_id' => 4, 'original_url' => 'https://example.test/1', 'media_id' => 1, 'sort_order' => 1])],
    'existing product' => [fn () => DB::table('vk_products')->insert([
        'offer_id' => 4, 'agent_id' => 12, 'task_id' => 6, 'group_id' => 7, 'product_id' => 123,
    ])],
    'active cycle' => [fn () => DB::table('vk_loop_stories')->insert(['offer_id' => 4, 'task_id' => 4, 'is_active' => true])],
    'delayed job' => [fn () => DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => json_encode(['data' => ['command' => serialize(new UploadVkImagesJob(1))]]),
        'attempts' => 0, 'available_at' => time() + 600, 'created_at' => time(),
    ])],
]);

it('rolls back earlier cancellations and the ledger after a late failure', function (): void {
    DecemberPublicationBatch::seed();
    $code = decemberCommand()['confirmation'];
    DB::statement("CREATE TRIGGER stop_review BEFORE UPDATE ON publication_tasks
        WHEN NEW.id=491 BEGIN SELECT RAISE(ABORT, 'private-error-test'); END");
    decemberApply($code, null, 1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(0)
        ->and(DB::table('publication_tasks')->where('status', 'cancelled')->count())->toBe(0)
        ->and(PublicationTask::findOrFail(1)->error)->toBe('private-error-1');
    Queue::assertNothingPushed();
});

it('refuses to repeat an audited cancellation after manual state changes or partial ledger loss', function (): void {
    DecemberPublicationBatch::seed(1);
    $code = decemberCommand(['--publication' => 1])['confirmation'];
    decemberApply($code, 1);
    DB::table('publication_tasks')->where('id', 1)->update(['status' => 'failed']);
    decemberApply($code, 1, 1);
    DB::table('publication_tasks')->where('id', 1)->update(['status' => 'cancelled']);
    DB::table('publication_task_cancellations')->where('task_id', 4)->delete();
    decemberApply($code, 1, 1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(5);
});

it('does not silently cancel a story without its confirmed parent post', function (): void {
    DecemberPublicationBatch::seed(97);
    DB::table('vk_posts')->where('task_id', 489)->delete();
    $this->artisan('posting:cancel-december', ['--publication' => 97])
        ->expectsOutputToContain('Посты публикации №97')->assertExitCode(1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(0);
});

it('preserves partial media, unrelated queue jobs and never publishes on a late delivery', function (): void {
    DecemberPublicationBatch::seed(43);
    DB::table('offer_images')->insert(['offer_id' => 96, 'original_url' => 'https://example.test/1', 'media_id' => 123, 'sort_order' => 1]);
    DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => json_encode(['data' => ['command' => serialize(new UploadVkImagesJob(2530))]]),
        'attempts' => 0, 'available_at' => time(), 'created_at' => time(),
    ]);
    $code = decemberCommand(['--publication' => 43])['confirmation'];
    $this->artisan('posting:cancel-december', ['--publication' => 43, '--apply' => true, '--confirm' => $code])
        ->expectsOutputToContain('изменено 6')->assertSuccessful();
    $api = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $api);
    $this->app->call([new UploadVkImagesJob(253), 'handle']);
    expect($api->calls)->toBe([])
        ->and(DB::table('jobs')->count())->toBe(1)
        ->and(DB::table('offer_images')->value('media_id'))->toBe(123)
        ->and(DB::table('publication_tasks')->where('status', 'cancelled')->count())->toBe(6);
    Queue::assertNothingPushed();
});

it('does not apply an old preview after another process changes a receipt on a successful sibling', function (): void {
    DecemberPublicationBatch::seed(82);
    $code = decemberCommand(['--publication' => 82])['confirmation'];
    DB::table('vk_posts')->where('task_id', 436)->increment('post_id');
    decemberApply($code, 82, 1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(0);
});

it('rejects a tampered audit entry even on a later repeat', function (): void {
    DecemberPublicationBatch::seed(5);
    $code = decemberCommand(['--publication' => 5])['confirmation'];
    decemberApply($code, 5);
    DB::table('publication_task_cancellations')->where('task_id', 30)->update(['review' => 'unknown']);
    decemberApply($code, 5, 1);
    expect(DB::table('publication_task_cancellations')->count())->toBe(6);
});
