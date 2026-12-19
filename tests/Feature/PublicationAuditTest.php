<?php

declare(strict_types=1);

use App\Actions\ReceiveOfferWebhookAction;
use App\Enums\OfferStatus;
use App\Enums\PublicationTaskStatus as Status;
use App\Enums\PublicationTaskType as Type;
use App\Jobs\UploadVkImagesJob;
use App\Models\Offer;
use App\Models\OfferImage;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->offer = Offer::factory()->create();
    VkUser::factory()->create(['agent_id' => $this->offer->agent_id]);
    $this->pub = Publication::factory()->forOffer($this->offer)->create();
    $this->api = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $this->api);
    Queue::fake();
    Http::preventStrayRequests();
});

it('audits a late image duplicate without scheduling work or revealing payloads', function (): void {
    $task = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_LOOP_STORY)->withStatus(Status::FAILED)->create(['error' => 'private-token']);
    $copy = $this->offer->replicate();
    $copy->skip_reason = ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE;
    $copy->save();
    OfferImage::factory()->create(['offer_id' => $copy->id, 'original_url' => 'https://private-url.test/1']);
    DB::enableQueryLog();
    $code = Artisan::call('posting:audit', ['--json' => true, '--agent' => $this->offer->agent_id]);
    $raw = Artisan::output();
    $report = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    expect($code)->toBe(0)->and($raw)->not->toContain('private-token', 'private-url')
        ->and($report['review'][0]['issues'][0]['reason'])->toBe('late_images')
        ->and($report['review'][0]['late_images_offer_id'])->toBe($copy->id)
        ->and($report['totals']['confirmed_ratio'])->toEqual(0)
        ->and($report['totals']['without_plan_snapshot'])->toBe(1)
        ->and($this->api->calls)->toBe([]);
    foreach (DB::getQueryLog() as $query) {
        expect(strtolower($query['query']))->toStartWith('select ');
    }
    Queue::assertNothingPushed();
    Offer::factory()->create(['code' => $this->offer->code, 'status' => OfferStatus::ARCHIVE->value]);
    $this->artisan('posting:audit')->expectsOutputToContain('superseded')->assertSuccessful();
    expect($task->refresh()->status)->toBe(Status::FAILED);
});

it('separates missing planned tasks, unconfirmed sends, failed ancestors and actual post receipts', function (): void {
    $this->pub->update(['metadata' => ['expected_actions' => ['post', 'product', 'story', 'other', 'missing']]]);
    $post = PublicationTask::factory()->for($this->pub)->withStatus(Status::SUCCESS)->create(['action_key' => 'post']);
    VkWallPost::factory()->forOffer($this->offer->id)->forTask($post->id)->create();
    $failed = PublicationTask::factory()->for($this->pub)->ofType(Type::VK_CREATE_PRODUCT)->withStatus(Status::FAILED)
        ->create(['action_key' => 'product', 'result' => ['vk_creation' => ['product_1' => null]]]);
    PublicationTask::factory()->for($this->pub)->ofType(Type::VK_STORY)->dependsOn($failed)->create(['action_key' => 'story']);
    PublicationTask::factory()->for($this->pub)->ofType(Type::VK_REPOST)->withStatus(Status::SUCCESS)->create(['action_key' => 'other']);
    PublicationTask::factory()->for($this->pub)->withStatus(Status::SKIPPED)->create();
    PublicationTask::factory()->for($this->pub)->withStatus(Status::CANCELLED)->create();
    Artisan::call('posting:audit', ['--json' => true, '--publication' => $this->pub->id]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['totals'])->toMatchArray(['required' => 5, 'confirmed' => 1, 'skipped' => 1, 'cancelled' => 1, 'confirmed_ratio' => 0.2])
        ->and(array_column($report['review'][0]['issues'], 'reason'))->toEqualCanonicalizing(['missing_task', 'verify_remote', 'blocked', 'missing_receipt'])
        ->and(array_column($report['review'][0]['issues'], 'blocked_by'))->toContain($failed->id);
});

it('counts only recorded plans with the expected actions as complete', function (): void {
    $post = PublicationTask::factory()->for($this->pub)->withStatus(Status::SUCCESS)->create(['action_key' => 'post']);
    VkWallPost::factory()->forOffer($this->offer->id)->forTask($post->id)->create();
    $audit = function (): array {
        Artisan::call('posting:audit', ['--json' => true]);

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['totals'];
    };
    expect($audit())->toMatchArray(['complete' => 0, 'legacy_confirmed' => 1, 'confirmed' => 1]);
    $this->pub->update(['metadata' => ['expected_actions' => ['story']]]);
    expect($audit())->toMatchArray(['complete' => 0, 'legacy_confirmed' => 0, 'required' => 2]);
    $this->pub->update(['metadata' => ['expected_actions' => ['post']]]);
    expect($audit())->toMatchArray(['complete' => 1, 'legacy_confirmed' => 0, 'required' => 1]);
});

it('records action keys at planning time and filters publication dates inclusively', function (): void {
    $this->withToken(config('app.api_key'));
    Queue::fake([UploadVkImagesJob::class]);
    $this->postJson('/offer', ['offers' => [[
        'id' => 91, 'code' => 'P2-91', 'stage' => 3, 'status' => 'актив', 'price' => 750000,
        'category' => 'квартира', 'deal' => 'продажа', 'url' => 'https://example.test/91',
        'agent' => ['phone' => '+'.$this->offer->agent->phone], 'location' => ['city' => 'Кызыл', 'address' => 'Тест'],
        'photos' => [['url' => 'https://example.test/image.jpg']],
    ]]])->assertOk();
    $pub = Publication::latest('id')->first();
    expect($pub->metadata['expected_actions'])->toEqualCanonicalizing($pub->tasks->pluck('action_key')->all());
    Artisan::call('posting:audit', ['--json' => true, '--from' => now()->toDateString(), '--to' => now()->toDateString()]);
    expect(json_decode(Artisan::output(), true)['totals']['publications'])->toBe(2);
    $this->artisan('posting:audit', ['--from' => 'bad'])->assertExitCode(2);
    $this->artisan('posting:audit', ['--agent' => -5])->assertExitCode(2);
});
