<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\StoryPublicationSkippedException;
use App\Exceptions\VkStorySaveOutcomeUnknownException;
use App\Models\VkLoopStory;
use App\Services\OfferSnapshots;
use App\Services\Posting\Recovery\RecoveryMedia;
use App\Models\VkWallPost;
use App\Services\Posting\ChannelRegistry;
use App\Services\Vk\Stories\VkLoopStoryBanner;
use App\Services\Vk\Stories\VkStoryPoster;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkImageSaveUncertain;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PublishLoopStoriesCommand extends Command
{
    protected $signature = 'vk:publish-loop-stories';

    protected $description = 'Публикация активных loop-историй раз в 3 дня';

    public function handle(VkApiService $vkApi, ChannelRegistry $channels, VkLoopStoryBanner $banners): int
    {
        $loopStories = VkLoopStory::query()
            ->where('is_active', true)
            ->where('vk_save_pending', false)
            ->whereNull('stopped_by_task_id')
            ->where(fn ($query) => $query->where('next_attempt_at', '<=', now())
                ->orWhere(fn ($legacy) => $legacy->whereNull('next_attempt_at')
                    ->where(fn ($last) => $last->whereNull('last_published_at')
                        ->orWhere('last_published_at', '<=', now()->subDays(3)))))
            ->with('offer')
            ->lazyById();

        foreach ($loopStories as $loop) {
            $offerCode = $loop->offer?->code;
            if ($offerCode === null) {
                continue;
            }

            try {
                $banners->synchronized($offerCode, function () use ($loop, $vkApi, $channels, $banners): void {
                    $loop->refresh();
                    if (! $loop->is_active || $loop->stopped_by_task_id !== null || $loop->vk_save_pending
                        || ($loop->next_attempt_at?->isFuture() ?? $loop->last_published_at?->gt(now()->subDays(3)))) {
                        return;
                    }

                    $this->publish($loop, $vkApi, $channels, $banners);
                });
            } catch (\Throwable $e) {
                Log::channel('vk-stories')->warning('Не удалось обработать цикл истории', [
                    'loop_story_id' => $loop->id,
                    'failure' => $e::class,
                ]);
                Log::channel('job')->warning('VK: Ошибка повторной публикации циклической истории', ['loop_story_id' => $loop->id]);
            }
        }

        $this->info('Переопубликация loop-историй завершена');

        return self::SUCCESS;
    }

    private function publish(VkLoopStory $loop, VkApiService $vkApi, ChannelRegistry $channels, VkLoopStoryBanner $banners): void
    {
        $offer = $loop->offer;
        if (! $offer) {
            return;
        }

        $context = ['loop_story_id' => $loop->id, 'task_id' => $loop->task_id, 'offer_code' => $offer->code];
        if (OfferSnapshots::archivedSince($offer) || OfferSnapshots::superseded($offer)) {
            $loop->update(['is_active' => false, 'next_attempt_at' => null]);

            return;
        }

        if ($channels->disabledReason('vk', $offer->agent) !== null) {
            $loop->update(['is_active' => false, 'next_attempt_at' => null]);
            Log::channel('job')->warning('VK: Повторная публикация истории остановлена: автопубликация выключена', $context);

            return;
        }

        $loop->update(['last_attempt_at' => now(), 'next_attempt_at' => now()->addDay()->setTime(10, 0)]);

        $postId = $loop->banner_post_id ?? $loop->task?->parentTask?->external_id;
        $posts = VkWallPost::query()->where('offer_id', $offer->id);
        if ($postId !== null) {
            $post = $posts->find($postId);
        } else {
            // Старый цикл без привязки можно восстановить только по однозначному посту.
            $legacyPosts = $posts->limit(2)->get();
            $post = $legacyPosts->count() === 1 ? $legacyPosts->first() : null;
        }
        if (! $post) {
            $loop->update(['is_active' => false, 'next_attempt_at' => null]);
            Log::channel('job')->warning('VK: Повторная публикация истории остановлена: пост не найден', $context);

            return;
        }

        $vkUser = $offer->agent?->vkUser;
        if (! $vkUser || $vkUser->getToken() === '' || ! $vkUser->is_token_available) {
            Log::channel('vk-stories')->warning('Публикация повторной истории пропущена: нет действующего доступа к странице', $context);

            return;
        }

        $recovery = isset($loop->task?->result['recovery']);
        try {
            $photos = $recovery ? RecoveryMedia::verified($offer, $loop->task, $post) : null;
        } catch (\DomainException) {
            $loop->update(['is_active' => false, 'next_attempt_at' => null]);
            Log::channel('vk-stories')->warning('Данные восстановленного цикла изменились. Нужна сверка.', $context);

            return;
        }

        $vkApi->setToken($vkUser->getToken());

        try {
            $postExists = $vkApi->wallPostExists($post->getFullId());
        } catch (\Throwable $e) {
            Log::channel('vk-stories')->warning('Не удалось проверить пост для повторной истории', $context + ['failure' => $e::class]);

            return;
        }

        if (! $postExists) {
            $loop->update(['is_active' => false, 'next_attempt_at' => null]);
            Log::channel('job')->warning('VK: Повторная публикация истории остановлена: пост удалён или не найден во ВКонтакте', $context);

            return;
        }

        try {
            [$image, $reused] = $banners->getOrCreate($loop, $post, $photos[0] ?? null);
            app(VkStoryPoster::class)->post($vkApi, $post->getFullId(), $image, function () use ($loop, $offer, $post, $recovery): void {
                if (! $loop->refresh()->is_active || OfferSnapshots::archivedSince($offer) || OfferSnapshots::superseded($offer)) {
                    $loop->update(['is_active' => false, 'next_attempt_at' => null]);
                    throw new StoryPublicationSkippedException('Цикл историй уже остановлен');
                }
                if ($recovery) {
                    RecoveryMedia::verified($offer->fresh(), $loop->task, $post->fresh());
                }
            }, $context + [
                'reused_banner' => $reused,
                'before_save' => fn () => $loop->update(['vk_save_pending' => true]),
                'save_rejected' => fn () => $loop->update(['vk_save_pending' => false]),
            ]);
            $loop->update([
                'last_published_at' => now(),
                'next_attempt_at' => now()->addDays(3)->setTime(10, 0),
                'vk_save_pending' => false,
            ]);
            Log::channel('job')->info('VK: Циклическая история переопубликована', $context);
        } catch (\Throwable $e) {
            if ($e instanceof VkImageSaveUncertain || $e instanceof VkStorySaveOutcomeUnknownException) {
                $loop->update(['vk_save_pending' => true, 'is_active' => false, 'next_attempt_at' => null]);
            } elseif ($e instanceof \DomainException && isset($loop->task?->result['recovery'])) {
                $loop->update(['is_active' => false, 'next_attempt_at' => null]);
            } elseif ($e instanceof StoryPublicationSkippedException
                && (str_contains($e->getMessage(), 'недоступна') || str_contains($e->getMessage(), '404'))) {
                $loop->update(['is_active' => false, 'next_attempt_at' => null]);
            } elseif ($loop->is_active && ($e instanceof StoryPublicationSkippedException
                || ($e instanceof \VK\Exceptions\VKApiException && $e->getErrorCode() === 5))) {
                $loop->update(['next_attempt_at' => now()->addDays(3)->setTime(10, 0)]);
            }

            Log::channel('vk-stories')->warning(VkStoryPoster::safeFailure($e), $context);
            Log::channel('job')->warning('VK: Ошибка повторной публикации циклической истории', $context);
        }
    }
}
