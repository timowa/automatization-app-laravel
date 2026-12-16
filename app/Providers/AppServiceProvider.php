<?php

namespace App\Providers;

use App\Logging\OperationContext;
use App\Services\ChangelogService;
use App\Services\Monitoring\PublicationObserver;
use App\Services\Ok\AgentOkAuthorization;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Client\ClientInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ChangelogService::class);
        $this->app->when(AgentOkAuthorization::class)
            ->needs(ClientInterface::class)
            ->give(fn (): Client => new Client(['connect_timeout' => 5, 'timeout' => 10]));
        $this->app->singleton(OperationContext::class);
        $this->app->make(OperationContext::class)->registerJobBoundary();
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->app->make(OperationContext::class)->registerRuntimeListeners();

        if (config('metrics.token', '') !== '') {
            PublicationObserver::register();
        }

        View::composer('layout', function ($view): void {
            $changelog = app(ChangelogService::class);

            $view->with([
                'productVersion' => $changelog->currentLabel(),
                'recentReleases' => $changelog->latest(4),
                'showVersionNewBadge' => $changelog->shouldShowNewBadge(),
            ]);
        });
    }
}
