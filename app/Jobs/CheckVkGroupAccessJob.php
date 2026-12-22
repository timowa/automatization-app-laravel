<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Agent;
use App\Services\Posting\ChannelGroupDirectory;
use App\Services\Vk\VkApiService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class CheckVkGroupAccessJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $agentId, public readonly string $checkId) {}

    public static function key(int $agentId, string $checkId): string
    {
        return "vk-group-check:{$agentId}:{$checkId}";
    }

    public function handle(VkApiService $api, ChannelGroupDirectory $directory): void
    {
        $key = self::key($this->agentId, $this->checkId);
        $message = 'Не удалось получить список групп ВКонтакте. Попробуйте ещё раз.';
        try {
            $user = Agent::find($this->agentId)?->vkUser;
            if (! $user || ! $user->is_token_available || blank($user->getToken()) || (int) $user->vk_user_id <= 0) {
                $message = 'Агенту нужно заново подключить ВКонтакте.';
                throw new \RuntimeException($message);
            }

            $api->setToken($user->getToken());
            $groups = $api->groupAvailability((int) $user->vk_user_id, array_column($directory->vkGroups(), 'id'));
            $result = ['status' => 'done', 'groups' => $groups];
        } catch (Throwable $e) {
            Log::channel('vk-api')->warning('Ошибка проверки доступности групп', [
                'agent_id' => $this->agentId,
                'error_type' => $e::class,
                'error_code' => $e->getCode(),
            ]);
            $result = ['status' => 'failed', 'message' => $message];
        }

        Cache::put($key, $result, 300);
    }
}
