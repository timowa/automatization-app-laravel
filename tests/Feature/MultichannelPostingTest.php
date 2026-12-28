<?php

declare(strict_types=1);

use App\DTO\OfferChanged;
use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Enums\ScenarioType;
use App\Events\OfferCreatedEvent;
use App\Jobs\CreateOkMomentJob;
use App\Jobs\CreateOkPostJob;
use App\Jobs\CreateOkRepostJob;
use App\Jobs\CreateVkLoopStoryJob;
use App\Jobs\CreateVkPostJob;
use App\Jobs\ExecuteChannelTaskJob;
use App\Jobs\PublishOkProductJob;
use App\Jobs\UploadVkImagesJob;
use App\Listeners\ProcessOfferListener;
use App\Logging\StructuredJsonFormatter;
use App\Models\Agent;
use App\Models\ChannelGroup;
use App\Models\Offer;
use App\Models\Publication;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use App\Models\VkUser;
use App\Services\Ok\AgentOkAuthorization;
use App\Services\Ok\OkGroupPhotoUploader;
use App\Services\Posting\ChannelHandler;
use App\Services\Posting\ChannelResultPresenter;
use App\Services\Vk\FakeVkApiService;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\VkApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

final class TestPostingChannel implements ChannelHandler
{
    public array $sent = [];

    public bool $fail = false;

    public ?array $actions = null;

    public ?string $failedDestination = null;

    public function connected(Agent $agent): bool
    {
        return true;
    }

    public function supports(string $operation): bool
    {
        return $this->actions !== null || $operation === 'post';
    }

    public function plan(OfferChanged $change, Builder $history): ?array
    {
        $scenario = $change->previous === null ? 'sale'
            : ($history->where('scenario', 'sale')->exists() ? 'price_changed' : null);

        return $scenario === null ? null : [
            'scenario' => $scenario,
            'actions' => $this->actions ?? [
                ['id' => 'post', 'operation' => 'post', 'destination' => 'profile'],
                ['id' => 'comment', 'operation' => 'comment', 'destination' => 'profile', 'depends_on' => ['post']],
                ['id' => 'repost', 'operation' => 'repost', 'destination' => 'group', 'depends_on' => ['post']],
            ],
        ];
    }

    public function send(Offer $offer, string $operation, string $destination, array $dependencies, string $key, string $scenario): string
    {
        if ($this->fail || $destination === $this->failedDestination) {
            throw new RuntimeException('Secret error must stay private');
        }

        $this->sent[$key] = [$operation, $destination, $dependencies];

        return 'external-'.$offer->id;
    }
}

beforeEach(function (): void {
    $this->vk = new FakeVkApiService;
    $this->app->instance(VkApiService::class, $this->vk);
    $this->second = new TestPostingChannel;
    $this->app->instance(TestPostingChannel::class, $this->second);
    config(['posting.channels.test' => [
        'label' => 'Тестовый канал',
        'enabled' => true,
        'default' => true,
        'handler' => TestPostingChannel::class,
    ]]);
});

function postingAgent(string $phone = '79953742476', bool $vk = true): Agent
{
    $factory = Agent::factory();

    return ($vk ? $factory->has(VkUser::factory(), 'vkUser') : $factory)->create(['phone' => $phone]);
}

function sendPostingOffer(TestCase $test, Agent $agent, string $code = '217-100', int $price = 695000, string $status = 'актив', array $photos = [], string $city = 'Кызыл'): Offer
{
    if ($photos === [] && $agent->vkUser()->exists()) {
        $photos = [['url' => 'https://example.test/image.jpg']];
        $generator = Mockery::mock(VkStoriesGenerator::class);
        $generator->shouldReceive('generate')->andReturnUsing(
            static fn () => tempnam(sys_get_temp_dir(), 'fake-story-')
        );
        app()->instance(VkStoriesGenerator::class, $generator);
    }
    $test->withHeader('Authorization', 'Bearer '.config('app.api_key'))->postJson('/offer', ['offers' => [[
        'id' => 53226,
        'code' => $code,
        'created' => 1784707652,
        'updated' => 1784707652,
        'url' => 'https://example.test/offer/53226',
        'category' => 'квартира',
        'deal' => 'продажа',
        'status' => $status,
        'stage' => 3,
        'price' => $price,
        'rooms' => 2,
        'totalArea' => '51.6',
        'location' => ['city' => $city, 'address' => 'ул. Калинина, 24'],
        'agent' => ['phone' => '+'.$agent->phone, 'name' => $agent->name],
        'photos' => $photos,
        'videos' => $photos === [] ? [['url' => 'https://example.test/clip.mp4']] : [],
    ]]])->assertOk();

    return Offer::latest('id')->firstOrFail();
}

function postingRun(Offer $offer, string $channel): Publication
{
    return $offer->publications()->where('channel', $channel)->firstOrFail();
}

function postingState(Publication $publication): string
{
    return collect(app(ChannelResultPresenter::class)->present($publication->offer->fresh()))
        ->firstWhere('channel', $publication->channel)['state'];
}

function postingResults(Publication $publication): array
{
    return $publication->tasks()->where('status', 'success')->whereNotNull('external_id')->pluck('external_id', 'action_key')->all();
}

it('processes the same webhook snapshot through VK and a channel that only posts', function (): void {
    $offer = sendPostingOffer($this, postingAgent());

    $this->assertDatabaseCount('offers', 1);
    expect($offer->publications()->count())->toBe(2)
        ->and($offer->publications()->where('state', 'tasks')->count())->toBe(2)
        ->and($offer->publication->scenario)->toBe(ScenarioType::SALE)
        ->and($offer->publication->tasks)->toHaveCount(7)
        ->and(array_column($this->vk->calls, 'method'))->toContain('wallPost')
        ->and(array_values($this->second->sent))->toBe([['post', 'profile', []]])
        ->and(postingResults(postingRun($offer, 'test')))->toBe(['post' => 'external-'.$offer->id]);
});

