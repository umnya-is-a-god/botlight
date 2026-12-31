<?php

// Desired settings live in pac.json. Only the host can confirm an nft change.
trait BotAsn
{
    private function asnSettings(array $pac): array
    {
        $config = $pac['asnBlock'] ?? [];
        $numbers = $config['asns'] ?? [];
        if (!is_array($numbers) || count($numbers) > 32) {
            return [false, []];
        }
        foreach ($numbers as $number) {
            if (!is_int($number) || $number < 1 || $number > 4294967294) {
                return [false, []];
            }
        }
        $numbers = array_values(array_unique($numbers));
        sort($numbers, SORT_NUMERIC);
        return [($config['enabled'] ?? false) === true && !empty($numbers), $numbers];
    }

    private function asnStatus(array $pac, int $id = 0): array
    {
        [$enabled, $numbers] = $this->asnSettings($pac);
        $pending = ['waiting', $this->i18n('asn pending'), []];
        $file = BOT_DATA . '/asn-status.json';
        try {
            $s = is_file($file) ? bot_read_json($file) : [];
        } catch (RuntimeException $e) {
            return $pending;
        }
        if (!empty($s['error'])) {
            return ['waiting', $this->i18n('asn failed'), []];
        }
        if (!$enabled) {
            return empty($s['active']) ? ['off', '', []] : $pending;
        }
        if (($s['updated'] ?? 0) < time() - 120 || ($s['requested'] ?? []) !== $numbers || !is_array($s['active'] ?? null)
            || inet_pton($s['bridge'] ?? '') !== inet_pton($pac['bridge'] ?? '')) {
            return $pending;
        }
        // A failed refresh can still leave previously verified prefixes in the firewall.
        $active = array_filter($numbers, static fn($n) => in_array($n, $s['active'], true));
        $blocked = $id ? in_array($id, $active, true) : !empty($active);
        $failed = $s['failed'] ?? [];
        if ($id) {
            $failed = in_array($id, $failed, true) ? [$id] : [];
        }
        $note = '';
        if (count($failed) === 1) {
            $number = (int) $failed[0];
            $reason = in_array($number, $s['empty'] ?? [], true) ? 'asn no announcements' : 'asn fetch failed';
            $coverage = in_array($number, $active, true) ? 'asn cached' : 'asn not covered';
            $note = ($id ? '' : "AS$number · ") . $this->i18n($reason) . ' ' . $this->i18n($coverage);
        } elseif ($failed) {
            $note = $this->i18n('asn stale') . ' AS' . implode(', AS', array_map('intval', $failed));
        }
        return [$blocked ? 'on' : 'off', $note, $active];
    }

