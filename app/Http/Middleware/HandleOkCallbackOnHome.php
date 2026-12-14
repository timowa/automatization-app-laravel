<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\AgentOkController;
use App\Services\Ok\AgentOkAuthorization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HandleOkCallbackOnHome
{
    public function handle(Request $request, Closure $next): Response
    {
        if (
            $request->session()->has(AgentOkController::SESSION_KEY)
            && $request->query->has('state')
            && ($request->query->has('code') || $request->query->has('error'))
        ) {
            return app(AgentOkController::class)->callback($request, app(AgentOkAuthorization::class));
        }

        return $next($request);
    }
}
