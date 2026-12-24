<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReviewVkVideoCommand extends Command
{
    protected $signature = 'vk:review-video {id}
        {--recheck : Повторить только проверку уже начатой передачи}
        {--resume-reserved : Возобновить передачу по сохранённому адресу без создания новой записи}';

    protected $description = 'Показать безопасные сведения о загрузке видеозаписи';

    public function handle(): int
    {
        $id = (int) $this->argument('id');
        if ($this->option('recheck')) {
            if (! config('vk-video.enabled') || DB::table('vk_video_uploads')->where('id', $id)
                ->where('phase', 'review')->whereNotNull('video_id')->whereNotNull('confirm_until')
                ->whereNull('lease_token')->where('error_code', '!=', 'privacy_unconfirmed')
                ->update([
                    'phase' => 'transferring',
                    'next_at' => now(),
                    'confirm_until' => now()->addHours(2),
                    'queued_until' => null,
                    'updated_at' => now(),
                ]) !== 1) {
                $this->error('Повторная сверка недоступна на этом этапе.');

                return self::FAILURE;
            }
        }

        if ($this->option('resume-reserved')) {
            if (! config('vk-video.enabled') || DB::table('vk_video_uploads')->where('id', $id)
                ->where('phase', 'review')->where('error_code', 'upload_host_not_trusted')
                ->whereNotNull('video_id')->whereNotNull('upload_url')->whereNull('confirm_until')
                ->whereNull('lease_token')->update([
                    'phase' => 'reserved',
                    'next_at' => now(),
                    'queued_until' => null,
                    'updated_at' => now(),
                ]) !== 1) {
                $this->error('Возобновление передачи недоступно на этом этапе.');

                return self::FAILURE;
            }
        }

        $columns = ['id', 'agent_id', 'owner_id', 'video_id', 'phase', 'error_code', 'attempts', 'next_at', 'confirmed_at'];
        $work = DB::table('vk_video_uploads')->where('id', $id)->first($columns);
        if ($work === null) {
            $this->error('Загрузка не найдена.');

            return self::FAILURE;
        }
        $this->table($columns, [array_values((array) $work)]);

        return self::SUCCESS;
    }
}
