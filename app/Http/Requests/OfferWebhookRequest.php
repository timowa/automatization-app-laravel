<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\OfferStatus;
use App\Services\Monitoring\WebhookJournal;
use App\Services\OfferSnapshots;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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
            'offers.*.price' => ['nullable', 'numeric'],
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

    public function after(): array
    {
        return [function (Validator $validator): void {
            $offers = $this->input('offers');
            if (! is_array($offers)) {
                return;
            }
            $unpriced = [];
            foreach ($offers as $index => $item) {
                if (! is_array($item) || isset($item['price'])) {
                    continue;
                }
                $status = $item['status'] ?? null;
                if (! is_string($status) || OfferStatus::tryFromLabel($status) !== OfferStatus::ACTIVE
                    || ! is_string($item['code'] ?? null)) {
                    $validator->addFailure("offers.{$index}.price", 'Required');
                    continue;
                }
                $unpriced[$index] = $item['code'];
            }
            if ($unpriced === []) {
                return;
            }
            $known = OfferSnapshots::accepted()->where('snapshot.is_draft', false)
                ->whereIn('snapshot.code', array_unique($unpriced))->distinct()->pluck('snapshot.code')->flip();
            foreach ($unpriced as $index => $code) {
                if ($known->has($code)) {
                    $validator->addFailure("offers.{$index}.price", 'Required');
                }
            }
        }];
    }

    protected function failedValidation(ValidatorContract $validator): void
    {
        // Индексы входного массива могут содержать произвольный текст. Записываем только имена из схемы.
        $rules = $this->rules();
        $failures = [];
        foreach ($validator->failed() as $field => $failed) {
            $name = preg_replace('/^(offers)\.[^.]+/', '$1.*', $field);
            $name = preg_replace('/\.(photos|panoramaReels)\.[^.]+/', '.$1.*', $name);
            if (isset($rules[$name])) {
                foreach (array_keys($failed) as $rule) {
                    $failures[$name.'.'.$rule] = true;
                }
            }
        }
        $this->attributes->get(WebhookJournal::VALIDATION)?->exchangeArray(array_keys($failures));
        parent::failedValidation($validator);
    }
}
