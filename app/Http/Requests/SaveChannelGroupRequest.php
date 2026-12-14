<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\City;
use App\Enums\PostingChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveChannelGroupRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'group_id' => ['required', 'integer', 'min:1'],
            'city' => ['required', Rule::enum(City::class)],
            'channel' => ['required', Rule::enum(PostingChannel::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'group_id.required' => 'Укажите ID группы.',
            'group_id.integer' => 'Укажите числовой ID группы.',
            'group_id.min' => 'ID группы должен быть больше нуля.',
            'city.required' => 'Выберите город.',
            'city.enum' => 'Выберите город из списка.',
            'channel.required' => 'Выберите канал.',
            'channel.enum' => 'Выберите канал из списка.',
        ];
    }
}
