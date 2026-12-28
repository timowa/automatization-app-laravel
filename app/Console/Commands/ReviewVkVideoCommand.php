<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Models\PublicationTask;
use App\Scenarios\TaskDispatcher;
use App\Services\Vk\Video\VkVideoSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReviewVkVideoCommand extends Command
{
    protected $signature = 'vk:review-video {id}
        {--recheck : Повторить только проверку уже начатой передачи}
        {--resume-reserved : Возобновить передачу по сохранённому адресу без создания новой записи}';

    protected $description = 'Показать безопасные сведения о загрузке видеозаписи';

    public function handle(VkVideoSettings $settings, TaskDispatcher $dispatcher): int
    {
        $id = (int) $this->argument('id');
        if ($this->option('recheck')) {
            if (! $settings->get()['upload_enabled'] || DB::table('vk_video_uploads')->where('id', $id)
                ->where('phase', 'review')->whereNotNull('video_id')->whereNotNull('confirm_until')
                ->whereNull('lease_token')->where('error_code', '!=', 'privacy_unconfirmed')
                ->update([
                    'phase' => 'transferring',
                    'next_at' => now(),
                    'confirm_until' => now()->addHours(2),

                    'updated_at' => now(),
                ]) !== 1) {
                $this->error('Повторная сверка недоступна на этом этапе.');

                return self::FAILURE;
            }
        }

        if ($this->option('resume-reserved')) {
            if (! $settings->get()['upload_enabled'] || DB::table('vk_video_uploads')->where('id', $id)
                ->where('phase', 'review')->where('error_code', 'upload_host_not_trusted')
                ->whereNotNull('video_id')->whereNotNull('upload_url')->whereNull('confirm_until')
                ->whereNull('lease_token')->update([
                    'phase' => 'reserved',
                    'next_at' => now(),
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
        if ($this->option('recheck') || $this->option('resume-reserved')) {
            PublicationTask::where('type', PublicationTaskType::VK_UPLOAD_VIDEO)
                ->where('result->upload_id', $id)->where('status', PublicationTaskStatus::FAILED)
                ->eachById(function (PublicationTask $task) use ($dispatcher): void {
                    $task->update(['status' => PublicationTaskStatus::WAITING, 'error' => null]);
                    $dispatcher->dispatch($task->publication_id);
                });
        }
        $this->table($columns, [array_values((array) $work)]);

        return self::SUCCESS;
    }
}
