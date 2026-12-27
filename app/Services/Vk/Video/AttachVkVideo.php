<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\Enums\PublicationTaskType;
use App\Models\Offer;
use App\Services\Posting\ChannelRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use VK\Exceptions\VKApiException;

final class AttachVkVideo
{
    public function __construct(private VkVideoTransport $transport, private ChannelRegistry $channels) {}

    public static function ready(): Builder
    {
        return DB::table('vk_post_videos as selection')
            ->join('publication_tasks as task', 'task.publication_id', '=', 'selection.publication_id')
            ->join('vk_posts as post', 'post.task_id', '=', 'task.id')
            ->where('task.type', PublicationTaskType::VK_POST->value)
            ->where('task.status', 'success')
            ->whereNull('selection.attached_at')
            ->whereNotExists(fn (Builder $query) => $query->from('vk_video_sources as source')
                ->join('vk_video_uploads as upload', 'upload.id', '=', 'source.upload_id')
                ->whereColumn('source.publication_id', 'selection.publication_id')
                ->whereNull('upload.confirmed_at'));
    }

    public function execute(int $publicationId): void
    {
        if (! config('vk-video.enabled')) {
            return;
        }

        Cache::lock("vk:video:post:{$publicationId}", 200)->get(function () use ($publicationId): void {
            $selection = DB::table('vk_post_videos')->where('publication_id', $publicationId);
            $post = self::ready()->where('selection.publication_id', $publicationId)
                ->whereNotNull('selection.next_at')->first(['post.*', 'selection.upload_id']);
            if ($post === null) {
                return;
            }

            try {
                $offer = Offer::with('agent.vkUser')->find($post->offer_id);
                $agent = $offer?->agent;
                $user = $agent?->vkUser;
                if ($user === null || (int) $user->vk_user_id !== (int) $post->owner_id
                    || ! $user->is_token_available || $user->getToken() === ''
                    || $this->channels->unavailableReason('vk', $agent) !== null) {
                    throw new VideoOperationFailed('assignment_or_access_changed');
                }

                $uploads = DB::table('vk_video_sources as source')
                    ->join('vk_video_uploads as upload', 'upload.id', '=', 'source.upload_id')
                    ->where('source.publication_id', $publicationId)->where('upload.owner_id', $post->owner_id)
                    ->where('upload.agent_id', $agent->id)->whereNotNull('upload.confirmed_at')
                    ->whereNotNull('upload.video_id')->distinct()->select('upload.id', 'upload.video_id');
                $upload = $post->upload_id === null
                    ? $uploads->inRandomOrder()->first()
                    : $uploads->where('upload.id', $post->upload_id)->first();
                if ($upload === null) {
                    throw new VideoOperationFailed('video_for_post_missing');
                }

                // Commit the choice before contacting VK so retries always use the same video.
                $selection->update(['upload_id' => $upload->id]);
                $this->transport->attachToPost($user->getToken(), (int) $post->owner_id, (int) $post->post_id, (int) $upload->video_id);
                $selection->update(['attached_at' => now(), 'next_at' => null, 'error_code' => null]);
                Log::channel('job')->info('Видео добавлено к посту ВКонтакте', ['publication_id' => $publicationId]);
            } catch (Throwable $error) {
                $vkCode = $error instanceof VKApiException ? (int) $error->getErrorCode() : null;
                $reason = match (true) {
                    $error instanceof VideoOperationFailed => $error->reason,
                    $vkCode !== null => 'vk_'.$vkCode,
                    default => 'post_video_edit_failed',
                };
                $retry = match (true) {
                    $error instanceof VideoOperationFailed => $error->retryable,
                    $vkCode !== null => in_array($vkCode, [1, 6, 9, 10, 29], true),
                    default => true,
                };
                $selection->update(['error_code' => $reason, 'next_at' => $retry ? now()->addMinutes(10) : null]);
                Log::channel('vk-videos')->warning('Не удалось добавить видео к посту ВКонтакте', [
                    'publication_id' => $publicationId,
                    'code' => $reason,
                ]);
            }
        });
    }
}
