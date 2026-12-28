<?php

declare(strict_types=1);

use App\Models\Offer;
use App\Models\VkPostStat;
use App\Models\VkWallPost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('requires the API key before validating the external offer number', function (): void {
    $this->getJson('/api/get-stats')->assertUnauthorized();
    $this->withToken('invalid')->getJson('/api/get-stats?offer_id=123')->assertUnauthorized();
    $this->withToken(config('app.api_key'));
    $this->getJson('/api/get-stats')->assertStatus(400)->assertExactJson(['error' => 'offer_id is required']);
    $this->getJson('/api/get-stats?offer_id=123')->assertNotFound()->assertExactJson(['error' => 'Offer not found']);
});

it('returns only the latest figures for each VK post on the requested external offer', function (): void {
    $this->freezeSecond();
    $offer = Offer::factory()->create(['offer_id' => 52345]);
    $url = '/api/get-stats?offer_id=52345';
    $this->withToken(config('app.api_key'))->getJson($url)->assertOk()->assertExactJson([]);
    $post = VkWallPost::factory()->forOffer($offer->id)->create(['owner_id' => 52, 'post_id' => 9]);
    VkWallPost::factory()->forOffer($offer->id)->create(['owner_id' => 52, 'post_id' => 10]);
    $other = Offer::factory()->create(['offer_id' => 52346]);
    VkWallPost::factory()->forOffer($other->id)->create(['owner_id' => 52, 'post_id' => 11]);
    $latest = ['views' => 15, 'reposts' => 2, 'likes' => 4, 'comments' => 3];
    VkPostStat::create(['vk_post_id' => $post->id, ...$latest, 'views' => 1]);
    $this->travel(1)->minutes();
    VkPostStat::create(['vk_post_id' => $post->id, ...$latest]);

    $response = $this->getJson($url)->assertOk()->assertJsonCount(2);
    expect(collect($response->json())->pluck('total', 'vk_post_id')->all())->toEqual([
        '52_9' => $latest,
        '52_10' => ['views' => 0, 'likes' => 0, 'comments' => 0, 'reposts' => 0],
    ]);
});
