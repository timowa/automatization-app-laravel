<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\Enums\PostingChannel;
use App\Models\Agent;
use App\Models\OkAccount;
use App\Services\Posting\ChannelGroupDirectory;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;
use Timowae\OkSdk\Auth\OAuthClient;
use Timowae\OkSdk\Exception\SdkException;
use Timowae\OkSdk\RestClient;
use Timowae\OkSdk\RestCredentials;

class AgentOkAuthorization
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly ChannelGroupDirectory $groups = new ChannelGroupDirectory,
    ) {}

    public function isConfigured(): bool
    {
        return filled(config('services.ok.app_id'))
            && filled(config('services.ok.app_key'))
            && filled(config('services.ok.app_secret'));
    }

    public function authorizationUrl(#[SensitiveParameter] string $state): string
    {
        $permissions = ['VALUABLE_ACCESS', 'PHOTO_CONTENT', 'PUBLISH_TO_STREAM', 'LIKE', 'VIDEO_CONTENT'];
        if ($this->groups->hasGroups(PostingChannel::OK)) {
            $permissions[] = 'GROUP_CONTENT';
        }

        return $this->client()->authorizationUrl($state, $permissions);
    }

    public function connect(
        Agent $agent,
        #[SensitiveParameter] array $callback,
        #[SensitiveParameter] string $state,
    ): void {
        $tokens = $this->client()->exchangeCallback($callback, $state);

        $agent->okAccount()->updateOrCreate([], [
            'denied_actions' => null,
            'profile_id' => $this->fetchProfileId($tokens->accessToken()),
            'access_token' => $tokens->accessToken(),
            'refresh_token' => $tokens->refreshToken(),
            'expires_at' => $tokens->expiresIn === null ? null : now()->addSeconds($tokens->expiresIn),
        ]);
    }

    public function publishingClient(OkAccount $account): RestClient
    {
        if ($account->expires_at?->isPast() && filled($account->refresh_token)) {
            $tokens = $this->client()->refresh($account->refresh_token);
            $account->update([
                'access_token' => $tokens->accessToken(),
                'refresh_token' => $tokens->refreshToken(),
                'expires_at' => $tokens->expiresIn === null ? null : now()->addSeconds($tokens->expiresIn),
            ]);
        }

        return $this->restClient($account->access_token);
    }

    private function restClient(#[SensitiveParameter] string $accessToken): RestClient
    {
        $factory = new HttpFactory;

        return new RestClient(
            RestCredentials::accessToken(
                (string) config('services.ok.app_key'),
                (string) config('services.ok.app_secret'),
                $accessToken,
            ),
            $this->http,
            $factory,
            $factory,
        );
    }

    private function fetchProfileId(#[SensitiveParameter] string $accessToken): ?string
    {
        try {
            return $this->restClient($accessToken)->getCurrentUser(['UID'])->uid();
        } catch (SdkException) {
            return null;
        }
    }

    private function client(): OAuthClient
    {
        $redirectUri = config('services.ok.redirect_uri')
            ?: rtrim((string) config('app.url'), '/').route('agents.ok.callback', absolute: false);

        return new OAuthClient(
            (string) config('services.ok.app_id'),
            (string) config('services.ok.app_key'),
            (string) config('services.ok.app_secret'),
            $redirectUri,
            $this->http,
            new HttpFactory,
        );
    }
}