it('keeps publication history isolated in both directions', function (): void {
    $agent = postingAgent(vk: false);
    $first = sendPostingOffer($this, $agent);

    expect($first->publication)->toBeNull()->and(postingState(postingRun($first, 'test')))->toBe('success');
    VkUser::factory()->create(['agent_id' => $agent->id]);
    $next = sendPostingOffer($this, $agent, price: 600000);
    expect($next->publication)->toBeNull()->and(postingRun($next, 'test')->scenario->value)->toBe('price_changed');

    config(['posting.channels.test.enabled' => false]);
    $vkOnly = sendPostingOffer($this, $agent, '217-101');
    expect($vkOnly->publication->scenario)->toBe(ScenarioType::SALE);
    config(['posting.channels.test.enabled' => true]);
    $next = sendPostingOffer($this, $agent, '217-101', 600000);

    expect($next->publication->scenario)->toBe(ScenarioType::PRICE_CHANGED)
        ->and(postingState(postingRun($next, 'test')))->toBe('skipped');
});

it('reports channels separately and retries only the channel that failed', function (): void {
    $this->second->fail = true;
    $offer = sendPostingOffer($this, postingAgent());
    $run = postingRun($offer, 'test');
    $posts = collect($this->vk->calls)->where('method', 'wallPost')->count();

    $this->withSession(['is_admin' => true])->get("/offers/{$offer->id}/status")
        ->assertOk()->assertJsonFragment(['channel' => 'test', 'state' => 'failed', 'status' => 'Не выполнено'])
        ->assertJsonFragment(['channel' => 'vk'])->assertDontSee('Secret error');

    $this->second->fail = false;
    $this->from('/offers')->post(route('offers.channels.retry', [$offer, 'test']))->assertRedirect('/offers');
    expect(postingState($run->refresh()))->toBe('success')
        ->and(collect($this->vk->calls)->where('method', 'wallPost')->count())->toBe($posts)
        ->and($this->second->sent)->toHaveCount(1);
});

it('enforces global and personal permissions without interrupting the other channel', function (): void {
    $one = postingAgent();
    $two = postingAgent('79959999999');
    $this->withSession(['is_admin' => true])->post(route('agents.posting.update', [$one, 'vk']), ['enabled' => '0'])->assertRedirect();
    $disabled = sendPostingOffer($this, $one);
    $enabled = sendPostingOffer($this, $two, '217-101');
    expect($disabled->publication)->toBeNull()->and($enabled->publication)->not->toBeNull()
        ->and(postingState(postingRun($disabled, 'test')))->toBe('success');

    config(['posting.channels.vk.enabled' => false]);
    $other = sendPostingOffer($this, $two, '217-102');
    expect($other->publication)->toBeNull()->and(postingState(postingRun($other, 'test')))->toBe('success');
    $this->get('/offers?code=217-102')->assertOk()
        ->assertSee('ВКонтакте — Не выполнено')
        ->assertDontSee('Автопубликация выключена для канала');
    config(['posting.channels.vk.enabled' => true]);
    $this->artisan('posting:recover')->assertSuccessful();
    expect($other->refresh()->publication)->toBeNull();
});

it('blocks queued and manually retried VK tasks and stops cyclic stories after switching off', function (): void {
    Queue::fake([CreateVkPostJob::class, CreateVkLoopStoryJob::class]);
    $agent = postingAgent();
    $offer = sendPostingOffer($this, $agent);
    $queued = $offer->publication->tasks()->where('type', PublicationTaskType::VK_POST)->firstOrFail();
    $loopTask = $offer->publication->tasks()->where('type', PublicationTaskType::VK_LOOP_STORY)->firstOrFail();
    $loop = VkLoopStory::create(['offer_id' => $offer->id, 'task_id' => $loopTask->id, 'is_active' => true]);
    expect($queued->status)->toBe(PublicationTaskStatus::QUEUED);
    config(['posting.channels.vk.enabled' => false]);
    $this->app->call([new CreateVkPostJob($queued->id), 'handle']);
    expect($queued->refresh()->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($queued->error)->toBe('Автопубликация выключена для канала');
    $this->artisan('publication:task-repeat', ['taskId' => $queued->id])->assertFailed();
    $this->withSession(['is_admin' => true])->postJson("/offers/{$offer->id}/retry")->assertUnprocessable();
    $this->artisan('vk:publish-loop-stories')->assertSuccessful();
    expect($loop->refresh()->is_active)->toBeFalse()
        ->and(array_column($this->vk->calls, 'method'))->toBe(['uploadWallPhoto'])
        ->and(postingState(postingRun($offer, 'test')))->toBe('success');
});

it('recovers persisted work after listener delivery and VK enqueue failures without rebuilding the plan', function (): void {
    Event::fake([OfferCreatedEvent::class]);
    $offer = sendPostingOffer($this, postingAgent());
    expect((bool) $offer->posting_pending)->toBeTrue();
    Event::assertDispatched(OfferCreatedEvent::class);

    $realBus = Bus::getFacadeRoot();
    $bus = Bus::partialMock();
    $bus->shouldReceive('dispatchNow')->andReturnUsing($realBus->dispatchNow(...));
    $bus->shouldReceive('dispatch')->andReturnUsing(function ($job) use ($realBus) {
        if ($job instanceof UploadVkImagesJob) {
            throw new RuntimeException('Queue unavailable');
        }

        return $realBus->dispatch($job);
    });

    $this->artisan('posting:recover')->assertSuccessful();
    $run = postingRun($offer, 'vk');
    $publicationId = $run->id;
    expect($offer->publication->tasks()->where('status', PublicationTaskStatus::PENDING)->count())->toBe(1)
        ->and(postingState(postingRun($offer, 'test')))->toBe('success');

    Bus::swap($realBus);
    $event = new OfferCreatedEvent(null, $offer->id);
    $this->app->make(ProcessOfferListener::class)->handle($event);
    $this->app->make(ProcessOfferListener::class)->handle($event);
    $this->artisan('posting:recover')->assertSuccessful();

    $this->assertDatabaseCount('publications', 2);
    expect($run->refresh()->id)->toBe($publicationId)
        ->and($offer->publications()->count())->toBe(2)
        ->and($offer->publication->tasks()->count())->toBe(7)
        ->and($this->second->sent)->toHaveCount(1)
        ->and(collect($this->vk->calls)->where('method', 'wallPost')->count())->toBe(1);
});

it('publishes a listing with photos to OK without a VK account', function (): void {
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['access_token' => 'private-token', 'expires_at' => now()->addHour()]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(
        new Client(['handler' => HandlerStack::create($mock = new MockHandler([
            new Response(200, [], '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["first"]}'),
            new Response(200, [], '{"photos":{"first":{"token":"photo-token"}}}'),
            new Response(200, [], '"123456789"'),
        ]))]),
    ));
    config(['posting.channels.ok.enabled' => false, 'posting.channels.test.enabled' => false]);
    $this->withSession(['is_admin' => true])->get(route('agents.edit', $agent->id))
        ->assertOk()
        ->assertSee('Автопубликация выключена для канала')
        ->assertDontSee('Публикация пока недоступна');
    config(['posting.channels.ok.enabled' => true]);
    $this->withSession(['is_admin' => true])->post(route('agents.posting.update', [$agent, 'ok']), ['enabled' => '1']);
    $this->get(route('agents.edit', $agent->id))->assertOk()->assertDontSee('private-token');
    Queue::fake([CreateOkPostJob::class]);
    $offer = sendPostingOffer($this, $agent, 'ok-'.Str::random(8));
    $imageUrl = 'https://kyzyl.brokerplus.ru/images/listing.jpg';
    $offer->images()->create(['original_url' => $imageUrl, 'sort_order' => 0]);
    Http::fake([$imageUrl => Http::response('photo', 200, ['Content-Type' => 'image/jpeg'])]);

    $run = postingRun($offer, 'ok');
    expect($run->tasks()->where('action_key', 'post')->first()->status)->toBe(PublicationTaskStatus::QUEUED);
    Queue::assertPushed(CreateOkPostJob::class, 1);
    $task = $run->tasks()->where('action_key', 'post')->firstOrFail();
    $job = new CreateOkPostJob($task->id);
    $this->app->call([$job, 'handle']);
    $task->update(['status' => PublicationTaskStatus::QUEUED, 'external_id' => null]);
    $this->app->call([$job, 'handle']);

    parse_str((string) $mock->getLastRequest()->getBody(), $parameters);
    $attachment = json_decode($parameters['attachment'], true, flags: JSON_THROW_ON_ERROR);
    expect(postingState($run->refresh()))->toBe('success')
        ->and(postingResults($run))->toBe(['post' => '123456789'])
        ->and($parameters['method'])->toBe('mediatopic.post')
        ->and($parameters['type'])->toBe('USER')
        ->and($attachment['media'][0]['text'])->toContain('Калинина')
        ->and($attachment['media'][1])->toBe(['type' => 'photo', 'list' => [['id' => 'photo-token']]])
        ->and($this->vk->calls)->toBe([]);
    Http::assertSentCount(1);
});

