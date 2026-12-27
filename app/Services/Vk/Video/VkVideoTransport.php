<?php

declare(strict_types=1);

namespace App\Services\Vk\Video;

use App\Services\Vk\VkRequestPacer;
use CURLFile;
use CurlHandle;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use VK\Client\VKApiClient;

class VkVideoTransport
{
    private const DELIVERY_HOST = 's3.ru1.storage.beget.cloud';

    private const MAX_REDIRECTS = 3;

    public function download(string $url, string $part, int $limit): int
    {
        [$curl, $ip] = $this->request($url, config('vk-video.source_hosts', []), false);
        $file = @fopen($part, 'xb');
        if ($file === false) {
            throw new VideoOperationFailed('storage_write_failed', true);
        }
        @chmod($part, 0600);
        $deadline = microtime(true) + 90;
        try {
            for ($redirects = 0; ; $redirects++) {
                $remaining = (int) (($deadline - microtime(true)) * 1000);
                if ($remaining <= 0) {
                    throw new VideoOperationFailed('source_unavailable', true);
                }
                curl_setopt($curl, CURLOPT_TIMEOUT_MS, $remaining);
                [$bytes, $location] = $this->readSource($curl, $ip, $file, $limit);
                if ($location === null) {
                    break;
                }
                if ($redirects >= self::MAX_REDIRECTS || preg_match('/[\x00-\x20\x7f\\\\]/', $location)) {
                    throw new VideoOperationFailed('redirect_forbidden');
                }
                try {
                    $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
                } catch (\InvalidArgumentException) {
                    throw new VideoOperationFailed('redirect_forbidden');
                }
                [$curl, $ip] = $this->request($url, [...config('vk-video.source_hosts', []), self::DELIVERY_HOST], false);
            }
        } finally {
            fclose($file);
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($part);
        if ($bytes === 0 || ! in_array($mime, ['video/mp4', 'video/quicktime', 'video/webm'], true)) {
            throw new VideoOperationFailed('unsupported_video_content');
        }

        return $bytes;
    }

    /** @param resource $file
     *  @return array{int, ?string}
     */
    protected function readSource(CurlHandle $curl, string $ip, $file, int $limit): array
    {
        $bytes = 0;
        $locations = [];
        $tooLarge = false;
        curl_setopt_array($curl, [
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$locations): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $locations = [];
                } elseif (stripos($line, 'Location:') === 0) {
                    $locations[] = trim(substr($line, 9), " \t\r\n");
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use ($file, $limit, &$bytes, &$tooLarge): int {
                if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                    return 0;
                }
                if ($bytes + strlen($chunk) > $limit) {
                    $tooLarge = true;

                    return 0;
                }
                $written = fwrite($file, $chunk);
                $bytes += $written ?: 0;

                return $written ?: 0;
            },
        ]);
        $result = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status !== 0) {
            $this->checkPeer($curl, $ip);
        }
        if (in_array($status, [301, 302, 303, 307, 308], true)) {
            if (count($locations) !== 1 || $locations[0] === '') {
                throw new VideoOperationFailed('redirect_forbidden');
            }

            return [0, $locations[0]];
        }
        $length = curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        if ($tooLarge || ($status === 200 && $length > $limit)) {
            throw new VideoOperationFailed('video_too_large');
        }
        if ($result === false || $status !== 200 || ($length >= 0 && $length !== $bytes)) {
            throw new VideoOperationFailed('source_unavailable', $status === 0 || $status === 200 || $status === 429 || $status >= 500);
        }

        return [$bytes, null];
    }

    public function checkAccess(string $token, int $owner): void
    {
        $access = $this->sdk()->getRequest()->post('execute', $token, [
            'code' => 'return {"users": API.users.get({}), "permissions": API.account.getAppPermissions({})};',
        ]);
        if ((int) ($access['users'][0]['id'] ?? 0) !== $owner) {
            throw new VideoOperationFailed('vk_owner_unconfirmed');
        }
        if (((int) ($access['permissions'] ?? 0) & 16) === 0) {
            throw new VideoOperationFailed('video_permission_missing');
        }
    }

    public function reserve(string $token, int $workId): array
    {
        return $this->sdk()->video()->save($token, [
            'name' => 'Объект · видео '.$workId,
            'wallpost' => 0,
            'privacy_view' => ['only_me'],
            'privacy_comment' => ['only_me'],
            'no_comments' => 1,
        ]);
    }

    public function checkUploadAddress(string $url): void
    {
        $this->allowedHost($url, config('vk-video.upload_domains', []), true);
    }

    public function transfer(string $url, string $path): array
    {
        [$curl, $ip] = $this->request($url, config('vk-video.upload_domains', []), true);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $extension = match ($mime) {
            'video/webm' => 'webm',
            'video/quicktime' => 'mov',
            default => 'mp4',
        };
        $response = '';
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['video_file' => new CURLFile($path, $mime ?: 'application/octet-stream', 'video.'.$extension)],
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $curl, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > 65536) {
                    return 0;
                }
                $response .= $chunk;

                return strlen($chunk);
            },
        ]);
        $result = curl_exec($curl);
        if ($result === false && in_array(curl_errno($curl), [CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT], true)
            && curl_getinfo($curl, CURLINFO_REQUEST_SIZE) === 0) {
            throw new VideoOperationFailed('transfer_not_started', true);
        }
        if ($result === false || (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new VideoOperationFailed('transfer_response_missing');
        }
        $this->checkPeer($curl, $ip);
        $decoded = json_decode($response, true);
        $receipt = $decoded['response'] ?? $decoded;
        if (! is_array($receipt) || isset($decoded['error'])) {
            throw new VideoOperationFailed('transfer_response_invalid');
        }

        return $receipt;
    }

    public function lookup(string $token, int $owner, int $video): ?array
    {
        $result = $this->sdk()->video()->get($token, ['videos' => "{$owner}_{$video}"]);

        return $result['items'][0] ?? null;
    }

    public function attachToPost(string $token, int $owner, int $postId, int $video): void
    {
        $sdk = $this->sdk();
        $result = $sdk->wall()->getById($token, ['posts' => ["{$owner}_{$postId}"]]);
        $post = ($result['items'] ?? $result)[0] ?? null;
        if ((int) ($post['owner_id'] ?? 0) !== $owner || (int) ($post['id'] ?? 0) !== $postId) {
            throw new VideoOperationFailed('post_not_found', true);
        }

        $target = "video{$owner}_{$video}";
        $attachments = [];
        $lastPhoto = null;
        foreach ($post['attachments'] ?? [] as $attachment) {
            $type = $attachment['type'] ?? '';
            $media = $attachment[$type] ?? [];
            if ($type === 'link' && ! empty($media['url'])) {
                $attachments[] = $media['url'];
                continue;
            }
            if (! preg_match('/\A[a-z_]+\z/', $type) || ! isset($media['owner_id'], $media['id'])) {
                throw new VideoOperationFailed('post_attachment_unsupported');
            }
            $reference = sprintf('%s%d_%d', $type, $media['owner_id'], $media['id']);
            if ($reference === $target) {
                $this->makeVideoVisible($sdk, $token, $owner, $video);
                return;
            }
            if ($type === 'photo') {
                $lastPhoto = count($attachments);
            }
            $attachments[] = empty($media['access_key']) ? $reference : $reference.'_'.$media['access_key'];
        }
        if ($lastPhoto === null && count($attachments) >= 10) {
            throw new VideoOperationFailed('post_media_limit');
        }

        if ($lastPhoto === null) {
            $attachments[] = $target;
        } else {
            $attachments[$lastPhoto] = $target;
        }
        $result = $sdk->wall()->edit($token, [
            'owner_id' => $owner,
            'post_id' => $postId,
            'message' => $post['text'] ?? '',
            'attachments' => $attachments,
        ]);
        if ((int) ($result['post_id'] ?? 0) !== $postId) {
            throw new VideoOperationFailed('post_edit_unconfirmed', true);
        }

        $this->makeVideoVisible($sdk, $token, $owner, $video);
    }

    private function makeVideoVisible(VKApiClient $sdk, string $token, int $owner, int $video): void
    {
        $result = $sdk->video()->edit($token, ['owner_id' => $owner, 'video_id' => $video, 'privacy_view' => ['all']]);
        if ($result !== 1) {
            throw new VideoOperationFailed('video_visibility_unconfirmed', true);
        }
    }

    private function sdk(): VKApiClient
    {
        $sdk = new VKApiClient(config('vk.version', '5.199'));
        $stack = $this->handler();
        $stack->push(Middleware::mapRequest(static function (RequestInterface $request): RequestInterface {
            $uri = $request->getUri();

            return $request->withUri($uri->withQuery(''))
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withHeader('Content-Length', (string) strlen($uri->getQuery()))
                ->withBody(Utils::streamFor($uri->getQuery()));
        }));
        $stack->push(Middleware::mapRequest(new VkRequestPacer));
        $client = new Client([
            'timeout' => 25,
            'connect_timeout' => 5,
            'allow_redirects' => false,
            'proxy' => '',
            'handler' => $stack,
        ]);

        (new \ReflectionProperty($sdk->getRequest(), 'client'))->setValue($sdk->getRequest(), $client);

        return $sdk;
    }

    protected function handler(): HandlerStack
    {
        return HandlerStack::create();
    }

    /** @return array{CurlHandle, string} */
    private function request(string $url, array $allowed, bool $allowSubdomains): array
    {
        $host = $this->allowedHost($url, $allowed, $allowSubdomains);
        // Pin a validated IPv4 address. IPv6-only hosts and private answers fail closed.
        $records = $this->resolve($host);
        $ipv4 = [];
        foreach ($records ?: [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if ($address === null) {
                continue;
            }
            if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || str_starts_with(strtolower($address), '::ffff:')) {
                throw new VideoOperationFailed('address_forbidden');
            }
            if (isset($record['ip'])) {
                $ipv4[] = $address;
            }
        }
        $ip = $ipv4[0] ?? throw new VideoOperationFailed('dns_unavailable', true);
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 7,
            CURLOPT_TIMEOUT => 90,
            CURLOPT_PROXY => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => ["{$host}:443:{$ip}"],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        return [$curl, $ip];
    }

    private function allowedHost(string $url, array $allowed, bool $allowSubdomains): string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || ($parts['port'] ?? 443) !== 443
            || strpbrk($url, "\\ \r\n\t\0") !== false || ! preg_match('/\A[a-z0-9.-]+\z/', $host)) {
            throw new VideoOperationFailed('address_forbidden');
        }

        $trusted = false;
        foreach ($allowed as $domain) {
            $domain = strtolower(trim($domain));
            if ($domain !== '' && ($host === $domain || ($allowSubdomains && str_ends_with($host, '.'.$domain)))) {
                $trusted = true;
                break;
            }
        }
        if (! $trusted) {
            throw new VideoOperationFailed('host_forbidden');
        }

        return $host;
    }

    protected function resolve(string $host): array
    {
        return @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
    }

    private function checkPeer(CurlHandle $curl, string $expected): void
    {
        if (curl_getinfo($curl, CURLINFO_PRIMARY_IP) !== $expected) {
            throw new VideoOperationFailed('peer_mismatch');
        }
    }
}
