<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\GetMessageStatisticsAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class MessageStatisticsController
{
    public function __invoke(int $agent, GetMessageStatisticsAction $statistics): JsonResponse
    {
        abort_unless(DB::table('agents')->where('id', $agent)->exists(), 404);

        return response()->json($statistics->execute($agent))->header('Cache-Control', 'private, no-store');
    }
}
