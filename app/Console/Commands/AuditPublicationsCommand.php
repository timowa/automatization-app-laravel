<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Monitoring\PublicationAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

final class AuditPublicationsCommand extends Command
{
    protected $signature = 'posting:audit {--from=} {--to=} {--agent=} {--publication=} {--json}';

    protected $description = 'Сверить публикации и подтверждения в базе без отправки и изменения задач';

    public function handle(PublicationAudit $audit): int
    {
        $filter = Validator::make($this->options(), [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'agent' => ['nullable', 'integer', 'min:1'],
            'publication' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($filter->fails() || ($this->option('to') && $this->option('from') > $this->option('to'))) {
            $this->error('Укажите даты в порядке от ранней к поздней в формате ГГГГ-ММ-ДД и положительные номера.');

            return self::INVALID;
        }

        $rows = $audit->rows(
            $this->option('from') ? Carbon::parse($this->option('from'))->startOfDay() : null,
            $this->option('to') ? Carbon::parse($this->option('to'))->startOfDay()->addDay() : null,
            $this->option('agent') ? (int) $this->option('agent') : null,
            $this->option('publication') ? (int) $this->option('publication') : null,
        );
        $totals = ['publications' => 0, 'complete' => 0, 'legacy_confirmed' => 0, 'without_plan_snapshot' => 0,
            'required' => 0, 'confirmed' => 0, 'skipped' => 0, 'cancelled' => 0];
        $review = [];
        foreach ($rows as $row) {
            $totals['publications']++;
            $totals['without_plan_snapshot'] += (int) ! $row['plan_recorded'];
            foreach ($row['counts'] as $name => $count) {
                $totals[$name] += $count;
            }
            if ($row['issues'] === [] && $row['counts']['required'] > 0 && ! $row['counts']['cancelled']) {
                $totals[$row['plan_recorded'] ? 'complete' : 'legacy_confirmed']++;
            } else {
                $review[] = $row;
            }
        }
        $totals['confirmed_ratio'] = $totals['required'] ? $totals['confirmed'] / $totals['required'] : null;
        if ($this->option('json')) {
            $this->line(json_encode(['totals' => $totals, 'review' => $review], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $recorded = $totals['publications'] - $totals['without_plan_snapshot'];
        $this->info("По базе полностью выполнено {$totals['complete']} из {$recorded} сохранённых планов.");
        $this->line("Без плана — {$totals['without_plan_snapshot']} публикаций. Из них все известные действия подтверждены у {$totals['legacy_confirmed']}.");
        $this->line("Всего подтверждено действий {$totals['confirmed']} из {$totals['required']}.");
        foreach ($review as $row) {
            $this->line("№{$row['publication_id']} · {$row['channel']} · снимок {$row['offer_id']} · актуальный {$row['latest_offer_id']} · агент {$row['agent_id']}");
            foreach ($row['issues'] as $issue) {
                $this->line('  '.($issue['task_id'] ?? '—').' '.($issue['type'] ?? '—').' '.$issue['reason']
                    .(isset($issue['blocked_by']) ? ' ← №'.$issue['blocked_by'] : ''));
            }
        }
        $this->line('Внешняя отправка не проверялась. Для подробностей используйте --json.');

        return self::SUCCESS;
    }
}
