<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('restricts message statistics to admins', function () {
    $this->get('/agents/1/message-statistics')->assertRedirect('/login');
});

it('groups successful sends by day and fills empty dates', function () {
    $this->travelTo(now()->setDate(2026, 1, 5));
    $agent = DB::table('agents')->insertGetId(['name' => 'Test', 'phone' => '123']);
    foreach ([0, 0, 6, 7] as $id => $offset) {
        $date = today()->subDays($offset);
        $row = ['agent_id' => $agent, 'user_id' => $id + 1];
        DB::table('agents_vk_friends')->insert($row + [
            'first_name' => 'A', 'last_name' => 'B', 'last_birthday_wish_at' => $date->toDateString(),
        ]);
        DB::table('agent_vk_friend_requests')->insert($row + [
            'welcome_sent_on' => $date->toDateString(), 'message_id' => [null, 1, 42, 43][$id],
            'updated_at' => now(),
        ]);
    }

    $other = DB::table('agents')->insertGetId(['name' => 'Other', 'phone' => '456']);
    DB::table('agents_vk_friends')->insert([
        'agent_id' => $other, 'user_id' => 11, 'first_name' => 'A', 'last_name' => 'B',
        'last_birthday_wish_at' => today()->toDateString(),
    ]);
    DB::table('agent_vk_friend_requests')->insert([
        'agent_id' => $other, 'user_id' => 11, 'message_id' => 55,
        'welcome_sent_on' => today()->toDateString(),
    ]);

    $this->withSession(['is_admin' => true]);
    $days = $this->getJson("/agents/{$agent}/message-statistics")->assertOk()->json();
    expect($days)->toHaveCount(7)
        ->and($days[0])->toBe(['date' => '30.12', 'birthday' => 1, 'welcome' => 1])
        ->and($days[1])->toBe(['date' => '31.12', 'birthday' => 0, 'welcome' => 0])
        ->and($days[6])->toBe(['date' => '05.01', 'birthday' => 2, 'welcome' => 0])
        ->and(array_sum(array_column($days, 'birthday')))->toBe(3)
        ->and(array_sum(array_column($days, 'welcome')))->toBe(1);

    $this->getJson("/agents/{$other}/message-statistics")->assertOk()
        ->assertJsonPath('6.birthday', 1)->assertJsonPath('6.welcome', 1);
    $this->getJson('/agents/999999/message-statistics')->assertNotFound();
    $this->get('/agents')->assertOk()->assertSee('data-message-chart', false)
        ->assertSee('Настройки')->assertDontSee('href="/statistics"', false);
});