it('logs the OK API error and publication context without the access token', function (): void {
    $agent = postingAgent(vk: false);
    $token = 'private-ok-test-token';
    $agent->okAccount()->create(['access_token' => $token, 'expires_at' => now()->addHour()]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(
        new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(403, [], json_encode([
                'error_code' => 200,
                'error_msg' => 'Permission denied for '.$token,
                'error_field' => 'type',
            ], JSON_THROW_ON_ERROR)),
        ]))]),
    ));
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $logger = Log::channel('ok')->getLogger();
    $log = new TestHandler(bubble: false);
    $log->setFormatter(new StructuredJsonFormatter(logChannel: 'ok'));
    $logger->pushHandler($log);

    $offer = sendPostingOffer($this, $agent, 'ok-error-'.Str::random(8));
    $run = postingRun($offer, 'ok');
    $records = $log->getRecords();

    expect(postingState($run))->toBe('failed')
        ->and($run->tasks()->where('action_key', 'post')->first()->error)->toBe(\App\Services\Ok\OkPublicationAccess::RECONNECT)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->context)->toMatchArray([
            'publication_id' => $run->id,
            'offer_id' => $offer->id,
            'agent_id' => $agent->id,
            'channel' => 'ok',
            'action_operation' => 'post',
            'operation' => 'mediatopic.post',
            'destination' => 'profile',
            'http_status' => 403,
            'ok_error_code' => 200,
            'ok_error_message' => 'Permission denied for [redacted]',
            'ok_error_field' => 'type',
        ])
        ->and($records[0]->formatted)->toContain('"exception_message":"OK API returned error 200."')
        ->toContain('"ok_error_message":"Permission denied for [redacted]"')
        ->not->toContain($token);
});

it('rolls back tasks on preparation failure and retries only the affected channel', function (): void {
    PublicationTask::creating(function ($task): void {
        if ($task->type === PublicationTaskType::VK_POST) {
            throw new RuntimeException('Preparation failed');
        }
    });
    try {
        $offer = sendPostingOffer($this, postingAgent());
    } finally {
        PublicationTask::flushEventListeners();
    }
    expect($offer->publication)->toBeNull()
        ->and(postingState(postingRun($offer, 'vk')))->toBe('planning_failed')
        ->and(postingState(postingRun($offer, 'test')))->toBe('success');
    expect(postingRun($offer, 'vk')->tasks()->count())->toBe(0);
    $this->withSession(['is_admin' => true])->post(route('offers.channels.retry', [$offer, 'vk']))->assertRedirect();
    $this->artisan('posting:recover')->assertSuccessful();
    expect($offer->fresh()->publication->tasks)->toHaveCount(7)
        ->and($this->second->sent)->toHaveCount(1);
    $this->assertDatabaseCount('publications', 2);
});

it('rechecks a queued second-channel action against its own personal setting', function (): void {
    Queue::fake([ExecuteChannelTaskJob::class]);
    $agent = postingAgent();
    $offer = sendPostingOffer($this, $agent);
    $run = postingRun($offer, 'test');
    $this->withSession(['is_admin' => true])->post(route('agents.posting.update', [$agent, 'test']), ['enabled' => '0']);
    $this->app->call([new ExecuteChannelTaskJob($run->tasks()->firstOrFail()->id), 'handle']);

    expect(postingState($run->refresh()))->toBe('failed')
        ->and($run->tasks()->where('action_key', 'post')->first()->error)->toBe('Автопубликация выключена для агента')
        ->and($this->second->sent)->toBe([])
        ->and(array_column($this->vk->calls, 'method'))->toContain('wallPost');
});

