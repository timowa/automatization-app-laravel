<?php

declare(strict_types=1);

namespace App\Services\Vk\Stories;

use App\Exceptions\VkStoryUploadRetryableException;
use App\Helpers\VkApiErrorInspector;
use App\Services\Vk\VkApiService;
use Illuminate\Support\Facades\Log;

final class VkStoryPoster
{
    public function __construct(
        private readonly int $pauseMicroseconds = 350_000,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function post(VkApiService $vkApi, string $postId, string $imagePath, ?callable $beforeSave = null): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $vkApi->storiesPost($postId, $imagePath, $beforeSave);
            } catch (VkStoryUploadRetryableException $e) {
                if ($attempt === VkApiErrorInspector::TIMEOUT_MAX_ATTEMPTS) {
                    throw new VkStoryUploadRetryableException(
                        $e->getMessage().' Попытки исчерпаны.',
                        previous: $e->getPrevious(),
                    );
                }

                Log::channel('vk-stories')->warning('Загрузка фото истории будет повторена', [
                    'attempt' => $attempt,
                    'reason' => $e->getMessage(),
                ]);

                if ($this->pauseMicroseconds > 0) {
                    usleep($this->pauseMicroseconds * $attempt + random_int(0, 100_000));
                }
            }
        }
    }
}
