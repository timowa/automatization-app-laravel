<?php

declare(strict_types=1);

use App\Exceptions\VkStoryNotSavedException;
use App\Helpers\ImageWatermarker;
use App\Services\Vk\Stories\VkStoryPoster;
use App\Services\Vk\VkApiService;
use App\Services\Vk\VkImageAttempts;
use App\Services\Vk\VkImageSaveUncertain;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use VK\Exceptions\VKApiException;

uses(TestCase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->app->instance(VkImageAttempts::class, new VkImageAttempts(0));
    $this->source = tempnam(sys_get_temp_dir(), 'vk-test-');
    imagepng(imagecreatetruecolor(8, 8), $this->source);
});

afterEach(function (): void {
    if (is_file($this->source)) {
        unlink($this->source);
    }
});

function vkUploadResponse(array $data): Response
{
    return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
}

function vkUploadSdk(array $responses, array &$calls): VkApiService
{
    $api = new VkApiService;
    $api->setToken('sdk-token-test');
    $sdk = (new ReflectionProperty(VkApiService::class, 'client'))->getValue($api);
    $request = $sdk->getRequest();
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($calls));
    (new ReflectionProperty($request, 'client'))->setValue($request, new Client(['handler' => $stack]));

    return $api;
}

function vkUploadAddresses(int $count): array
{
    return array_map(
        fn (int $attempt) => vkUploadResponse(['response' => ['upload_url' => 'https://upload.example.test/photo?signature=test-secret-'.$attempt]]),
        range(1, $count),
    );
}

function vkUploadWallPayload(): array
{
    return ['server' => 3, 'hash' => 'test-hash-secret', 'photo' => '[{"id":123}]'];
}

it('uses fresh addresses and the same prepared bytes through the fifth wall upload', function (): void {
    $watermarked = null;
    $original = file_get_contents($this->source);
    $this->mock(ImageWatermarker::class)->shouldReceive('apply')->once()
        ->andReturnUsing(function (string $path) use (&$watermarked): string {
            unlink($this->source);

            return $watermarked = $path;
        });

    $statuses = [405, 500, null, 503, 200];
    $uploads = [];
    Http::fake(function ($request) use (&$statuses, &$uploads, $original) {
        expect($request->method())->toBe('POST');
        expect($request->body())->toContain($original)->not->toContain('sdk-token-test');
        $uploads[] = $request->url();
        $status = array_shift($statuses);
        if ($status === null) {
            return Http::failedConnection('test-secret-network-error');
        }

        return Http::response(vkUploadWallPayload(), $status);
    });

    $calls = [];
    $api = vkUploadSdk([...vkUploadAddresses(5), vkUploadResponse(['response' => [['id' => 123]]])], $calls);
    expect($api->uploadWallPhoto('file://'.$this->source, 42, 'caption'))->toBe(123);
    expect($calls)->toHaveCount(6);
    expect($uploads)->toHaveCount(5)->toBe(array_unique($uploads));
    expect($watermarked)->not->toBeNull();
    expect(file_exists($watermarked))->toBeFalse();
    expect($calls[5]['request']->getUri()->getQuery())->toContain('user_id=42', 'caption=caption', 'hash=test-hash-secret');
});

it('saves a valid wall photo on the first attempt', function (): void {
    Http::fake(['*' => Http::response(vkUploadWallPayload())]);
    $calls = [];
    $api = vkUploadSdk([...vkUploadAddresses(1), vkUploadResponse(['response' => [['id' => 52]]])], $calls);

    expect($api->uploadWallPhoto('file://'.$this->source, 42))->toBe(52);
    expect($calls)->toHaveCount(2);
    Http::assertSentCount(1);
});

it('recodes an empty wall photo response only while there is budget', function (bool $last): void {
    $responses = $last
        ? [...array_fill(0, 4, Http::response([], 500)), Http::response(['photo' => '[]'])]
        : [Http::response(['photo' => '[]']), Http::response([], 500), Http::response(vkUploadWallPayload())];
    $bodies = [];
    Http::fake(function ($request) use (&$responses, &$bodies) {
        $bodies[] = $request->body();

        return array_shift($responses);
    });

    $calls = [];
    $api = vkUploadSdk($last ? vkUploadAddresses(5) : [
        ...vkUploadAddresses(3),
        vkUploadResponse(['response' => [['id' => 52]]]),
    ], $calls);
    expect($api->uploadWallPhoto('file://'.$this->source, 42))->toBe($last ? null : 52);
    expect($bodies)->toHaveCount($last ? 5 : 3);
    expect($bodies[0])->toContain('Content-Type: image/png');
    expect($bodies[1])->toContain($last ? 'Content-Type: image/png' : 'Content-Type: image/jpeg');
    expect($bodies[2])->toContain($last ? 'Content-Type: image/png' : 'Content-Type: image/jpeg');
})->with([false, true]);

