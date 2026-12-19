<?php

declare(strict_types=1);

use App\Enums\OfferStatus;
use App\Models\Offer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shows draft offers in the list and lets admins filter them', function (): void {
    Offer::factory()->create(['code' => 'draft-001', 'status' => OfferStatus::ACTIVE->value, 'is_draft' => true]);
    Offer::factory()->create(['code' => 'active-002', 'status' => OfferStatus::ACTIVE->value]);

    $this->withSession(['is_admin' => true])->get('/offers')
        ->assertOk()
        ->assertSee('draft-001')
        ->assertSee('data-status="draft"', false)
        ->assertSee('Ожидает фото или видео')
        ->assertSee('>Черновик</span>', false)
        ->assertSee('active-002');

    $this->get('/offers?status=draft')
        ->assertOk()
        ->assertSee('value="draft" selected', false)
        ->assertSee('draft-001')
        ->assertDontSee('active-002');
});

it('explains why a draft has no publication tasks', function (): void {
    $draft = Offer::factory()->create(['is_draft' => true]);

    $this->withSession(['is_admin' => true])->getJson(route('offers.status', $draft))
        ->assertOk()
        ->assertExactJson([
            'status' => 'draft',
            'tooltip' => 'Ожидает фото или видео',
            'channels' => [],
            'can_retry' => false,
            'tasks' => [],
        ]);

    $this->getJson(route('offers.tasks', $draft))
        ->assertOk()
        ->assertExactJson(['tasks' => [], 'empty_message' => 'Черновик. Ожидает фото или видео']);
});

it('marks a previous draft as historical after a newer object snapshot arrives', function (): void {
    $previous = Offer::factory()->create(['code' => 'draft-001', 'is_draft' => true]);
    $current = Offer::factory()->create(['code' => 'draft-001', 'is_draft' => true]);
    $historicalMessage = 'Получена более свежая запись об объекте';

    $this->withSession(['is_admin' => true])->get('/offers?status=draft')
        ->assertOk()
        ->assertSee($historicalMessage)
        ->assertDontSee('>актив</span>', false)
        ->assertSee('Ожидает фото или видео');

    $this->getJson(route('offers.status', $previous))->assertJsonPath('tooltip', $historicalMessage);
    $this->getJson(route('offers.status', $current))->assertJsonPath('tooltip', 'Ожидает фото или видео');

    Offer::factory()->create(['code' => 'draft-001', 'status' => OfferStatus::BOOKED->value]);

    $this->getJson(route('offers.tasks', $current))
        ->assertJsonPath('empty_message', 'Черновик. '.$historicalMessage);
});
