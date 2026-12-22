<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Deal;
use App\Exceptions\StoryPublicationSkippedException;
use App\Exceptions\VkStoryNotSavedException;
use App\Exceptions\VkStorySaveOutcomeUnknownException;
use App\Helpers\VkApiErrorInspector;
use App\Interfaces\VkStoriesTemplateInterface;
use App\Models\VkLoopStory;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\OfferSnapshots;
use App\Services\Posting\ChannelRegistry;
use App\Services\Posting\Recovery\RecoveryMedia;
use App\Services\Vk\Stories\Templates\RentStoriesTemplate;
use App\Services\Vk\Stories\Templates\SaleStoriesTemplate;
use App\Services\Vk\Stories\VkStoriesContext;
use App\Services\Vk\Stories\VkStoriesContextFactory;
use App\Services\Vk\Stories\VkStoriesGenerator;
use App\Services\Vk\Stories\VkStoryPoster;
use App\Services\Vk\VkApiService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PublishLoopStoriesCommand extends Command
{
    protected $signature = 'vk:publish-loop-stories';

    protected $description = 'Публикация активных loop-историй раз в 3 дня';

    public function handle(VkApiService $vkApi, ChannelRegistry $channels): int
    {
        $threshold = Carbon::now()->subDays(3);

        $due = VkLoopStory::query()
            ->where('is_active', true)
            ->where(function ($query) use ($threshold): void {
                $query->where('next_attempt_at', '<=', now())
                    ->orWhere(fn ($legacy) => $legacy->whereNull('next_attempt_at')
                        ->where(fn ($last) => $last->whereNull('last_published_at')
                            ->orWhere('last_published_at', '<=', $threshold)));
            });
        $loopStories = (clone $due)->get();

        if ($loopStories->isEmpty()) {
            $this->info('Нет активных loop-историй для публикации');

            return self::SUCCESS;
        }

        foreach ($loopStories as $loopStory) {
            try {
                $offer = $loopStory->offer;
                if (! $offer) {
                    continue;
                }

                if (OfferSnapshots::archivedSince($offer) || OfferSnapshots::superseded($offer)) {
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                    Log::channel('job')->info('Повтор истории остановлен после изменения объекта', [
                        'offer_id' => $offer->id,
                    ]);

                    continue;
                }

                if ($channels->disabledReason('vk', $offer->agent) !== null) {
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                    Log::channel('job')->warning('Повторная публикация истории остановлена: автопубликация выключена', [
                        'offer_id' => $offer->id,
                        'loop_story_id' => $loopStory->id,
                    ]);

                    continue;
                }

                // Резервируем попытку до следующего ежедневного запуска, включая обрыв процесса.
                if (! (clone $due)->whereKey($loopStory->id)->update([
                    'last_attempt_at' => now(), 'next_attempt_at' => now()->addDay()->setTime(10, 0),
                ])) {
                    continue;
                }
                $loopStory->refresh();

                $post = VkWallPost::where('offer_id', $offer->id)->first();
                if (! $post) {
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                    Log::channel('job')->warning('Повторная публикация истории остановлена: пост не найден', [
                        'offer_id' => $offer->id,
                        'loop_story_id' => $loopStory->id,
                    ]);

                    continue;
                }

                $agent = $offer->agent;
                /** @var VkUser|null $vkUser */
                $vkUser = $agent?->vkUser;

                if (! $vkUser || $vkUser->getToken() === '' || ! $vkUser->is_token_available) {
                    Log::channel('vk-stories')->warning('Публикация повторной истории пропущена: нет действующего доступа к странице', [
                        'loop_story_id' => $loopStory->id,
                        'offer_id' => $offer->id,
                    ]);
                    continue;
                }

                $recovery = isset($loopStory->task?->result['recovery']);
                $photos = $recovery ? RecoveryMedia::verified($offer, $loopStory->task, $post) : null;
                $vkApi->setToken($vkUser->getToken());

                try {
                    $postExists = $vkApi->wallPostExists($post->getFullId());
                } catch (\Throwable $e) {
                    Log::channel('job')->warning('Повторная публикация истории отложена: не удалось проверить пост', [
                        'loop_story_id' => $loopStory->id,
                        'post_id' => $post->id,
                    ]);
                    Log::channel('vk-stories')->error($e->getMessage(), [
                        'exception' => $e,
                        'loop_story_id' => $loopStory->id,
                        'post_id' => $post->id,
                    ]);

                    continue;
                }

                if (! $postExists) {
                    Log::channel('job')->warning('Повторная публикация истории остановлена: пост удалён или не найден во ВКонтакте', [
                        'offer_id' => $offer->id,
                        'post_id' => $post->id,
                        'loop_story_id' => $loopStory->id,
                    ]);
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);

                    continue;
                }

                $context = (new VkStoriesContextFactory)->getContext((int) $post->id);
                if ($photos !== null) {
                    $context->image = $photos[0];
                }
                $template = $this->resolveTemplate($context);
                $image = app(VkStoriesGenerator::class)->generate($context, $template);

                try {
                    $res = (new VkStoryPoster)->post($vkApi, $post->getFullId(), $image, function () use ($loopStory, $offer, $post, $recovery): void {
                        if (! $loopStory->refresh()->is_active || OfferSnapshots::archivedSince($offer) || OfferSnapshots::superseded($offer)) {
                            $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                            throw new StoryPublicationSkippedException('Цикл историй уже остановлен');
                        }
                        if ($recovery) {
                            RecoveryMedia::verified($offer->fresh(), $loopStory->task, $post->fresh());
                        }
                    });

                    if (! VkApiService::isStorySaveSuccessful($res)) {
                        throw new VkStoryNotSavedException('ВКонтакте не сохранил историю (count = 0).');
                    }
                } finally {
                    if (is_string($image) && $image !== '' && is_file($image)) {
                        try {
                            unlink($image);
                        } catch (\Throwable) {
                        }
                    }
                }

                $loopStory->update(['last_published_at' => now(), 'next_attempt_at' => now()->addDays(3)->setTime(10, 0)]);

                Log::channel('job')->info('Loop-история переопубликована', [
                    'offer_id' => $offer->id,
                    'post_id' => $post->id,
                ]);
            } catch (\Throwable $e) {
                if ($e instanceof \DomainException && isset($loopStory->task?->result['recovery'])) {
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                    Log::channel('vk-stories')->warning('Данные восстановленного цикла изменились. Нужна сверка.', [
                        'loop_story_id' => $loopStory->id,
                    ]);
                } elseif ($e instanceof VkStorySaveOutcomeUnknownException) {
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                    Log::channel('vk-stories')->warning($e->getMessage(), ['exception' => $e, 'loop_story_id' => $loopStory->id]);
                    Log::channel('job')->warning('Повтор истории приостановлен до проверки результата', [
                        'loop_story_id' => $loopStory->id,
                    ]);
                } elseif ($this->shouldStopLoop($e)) {
                    $loopStory->update(['is_active' => false, 'next_attempt_at' => null]);
                    Log::channel('vk-stories')->warning($e->getMessage(), [
                        'exception' => $e,
                        'loop_story_id' => $loopStory->id,
                    ]);
                    Log::channel('job')->warning('Повторная публикация истории остановлена: ссылка на фото недоступна', [
                        'loop_story_id' => $loopStory->id,
                    ]);
                } elseif ($e instanceof StoryPublicationSkippedException && ! $loopStory->is_active) {
                    continue;
                } elseif ($this->shouldPostponeLoopRetry($e)) {
                    $loopStory->update(['next_attempt_at' => now()->addDays(3)->setTime(10, 0)]);
                    Log::channel('vk-stories')->warning($e->getMessage(), [
                        'exception' => $e,
                        'loop_story_id' => $loopStory->id,
                    ]);
                    Log::channel('job')->warning('Повторная публикация истории пропущена', [
                        'loop_story_id' => $loopStory->id,
                    ]);
                } elseif (VkApiErrorInspector::isTimeout($e)) {
                    Log::channel('job')->warning('Повторная публикация истории отложена из-за обрыва связи', [
                        'loop_story_id' => $loopStory->id,
                    ]);
                    Log::channel('vk-stories')->warning($e->getMessage(), [
                        'exception' => $e,
                        'loop_story_id' => $loopStory->id,
                    ]);
                } else {
                    Log::channel('job')->warning('Ошибка переопубликации loop-истории', [
                        'loop_story_id' => $loopStory->id,
                    ]);
                    Log::channel('vk-stories')->error($e->getMessage(), [
                        'exception' => $e,
                        'loop_story_id' => $loopStory->id,
                    ]);
                }
            }

            usleep(350_000);
        }

        $this->info('Переопубликация loop-историй завершена');

        return self::SUCCESS;
    }

    private function shouldStopLoop(\Throwable $e): bool
    {
        if (! $e instanceof StoryPublicationSkippedException) {
            return false;
        }

        $message = $e->getMessage();

        return str_contains($message, 'недоступна')
            || str_contains($message, '404');
    }

    private function shouldPostponeLoopRetry(\Throwable $e): bool
    {
        if ($e instanceof VkStoryNotSavedException || $this->shouldStopLoop($e)) {
            return false;
        }

        $message = $e->getMessage();

        return $e instanceof StoryPublicationSkippedException
            || str_contains($message, '404')
            || str_contains($message, 'User authorization failed');
    }

    private function resolveTemplate(VkStoriesContext $context): VkStoriesTemplateInterface
    {
        return match ($context->deal) {
            Deal::SALE => new SaleStoriesTemplate,
            Deal::RENT_OUT => new RentStoriesTemplate,
            default => throw new \RuntimeException('Неподдерживаемый тип сделки для истории: '.$context->getDeal()),
        };
    }
}
