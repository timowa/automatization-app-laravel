<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\CheckVkGroupAccessJob;
use App\Models\Agent;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

final class AgentVkGroupCheckController
{
    public function store(Agent $agent): JsonResponse
    {
        $id = (string) Str::uuid();
        Cache::put(CheckVkGroupAccessJob::key($agent->id, $id), ['status' => 'pending'], 300);
        CheckVkGroupAccessJob::dispatch($agent->id, $id)->onConnection('background');

        return response()->json(['id' => $id], 202);
    }

    public function show(int $agent, string $check): JsonResponse
    {
        $result = Cache::get(CheckVkGroupAccessJob::key($agent, $check));
        abort_if($result === null, 404, 'Срок проверки истёк. Запустите её ещё раз.');

        return response()->json($result)->header('Cache-Control', 'no-store');
    }
}
