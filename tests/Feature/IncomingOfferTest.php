<?php

declare(strict_types=1);

use App\Enums\ScenarioType;
use App\Jobs\UploadVkImagesJob;
use App\Models\Agent;
use App\Models\Offer;
use App\Models\VkUser;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $agent = Agent::factory()->has(VkUser::factory(), 'vkUser')->create();
    $this->withToken(config('app.api_key'));
    $this->item = [
        'id' => 17, 'code' => 'unpriced-17', 'stage' => 3, 'status' => 'актив',
        'category' => 'квартира', 'deal' => 'продажа', 'url' => 'https://example.test/17',
        'agent' => ['phone' => '+'.$agent->phone], 'location' => ['city' => 'Кызыл', 'address' => 'Тест'],
    ];
    Queue::fake([UploadVkImagesJob::class]);
});

it('accepts a missing or null price for a new announcement after a draft', function (): void {
    $this->postJson('/offer', ['offers' => [$this->item]])->assertOk();
    $ready = $this->item + ['photos' => [['url' => 'https://example.test/17.jpg']]];
    $this->postJson('/offer', ['offers' => [$ready + ['price' => null]]])->assertOk();
    $offer = Offer::latest('id')->firstOrFail();
    expect($offer->price)->toBe(0)->and($offer->publication->scenario)->toBe(ScenarioType::ANNOUNCEMENT);
    $this->postJson('/offer', ['offers' => [$ready]])->assertUnprocessable()->assertJsonValidationErrors('offers.0.price');
    $this->postJson('/offer', ['offers' => [$ready + ['price' => 0]]])->assertOk();
    Queue::assertPushed(UploadVkImagesJob::class, 1);
});

it('rejects invalid prices and unpriced status changes before saving a batch', function (array $invalid): void {
    $this->postJson('/offer', ['offers' => [$this->item, array_replace($this->item, $invalid)]])
        ->assertUnprocessable()->assertJsonValidationErrors('offers.1.price');
    $this->assertDatabaseCount('offers', 0);
})->with([[['price' => 'не задана']], [['price' => []]], [['status' => 'архив']], [['status' => 'бронь']]]);

it('does not plan an unpriced change if a sale was accepted in the same batch', function (): void {
    $item = $this->item + ['photos' => [['url' => 'https://example.test/17.jpg']]];
    $this->postJson('/offer', ['offers' => [$item + ['price' => 100000], $item]])->assertOk();
    expect(Offer::latest('id')->first()->skip_reason)->toContain('Цена');
    $this->assertDatabaseCount('publications', 1);
});

it('reports a disabled, incomplete or failed technical notification honestly', function (): void {
    $api = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $api);
    config(['vk.notify_group_token' => '', 'vk.notify_peer_ids' => '']);
    $this->artisan('vk:daily-report')->expectsOutputToContain('отключена')->assertSuccessful();
    config(['vk.notify_group_token' => 'example']);
    $this->artisan('vk:daily-report')->assertFailed();
    expect($api->calls)->toBe([]);
    config(['vk.notify_peer_ids' => '1']);
    $api->setFailNext('RuntimeException', 'failed');
    $this->artisan('vk:daily-report')->doesntExpectOutput('Ежедневный отчёт отправлен')->assertFailed();
    $this->artisan('vk:daily-report')->expectsOutput('Ежедневный отчёт отправлен')->assertSuccessful();
    expect($api->calls)->toHaveCount(2);
});