    public function asnMenu(string $action = '', int $id = 0, int $page = 0): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        if ($action === 'add') {
            $this->prompt($this->i18n('asn prompt'), 'ASN', 'addAsns');
            return;
        }
        if (in_array($action, ['on', 'off', 'del'], true)) {
            $this->patchPacConf(function ($pac) use ($action, $id) {
                [$enabled, $numbers] = $this->asnSettings($pac);
                if ($action === 'del') {
                    $numbers = array_values(array_diff($numbers, [$id]));
                } else {
                    $enabled = $action === 'on';
                }
                return ['asnBlock' => $numbers ? ['asns' => $numbers, 'enabled' => $enabled] : null];
            });
        }
        $pac = $this->getPacConf();
        $this->requestAsnCheck($pac);
        [$enabled, $numbers] = $this->asnSettings($pac);
        if ($action === 'stats' && in_array($id, $numbers, true)) {
            $this->asnStats($pac, $id, $page);
            return;
        }
        [$color, $note, $active] = $this->asnStatus($pac);
        $text = 'ASN Block ' . $this->i18n($color);
        if ($numbers) {
            $columns = [[], []];
            foreach ($numbers as $index => $number) {
                $light = $this->i18n(in_array($number, $active, true) ? 'on' : 'off');
                $columns[$index % 2][] = "$light AS$number";
            }
            if (count($numbers) % 2) {
                $columns[1][] = '';
            }
            $text .= "\n\n<code>" . $this->alignColumns($columns) . '</code>';
        }
        $text .= "\n\n" . $this->i18n('asn help');
        if (!$numbers) {
            $text .= "\n\n" . $this->i18n('asn empty');
        }
        if ($note !== '') {
            $text .= "\n\n" . $note;
        }
        $rows = [];
        if ($numbers) {
            $rows[] = [[
                'text' => $this->i18n($enabled ? 'asn disable' : 'asn enable'),
                'callback_data' => $enabled ? '/asn off' : '/asn on',
            ]];
        }
        $rows[] = [['text' => $this->i18n('add') . ' ASN', 'callback_data' => '/asn add']];
        $page = $action === 'page' ? $id : $page;
        [$items, $nav] = $this->menuPage($numbers, $page, 8, '/asn page');
        foreach ($items as $number) {
            $rows[] = [
                ['text' => "AS$number", 'callback_data' => "/asn stats $number $page"],
                ['text' => $this->i18n('delete'), 'callback_data' => "/asn del $number $page"],
            ];
        }
        if ($nav) {
            $rows[] = $nav;
        }
        $rows[] = [
            ['text' => $this->i18n('back'), 'callback_data' => '/ipMenu'],
            ['text' => '🔄', 'callback_data' => "/asn page $page"],
        ];
        $this->exitPage($text, $rows);
    }

    private function asnStats(array $pac, int $id, int $page): void
    {
        [$color, $note] = $this->asnStatus($pac, $id);
        $lines = ["<b>AS$id</b> " . $this->i18n($color)];
        if ($note !== '') {
            $lines[] = $note;
        }
        try {
            $stats = bot_read_json(BOT_DATA . '/asn-stats.json');
        } catch (RuntimeException $e) {
            $stats = [];
        }
        $partial = false;
        foreach (['week', 'month'] as $period) {
            $row = $stats[$period]['asns'][$id] ?? null;
            $lines[] = '';
            if (!$row) {
                $lines[] = $this->i18n("asn $period") . ' · ' . $this->i18n('asn no stats');
                continue;
            }
            $partial = $partial || $row['partial'];
            $lines[] = '<b>' . $this->i18n("asn $period from") . ' ' . htmlspecialchars($stats[$period]['start'])
                . '</b>' . ($row['partial'] ? ' ⚠️' : '');
            $lines[] = $this->i18n('asn packets') . ' · ' . (int) $row['packets'];
            $lines[] = $this->i18n('asn ips') . ' · ' . (int) $row['unique'];
            foreach ($row['ports'] as $port => $packets) {
                $lines[] = htmlspecialchars($port) . ' · ' . (int) $packets;
            }
        }
        $lines[] = '';
        $before = $stats['history'][0][$id] ?? null;
        $last = $stats['history'][1][$id] ?? null;
        if ($before !== null && $last !== null) {
            $change = $before ? sprintf(' (%+.1f%%)', 100 * ($last - $before) / $before) : '';
            $lines[] = $this->i18n('asn comparison') . ' · ' . (int) $before . ' → ' . (int) $last . $change;
        } else {
            $lines[] = $this->i18n('asn need weeks');
        }
        if ($partial) {
            $lines[] = "\n⚠️ " . $this->i18n('asn detail partial');
        }
        $this->exitPage(implode("\n", $lines), [[
            ['text' => $this->i18n('back'), 'callback_data' => "/asn page $page"],
            ['text' => '🔄', 'callback_data' => "/asn stats $id $page"],
        ]]);
    }

    public function addAsns($text): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $add = [];
        foreach (preg_split('/[\s,]+/', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (!preg_match('/^(?:AS)?([1-9][0-9]{0,9})$/iD', $token, $m) || (int) $m[1] > 4294967294) {
                $this->prompt($this->i18n('asn invalid'), 'ASN', 'addAsns');
                return;
            }
            $add[] = (int) $m[1];
        }
        $saved = false;
        $this->patchPacConf(function ($pac) use ($add, &$saved) {
            [$enabled, $numbers] = $this->asnSettings($pac);
            $numbers = array_values(array_unique(array_merge($numbers, $add)));
            if (!$add || count($numbers) > 32) {
                return [];
            }
            sort($numbers, SORT_NUMERIC);
            $saved = true;
            return ['asnBlock' => ['asns' => $numbers, 'enabled' => $enabled]];
        });
        if (!$saved) {
            $this->prompt($this->i18n('asn invalid'), 'ASN', 'addAsns');
            return;
        }
        $this->asnMenu();
    }

    private function asnReport(array $r): string
    {
        $weekly = $r['weekly'];
        $lines = ['<b>ASN Block · ' . $this->i18n($weekly ? 'asn week' : 'asn month') . '</b>',
            htmlspecialchars($r['period']), '',
            $this->i18n('asn packets') . ' · ' . (int) $r['packets'],
            $this->i18n('asn ips') . ' · ' . (int) $r['unique']];
        if ($weekly && !empty($r['previous'])) {
            $change = 100 * ($r['packets'] - $r['previous']) / $r['previous'];
            $lines[] = $this->i18n('asn change') . ' ' . sprintf('%+.1f%%', $change);
        }
        if ($weekly) {
            $lines[] = $this->i18n('asn mtd') . ' · ' . (int) $r['month'];
        }
        foreach (['asns', 'ports'] as $group) {
            $lines[] = '';
            foreach ($r[$group] as $name => $count) {
                $lines[] = htmlspecialchars((string) $name) . ' · ' . (int) $count;
            }
        }
        if (!empty($r['partial'])) {
            $lines[] = "\n⚠️ " . $this->i18n('asn partial');
        }
        return implode("\n", $lines);
    }

    // Also covers a backup restored on a new host. The host independently
    // reads and validates the settings, never instructions from this file.
    private function requestAsnCheck(array $pac): void
    {
        $file = BOT_DATA . '/asn-status.json';
        if (!empty($pac['asnBlock']['enabled']) && !is_file($file)) {
            bot_write_json($file, ['updated' => 0]);
        }
    }

    public function checkAsnReports(): void
    {
        $this->requestAsnCheck($this->getPacConf());
        foreach (glob(BOT_DATA . '/asn-report-*.json') ?: [] as $file) {
            $admin = $this->adminConfig()['admin'][0] ?? 0;
            if ($admin) {
                bot_try_lock(BOT_DATA . '/asn-reports', function () use ($admin, $file) {
                    if (is_file($file) && !is_link($file)) {
                        $result = $this->send($admin, $this->asnReport(bot_read_json($file)));
                        if (!empty($result['ok'])) {
                            unlink($file);
                        }
                    }
                });
            }
            break;
        }
    }
}
