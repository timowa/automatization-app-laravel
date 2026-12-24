<?php

declare(strict_types=1);

use App\Services\Vk\Video\VideoOperationFailed;
use App\Services\Vk\Video\VkVideoTransport;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tests\TestCase;

uses(TestCase::class);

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
