<?php

declare(strict_types=1);

namespace App\Services\Vk\Stories;

use App\Exceptions\NotFoundException;
use App\Exceptions\StoryPublicationSkippedException;
use App\Exceptions\VkStoryNotSavedException;
use App\Exceptions\VkStorySaveOutcomeUnknownException;
use App\Exceptions\VkStoryUploadRetryableException;
use App\Helpers\VkApiErrorInspector;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkImageAttempts;
use App\Services\Vk\VkImageSaveUncertain;
use App\Services\Vk\VkImageUploadFailure;
use Throwable;
use VK\Exceptions\VKApiException;

final class VkStoryPoster
{
    public function __construct(private readonly ?int $pauseMicroseconds = null) {}

    public function post(
        VkApiService $vkApi,
        string $postId,
        string $imagePath,
        ?callable $beforeSave = null,
        array $context = [],
    ): array {
        $attempts = $this->pauseMicroseconds === null
            ? app(VkImageAttempts::class)
            : new VkImageAttempts($this->pauseMicroseconds);
        try {
            return $vkApi->withImageContext(array_diff_key($context, ['before_save' => true]) + ['story' => true], fn () => $attempts->run(
                'vk-stories',
                function (int $attempt, array &$details) use ($vkApi, $postId, $imagePath, $beforeSave, $context): array {
                    $save = function () use ($beforeSave, $context): void {
                        if ($beforeSave !== null) {
                            $beforeSave();
                        }
                        ($context['before_save'] ?? static fn () => null)();
                    };

                    try {
                        $saved = $vkApi->storiesPost($postId, $imagePath, $save);
                    } finally {
                        $details = $vkApi->storyUploadDiagnostics();
                    }
                    if (! VkApiService::isStorySaveSuccessful($saved)) {
                        if (in_array($saved['count'] ?? null, [0, '0'], true)) {
                            ($context['save_rejected'] ?? static fn () => null)();
                            throw new VkStoryNotSavedException('ВКонтакте не сохранил историю (count = 0)');
                        }

                        throw new VkStorySaveOutcomeUnknownException('ВКонтакте не подтвердил сохранение истории.');
                    }

                    return $saved;
                },
                array_intersect_key($context, array_flip(['task_id', 'offer_code', 'loop_story_id', 'reused_banner'])),
            ));
        } catch (VkImageUploadFailure $e) {
            $status = isset($e->diagnostics['http_status']) ? ' (ответ '.$e->diagnostics['http_status'].')' : '';
            $exhausted = $e->retryable ? '. Попытки исчерпаны.' : '';

            if ($e->retryable) {
                throw new VkStoryUploadRetryableException($e->getMessage().$status.$exhausted);
            }

            throw new VkStoryNotSavedException($e->getMessage().$status);
        } catch (VkStoryUploadRetryableException $e) {
            throw new VkStoryUploadRetryableException($e->getMessage().' Попытки исчерпаны.');
        } catch (Throwable $e) {
            if (VkApiErrorInspector::isVkUnknownError($e)) {
                throw new VkStoryUploadRetryableException('ВКонтакте вернул ошибку (код 1). Попытки исчерпаны.');
            }
            if (VkApiErrorInspector::isHttp405($e)) {
                throw new VkStoryUploadRetryableException('ВКонтакте не принял загрузку фото истории (ответ 405). Попытки исчерпаны.');
            }

            $retryable = VkStoryUploadRetryableException::fromUploadFailure($e);
            if ($retryable !== null) {
                throw new VkStoryUploadRetryableException($retryable->getMessage().' Попытки исчерпаны.');
            }

            throw $e;
        }
    }

    public static function safeFailure(Throwable $e): string
    {
        return match (true) {
            $e instanceof VkStorySaveOutcomeUnknownException, $e instanceof VkStoryNotSavedException, $e instanceof NotFoundException => $e->getMessage(),
            $e instanceof VkImageSaveUncertain => 'Результат сохранения истории ВКонтакте не подтверждён',
            $e instanceof StoryPublicationSkippedException => $e->getMessage(),
            $e instanceof VKApiException => 'ВКонтакте отклонил публикацию истории (код '.$e->getErrorCode().')',
            default => 'Ошибка обработки изображения истории ВКонтакте',
        };
    }
}
