<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\Services\Media\PostPhotoSelector;

use App\Enums\ScenarioType;
use App\Helpers\ScenarioVkPostTemplateResolver;
use App\Models\Offer;
use App\Models\OkAccount;
use App\Services\Vk\WallPost\VkPostContextFactory;
use App\Services\Vk\WallPost\VkPostGenerator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;
use Timowae\OkSdk\Exception\ApiException;
use Timowae\OkSdk\RestClient;

final class OkProfilePublisher
{
    private const MAX_PHOTOS = 6;

    private const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly AgentOkAuthorization $authorization,
        private readonly OkGroupPhotoUploader $groupPhotos,
        private readonly VkPostContextFactory $contexts,
        private readonly ScenarioVkPostTemplateResolver $templates,
        private readonly VkPostGenerator $generator,
    ) {}

    public function publish(Offer $offer, OkAccount $account, string $key, ScenarioType $scenario): string
    {
        $confirmed = $this->receipt($offer, $key);
        if ($confirmed !== null) {
            return $confirmed;
        }
        $text = $this->generator->generate($this->contexts->getContext($offer->id), $this->templates->resolve($scenario));
        $client = $this->authorization->publishingClient($account);
        $photos = $this->uploadPhotos($client, $offer);
        return $this->once($offer, $key, fn () => $photos === []
            ? $client->postUserText($text)
            : $client->postUserTopic([
                ['type' => 'text', 'text' => $text],
                ['type' => 'photo', 'list' => array_map(static fn ($token) => ['id' => $token], $photos)],
            ]));
    }

    public function moment(Offer $offer, OkAccount $account, string $key, string $postId): string
    {
        $client = $this->authorization->publishingClient($account);
        $profileId = $account->profile_id ?: $client->getCurrentUser()->uid();
        $url = "https://ok.ru/profile/{$profileId}/status/{$postId}";
        $context = app(\App\Services\Vk\Stories\VkStoriesContextFactory::class)->forOffer($offer, $postId);
        $template = $offer->deal() === \App\Enums\Deal::RENT_OUT
            ? new \App\Services\Vk\Stories\Templates\RentStoriesTemplate
            : new \App\Services\Vk\Stories\Templates\SaleStoriesTemplate;
        $source = $this->downloadPhoto($context->image);
        $temporary = tmpfile();
        if ($temporary === false) {
            $source->close();
            throw new RuntimeException('Cannot prepare a moment image.');
        }
        try {
            $writer = \GuzzleHttp\Psr7\Utils::streamFor($temporary);
            \GuzzleHttp\Psr7\Utils::copyToStream($source, $writer);
            fflush($temporary);
            $context->image = stream_get_meta_data($temporary)['uri'];
            $image = app(\App\Services\Vk\Stories\VkStoriesGenerator::class)->generate($context, $template, 'ok-stories');
        } finally {
            $source->close();
            if (is_resource($temporary)) {
                fclose($temporary);
            }
        }
        try {
            $upload = $client->getMomentUploadUrl();
            $stream = \GuzzleHttp\Psr7\Utils::streamFor(\GuzzleHttp\Psr7\Utils::tryFopen($image, 'rb'));
            try {
                [$token] = $client->uploadPhotos($upload, [$stream]);
            } finally {
                $stream->close();
            }
            return $this->once($offer, $key, fn () => $client->commitPhotoMoment($upload->photoIds[0], $token, $url));
        } finally {
            unlink($image);
        }
    }

    public function publishGroupAction(Offer $offer, OkAccount $account, string $key, string $group, string $operation, ?string $externalId): string
    {
        $client = $this->authorization->publishingClient($account);
        if ($operation === 'reshare') {
            return $this->once($offer, $key, fn () => $client->reshareUserTopicToGroup($group, $externalId));
        }
        if ($operation === 'close') {
            return $this->once($offer, $key, function () use ($client, $externalId) {
                $client->closeProduct($externalId);
                return $externalId;
            });
        }
        $media = [
            ['type' => 'text', 'text' => $offer->getAddressFromLocation()],
            ['type' => 'text', 'text' => $this->generator->generate($this->contexts->getContext($offer->id), $this->templates->resolve($offer->deal() === \App\Enums\Deal::RENT_OUT ? ScenarioType::RENT : ScenarioType::SALE))],
        ];
        $photos = $this->uploadPhotos($client, $offer, $group);
        if ($photos !== []) {
            $media[] = ['type' => 'photo', 'list' => array_map(static fn ($token) => ['id' => $token], $photos)];
        }
        $media[] = ['type' => 'product', 'price' => $offer->getPrice(), 'lifetime' => 30];
        return $this->once($offer, $key, fn () => $externalId === null
            ? $client->addGroupProduct($group, $media)
            : $client->editProduct($externalId, $media));
    }

    private function receipts(): \Illuminate\Cache\Repository
    {
        return Cache::build(['driver' => 'file', 'path' => storage_path('app/ok-publication-receipts')]);
    }

    private function receiptKey(Offer $offer, string $key): string
    {
        return hash('sha256', $key.'|'.$offer->code.'|'.$offer->created_at?->toISOString());
    }

    public function receipt(Offer $offer, string $key): ?string
    {
        // Keep receipts outside the run transaction to survive a worker exit before commit.
        $receipts = $this->receipts();
        $key = $this->receiptKey($offer, $key);
        $receipt = $receipts->get($key);
        if (is_string($receipt)) {
            return $receipt;
        }

        if ($receipt !== null) {
            throw new UnconfirmedOkPublication;
        }

        return null;
    }

    private function once(Offer $offer, string $key, callable $send): string
    {
        $confirmed = $this->receipt($offer, $key);
        if ($confirmed !== null) {
            return $confirmed;
        }
        $receipts = $this->receipts();
        $key = $this->receiptKey($offer, $key);
        if (! $receipts->add($key, true)) {
            throw new UnconfirmedOkPublication;
        }

        try {
            $id = $send();
        } catch (ApiException $error) {
            $receipts->forget($key);

            throw $error;
        } catch (Throwable $error) {
            throw new UnconfirmedOkPublication(previous: $error);
        }

        if (! $receipts->forever($key, $id)) {
            throw new UnconfirmedOkPublication;
        }

        return $id;
    }

    /** @return list<string> */
    private function uploadPhotos(RestClient $client, Offer $offer, ?string $group = null): array
    {
        $photos = [];
        try {
            if ($group === null) {
                $images = $offer->images()->orderBy('id')->get();
                $selector = app(PostPhotoSelector::class);
                $rejected = [];
                do {
                    $retry = false;
                    $selected = $selector->select(
                        $images->reject(fn ($image) => isset($rejected[$image->original_url])),
                        self::MAX_PHOTOS,
                    );
                    foreach ($selected as $image) {
                        $url = $image->original_url;
                        try {
                            $photos[$url] ??= $this->downloadPhoto($url);
                        } catch (RuntimeException) {
                            $rejected[$url] = true;
                            $retry = true;
                        }
                    }
                } while ($retry);

                if ($selected === [] && $images->isNotEmpty()) {
                    throw new RuntimeException('Не удалось скачать фотографии объекта для поста.');
                }

                return $selected === [] ? [] : $client->uploadPhotos(
                    $client->getPhotoUploadUrl(count($selected)),
                    array_map(fn ($image) => $photos[$image->original_url], $selected),
                );
            }

            foreach ($offer->images()->limit(self::MAX_PHOTOS)->pluck('original_url') as $url) {
                $photos[] = $this->downloadPhoto($url);
            }

            if ($photos === []) {
                return [];
            }

            return $this->groupPhotos->upload($client, $group, $photos);
        } finally {
            foreach ($photos as $photo) {
                $photo->close();
            }
        }
    }

    private function downloadPhoto(string $url): StreamInterface
    {
        $parts = parse_url($url);
        if ($parts === false
            || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['pass'])
            || ($parts['port'] ?? 443) !== 443
            || preg_match('/\A(?:[a-z0-9-]+\.)*brokerplus\.ru\z/i', $parts['host'] ?? '') !== 1
            || strpbrk($url, "\\ \t\r\n\0") !== false) {
            throw new RuntimeException('Invalid listing photo URL.');
        }

        try {
            $response = Http::connectTimeout(5)->timeout(10)
                ->retry(
                    [300, 900],
                    when: static fn (?Throwable $error): bool => $error instanceof ConnectionException
                        || ($error instanceof RequestException && in_array($error->response->status(), [408, 502, 503, 504], true)),
                    throw: false,
                )->withOptions([
                    'allow_redirects' => false,
                    'on_headers' => static function (ResponseInterface $response): void {
                        if ((int) $response->getHeaderLine('Content-Length') > self::MAX_PHOTO_BYTES) {
                            throw new RuntimeException('Listing photo is too large.');
                        }
                    },
                    'progress' => static function (float $total, float $downloaded): void {
                        if (max($total, $downloaded) > self::MAX_PHOTO_BYTES) {
                            throw new RuntimeException('Listing photo is too large.');
                        }
                    },
                ])->get($url);
        } catch (ConnectionException) {
            throw new RuntimeException('Не удалось подключиться к серверу фотографий после трёх попыток.');
        }
        $body = $response->toPsrResponse()->getBody();
        if (! $response->successful() || ! str_starts_with($response->header('Content-Type'), 'image/')
            || $body->getSize() === 0 || $body->getSize() > self::MAX_PHOTO_BYTES) {
            $body->close();

            throw new RuntimeException('Invalid listing photo response.');
        }

        return $body;
    }
}
