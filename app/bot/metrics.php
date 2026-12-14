<?php

trait BotMetrics
{
    // Linux diskstats counts 512-byte sectors. Exclude partitions and logical
    // devices to avoid counting the same traffic twice.
    public static function diskCounters(array $lines): array
    {
        $disks = [];
        foreach ($lines as $line) {
            $f = preg_split('/\s+/', trim($line));
            if (isset($f[12]) && preg_match('/^(?:(?:sd|vd|xvd|hd)[a-z]+|nvme\d+n\d+|mmcblk\d+)$/D', $f[2])) {
                $disks[$f[2]] = [(int) $f[5] + (int) $f[9], (int) $f[12]];
            }
        }
        return $disks;
    }

    private function counters(): array
    {
        $stat = (string) @file_get_contents('/proc/stat', false, null, 0, 256);
        $cpu = array_map('intval', array_slice(preg_split('/\s+/', trim($stat)), 1, 8));
        return [hrtime(true), array_sum($cpu), ($cpu[3] ?? 0) + ($cpu[4] ?? 0),
            self::diskCounters(@file('/proc/diskstats') ?: []), $cpu[4] ?? null];
    }

    public static function usageDelta(array $a, array $b): array
    {
        $duration = ($b[0] - $a[0]) / 1e9;
        $ticks = $b[1] - $a[1];
        $cpu = $ticks > 0 ? round(100 * (1 - ($b[2] - $a[2]) / $ticks)) : null;
        $wait = $ticks > 0 && isset($a[4], $b[4]) ? (int) round(100 * ($b[4] - $a[4]) / $ticks) : null;
        $sectors = $busy = $count = 0;
        foreach (array_intersect_key($b[3], $a[3]) as $name => [$s, $ms]) {
            if ($s >= $a[3][$name][0] && $ms >= $a[3][$name][1] && $duration > 0) {
                $sectors += $s - $a[3][$name][0];
                $busy += $ms - $a[3][$name][1];
                $count++;
            }
        }
        return [
            'cpu' => $cpu === null ? null : max(0, min(100, (int) $cpu)),
            'iowait' => $wait === null ? null : max(0, min(100, $wait)),
            'io' => $count ? round($sectors / 2048 / $duration, 1) : null,
            'busy' => $count ? min(100, (int) round($busy / ($duration * 10 * $count))) : null,
        ];
    }

    public function serverMetrics(): array
    {
        $a = $this->counters();
        usleep(300000);
        $m = self::usageDelta($a, $this->counters());
        $mem = (string) @file_get_contents('/proc/meminfo');
        $m['ramTotal'] = preg_match('/^MemTotal:\s+(\d+)/m', $mem, $total) ? (int) $total[1] * 1024 : null;
        $m['ramUsed'] = $m['ram'] = null;
        if ($m['ramTotal'] && (preg_match('/^MemAvailable:\s+(\d+)/m', $mem, $free)
            || preg_match('/^MemFree:\s+(\d+)/m', $mem, $free))) {
            $m['ramUsed'] = max(0, $m['ramTotal'] - (int) $free[1] * 1024);
            $m['ram'] = (int) round(100 * $m['ramUsed'] / $m['ramTotal']);
        }
        $load = (string) @file_get_contents('/proc/loadavg');
        $m['load'] = preg_match('/^([0-9.]+)\s/', $load, $match) ? (float) $match[1] : null;
        $size = @disk_total_space(BOT_DATA);
        $left = @disk_free_space(BOT_DATA);
        $m['disk'] = $size && $left !== false ? (int) round(100 * (1 - $left / $size)) : null;
        $m['diskFree'] = $left !== false ? $left : null;
        $m['free'] = $left !== false ? round($left / 1073741824, 1) : null;
        $m['ts'] = time();
        return $m;
    }

