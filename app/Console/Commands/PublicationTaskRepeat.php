<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RetryPublicationTask;
use DomainException;
use Illuminate\Console\Command;

final class PublicationTaskRepeat extends Command
{
    protected $signature = 'publication:task-repeat {taskId}';

    protected $description = 'Повторение выполнения задания публикации';

    public function handle(RetryPublicationTask $retry): int
    {
        try {
            $task = $retry->execute((int) $this->argument('taskId'));
        } catch (DomainException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        if ($task === null) {
            $this->info('Задача уже выполнена');

            return self::SUCCESS;
        }
        $this->info("Задача №{$task->id} поставлена в очередь");

        return self::SUCCESS;
    }
}
