<?php

declare(strict_types=1);

namespace App\Services\Vk;

use App\Logging\SensitiveDataRedactor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use VK\Client\VKApiError;
use VK\Exceptions\Api\ExceptionMapper;

final class VkMultipartImageUpload
{
    public function inspect(string $path): array
    {
        $size = is_readable($path) ? @getimagesize($path) : false;
        $bytes = $size ? @filesize($path) : false;
        $checksum = $bytes ? @hash_file('sha256', $path) : false;

        if (! $size || $size[0] < 1 || $size[1] < 1 || ! $checksum) {
            throw new VkImageUploadFailure('Файл изображения недоступен или повреждён', false);
        }

        return [
            'width' => $size[0],
            'height' => $size[1],
            'mime' => $size['mime'],
            'extension' => image_type_to_extension($size[2], false),
            'bytes' => $bytes,
            'sha256' => $checksum,
        ];
    }

    public function send(mixed $url, string $path, array $metadata): array
    {
        $address = is_string($url) ? parse_url($url) : false;
        if (! $address || ($address['scheme'] ?? null) !== 'https'
            || empty($address['host']) || isset($address['user']) || isset($address['pass'])) {
            throw new VkImageUploadFailure('ВКонтакте вернул некорректный адрес загрузки');
        }

        $redactor = new SensitiveDataRedactor;
        $diagnostics = [
            'host' => $address['host'],
            'path' => $redactor->redactString(substr($address['path'] ?? '/', 0, 200)),
        ];
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new VkImageUploadFailure('Не удалось открыть изображение', false);
        }

        try {
            if (! app()->runningUnitTests()) {
                app(VkRequestPacer::class)->wait();
            }
            $response = Http::withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(8)
                ->attach('photo', $stream, 'photo.'.$metadata['extension'], ['Content-Type' => $metadata['mime']])
                ->post($url);
        } catch (ConnectionException) {
            throw new VkImageUploadFailure('Обрыв связи при отправке изображения', diagnostics: $diagnostics);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $status = $response->status();
        $redirect = $status >= 300 && $status < 400;
        $diagnostics += ['http_status' => $status, 'redirect' => $redirect];

        if (! $response->successful()) {
            throw new VkImageUploadFailure(
                'Сервер загрузки отклонил изображение',
                $redirect || $status === 405 || $status === 408 || $status === 429 || $status >= 500,
                $diagnostics,
            );
        }

        $data = $response->json();
        if (is_array($data['error'] ?? null) && is_numeric($data['error']['error_code'] ?? null)) {
            throw ExceptionMapper::parse(new VKApiError([
                'error_code' => (int) $data['error']['error_code'],
                'error_msg' => 'Ошибка ВКонтакте при загрузке изображения',
            ]));
        }

        $payload = $data['response'] ?? $data;
        if (! is_array($payload)) {
            throw new VkImageUploadFailure('Некорректный ответ сервера загрузки', diagnostics: $diagnostics);
        }

        return [$payload, $diagnostics];
    }
}
