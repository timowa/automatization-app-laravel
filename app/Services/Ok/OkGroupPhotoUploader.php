<?php

declare(strict_types=1);

namespace App\Services\Ok;

use Illuminate\Support\Facades\Http;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use Timowae\OkSdk\PhotoUpload;
use Timowae\OkSdk\RestClient;

final class OkGroupPhotoUploader
{
    /**
     * @param  non-empty-list<StreamInterface>  $photos
     * @return list<string>
     */
    public function upload(RestClient $client, string $group, array $photos): array
    {
        $upload = $this->prepare($client, $group, count($photos));

        // SDK 1.0 accepts the profile CDN but omits the dedicated group CDN.
        if (strtolower((string) parse_url($upload->url, PHP_URL_HOST)) !== 'iugp.okcdn.ru') {
            return $client->uploadPhotos($upload, $photos);
        }

        return $this->uploadToGroupCdn($upload, $photos);
    }

    private function prepare(RestClient $client, string $group, int $count): PhotoUpload
    {
        // SDK 1.0 exposes gid only through call().
        $response = $client->call('photosV2.getUploadUrl', ['gid' => $group, 'count' => $count]);
        $url = $response->upload_url ?? null;
        $ids = $response->photo_ids ?? null;
        if (! is_string($url) || ! is_array($ids) || ! array_is_list($ids) || count($ids) !== $count
            || array_any($ids, static fn (mixed $id): bool => ! is_string($id) || $id === '')
            || count(array_unique($ids)) !== $count) {
            throw new RuntimeException('Некорректный ответ ОК при подготовке фотографий товара.');
        }

        return new PhotoUpload($url, $ids, (array) $response);
    }

    /**
     * @param  non-empty-list<StreamInterface>  $photos
     * @return list<string>
     */
    private function uploadToGroupCdn(#[SensitiveParameter] PhotoUpload $upload, array $photos): array
    {
        if (! preg_match('~\Ahttps://iugp\.okcdn\.ru(?::443)?/[^\x00-\x20\x7f#\\\\]*\z~i', $upload->url)) {
            throw new RuntimeException('Некорректный адрес загрузки фотографий товара ОК.');
        }

        $request = Http::withoutRedirecting()->connectTimeout(5)->timeout(20)->acceptJson();
        foreach ($photos as $index => $photo) {
            $name = 'pic'.($index + 1);
            $request->attach($name, $photo, $name, ['Content-Type' => 'application/octet-stream']);
        }

        try {
            $response = $request->post($upload->url);
        } catch (Throwable) {
            // The signed upload URL must not appear in an exception or log.
            throw new RuntimeException('Не удалось передать фотографии товара в ОК.');
        }

        $uploaded = $response->successful() ? $response->json('photos') : null;
        $tokens = [];
        foreach ($upload->photoIds as $id) {
            $token = $uploaded[$id]['token'] ?? null;
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('ОК не подтвердили загрузку всех фотографий товара.');
            }
            $tokens[] = $token;
        }

        return $tokens;
    }
}
