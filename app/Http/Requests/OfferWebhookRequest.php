<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OfferWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'offers' => ['required', 'array'],
            'offers.*.id' => ['required', 'numeric'],
            'offers.*.code' => ['required', 'string'],
            'offers.*.url' => ['required', 'url'],
            'offers.*.agent.phone' => ['required', 'string'],
            'offers.*.location.city' => ['required', 'string'],
            'offers.*.location.address' => ['required', 'string'],
            'offers.*.deal' => ['required', 'string'],
            'offers.*.category' => ['required', 'string'],
            'offers.*.price' => ['required', 'numeric'],
            'offers.*.status' => ['required', 'string'],
            'offers.*.photos' => ['nullable', 'array'],
            'offers.*.photos.*.url' => ['nullable', 'string'],
            'offers.*.photos.*.type' => ['nullable', 'string'],
            'offers.*.videos' => ['nullable', 'array'],
            'offers.*.clipDownloadUrl' => ['nullable', 'url:http,https'],
            'offers.*.horizontalVideoDownloadUrl' => ['nullable', 'url:http,https'],
            'offers.*.originalReelDownloadUrl' => ['nullable', 'url:http,https'],
            'offers.*.originalOverviewDownloadUrl' => ['nullable', 'url:http,https'],
            'offers.*.photoReelDownloadUrl' => ['nullable', 'url:http,https'],
            'offers.*.panoramaReels' => ['array', 'list'],
            'offers.*.panoramaReels.*.title' => ['required', 'string'],
            'offers.*.panoramaReels.*.downloadUrl' => ['required', 'url:http,https'],
            'offers.*.stage' => ['nullable', 'integer', 'between:2,4'],
            'offers.*.rooms' => ['nullable', 'numeric'],
            'offers.*.floor' => ['nullable', 'numeric'],
            'offers.*.floors' => ['nullable', 'numeric'],
            'offers.*.totalArea' => ['nullable', 'numeric', 'decimal:0,2'],
            'offers.*.kitchenArea' => ['nullable', 'numeric', 'decimal:0,2'],
            'offers.*.livingArea' => ['nullable', 'numeric', 'decimal:0,2'],
            'offers.*.ceilingHeight' => ['nullable', 'numeric', 'decimal:0,2'],
            'offers.*.deposit' => ['nullable', 'numeric'],
            'offers.*.commission' => ['nullable', 'numeric'],

        ];
    }
}
