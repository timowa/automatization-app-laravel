<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Vk\VkApiService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DailyReportCommand extends Command
{
    protected $signature = 'vk:daily-report';
    protected $description = 'Ежедневный отчёт о работе системы';

    public function handle(VkApiService $vkApi): int
    {
        $token = filled(config('vk.notify_group_token'));
        $recipients = filled(config('vk.notify_peer_ids'));
        if (! $token && ! $recipients) {
            $this->info('Отправка ежедневного отчёта отключена.');

            return self::SUCCESS;
        }
        if (! $token || ! $recipients) {
            $this->error('Настройки отправки ежедневного отчёта заполнены не полностью.');
            Log::channel('vk-notifications')->warning('Неполная настройка ежедневного отчёта');

            return self::FAILURE;
        }

        $offersCount = DB::table('offers')->where('created_at', '>=', now()->subDay())->count();
        $postsCount = DB::table('vk_posts')->where('posted_at', '>=', now()->subDay())->count();
        $errorsCount = DB::table('publication_tasks')->where('status', 'failed')->where('updated_at', '>=', now()->subDay())->count();

        $text = "Отчёт за " . now()->format('d.m.Y') . "\n"
            . "Создано офферов: {$offersCount}\n"
            . "Опубликовано постов: {$postsCount}\n"
            . "Ошибок в задачах: {$errorsCount}";

        try {
            $vkApi->sendTechMessage($text);
            Log::channel('job')->info('VK: Ежедневный отчёт отправлен');
        } catch (\Throwable $e) {
            Log::channel('vk-notifications')->error('Не удалось отправить отчёт', ['error_type' => $e::class, 'exception' => $e]);
            Log::channel('job')->warning('VK: Ошибка отправки ежедневного отчёта');
            $this->error('Не удалось отправить ежедневный отчёт.');

            return self::FAILURE;
        }

        $this->info('Ежедневный отчёт отправлен');
        return self::SUCCESS;
    }
}
