<?php

declare(strict_types=1);

namespace App\Services\Vk;

use App\Enums\PublicationTaskStatus;
use App\Exceptions\StoryPublicationSkippedException;
use App\Helpers\VkApiErrorInspector;
use App\Models\PublicationTask;
use App\Services\Posting\PostingTaskGate;
use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;
use VK\Exceptions\VKApiException;

final class VkCreationAttempt
{
    public const UNCERTAIN = 'ВКонтакте мог выполнить действие. Проверьте результат перед повторной отправкой.';

    public function __construct(private readonly PublicationTask $task) {}

    public function claim(int $floodAttempt = 0): bool
    {
        return DB::transaction(function () use ($floodAttempt): bool {
            $locked = PublicationTask::query()->lockForUpdate()->findOrFail($this->task->id);
            $result = $locked->result ?? [];
            $waiting = $result['vk_retry_attempt'] ?? null;

            // Задания, отложенные прежней версией, ещё не имеют номера повтора.
            $legacyRetry = $waiting === null && ! isset($result['vk_creation_claimed']);
            $allowed = $floodAttempt === 0
                ? $locked->status === PublicationTaskStatus::QUEUED
                : $locked->status === PublicationTaskStatus::PROCESSING && ($waiting === $floodAttempt || $legacyRetry);
            if (! $allowed) {
                return false;
            }

            unset($result['vk_retry_attempt']);
            $result['vk_creation_claimed'] = true;
            $result['attempt'] = ($result['attempt'] ?? 0) + 1;
            $locked->update(['status' => PublicationTaskStatus::PROCESSING, 'result' => $result]);
            $this->task->refresh();

            return true;
        });
    }

    public function markRetry(int $attempt): void
    {
        $result = $this->task->result ?? [];
        $result['vk_retry_attempt'] = $attempt;
        $this->task->update(['result' => $result]);
    }

    public function confirmed(string $destination): int|string|null
    {
        $attempts = $this->task->result['vk_creation'] ?? [];
        if (array_key_exists($destination, $attempts) && $attempts[$destination] === null) {
            throw new RuntimeException(self::UNCERTAIN);
        }

        return $attempts[$destination] ?? null;
    }

    public function beginStory(): void
    {
        // Пока загружался баннер, объект могли отправить в архив.
        $reason = app(PostingTaskGate::class)->reason($this->task);
        if ($reason !== null) {
            throw new StoryPublicationSkippedException($reason);
        }

        $this->begin('story');
    }

    private function begin(string $destination): void
    {
        $this->record($destination, null);
    }

    public function confirm(string $destination, int|string $id): void
    {
        $this->record($destination, $id);
    }

    public function reject(string $destination): void
    {
        $attempts = $this->task->result['vk_creation'] ?? [];
        unset($attempts[$destination]);
        $this->save($attempts);
    }

    private function record(string $destination, int|string|null $id): void
    {
        $attempts = $this->task->result['vk_creation'] ?? [];
        $attempts[$destination] = $id;
        $this->save($attempts);
    }

    /** @param Closure(): (int|string|null) $create */
    public function create(string $destination, Closure $create): int|string
    {
        if (($id = $this->confirmed($destination)) !== null) {
            return $id;
        }

        $this->begin($destination);

        try {
            $id = $create();
        } catch (Throwable $e) {
            if (VkApiErrorInspector::isFlood($e)
                || ($e instanceof VKApiException && ! in_array($e->getErrorCode(), [1, 10], true))) {
                $this->reject($destination);

                throw $e;
            }

            if ($e instanceof VKApiException) {
                throw $e;
            }

            throw new RuntimeException(self::UNCERTAIN, previous: $e);
        }

        if ($id === null) {
            throw new RuntimeException(self::UNCERTAIN);
        }

        $this->confirm($destination, $id);

        return $id;
    }

    public function fail(string $error): void
    {
        DB::transaction(function () use ($error): void {
            $locked = PublicationTask::query()->lockForUpdate()->findOrFail($this->task->id);
            if ($locked->status === PublicationTaskStatus::PROCESSING) {
                $locked->update(['status' => PublicationTaskStatus::FAILED, 'error' => $error]);
            }
        });
    }

    /** @param array<string, int|string|null> $attempts */
    private function save(array $attempts): void
    {
        $result = $this->task->result ?? [];
        $result['vk_creation'] = $attempts;
        $this->task->update(['result' => $result]);
    }
}
