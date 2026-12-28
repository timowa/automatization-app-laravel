<?php

declare(strict_types=1);

namespace App\Actions;

use App\DTO\OfferData;
use App\Enums\OfferStatus;
use App\Events\OfferCreatedEvent;
use App\Exceptions\OfferParserException;
use App\Helpers\OfferParser;
use App\Models\Offer;
use App\Models\OfferImage;
use App\Services\OfferSnapshots;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReceiveOfferWebhookAction
{
    public const SKIP_REASON_DUPLICATE = 'Дубликат существующего оффера';

    public function __construct(
        public OfferParser $offerParser,
    ) {}

    public function execute(array $data): void
    {
        $dataOffers = $data['offers'];
        Log::channel('job')->info('APP: new Offer Request', ['count' => count($dataOffers)]);

        foreach ($dataOffers as $v) {
            try {
                $offerData = $this->offerParser->parse($v);
            } catch (OfferParserException $e) {
                Log::channel('job')->warning('APP: Ошибка обработки объекта', ['code' => $v['code'] ?? null]);
                Log::channel('posting')->error('Ошибка обработки объекта', [
                    'code' => $v['code'] ?? null,
                    'error_type' => $e::class,
                ]);
                $this->persistSkippedOffer($this->offerParser->buildSkippedOfferData($v, $e->getMessage()));
                continue;
            } catch (\Throwable $th) {
                Log::channel('job')->warning('APP: Ошибка обработки объекта', ['code' => $v['code'] ?? null]);
                Log::channel('posting')->error('Ошибка обработки объекта', [
                    'code' => $v['code'] ?? null,
                    'error_type' => $th::class,
                ]);
                $this->persistSkippedOffer(
                    $this->offerParser->buildSkippedOfferData($v, 'Ошибка обработки оффера')
                );
                continue;
            }

            // Блокировка охватывает и первую запись, когда строки объекта в БД ещё нет.
            $offer = Cache::lock('offer:receive:'.hash('sha256', $offerData->code), 30)
                ->block(5, fn (): Offer => $this->receiveSnapshot($offerData, $v));

            if (! $offer->posting_pending) {
                continue;
            }

            Log::channel('job')->info('APP: Offer created', ['code' => $offerData->code, 'id' => $offer->id]);

            try {
                event(new OfferCreatedEvent($offer->posting_previous_offer_id, $offer->id));
            } catch (\Throwable $e) {
                Log::channel('job')->warning('APP: Обработка оффера отложена', ['offer_id' => $offer->id]);
                Log::channel('posting')->error('Не удалось поставить обработку оффера в очередь', [
                    'offer_id' => $offer->id,
                    'error_type' => $e::class,
                ]);
            }
        }
    }

    private function receiveSnapshot(OfferData $data, array $payload): Offer
    {
        $history = OfferSnapshots::accepted()->where('code', $data->code)->where('is_draft', false);
        $previousId = (clone $history)->latest('id')->value('id');

        // За время валидации мог прийти другой запрос с тем же кодом.
        if ($data->price === null && ($previousId !== null || $data->status !== OfferStatus::ACTIVE)) {
            return $this->persistSkippedOffer(
                $this->offerParser->buildSkippedOfferData($payload, 'Цена не указана для обновления объекта')
            );
        }

        if ($previousId === null && $data->status === OfferStatus::ACTIVE
            && $data->imageUrls === [] && $data->videoUrls === []) {
            $draft = $this->persistOffer($data, draft: true);
            Log::channel('job')->info('APP: Черновик ожидает фото или видео', ['offer_id' => $draft->id]);

            return $draft;
        }

        if ($previousId !== null && $history->where('price', $data->price)
            ->where('stage', $data->stage)->where('status', $data->status?->value)
            ->where('agent_id', $data->agentId)->exists()) {
            return $this->persistSkippedOffer($data, $payload);
        }

        return $this->persistOffer($data, true, $previousId);
    }

    private function persistSkippedOffer(OfferData $offerData, ?array $duplicatePayload = null): Offer
    {
        $offer = $this->persistOffer($offerData, duplicatePayload: $duplicatePayload);
        Log::channel('job')->info('APP: Offer saved without tasks', [
            'code' => $offerData->code,
            'id' => $offer->id,
        ]);

        return $offer;
    }

    private function persistOffer(
        OfferData $offerData,
        bool $postingPending = false,
        ?int $previousId = null,
        bool $draft = false,
        ?array $duplicatePayload = null,
    ): Offer {
        return DB::transaction(function () use ($offerData, $postingPending, $previousId, $draft, $duplicatePayload): Offer {
            $offer = new Offer($offerData->getArray());
            if ($offerData->price === null && ($draft || $postingPending)) {
                $offer->price = 0;
            }
            if ($duplicatePayload !== null) {
                $offer->skip_reason = self::SKIP_REASON_DUPLICATE;
                $offer->payload = $duplicatePayload;
            }
            $offer->is_draft = $draft;
            $offer->posting_pending = $postingPending;
            $offer->posting_previous_offer_id = $previousId;
            $offer->save();

            if ($postingPending && $offerData->videoSources !== []) {
                $offer->payload = array_merge($offer->payload ?? [], ['video_sources' => $offerData->videoSources]);
                $offer->save();
            }

            $ownerId = $offer->agent_id !== null ? $offer->agent?->vkUser?->vk_user_id : null;
            $existingMediaIds = $offerData->imageUrls !== [] && $ownerId > 0
                ? OfferImage::whereIn('original_url', $offerData->imageUrls)
                    ->whereRelation('offer', function ($q) use ($offer): void {
                        $q->where('code', $offer->code)
                            ->where('agent_id', $offer->agent_id);
                    })
                    ->where('vk_owner_id', $ownerId)
                    ->where('media_id', '>', 0)
                    ->get()
                    ->keyBy('original_url')
                : collect();

            $photos = $offerData->photos;
            if ($photos === []) {
                foreach ($offerData->imageUrls as $index => $url) {
                    $photos[] = ['url' => $url, 'type' => null, 'sort_order' => $index];
                }
            }

            foreach ($photos as $photo) {
                $url = $photo['url'];
                $existing = $existingMediaIds->get($url);
                OfferImage::create([
                    'offer_id' => $offer->id,
                    'original_url' => $url,
                    'media_id' => $existing?->media_id,
                    'vk_owner_id' => $existing?->vk_owner_id,
                    'type' => $photo['type'],
                    'sort_order' => $photo['sort_order'],
                ]);
            }

            return $offer;
        });
    }
}