it('keeps internal story cleanup running while VK posting is disabled', function (): void {
    $agent = postingAgent();
    $offer = sendPostingOffer($this, $agent);
    $task = $offer->publication->tasks()->where('type', PublicationTaskType::VK_LOOP_STORY)->firstOrFail();
    $loop = VkLoopStory::where('task_id', $task->id)->sole();
    $this->vk->reset();
    config(['posting.channels.vk.enabled' => false]);
    $booked = sendPostingOffer($this, $agent, status: 'бронь');

    expect($booked->publication->tasks->pluck('type')->all())->toBe([PublicationTaskType::VK_END_LOOP_STORY])
        ->and($loop->refresh()->is_active)->toBeFalse()
        ->and($this->vk->calls)->toBe([]);
});

it('creates one durable VK plan when two processes handle the same event', function (): void {
    $database = tempnam(sys_get_temp_dir(), 'posting-race-');
    $start = $database.'.start';
    $processes = [];
    // SQLite takes its write lock at the transaction boundary for this test.
    $bootstrap = <<<'CODE'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $argv[1],
            'database.connections.sqlite.busy_timeout' => 5000,
            'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
            'queue.default' => 'database',
            'queue.connections.database.connection' => 'sqlite',
        ]);
        CODE;
    $process = fn (string $code, int $worker = 0) => new Process(
        [PHP_BINARY, '-r', $bootstrap."\n".$code, $database, (string) $worker],
        base_path(),
        ['APP_ENV' => 'testing', 'APP_ROUTES_CACHE' => $database.'.routes', 'APP_CONFIG_CACHE' => $database.'.config'],
        timeout: 15,
    );

    try {
        $process(<<<'CODE'
            Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
            $agent = App\Models\Agent::factory()->has(App\Models\VkUser::factory(), 'vkUser')->create();
            App\Models\Offer::factory()->create(['agent_id' => $agent->id, 'posting_pending' => true]);
            CODE)->mustRun();

        $deliver = <<<'CODE'
            touch($argv[1].'.ready-'.$argv[2]);
            while (! file_exists($argv[1].'.start')) {
                usleep(1000);
            }
            $app->make(App\Listeners\ProcessOfferListener::class)->handle(new App\Events\OfferCreatedEvent(null, 1));
            CODE;
        foreach (range(1, 2) as $worker) {
            $processes[$worker] = $process($deliver, $worker);
            $processes[$worker]->start();
        }
        $deadline = microtime(true) + 10;
        while (! is_file($database.'.ready-1') || ! is_file($database.'.ready-2')) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Оба процесса должны завершить загрузку Laravel до старта.');
            }
            usleep(1000);
        }
        touch($start);
        foreach ($processes as $worker) {
            expect($worker->wait())->toBe(0, $worker->getErrorOutput());
        }

        $pdo = new PDO('sqlite:'.$database);
        expect((int) $pdo->query("select count(*) from publications where channel = 'vk'")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('select count(*) from publications')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('select count(*) from publication_tasks')->fetchColumn())->toBe(7)
            ->and((int) $pdo->query('select count(*) from jobs')->fetchColumn())->toBe(1);
    } finally {
        $pdo = null;
        foreach ($processes as $worker) {
            $worker->stop();
        }
        foreach ([$start, $database.'.ready-1', $database.'.ready-2', $database] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
});

it('plans OK group tasks only for the next eligible publication after adding a group', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $agent = postingAgent(vk: false);
    $account = $agent->okAccount()->create(['access_token' => 'fake-before']);
    $mock = new MockHandler([new Response(200, [], '"101"')]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(
        new Client(['handler' => HandlerStack::create($mock)]),
    ));
    $code = 'ok-'.Str::random(8);
    $original = postingRun(sendPostingOffer($this, $agent, $code), 'ok');
    expect(postingResults($original))->toBe(['post' => '101']);

    $group = '70000000000001';
    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 2, 'group_id' => $group]);
    $account->update(['access_token' => 'fake-after']);
    $this->artisan('posting:recover')->assertSuccessful();
    $duplicate = sendPostingOffer($this, $agent, $code);
    expect($duplicate->skip_reason)->toBe(\App\Actions\ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE)
        ->and($duplicate->publications()->exists())->toBeFalse()
        ->and($original->tasks()->orderBy('id')->pluck('action_key')->all())->toBe(['post']);

    Queue::fake([CreateOkPostJob::class, PublishOkProductJob::class, CreateOkRepostJob::class]);
    $next = postingRun(sendPostingOffer($this, $agent, $code, 685000), 'ok');
    $tasks = $next->tasks->keyBy('action_key');
    expect($tasks)->toHaveCount(3)
        ->and($tasks["reshare-$group"]->dependent_task_id)->toBe($tasks['post']->id)
        ->and($tasks["reshare-$group"]->status)->toBe(PublicationTaskStatus::WAITING)
        ->and($tasks["product-$group"]->dependent_task_id)->toBe($tasks["reshare-$group"]->id)
        ->and($tasks["product-$group"]->status)->toBe(PublicationTaskStatus::WAITING);
    Queue::assertNotPushed(CreateOkRepostJob::class);
    Queue::assertNotPushed(PublishOkProductJob::class);
    $mock->append(new Response(200, [], '"102"'));
    $this->app->call([new CreateOkPostJob($tasks['post']->id), 'handle']);
    Queue::assertPushed(CreateOkRepostJob::class, 1);
    $mock->append(new Response(200, [], '"103"'));
    $this->app->call([new CreateOkRepostJob($tasks["reshare-$group"]->id), 'handle']);
    Queue::assertPushed(PublishOkProductJob::class, 1);
});

