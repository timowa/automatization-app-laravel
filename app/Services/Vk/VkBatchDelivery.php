<?php

declare(strict_types=1);

namespace App\Services\Vk;

use App\Models\PublicationTask;
use App\Models\VkProduct;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use VK\Exceptions\VKApiException;

final class VkBatchDelivery
{
    private const LIMIT = 25;

    public function __construct(private readonly PublicationTask $task) {}

    /** @param Collection<int, VkProduct> $products */
    public function products(Collection $products, Closure $send, bool $archive = false): void
    {
        $result = $this->task->result ?? [];
        $confirmed = $result['vk_products'] ?? [];
        $pending = $products->reject(fn (VkProduct $product) => isset($confirmed[$this->key($product)]));
        foreach ($pending->chunk(self::LIMIT) as $chunk) {
            $targets = $chunk->map(fn (VkProduct $product) => [
                'group_id' => (int) $product->group_id,
                'product_id' => (int) $product->product_id,
            ])->values()->all();
            try {
                $rows = $send($targets);
            } catch (Throwable $e) {
                $this->logFailure($e);
                continue;
            }

            $byKey = [];
            foreach ($rows as $row) {
                if (isset($row['group_id'], $row['product_id'])) {
                    $byKey[$row['group_id'].':'.$row['product_id']][] = $row['response'] ?? null;
                }
            }

            $ids = [];
            foreach ($chunk as $product) {
                $key = $this->key($product);
                if (($byKey[$key] ?? []) === [1]) {
                    $confirmed[$key] = true;
                    $ids[] = $product->id;
                }
            }
            $result['vk_products'] = $confirmed;
            DB::transaction(function () use ($archive, $ids, $result): void {
                if ($archive && $ids !== []) {
                    VkProduct::whereIn('id', $ids)->update(['is_archived' => true]);
                }
                $this->task->update(['result' => $result]);
            });
        }

        $missing = $products->reject(fn (VkProduct $product) => isset($confirmed[$this->key($product)]))->count();
        if ($missing > 0) {
            throw new RuntimeException("ВКонтакте не подтвердил изменение товаров. Осталось обработать {$missing}.");
        }
    }

    private function key(VkProduct $product): string
    {
        return $product->group_id.':'.$product->product_id;
    }

    /** @param list<int> $groups */
    public function reposts(array $groups, Closure $send): void
    {
        $result = $this->task->result ?? [];
        $states = $result['vk_reposts'] ?? [];
        $pending = array_diff(array_unique($groups), array_keys($states));
        foreach (array_chunk($pending, self::LIMIT) as $chunk) {
            // До подтверждения не повторяем потенциально опубликованный репост.
            foreach ($chunk as $id) {
                $states[$id] = null;
            }
            $result['vk_reposts'] = $states;
            $this->task->update(['result' => $result]);

            try {
                $rows = $send($chunk);
            } catch (Throwable $e) {
                $this->logFailure($e);
                $denied = $e->getMessage() === VkApiService::NO_REPOST_RIGHTS_MESSAGE;
                if ($denied || ($e instanceof VKApiException && ! in_array($e->getErrorCode(), [1, 10], true))) {
                    $states = array_diff_key($states, array_flip($chunk));
                    $result['vk_reposts'] = $states;
                    $this->task->update(['result' => $result]);
                    if ($denied) {
                        continue;
                    }
                    throw $e;
                }
                throw new RuntimeException(VkCreationAttempt::UNCERTAIN, previous: $e);
            }

            foreach ($rows as $row) {
                $id = (int) ($row['group_id'] ?? 0);
                if (! in_array($id, $chunk, true) || isset($states[$id])) {
                    continue;
                }
                $response = $row['response'] ?? null;
                if (($response['success'] ?? null) === 1) {
                    $states[$id] = $response['post_id'] ?? true;
                } elseif ($response === false || ($response['success'] ?? null) === 0) {
                    unset($states[$id]);
                }
            }
            $result['vk_reposts'] = $states;
            $this->task->update(['result' => $result]);
        }

        if (in_array(null, $states, true)) {
            throw new RuntimeException(VkCreationAttempt::UNCERTAIN);
        }
        $missing = count(array_diff($groups, array_keys($states)));
        if ($missing > 0) {
            throw new RuntimeException("ВКонтакте отклонил репосты. Проверьте права в группах. Осталось групп — {$missing}.");
        }
    }

    private function logFailure(Throwable $error): void
    {
        Log::channel($this->task->type->logChannel())->error('ВКонтакте не подтвердил пакет действий', [
            'task_id' => $this->task->id, 'publication_id' => $this->task->publication_id,
            'error_type' => $error::class,
        ]);
    }
}
