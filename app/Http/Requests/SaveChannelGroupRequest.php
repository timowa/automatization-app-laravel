<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\City;
use App\Enums\PostingChannel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class SaveChannelGroupRequest extends FormRequest
{
    public function rules(): array
    {
        // vk_products.group_id is a signed INT. OK group IDs require BIGINT.
        $maximum = $this->input('channel') === PostingChannel::VK->value ? 2147483647 : PHP_INT_MAX;

        return [
            'channel' => ['required', Rule::enum(PostingChannel::class)],
            'city' => ['required', 'integer', Rule::enum(City::class)],
            'group_id' => ['bail', 'required', 'regex:/^[1-9][0-9]*$/D', 'integer', 'max:'.$maximum],
        ];
    }

    public function messages(): array
    {
        return [
            'channel.*' => 'Выберите площадку.',
            'city.*' => 'Выберите город.',
            'group_id.max' => 'ID группы превышает допустимое значение для этой площадки.',
            'group_id.*' => 'Укажите положительный числовой ID группы без ссылки и знака минус.',
        ];
    }
}
