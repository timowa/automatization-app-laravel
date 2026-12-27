<?php

declare(strict_types=1);

namespace App\Services\Vk\Stories;

use App\Enums\Deal;
use App\Models\VkLoopStory;
use App\Models\VkWallPost;
use App\Services\Vk\VkSharedLock;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use RuntimeException;

final class VkLoopStoryBanner
{
    public function __construct(
        private readonly VkSharedLock $lock,
        private readonly VkStoriesContextFactory $contexts,
        private readonly VkStoriesGenerator $generator,
    ) {}

    public function synchronized(string $offerCode, callable $operation): mixed
    {
        return $this->lock->run('vk-loop:'.$offerCode, $operation);
    }

    public function getOrCreate(VkLoopStory $loop, VkWallPost $post, ?string $verifiedImage = null): array
    {
        if ((int) $post->offer_id !== (int) $loop->offer_id
            || ($loop->banner_post_id !== null && (int) $loop->banner_post_id !== (int) $post->id)) {
            throw new RuntimeException('Пост не соответствует циклу истории');
        }

        $relative = $this->relativePath($loop, (int) $post->id);
        $disk = $this->disk();
        $disk->makeDirectory('banners');
        $absolute = $disk->path($relative);
        if (! is_readable(dirname($absolute)) || ! is_executable(dirname($absolute))) {
            throw new RuntimeException('Хранилище баннеров недоступно для чтения');
        }

        if ($loop->banner_path !== null && $loop->banner_path !== $relative) {
            throw new RuntimeException('Путь баннера не соответствует циклу истории');
        }

        clearstatcache(true, $absolute);
        if (is_link($absolute)) {
            throw new RuntimeException('Недопустимый путь баннера истории');
        }

        if ($disk->exists($relative)) {
            if (! is_file($absolute) || ! is_readable($absolute)) {
                throw new RuntimeException('Баннер истории недоступен для чтения');
            }

            if ($this->isJpeg($absolute)) {
                $loop->update(['banner_path' => $relative, 'banner_post_id' => $post->id]);

                return [$absolute, true];
            }
        }

        if ($loop->banner_path !== null || $loop->is_active) {
            Log::channel('vk-stories')->warning('Баннер цикла отсутствует или повреждён, будет восстановлен', [
                'loop_story_id' => $loop->id,
                'offer_code' => $loop->offer?->code,
            ]);
        }

        // Записываем путь до создания файла: остановка найдёт его даже после сбоя процесса.
        $loop->update(['banner_path' => $relative, 'banner_post_id' => $post->id]);
        $context = $this->contexts->getContext((int) $post->id);
        if ($verifiedImage !== null) {
            $context->image = $verifiedImage;
        }
        $template = match ($context->deal) {
            Deal::SALE => new Templates\SaleStoriesTemplate,
            Deal::RENT_OUT => new Templates\RentStoriesTemplate,
            default => throw new RuntimeException('Неподдерживаемый тип сделки для истории'),
        };
        $generated = $this->generator->generate($context, $template);
        $temporary = $absolute.'.part';

        try {
            if (! $this->isJpeg($generated) || is_link($temporary)
                || ! @copy($generated, $temporary) || ! @chmod($temporary, 0600)
                || ! @rename($temporary, $absolute)) {
                throw new RuntimeException('Не удалось сохранить готовый баннер истории');
            }
        } finally {
            @unlink($generated);
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        return [$absolute, false];
    }

    public function delete(VkLoopStory $loop): void
    {
        if ($loop->banner_path === null) {
            return;
        }

        if ($loop->banner_post_id === null || $loop->banner_path !== $this->relativePath($loop, (int) $loop->banner_post_id)) {
            throw new RuntimeException('Путь баннера не соответствует циклу истории');
        }

        $disk = $this->disk();
        if (! $disk->delete([$loop->banner_path, $loop->banner_path.'.part'])) {
            throw new RuntimeException('Не удалось удалить баннер истории');
        }

        $loop->update(['banner_path' => null]);
    }

    private function isJpeg(string $path): bool
    {
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            throw new RuntimeException('Не удалось прочитать баннер истории');
        }

        return str_starts_with($bytes, "\xFF\xD8")
            && str_ends_with($bytes, "\xFF\xD9")
            && @imagecreatefromstring($bytes) !== false;
    }

    private function relativePath(VkLoopStory $loop, int $postId): string
    {
        return sprintf('banners/%d-%d-%d-%d.jpg', $loop->id, $loop->offer_id, $loop->task_id, $postId);
    }

    private function disk(): FilesystemAdapter
    {
        return Storage::disk('vk-loop-stories');
    }
}
