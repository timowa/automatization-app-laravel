<?php

declare(strict_types=1);

namespace App\Services\Posting\Recovery;

use App\Actions\ReceiveOfferWebhookAction;
use App\Enums\OfferStatus;
use App\Models\Offer;
use App\Models\PublicationTask;
use App\Models\VkWallPost;
use App\Services\OfferSnapshots;
use DomainException;
use Illuminate\Support\Facades\DB;

final class RecoveryMedia
{
    /** Материалы привязаны к конкретному снимку. Повторно проверяем их и при выполнении задания. */
    public static function inspect(Offer $offer, array $plan, bool $lock = false): array
    {
        if ($offer->id !== $plan['offer'] || $offer->agent_id !== $plan['agent']
            || $offer->status() !== OfferStatus::ACTIVE || $offer->is_draft || blank($offer->code)) {
            throw new DomainException('Исходный объект или его агент изменились.');
        }
        $history = DB::table('offers')->where('code', $offer->code)->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get([
                'id', 'offer_id', 'agent_id', 'code', 'status', 'deal', 'price', 'stage', 'is_draft', 'posting_pending', 'skip_reason',
            ])->keyBy('id');
        $source = $history->get($plan['source']);
        $original = $history->get($offer->id);
        if (! $source || ! $original || $history->last()->id !== $plan['latest'] || $history->contains('posting_pending', true)
            || $source->is_draft || ($source->id !== $offer->id && $source->skip_reason !== ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE)
            || OfferSnapshots::accepted()->where('snapshot.code', $offer->code)->max('snapshot.id') !== $offer->id) {
            throw new DomainException('Появились новые данные или изменился источник фотографий.');
        }
        foreach ($history as $row) {
            if ($row->id <= $offer->id) {
                continue;
            }
            foreach (['offer_id', 'agent_id', 'status', 'deal', 'price', 'stage'] as $field) {
                if ($row->$field !== $original->$field) {
                    throw new DomainException('Условия объявления в копиях различаются.');
                }
            }
        }
        $images = DB::table('offer_images')->whereIn('offer_id', [$offer->id, $source->id])
            ->orderBy('sort_order')->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['id', 'offer_id', 'original_url', 'sort_order']);
        $urls = $images->pluck('original_url')->all();
        if (count($urls) !== $plan['count'] || $images->where('offer_id', $source->id)->count() !== count($urls)
            || count(array_unique($urls)) !== count($urls)) {
            throw new DomainException('Состав фотографий не совпадает со сверкой.');
        }
        foreach ($urls as $url) {
            if (! is_string($url) || ! preg_match('~\Ahttps://(?:[a-z0-9-]+\.)*brokerplus\.ru(?::443)?/[^\s\\\\]+\z~iD', $url)) {
                throw new DomainException('Не удалось подтвердить адрес фотографии.');
            }
        }

        $digest = hash('sha256', serialize([$history->all(), $images->all(), $offer->getRawOriginal()]));

        return compact('urls', 'digest');
    }

    public static function verified(Offer $offer, PublicationTask $task, ?VkWallPost $post = null): array
    {
        $review = $task->result['recovery'];
        $plan = RemainingPublications::plans($task->publication_id)[$task->publication_id];
        $media = self::inspect($offer, $plan);
        if (! in_array($task->id, $plan['targets'], true) || $review['media'] !== $media['digest']
            || $review['source'] !== $plan['source']) {
            throw new DomainException('Материалы изменились после предпросмотра.');
        }

        if ($plan['channel'] === 'vk') {
            if (! $post || $post->offer_id !== $offer->id || $post->task_id !== $task->dependent_task_id
                || (int) $task->parentTask?->external_id !== $post->id
                || $post->getFullId() !== $review['wall'] || (int) $post->owner_id !== (int) $offer->agent?->vkUser?->vk_user_id) {
                throw new DomainException('Пост ВК или владелец страницы изменились.');
            }
        } elseif (! hash_equals($review['profile_hash'], self::profileHash($offer))) {
            throw new DomainException('Профиль ОК изменился после сверки.');
        }

        return $media['urls'];
    }

    public static function productExists(Offer $offer, PublicationTask $task, int $group): bool
    {
        $expected = $task->result['recovery']['groups'][$group] ?? null;
        $rows = DB::table('vk_products')->where('group_id', $group)
            ->whereIn('offer_id', DB::table('offers')->where('code', $offer->code)->select('id'))->get();
        $product = $rows->first();
        if (! $product && $expected === 'missing') {
            return false;
        }
        $receipt = $expected === 'missing' ? ($task->result['vk_creation']['product_'.$group] ?? null) : $expected;
        if ($rows->count() !== 1 || $product->task_id !== $task->id || $product->offer_id !== $offer->id
            || $product->agent_id !== $offer->agent_id
            || $product->is_archived || ! $receipt || (int) $product->product_id !== (int) $receipt) {
            throw new DomainException('Данные товара изменились. Сверьте группу заново.');
        }

        return true;
    }

    public static function profileHash(Offer $offer): string
    {
        return hash_hmac('sha256', (string) $offer->agent?->okAccount?->profile_id, (string) config('app.key'));
    }
}
