<?php

declare(strict_types=1);

use App\Exceptions\VkStorySaveOutcomeUnknownException;
use App\Exceptions\VkStoryUploadRetryableException;
use App\Services\Vk\Stories\VkStoryPoster;
use App\Services\Vk\VkApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->storyPhoto = tempnam(sys_get_temp_dir(), 'vk-story-test-');
    imagejpeg(imagecreatetruecolor(8, 8), $this->storyPhoto);
});

afterEach(function (): void {
    unlink($this->storyPhoto);
});

it('paces calls to the VK API across service instances without reserving slots for file uploads', function (): void {
    $request = new Request('POST', 'https://api.vk.com/method/stories.save');
    $upload = new Request('POST', 'https://upload.example/picture');
    (new App\Services\Vk\VkRequestPacer)($upload);
    expect(cache()->has('vk:api:next'))->toBeFalse();
    $previous = null;
    foreach (range(1, 4) as $call) {
        expect((new App\Services\Vk\VkRequestPacer)($request))->toBe($request);
        $next = cache()->get('vk:api:next');
        expect($next)->toBeInt();
        if ($previous !== null) {
            expect($next - $previous)->toBeGreaterThanOrEqual(333_334);
        }
        $previous = $next;
    }
});

function vkStoryMockService(array $responses, array &$requests): VkApiService
{
    $handler = HandlerStack::create(new MockHandler($responses));
    $handler->push(Middleware::history($requests));
    $service = new VkApiService;
    $service->setToken('example');
    $client = (new ReflectionProperty(VkApiService::class, 'client'))->getValue($service);
    $request = $client->getRequest();
    (new ReflectionProperty($request, 'client'))->setValue($request, new Client([
        'base_uri' => 'https://api.vk.com/method',
        'handler' => $handler,
        'http_errors' => false,
    ]));

    return $service;
}

it('retries failed uploads with a fresh upload URL before saving exactly once', function () {
    Http::fakeSequence()->push([], 405)->push([], 500)->push(['upload_result' => 'ready']);
    $requests = [];
    $service = vkStoryMockService([
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/first"}}'),
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/second"}}'),
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/third"}}'),
        new Response(200, [], '{"response":{"count":1}}'),
    ], $requests);
    $beforeSave = function () use (&$requests): void {
        expect($requests)->toHaveCount(3);
    };

    expect((new VkStoryPoster(0))->post($service, '1_2', $this->storyPhoto, $beforeSave))->toBe(['count' => 1]);
    expect(Http::recorded()->map(fn ($pair) => $pair[0]->url())->all())->toBe([
        'https://upload.example/first', 'https://upload.example/second', 'https://upload.example/third',
    ]);
    expect(array_map(fn ($entry) => $entry['request']->getUri()->getPath(), $requests))->toBe([
        '/method/stories.getPhotoUploadServer',
        '/method/stories.getPhotoUploadServer',
        '/method/stories.getPhotoUploadServer',
        '/method/stories.save',
    ]);
});

it('stops after five upload timeouts without sending a save request', function () {
    $requests = [];
    Http::fake(fn () => Http::failedConnection());
    $uploadAddress = new Response(200, [], '{"response":{"upload_url":"https://upload.example/first"}}');
    $service = vkStoryMockService(array_fill(0, 5, $uploadAddress), $requests);

    expect(fn () => (new VkStoryPoster(0))->post($service, '1_2', $this->storyPhoto))
        ->toThrow(VkStoryUploadRetryableException::class, 'Попытки исчерпаны');
    expect($requests)->toHaveCount(5);
});

it('does not publish again if the save outcome is unknown', function (mixed $response) {
    Http::fake(['*' => Http::response(['upload_result' => 'ready'])]);
    $requests = [];
    $service = vkStoryMockService([
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/first"}}'),
        $response,
    ], $requests);

    expect(fn () => (new VkStoryPoster(0))->post($service, '1_2', $this->storyPhoto))
        ->toThrow(VkStorySaveOutcomeUnknownException::class);
    expect($requests)->toHaveCount(2);
})->with([
    'server error' => [new Response(503)],
    'timeout' => [new ConnectException('cURL error 28: Operation timed out', new Request('POST', 'https://api.vk.com/method/stories.save'))],
    'missing confirmation' => [new Response(200, [], '{"response":{}}')],
]);
