<?php

namespace Database\Factories;

use App\Enums\PostingChannel;
use App\Models\ChannelGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChannelGroup>
 */
class ChannelGroupFactory extends Factory
{
    protected $model = ChannelGroup::class;

    public function definition(): array
    {
        return [
            'channel' => PostingChannel::VK,
            'group_id' => fake()->unique()->numberBetween(100000000, 999999999),
            'city' => 2,
        ];
    }
}
