<?php

declare(strict_types=1);

namespace Timowae\OkSdk;

use InvalidArgumentException;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use SensitiveParameter;
use stdClass;
use Timowae\OkSdk\Exception\ApiException;
use Timowae\OkSdk\Exception\HttpException;
use Timowae\OkSdk\Exception\TransportException;
use Timowae\OkSdk\Exception\UnexpectedResponseException;

final class RestClient
{
    private const ENDPOINT = 'https://api.ok.ru/fb.do';
    private const CURRENT_USER = 'users.getCurrentUser';
    private const TOUCH_SESSION = 'auth.touchSession';
    private const POST_TOPIC = 'mediatopic.post';
    private const GET_PHOTO_UPLOAD_URL = 'photosV2.getUploadUrl';
    private const UPLOAD_PHOTOS = 'photo upload';
    private const RESERVED_PARAMETERS = ['application_key', 'method', 'format', 'sig', 'access_token', 'session_key'];

    public function __construct(
        private readonly RestCredentials $credentials,
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requests,
        private readonly StreamFactoryInterface $streams,
    ) {
    }

    /** @param list<string> $fields */
    public function getCurrentUser(array $fields = []): UserProfile
    {
        $this->requireSession(self::CURRENT_USER);

        foreach ($fields as $field) {
            if (preg_match('/\A[a-zA-Z0-9_]+\z/', $field) !== 1) {
                throw new InvalidArgumentException('Invalid users.getCurrentUser field name.');
            }
        }

        [$result, $status] = $this->send(
            self::CURRENT_USER,
            $fields === [] ? [] : ['fields' => implode(',', $fields)],
            mayChangeState: false,
        );
        if (!$result instanceof stdClass) {
            throw new UnexpectedResponseException(self::CURRENT_USER, $status);
        }

        return new UserProfile(get_object_vars($result));
    }

