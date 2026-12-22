<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\PublicationTaskStatus;
use App\Exceptions\NotFoundException;
use App\Jobs\Concerns\MarksPublicationTaskFailedOnJobFailure;
use App\Models\PublicationTask;
use App\Models\VkLoopStory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class EndVkLoopStoryJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use MarksPublicationTaskFailedOnJobFailure;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public function __construct(
        private readonly int $taskId
    ) {}

    public function handle(): void
    {
        $task = PublicationTask::findOrFail($this->taskId);

        if ($task->status !== PublicationTaskStatus::QUEUED) {
            return;
        }

        try {
            $task->update(['status' => PublicationTaskStatus::PROCESSING]);

            $offer = $task->publication?->offer;
            if (! $offer) {
                throw new NotFoundException('Оффер не найден');
            }

            // Запоздалое завершение не должно выключать новый цикл после возврата в продажу.
            $offerIds = DB::table('offers')
                ->where('code', $offer->code)
                ->where('id', '<=', $offer->id)
                ->select('id');

            VkLoopStory::query()
                ->whereIn('offer_id', $offerIds)
                ->where('is_active', true)
                ->update(['is_active' => false, 'next_attempt_at' => null]);

            $task->update(['status' => PublicationTaskStatus::SUCCESS, 'error' => null]);

            Log::channel('job')->info('Loop-история по офферу остановлена', [
                'offer_id' => $offer->id,
                'code' => $offer->code,
            ]);
        } catch (\Throwable $e) {
            $task->update(['status' => PublicationTaskStatus::FAILED, 'error' => $e->getMessage()]);
            Log::channel($task->type->logChannel())->error($e->getMessage(), [
                'exception' => $e,
                'task_id' => $this->taskId,
            ]);
            Log::channel('job')->warning('Ошибка остановки loop-истории по офферу', ['task_id' => $this->taskId]);
        }
    }
}
