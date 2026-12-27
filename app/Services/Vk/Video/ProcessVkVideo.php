<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\Enums\PublicationTaskType;
use App\Models\Offer;
use App\Services\OfferSnapshots;
use App\Services\Posting\ChannelRegistry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;
use VK\Exceptions\VKApiException;

final class ProcessVkVideo
{
    public const LEASE_SECONDS = 200;

    public function __construct(private VkVideoTransport $transport, private ChannelRegistry $channels) {}

    public function execute(int $id): void
    {
        $lease = (string) Str::uuid();
        $row = $this->claim($id, $lease);
        if ($row === null) {
            return;
        }

        try {
            $changes = $this->step($row, $lease);
        } catch (Throwable $error) {
            $changes = $this->failure($row, $error);
        }

        DB::transaction(function () use ($row, $lease, $changes): void {
            if ($changes['phase'] === 'cancelled' && $this->leased($row->id, $lease)->lockForUpdate()->first(['id']) !== null
                && $this->tokenFor($this->eligibleOffer($row), (int) $row->owner_id) !== null) {
                $changes = $this->schedule($row->phase, 0);
            }

            if ($this->leased($row->id, $lease)->update($changes + [
                'lease_until' => null,
                'lease_token' => null,
                'queued_until' => null,
                'updated_at' => now(),
                'error_code' => null,
                'attempts' => 0,
            ]) !== 1) {
                return;
            }

            if (isset($changes['confirmed_at'])) {
                DB::table('vk_video_recipients')->where('upload_id', $row->id)
                    ->where('channel', 'vk')->update(['confirmed_at' => $changes['confirmed_at']]);
            }
        });

        if (isset($changes['error_code'])) {
            Log::channel('vk-videos')->warning('Обработка видеозаписи отложена или остановлена', [
                'upload_id' => $row->id,
                'phase' => $changes['phase'],
                'code' => $changes['error_code'],
            ]);
        } elseif (isset($changes['confirmed_at'])) {
            Log::channel('job')->info('Видеозапись ВКонтакте подтверждена', ['upload_id' => $row->id, 'video_id' => $row->video_id]);
        }
    }

    private function claim(int $id, string $lease): ?stdClass
    {
        return DB::transaction(function () use ($id, $lease): ?stdClass {
            $row = DB::table('vk_video_uploads')->where('id', $id)->where('next_at', '<=', now())
                ->where(fn (Builder $query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))
                ->lockForUpdate()->first();
            if ($row === null || (! config('vk-video.enabled') && $row->phase !== 'cleanup')) {
                return null;
            }

            $state = [
                'lease_token' => $lease,
                'lease_until' => now()->addSeconds(self::LEASE_SECONDS),
            ];
            if ($row->phase === 'download' && $row->file_key === null) {
                $state['file_key'] = bin2hex(random_bytes(16));
            }
            DB::table('vk_video_uploads')->where('id', $id)->update($state);

            return (object) array_replace((array) $row, $state);
        });
    }

    private function step(stdClass $row, string $lease): array
    {
        if ($row->phase === 'cleanup') {
            return $this->cleanup($row);
        }
        if ($row->phase === 'reserving') {
            return $this->stop('review', 'reservation_outcome_unknown');
        }

        $offer = $this->eligibleOffer($row);
        $token = $this->tokenFor($offer, (int) $row->owner_id);
        if ($token === null) {
            return $this->stop(
                in_array($row->phase, ['reserved', 'transferring', 'confirming'], true) ? 'review' : 'cancelled',
                'assignment_or_access_changed',
            );
        }

        if ($row->phase === 'download' && $row->wait_until > now()->toDateTimeString()
            && $this->ordinaryTasksPending($offer)) {
            return $this->schedule('download', 60, ['attempts' => $row->attempts]);
        }

        return match ($row->phase) {
            'download' => $this->download($row, $lease),
            'ready' => $this->reserve($row, $lease, $token),
            'reserved' => $this->transfer($row, $lease, $token),
            'transferring', 'confirming' => $this->confirm($row, $token),
            default => $this->stop('review', 'invalid_phase'),
        };
    }

