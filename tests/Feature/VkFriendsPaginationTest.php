<?php

declare(strict_types=1);

use App\Actions\Vk\SyncAgentVkFriendsAction;
use App\Models\Agent;
use App\Models\VkUser;
use App\Services\Vk\VkApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use VK\Client\VKApiClient;

uses(TestCase::class, RefreshDatabase::class);

it('keeps friends until a complete retry and then waits a day', function () {
    $this->freezeSecond();
    $user = VkUser::factory()->create([
        'agent_id' => Agent::factory()->create()->id,
        'friends_synced_at' => null,
    ]);

    $friends = Mockery::mock(\VK\Client\Actions\ActionInterface::class);
    $friends->shouldReceive('get')->times(5)->andReturn(
        ['count' => 1, 'items' => [['id' => 10]]],
        ['count' => 2, 'items' => [['id' => 20]]],
        ['count' => 2, 'items' => []],
        ['count' => 2, 'items' => [['id' => 20]]],
        ['count' => 2, 'items' => [['id' => 30]]],
    );
    $client = Mockery::mock(VKApiClient::class);
    $client->shouldReceive('friends')->andReturn($friends);
    $api = new class($client) extends VkApiService
    {
        public function __construct(VKApiClient $client)
        {
            $this->client = $client;
        }

        public function setToken(string $token): void
        {
            $this->token = $token;
        }

        public function getFriendLists(): array
        {
            return [];
        }
    };
    $this->app->instance(VkApiService::class, $api);
    $action = app(SyncAgentVkFriendsAction::class);
    expect($action->execute($user))->toBe(1);
    $lastSync = $user->friends_synced_at;

    $this->travel(24)->hours();
    expect(fn () => $action->execute($user))->toThrow(RuntimeException::class, 'неполный');
    expect($user->refresh()->friends_synced_at->equalTo($lastSync))->toBeTrue();
    $this->assertDatabaseHas('agents_vk_friends', ['user_id' => 10]);
    $this->assertDatabaseMissing('agents_vk_friends', ['user_id' => 20]);

    $this->travel(10)->minutes();
    expect($action->execute($user))->toBe(2);
    $this->assertDatabaseMissing('agents_vk_friends', ['user_id' => 10]);
    $this->travel(10)->minutes();
    expect($action->execute($user->refresh()))->toBeNull();
});
