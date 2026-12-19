<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Enums\Category;
use App\Enums\City;
use App\Enums\OfferStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

final class WebhookJournal
{
    public const VALIDATION = 'monitoring.validation';

    /** @param list<array{offer_id: int, result: string}> $saved */
    public function record(Request $request, int $status, float $duration, array $saved): void
    {
        $items = $status === 401 ? [] : $request->input('offers');
        $items = is_array($items) ? array_values($items) : [];
        $log = Log::channel('monitoring');
        $log->info('Webhook response', [
            'event_name' => 'webhook.response',
            'http_status' => $status,
            'duration_ms' => round($duration, 2),
            'received' => count($items),
            'saved' => count($saved),
            'validation' => $request->attributes->get(self::VALIDATION)?->getArrayCopy() ?? [],
        ]);

        if ($status === 422) {
            return;
        }

        // ReceiveOfferWebhookAction сохраняет по одной записи в порядке входного массива.
        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $code = $item['code'] ?? null;
            $city = $item['location']['city'] ?? null;
            $category = $item['category'] ?? null;
            $state = $item['status'] ?? null;
            $log->info('Webhook offer', [
                'event_name' => 'webhook.offer',
                'position' => $index + 1,
                'code' => is_string($code) && preg_match('/^[\p{L}\d_-]{1,48}$/uD', $code) ? $code : null,
                'category' => is_string($category) && Category::tryFromLabel($category) ? $category : null,
                'city' => is_string($city) && City::tryFromLabel($city) ? $city : null,
                'price' => is_numeric($item['price'] ?? null) ? (float) $item['price'] : null,
                'status' => is_string($state) && OfferStatus::tryFromLabel($state) ? $state : null,
                'stage' => is_numeric($item['stage'] ?? null) ? (int) $item['stage'] : null,
            ] + ($saved[$index] ?? ['result' => $status >= 500 ? 'not_saved' : 'rejected']));
        }
    }
}
