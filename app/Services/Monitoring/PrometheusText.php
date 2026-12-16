<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

/** Имена, описания и метки задаются сборщиками, без свободного текста из запросов и БД. */
final class PrometheusText
{
    /** @var array<string, string> */
    private array $families = [];

    /** @param array<string, string> $labels */
    public function add(string $name, string $help, int|float $value, array $labels = []): void
    {
        $name = 'vk19_'.$name;
        $type = str_ends_with($name, '_total') ? 'counter' : 'gauge';
        $this->families[$name] ??= "# HELP $name $help\n# TYPE $name $type\n";

        $pairs = [];
        foreach ($labels as $key => $label) {
            $pairs[] = $key.'="'.addcslashes($label, "\\\n\"").'"';
        }

        $suffix = $pairs === [] ? '' : '{'.implode(',', $pairs).'}';
        $this->families[$name] .= "$name$suffix $value\n";
    }

    public function render(): string
    {
        return implode('', $this->families);
    }
}