    private function eligibleOffer(stdClass $row): ?Offer
    {
        $ids = DB::table('vk_video_sources as source')->join('publication_tasks as task', 'task.publication_id', '=', 'source.publication_id')
            ->where('source.upload_id', $row->id)->where('task.type', PublicationTaskType::VK_POST->value)
            ->where('task.status', '!=', 'cancelled')->distinct()->orderByDesc('source.offer_id')->pluck('source.offer_id');

        foreach ($ids as $id) {
            $offer = Offer::with('agent.vkUser')->find($id);
            if ($offer !== null && ! $offer->is_draft && ! $offer->skip_reason
                && (int) $offer->agent_id === (int) $row->agent_id && ! OfferSnapshots::superseded($offer)) {
                return $offer;
            }
        }

        return null;
    }

    private function tokenFor(?Offer $offer, int $owner): ?string
    {
        $agent = $offer?->agent;
        $vk = $agent?->vkUser;
        if ($vk === null || (int) $vk->vk_user_id !== $owner || ! $vk->is_token_available
            || $vk->getToken() === '' || ! empty($vk->deactivated)
            || $this->channels->unavailableReason('vk', $agent) !== null) {
            return null;
        }

        return $vk->getToken();
    }

    private function checkBeforeSend(stdClass $row, string $token): void
    {
        $this->transport->checkAccess($token, (int) $row->owner_id);
        if (! config('vk-video.enabled') || $this->tokenFor($this->eligibleOffer($row), (int) $row->owner_id) !== $token) {
            throw new VideoOperationFailed('assignment_or_access_changed');
        }
    }

    private function ordinaryTasksPending(Offer $offer): bool
    {
        return DB::table('publication_tasks as task')
            ->join('publications as publication', 'publication.id', '=', 'task.publication_id')
            ->leftJoin('publication_tasks as parent', 'parent.id', '=', 'task.dependent_task_id')
            ->where('publication.offer_id', $offer->id)
            ->whereNotIn('task.type', [PublicationTaskType::VK_LOOP_STORY->value, PublicationTaskType::VK_END_LOOP_STORY->value])
            ->where(fn (Builder $query) => $query->whereIn('task.status', ['pending', 'queued', 'processing'])
                ->orWhere(fn (Builder $waiting) => $waiting->where('task.status', 'waiting')->where('parent.status', 'success')))
            ->where(fn (Builder $query) => $query->whereNull('parent.id')->orWhere('parent.status', 'success'))
            ->exists();
    }

    private function download(stdClass $row, string $lease): array
    {
        $path = $this->path($row);
        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new VideoOperationFailed('storage_unavailable', true);
        }
        if (is_file($path)) {
            return $this->schedule('ready', 0, ['file_bytes' => filesize($path)]);
        }

        $lock = Cache::lock('vk:video:disk', 150);
        if (! $lock->get()) {
            return $this->schedule('download', 60, ['attempts' => $row->attempts]);
        }

