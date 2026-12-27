<?php

declare(strict_types=1);

use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoTransport;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

uses(TestCase::class);

it('replaces the last photo in place and avoids editing the post a second time', function (int $photoCount): void {
    $photos = $photoCount ? array_map(fn (int $id) => ['type' => 'photo', 'photo' => ['owner_id' => 55552, 'id' => $id]], range(1, $photoCount)) : [];
    $video = ['type' => 'video', 'video' => ['owner_id' => 55552, 'id' => 192]];
    $link = ['type' => 'link', 'link' => ['url' => 'https://example.test/property']];
    $attachments = [...$photos, $link];
    $remainingPhotos = array_slice($photos, 0, -1);
    $edited = $photoCount ? [...$remainingPhotos, $video, $link] : [$link, $video];
    $fullWithoutPhotos = array_map(fn (int $id) => ['type' => 'video', 'video' => ['owner_id' => 55552, 'id' => $id]], range(1, 10));
    $post = ['owner_id' => 55552, 'id' => 42, 'text' => 'Объект', 'attachments' => $attachments];
    $response = fn (array $post) => new Response(200, [], json_encode(['response' => ['items' => [$post]]]));
    $http = new MockHandler([
        $response($post),
        new Response(200, [], '{"response":{"post_id":42}}'),
        new Response(200, [], '{"response":1}'),
        $response(array_replace($post, ['attachments' => $edited])),
        new Response(200, [], '{"response":1}'),
        $response(array_replace($post, ['attachments' => $fullWithoutPhotos])),
    ]);
    $requests = [];
    $stack = HandlerStack::create(function ($request, $options) use (&$requests, $http) {
        $requests[] = $request;

        return $http($request, $options);
    });
    $transport = new class($stack) extends VkVideoTransport
    {
        public function __construct(private HandlerStack $stack) {}

        protected function handler(): HandlerStack
        {
            return clone $this->stack;
        }
    };

    $transport->attachToPost('test-token', 55552, 42, 192);
    $transport->attachToPost('test-token', 55552, 42, 192);
    expect(fn () => $transport->attachToPost('test-token', 55552, 42, 192))
        ->toThrow(VideoOperationFailed::class, 'post_media_limit');
    expect(array_map(fn ($request) => $request->getUri()->getPath(), $requests))
        ->toBe(['/method/wall.getById', '/method/wall.edit', '/method/video.edit', '/method/wall.getById', '/method/video.edit', '/method/wall.getById']);
    parse_str((string) $requests[1]->getBody(), $edit);
    $references = array_map(fn (array $photo) => 'photo55552_'.$photo['photo']['id'], $remainingPhotos);
    expect($edit['message'])->toBe('Объект')
        ->and($edit['attachments'])->toBe(implode(',', $photoCount
            ? [...$references, 'video55552_192', $link['link']['url']]
            : [$link['link']['url'], 'video55552_192']));
})->with([10, 3, 0]);

it('fully writes a direct response or follows only validated video redirects', function (array $locations, array $hosts, ?string $failure): void {
    $fixture = file_get_contents(base_path('tests/Fixtures/vk-video.mp4'));
    $transport = new class($locations, $fixture) extends VkVideoTransport
    {
        public array $hosts = [];

        public int $requests = 0;

        public function __construct(private array $locations, private string $fixture) {}

        protected function resolve(string $host): array
        {
            $this->hosts[] = $host;

            return [['ip' => str_contains($this->locations[0] ?? '', 'private-test') && $host === 's3.ru1.storage.beget.cloud'
                ? '127.0.0.1' : '93.184.216.34']];
        }

        protected function readSource(CurlHandle $curl, string $ip, $file, int $limit): array
        {
            $this->requests++;
            $location = array_shift($this->locations);
            return $location === null ? [fwrite($file, $this->fixture), null] : [0, $location];
        }
    };

    $file = tempnam(sys_get_temp_dir(), 'vk-video-source');
    unlink($file);
    $download = fn () => $transport->download('https://abakan.brokerplus.ru/start.mp4', $file, strlen($fixture));
    try {
        if ($failure === null) {
            expect($download())->toBe(strlen($fixture))->and(file_get_contents($file))->toBe($fixture);
        } else {
            expect($download)->toThrow(VideoOperationFailed::class, $failure);
            expect(file_get_contents($file))->toBe('');
        }
        expect($transport->hosts)->toBe($hosts);
        expect($transport->requests)->toBe($failure === 'address_forbidden' && count($hosts) === 2 ? 1 : count($hosts));
    } finally {
        unlink($file);
    }
})->with([
    'direct' => [[], ['abakan.brokerplus.ru'], null],
    'chain' => [['/next', 'https://s3.ru1.storage.beget.cloud/video.mp4?signature=synthetic', '?signature=final'], ['abakan.brokerplus.ru', 'abakan.brokerplus.ru', 's3.ru1.storage.beget.cloud', 's3.ru1.storage.beget.cloud'], null],
    'lookalike' => [['https://s3.ru1.storage.beget.cloud.example.test/video.mp4'], ['abakan.brokerplus.ru'], 'host_forbidden'],
    'http' => [['http://s3.ru1.storage.beget.cloud/video.mp4'], ['abakan.brokerplus.ru'], 'address_forbidden'],
    'private address' => [['https://s3.ru1.storage.beget.cloud/private-test', '/private-test'], ['abakan.brokerplus.ru', 's3.ru1.storage.beget.cloud'], 'address_forbidden'],
    'redirect limit' => [['/first', '/second', '/third', '/fourth'], array_fill(0, 4, 'abakan.brokerplus.ru'), 'redirect_forbidden'],
]);

