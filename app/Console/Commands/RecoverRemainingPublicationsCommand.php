<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RecoverRemainingPublications;
use DomainException;
use Illuminate\Console\Command;
use Throwable;

final class RecoverRemainingPublicationsCommand extends Command
{
    protected $signature = 'posting:review-december
        {--publication= : Одна публикация из сверки 19 декабря}
        {--post= : skip, send или номер найденного поста ОК}
        {--moment= : skip или send}
        {--profile= : Проверенный номер профиля ОК}
        {--story= : skip или будущая дата ГГГГ-ММ-ДД}
        {--products= : skip или группа:missing,группа:номер_товара}
        {--verified : Подтверждена проверка на площадке, включая список исходных групп и материалы}
        {--apply : Применить решения по одной публикации}
        {--confirm= : Код предпросмотра}';

    protected $description = 'Сверка 11 задач за декабрь 2026 года. По умолчанию только просмотр в JSON';

    public function handle(RecoverRemainingPublications $action): int
    {
        $id = $this->option('publication');
        $apply = $this->option('apply');
        $confirmation = $this->option('confirm');
        if (($this->input->hasParameterOption('--publication') && ! preg_match('/^[1-9]\d*$/D', (string) $id))
            || ($apply && (! $this->option('verified') || ! preg_match('/^[0-9a-f]{64}$/D', (string) $confirmation)))
            || (! $apply && $this->input->hasParameterOption('--confirm'))) {
            $this->error('Проверьте номер публикации. Для применения нужны --apply, --verified и --confirm с кодом просмотра.');

            return self::INVALID;
        }
        $choices = [];
        foreach (['post', 'moment', 'profile', 'story', 'products'] as $name) {
            if ($this->input->hasParameterOption('--'.$name)) {
                $choices[$name] = (string) $this->option($name);
            }
        }
        try {
            $result = $action->execute($id !== null ? (int) $id : null, $choices, $apply ? $confirmation : null);
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (DomainException $e) {
            $this->error($e->getMessage());
        } catch (Throwable $e) {
            $this->error('Не удалось проверить или записать решения. '.class_basename($e));
        }

        return self::FAILURE;
    }
}
