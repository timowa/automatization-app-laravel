<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\CancelDecemberTasks;
use DomainException;
use Illuminate\Console\Command;
use Throwable;

final class CancelDecemberTasksCommand extends Command
{
    protected $signature = 'posting:cancel-december
        {--publication= : Номер одной публикации из сверки 18 декабря 2026 года}
        {--apply : Применить отмену по коду предпросмотра}
        {--confirm= : Код предпросмотра с тем же набором публикаций}
        {--json : Вывести результат в JSON}';

    protected $description = 'Проверить отмену 151 устаревшей задачи без публикации. По умолчанию только просмотр';

    public function handle(CancelDecemberTasks $action): int
    {
        $id = $this->option('publication');
        $code = $this->option('confirm');
        if ($this->input->hasParameterOption('--publication') && ! preg_match('/^[1-9]\d*$/D', (string) $id)) {
            return $this->failSafely('Укажите положительный номер публикации.', self::INVALID);
        }
        if ($this->option('apply') ? ! preg_match('/^[a-f0-9]{64}$/D', (string) $code)
            : $this->input->hasParameterOption('--confirm')) {
            return $this->failSafely('Для применения нужны одновременно --apply и --confirm с кодом предпросмотра.', self::INVALID);
        }

        try {
            $result = $action->execute($id === null ? null : (int) $id, $this->option('apply') ? $code : null);
        } catch (DomainException $e) {
            return $this->failSafely($e->getMessage(), self::FAILURE);
        } catch (Throwable $e) {
            // Исключение SQL может содержать значения исходных ошибок и персональные данные.
            return $this->failSafely('Сбой проверки или записи. Проверьте миграции и повторите просмотр. '.class_basename($e), self::FAILURE);
        }

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->info($this->option('apply') ? 'Обработка завершена.' : 'Предпросмотр. Изменений нет.');
        foreach (collect($result['tasks'])->groupBy('publication_id') as $id => $items) {
            $this->line("Публикация №{$id}, снимок №{$items->first()['offer_id']}. ".$items->first()['reason']);
            foreach ($items as $item) {
                $this->line("  №{$item['task_id']} {$item['type']} {$item['previous_status']} → cancelled"
                    .($item['dependent_task_id'] ? " (после №{$item['dependent_task_id']})" : ''));
            }
        }
        $this->info("Выбрано {$result['selected']}, уже отменено {$result['already_cancelled']}, к отмене {$result['would_cancel']}, изменено {$result['changed']}.");
        if ($result['confirmation']) {
            $this->line("Код предпросмотра — {$result['confirmation']}");
        }

        return self::SUCCESS;
    }

    private function failSafely(string $message, int $exitCode): int
    {
        if ($this->option('json')) {
            $this->line(json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->error($message);
        }

        return $exitCode;
    }
}
