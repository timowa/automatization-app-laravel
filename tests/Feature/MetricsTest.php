<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PublicationTaskStatus;
use App\Jobs\UploadVkImagesJob;
use App\Models\Agent;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MetricsTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    public function createApplication()
    {
        $old = [$_SERVER['METRICS_TOKEN'] ?? null, $_ENV['METRICS_TOKEN'] ?? null];
        $_SERVER['METRICS_TOKEN'] = $_ENV['METRICS_TOKEN'] = 'metrics-secret';
        try {
            return parent::createApplication();
        } finally {
            [$_SERVER['METRICS_TOKEN'], $_ENV['METRICS_TOKEN']] = $old;
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = storage_path('framework/testing/metrics-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->path);
        config([
            'app.api_key' => 'webhook-secret',
            'metrics.stuck_seconds' => 600,
            'metrics.counters' => $this->path.'/counters.json',
            'logging.channels.monitoring.driver' => 'single',
            'logging.channels.monitoring.path' => $this->path.'/events.log',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);
        parent::tearDown();
    }

    public function test_access_requires_a_dedicated_bearer_secret_and_never_starts_a_session(): void
    {
        $this->get('/metriks')->assertUnauthorized()->assertContent('');
        $this->get('/metriks?token=metrics-secret')->assertUnauthorized();
        $this->withToken('webhook-secret')->get('/metriks')->assertUnauthorized();
        $this->withToken('metrics-secret')->get('/metriks')
            ->assertOk()->assertHeaderMissing('Set-Cookie')
            ->assertHeader('Content-Type', 'text/plain; version=0.0.4; charset=utf-8')
            ->assertSee('vk19_storage_size_bytes', false)
            ->assertSee('vk19_collector_up{collector="server"} 1'."\n", false)
            ->assertSee('vk19_queue_oldest_ready_seconds 0'."\n", false)
            ->assertSee('vk19_webhook_duplicate_ratio 0'."\n", false);
        config(['metrics.token' => '']);
        $this->get('/metriks')->assertNotFound();
        $this->postJson('/offer', [])->assertUnauthorized();
        $this->assertSame([], File::files($this->path));
    }

    public function test_validation_logs_only_schema_fields_and_rule_names(): void
    {
        $this->withToken('webhook-secret')->postJson('/offer', ['offers' => [[
            'code' => 'PRIVATE123', 'price' => 'SECRET_PRICE', 'agent' => ['phone' => 'secret_phone'],
            'photos' => [['url' => ['secret_url']]], 'status' => 'актив',
        ]]])->assertUnprocessable();
        $log = File::get($this->path.'/events.log');
        $this->assertStringContainsString('offers.*.price.Numeric', $log);
        $this->assertStringContainsString('offers.*.photos.*.url.String', $log);
        foreach (['PRIVATE123', 'SECRET_PRICE', 'secret_phone', 'secret_url'] as $value) {
            $this->assertStringNotContainsString($value, $log);
        }
    }

    public function test_processing_limits_depend_on_the_operation(): void
    {
        $this->freezeTime();
        foreach (['vk_post' => 120, 'vk_delete_archive_video' => 150, 'vk_story' => 210,
            'vk_upload_video' => 240, 'ok_upload_video' => 240, 'vk_upload_images' => 630] as $type => $limit) {
            foreach ([$limit - 1, $limit] as $age) {
                PublicationTask::factory()->withStatus(PublicationTaskStatus::PROCESSING)->create([
                    'type' => $type, 'updated_at' => now()->subSeconds($age),
                ]);
            }
            $this->withToken('metrics-secret')->get('/metriks')->assertOk()
                ->assertSee('vk19_task_processing_threshold_seconds{type="'.$type.'"} '.$limit."\n", false)
                ->assertSee('vk19_stuck_tasks{type="'.$type.'"} 1'."\n", false);
        }
    }

    public function test_queue_and_task_snapshots_are_read_only_and_have_bounded_labels(): void
    {
        $this->freezeTime();
        $now = now()->timestamp;
        foreach ([[null, -30], [null, 100], [$now - 300, -400], [$now, -10]] as [$reserved, $offset]) {
            DB::table('jobs')->insert([
                'queue' => 'private-queue', 'payload' => 'private-payload', 'attempts' => 0,
                'reserved_at' => $reserved, 'available_at' => $now + $offset, 'created_at' => $now - 500,
            ]);
        }
        DB::table('failed_jobs')->insert([
            'uuid' => 'job-uuid', 'connection' => 'database', 'queue' => 'default',
            'payload' => 'private-payload', 'exception' => 'private-exception',
        ]);
        config(['queue.connections.database.retry_after' => 210]);
        foreach (PublicationTaskStatus::cases() as $status) {
            PublicationTask::factory()->withStatus($status)->create([
                'updated_at' => now()->subMinutes(11), 'error' => 'private-error',
            ]);
        }
        $recent = PublicationTask::factory()->withStatus(PublicationTaskStatus::PROCESSING)->create();
        DB::table('publication_tasks')->where('id', $recent->id)->update(['type' => 'private-type']);

        DB::enableQueryLog();
        $text = $this->withToken('metrics-secret')->get('/metriks')->assertOk()->getContent();
        foreach (DB::getQueryLog() as $query) {
            $this->assertStringStartsWith('select ', strtolower($query['query']));
        }
        $this->assertStringEndsWith("\n", $text);
        $this->assertStringNotContainsString('private-', $text);
        foreach ([
            'queue_jobs{state="ready"} 1',
            'queue_jobs{state="delayed"} 1',
            'queue_jobs{state="reserved"} 2',
            'queue_expired_reservations 1',
            'queue_oldest_ready_seconds 30',
            'queue_failed_jobs 1',
            'stuck_tasks{type="vk_post"} 1',
            'stuck_tasks{type="other"} 0',
            'publication_tasks{type="other",status="processing"} 1',
        ] as $sample) {
            $this->assertStringContainsString("vk19_$sample\n", $text);
        }
        foreach (PublicationTaskStatus::cases() as $status) {
            $this->assertStringContainsString('vk19_publication_tasks{type="vk_post",status="'.$status->value.'"} 1'."\n", $text);
        }
    }

    public function test_completed_plans_are_counted_once_and_missing_tasks_are_not_successes(): void
    {
        $full = Publication::factory()->create(['metadata' => ['expected_actions' => ['a', 'b']]]);
        $partial = Publication::factory()->create(['metadata' => ['expected_actions' => ['a', 'b']]]);
        $wrong = Publication::factory()->create(['metadata' => ['expected_actions' => ['b']]]);
        $legacy = Publication::factory()->create();
        foreach ([$full, $partial, $wrong, $legacy] as $run) {
            PublicationTask::factory()->for($run)->withStatus(PublicationTaskStatus::SUCCESS)->create(['action_key' => 'a']);
        }
        PublicationTask::factory()->for($full)->withStatus(PublicationTaskStatus::SKIPPED)->create(['action_key' => 'b']);
        PublicationTask::factory()->withStatus(PublicationTaskStatus::CANCELLED)->create();
        Publication::factory()->create(['state' => 'skipped']);
        Publication::factory()->create(['state' => 'planning_failed']);
        $this->withToken('metrics-secret')->get('/metriks')->assertOk()
            ->assertSee('vk19_publications{outcome="complete"} 1'."\n", false)
            ->assertSee('vk19_publications{outcome="incomplete"} 3'."\n", false)
            ->assertSee('vk19_publications{outcome="legacy"} 1'."\n", false)
            ->assertSee('vk19_publications{outcome="skipped"} 1'."\n", false)
            ->assertSee('vk19_publications{outcome="cancelled"} 1'."\n", false);
    }

    public function test_webhook_journal_links_requests_and_results_without_exporting_private_fields(): void
    {
        $agent = Agent::factory()->has(VkUser::factory(), 'vkUser')->create(['phone' => '79953742476']);
        DB::table('agent_posting_channels')->insert(['agent_id' => $agent->id, 'channel' => 'ok', 'enabled' => true]);
        Queue::fake([UploadVkImagesJob::class]);
        $item = [
            'id' => 7, 'code' => '217-100', 'price' => 695000, 'stage' => 3, 'status' => 'актив',
            'category' => 'квартира', 'deal' => 'продажа', 'url' => 'https://example.org/private-url',
            'agent' => ['phone' => '+79953742476', 'name' => 'private-name'],
            'location' => ['city' => 'Кызыл', 'address' => 'private-address'],
            'token' => 'private-token', 'photos' => [['url' => 'https://example.org/private-photo']],
        ];
        $this->withToken('metrics-secret')->postJson('/offer', ['offers' => [['code' => 'private-code']]])->assertUnauthorized();
        $this->withToken('webhook-secret')->postJson('/offer', ['offers' => []])->assertUnprocessable();
        $this->withHeader('X-Request-Id', 'sample-1234')
            ->postJson('/offer', ['offers' => [$item, $item]])
            ->assertOk()->assertContent('OK')->assertHeader('X-Request-Id', 'sample-1234');
        $this->assertDatabaseCount('offers', 2);
        $this->assertDatabaseCount('publications', 2);
        Queue::assertPushed(UploadVkImagesJob::class, 1);
        $task = PublicationTask::firstOrFail();
        $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => 'private-error']);

        $log = File::get($this->path.'/events.log');
        $events = collect(explode("\n", trim($log)))->map(fn (string $line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame([401, 422, 200], $events->where('event_name', 'webhook.response')->pluck('http_status')->all());
        $request = $events->where('request_id', 'sample-1234');
        $publications = $request->where('event_name', 'publication.created')->pluck('context', 'context.channel');
        $this->assertSame('tasks', $publications['vk']['state']);
        $this->assertSame('sale', $publications['vk']['scenario']);
        $this->assertSame('skipped', $publications['ok']['state']);
        $this->assertNull($publications['ok']['scenario']);
        $this->assertNotNull($request->firstWhere('event_name', 'publication.task'));
        $this->assertContains('queued', $request->where('event_name', 'publication.task')->pluck('context.status')->all());
        $this->assertSame('failed', $events->last()['context']['status']);
        $this->assertSame('failed', $events->last()['context']['reason_code']);
        $offers = $request->where('event_name', 'webhook.offer')->pluck('context');
        $this->assertSame(['accepted', 'duplicate'], $offers->pluck('result')->all());
        foreach (['code', 'price', 'category', 'stage', 'status'] as $field) {
            $this->assertEquals($item[$field], $offers[0][$field]);
        }
        $this->assertSame('Кызыл', $offers[0]['city']);
        $text = $this->withToken('metrics-secret')->get('/metriks')->assertOk()->getContent();
        $this->assertStringContainsString('vk19_webhook_requests_total{class="4xx"} 2'."\n", $text);
        $this->assertStringContainsString('vk19_webhook_requests_total{class="2xx"} 1'."\n", $text);
        $this->assertStringContainsString('vk19_webhook_offers_total{result="duplicate"} 1'."\n", $text);
        $this->assertStringContainsString('vk19_webhook_duplicate_ratio 0.5'."\n", $text);
        foreach (['private-', '79953742476', 'webhook-secret', 'metrics-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $log.$text);
        }
        foreach (['217-100', 'sample-1234', 'Кызыл'] as $field) {
            $this->assertStringNotContainsString($field, $text);
        }
    }

    public function test_drafts_are_counted_separately_and_old_counter_files_remain_readable(): void
    {
        Agent::factory()->create(['phone' => '79953742476']);
        File::put(config('metrics.counters'), '{"accepted":1,"duplicate":1,"skipped":0}');
        $this->withToken('webhook-secret')->postJson('/offer', ['offers' => [[
            'id' => 190, 'code' => '219-190', 'price' => 695000, 'stage' => 3, 'status' => 'актив',
            'category' => 'квартира', 'deal' => 'продажа', 'url' => 'https://example.org/190',
            'agent' => ['phone' => '+79953742476'],
            'location' => ['city' => 'Кызыл', 'address' => 'ул. Калинина, 24'],
        ]]])->assertOk();
        $this->assertStringContainsString('"result":"draft"', File::get($this->path.'/events.log'));
        $text = $this->withToken('metrics-secret')->get('/metriks')->assertOk()
            ->assertSee('vk19_webhook_offers_total{result="draft"} 1'."\n", false)->getContent();
        $this->assertSame(1, preg_match('/^vk19_webhook_duplicate_ratio ([0-9.]+)$/m', $text, $match));
        $this->assertEqualsWithDelta(1 / 3, (float) $match[1], 0.000001);
    }

    public function test_broken_collectors_do_not_break_webhook_or_hide_other_metrics(): void
    {
        config(['queue.connections.database.table' => 'missing_queue']);
        File::put(config('metrics.counters'), '{');
        $this->withToken('webhook-secret')->postJson('/offer', [])->assertUnprocessable();
        $this->postJson('/offer', ['offers' => [[
            'id' => 8, 'code' => '217-101', 'price' => 695000, 'stage' => 3, 'status' => 'актив',
            'category' => 'квартира', 'deal' => 'продажа', 'url' => 'https://example.org/8',
            'agent' => ['phone' => '+70000000000'],
            'location' => ['city' => 'Кызыл', 'address' => 'private-address'],
        ]]])->assertOk()->assertContent('OK');
        $this->assertDatabaseCount('offers', 1);
        $this->assertDatabaseCount('publications', 0);
        $this->assertStringContainsString('"result":"skipped"', File::get($this->path.'/events.log'));
        $this->withToken('metrics-secret')->get('/metriks')->assertOk()
            ->assertSee('vk19_collector_up{collector="queue"} 0'."\n", false)
            ->assertSee('vk19_collector_up{collector="webhooks"} 0'."\n", false)
            ->assertSee('vk19_collector_up{collector="tasks"} 1'."\n", false)
            ->assertSee('vk19_storage_free_bytes', false)
            ->assertDontSee('missing_queue')->assertDontSee('SQLSTATE');
    }
}
