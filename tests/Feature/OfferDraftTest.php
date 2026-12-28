<?php

declare(strict_types=1);

use App\Actions\ReceiveOfferWebhookAction;
use App\Enums\OfferStatus;
use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Events\OfferCreatedEvent;
use App\Jobs\CreateVkPostJob;
use App\Jobs\UploadVkImagesJob;
use App\Listeners\ProcessOfferListener;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\VkUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $agent = Agent::factory()->has(VkUser::factory(), 'vkUser')->create();
    $this->withToken(config('app.api_key'));
    $this->item = [
        'id' => 190, 'code' => '219-190', 'price' => 695000, 'stage' => 3, 'status' => 'актив',
        'category' => 'квартира', 'deal' => 'продажа', 'url' => 'https://example.test/190',
        'agent' => ['phone' => '+'.$agent->phone],
        'location' => ['city' => 'Кызыл', 'address' => 'ул. Калинина, 24'],
    ];
    Queue::fake([UploadVkImagesJob::class, CreateVkPostJob::class]);
});

it('keeps new offers without usable media in draft across deliveries and recovery', function (): void {
    Event::fake([OfferCreatedEvent::class]);
    $this->postJson('/offer', ['offers' => [
        $this->item,
        $this->item + ['photos' => [], 'videos' => null],
        $this->item + ['photos' => [['url' => ' '], ['url' => null]], 'videos' => [[], null, 'invalid']],
    ]])->assertOk();
    $this->assertDatabaseCount('offers', 3);
    foreach (Offer::all() as $offer) {
        expect($offer->is_draft)->toBeTrue()
            ->and($offer->status())->toBe(OfferStatus::ACTIVE)
            ->and($offer->skip_reason)->toBeNull()
            ->and((bool) $offer->posting_pending)->toBeFalse();
        app(ProcessOfferListener::class)->handle(new OfferCreatedEvent(null, $offer->id));
    }
    Event::assertNotDispatched(OfferCreatedEvent::class);
    $this->artisan('posting:recover')->assertSuccessful();
    $this->assertDatabaseCount('publications', 0);
    $this->assertDatabaseCount('publication_tasks', 0);
    Queue::assertNothingPushed();
});

it('keeps waiting after a malformed snapshot with the same code and price', function (): void {
    $invalid = array_replace($this->item, ['category' => 'неизвестно']);
    $ready = $this->item + ['photos' => [['url' => 'https://example.test/1.jpg']]];
    $this->postJson('/offer', ['offers' => [$this->item, $invalid, $this->item, $ready]])->assertOk();
    [$draft, $skipped, $nextDraft, $published] = Offer::orderBy('id')->get()->all();
    expect($draft->is_draft)->toBeTrue()
        ->and($skipped->skip_reason)->toContain('категория')
        ->and($nextDraft->is_draft)->toBeTrue()
        ->and($published->posting_previous_offer_id)->toBeNull()
        ->and($published->publication->scenario)->toBe(ScenarioType::SALE);
    Queue::assertPushed(UploadVkImagesJob::class, 1);
});

it('starts exactly one initial scenario when photos follow drafts', function (int $price, ScenarioType $scenario): void {
    $this->item['price'] = $price;
    $ready = $this->item + ['photos' => [['url' => 'https://example.test/image.jpg']]];
    $this->postJson('/offer', ['offers' => [$this->item, $this->item, $ready, $ready]])->assertOk();

    [$first, $second, $created, $duplicate] = Offer::orderBy('id')->get()->all();
    expect($first->is_draft)->toBeTrue()->and($second->is_draft)->toBeTrue()
        ->and($created->is_draft)->toBeFalse()->and($created->posting_previous_offer_id)->toBeNull()
        ->and($created->publication->scenario)->toBe($scenario)
        ->and($created->images)->toHaveCount(1)
        ->and($duplicate->skip_reason)->toBe(ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE);
    $this->assertDatabaseCount('publications', 1);
    Queue::assertPushed(UploadVkImagesJob::class, 1);
})->with([[0, ScenarioType::ANNOUNCEMENT], [695000, ScenarioType::SALE]]);

it('recognizes video-only offers after an empty draft', function (array $media): void {
    $this->postJson('/offer', ['offers' => [$this->item, $this->item + $media]])->assertOk();
    $offer = Offer::latest('id')->firstOrFail();
    expect($offer->is_draft)->toBeFalse()->and($offer->publication->scenario)->toBe(ScenarioType::SALE)
        ->and($offer->publication->tasks()->orderBy('id')->get()->pluck('type')->all())->toBe([
            PublicationTaskType::VK_POST, PublicationTaskType::VK_REPOST, PublicationTaskType::VK_COMMENT,
            PublicationTaskType::VK_CHECK_VIDEOS,
        ])
        ->and($offer->payload['videos'])->toBe(['https://example.test/clip.mp4']);
    Queue::assertPushed(CreateVkPostJob::class, 1);
})->with([
    [['videos' => [['url' => 'https://example.test/clip.mp4']]]],
    [['videos' => ['https://example.test/clip.mp4']]],
    [['videos' => [['downloadUrl' => 'https://example.test/clip.mp4']]]],
    [['clipDownloadUrl' => 'https://example.test/clip.mp4']],
    [['originalReelDownloadUrl' => 'https://example.test/clip.mp4']],
    [['horizontalVideoDownloadUrl' => 'https://example.test/clip.mp4']],
    [['originalOverviewDownloadUrl' => 'https://example.test/clip.mp4']],
    [['photoReelDownloadUrl' => 'https://example.test/clip.mp4']],
    [['panoramaReels' => [['title' => 'Обзор', 'downloadUrl' => 'https://example.test/clip.mp4']]]],
]);