it('keeps the OK product waiting when the profile post fails', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['access_token' => 'fake']);
    ChannelGroup::factory()->create(['channel' => 'ok', 'group_id' => 111, 'city' => 2]);
    $mock = new MockHandler([
        new Response(200, [], '{"error_code":100,"error_msg":"Rejected post"}'),
    ]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($mock)])));

    $run = postingRun(sendPostingOffer($this, $agent, 'ok-'.Str::random(8)), 'ok');
    $tasks = $run->tasks->keyBy('action_key');
    expect($tasks['post']->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($tasks['reshare-111']->status)->toBe(PublicationTaskStatus::WAITING)
        ->and($tasks['product-111']->status)->toBe(PublicationTaskStatus::WAITING)
        ->and(postingResults($run))->toBe([]);
});

it('waits for the reshare to succeed in each OK group before creating its product', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['access_token' => 'fake']);
    foreach ([111, 222] as $group) {
        ChannelGroup::factory()->create(['channel' => 'ok', 'group_id' => $group, 'city' => 2]);
    }
    $mock = new MockHandler(array_map(static fn ($body) => new Response(200, [], $body), [
        '"100"', '{"error_code":200,"error_msg":"errors.group.cannot_create_suggested_topic"}',
        '"200"', '{"success":true,"product_id":"201"}',
        '"300"', '{"success":true,"product_id":"301"}',
    ]));
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($mock)])));
    $jobLog = new TestHandler(bubble: false);
    Log::channel('job')->getLogger()->pushHandler($jobLog);

    $offer = sendPostingOffer($this, $agent, 'ok-'.Str::random(8));
    $run = postingRun($offer, 'ok');
    $tasks = $run->tasks->keyBy('action_key');
    expect($tasks['reshare-111']->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($tasks['product-111']->status)->toBe(PublicationTaskStatus::WAITING)
        ->and(postingResults($run))->toBe(['post' => '100', 'reshare-222' => '200', 'product-222' => '201']);

    expect(collect($jobLog->getRecords())->pluck('message')->all())->toContain(
        'OK: Публикация и задачи созданы',
        'OK: Ошибка репоста',
        'OK: Репост выполнен',
        'OK: Товар создан или обновлён',
    );

    $this->withSession(['is_admin' => true])->getJson("/offers/{$offer->id}/tasks")->assertOk()
        ->assertJsonFragment(['error' => 'У агента нет прав на репост в эту группу Одноклассников.']);
    expect($agent->okAccount->fresh()->denied_actions ?? [])->toBe([]);

    $this->withSession(['is_admin' => true])->post(route('offers.channels.retry', [$offer, 'ok']))->assertRedirect();
    expect(postingState($run))->toBe('success')
        ->and($tasks['reshare-111']->refresh()->external_id)->toBe('300')
        ->and($tasks['product-111']->refresh()->external_id)->toBe('301')
        ->and($mock->count())->toBe(0);
});

it('retries temporary photo failures when uploading to the Abakan group after the reshare', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['access_token' => 'fake']);
    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 1, 'group_id' => 111]);
    Queue::fake([CreateOkMomentJob::class]);
    $url = 'https://kyzyl.brokerplus.ru/images/listing.jpg';
    $cdn = 'https://iugp.okcdn.ru/photos?test=123';
    Http::preventStrayRequests();
    Http::fake([
        $url => Http::sequence()->pushFailedConnection()->pushStatus(503)
            ->push('photo', 200, ['Content-Type' => 'image/jpeg'])
            ->push('photo', 200, ['Content-Type' => 'image/jpeg']),
        $cdn => Http::response(['photos' => ['one' => ['token' => 'uploaded']]]),
    ]);
    $mock = new MockHandler([
        new Response(200, [], json_encode(['upload_url' => $cdn, 'photo_ids' => ['one']], JSON_THROW_ON_ERROR)),
        new Response(200, [], '{"photos":{"one":{"token":"profile"}}}'),
        new Response(200, [], '"100"'),
        new Response(200, [], '"101"'),
        new Response(200, [], json_encode(['upload_url' => $cdn, 'photo_ids' => ['one']], JSON_THROW_ON_ERROR)),
        new Response(200, [], '{"success":true,"product_id":"102"}'),
    ]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($mock)])));

    $offer = sendPostingOffer($this, $agent, 'ok-'.Str::random(8), photos: [['url' => $url]], city: 'Абакан');
    $run = postingRun($offer, 'ok');
    expect(postingResults($run))->toBe(['post' => '100', 'reshare-111' => '101', 'product-111' => '102'])
        ->and($run->tasks->firstWhere('operation', 'reshare')->status)->toBe(PublicationTaskStatus::SUCCESS)
        ->and($run->tasks)->toHaveCount(4);
    Http::assertSent(fn ($request) => $request->url() === $cdn && $request->hasFile('pic1') && ! $request->hasHeader('Authorization'));
    Http::assertSequencesAreEmpty();
    parse_str((string) $mock->getLastRequest()->getBody(), $params);
    expect($params)->toMatchArray(['method' => 'market.add', 'gid' => '111'])
        ->and($params['attachment'])->toContain('uploaded');
});

it('rejects unsafe group photo destinations before sending any files', function (string $url, string $exception): void {
    Http::preventStrayRequests();
    Http::fake();
    $agent = postingAgent(vk: false);
    $account = $agent->okAccount()->create(['access_token' => 'fake']);
    $mock = new MockHandler([new Response(200, [], json_encode(['upload_url' => $url, 'photo_ids' => ['one']], JSON_THROW_ON_ERROR))]);
    $client = (new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($mock)])))->publishingClient($account);
    $photo = \GuzzleHttp\Psr7\Utils::streamFor('photo');
    expect(fn () => (new OkGroupPhotoUploader)->upload($client, '111', [$photo]))->toThrow($exception);
    Http::assertNothingSent();
})->with([
    ['http://iugp.okcdn.ru/photo', RuntimeException::class],
    ['https://iugp.okcdn.ru:444/photo', RuntimeException::class],
    ['https://user@iugp.okcdn.ru/photo', RuntimeException::class],
    ['https://iugp.okcdn.ru.invalid/photo', InvalidArgumentException::class],
]);

