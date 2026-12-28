<?php

use App\Actions\Vk\SyncVkUserAction;
use App\Models\Agent;
use App\Models\VkUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('shows only connected social profile IDs', function (): void {
    $this->withoutVite()->withSession(['is_admin' => true]);
    $agent = Agent::factory()->create();

    $this->get(route('agents.edit', $agent))
        ->assertOk()
        ->assertSee('Аккаунт не подключен')
        ->assertSee('name="posting[vk]" value="0" disabled', false)
        ->assertSee('name="posting[ok]" value="0" disabled', false)
        ->assertDontSee('data-copy-profile-id="', false);

    VkUser::factory()->create(['agent_id' => $agent->id, 'vk_user_id' => 12345]);
    $agent->okAccount()->create(['profile_id' => '9876543210', 'access_token' => 'private-token']);

    $this->get(route('agents.edit', $agent))
        ->assertOk()
        ->assertSee('data-copy-profile-id="12345"', false)
        ->assertSee('data-copy-profile-id="9876543210"', false)
        ->assertDontSee('private-token');
});

it('saves agent details and publication permissions in the same form submission', function (): void {
    $this->withoutVite()->withSession(['is_admin' => true]);
    $agent = Agent::factory()->create();

    $this->get(route('agents.edit', $agent))
        ->assertOk()
        ->assertSee('form="agent-form" name="posting[vk]"', false)
        ->assertSee('form="agent-form" name="posting[ok]"', false)
        ->assertSeeInOrder(['Удалить агента', 'Сохранить']);
    $this->assertDatabaseCount('agent_posting_channels', 0);

    $data = [
        'name' => 'Новое имя агента',
        'phone' => '+7 999 123-45-67',
        'posting' => ['vk' => '0', 'ok' => '1'],
    ];
    $this->postJson('/agents/save/'.$agent->id, [...$data, 'phone' => '123'])
        ->assertUnprocessable();
    $this->assertDatabaseCount('agent_posting_channels', 0);
    expect($agent->fresh()->only(['name', 'phone']))->toBe($agent->only(['name', 'phone']));

    $this->postJson('/agents/save/'.$agent->id, $data)->assertOk();
    $this->assertDatabaseCount('agent_posting_channels', 0);

    VkUser::factory()->create(['agent_id' => $agent->id]);
    $agent->okAccount()->create(['access_token' => 'private-token']);
    $this->assertDatabaseHas('agents', ['id' => $agent->id, 'name' => $data['name'], 'phone' => '79991234567']);
    $data['name'] = 'После подключения';
    $data['phone'] = '+7 999 765-43-21';
    $this->mock(SyncVkUserAction::class)->shouldReceive('execute')->once()->andReturn(true);

    $this->postJson('/agents/save/'.$agent->id, $data)
        ->assertOk()
        ->assertJson(['success' => true]);
    $this->assertDatabaseHas('agents', [
        'id' => $agent->id,
        'name' => $data['name'],
        'phone' => '79997654321',
    ]);
    $this->assertDatabaseHas('agent_posting_channels', [
        'agent_id' => $agent->id,
        'channel' => 'vk',
        'enabled' => false,
    ]);
    $this->assertDatabaseHas('agent_posting_channels', [
        'agent_id' => $agent->id,
        'channel' => 'ok',
        'enabled' => true,
    ]);
});
