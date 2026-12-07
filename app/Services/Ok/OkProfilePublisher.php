<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\Enums\Deal;
use App\Enums\ScenarioType;
use App\Helpers\ScenarioVkPostTemplateResolver;
use App\Models\Offer;
use App\Models\OkAccount;
use App\Services\Vk\WallPost\VkPostContextFactory;
use App\Services\Vk\WallPost\VkPostGenerator;
use Illuminate\Http\Client\ConnectionException;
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
        private readonly VkPostContextFactory $contexts,
        private readonly ScenarioVkPostTemplateResolver $templates,
        private readonly VkPostGenerator $generator,
    ) {}

    public function publish(Offer $offer, OkAccount $account, string $key): string
    {
        // Keep receipts outside the run transaction to survive a worker exit before commit.
        $receipts = Cache::build(['driver' => 'file', 'path' => storage_path('app/ok-publication-receipts')]);
        $key = hash('sha256', $key.'|'.$offer->code.'|'.$offer->created_at?->toISOString());
        $receipt = $receipts->get($key);
        if (is_string($receipt)) {
            return $receipt;
        }

        if ($receipt !== null) {
            throw new UnconfirmedOkPublication;
        }

        $scenario = match (true) {
            $offer->deal() === Deal::RENT_OUT => ScenarioType::RENT,
            $offer->getPrice() > 0 => ScenarioType::SALE,
            default => ScenarioType::ANNOUNCEMENT,
        };
        $text = $this->generator->generate($this->contexts->getContext($offer->id), $this->templates->resolve($scenario));
        $client = $this->authorization->publishingClient($account);
        $photos = $this->uploadPhotos($client, $offer);

        if (! $receipts->add($key, true)) {
            throw new UnconfirmedOkPublication;
        }

        try {
            $id = $photos === []
                ? $client->postUserText($text)
                : $client->postUserTopic([
                    ['type' => 'text', 'text' => $text],
                    ['type' => 'photo', 'list' => array_map(static fn (string $token): array => ['id' => $token], $photos)],
                ]);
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
    private function uploadPhotos(RestClient $client, Offer $offer): array
    {
        $photos = [];
        try {
            foreach ($offer->images()->limit(self::MAX_PHOTOS)->pluck('original_url') as $url) {
                $photos[] = $this->downloadPhoto($url);
            }

            return $photos === [] ? [] : $client->uploadPhotos($client->getPhotoUploadUrl(count($photos)), $photos);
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
            $response = Http::connectTimeout(3)->timeout(7)->withOptions([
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
            throw new RuntimeException('Could not connect to the listing photo server.');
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