    private static function metricSize(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }
        return round($bytes, $i > 1 ? 1 : 0) . $units[$i];
    }

    public function metricsText(array $m): string
    {
        $indicator = function (string $key) use ($m): string {
            if ($key === 'busy' && ($m['iowait'] ?? 0) >= 30) {
                return $this->i18n('off');
            }
            return isset($m[$key]) ? $this->i18n($m[$key] >= 90 ? 'off' : 'on') : '⚪';
        };
        $pct = fn($key) => isset($m[$key]) ? $m[$key] . '%' : '—';
        $text = $this->alignColumns([
            [
                $indicator('cpu') . ' cpu',
                $indicator('ram') . ' ram',
                $indicator('disk') . ' disk',
                $indicator('busy') . ' io',
            ],
            [$pct('cpu'), $pct('ram'), $pct('disk'), isset($m['io']) ? $m['io'] . ' MB/s' : '—'],
            [
                'load ' . ($m['load'] ?? '—'),
                isset($m['ramUsed'], $m['ramTotal']) ? self::metricSize($m['ramUsed']) . '/' . self::metricSize($m['ramTotal']) : '—',
                isset($m['diskFree']) ? self::metricSize($m['diskFree']) . ' free' : '—',
                $pct('busy') . ' util',
            ],
        ]);
        return "<code>$text</code>";
    }

    public function metricsEnabled(?array $conf = null): bool
    {
        $conf ??= $this->getPacConf();
        return (bool) ($conf['metrics_enabled'] ?? true);
    }

    public function setMetricsEnabled(bool $enabled): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $conf = $this->getPacConf();
        if ($enabled !== $this->metricsEnabled($conf)) {
            $conf['metrics_enabled'] = $enabled;
            $this->setPacConf($conf);
            if (!$enabled) {
                $this->clearMetricsWidget();
            }
        }
        $this->menu('config');
    }

    private function clearMetricsWidget(): void
    {
        if (empty($this->getState()['widget'])) {
            return;
        }
        $widget = [];
        $this->updateState(function ($s) use (&$widget) {
            $widget = $s['widget'] ?? [];
            unset($s['widget']);
            return $s;
        });
        if (!empty($widget['id']) && (int) ($widget['chat'] ?? 0) === (int) ($this->config()['admin'][0] ?? 0)) {
            $this->delete($widget['chat'], $widget['id']);
        }
    }

    public function updateMetricsWidget(): void
    {
        if (!$this->metricsEnabled()) {
            $this->clearMetricsWidget();
            return;
        }
        $chat = (int) ($this->config()['admin'][0] ?? 0);
        if ($chat <= 0) {
            return;
        }
        $widget = $this->getState()['widget'] ?? [];
        // Never reuse a message id belonging to another administrator.
        if (($widget['chat'] ?? null) !== $chat) {
            $widget = ['chat' => $chat];
        }
        if (($widget['retry'] ?? 0) > time()) {
            return;
        }
        $st = $this->cachedStatus();
        if (!$st) {
            return;
        }
        $m = $this->serverMetrics();
        $m['services'] = [
            'VLESS' => !empty($st['xray']),
            'OC' => $this->ocDisabled() ? null : !empty($st['ocserv']),
            'AdGuard' => !empty($st['adguard']),
            'WARP' => $this->cachedWarpStatus() !== 'off',
        ];
        if (!empty($this->getPacConf()['dnsttDomain'])) {
            $m['services']['DNSTT'] = !empty($st['dnstt']);
        }
        $data = ['chat_id' => $chat, 'chat_data' => json_encode($m)];
        $id = (int) ($widget['id'] ?? 0);
        $retrying = !empty($widget['retry']);
        if ($id) {
            $r = $this->request('editMessageWidgetData', $data + ['message_id' => $id]);
        } else {
            $r = $this->request('sendWidget', $data + [
                'html' => bot_read(__DIR__ . '/../widgets/metrics.html'),
                'caption' => $this->i18n('server load'),
            ]);
        }
        $description = strtolower((string) ($r['description'] ?? ''));
        unset($widget['denied']);
        if (!empty($r['ok']) || ($id && str_contains($description, 'message is not modified'))) {
            $widget['id'] = $id ?: (int) ($r['result']['message_id'] ?? 0);
            unset($widget['retry']);
            if (!$widget['id']) {
                $widget['retry'] = time() + 3600;
            } elseif ($id && !$retrying) {
                return;
            }
        } elseif ($id && str_contains($description, 'message to edit not found')) {
            unset($widget['id']);
        } else {
            if (str_contains($description, 'input_media_widget_not_allowed')) {
                $widget['denied'] = true;
            }
            $code = (int) ($r['error_code'] ?? 0);
            $delay = $code >= 400 && $code < 500 && $code !== 429 ? 3600 : 60;
            $widget['retry'] = time() + max($delay, (int) ($r['parameters']['retry_after'] ?? 0));
        }
        $this->updateState(fn($s) => array_replace($s, ['widget' => $widget]));
    }
}