it('uploads product photos for the target OK group separately from the profile', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['access_token' => 'fake']);
    $group = '70000062823345';
    ChannelGroup::factory()->create(['channel' => 'ok', 'group_id' => $group, 'city' => 2]);
    $url = 'https://kyzyl.brokerplus.ru/images/listing.jpg';
    Http::fake([$url => static fn () => Http::response('photo', 200, ['Content-Type' => 'image/jpeg'])]);
    Queue::fake([CreateOkMomentJob::class]);
    $upload = '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["one"]}';
    $requests = [];
    $mock = new MockHandler(array_map(static fn ($body) => new Response(200, [], $body), [
        $upload, '{"photos":{"one":{"token":"profile-photo"}}}', '"100"', '"101"',
        $upload, '{"photos":{"one":{"token":"group-photo"}}}', '{"error_code":456,"error_msg":"GROUP_RESTRICTION : errors.group.cannot_create_advert"}',
        $upload, '{"photos":{"one":{"token":"retry-photo"}}}', '{"success":true,"product_id":"102"}',
    ]));
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($requests));
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => $stack])));
    $offer = sendPostingOffer($this, $agent, 'ok-'.Str::random(8), photos: [['url' => $url, 'type' => 'интерьер']]);
    $run = postingRun($offer, 'ok');
    $product = $run->tasks()->where('operation', 'product')->firstOrFail();
    expect($product->status)->toBe(PublicationTaskStatus::FAILED);
    $this->withSession(['is_admin' => true])->getJson("/offers/{$offer->id}/tasks")->assertOk()
        ->assertJsonFragment(['tooltip' => \App\Services\PublicationTaskErrorPresenter::OK_GROUP_PRODUCT_DENIED]);
    $this->withSession(['is_admin' => true])->post(route('offers.channels.retry', [$offer, 'ok']))->assertRedirect();
    expect($product->refresh()->external_id)->toBe('102')->and($requests)->toHaveCount(10);
    parse_str((string) $requests[0]['request']->getBody(), $profile);
    expect($profile['method'])->toBe('photosV2.getUploadUrl')->and($profile)->not->toHaveKey('gid');
    foreach ([4 => 'group-photo', 7 => 'retry-photo'] as $index => $photo) {
        parse_str((string) $requests[$index]['request']->getBody(), $prepare);
        parse_str((string) $requests[$index + 2]['request']->getBody(), $market);
        $media = json_decode($market['attachment'], true, flags: JSON_THROW_ON_ERROR)['media'];
        expect($prepare)->toMatchArray(['method' => 'photosV2.getUploadUrl', 'gid' => $group, 'count' => '1'])
            ->and($market)->toMatchArray(['method' => 'market.add', 'gid' => $group])
            ->and($media[2])->toBe(['type' => 'photo', 'list' => [['id' => $photo]]]);
    }
});

it('connects different OK profiles to agents in the same admin session', function (): void {
    config([
        'services.ok.app_id' => '123',
        'services.ok.app_key' => 'test-key',
        'services.ok.app_secret' => 'test-secret',
    ]);
    $handler = new MockHandler([
        new Response(200, [], '{"access_token":"first-token"}'),
        new Response(200, [], '{"uid":"101"}'),
        new Response(200, [], '{"access_token":"second-token"}'),
        new Response(200, [], '{"uid":"202"}'),
    ]);
    $this->app->instance(
        AgentOkAuthorization::class,
        new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($handler)])),
    );

    $first = postingAgent(vk: false);
    $second = postingAgent(phone: '79953742477', vk: false);
    $first->okAccount()->create(['access_token' => 'previous', 'denied_actions' => ['post@profile']]);
    $this->withSession(['is_admin' => true]);

    foreach ([$first, $second] as $agent) {
        $start = $this->post(route('agents.ok.connect', $agent))->assertRedirect();
        parse_str((string) parse_url($start->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->get(route('agents.ok.callback', ['state' => 'invalid-state', 'code' => 'test-code']))
            ->assertRedirect(route('agents.edit', $agent))
            ->assertSessionHas('ok_error');

        $this->get(route('agents.ok.callback', ['state' => $query['state'], 'code' => 'test-code']))
            ->assertRedirect('https://ok.ru/game/123')
            ->assertSessionHas('is_admin', true)
            ->assertSessionMissing(\App\Http\Controllers\AgentOkController::SESSION_KEY);
    }

    expect($first->okAccount()->firstOrFail()->profile_id)->toBe('101')
        ->and($first->okAccount()->firstOrFail()->denied_actions)->toBeNull()
        ->and($second->okAccount()->firstOrFail()->profile_id)->toBe('202');
});

it('reshares listings, updates a group product after a price drop and closes it on withdrawal', function (): void {
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['access_token' => 'fake', 'expires_at' => now()->addHour()]);
    config([
        'posting.channels.ok.enabled' => true,
        'posting.channels.ok.default' => true,
    ]);
    ChannelGroup::factory()->create(['channel' => 'ok', 'group_id' => 12345]);
    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 1, 'group_id' => 67890]);
    ChannelGroup::factory()->create(['channel' => 'vk', 'group_id' => 12346]);
    $requests = [];
    $mock = new MockHandler(array_map(static fn ($body) => new Response(200, [], $body), [
        '"101"', '"102"', '{"success":true,"product_id":"103"}',
        '"201"', '"202"', '{"success":true,"product_id":"103"}',
        '{"success":true}',
    ]));
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($requests));
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => $stack])));
    $code = 'ok-'.Str::random(8);
    $sale = postingRun(sendPostingOffer($this, $agent, $code), 'ok');
    expect(postingResults($sale))->toBe(['post' => '101', 'reshare-12345' => '102', 'product-12345' => '103']);
    $price = postingRun(sendPostingOffer($this, $agent, $code, 600000), 'ok');
    expect($price->scenario->value)->toBe('price_changed')
        ->and($price->tasks->firstWhere('operation', 'product')->dependent_task_id)->toBe($price->tasks->firstWhere('operation', 'reshare')->id)
        ->and(postingState($price))->toBe('success');
    $closed = postingRun(sendPostingOffer($this, $agent, $code, 600000, 'снято'), 'ok');
    expect(postingResults($closed))->toBe(['close-12345' => '103']);
    $methods = [];
    foreach ($requests as $entry) {
        parse_str((string) $entry['request']->getBody(), $params);
        $methods[] = $params['method'];
    }
    expect($methods)->toBe(['mediatopic.post', 'mediatopic.post', 'market.add', 'mediatopic.post', 'mediatopic.post', 'market.edit', 'market.setStatus']);
});

