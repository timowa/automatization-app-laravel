<?php

namespace Database\Factories;

use App\Enums\PostingChannel;
use App\Models\ChannelGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory\u003cChannelGroup\u003e
 */
class ChannelGroupFactory extends Factory
{
    protected $model = ChannelGroup::class;

    public function definition(): array
    {
        return [
            'group_id' => fake()->unique()->numberBetween(100000000, 999999999),
            'city' => 2,
            'channel' => PostingChannel::VK,
        ];
    }
}
