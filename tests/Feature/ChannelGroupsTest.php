<?php

declare(strict_types=1);

use App\Models\ChannelGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('preserves existing group IDs and cities when moving VK groups to the channel table', function (): void {
    $migration = require database_path('migrations/2026_12_11_000003_rename_vk_groups_to_channel_groups.php');
    $migration->down();

    $oldGroup = ['id' => 7, 'group_id' => 123456, 'city' => 2];
    DB::table('vk_groups')->insert($oldGroup);

    $migration->up();

    $this->assertDatabaseHas('channel_groups', [...$oldGroup, 'channel' => 'vk']);
});

it('allows an admin to create, view, update and delete a group from the groups tab', function (): void {
    $this->withoutVite();
    $this->withSession(['is_admin' => true]);

    $data = ['channel' => 'ok', 'city' => 2, 'group_id' => '70000000000001'];
    $this->post('/misc/groups', $data)->assertRedirect('/misc?tab=groups');
    $group = ChannelGroup::sole();
    $this->assertDatabaseHas('channel_groups', $data);

    $this->get('/misc?tab=groups&edit='.$group->id)
        ->assertOk()
        ->assertSee('Редактировать группу')
        ->assertSee('Одноклассники')
        ->assertSee($data['group_id']);

    $updated = ['channel' => 'vk', 'city' => 1, 'group_id' => '239430043'];
    $this->put('/misc/groups/'.$group->id, $updated)->assertRedirect('/misc?tab=groups');
    $this->assertDatabaseHas('channel_groups', ['id' => $group->id, ...$updated]);

    $this->delete('/misc/groups/'.$group->id)->assertRedirect('/misc?tab=groups');
    $this->assertDatabaseMissing('channel_groups', ['id' => $group->id]);
});

it('requires a supported channel and admin access to save groups', function (): void {
    $this->post('/misc/groups', ['channel' => 'vk', 'city' => 1, 'group_id' => '123'])
        ->assertRedirect();

    $this->withSession(['is_admin' => true]);
    $this->from('/misc?tab=groups')->post('/misc/groups', ['city' => 1, 'group_id' => '123'])
        ->assertRedirect('/misc?tab=groups')
        ->assertSessionHasErrors('channel');

    $this->from('/misc?tab=groups')->post('/misc/groups', ['channel' => 'invalid', 'city' => 1, 'group_id' => '123'])
        ->assertRedirect('/misc?tab=groups')
        ->assertSessionHasErrors('channel');
    $this->assertDatabaseCount('channel_groups', 0);
});

it('sorts groups by channel and shows the most recently added groups first within each channel', function (): void {
    $this->withoutVite();

    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 1, 'group_id' => 100001]);
    ChannelGroup::factory()->create(['channel' => 'vk', 'city' => 1, 'group_id' => 100002]);
    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 2, 'group_id' => 100003]);
    ChannelGroup::factory()->create(['channel' => 'vk', 'city' => 2, 'group_id' => 100004]);

    $this->withSession(['is_admin' => true])->get('/misc?tab=groups')
        ->assertOk()
        ->assertSeeInOrder(['100003', '100001', '100004', '100002']);
});
