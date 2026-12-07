<?php

namespace App\Console\Commands;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\JobResolver;
use App\Models\PublicationTask;
use App\Services\Posting\VkPostingGate;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('publication:task-repeat {taskId}')]
#[Description('Command description')]
class PublicationTaskRepeat extends Command
{
    protected $signature = 'publication:task-repeat';
    protected $description = 'Повторение выполнения задания публикации';
    /**
     * Execute the console command.
     */
    public function handle(
        JobResolver $jobResolver,
        VkPostingGate $gate,
    )
    {
        return DB::transaction(function () use ($jobResolver, $gate): int {
            $task = PublicationTask::lockForUpdate()->findOrFail($this->argument('taskId'));
            if ($task->status === PublicationTaskStatus::SUCCESS) {
                $this->info('Задача уже выполнена');

                return self::SUCCESS;
            }

            if ($task->status !== PublicationTaskStatus::FAILED) {
                $this->error('Повтор доступен для задачи с ошибкой');

                return self::FAILURE;
            }

            if (($reason = $gate->reason($task)) !== null) {
                $this->error($reason);

                return self::FAILURE;
            }

            $this->info("Повторяем task #{$task->id}");
            $task->update(['status' => PublicationTaskStatus::QUEUED, 'error' => null]);
            $job = $jobResolver->resolve($task->type);
            Bus::dispatch((new $job($task->id))->beforeCommit());
            $this->info("Task #{$task->id} поставлен в очередь");

            return self::SUCCESS;
        });
    }
}
