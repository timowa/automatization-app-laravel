<?php

declare(strict_types=1);

namespace App\Services\Vk;

use App\Exceptions\VkStoryNotSavedException;
use App\Exceptions\VkStorySaveOutcomeUnknownException;
use App\Exceptions\VkStoryUploadRetryableException;
use App\Helpers\ImageWatermarker;
use App\Helpers\VkApiErrorInspector;
use App\Logging\SensitiveDataRedactor;
use Exception;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use VK\Client\Enums\VKLanguage;
use VK\Client\VKApiClient;
use VK\Client\VKApiError;
use VK\Exceptions\Api\ExceptionMapper;
use VK\Exceptions\Api\VKApiAccessGroupsException;
use VK\Exceptions\Api\VKApiWallAddPostException;
use VK\Exceptions\Api\VKApiWallAdsPostLimitReachedException;
use VK\Exceptions\Api\VKApiWallAdsPublishedException;
use VK\Exceptions\Api\VKApiWallDonutException;
use VK\Exceptions\Api\VKApiWallLinksForbiddenException;
use VK\Exceptions\Api\VKApiWallTooManyRecipientsException;
use VK\Exceptions\VKApiException;
use VK\Exceptions\VKClientException;

class VkApiService
{

    public const HTTP_TIMEOUT_SECONDS = 30;

    /**
     * Заявок одного агента за один проход. Расписание — раз в час, за сутки не больше 72.
     * Технический потолок execute — 12: на заявку до двух вызовов, внутри execute их не больше 25.
     */
    public const WELCOME_BATCH_LIMIT = 3;

    private const EXECUTE_URI = 'https://api.vk.com/method/execute';

    public const ALREADY_WROTE_ERROR = 'Агент уже написал пользователю';

    public const FRIEND_FIELDS = [
        'bdate',
        'city',
        'contacts',
        'country',
        'domain',
        'education',
        'has_mobile',
        'timezone',
        'last_seen',
        'nickname',
        'online',
        'photo_100',
        'photo_200_orig',
        'photo_50',
        'photo_id',
        'relation',
        'relation_partner',
        'sex',
        'status',
        'universities',
        'deactivated',
        'is_closed',
        'home_town',
        'has_photo',
        'occupation',
        'schools',
        'lists',
        'maiden_name',
        'career',
        'site',
        'verified',
        'blacklisted_by_me',
        'followers_count',
    ];

    protected string $token;

    protected VKApiClient $client;

    private Client $http;

    public function setToken(string $token): void
    {
        $this->token = $token;
        $this->client = new VKApiClient(config('vk.version', '5.199'), VKLanguage::RUSSIAN);
        $this->extendHttpTimeout($this->client);
    }

    private function extendHttpTimeout(VKApiClient $client): void
    {
        $guard = new VkApiResponseGuard(new SensitiveDataRedactor);
        $stack = HandlerStack::create();
        $stack->push(Middleware::mapRequest(new VkRequestPacer));
        $stack->unshift(Middleware::mapResponse(
            static fn (ResponseInterface $response): ResponseInterface => $guard->sanitize($response),
        ));

        $this->http = new Client([
            'base_uri' => 'https://api.vk.com/method',
            'timeout' => self::HTTP_TIMEOUT_SECONDS,
            'connect_timeout' => 10,
            'http_errors' => false,
            'handler' => $stack,
        ]);

        $request = $client->getRequest();
        $property = new \ReflectionProperty($request, 'client');
        $property->setValue($request, $this->http);
    }

    /**
     * execute уходит POST-телом. Метод SDK кладёт code в адрес и на длинном
     * скрипте ВКонтакте отвечает 414 Request-URI Too Large.
     * Свыше 2 КБ документация просит multipart/form-data.
     *
     * @return array{uri: string, multipart: list<array{name: string, contents: string}>}
     */
    public static function executeRequest(string $code, string $token, string $version, string $lang): array
    {
        return [
            'uri' => self::EXECUTE_URI,
            'multipart' => [
                ['name' => 'code', 'contents' => $code],
                ['name' => 'access_token', 'contents' => $token],
                ['name' => 'v', 'contents' => $version],
                ['name' => 'lang', 'contents' => $lang],
            ],
        ];
    }

    /**
     * @throws VKApiException
     * @throws VKClientException
     */
    private function execute(string $code): mixed
    {
        return $this->executeCall($code)['response'];
    }

    /** Пакет с ошибками без соответствующих отказов нельзя целиком считать успешным. */
    private function executeBatch(string $code): array
    {
        $batch = $this->executeCall($code);
        $rows = $batch['response'];
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new VKClientException('ВКонтакте не вернул результаты действий.');
        }
        $failures = array_filter($rows, static fn ($row) => ($row['response'] ?? null) === false);
        if (count($batch['execute_errors']) > count($failures)) {
            throw new VKClientException('ВКонтакте вернул противоречивые результаты действий.');
        }

