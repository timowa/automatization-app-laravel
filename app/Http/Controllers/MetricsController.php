<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Monitoring\MetricsExporter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class MetricsController extends Controller
{
    public function __invoke(Request $request, MetricsExporter $exporter): Response
    {
        $headers = ['Cache-Control' => 'no-store, private'];
        $token = config('metrics.token');
        if (! is_string($token) || trim($token) === '') {
            return response('', 404, $headers);
        }

        if (! hash_equals('Bearer '.$token, (string) $request->header('Authorization'))) {
            return response('', 401, $headers + ['WWW-Authenticate' => 'Bearer']);
        }

        return response($exporter->render(), 200, $headers + [
            'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        ]);
    }
}
