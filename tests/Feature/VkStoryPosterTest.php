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
use Tests\TestCase;

uses(TestCase::class);

it('paces calls to the VK API across service instances without reserving slots for file uploads', function (): void {
    $request = new Request('POST', 'https://api.vk.com/method/stories.save');
    $upload = new Request('POST', 'https://upload.example/picture');
    (new App\Services\Vk\VkRequestPacer)($upload);
    expect(cache()->has('vk:api:next'))->toBeFalse();
    $start = hrtime(true);
    foreach (range(1, 4) as $call) {
        expect((new App\Services\Vk\VkRequestPacer)($request))->toBe($request);
    }
    expect(hrtime(true) - $start)->toBeGreaterThanOrEqual(1_000_000_000);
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
    $requests = [];
    $service = vkStoryMockService([
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/first"}}'),
        new Response(405),
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/second"}}'),
        new Response(500),
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/third"}}'),
        new Response(200, [], '{"upload_result":"ready"}'),
        new Response(200, [], '{"response":{"count":1}}'),
    ], $requests);
    $beforeSave = function () use (&$requests): void {
        expect($requests)->toHaveCount(6);
    };

    expect((new VkStoryPoster(0))->post($service, '1_2', __FILE__, $beforeSave))->toBe(['count' => 1]);
    expect(array_map(fn ($entry) => $entry['request']->getUri()->getPath(), $requests))->toBe([
        '/method/stories.getPhotoUploadServer', '/first',
        '/method/stories.getPhotoUploadServer', '/second',
        '/method/stories.getPhotoUploadServer', '/third',
        '/method/stories.save',
    ]);
});

it('stops after three upload timeouts without sending a save request', function () {
    $requests = [];
    $uploadAddress = fn () => new Response(200, [], '{"response":{"upload_url":"https://upload.example/first"}}');
    $timeout = new ConnectException('cURL error 28: Operation timed out', new Request('POST', 'https://upload.example/first'));
    $service = vkStoryMockService([$uploadAddress(), $timeout, $uploadAddress(), $timeout, $uploadAddress(), $timeout], $requests);

    expect(fn () => (new VkStoryPoster(0))->post($service, '1_2', __FILE__))
        ->toThrow(VkStoryUploadRetryableException::class, 'Попытки исчерпаны');
    expect($requests)->toHaveCount(6);
});

it('does not publish again if the save outcome is unknown', function (mixed $response) {
    $requests = [];
    $service = vkStoryMockService([
        new Response(200, [], '{"response":{"upload_url":"https://upload.example/first"}}'),
        new Response(200, [], '{"upload_result":"ready"}'),
        $response,
    ], $requests);

    expect(fn () => (new VkStoryPoster(0))->post($service, '1_2', __FILE__))
        ->toThrow(VkStorySaveOutcomeUnknownException::class);
    expect($requests)->toHaveCount(3);
})->with([
    'server error' => [new Response(503)],
    'timeout' => [new ConnectException('cURL error 28: Operation timed out', new Request('POST', 'https://api.vk.com/method/stories.save'))],
    'missing confirmation' => [new Response(200, [], '{"response":{}}')],
]);