it('waits three days from a delayed OK moment, repeats each cycle and stops after withdrawal', function (): void {
    $this->freezeSecond();
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['profile_id' => '42', 'access_token' => 'fake', 'expires_at' => now()->addMonth()]);
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $mock = new MockHandler([
        new Response(200, [], '"101"'),
        new Response(200, [], '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["one"]}'),
        new Response(200, [], '{"photos":{"one":{"token":"opaque"}}}'),
        new Response(200, [], '{"result":[{"status":"SUCCESS","id":"0_122"}]}'),
        new Response(200, [], '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["two"]}'),
        new Response(200, [], '{"photos":{"two":{"token":"opaque"}}}'),
        new Response(200, [], '{"result":[{"status":"SUCCESS","id":"0_123"}]}'),
        new Response(200, [], '{"upload_url":"https://upload.ok.ru/photos","photo_ids":["three"]}'),
        new Response(200, [], '{"photos":{"three":{"token":"opaque"}}}'),
        new Response(200, [], '{"result":[{"status":"SUCCESS","id":"0_124"}]}'),
    ]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($mock)])));
    $this->mock(VkStoriesGenerator::class)
        ->shouldReceive('generate')->times(3)->andReturnUsing(function () {
            $file = tempnam(sys_get_temp_dir(), 'moment');
            file_put_contents($file, 'mock image');

            return $file;
        });
    $code = 'ok-'.Str::random(8);
    $run = postingRun(sendPostingOffer($this, $agent, $code), 'ok');
    $url = 'https://kyzyl.brokerplus.ru/images/test.jpg';
    $run->offer->images()->create(['original_url' => $url, 'sort_order' => 0]);
    Http::fake([$url => fn () => Http::response('photo', 200, ['Content-Type' => 'image/jpeg'])]);
    $moment = $run->tasks()->create([
        'type' => PublicationTaskType::OK_MOMENT, 'operation' => 'moment', 'action_key' => 'moment',
        'destination' => 'profile', 'status' => PublicationTaskStatus::WAITING,
        'dependent_task_id' => $run->tasks()->where('operation', 'post')->first()->id,
    ]);
    $this->travel(4)->days();
    $moment->update(['status' => PublicationTaskStatus::QUEUED]);
    $this->app->call([new CreateOkMomentJob($moment->id), 'handle']);
    $first = now();
    expect($moment->refresh()->external_id)->toBe('0_122')
        ->and($moment->result['moment_published_at'])->toBe($first->toIso8601String())
        ->and($moment->result['attempt'])->toBe(1);
    $this->travel(1)->minutes();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    $this->travelTo($first->copy()->addDays(3)->subSecond());
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    expect($mock->count())->toBe(6);
    $this->travel(1)->seconds();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    expect($moment->refresh()->result['repeated_moment'])->toBe('0_123')
        ->and($moment->result['moment_repeated_at'])->toBe(now()->toIso8601String())
        ->and($moment->result['moment_published_at'])->toBe($first->toIso8601String());
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    $this->travel(71)->hours();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    expect($mock->count())->toBe(3);
    $this->travel(1)->hours();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    expect($moment->refresh()->result['repeated_moment'])->toBe('0_124')
        ->and($moment->result['moment_repeated_at'])->toBe(now()->toIso8601String())
        ->and($mock->count())->toBe(0);
    $beforeWithdrawal = $moment->result;
    sendPostingOffer($this, $agent, $code, status: 'снято');
    $this->travel(4)->days();
    $this->artisan('ok:publish-loop-moments')->assertSuccessful();
    expect($moment->fresh()->result)->toBe($beforeWithdrawal);
});

it('skips OK moments without reliable publication dates', function (): void {
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['profile_id' => '42', 'access_token' => 'fake', 'expires_at' => now()->addMonth()]);
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $mock = new MockHandler([new Response(200, [], '"101"')]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client(['handler' => HandlerStack::create($mock)])));
    $run = postingRun(sendPostingOffer($this, $agent, 'ok-'.Str::random(8)), 'ok');
    $moment = $run->tasks()->create([
        'type' => PublicationTaskType::OK_MOMENT, 'operation' => 'moment', 'action_key' => 'moment',
        'destination' => 'profile', 'status' => PublicationTaskStatus::SUCCESS, 'external_id' => 'first',
        'dependent_task_id' => $run->tasks()->where('operation', 'post')->first()->id,
    ]);
    $first = now()->toIso8601String();
    $this->travel(5)->days();
    foreach ([[], ['moment_published_at' => 'yesterday'], ['moment_published_at' => $first, 'repeated_moment' => 'previous'],
        ['moment_published_at' => $first, 'moment_repeated_at' => null], ['moment_repeated_at' => now()->toIso8601String()],
        ['moment_published_at' => $first, 'unconfirmed' => true]] as $result) {
        $moment->update(['result' => $result]);
        $this->artisan('ok:publish-loop-moments')->assertSuccessful();
        expect($moment->refresh()->result)->toBe($result);
    }
});

