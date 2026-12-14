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
            self::diskCounters(@file('/proc/diskstats') ?: [])];
    }

    public static function usageDelta(array $a, array $b): array
    {
        $duration = ($b[0] - $a[0]) / 1e9;
        $ticks = $b[1] - $a[1];
        $cpu = $ticks > 0 ? round(100 * (1 - ($b[2] - $a[2]) / $ticks)) : null;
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
        $m['ram'] = preg_match('/MemTotal:\s+(\d+)/', $mem, $total) && (int) $total[1] > 0
            && preg_match('/MemAvailable:\s+(\d+)/', $mem, $free)
            ? (int) round(100 * (1 - $free[1] / $total[1])) : null;
        $size = @disk_total_space(BOT_DATA);
        $left = @disk_free_space(BOT_DATA);
        $m['disk'] = $size && $left !== false ? (int) round(100 * (1 - $left / $size)) : null;
        $m['free'] = $left !== false ? round($left / 1073741824, 1) : null;
        $m['ts'] = time();
        return $m;
    }

    public function metricsText(array $m): string
    {
        $pct = fn($key) => isset($m[$key]) ? $m[$key] . '%' : '—';
        $io = isset($m['io']) ? $m['io'] . ' MiB/s' : '—';
        return "<code>CPU {$pct('cpu')} · RAM {$pct('ram')} · Disk {$pct('disk')}\nI/O $io · {$pct('busy')}</code>";
    }

    public function updateMetricsWidget(): void
    {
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
            'nginx' => !empty($st['nginx']),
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
            $code = (int) ($r['error_code'] ?? 0);
            $delay = $code >= 400 && $code < 500 && $code !== 429 ? 3600 : 60;
            $widget['retry'] = time() + max($delay, (int) ($r['parameters']['retry_after'] ?? 0));
        }
        $this->updateState(fn($s) => array_replace($s, ['widget' => $widget]));
    }
}