it('does not delay a withdrawal without media after a real publication', function (): void {
    $this->postJson('/offer', ['offers' => [$this->item + ['photos' => [['url' => 'https://example.test/a.jpg']]]]])->assertOk();
    $this->item['status'] = 'снято';
    Queue::fake();
    Event::fake([OfferCreatedEvent::class]);
    $this->postJson('/offer', ['offers' => [$this->item]])->assertOk();
    $offer = Offer::latest('id')->firstOrFail();
    expect($offer->is_draft)->toBeFalse()->and($offer->posting_previous_offer_id)->toBe(Offer::min('id'));
    Event::assertDispatched(OfferCreatedEvent::class, fn ($event) => $event->newOfferId === $offer->id);
});

it('keeps a late video in the duplicate snapshot without making another plan', function (): void {
    $photo = $this->item + ['photos' => [['url' => 'https://example.test/1.jpg', 'type' => 'Интерьер']]];
    $video = $photo + ['photoReelDownloadUrl' => 'https://example.test/clip.mp4'];
    $this->postJson('/offer', ['offers' => [$photo, $video]])->assertOk();

    [$accepted, $duplicate] = Offer::orderBy('id')->get()->all();
    expect($accepted->images->sole()->type)->toBe('Интерьер')
        ->and($duplicate->skip_reason)->toBe(ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE)
        ->and($duplicate->payload['photoReelDownloadUrl'])->toBe($video['photoReelDownloadUrl'])
        ->and($duplicate->payload)->not->toHaveKey('video_sources')
        ->and($duplicate->publications)->toBeEmpty()
        ->and($accepted->publication->tasks()->where('type', PublicationTaskType::VK_POST)->count())->toBe(1);
    Queue::assertPushed(UploadVkImagesJob::class, 1);
    $this->assertDatabaseCount('publications', 1);
});

it('preserves one flat video URL and the six separate source occurrences', function (): void {
    $url = 'https://example.test/clip.mp4?signature=test';
    $sources = array_fill_keys([
        'clipDownloadUrl', 'horizontalVideoDownloadUrl', 'originalReelDownloadUrl',
        'originalOverviewDownloadUrl', 'photoReelDownloadUrl',
    ], $url);
    $sources['panoramaReels'] = [['title' => 'Обзор', 'downloadUrl' => $url]];

    $this->postJson('/offer', ['offers' => [$this->item + $sources]])->assertOk();

    $payload = Offer::sole()->payload;
    expect($payload['videos'])->toBe([$url])
        ->and(array_column($payload['video_sources'], 'field'))->toBe(array_keys($sources))
        ->and($payload['video_sources'][5])->toBe([
            'url' => $url, 'field' => 'panoramaReels', 'index' => 0, 'key' => 'downloadUrl', 'title' => 'Обзор',
        ]);
});

it('does not reuse a photo from a replaced VK account or an unconfirmed owner', function (?int $ownerId): void {
    $agent = Agent::where('phone', ltrim($this->item['agent']['phone'], '+'))->firstOrFail();
    $agent->vkUser->update(['vk_user_id' => 53002]);
    $url = 'https://example.test/1.jpg';
    $request = $this->item + ['photos' => [['url' => $url]]];
    $this->postJson('/offer', ['offers' => [$request]])->assertOk();
    Offer::sole()->images->sole()->update(['media_id' => 123, 'vk_owner_id' => $ownerId]);

    $agent->vkUser->update(['vk_user_id' => 53003]);
    $request['price'] -= 20000;
    $this->postJson('/offer', ['offers' => [$request]])->assertOk();

    $photo = Offer::latest('id')->firstOrFail()->images->sole();
    expect($photo->media_id)->toBeNull()->and($photo->vk_owner_id)->toBeNull();
})->with([[53002], [null]]);

it('numbers valid photos in delivery order even with named and sparse keys', function (): void {
    $this->postJson('/offer', ['offers' => [$this->item + ['photos' => [
        'front' => ['url' => 'https://example.test/1.jpg'],
        15 => ['url' => ''],
        42 => ['url' => 'https://example.test/2.jpg'],
    ]]]])->assertOk();
    expect(Offer::sole()->images()->orderBy('id')->pluck('sort_order')->all())->toBe([0, 1]);
});

it('requeues photo preparation for a pending post with unverified legacy attachments', function (): void {
    $this->postJson('/offer', ['offers' => [$this->item + ['photos' => [['url' => 'https://example.test/1.jpg']]]]])->assertOk();
    $offer = Offer::sole();
    $offer->images()->update(['media_id' => 123, 'vk_owner_id' => null]);
    $post = $offer->publication->tasks()->where('type', PublicationTaskType::VK_POST)->sole();
    $post->parentTask->update(['status' => 'success']);
    $post->update(['status' => 'queued']);
    $vk = new \App\Services\Vk\FakeVkApiService;
    app()->instance(\App\Services\Vk\VkApiService::class, $vk);
    app()->call([new CreateVkPostJob($post->id), 'handle']);

    expect($post->fresh()->status->value)->toBe('waiting')
        ->and($post->parentTask->fresh()->status->value)->toBe('queued');
    Queue::assertPushed(UploadVkImagesJob::class, 2);
    $this->assertDatabaseCount('vk_posts', 0);
});