        return $rows;
    }

    /**
     * @return array{response: mixed, execute_errors: list<array<string, mixed>>}
     *
     * @throws VKApiException
     * @throws VKClientException
     */
    private function executeCall(string $code): array
    {
        $request = self::executeRequest(
            $code,
            $this->token,
            (string) config('vk.version', '5.199'),
            VKLanguage::RUSSIAN,
        );
        $response = $this->http->post($request['uri'], [
            'multipart' => $request['multipart'],
        ]);

        return $this->parseExecuteResponse($response);
    }

    /**
     * Сохраняем ошибки отдельных действий вместе с результатом пакета.
     *
     * @return array{response: mixed, execute_errors: list<array<string, mixed>>}
     *
     * @throws VKApiException
     * @throws VKClientException
     */
    private function parseExecuteResponse(ResponseInterface $response): array
    {
        $status = $response->getStatusCode();
        if ($status !== 200) {
            throw new VKClientException('Invalid http status: '.$status);
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded)) {
            $decoded = [];
        }

        if (isset($decoded['error'])) {
            $error = $decoded['error'];
            if (! is_array($error)) {
                throw new VKClientException('execute вернул ошибку без описания');
            }

            throw ExceptionMapper::parse(new VKApiError($error));
        }

        $executeErrors = [];
        if (isset($decoded['execute_errors']) && is_array($decoded['execute_errors'])) {
            foreach ($decoded['execute_errors'] as $error) {
                if (is_array($error)) {
                    $executeErrors[] = $error;
                }
            }
        }

        $body = array_key_exists('response', $decoded) ? $decoded['response'] : $decoded;

        return [
            'response' => $body,
            'execute_errors' => $executeErrors,
        ];
    }

    /**
     * @throws VKApiWallTooManyRecipientsException
     * @throws VKApiWallAdsPublishedException
     * @throws VKApiWallAdsPostLimitReachedException
     * @throws VKApiWallLinksForbiddenException
     * @throws VKClientException
     * @throws VKApiWallAddPostException
     * @throws VKApiException
     * @throws VKApiWallDonutException
     */
    public function wallPost(int $ownerId, string $message, array $attachments = []): array
    {
        $result = $this->client->wall()->post($this->token, [
            'owner_id' => $ownerId,
            'message' => $message,
            'attachments' => $attachments,
            'close_comments' => 0,
            'primary_attachments_mode' => 'grid',
        ]);

        return $result;
    }

    /**
     * Загружает изображение на сервер ВК для поста на стене.
     *
     * @return int|null media_id (id фото на сервере ВК) или null при ошибке
     */
    public function uploadWallPhoto(string $imageUrl, int $ownerId, string $caption = ''): ?int
    {
        $filename = null;
        $imageWatermarker = new ImageWatermarker;
        try {
            $filename = downloadFile($imageUrl, storage_path('app/tmp'));
            $imageInfo = @getimagesize($filename);
            Log::channel('vk-images')->info('Файл изображения скачан через CURL', ['file_name' => $filename, 'image_info' => $imageInfo]);
            $filename = $imageWatermarker->apply($filename);

            $address = $this->client->photos()->getWallUploadServer($this->token);
            Log::channel('vk-images')->info('Получен адрес для загрузки изображения', ['address' => $address]);

            $photo = $this->client->getRequest()->upload($address['upload_url'], 'photo', $filename);
            Log::channel('vk-images')->info('Ответ вк по загрузке изображения', ['response' => $photo, 'params' => [
                'upload_url' => $address['upload_url'],
                'parameter_name' => 'photo',
                'path' => $filename,
            ]]);

            if (empty($photo['photo'])) {
                Log::channel('vk-images')->warning('Не удалось загрузить файл скачанный через CURL. Пробуем сохранить через GD');

                $filename = downloadFileGD($imageUrl, storage_path('app/tmp'));
                $imageInfo = @getimagesize($filename);
                Log::channel('vk-images')->info('Файл изображения скачан через CURL и сохранен через GD', ['file_name' => $filename, 'image_info' => $imageInfo]);
                $filename = $imageWatermarker->apply($filename);

                $address = $this->client->photos()->getWallUploadServer($this->token);
                Log::channel('vk-images')->info('Получен адрес для загрузки изображения', ['address' => $address]);

                $photo = $this->client->getRequest()->upload($address['upload_url'], 'photo', $filename);
                Log::channel('vk-images')->info('Ответ вк по загрузке изображения', ['response' => $photo, 'params' => [
                    'upload_url' => $address['upload_url'],
                    'parameter_name' => 'photo',
                    'path' => $filename,
                ]]);

            }

            if (empty($photo['photo'])) {
                throw new \RuntimeException('Не удалось загрузить изображение скачанное через CURL и GD');
            }

            $saveResponse = $this->client->photos()->saveWallPhoto($this->token, [
                'server' => $photo['server'],
                'photo' => $photo['photo'],
                'hash' => $photo['hash'],
                'user_id' => $ownerId,
                'caption' => $caption,
            ]);

            Log::channel('vk-images')->info('Ответ вк по сохранению изображения', ['response' => $saveResponse, 'params' => [
                'server' => $photo['server'],
                'photo' => $photo['photo'],
                'hash' => $photo['hash'],
                'user_id' => $ownerId,
                'caption' => $caption,
            ]]);

            return (int) $saveResponse[0]['id'];
        } catch (\Throwable $th) {
            Log::channel('vk-images')->error('Ошибка при загрузке фотографии на сервер Вконтакте: '.$th->getMessage(), [
                'exception' => $th,
                'image_original_url' => $imageUrl,
                'image_local_name' => $filename,
            ]);

            if (VkApiErrorInspector::isFlood($th)) {
                throw $th;
            }

            return null;
        } finally {
            if ($filename !== null && is_file($filename)) {
                @unlink($filename);
            }
        }
    }

    public function storiesPost(string $postId, string $imagePath, ?callable $beforeSave = null): array
    {
        try {
            $address = $this->client->stories()->getPhotoUploadServer($this->token, [
                'add_to_news' => 1,
                'link_url' => 'https://vk.com/wall'.$postId,
                'link_text' => 'Смотреть',
            ]);

            $upload = $this->client->getRequest()->upload($address['upload_url'], 'photo', $imagePath);
        } catch (\Throwable $e) {
            throw VkStoryUploadRetryableException::fromUploadFailure($e) ?? $e;
        }

        $uploadResult = is_array($upload) ? ($upload['upload_result'] ?? null) : null;
        if (! is_string($uploadResult) || $uploadResult === '') {
            throw new VkStoryNotSavedException('ВКонтакте не вернул результат загрузки фото истории.');
        }

        if ($beforeSave !== null) {
            $beforeSave();
        }

        try {
            $saved = $this->client->stories()->save($this->token, [
                'upload_results' => $uploadResult,
            ]);
        } catch (\Throwable $e) {
            if ($e instanceof VKApiException && ! in_array($e->getErrorCode(), [1, 10], true)) {
                throw $e;
            }

            throw new VkStorySaveOutcomeUnknownException(
                'ВКонтакте не подтвердил сохранение истории. Проверьте, опубликована ли она.',
                previous: $e,
            );
        }

        if (! is_array($saved) || ! self::isStorySaveSuccessful($saved)) {
            if (($saved['count'] ?? null) === 0 || ($saved['count'] ?? null) === '0') {
                throw new VkStoryNotSavedException('ВКонтакте не сохранил историю (count = 0).');
            }

            throw new VkStorySaveOutcomeUnknownException(
                'ВКонтакте не подтвердил сохранение истории. Проверьте, опубликована ли она.',
            );
        }

        return $saved;
    }

    /**
     * VK иногда отдаёт items без count — если items не пустой, история уже создана.
     *
     * @param  array<string, mixed>  $saved
     */
    public static function isStorySaveSuccessful(array $saved): bool
    {
        if ((int) ($saved['count'] ?? 0) >= 1) {
            return true;
        }

        $items = $saved['items'] ?? null;

        return is_array($items) && $items !== [];
    }

    /**
     * Пост существует во ВКонтакте и не помечен удалённым.
     */
    public function wallPostExists(string $fullId): bool
    {
        $response = $this->client->wall()->getById($this->token, [
            'posts' => $fullId,
        ]);

        $posts = [];
        if (isset($response['items']) && is_array($response['items'])) {
            $posts = $response['items'];
        } elseif (is_array($response) && array_is_list($response)) {
            $posts = $response;
        }

        if ($posts === []) {
            return false;
        }

        $post = $posts[0] ?? null;
        if (! is_array($post) || ! isset($post['id'])) {
            return false;
        }

        return ($post['is_deleted'] ?? false) !== true;
    }

    private function redactSecrets(mixed $value): mixed
    {
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                if (is_string($key) && preg_match('/token|secret/i', $key) === 1) {
                    continue;
                }

                $clean[$key] = $this->redactSecrets($item);
            }

            return $clean;
        }

        if (! is_string($value)) {
            return $value;
        }

        $token = $this->token ?? '';
        if ($token !== '' && str_contains($value, $token)) {
            $value = str_replace($token, '[hidden]', $value);
        }

        return preg_replace('/((?:access_)?token)=([^&\s]+)/i', '$1=[hidden]', $value) ?? $value;
    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     * @throws VKApiAccessGroupsException
     * @throws Exception
     */
    public function repostTargetGroups(int $userId, array $groupIds): array
    {
        $userGroupsResponse = $this->client->groups()->get($this->token, [
            'user_id' => $userId,
            'filter' => 'admin,editor,moder',
        ]);

        return self::groupIdsUserCanPost($userGroupsResponse['items'] ?? [], $groupIds);
    }

    /** @param list<int> $groupIds Groups already filtered by the agent's VK roles. */
    public function createReposts(string $postId, array $groupIds): array
    {
        $groupIdsJson = json_encode(array_values($groupIds));
        $postId = 'wall'.$postId;

        $code = <<<VKSCRIPT
        var groups = {$groupIdsJson};
        var postId = "{$postId}";
        var result = [];
        var i = 0;
        while (i < groups.length && i < 25) {
            var groupId = groups[i];
            var response = API.wall.repost({
                "object": postId,
                "group_id": groupId
            });
            result.push({
                "group_id": groupId,
                "response": response
            });
            i = i + 1;
        }
        return result;
VKSCRIPT;

        return $this->executeBatch($code);
    }

    /**
     * @param  list<int|string|array<string, mixed>>  $items
     * @param  list<int|string>  $groupIds
     * @return list<int>
     */
    public static function groupIdsUserCanPost(array $items, array $groupIds): array
    {
        $allowed = array_map(intval(...), $groupIds);
        $matched = [];

        foreach ($items as $item) {
            $id = is_array($item) ? (int) ($item['id'] ?? 0) : (int) $item;
            if ($id > 0 && in_array($id, $allowed, true)) {
                $matched[] = $id;
            }
        }

        return array_values(array_unique($matched));
    }

    public function getPostsStats(array $postIds): array
    {
        if (empty($postIds)) {
            return [];
        }

        return $this->client->wall()->getById($this->token, [
            'posts' => implode(',', $postIds),
        ]);
    }

    public function checkToken(): bool
    {
        try {
            $this->client->users()->get($this->token, [
                'user_id' => 1,
            ]);
        } catch (Exception $e) {
            return false;
        }

        return true;
    }

    /**
     * @throws VKApiException
     * @throws VKClientException
     */
    public function sendTechMessage(string $text): void
    {
        $token = config('vk.notify_group_token');
        $peerIds = config('vk.notify_peer_ids');

        if ($token === '' || $peerIds === '') {
            throw new Exception('VK notify credentials not configured');
        }

        $this->setToken($token);

        $this->client->messages()->send($this->token, [
            'peer_ids' => $peerIds,
            'message' => $text,
            'random_id' => time(),
            'dont_parse_links' => 1,
        ]);
    }

    /**
     * @throws VKApiException
     * @throws VKClientException
     */
    public function getFriends(int $userId): array
    {
        $friends = [];
        $offset = 0;
        $count = 5000;
        $total = null;

        do {
            $response = $this->client->friends()->get($this->token, [
                'user_id' => $userId,
                'fields' => self::FRIEND_FIELDS,
                'count' => $count,
                'offset' => $offset,
            ]);

            $total ??= $response['count'] ?? null;
            $items = $response['items'] ?? null;
            if (! is_int($total) || $total < 0 || ($response['count'] ?? null) !== $total
                || ! is_array($items) || ($items === [] && $offset < $total)
                || $offset + count($items) > $total) {
                throw new \RuntimeException('ВКонтакте вернул неполный или некорректный список друзей.');
            }

            foreach ($items as $item) {
                $id = $item['id'] ?? null;
                if (! is_int($id) || $id <= 0 || isset($friends[$id])) {
                    throw new \RuntimeException('В списке друзей ВКонтакте отсутствует или повторяется идентификатор.');
                }
                $friends[$id] = $item;
            }

            $offset = count($friends);
            if ($offset < $total) {
                usleep(350_000);
            }
        } while ($offset < $total);

        return array_values($friends);
    }

    /**
     * @return array<int, string>
     *
     * @throws VKApiException
     * @throws VKClientException
     */
    public function getFriendLists(): array
    {
        $response = $this->client->friends()->getLists($this->token, []);
        $names = [];

        foreach ($response['items'] ?? [] as $item) {
            if (! is_array($item) || ! isset($item['id'])) {
                continue;
            }

            $id = (int) $item['id'];
            if ($id <= 0) {
                continue;
            }

            $name = trim((string) ($item['name'] ?? ''));
            $names[$id] = $name !== '' ? $name : (string) $id;
        }

        return $names;
    }

    /**
     * @throws VKApiException
     * @throws VKClientException
     */
    public function sendDirectMessage(int $userId, string $message, ?string $attachment = null): mixed
    {
        $params = [
            'peer_id' => $userId,
            'message' => $message,
            'random_id' => random_int(1, 2_147_483_647),
            'dont_parse_links' => 1,
        ];

        if ($attachment !== null && $attachment !== '') {
            $params['attachment'] = $attachment;
        }

        return $this->client->messages()->send($this->token, $params);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws VKApiException
     * @throws VKClientException
     */
    public function getFriendRequests(): array
    {
        $items = [];
        $offset = 0;
        $count = 1000;

        do {
            $response = $this->client->friends()->getRequests($this->token, [
                'count' => $count,
                'offset' => $offset,
                'extended' => 1,
                'need_mutual' => 1,
                'out' => 0,
                'need_viewed' => 1,
            ]);

            $batch = $response['items'] ?? [];
            if (! is_array($batch)) {
                break;
            }

            foreach ($batch as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $offset += count($batch);

            if ($offset < (int) ($response['count'] ?? 0) && $batch !== []) {
                usleep(350_000);
            }
        } while ($batch !== [] && $offset < (int) ($response['count'] ?? 0));

        return $items;
    }

    /**
     * @throws VKApiException
     * @throws VKClientException
     */
    public function hasOutgoingMessageWithUser(int $userId): bool
    {
        $response = $this->client->messages()->getHistory($this->token, [
            'user_id' => $userId,
            'count' => 20,
            'rev' => 0,
        ]);

        $items = $response['items'] ?? [];
        if (! is_array($items)) {
            return false;
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }

            if ((int) ($item['out'] ?? 0) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * История и отправка приветствий одним execute. Вызов как в createReposts.
     *
     * @param  list<array{user_id:int, message:string, random_id?:int, attachment?:string|null}>  $messages
     * @return list<array{user_id:int, message_id:?int, error:?string, error_code:?int}>
     *
     * @throws VKApiException
     * @throws VKClientException
     * @throws \JsonException
     */
    public function sendWelcomeBatch(array $messages): array
    {
        $payload = [];
        foreach (array_slice($messages, 0, self::WELCOME_BATCH_LIMIT) as $message) {
            $userId = (int) ($message['user_id'] ?? 0);
            $text = (string) ($message['message'] ?? '');
            if ($userId <= 0 || $text === '') {
                continue;
            }

            $attachment = $message['attachment'] ?? '';
            $payload[] = [
                'user_id' => $userId,
                'message' => $text,
                'random_id' => (int) ($message['random_id'] ?? random_int(1, 2_147_483_647)),
                'attachment' => is_string($attachment) ? $attachment : '',
            ];
        }
        if ($payload === []) {
            return [];
        }

        $parsed = $this->executeCall(self::welcomeExecuteCode($payload));

        return self::mapWelcomeReports($payload, $parsed['response'], $parsed['execute_errors']);
    }

    /**
     * VKScript: на каждую заявку один отчёт {user_id, message_id, error}.
     * if получает только boolean. Ответ messages.send при ошибке — false,
     * а false > 0 обрывает скрипт, поэтому номер берём через parseInt("" + sent).
     * false в error — сбой этого вызова. Код и текст лежат в execute_errors
     * ответа execute и переносятся в отчёт в mapWelcomeReports по порядку таких false.
     *
     * @param  list<array{user_id:int, message:string, random_id:int, attachment:string}>  $items
     *
     * @throws \JsonException
     */
    public static function welcomeExecuteCode(array $items): string
    {
        $encoded = json_encode(
            array_values($items),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
        $alreadyWrote = self::ALREADY_WROTE_ERROR;

        return <<<VKSCRIPT
var items = {$encoded};
var res = [];
var i = 0;
while (i < items.length) {
    var item = items[i];
    var history = API.messages.getHistory({"user_id":item.user_id,"count":1});
    var hasHistory = history.count > 0;

    if (hasHistory) {
        res.push({"user_id":item.user_id,"message_id":null,"error":"{$alreadyWrote}"});
    } else {
        var hasAttachment = item.attachment.length > 0;
        var sent = null;
        if (hasAttachment) {
            sent = API.messages.send({"peer_id":item.user_id,"message":item.message,"random_id":item.random_id,"attachment":item.attachment,"dont_parse_links":1});
        } else {
            sent = API.messages.send({"peer_id":item.user_id,"message":item.message,"random_id":item.random_id,"dont_parse_links":1});
        }
        var sentId = parseInt("" + sent);
        var sentOk = sentId > 0;
        if (sentOk) {
            res.push({"user_id":item.user_id,"message_id":sentId,"error":null});
        } else {
            res.push({"user_id":item.user_id,"message_id":null,"error":sent});
        }
    }
    i = i + 1;
}
return res;
VKSCRIPT;
    }

    /**
     * @param  list<array{user_id:int, message:string, random_id:int, attachment:string}>  $items
     * @param  list<array<string, mixed>>  $executeErrors
     * @return list<array{user_id:int, message_id:?int, error:?string, error_code:?int}>
     *
     * @throws VKClientException
     */
    public static function mapWelcomeReports(array $items, mixed $rows, array $executeErrors = []): array
    {
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== count($items)) {
            throw new VKClientException('execute не вернул отчёт по каждой заявке');
        }

        $pendingErrors = [];
        foreach ($executeErrors as $apiError) {
            if (is_array($apiError)) {
                $pendingErrors[] = $apiError;
            }
        }
        $errorCursor = 0;

        $results = [];
        foreach (array_values($items) as $index => $item) {
            $row = $rows[$index] ?? null;
            if (! is_array($row)) {
                throw new VKClientException('execute не вернул отчёт по каждой заявке');
            }

            $messageId = $row['message_id'] ?? null;
            if (is_string($messageId) && is_numeric($messageId)) {
                $messageId = (int) $messageId;
            }
            if (! is_int($messageId) || $messageId <= 0) {
                $messageId = null;
            }

            $error = $row['error'] ?? null;
            $errorCode = null;
            if ($error === false) {
                $apiError = $pendingErrors[$errorCursor] ?? null;
                $errorCursor++;
                $error = null;
                if (is_array($apiError)) {
                    $parsed = self::readExecuteError($apiError);
                    $error = $parsed['error'];
                    $errorCode = $parsed['error_code'];
                }
            } elseif ($error === null) {
                $error = null;
            } elseif (is_scalar($error)) {
                $error = trim((string) $error);
                $error = $error === '' ? null : $error;
            } else {
                $error = json_encode($error, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: null;
            }

            $results[] = [
                'user_id' => (int) ($row['user_id'] ?? $item['user_id']),
                'message_id' => $messageId,
                'error' => $error,
                'error_code' => $errorCode,
            ];
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $apiError
     * @return array{error: ?string, error_code: ?int}
     */
    private static function readExecuteError(array $apiError): array
    {
        $code = (int) ($apiError['error_code'] ?? 0);
        $message = $apiError['error_msg'] ?? null;
        if (is_string($message)) {
            $message = trim($message);
        } elseif (is_scalar($message)) {
            $message = trim((string) $message);
        } else {
            $message = '';
        }

        return [
            'error' => $message === '' ? null : $message,
            'error_code' => $code > 0 ? $code : null,
        ];
    }

    /**
     * Загружает локальный файл как фото для вложений в личные сообщения.
     *
     * @return int media id из photos.saveMessagesPhoto
     *
     * @throws VKApiException
     * @throws VKClientException
     * @throws \RuntimeException
     */
    public function uploadMessagesPhoto(string $absolutePath): int
    {
        if (! is_file($absolutePath)) {
            Log::channel('vk-cards')->error('Файл визитки не найден перед загрузкой во ВК', [
                'path' => $absolutePath,
            ]);
            throw new \RuntimeException('Файл визитки не найден');
        }

        $imageInfo = @getimagesize($absolutePath);
        Log::channel('vk-cards')->info('Начало загрузки визитки во ВК', [
            'path' => $absolutePath,
            'size_bytes' => filesize($absolutePath),
            'image_info' => $imageInfo,
        ]);

        try {
            $address = $this->client->photos()->getMessagesUploadServer($this->token);
            Log::channel('vk-cards')->info('Получен адрес для загрузки визитки', [
                'address' => $address,
            ]);

            $upload = $this->client->getRequest()->upload($address['upload_url'], 'photo', $absolutePath);
            Log::channel('vk-cards')->info('Ответ ВК по загрузке визитки на upload-сервер', [
                'response' => $upload,
                'params' => [
                    'upload_url' => $address['upload_url'] ?? null,
                    'parameter_name' => 'photo',
                    'path' => $absolutePath,
                ],
            ]);

            if (empty($upload['photo'])) {
                Log::channel('vk-cards')->error('Upload-сервер ВК вернул пустое поле photo', [
                    'path' => $absolutePath,
                    'size_bytes' => is_file($absolutePath) ? filesize($absolutePath) : null,
                    'upload_response' => $upload,
                    'upload_url' => $address['upload_url'] ?? null,
                ]);
                throw new \RuntimeException('Не удалось загрузить визитку на сервер ВКонтакте: пустой ответ photo');
            }

            $saveParams = [
                'photo' => $upload['photo'],
                'server' => $upload['server'],
                'hash' => $upload['hash'],
            ];
            $saved = $this->client->photos()->saveMessagesPhoto($this->token, $saveParams);

            Log::channel('vk-cards')->info('Ответ ВК по сохранению визитки', [
                'response' => $saved,
                'params' => $saveParams,
            ]);

            $mediaId = (int) ($saved[0]['id'] ?? 0);
            if ($mediaId <= 0) {
                Log::channel('vk-cards')->error('photos.saveMessagesPhoto не вернул id визитки', [
                    'path' => $absolutePath,
                    'save_response' => $saved,
                    'save_params' => $saveParams,
                ]);
                throw new \RuntimeException('ВКонтакте не вернул id визитки');
            }

            Log::channel('vk-cards')->info('Визитка успешно сохранена во ВК', [
                'media_id' => $mediaId,
                'owner_id' => $saved[0]['owner_id'] ?? null,
            ]);

            return $mediaId;
        } catch (\Throwable $th) {
            Log::channel('vk-cards')->error('Ошибка загрузки визитки во ВК: '.$th->getMessage(), [
                'path' => $absolutePath,
                'exception' => $th::class,
                'code' => $th->getCode(),
                'file' => $th->getFile(),
                'line' => $th->getLine(),
                'prev' => $th->getPrevious(),
            ]);
            throw $th;
        }
    }

    public function getClient(): VKApiClient
    {
        return $this->client;
    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     */
    public function createComment(int $ownerId, int $postId, string $message): array
    {
        return $this->client->wall()->createComment($this->token, [
            'owner_id' => $ownerId,
            'post_id' => $postId,
            'message' => $message,
        ]);
    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     */
    public function likePost(int $ownerId, int $postId): array
    {
        return $this->client->likes()->add($this->token, [
            'type' => 'post',
            'owner_id' => $ownerId,
            'item_id' => $postId,
        ]);
    }

    private function getMarketUploadServer(int $groupId): string
    {
        $address = $this->client->getRequest()->post('market.getProductPhotoUploadServer', $this->token, [
            'group_id' => $groupId,
            'bulk' => true,
        ]);

        return $address['upload_url'];
    }

    /** @param list<int> $groupIds
     * @return array<int, bool>
     */
    public function groupAvailability(int $userId, array $groupIds): array
    {
        $batch = $this->executeCall(<<<VKSCRIPT
            return API.groups.get({"user_id": {$userId}, "filter": "admin,editor,moder", "extended": 0, "count": 1000});
            VKSCRIPT);
        $groups = $batch['response'];
        $items = $groups['items'] ?? null;
        if ($batch['execute_errors'] !== []) {
            $error = $batch['execute_errors'][0];
            $message = $error['error_msg'] ?? null;
            throw new VKClientException(
                'groups.get: '.(is_string($message) ? $this->redactSecrets($message) : 'Ошибка без описания'),
                (int) ($error['error_code'] ?? 0),
            );
        }
        if (! is_array($items) || ! array_is_list($items)
            || ($groups['count'] ?? null) !== count($items)) {
            throw new VKClientException('ВКонтакте не вернул полный список групп.');
        }

        $available = [];
        foreach ($items as $id) {
            if (! is_int($id) || $id <= 0) {
                throw new VKClientException('ВКонтакте вернул неверный номер группы.');
            }
            $available[$id] = true;
        }

        $result = [];
        foreach ($groupIds as $id) {
            $result[$id] = isset($available[$id]);
        }

        return $result;
    }

    public function getGroupsWithMarketForUser(int $userId): array
    {
        $code = <<<VKSCRIPT
            var userId = {$userId};
            var filter = 'admin,editor,moder';
            var groupIds = [];
            var groups = API.groups.get({
                "user_id": userId,
                "filter": filter,
                "extended": 1,
                "fields": 'market'
            });
            var i = 0;
            while (i < groups.items.length) {
                var group = groups.items[i];
                if (group.market.enabled == 1) {
                    groupIds.push(group.id);
                }
                i = i + 1;
            }

        return groupIds;
        VKSCRIPT;

        return $this->execute($code);

    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     */
    public function uploadMarketPhoto(int $groupId, array $imagePaths): array
    {
        $attachments = [];
        $files = [];

        if (empty($imagePaths)) {
            return $attachments;
        }

        $imagePaths = array_slice($imagePaths, 0, 5);
        $address = $this->getMarketUploadServer($groupId);

        $i = 0;
        $multipart = [];
        foreach ($imagePaths as $image) {
            try {
                $i++;
                $filename = is_file($image)
                    ? $image
                    : downloadFile($image, storage_path('app/tmp'));

                $filename = (new ImageWatermarker)->apply($filename, 'vk-products');

                if (is_file($image) === false) {
                    $files[] = $filename;
                }
                $multipart[] = [
                    'name' => $i === 0 ? 'file' : "file{$i}",
                    'contents' => fopen($filename, 'rb'),
                ];

            } catch (\Throwable $th) {
                if (VkApiErrorInspector::isFlood($th)) {
                    throw $th;
                }

                Log::channel('vk-products')->error('Ошибка при получении изображения: '.$th->getMessage(), ['exception' => $th]);

                continue;
            }
        }
        try {
            $response = $this->http->post($address, [
                'http_errors' => true,
                'multipart' => $multipart,
            ]);
            $res = $response->getBody()->getContents();

            $saveResponse = $this->http->post('https://api.vk.com/method/market.saveProductPhotoBulk', [
                'http_errors' => true,
                'headers' => [
                    'Authorization' => 'Bearer '.$this->token,
                ],
                'multipart' => [
                    [
                        'name' => 'upload_response',
                        'contents' => $res,
                    ],
                    [
                        'name' => 'v',
                        'contents' => '5.199',
                    ],
                ],
            ]);

            $decoded = json_decode(
                $saveResponse->getBody()->getContents(),
                true,
                512,
                JSON_THROW_ON_ERROR);

            $response = is_array($decoded) ? ($decoded['response'] ?? null) : null;
            if (! is_array($response)) {
                Log::channel('vk-products')->error('ВКонтакте не вернул фото товара', [
                    'response' => is_array($decoded) ? $this->redactSecrets($decoded) : null,
                ]);
            } else {
                $attachments = array_values(array_filter(
                    array_column($response, 'photo_id'),
                    static fn (mixed $id): bool => is_numeric($id) && (int) $id > 0,
                ));
            }

        } catch (\Throwable $th) {
            Log::channel('vk-products')->error('Ошибка при загрузке изображения: '.$th->getMessage(), ['exception' => $th]);

            if (VkApiErrorInspector::isFlood($th)) {
                throw $th;
            }
        }

        foreach ($files as $file) {
            unlink($file);
        }

        return $attachments;
    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     */
    public function createProductsBatch(int $groupId, string $name, string $description, int $price, int $categoryId, array $photoIds): array
    {
        $mainPhotoId = $photoIds[0] ?? null;
        if (! is_numeric($mainPhotoId) || (int) $mainPhotoId <= 0) {
            throw new \RuntimeException('Нет главного фото товара');
        }

        $photoIdsStr = implode(',', array_slice($photoIds, 1));
        $res = $this->client->market()->add($this->token, [
            'name' => $name,
            'description' => $description,
            'price' => $price,
            'category_id' => $categoryId,
            'photo' => $mainPhotoId,
            'main_photo_id' => $mainPhotoId,
            'photo_ids' => $photoIdsStr,
            'owner_id' => '-'.$groupId,
        ]);

        return $res;

    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     */
    public function editProductsBatch(array $products, string $name, string $description, int $price, int $categoryId): array
    {
        $productsJson = json_encode(array_values(array_slice($products, 0, 25)));

        $nameJson = json_encode($name, JSON_THROW_ON_ERROR);
        $descriptionJson = json_encode($description, JSON_THROW_ON_ERROR);
        $code = <<<VKSCRIPT
        var products = {$productsJson};
        var name = {$nameJson};
        var description = {$descriptionJson};
        var price = {$price};
        var categoryId = {$categoryId};
        var result = [];
        var i = 0;
        while (i < products.length && i < 25) {
            var response = API.market.edit({
                "owner_id": -products[i].group_id,
                "item_id": products[i].product_id,
                "name": name,
                "description": description,
                "category_id": categoryId,
                "price": price
            });
            result.push({
                "group_id": products[i].group_id,
                "product_id": products[i].product_id,
                "response": response
            });
            i = i + 1;
        }
        return result;
VKSCRIPT;

        return $this->executeBatch($code);
    }

    /**
     * @throws VKClientException
     * @throws VKApiException
     */
    public function archiveProductsBatch(array $products): array
    {
        $productsJson = json_encode(array_values(array_slice($products, 0, 25)));

        $code = <<<VKSCRIPT
        var products = {$productsJson};
        var result = [];
        var i = 0;
        while (i < products.length && i < 25) {
            var response = API.market.delete({
                "owner_id": -products[i].group_id,
                "item_id": products[i].product_id
            });
            result.push({
                "group_id": products[i].group_id,
                "product_id": products[i].product_id,
                "response": response
            });
            i = i + 1;
        }
        return result;
VKSCRIPT;

        return $this->executeBatch($code);
    }
}
