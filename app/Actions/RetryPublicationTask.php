<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PublicationTaskStatus;
use App\Enums\PublicationTaskType;
use App\Helpers\JobResolver;
use App\Models\PublicationTask;
use App\Services\Posting\PostingTaskGate;
use App\Services\Vk\Video\RegisterVkVideoSources;
use DomainException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

final readonly class RetryPublicationTask
{
    public function __construct(
        private JobResolver $jobs,
        private PostingTaskGate $gate,
        private RegisterVkVideoSources $videos,
    ) {}

    /** При групповом повторе диспетчер упорядочит видео после возврата всех задач в waiting. */
    public function execute(int $id, bool $batch = false): ?PublicationTask
    {
        return DB::transaction(function () use ($id, $batch): ?PublicationTask {
            $task = PublicationTask::lockForUpdate()->findOrFail($id);
            if ($task->status === PublicationTaskStatus::SUCCESS || ($batch && $task->status !== PublicationTaskStatus::FAILED)) {
                return null;
            }
            if ($task->status !== PublicationTaskStatus::FAILED) {
                throw new DomainException('Повтор доступен для задачи с ошибкой');
            }
            if (($reason = $this->gate->reason($task, includeVideoOrder: ! $batch)) !== null) {
                throw new DomainException($reason);
            }

            if ($task->type === PublicationTaskType::VK_UPLOAD_VIDEO) {
                $this->videos->resumeFailed((int) $task->result['upload_id']);
            }
            if ($batch && $task->type->uploadsVideo()) {
                $task->update(['status' => PublicationTaskStatus::WAITING, 'error' => null]);

                return $task;
            }
            $task->update(['status' => PublicationTaskStatus::QUEUED, 'error' => null]);
            $job = $this->jobs->resolve($task->type);
            Bus::dispatch((new $job($task->id))->beforeCommit());

            return $task;
        });
    }
}