        $part = $path.'.'.$lease.'.part';
        try {
            $limit = (int) config('vk-video.max_bytes');
            $used = 0;
            foreach (new \FilesystemIterator($directory) as $entry) {
                if ($entry->isFile()) {
                    $used += $entry->getSize();
                }
            }
            if (disk_free_space($directory) < $limit + config('vk-video.reserve_bytes')
                || $used + $limit > config('vk-video.storage_bytes')) {
                throw new VideoOperationFailed('storage_limit', true);
            }

            $bytes = $this->transport->download(Crypt::decryptString($row->source_url), $part, $limit);
            if (! $this->leased($row->id, $lease)->exists() || ! @rename($part, $path)) {
                throw new VideoOperationFailed('file_commit_failed', true);
            }

            return $this->schedule('ready', 0, ['file_bytes' => $bytes]);
        } finally {
            if (is_file($part)) {
                @unlink($part);
            }
            $lock->release();
        }
    }

    private function reserve(stdClass $row, string $lease, string $token): array
    {
        if (! is_file($this->path($row))) {
            throw new VideoOperationFailed('ready_file_missing');
        }
        $this->checkBeforeSend($row, $token);
        $this->begin($row, $lease, 'reserving');
        $saved = $this->transport->reserve($token, (int) $row->id);
        $video = (int) ($saved['video_id'] ?? 0);
        if ((int) ($saved['owner_id'] ?? 0) !== (int) $row->owner_id || $video <= 0
            || ! is_string($saved['upload_url'] ?? null) || $saved['upload_url'] === '') {
            return $this->stop('review', 'reservation_unconfirmed');
        }

        return $this->schedule('reserved', 0, [
            'video_id' => $video,
            'upload_url' => Crypt::encryptString($saved['upload_url']),
        ]);
    }

    private function transfer(stdClass $row, string $lease, string $token): array
    {
        $path = $this->path($row);
        if (! is_file($path) || filesize($path) !== (int) $row->file_bytes) {
            return $this->stop('review', 'reserved_file_missing');
        }

        $this->checkBeforeSend($row, $token);
        $encryptedUrl = $row->upload_url;
        $url = Crypt::decryptString($encryptedUrl);
        try {
            $this->transport->checkUploadAddress($url);
        } catch (VideoOperationFailed $error) {
            if ($error->reason !== 'host_forbidden') {
                throw $error;
            }

            return array_replace($this->stop('review', 'upload_host_not_trusted'), ['upload_url' => $row->upload_url]);
        }
        $deadline = now()->addHours(2)->toDateTimeString();
        $this->begin($row, $lease, 'transferring', ['confirm_until' => $deadline, 'upload_url' => null]);
        try {
            $receipt = $this->transport->transfer($url, $path);
        } catch (VideoOperationFailed $error) {
            if (! in_array($error->reason, ['transfer_not_started', 'dns_unavailable'], true)) {
                throw $error;
            }

            $attempt = (int) $row->attempts + 1;
            $delay = [1 => 60, 2 => 180][$attempt] ?? null;
            if ($delay === null) {
                return $this->stop('review', 'transfer_attempts_exhausted') + ['attempts' => $attempt];
            }

            return $this->schedule('reserved', $delay, [
                'attempts' => $attempt,
                'error_code' => $error->reason,
                'confirm_until' => null,
                'upload_url' => $encryptedUrl,
            ]);
        }
        $valid = (int) ($receipt['video_id'] ?? 0) === (int) $row->video_id
            && (int) ($receipt['size'] ?? 0) === (int) $row->file_bytes
            && (int) ($receipt['owner_id'] ?? $row->owner_id) === (int) $row->owner_id;

        return $this->schedule($valid ? 'confirming' : 'transferring', 60, [
            'error_code' => $valid ? null : 'transfer_receipt_unconfirmed',
            'received_at' => $valid ? now() : null,
        ]);
    }

    private function confirm(stdClass $row, string $token): array
    {
        $video = $this->transport->lookup($token, (int) $row->owner_id, (int) $row->video_id);
        if ((int) ($video['owner_id'] ?? 0) === (int) $row->owner_id
            && (int) ($video['id'] ?? 0) === (int) $row->video_id && empty($video['processing'])
            && empty($video['converting']) && (int) ($video['duration'] ?? 0) > 0 && ! empty($video['player'])) {
            if (isset($video['privacy_view']) && ! in_array($video['privacy_view'], ['only_me', ['only_me']], true)) {
                return $this->stop('review', 'privacy_unconfirmed');
            }

            return $this->schedule('cleanup', 0, ['confirmed_at' => now()]);
        }

        return $this->awaitConfirmation($row);
    }

    private function cleanup(stdClass $row): array
    {
        if ($row->confirmed_at === null || DB::table('vk_video_recipients')->where('upload_id', $row->id)->whereNull('confirmed_at')->exists()) {
            return $this->schedule('cleanup', 300);
        }

        $path = $this->path($row);
        if (is_file($path) && ! @unlink($path) && is_file($path)) {
            return $this->schedule('cleanup', 300, ['error_code' => 'file_delete_failed']);
        }

        return $this->stop('complete') + ['file_key' => null];
    }

    private function failure(stdClass $row, Throwable $error): array
    {
        $code = $error instanceof VKApiException ? (int) $error->getErrorCode() : null;
        $reason = match ($code) {
            5, 7, 15, 27, 28 => 'vk_access_denied',
            14 => 'vk_captcha',
            6, 9, 29 => 'vk_rate_limit',
            default => $error instanceof VideoOperationFailed ? $error->reason : 'operation_failed',
        };
        if (in_array($reason, ['vk_access_denied', 'vk_captcha'], true)) {
            return $this->stop(in_array($row->phase, ['reserved', 'transferring', 'confirming'], true) ? 'review' : 'failed', $reason);
        }

        if ($row->phase === 'reserving' && $code === null) {
            return $this->stop('review', 'reservation_outcome_unknown');
        }
        if (in_array($row->phase, ['transferring', 'confirming'], true)) {
            return $this->awaitConfirmation($row, $reason);
        }
        if ($row->phase === 'cleanup') {
            return $this->schedule('cleanup', 300, ['error_code' => $reason]);
        }
        if ($reason === 'vk_rate_limit' || ($error instanceof VideoOperationFailed && $error->retryable)
            || ($row->phase === 'ready' && ! $error instanceof VideoOperationFailed)) {
            $delays = [60, 180];
            $attempt = (int) $row->attempts;
            if (isset($delays[$attempt])) {
                $phase = $row->phase === 'reserving' ? 'ready' : $row->phase;

                return $this->schedule($phase, $delays[$attempt], ['attempts' => $attempt + 1, 'error_code' => $reason]);
            }
        }

        return $this->stop($row->phase === 'reserved' || ($row->phase === 'reserving' && $reason !== 'vk_rate_limit') ? 'review' : 'failed', $reason);
    }

    private function awaitConfirmation(stdClass $row, ?string $reason = null): array
    {
        if ($row->confirm_until === null || $row->confirm_until <= now()->toDateTimeString()) {
            return $this->stop('review', 'video_confirmation_timeout');
        }

        return $this->schedule($row->phase, 60, ['error_code' => $reason]);
    }

    private function begin(stdClass $row, string $lease, string $phase, array $changes = []): void
    {
        if ($this->leased($row->id, $lease)->update($changes + ['phase' => $phase, 'updated_at' => now()]) !== 1) {
            throw new VideoOperationFailed('lease_lost');
        }
        foreach ($changes + ['phase' => $phase] as $key => $value) {
            $row->$key = $value;
        }
    }

    private function leased(int $id, string $lease): Builder
    {
        return DB::table('vk_video_uploads')->where('id', $id)->where('lease_token', $lease)->where('lease_until', '>', now());
    }

    private function path(stdClass $row): string
    {
        if (! is_string($row->file_key) || ! preg_match('/\A[0-9a-f]{32}\z/', $row->file_key)) {
            throw new VideoOperationFailed('invalid_file_key');
        }

        return config('vk-video.directory').DIRECTORY_SEPARATOR.$row->file_key;
    }

    private function schedule(string $phase, int $seconds, array $changes = []): array
    {
        return $changes + ['phase' => $phase, 'next_at' => now()->addSeconds($seconds)];
    }

    private function stop(string $phase, ?string $reason = null): array
    {
        return ['phase' => $phase, 'next_at' => null, 'error_code' => $reason, 'upload_url' => null];
    }
}
