<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

final class ServerMetrics
{
    public function collect(PrometheusText $metrics): void
    {
        $loads = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        foreach ($loads ?: [] as $index => $load) {
            $metrics->add('system_load'.[1, 5, 15][$index], 'System load average as seen by PHP.', $load);
        }

        $stat = $this->read('/proc/stat');
        if (preg_match('/^cpu\s+(.+)$/m', $stat, $match)) {
            $metrics->add('system_cpu_cores', 'Logical processors visible in procfs.', preg_match_all('/^cpu\d+ /m', $stat));
            $ticks = preg_split('/\s+/', trim($match[1]));
            // guest и guest_nice уже входят в user и nice.
            foreach (['user', 'nice', 'system', 'idle', 'iowait', 'irq', 'softirq', 'steal'] as $index => $mode) {
                if (isset($ticks[$index])) {
                    $metrics->add('system_cpu_ticks_total', 'Aggregate CPU ticks visible in procfs by mode.', (int) $ticks[$index], compact('mode'));
                }
            }
        }

        foreach (['size' => @disk_total_space(storage_path()), 'free' => @disk_free_space(storage_path())] as $kind => $bytes) {
            if ($bytes !== false) {
                $metrics->add("storage_{$kind}_bytes", 'Capacity or free space on the Laravel storage filesystem.', $bytes);
            }
        }

        $uptime = $this->read('/proc/uptime');
        $seconds = explode(' ', $uptime)[0];
        if (is_numeric($seconds)) {
            $metrics->add('system_uptime_seconds', 'Uptime visible in procfs.', (float) $seconds);
        }

        $memory = $this->read('/proc/meminfo');
        foreach (['MemTotal' => 'memory_size', 'MemAvailable' => 'memory_available', 'SwapTotal' => 'swap_size', 'SwapFree' => 'swap_free'] as $field => $name) {
            if (preg_match("/^{$field}:\\s+(\\d+) kB/m", $memory, $match)) {
                $metrics->add("system_{$name}_bytes", "Linux $field visible in procfs.", (int) $match[1] * 1024);
            }
        }

        // cgroup v2 отражает группу PHP-FPM, а не все контейнеры сервера.
        foreach (['current' => 'usage', 'max' => 'limit'] as $file => $name) {
            $bytes = $this->read('/sys/fs/cgroup/memory.'.$file);
            if (is_numeric($bytes)) {
                $metrics->add("cgroup_memory_{$name}_bytes", "Application cgroup memory $name.", (int) $bytes);
            }
        }
        $memoryStat = $this->read('/sys/fs/cgroup/memory.stat');
        foreach (['anon', 'file', 'kernel'] as $field) {
            if (preg_match("/^{$field}\s+(\d+)$/m", $memoryStat, $match)) {
                $metrics->add("cgroup_memory_{$field}_bytes", "Container memory attributed to $field.", (int) $match[1]);
            }
        }
        if (PHP_SAPI === 'fpm-fcgi' && ($processes = glob('/proc/[0-9]*/comm'))) {
            $workers = array_filter($processes, fn (string $path): bool => str_starts_with($this->read($path), 'php-fpm'));
            $metrics->add('fpm_processes', 'PHP-FPM processes including master.', count($workers));
        }
        $cpu = $this->read('/sys/fs/cgroup/cpu.stat');
        foreach (['usage', 'throttled'] as $name) {
            if (preg_match("/^{$name}_usec (\\d+)/m", $cpu, $match)) {
                $metrics->add("cgroup_cpu_{$name}_seconds_total", "Application cgroup CPU $name time.", (int) $match[1] / 1e6);
            }
        }
        $limit = explode(' ', $this->read('/sys/fs/cgroup/cpu.max'));
        if (is_numeric($limit[0]) && (int) ($limit[1] ?? 0) > 0) {
            $metrics->add('cgroup_cpu_limit_cores', 'Application cgroup CPU quota in cores.', (int) $limit[0] / (int) $limit[1]);
        }

        $devices = $this->read('/proc/net/dev');
        if ($devices !== '') {
            $rx = $tx = 0;
            foreach (explode("\n", $devices) as $line) {
                $parts = explode(':', $line, 2);
                if (isset($parts[1]) && trim($parts[0]) !== 'lo') {
                    $fields = preg_split('/\s+/', trim($parts[1]));
                    $rx += (int) $fields[0];
                    $tx += (int) $fields[8];
                }
            }
            $metrics->add('network_receive_bytes_total', 'Bytes received in the application network namespace excluding loopback.', $rx);
            $metrics->add('network_transmit_bytes_total', 'Bytes sent in the application network namespace excluding loopback.', $tx);
        }
    }

    private function read(string $path): string
    {
        return trim((string) @file_get_contents($path));
    }
}