it('does not resubmit a wall photo after losing the save response', function (): void {
    $calls = [];
    $api = vkUploadSdk([
        ...vkUploadAddresses(1),
        new ConnectException('timed out test-secret', new Request('POST', 'https://api.vk.com')),
    ], $calls);
    Http::fake(['*' => Http::response(vkUploadWallPayload())]);
    $pending = false;

    $attempt = function () use ($api, &$pending): void {
        $api->withImageContext([
            'before_save' => function () use (&$pending): void {
                $pending = true;
            },
        ], fn () => $api->uploadWallPhoto('file://'.$this->source, 42));
    };
    expect($attempt)->toThrow(VkImageSaveUncertain::class);
    expect($pending)->toBeTrue();
    expect($calls)->toHaveCount(2);
    Http::assertSentCount(1);
});

it('keeps redirects and malformed replies out of save and logs only diagnostics', function (): void {
    $logger = Mockery::spy(Psr\Log\LoggerInterface::class);
    Log::shouldReceive('channel')->with('vk-images')->andReturn($logger);
    Http::fakeSequence()
        ->push('secret-body', 302, ['Location' => 'https://untrusted.example.test/?signature=secret-location'])
        ->push('secret-json', 200)
        ->push(['photo' => '[{"id":123}]'])
        ->push([], 503)
        ->push([], 500);

    $calls = [];
    $api = vkUploadSdk(vkUploadAddresses(5), $calls);
    expect($api->uploadWallPhoto('file://'.$this->source, 42))->toBeNull();
    expect($calls)->toHaveCount(5);
    Http::assertSentCount(5);
    Http::assertNotSent(fn ($request) => $request->method() !== 'POST' || str_contains($request->url(), 'untrusted'));
    $logger->shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        $logged = json_encode([$message, $context], JSON_THROW_ON_ERROR);

        return ($context['http_status'] ?? null) === 302
            && $context['redirect'] === true && $context['host'] === 'upload.example.test'
            && isset($context['sha256']) && ! str_contains($logged, 'secret');
    })->once();
});

it('preserves explicit VK failures without retrying upload', function (int $code): void {
    $calls = [];
    $api = vkUploadSdk(vkUploadAddresses(1), $calls);
    Http::fake(['*' => Http::response(['error' => ['error_code' => $code, 'error_msg' => 'secret-error']])]);

    try {
        $api->uploadWallPhoto('file://'.$this->source, 42);
        test()->fail('Expected VK API exception');
    } catch (VKApiException $e) {
        expect($e->getErrorCode())->toBe($code);
    }
    Http::assertSentCount(1);
})->with([5, 9, 14, 15]);

it('gives a story five attempts and saves only a valid upload result', function (bool $success): void {
    $sequence = Http::fakeSequence()->push([], 405)->push([], 500)->push('broken')->push([], 503);
    $sequence->push($success ? ['response' => ['upload_result' => 'test-upload-result']] : [], 200);
    $calls = [];
    $api = vkUploadSdk($success ? [
        ...vkUploadAddresses(5),
        vkUploadResponse(['response' => ['count' => 1]]),
    ] : vkUploadAddresses(5), $calls);
    $publish = fn () => app(VkStoryPoster::class)->post($api, '42_100', $this->source);

    if ($success) {
        expect($publish())->toBe(['count' => 1]);
        expect($calls[5]['request']->getUri()->getQuery())->toContain('upload_results=test-upload-result');
    } else {
        expect($publish)->toThrow(VkStoryNotSavedException::class);
    }

    expect($calls)->toHaveCount($success ? 6 : 5);
    expect(urldecode($calls[0]['request']->getUri()->getQuery()))->toContain('link_url=https://vk.com/wall42_100', 'link_text=watch');
    Http::assertSentCount(5);
    expect(is_file($this->source))->toBeTrue();
})->with([true, false]);
