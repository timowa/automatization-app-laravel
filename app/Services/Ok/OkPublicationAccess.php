<?php

declare(strict_types=1);

namespace App\Services\Ok;

use App\Models\OkAccount;
use App\Models\PublicationTask;
use Illuminate\Support\Facades\DB;
use Timowae\OkSdk\Exception\ApiException;

final class OkPublicationAccess
{
    public const RECONNECT = 'Нет доступа к действию. Агенту нужно заново подключить Одноклассники.';

    public function reason(PublicationTask $task): ?string
    {
        $account = $task->publication->offer->agent?->okAccount;
        if (! $account || blank($account->access_token)
            || ($account->expires_at?->isPast() && blank($account->refresh_token))) {
            return self::RECONNECT;
        }
        $denied = $account->denied_actions ?? [];

        return in_array('*', $denied, true) || in_array($this->key($task), $denied, true)
            ? self::RECONNECT : null;
    }

    public function record(PublicationTask $task, ApiException $error): ?string
    {
        if (! $error->isPermissionDenied() && ! $error->isSessionExpired()) {
            return null;
        }
        $account = $task->publication->offer->agent?->okAccount;
        if ($account) {
            $key = $error->isSessionExpired() ? '*' : $this->key($task);
            DB::transaction(static function () use ($account, $key): void {
                $current = OkAccount::lockForUpdate()->find($account->id);
                // Запоздалый ответ по старому подключению не должен блокировать новое.
                if ($current && $current->getRawOriginal('access_token') === $account->getRawOriginal('access_token')) {
                    $current->update(['denied_actions' => array_values(array_unique([...($current->denied_actions ?? []), $key]))]);
                }
            });
        }

        return self::RECONNECT;
    }

    private function key(PublicationTask $task): string
    {
        return $task->operation.'@'.$task->destination;
    }
}
