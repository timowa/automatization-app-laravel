<?php

declare(strict_types=1);

use App\Enums\City;
use App\Enums\PostingChannel;
use App\Models\ChannelGroup;
use App\Services\Ok\AgentOkAuthorization;
use App\Services\Posting\ChannelGroupDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('keeps existing VK groups and their IDs when migrating the directory', function (): void {
    $migration = require database_path('migrations/2026_12_14_000001_create_channel_groups_from_vk_groups.php');
    $migration->down();
    $row = ['id' => 15, 'group_id' => 1234, 'city' => 2];
    DB::table('vk_groups')->insert($row);
    $migration->up();

    $this->assertDatabaseHas('channel_groups', $row + ['channel' => 'vk']);
    expect(Schema::hasTable('vk_groups'))->toBeFalse();
});

it('stops before changing the old table when VK group IDs repeat', function (): void {
    $migration = require database_path('migrations/2026_12_14_000001_create_channel_groups_from_vk_groups.php');
    $migration->down();
    DB::table('vk_groups')->insert([['group_id' => 42, 'city' => 1], ['group_id' => 42, 'city' => 2]]);

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Проверьте повторяющиеся ID групп');
    $this->assertDatabaseCount('vk_groups', 2);
    expect(Schema::hasTable('channel_groups'))->toBeFalse();
});

it('limits group changes to administrators', function (): void {
    $group = ChannelGroup::factory()->create();
    $this->post('/misc/groups')->assertRedirect('/login');
    $this->put('/misc/groups/'.$group->id)->assertRedirect('/login');
    $this->delete('/misc/groups/'.$group->id)->assertRedirect('/login');
    $this->assertDatabaseCount('channel_groups', 1);
});

it('manages groups from the groups tab and preserves large OK identifiers', function (): void {
    $this->withoutVite();
    $this->withSession(['is_admin' => true]);
    $data = ['channel' => 'ok', 'city' => '2', 'group_id' => '9007199254740993'];
    $this->post('/misc/groups', $data)->assertRedirect('/settings/groups');
    $id = DB::table('channel_groups')->value('id');
    $this->get('/misc?tab=groups&edit='.$id)->assertRedirect('/settings/groups?edit='.$id);
    $this->get('/settings/groups?edit='.$id)->assertOk()
        ->assertSee('aria-current="page"', false)->assertSee('Одноклассники')
        ->assertSee('value="9007199254740993"', false)->assertSee('Сохранить');

    $changed = ['channel' => 'vk', 'city' => 1, 'group_id' => 222];
    $this->put('/misc/groups/'.$id, $changed)->assertRedirect('/settings/groups');
    $this->assertDatabaseHas('channel_groups', $changed + ['id' => $id]);
    $this->delete('/misc/groups/'.$id)->assertRedirect('/settings/groups');
    $this->assertDatabaseCount('channel_groups', 0);
    $this->delete('/misc/groups/'.$id)->assertNotFound();
});

it('rejects invalid channels, cities and identifiers', function (string $field, mixed $value): void {
    $this->withSession(['is_admin' => true])->postJson('/misc/groups', [
        $field => $value,
    ] + ['channel' => 'vk', 'city' => 1, 'group_id' => 7])->assertUnprocessable()->assertJsonValidationErrors($field);
    $this->assertDatabaseCount('channel_groups', 0);
})->with([
    ['channel', 'other'], ['city', '3'], ['group_id', '0'], ['group_id', '-1'],
    ['group_id', '12.5'], ['group_id', '1e3'], ['group_id', '2147483648'],
]);

it('allows the same ID across channels but prevents duplicate inserts and edits within a channel', function (): void {
    $this->withSession(['is_admin' => true]);
    $vk = ['channel' => 'vk', 'city' => 1, 'group_id' => 42];
    $this->post('/misc/groups', $vk)->assertSessionHasNoErrors();
    $this->post('/misc/groups', ['channel' => 'ok'] + $vk)->assertSessionHasNoErrors();
    $this->postJson('/misc/groups', ['city' => 2] + $vk)->assertJsonValidationErrors('group_id');
    $id = DB::table('channel_groups')->where('channel', 'ok')->value('id');
    $this->putJson('/misc/groups/'.$id, $vk)->assertJsonValidationErrors('group_id');
    $this->assertDatabaseHas('channel_groups', ['channel' => 'ok'] + $vk);
    $this->assertDatabaseCount('channel_groups', 2);
});

it('filters groups by channel and city and only requests group access for OK groups', function (): void {
    $directory = app(ChannelGroupDirectory::class);
    $auth = app(AgentOkAuthorization::class);
    ChannelGroup::factory()->create(['channel' => 'vk', 'city' => 1, 'group_id' => 10]);
    expect($auth->authorizationUrl('test'))
        ->toContain('PUBLISH_TO_STREAM', 'LIKE', 'VIDEO_CONTENT')
        ->not->toContain('GROUP_CONTENT');
    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 1, 'group_id' => 11]);
    ChannelGroup::factory()->create(['channel' => 'ok', 'city' => 2, 'group_id' => 12]);
    expect($auth->authorizationUrl('test'))->toContain('PUBLISH_TO_STREAM', 'LIKE', 'VIDEO_CONTENT', 'GROUP_CONTENT')
        ->and($directory->idsFor(PostingChannel::OK, City::ABAKAN))->toBe([11, 12])
        ->and($directory->idsFor(PostingChannel::OK, City::KYZYL))->toBe([12])
        ->and($directory->idsFor(PostingChannel::VK, City::ABAKAN))->toBe([10])
        ->and($directory->idsFor(PostingChannel::OK, null))->toBe([]);
});
