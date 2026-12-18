<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Monitoring\PublicationObserver;
use App\Services\Monitoring\WebhookCounters;
use App\Services\Monitoring\WebhookJournal;
use ArrayObject;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class MonitorWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('metrics.token', '') !== '') {
            $request->attributes->set('monitoring.start', hrtime(true));
            $request->attributes->set(PublicationObserver::OFFERS, new ArrayObject);
            $request->attributes->set(WebhookJournal::VALIDATION, new ArrayObject);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $start = $request->attributes->get('monitoring.start');
        if ($start === null) {
            return;
        }

        $duration = (hrtime(true) - $start) / 1e6;
        $status = $response->getStatusCode();
        $offers = $request->attributes->get(PublicationObserver::OFFERS)->getArrayCopy();

        try {
            app(WebhookCounters::class)->record($status, $offers);
        } catch (Throwable) {
            // Журнал остаётся доступен и без файла счётчиков.
        }

        try {
            app(WebhookJournal::class)->record($request, $status, $duration, $offers);
        } catch (Throwable) {
            // Завершение запроса не зависит от доступности журнала.
        }
    }
}