    public function touchSession(): bool
    {
        $this->requireSession(self::TOUCH_SESSION);
        [$result, $status] = $this->send(self::TOUCH_SESSION, [], mayChangeState: true);
        if (!is_bool($result)) {
            throw new UnexpectedResponseException(self::TOUCH_SESSION, $status);
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $media Non-empty list of media blocks in the format documented by OK.
     */
    public function postUserTopic(
        #[SensitiveParameter] array $media,
        UserTopicType $type = UserTopicType::Post,
        bool $textLinkPreview = false,
        ?string $userId = null,
    ): string {
        $parameters = $this->userTarget(self::POST_TOPIC, $userId);
        if ($media === [] || !array_is_list($media)) {
            throw new InvalidArgumentException('A user topic requires a non-empty list of media blocks.');
        }

        foreach ($media as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null) || trim($block['type']) === '') {
                throw new InvalidArgumentException('Every media block must have a type.');
            }
        }

        try {
            $attachment = json_encode(['media' => $media], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new InvalidArgumentException('The media blocks could not be encoded as JSON.');
        }

        $parameters['type'] = $type->value;
        $parameters['attachment'] = $attachment;
        if ($textLinkPreview) {
            $parameters['text_link_preview'] = true;
        }

        [$result, $status] = $this->send(self::POST_TOPIC, $parameters, mayChangeState: true);
        if ((!is_string($result) && !is_int($result)) || preg_match('/\A[0-9]*[1-9][0-9]*\z/', (string) $result) !== 1) {
            throw new UnexpectedResponseException(self::POST_TOPIC, $status);
        }

        return (string) $result;
    }

    public function postUserText(
        #[SensitiveParameter] string $text,
        UserTopicType $type = UserTopicType::Post,
        bool $textLinkPreview = false,
        ?string $userId = null,
    ): string {
        if (trim($text) === '') {
            throw new InvalidArgumentException('The post text must not be empty.');
        }

        return $this->postUserTopic([['type' => 'text', 'text' => $text]], $type, $textLinkPreview, $userId);
    }

    public function getPhotoUploadUrl(int $count = 1, ?string $albumId = null, ?string $userId = null): PhotoUpload
    {
        $parameters = $this->userTarget(self::GET_PHOTO_UPLOAD_URL, $userId);
        if ($count < 1 || ($albumId !== null && trim($albumId) === '')) {
            throw new InvalidArgumentException('Photo count must be positive and an album ID, if supplied, must be non-empty.');
        }

        $parameters['count'] = $count;
        if ($albumId !== null) {
            $parameters['aid'] = $albumId;
        }

        [$result, $status] = $this->send(self::GET_PHOTO_UPLOAD_URL, $parameters, mayChangeState: true);
        $fields = $result instanceof stdClass ? get_object_vars($result) : [];
        $url = $fields['upload_url'] ?? null;
        if (!is_string($url)) {
            throw new UnexpectedResponseException(self::GET_PHOTO_UPLOAD_URL, $status, 'upload_url must be a string.');
        }

        $urlError = $this->photoUploadUrlError($url);
        if ($urlError !== null) {
            throw new UnexpectedResponseException(self::GET_PHOTO_UPLOAD_URL, $status, $urlError);
        }

        $ids = $fields['photo_ids'] ?? null;
        $receivedCount = is_array($ids) ? (string) count($ids) : 'unavailable';
        $idDetails = sprintf(
            '(type=%s, received_count=%s, requested_count=%d).',
            array_key_exists('photo_ids', $fields) ? gettype($ids) : 'missing',
            $receivedCount,
            $count,
        );
        if (!is_array($ids)) {
            throw new UnexpectedResponseException(self::GET_PHOTO_UPLOAD_URL, $status, 'photo_ids must be an array ' . $idDetails);
        }

        if (count($ids) !== $count) {
            throw new UnexpectedResponseException(self::GET_PHOTO_UPLOAD_URL, $status, 'photo_ids count mismatch ' . $idDetails);
        }

        $photoIds = [];
        foreach ($ids as $id) {
            if (!is_string($id) || $id === '') {
                throw new UnexpectedResponseException(self::GET_PHOTO_UPLOAD_URL, $status, 'photo_ids contains an invalid ID ' . $idDetails);
            }

            if (in_array($id, $photoIds, true)) {
                throw new UnexpectedResponseException(self::GET_PHOTO_UPLOAD_URL, $status, 'photo_ids contains a duplicate ID ' . $idDetails);
            }

            $photoIds[] = $id;
        }

        return new PhotoUpload($url, $photoIds, $fields);
    }

    /**
     * @param array<array-key, StreamInterface> $photos List of readable streams positioned at the start of each image.
     * @return list<non-empty-string> Upload tokens in the same order as the requested photo IDs.
     */
    public function uploadPhotos(#[SensitiveParameter] PhotoUpload $upload, #[SensitiveParameter] array $photos): array
    {
        $urlError = $this->photoUploadUrlError($upload->url);
        if ($urlError !== null) {
            throw new InvalidArgumentException($urlError);
        }

        if (!array_is_list($photos) || $photos === [] || count($photos) !== count($upload->photoIds)) {
            throw new InvalidArgumentException('Provide one photo stream for each requested photo ID.');
        }

        $boundary = bin2hex(random_bytes(24));
        $request = $this->requests->createRequest('POST', $upload->url)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'multipart/form-data; boundary=' . $boundary);
        $body = $this->createPhotoBody($photos, $boundary);
        try {
            [$result, $status] = $this->sendRequest(
                self::UPLOAD_PHOTOS,
                $request->withBody($body),
                mayChangeState: true,
                sensitive: [$upload->url],
            );
        } finally {
            $body->close();
        }

        $uploaded = $result instanceof stdClass ? ($result->photos ?? null) : null;
        if (!$uploaded instanceof stdClass) {
            throw new UnexpectedResponseException(self::UPLOAD_PHOTOS, $status);
        }

        $tokens = [];
        foreach ($upload->photoIds as $id) {
            $photo = $uploaded->{$id} ?? null;
            $token = $photo instanceof stdClass ? ($photo->token ?? null) : null;
            if (!is_string($token) || $token === '') {
                throw new UnexpectedResponseException(self::UPLOAD_PHOTOS, $status);
            }

            $tokens[] = $token;
        }

        return $tokens;
    }

    /**
     * Supply lists and JSON as strings in the format expected by the specific method.
     *
     * @param array<string, string|int|bool> $parameters
     */
    public function call(string $method, #[SensitiveParameter] array $parameters = []): mixed
    {
        return $this->send($method, $parameters, mayChangeState: true)[0];
    }

    /** @param list<StreamInterface> $photos */
    private function createPhotoBody(#[SensitiveParameter] array $photos, string $boundary): StreamInterface
    {
        $resource = fopen('php://temp', 'w+b');
        if ($resource === false) {
            throw new RuntimeException('Could not open a temporary photo upload stream.');
        }

        $body = $this->streams->createStreamFromResource($resource);
        try {
            foreach ($photos as $index => $photo) {
                $name = 'pic' . ($index + 1);
                $this->writeMultipart($body, "--{$boundary}\r\n"
                    . "Content-Disposition: form-data; name=\"{$name}\"; filename=\"{$name}\"\r\n"
                    . "Content-Type: application/octet-stream\r\n\r\n");
                while (true) {
                    $chunk = $photo->read(65536);
                    if ($chunk === '') {
                        if ($photo->eof()) {
                            break;
                        }

                        throw new RuntimeException('The photo stream stopped before EOF.');
                    }

                    $this->writeMultipart($body, $chunk);
                }
                $this->writeMultipart($body, "\r\n");
            }

            $this->writeMultipart($body, "--{$boundary}--\r\n");
            $body->rewind();

            return $body;
        } catch (RuntimeException) {
            $body->close();

            throw new RuntimeException('Could not prepare the multipart photo upload.');
        }
    }

    private function writeMultipart(#[SensitiveParameter] StreamInterface $body, #[SensitiveParameter] string $data): void
    {
        if ($body->write($data) !== strlen($data)) {
            throw new RuntimeException('Could not write the complete photo upload body.');
        }
    }

    private function photoUploadUrlError(#[SensitiveParameter] string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return 'upload_url could not be parsed.';
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        $reason = match (true) {
            $scheme !== 'https' => 'requires HTTPS',
            isset($parts['user']) || isset($parts['pass']) => 'contains user information',
            isset($parts['fragment']) => 'contains a fragment',
            ($parts['port'] ?? 443) !== 443 => 'uses a disallowed port',
            strpbrk($url, "\\ \t\r\n\0") !== false => 'contains a forbidden character',
            $host === '' => 'has no host',
            $host !== 'iuup.okcdn.ru'
                && preg_match('/\A(?:[a-z0-9-]+\.)*(?:ok\.ru|mycdn\.me|odnoklassniki\.ru)\z/i', $host) !== 1 => 'uses a disallowed host',
            default => null,
        };
        if ($reason === null) {
            return null;
        }

        return sprintf(
            'upload_url %s (scheme=%s, host=%s, port=%s).',
            $reason,
            preg_match('/\A[a-z][a-z0-9+.-]*\z/', $scheme) === 1 ? $scheme : 'unavailable',
            preg_match('/\A(?:[a-z0-9.-]+|\[[a-f0-9:.]+\])\z/', $host) === 1 ? $host : 'unavailable',
            $parts['port'] ?? 'default',
        );
    }

    /** @return array{uid?: string} */
    private function userTarget(string $operation, ?string $userId): array
    {
        if ($userId === null) {
            $this->requireSession($operation);

            return [];
        }

        if (trim($userId) === '') {
            throw new InvalidArgumentException('The target user ID must be non-empty.');
        }

        return ['uid' => $userId];
    }

    private function requireSession(string $operation): void
    {
        if (!$this->credentials->hasSession()) {
            throw new InvalidArgumentException("{$operation} requires a user session.");
        }
    }

    /**
     * @param array<string, string|int|bool> $parameters
     * @return array{mixed, int}
     */
    private function send(string $method, #[SensitiveParameter] array $parameters, bool $mayChangeState): array
    {
        if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_]*\.[a-zA-Z][a-zA-Z0-9_]*\z/', $method) !== 1) {
            throw new InvalidArgumentException('Invalid OK REST method name.');
        }

        $normalized = ['method' => $method, 'format' => 'json'];
        foreach ($parameters as $key => $value) {
            if (
                preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]*\z/', (string) $key) !== 1
                || in_array($key, self::RESERVED_PARAMETERS, true)
            ) {
                throw new InvalidArgumentException('Invalid or reserved OK REST parameter name.');
            }

            $normalized[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        $signed = $this->credentials->sign($normalized);
        $body = http_build_query($signed, '', '&', PHP_QUERY_RFC3986);
        $request = $this->requests->createRequest('POST', self::ENDPOINT)
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withBody($this->streams->createStream($body));

        return $this->sendRequest($method, $request, $mayChangeState, [...$this->credentials->sensitiveValues(), $signed['sig']]);
    }

    /**
     * @param list<string> $sensitive
     * @return array{mixed, int}
     */
    private function sendRequest(
        string $method,
        #[SensitiveParameter] RequestInterface $request,
        bool $mayChangeState,
        #[SensitiveParameter] array $sensitive,
    ): array {
        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface) {
            throw new TransportException($method, $mayChangeState);
        }

        $status = $response->getStatusCode();
        $header = $response->getHeaderLine('invocation-error');
        $headerCode = $this->positiveInt($header);
        $isSuccess = $status >= 200 && $status < 300;
        $malformed = false;

        try {
            $stream = $response->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }
            $result = json_decode($stream->getContents(), flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException | RuntimeException) {
            $result = null;
            $malformed = true;
        }

        $error = $result instanceof stdClass ? get_object_vars($result) : [];
        $code = $headerCode ?? $this->positiveInt($error['error_code'] ?? null);
        if ($code !== null) {
            $field = $this->redact($error['error_field'] ?? null, $sensitive);
            $message = $this->redact($error['error_msg'] ?? null, $sensitive);

            throw new ApiException(
                $method,
                $code,
                $status,
                is_string($field) ? $field : null,
                $this->redact($error['error_data'] ?? null, $sensitive),
                $code === 8 ? $this->waitMillis($error) : null,
                is_string($message) ? $message : null,
            );
        }

        if (!$isSuccess) {
            throw new HttpException($method, $status);
        }

        if ($malformed || $header !== '' || array_key_exists('error_code', $error)) {
            throw new UnexpectedResponseException($method, $status);
        }

        return [$result, $status];
    }

    /** @param array<array-key, mixed> $error */
    private function waitMillis(array $error): ?int
    {
        $data = $error['error_data'] ?? null;
        $nested = $data instanceof stdClass ? get_object_vars($data) : [];

        foreach ([$error['wait_millis'] ?? null, $nested['wait_millis'] ?? null] as $value) {
            if ($value === 0 || $value === '0') {
                return 0;
            }

            $parsed = $this->positiveInt($value);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    private function positiveInt(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($parsed) ? $parsed : null;
    }

    /** @param list<string> $sensitive */
    private function redact(#[SensitiveParameter] mixed $value, #[SensitiveParameter] array $sensitive): mixed
    {
        if (is_string($value)) {
            $value = preg_replace('~(?:https?://|//)[^\s<>"\']+~i', '[redacted]', $value) ?? '[redacted]';

            foreach ($sensitive as $secret) {
                $value = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '[redacted]', $value);
            }

            return $value;
        }

        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->redact($item, $sensitive), $value);
        }

        if ($value instanceof stdClass) {
            $redacted = new stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $safeKey = (string) $this->redact((string) $key, $sensitive);
                $redacted->{$safeKey} = in_array(strtolower((string) $key), [
                    'access_token', 'session_key', 'session_secret_key', 'application_secret_key', 'sig',
                ], true) ? '[redacted]' : $this->redact($item, $sensitive);
            }

            return $redacted;
        }

        return $value;
    }
}
