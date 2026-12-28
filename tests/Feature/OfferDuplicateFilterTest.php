<?php

declare(strict_types=1);

use App\Actions\ReceiveOfferWebhookAction;
use App\Enums\OfferStatus;
use App\Models\Offer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('hides only marked duplicates by default and preserves the disabled filter when sorting', function (): void {
    $offers = Offer::factory()->state(['code' => '217-100', 'status' => OfferStatus::ACTIVE->value]);
    $original = $offers->create();
    $changed = $offers->create(['skip_reason' => 'Нет подходящего сценария']);
    $duplicate = $offers->create(['skip_reason' => ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE]);

    $this->withSession(['is_admin' => true])->get('/offers?code=217-100')
        ->assertOk()
        ->assertSee('name="hide_duplicates" value="1" checked', false)
        ->assertSee('class="offer-row align-top" data-offer-id="'.$original->id.'"', false)
        ->assertSee('class="offer-row align-top" data-offer-id="'.$changed->id.'"', false)
        ->assertDontSee('class="offer-row align-top" data-offer-id="'.$duplicate->id.'"', false);

    $response = $this->get('/offers?code=217-100&hide_duplicates=0')
        ->assertOk()
        ->assertDontSee('name="hide_duplicates" value="1" checked', false)
        ->assertSee('class="offer-row align-top" data-offer-id="'.$duplicate->id.'"', false)
        ->assertSee('hide_duplicates=0&amp;sort=code', false);

    expect(preg_match('/href="([^"]*sort=id&amp;dir=asc[^"]*)"/', $response->getContent(), $links))->toBe(1);
    $this->get(html_entity_decode($links[1]))->assertOk()->assertSeeInOrder([
        'data-offer-id="'.$original->id.'"',
        'data-offer-id="'.$changed->id.'"',
        'data-offer-id="'.$duplicate->id.'"',
    ], false);
});
