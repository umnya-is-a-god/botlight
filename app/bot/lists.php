<?php

// Routing lists (PAC menu): direct, block, rule sets: methods of class Bot (app/bot.php)
trait BotLists
{
    public function importList($type)
    {
        $this->prompt($this->i18n('send the export file:'), $this->i18n('send the export file:'), 'importListFile', [$type]);
    }

    public function importListFile($message, $type)
    {
        if ($type === 'warplist') {
            return $this->routes(); // reply to a prompt from an older menu
        }
        $f = $this->downloadInput(5 * 1048576);
        if ($f === null) {
            return $this->backXtlsList($type);
        }
        $list = [];
        foreach (explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $f)) as $v) {
            if (!empty($s = trim($v))) {
                if ($type === 'rulessetlist' && str_starts_with($s, 'card;')) {
                    $row = str_getcsv($s, ';', '"', '');
                    $apps = [];
                    if (count($row) === 10) {
                        $apps = ['process' => json_decode($row[8], true), 'package' => json_decode($row[9], true)];
                    }
                    if (!in_array(count($row), [8, 10], true) || !in_array($row[1], ['0', '1'], true)
                        || ($apps && (!is_array($apps['process']) || !is_array($apps['package'])))) {
                        $this->send($this->input['chat'], $this->i18n('rs invalid'));
                        return $this->xtlsrulesset();
                    }
                    $list['rs' . bin2hex(random_bytes(6))] = [
                        'enabled' => (bool) $row[1], 'name' => $row[2], 'target' => $row[3],
                        'seconds' => $this->ruleSeconds($row[4]), 'behavior' => $row[5],
                        'links' => array_filter(['srs' => $row[6], 'mrs' => $row[7]]),
                    ] + array_filter($apps);
                    continue;
                }
                $t = explode(';', $s);
                if ($type != 'rulessetlist' || preg_match('~^.+:.+:https?://.+~', $t[0])) {
                    $list[$t[0]] = (bool) ($t[1] ?? ($type === 'rulessetlist'));
                }
            }
        }
        // a file without entries (wrong file, wrong list) changes nothing
        if (!$list) {
            $this->send($this->input['chat'], 'no entries in the file: the list stays as it is');
            return $this->backXtlsList($type);
        }
        if ($type === 'includelist') {
            unset($_SESSION['pacSearch']);
        }
        $this->saveMenuList($type, fn() => $list);
        $this->backXtlsList($type);
    }

    public function include($type)
    {
        if ($type == 'rulessetlist') {
            $this->prompt($this->i18n('rs ask name') . "\n" . $this->i18n('prompt rulesset'), 'YouTube', 'ruleName');
        } else {
            $this->prompt($this->i18n('list separated by commas'), $this->i18n('ph: list separated by commas'), 'addInclude', [$type]);
        }
    }

    public function addInclude(string $domains, $type)
    {
        if ($type === 'warplist') {
            return $this->routes(); // reply to a prompt from an older menu
        }
        $last = null;
        if ($type == 'rulessetlist' && !preg_match('~^.+:.+:https?://.+~', $domains)) {
            $this->send($this->input['from'], 'wrong pattern, enter [direct|block|proxy|custom outbound]:time:URL');
            return;
        }
        $domains = explode(',', $domains);
        $domains = array_filter($domains, fn($x) => !empty(trim($x)));
        if (!empty($domains)) {
            $addresses = in_array($type, ['white', 'deny'], true);
            $added = [];
            $wrong = [];
            foreach ($domains as $k => $v) {
                $v = trim($v);
                if ($addresses) {
                    if (!$this->validIpOrCidr($v)) {
                        $wrong[] = $v;
                        continue;
                    }
                    $added[] = $v;
                    $last = $v;
                } elseif ($type == 'rulessetlist' || $this->validIpOrCidr($v)) {
                    $added[$v] = true;
                    $last = $v;
                } elseif (($a = idn_to_ascii($v)) === false || $a === '') {
                    // not a name idn_to_ascii can convert: told, not added as ""
                    $wrong[] = $v;
                } else {
                    $added[$a] = true;
                    $last = $a;
                }
            }
            if ($wrong) {
                $this->send($this->input['chat'], 'not added: ' . htmlspecialchars(implode(', ', $wrong)));
            }
            if ($type === 'includelist' && count($wrong) < count($domains)) {
                unset($_SESSION['pacSearch']);
            }
            $this->saveMenuList($type, function ($current) use ($added, $addresses, $type) {
                $next = $addresses ? array_merge($current, $added) : array_replace($current, $added);
                if ($type !== 'rulessetlist') {
                    ksort($next);
                }
                return $next;
            });
        }
        $this->backXtlsList($type, focus: $last);
    }

    // Xray reads the block list from PAC during normalization. Use the same
    // lock order as the bridge settings, and undo a rejected change before
    // rendering the list. A stale button or failed import needs no restart.
    private function saveMenuList(string $type, Closure $edit): void
    {
        if ($type === 'rulessetlist') {
            // saveRules compares this revision again after any downloads.
            $before = $this->getPacConf()[$type] ?? [];
            $this->saveRules($before, $edit($before) ?? []);
            return;
        }
        if ($type !== 'blocklist') {
            $this->patchPacConf(fn($pac) => [$type => $edit($pac[$type] ?? []) ?? []]);
            return;
        }
        $this->withXrayLock(fn() => bot_lock($this->pac, function () use ($edit) {
            $before = $next = $this->getPacConf();
            $list = $edit($before['blocklist'] ?? []);
            if (($before['blocklist'] ?? []) === ($list ?? [])) {
                return;
            }
            if ($list !== null) {
                $next['blocklist'] = $list;
            } else {
                unset($next['blocklist']);
            }
            $this->setPacConf($next);
            $applied = false;
            try {
                $applied = $this->xrayUpdateRules();
            } finally {
                if (!$applied) {
                    $this->setPacConf($before);
                }
            }
        }));
    }

    // Two buttons per entry. Reserve ten of Telegram's 100 for navigation,
    // search and bulk actions.
    private function listPageSize(): int
    {
        return max(1, min((int) $this->limit, 45));
    }

    private function menuEntries(string $type): array
    {
        $entries = $this->getPacConf()[$type] ?? [];
        return $type === 'rulessetlist' ? $this->orderedRuleSets($entries) : $entries;
    }

    public function backXtlsList($type, $page = 0, ?string $focus = null)
    {
        $addresses = in_array($type, ['white', 'deny'], true);
        if ($addresses) {
            $this->syncDeny(); // sorts and deduplicates before finding the page
        }
        if ($focus !== null) {
            $entries = $this->menuEntries($type);
            $index = array_search($focus, $addresses ? array_values($entries) : array_keys($entries), true);
            $page = intdiv((int) $index, $this->listPageSize());
        }
        switch ($type) {
            case 'includelist':
                $this->pacMenu($page);
                break;
            case 'blocklist':
                $this->xtlsblock($page);
                break;
            case 'rulessetlist':
                $this->xtlsrulesset($page);
                break;
            case 'white':
            case 'deny':
                $this->denyList($page, $type == 'white' ? 1 : 0);
                break;
        }
    }

    public function filterPac(string $query): void
    {
        $query = trim(mb_substr(str_replace(["\r", "\n"], ' ', $query), 0, 253));
        if ($query === '') {
            unset($_SESSION['pacSearch']);
        } else {
            $_SESSION['pacSearch'] = $query;
        }
        $this->pacMenu();
    }

    public function pacMenu($page = 0)
    {
        // the domain list goes into the subscriptions (~pac~ in templates)
        $text = $this->i18n('Menu') . ' -> pac';
        $data = $this->listPac('includelist', $page, 'pacMenu')[0];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function deleteYes($type)
    {
        if ($type === 'includelist') {
            unset($_SESSION['pacSearch']);
        }
        $this->saveMenuList($type, fn() => null);
        $this->backXtlsList($type);
    }

    public function deleteAll($type)
    {
        switch ($type) {
            case 'includelist':
                $dir = 'PAC';
                break;
            case 'blocklist':
                $dir = 'BLOCK';
                break;
            case 'rulessetlist':
                $dir = 'Ruleset';
                break;
            default:
                $dir = $type;
        }
        $text   = <<<text
                {$this->i18n('Menu')} -> $dir -> {$this->i18n('delete all')}
                text;
        $data[] = [
            [
                'text'          => $this->i18n('yes'),
                'callback_data' => "/deleteYes $type",
            ],
        ];
        switch ($type) {
            case 'includelist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/pacMenu 0",
                    ],
                ];
                break;
            case 'blocklist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsblock",
                    ],
                ];
                break;
            case 'rulessetlist':
                $data[] = [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => "/xtlsrulesset",
                    ],
                ];
                break;
        }
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function exportList($type)
    {
        $domains = $this->getPacConf()[$type] ?? [];
        if (!empty($domains)) {
            $text = '';
            foreach ($domains as $k => $v) {
                if ($type === 'rulessetlist' && is_array($v)) {
                    $file = fopen('php://temp', 'w+');
                    $row = ['card', (int) $v['enabled'], $v['name'], $v['target'], $v['seconds'],
                        $v['behavior'], $v['links']['srs'] ?? '', $v['links']['mrs'] ?? ''];
                    if (!empty($v['process']) || !empty($v['package'])) {
                        $row[] = json_encode($v['process'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                        $row[] = json_encode($v['package'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                    }
                    fputcsv($file, $row, ';', '"', '');
                    rewind($file);
                    $text .= stream_get_contents($file);
                    fclose($file);
                } else {
                    $text .= "$k;$v\n";
                }
            }
            $this->sendFile(
                $this->input['chat'],
                new CURLStringFile($text, "$type.csv", 'application/csv'),
                to: $this->input['message_id'],
            );
        }
    }





    public function xtlsblock($page = 0)
    {
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('block list');

        [$data] = $this->listPac('blocklist', $page, 'xtlsblock');
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function xtlsrulesset($page = 0)
    {
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('xray') . ' -> ' . $this->i18n('routes') . ' -> ' . $this->i18n('rulesset');

        unset($_SESSION['ruleDraft']);
        $text[] = $this->i18n('rs help');
        [$data] = $this->listPac('rulessetlist', $page, 'xtlsrulesset', 1);
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/routes",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function listPac($type, $page, $menu, $basename = false)
    {
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/include $type",
            ],
        ];
        $domains = $this->menuEntries($type);
        $query = '';
        if ($type === 'includelist') {
            $query = $_SESSION['pacSearch'] ?? '';
            if ($query !== '') {
                $domains = array_filter($domains, static fn($key) =>
                    mb_stripos((string) $key, $query) !== false ||
                    mb_stripos((string) idn_to_utf8((string) $key), $query) !== false, ARRAY_FILTER_USE_KEY);
            }
            $search = [[
                'text' => '🔍 ' . ($query === '' ? $this->i18n('pac search') : mb_strimwidth($query, 0, 32, '…')) . ' (' . count($domains) . ')',
                'callback_data' => '/pacSearch',
            ]];
            if ($query !== '') {
                $search[] = ['text' => '✖ ' . $this->i18n('pac reset'), 'callback_data' => '/pacClear'];
            }
            $data[] = $search;
        }
        if (!empty($domains)) {
            $limit   = $this->listPageSize();
            $all     = (int) ceil(count($domains) / $limit);
            $page    = min($page, $all - 1);
            $page    = $page < 0 ? $all - 1 : $page;
            $domains = array_slice($domains, $page * $limit, $limit, true);
            $nodes = null;
            foreach ($domains as $k => $v) {
                if ($type === 'rulessetlist' && is_array($v)) {
                    if ($this->isExitNodeTag($v['target'])) {
                        $nodes ??= $this->exitNodeLabels($this->getXray());
                    }
                    $data[] = $this->rsRow((string) $k, $v, $nodes ?? []);
                    continue;
                }
                $label = $type === 'rulessetlist' ? $k : (idn_to_utf8((string) $k) ?: $k);
                $data[] = [
                    [
                        'text'          => $this->i18n($v ? 'on' : 'off') . ' ' . mb_strimwidth(($basename ? basename($k) . ' ' : '') . $label, 0, 96, '…'),
                        'callback_data' => "/change$type " . $this->shortId((string) $k) . " $page",
                    ],
                    [
                        'text'          => $this->i18n('delete'),
                        'callback_data' => "/delete$type " . $this->shortId((string) $k) . " $page",
                    ],
                ];
            }
            if ($all > 1) {
                $data[] = $this->pageButtons("/$menu", $page, $all);
            }
            // Bulk actions always apply to the entire list.
            if ($query !== '') {
                return [$data, ''];
            }
            $data[] = [
                [
                    'text'          => $this->i18n('delete all'),
                    'callback_data' => "/deleteAll $type",
                ],
                [
                    'text'          => $this->i18n('export'),
                    'callback_data' => "/exportList $type",
                ],
                [
                    'text'          => $this->i18n('import'),
                    'callback_data' => "/importList $type",
                ],
            ];
        } elseif ($query === '') {
            $data[] = [
                [
                    'text'          => $this->i18n('import'),
                    'callback_data' => "/importList $type",
                ],
            ];
        }
        return [$data, ''];
    }

    // $id: shortId() of the entry; an entry removed meanwhile changes nothing
    public function listPacChange($type, $action, $id, $page = 0)
    {
        $this->saveMenuList($type, function ($list) use ($type, $id, $action) {
            foreach ($list as $key => $value) {
                if ($id !== $this->shortId((string) $key)) {
                    continue;
                }
                if ($type === 'rulessetlist' && is_array($value)) {
                    break;
                }
                if ($action === 'change') {
                    $list[$key] = !$value;
                } elseif ($action === 'delete') {
                    unset($list[$key]);
                }
                break;
            }
            return $list;
        });
        $this->backXtlsList($type, $page);
    }
}