it('runs independent actions after a failure and retries only unfinished tasks in that channel', function (): void {
    $this->second->actions = [
        ['id' => 'post', 'operation' => 'post', 'destination' => 'profile'],
        ['id' => 'reshare-one', 'operation' => 'reshare', 'destination' => 'one', 'depends_on' => ['post']],
        ['id' => 'reshare-two', 'operation' => 'reshare', 'destination' => 'two', 'depends_on' => ['post']],
        ['id' => 'product-one', 'operation' => 'product', 'destination' => 'one'],
    ];
    $this->second->failedDestination = 'one';
    $offer = sendPostingOffer($this, postingAgent());
    $publication = postingRun($offer, 'test');
    expect($publication->tasks()->orderBy('id')->pluck('status', 'action_key')->all())->toBe([
        'post' => PublicationTaskStatus::SUCCESS,
        'reshare-one' => PublicationTaskStatus::FAILED,
        'reshare-two' => PublicationTaskStatus::SUCCESS,
        'product-one' => PublicationTaskStatus::FAILED,
    ]);
    expect(collect($this->second->sent)->pluck(1)->all())->toBe(['profile', 'two']);
    $this->withSession(['is_admin' => true])->get('/offers?code='.$offer->code)
        ->assertOk()->assertSee('Тестовый канал — Выполнено с ошибками')
        ->assertSee('ВКонтакте — Выполнено')->assertDontSee('channel.reason');
    $this->getJson("/offers/{$offer->id}/status")->assertOk()
        ->assertJsonFragment(['channel' => 'test', 'status' => 'Выполнено с ошибками', 'state' => 'failed'])
        ->assertJsonFragment(['error' => 'Не удалось отправить публикацию']);
    $vkPosts = collect($this->vk->calls)->where('method', 'wallPost')->count();
    $this->second->failedDestination = null;
    $this->withSession(['is_admin' => true])->post(route('offers.channels.retry', [$offer, 'test']))->assertRedirect();
    expect(postingState($publication))->toBe('success')
        ->and($this->second->sent)->toHaveCount(4)
        ->and(collect($this->vk->calls)->where('method', 'wallPost')->count())->toBe($vkPosts);
    foreach ($publication->tasks()->whereNotNull('dependent_task_id')->get() as $task) {
        expect($task->parentTask->publication_id)->toBe($publication->id)
            ->and($task->parentTask->action_key)->toBe('post');
    }
    $this->getJson("/offers/{$offer->id}/tasks")->assertOk()
        ->assertJsonCount(11, 'tasks');
});

it('releases dependent actions after retrying their failed parent through the shared task command', function (): void {
    $this->second->actions = [
        ['id' => 'post', 'operation' => 'post', 'destination' => 'profile'],
        ['id' => 'moment', 'operation' => 'moment', 'destination' => 'profile', 'depends_on' => ['post']],
    ];
    $this->second->fail = true;
    $offer = sendPostingOffer($this, postingAgent());
    $publication = postingRun($offer, 'test');
    $post = $publication->tasks()->where('action_key', 'post')->firstOrFail();
    expect($post->status)->toBe(PublicationTaskStatus::FAILED)
        ->and($publication->tasks()->where('action_key', 'moment')->first()->status)->toBe(PublicationTaskStatus::WAITING);
    $this->second->fail = false;
    $this->artisan('publication:task-repeat', ['taskId' => $post->id])->assertSuccessful();
    expect(postingState($publication))->toBe('success');
    expect(array_values($this->second->sent)[1][2])->toBe(['post' => 'external-'.$offer->id]);
    // Duplicate queue delivery must not call the remote channel again.
    $this->app->call([new ExecuteChannelTaskJob($post->id), 'handle']);
    expect($this->second->sent)->toHaveCount(2);
});

it('does not duplicate offer rows in the admin list when multiple channels publish', function (): void {
    $offer = sendPostingOffer($this, postingAgent(), 'UNIQUE-LIST-ROW');
    $response = $this->withSession(['is_admin' => true])->get('/offers?code=UNIQUE-LIST-ROW');
    $response->assertOk();
    expect($response->viewData('offers')->total())->toBe(1)
        ->and($offer->publications()->count())->toBe(2);
});

it('rolls back a channel plan atomically when its dependency structure cannot be represented', function (): void {
    $this->second->actions = [
        ['id' => 'one', 'operation' => 'post', 'destination' => 'one'],
        ['id' => 'two', 'operation' => 'post', 'destination' => 'two'],
        ['id' => 'both', 'operation' => 'post', 'destination' => 'both', 'depends_on' => ['one', 'two']],
    ];
    $offer = sendPostingOffer($this, postingAgent());
    $publication = postingRun($offer, 'test');
    expect($publication->state)->toBe('planning_failed')
        ->and($publication->tasks()->count())->toBe(0)
        ->and(postingRun($offer, 'vk')->tasks()->where('type', PublicationTaskType::VK_POST)->first()->status)->toBe(PublicationTaskStatus::SUCCESS);
});

it('omits OK video tasks for an offer with video and skips old queued video jobs', function (): void {
    config(['posting.channels.ok.enabled' => true, 'posting.channels.ok.default' => true]);
    $agent = postingAgent(vk: false);
    $agent->okAccount()->create(['profile_id' => '42', 'access_token' => 'fake', 'expires_at' => now()->addMonth()]);
    $mock = new MockHandler([new Response(200, [], '"101"')]);
    $this->app->instance(AgentOkAuthorization::class, new AgentOkAuthorization(new Client([
        'handler' => HandlerStack::create($mock),
    ])));

    $offer = sendPostingOffer($this, $agent, 'ok-no-video-tasks');
    $publication = postingRun($offer, 'ok');
    expect($offer->payload['video_sources'])->toHaveCount(1)
        ->and($publication->tasks()->pluck('type')->all())->toBe([PublicationTaskType::OK_POST]);

    $check = $publication->tasks()->create([
        'type' => PublicationTaskType::OK_CHECK_VIDEOS,
        'status' => PublicationTaskStatus::QUEUED,
    ]);
    $child = $publication->tasks()->create([
        'type' => PublicationTaskType::OK_UPLOAD_VIDEO,
        'status' => PublicationTaskStatus::QUEUED,
        'dependent_task_id' => $check->id,
    ]);
    $this->app->call([new \App\Jobs\CheckPublicationVideosJob($check->id), 'handle']);
    $this->app->call([new \App\Jobs\UploadPublicationVideoJob($child->id), 'handle']);

    expect($check->fresh()->status)->toBe(PublicationTaskStatus::SKIPPED)
        ->and($child->fresh()->status)->toBe(PublicationTaskStatus::SKIPPED)
        ->and($publication->tasks()->count())->toBe(3);
});