it('rejects unauthorized source URLs before DNS or a file write', function (string $url, string $reason): void {
    $transport = new class extends VkVideoTransport
    {
        protected function resolve(string $host): array
        {
            throw new LogicException('Unexpected DNS lookup');
        }
    };

    expect(fn () => $transport->download($url, 'unexpected.part', 1000))
        ->toThrow(VideoOperationFailed::class, $reason);
})->with([
    ['https://abakan.brokerplus.ru.example.test/video.mp4', 'host_forbidden'],
    ['https://login@abakan.brokerplus.ru/video.mp4', 'address_forbidden'],
    ['https://abakan.brokerplus.ru:8443/video.mp4', 'address_forbidden'],
    ['http://abakan.brokerplus.ru/video.mp4', 'address_forbidden'],
]);

it('rejects a trusted name with a private DNS answer including mixed answers', function (array $addresses): void {
    $transport = new class($addresses) extends VkVideoTransport
    {
        public function __construct(private array $addresses) {}

        protected function resolve(string $host): array
        {
            return $this->addresses;
        }
    };

    expect(fn () => $transport->download('https://abakan.brokerplus.ru/video.mp4', 'unexpected.part', 1000))
        ->toThrow(VideoOperationFailed::class, 'address_forbidden');
})->with([
    [[['ip' => '127.0.0.1']]],
    [[['ip' => '93.184.216.34'], ['ipv6' => '::1']]],
    [[['ip' => '169.254.169.254']]],
    [[['ipv6' => '::ffff:127.0.0.1']]],
]);

it('uses the installed SDK with owner-only privacy, no wall post and the original owner for confirmation', function (): void {
    $requests = [];
    $http = new MockHandler([
        new Response(200, [], '{"response":{"users":[{"id":55552}],"permissions":16}}'),
        new Response(200, [], '{"response":{"owner_id":55552,"video_id":192,"upload_url":"https://upload.vk.com/video"}}'),
        new Response(200, [], '{"response":{"items":[{"owner_id":55552,"id":192,"duration":2}]}}'),
    ]);
    $stack = HandlerStack::create(function ($request, $options) use (&$requests, $http) {
        $requests[] = ['request' => $request];

        return $http($request, $options);
    });
    $transport = new class($stack) extends VkVideoTransport
    {
        public function __construct(private HandlerStack $stack) {}

        protected function handler(): HandlerStack
        {
            return clone $this->stack;
        }
    };

    $transport->checkAccess('test-token', 55552);
    expect($transport->reserve('test-token', 1)['video_id'])->toBe(192);
    expect($transport->lookup('test-token', 55552, 192)['owner_id'])->toBe(55552);

    $paths = array_map(fn (array $entry) => $entry['request']->getUri()->getPath(), $requests);
    expect($paths)->toBe(['/method/execute', '/method/video.save', '/method/video.get']);
    foreach ($requests as $entry) {
        expect($entry['request']->getUri()->getQuery())->toBe('');
    }
    parse_str((string) $requests[1]['request']->getBody(), $save);
    expect($save['wallpost'])->toBe('0')->and($save['privacy_view'])->toBe('only_me')
        ->and($save['access_token'])->toBe('test-token')
        ->and($save)->not->toHaveKeys(['group_id', 'link']);
    parse_str((string) $requests[2]['request']->getBody(), $lookup);
    expect($lookup['videos'])->toBe('55552_192');
});
