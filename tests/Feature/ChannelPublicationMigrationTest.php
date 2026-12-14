<?php

declare(strict_types=1);

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Models\Offer;
use App\Models\Publication;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('transfers completed actions, failures, dependencies and receipt keys before dropping the obsolete journal', function (): void {
    Schema::create('offer_channel_runs', function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('offer_id');
        $table->string('channel');
        $table->unsignedBigInteger('publication_id')->nullable();
        $table->string('scenario')->nullable();
        $table->string('state');
        $table->string('reason')->nullable();
        $table->json('plan')->nullable();
        $table->json('results')->nullable();
        $table->timestamps();
    });
    $offer = Offer::factory()->create();
    $vk = Publication::factory()->forOffer($offer)->create();
    $post = $vk->tasks()->create(['type' => PublicationTaskType::VK_POST, 'status' => PublicationTaskStatus::SUCCESS, 'external_id' => 'vk-id']);
    $old = now()->subDays(5);
    DB::table('offer_channel_runs')->insert([
        'id' => 80, 'offer_id' => $offer->id, 'channel' => 'vk', 'publication_id' => $vk->id,
        'scenario' => $vk->scenario->value, 'state' => 'vk_tasks', 'created_at' => $old, 'updated_at' => $old,
    ]);
    DB::table('offer_channel_runs')->insert([
        'id' => 90, 'offer_id' => $offer->id, 'channel' => 'ok', 'scenario' => 'sale', 'state' => 'failed',
        'reason' => 'Ошибка отправки', 'created_at' => $old, 'updated_at' => $old,
        'plan' => json_encode([
            ['id' => 'post', 'operation' => 'post', 'destination' => 'profile'],
            ['id' => 'moment', 'operation' => 'moment', 'destination' => 'profile', 'depends_on' => ['post']],
            ['id' => 'reshare-42', 'operation' => 'reshare', 'destination' => '42', 'depends_on' => ['post']],
            ['id' => 'product-42', 'operation' => 'product', 'destination' => '42'],
        ]),
        'results' => json_encode(['post' => '100', 'moment' => '101', 'moment_repeated_at' => now()->subDay()->toIso8601String()]),
    ]);
    DB::table('jobs')->insert([
        'queue' => 'default', 'attempts' => 0, 'available_at' => time(), 'created_at' => time(),
        'payload' => json_encode(['displayName' => 'App\\Jobs\\CreateOkPostJob', 'data' => ['command' => 'legacy runId=90']]),
    ]);
    $migration = require database_path('migrations/2026_12_11_000002_transfer_channel_publications.php');
    $migration->up();
    expect(Schema::hasTable('offer_channel_runs'))->toBeFalse()
        ->and(Publication::count())->toBe(2)
        ->and($post->fresh()->external_id)->toBe('vk-id')
        ->and(DB::table('jobs')->count())->toBe(0);
    $publication = Publication::where('channel', 'ok')->firstOrFail();
    $tasks = $publication->tasks->keyBy('action_key');
    expect($publication->reason)->toBeNull();
    expect($tasks['post']->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and($tasks['post']->external_id)->toBe('100')
        ->and($tasks['post']->idempotency_key)->toBe('offer-channel:90:post')
        ->and($tasks['moment']->dependent_task_id)->toBe($tasks['post']->id)
        ->and($tasks['moment']->result)->toHaveKey('moment_repeated_at')
        ->and($tasks['moment']->created_at->equalTo($old->startOfSecond()))->toBeTrue()
        ->and($tasks['reshare-42']->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($tasks['reshare-42']->error)->toBe('Ошибка отправки')
        ->and($tasks['product-42']->status)->toBe(PublicationTaskStatus::PENDING);
    // Re-running the upgrade after the source table is gone is safe.
    $migration->up();
    expect($publication->tasks()->count())->toBe(4);
});
