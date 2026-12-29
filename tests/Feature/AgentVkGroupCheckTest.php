<?php

declare(strict_types=1);

use App\Enums\PostingChannel;
use App\Jobs\CheckVkGroupAccessJob;
use App\Models\Agent;
use App\Models\ChannelGroup;
use App\Models\VkUser;
use App\Services\Vk\VkApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('checks only configured VK groups after an explicit request and scopes the result to the agent', function (): void {
    Queue::fake();
    $this->withoutVite()->withSession(['is_admin' => true]);
    $agent = Agent::factory()->create();
    VkUser::factory()->create(['agent_id' => $agent->id, 'vk_user_id' => 5234]);
    ChannelGroup::factory()->create(['group_id' => 111]);
    ChannelGroup::factory()->create(['group_id' => 222]);
    ChannelGroup::factory()->create(['group_id' => 333, 'channel' => PostingChannel::OK]);
    $this->get(route('agents.edit', $agent))->assertOk()->assertSee('Проверить доступность групп')
        ->assertSee('title="Агент имеет право делать репосты"', false)
        ->assertSee('title="У агента нет права делать репост в эту группу"', false)
        ->assertSee('https://vk.com/club111')->assertDontSee('https://vk.com/club333');
    Queue::assertNothingPushed();
    $path = "/agents/{$agent->id}/vk-group-check";
    $id = $this->postJson($path)->assertAccepted()->json('id');
    $this->getJson("$path/$id")->assertJsonPath('status', 'pending');
    $this->getJson('/agents/999/vk-group-check/'.$id)->assertNotFound();
    Queue::assertPushed(CheckVkGroupAccessJob::class, 1);
    $api = Mockery::mock(VkApiService::class);
    $api->shouldReceive('setToken')->once()->with('test-token');
    $api->shouldReceive('groupAvailability')->once()->with(5234, [111, 222])->andReturn([111 => true, 222 => false]);
    $job = Queue::pushed(CheckVkGroupAccessJob::class)->first();
    expect($job->connection)->toBe('background');
    $this->app->call([$job, 'handle'], ['api' => $api]);
    $this->getJson("$path/$id")->assertExactJson(['status' => 'done', 'groups' => [111 => true, 222 => false]]);
});

it('uses one execute with the selected VK user and rejects incomplete responses', function (array $body, bool $valid): void {
    $api = new VkApiService;
    $api->setToken('test-token');
    $mock = new MockHandler([new Response(200, [], json_encode($body))]);
    (new ReflectionProperty($api, 'http'))->setValue($api, new Client(['handler' => HandlerStack::create($mock)]));
    if ($valid) {
        expect($api->groupAvailability(5234, [111, 222]))->toBe([111 => true, 222 => false]);
    } else {
        expect(fn () => $api->groupAvailability(5234, [111, 222]))->toThrow(\VK\Exceptions\VKClientException::class);
    }
    $request = $mock->getLastRequest();
    expect($mock->count())->toBe(0)
        ->and($request->getUri()->getPath())->toContain('execute')
        ->and((string) $request->getBody())->toContain('API.groups.get', '"user_id": 5234', '"filter": "admin,editor"', '"extended": 1', '"fields": "can_post"');
})->with([
    [['response' => ['count' => 2, 'items' => [['id' => 111, 'can_post' => 1], ['id' => 222, 'can_post' => 0]]]], true],
    [['response' => ['count' => 2, 'items' => [['id' => 111, 'can_post' => 1]]]], false],
    [['response' => ['count' => 1, 'items' => [111]]], false],
    [['response' => false, 'execute_errors' => [['error_code' => 5]]], false],
]);

it('keeps the group check error and trace only in the API log', function (): void {
    $agent = Agent::factory()->create();
    VkUser::factory()->create(['agent_id' => $agent->id, 'vk_user_id' => 5234]);
    ChannelGroup::factory()->create(['group_id' => 111]);
    $api = new VkApiService;
    $api->setToken('test-token');
    $body = ['response' => false, 'execute_errors' => [['error_code' => 5, 'error_msg' => 'Denied test-token']]];
    $mock = new MockHandler([new Response(200, [], json_encode($body))]);
    (new ReflectionProperty($api, 'http'))->setValue($api, new Client(['handler' => HandlerStack::create($mock)]));
    $client = Mockery::mock(VkApiService::class);
    $client->shouldReceive('setToken')->once();
    $client->shouldReceive('groupAvailability')->once()->andReturnUsing($api->groupAvailability(...));

    $paths = [];
    try {
        foreach (['job', 'vk-api'] as $channel) {
            $paths[$channel] = storage_path('framework/'.uniqid($channel).'.log');
            config(["logging.channels.{$channel}" => [
                'driver' => 'single', 'path' => $paths[$channel],
                'tap' => [\App\Logging\ConfigureStructuredLogging::class.':'.$channel],
            ]]);
            Log::forgetChannel($channel);
        }

        $this->app->call([new CheckVkGroupAccessJob($agent->id, 'check'), 'handle'], ['api' => $client]);
        $summary = file_get_contents($paths['job']);
        $detail = file_get_contents($paths['vk-api']);
        $row = json_decode($detail, true, flags: JSON_THROW_ON_ERROR);
        expect($summary)->toContain('WARNING')->not->toContain('Denied', 'stack_trace', 'test-token')
            ->and($detail)->not->toContain('test-token')
            ->and($row['level'])->toBe('ERROR')
            ->and($row['exception_code'])->toBe(5)
            ->and($row['exception_message'])->toContain('Denied')
            ->and($row['stack_trace'])->toContain('CheckVkGroupAccessJob.php')
            ->and($row['context']['group_ids'])->toBe([111]);
    } finally {
        foreach ($paths as $channel => $path) {
            Log::forgetChannel($channel);
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
});
