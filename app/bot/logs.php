<?php

// Logs, log analysis, block and ignore lists of addresses: methods of class Bot (app/bot.php)
trait BotLogs
{
    public function autoAnalyzeLogs()
    {
        try {
            $pac = $this->getPacConf();
            if (!empty($pac['autoscan'])) {
                $c = $this->config();
                // set by earlier versions: maybe below the 5 minutes
                if (!empty($c['admin']) && (empty($this->time3) || ((time() - $this->time3) > max(300, (int) ($pac['autoscan_timeout'] ?? 3600))))) {
                    $this->time3 = time();
                    $r = $this->analysisIp(return: 1);
                    if (!empty($r)) {
                        $t    = [];
                        $text = '';
                        $ban  = 0;
                        $ips  = [];
                        foreach ($r as $k => $v) {
                            foreach ($v as $i) {
                                $t[$i['title']][$k] = 1;
                            }
                        }
                        foreach ($t as $k => $v) {
                            $text .= "\n" . count($v) . " $k";
                        }
                        if (!empty($pac['autodeny'])) {
                            $addresses = $this->moveAddresses(array_keys($r), 'deny', true);
                            $ban = count($addresses);
                            foreach ($addresses as $v) {
                                $ips[] = [[
                                    'text'          => $v,
                                    'callback_data' => "/searchLogs $v",
                                ]];
                            }
                        }
                        if (($pac['silence'] ?? null) == 0 || ($pac['silence'] ?? null) == 1) {
                            foreach ($c['admin'] as $k => $v) {
                                $this->send($v, "suspicious ips found: $text" . ($ban ? "\nbanned:$ban" : ''), button: $ips ?: [[
                                    [
                                        'text'          => $this->i18n('analyze'),
                                        'callback_data' => '/analysisIp',
                                    ],
                                ]], disable_notification: !empty($pac['silence']) ? true : false);
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            // appended to /logs/php_error (php.ini error_log), not over it
            error_log("autoAnalyzeLogs: $e");
        }
    }

    public function switchBanIp()
    {
        $this->changeLogSettings(function (&$pac) {
            $pac['autodeny'] = !empty($pac['autodeny']) ? 0 : 1;
        }, false);
        $this->ipMenu();
    }

    public function switchSilence()
    {
        $this->changeLogSettings(function (&$pac) {
            $pac['silence'] = (($pac['silence'] ?? 0) + 1) % 3;
        }, false);
        $this->ipMenu();
    }

    public function ipMenu()
    {
        $text   = $this->i18n('config') . ' -> ' . $this->i18n('IP & Logs');
        if ($this->accessRulesPending()) {
            $text .= "\n\n🟡 " . $this->i18n('nginx access pending');
        }
        $pac    = $this->getPacConf();
        $d      = count(($pac['deny'] ?? null) ?: []);
        $w      = count(($pac['white'] ?? null) ?: []);
        $data[] = [
            [
                'text'          => $this->i18n('autoscan') . ': ' . (!empty($pac['autoscan']) ? $this->getTime(strtotime((($pac['autoscan_timeout'] ?? null) ?: 3600) . ' seconds')) : $this->i18n('off')),
                'callback_data' => '/autoScanTimeout',
            ],
        ];
        if (!empty($pac['autoscan'])) {
            $data[] = [
                [
                    'text'          => $this->i18n('autoblock') . ': ' . $this->i18n(!empty($pac['autodeny']) ? 'on' : 'off'),
                    'callback_data' => '/switchBanIp',
                ],
                [
                    'text'          => $this->i18n('notify') . ': ' . ((function ($pac) {
                        switch ($pac['silence'] ?? 0) {
                            case 0:
                                return '🔊';
                            case 1:
                                return '🔈';
                            case 2:
                                return '🔇';
                        }
                    })($pac)),
                    'callback_data' => '/switchSilence',
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('ignorelist') . ": $w",
                'callback_data' => '/denyList 0 1',
            ],
            [
                'text'          => $this->i18n('blocklist') . ": $d",
                'callback_data' => '/denyList 0 0',
            ],
        ];
        if ($this->isMainAdmin()) {
            $data[] = [['text' => 'ASN Block ' . $this->i18n($this->asnStatus($pac)[0]), 'callback_data' => '/asn']];
        }
        $data[] = [
            [
                'text'          => $this->i18n('analyze'),
                'callback_data' => '/analysisIp',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function ipInRange($ip, $range) {
        [$range, $netmask] = explode('/', $range, 2);
        $rangeDecimal      = ip2long($range);
        $ipDecimal         = ip2long($ip);
        $wildcardDecimal   = pow(2, 32 - $netmask) - 1;
        $netmaskDecimal    = ~$wildcardDecimal;
        return ($ipDecimal & $netmaskDecimal) == ($rangeDecimal & $netmaskDecimal);
    }

    public function suspicious($regexp, $file, $ranges, $title, $reverse = false)
    {
        $ret = [];
        if (is_array($ranges)) {
            // single addresses looked up as keys, only real ranges compared
            $exact = [];
            $nets  = [];
            foreach ($ranges as $range) {
                if (str_ends_with($range, '/32')) {
                    $exact[substr($range, 0, -3)] = true;
                } else {
                    $nets[] = $range;
                }
            }
        }
        if ($r = @fopen($file, 'r')) {
            while (($l = fgets($r)) !== false) {
                if (preg_match('~(\d+\.\d+\.\d+\.\d+)~', $l, $m)) {
                    if ($reverse xor preg_match($regexp, $l)) {
                        if (is_array($ranges)) {
                            $flag = !isset($exact[$m[1]]);
                            foreach ($flag ? $nets : [] as $range) {
                                if ($this->ipInRange($m[1], $range)) {
                                    $flag = false;
                                    break;
                                }
                            }
                            if ($flag) {
                                $ret[$m[1]][] = [
                                    'title' => $title,
                                    'log'   => $l,
                                ];
                            }
                        } else {
                            if ($this->ipInRange($m[1], $ranges)) {
                                $ret[$m[1]][] = [
                                    'title' => $title,
                                    'log'   => $l,
                                ];
                            }
                        }
                    }
                }
            }
            fclose($r);
        }
        return $ret ?: [];
    }

    /**
     * Suspicious addresses in the access logs (not on the white or block
     * lists, not seen as clients): [ip => [[title, log], ...]]. Reads the
     * whole logs: run in the cron loop or in the background (task.php).
     */
    public function analysisScan(): array
    {
        $pac = $this->getPacConf();
        // known addresses as keys (a set): the logs have thousands of lines
        $xr  = [];
        foreach (array_merge(($pac['white'] ?? null) ?: [], ($pac['deny'] ?? null) ?: [], ['10.10.0.0/23']) as $v) {
            if (preg_match('~^(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})(?:(/\d{1,2}))?$~', $v, $m)) {
                $xr[$m[1] . (($m[2] ?? null) ?: '/32')] = true;
            }
        }
        if ($r = @fopen('/logs/nginx_doh_access', 'r')) {
            while (($l = fgets($r)) !== false) {
                if (preg_match('~(\d+\.\d+\.\d+\.\d+)~', $l, $m)) {
                    $xr["{$m[1]}/32"] = true;
                }
            }
            fclose($r);
        }
        if ($r = @fopen('/logs/xray', 'r')) {
            while (($l = fgets($r)) !== false) {
                if (preg_match('~(\d+\.\d+\.\d+\.\d+)(?=.+accepted)~', $l, $m)) {
                    $xr["{$m[1]}/32"] = true;
                }
            }
            fclose($r);
        }
        $xr = array_keys($xr);

        $t = [
            $this->suspicious($this->reg, '/logs/nginx_default_access', $xr, 'possibly a scanner', true),
            $this->suspicious($this->reg, '/logs/nginx_domain_access', $xr, 'possibly a scanner', true),
        ];

        $ip = [];
        foreach ($t as $r) {
            foreach ($r as $k => $v) {
                $ip[$k] = $v;
            }
        }

        $r = $this->suspicious('~\d+\.\d+\.\d+\.\d+.+200\s\d+\s0$~', '/logs/upstream_access', $xr, 'possibly a Reality Degenerate');
        if (!empty($r)) {
            foreach ($r as $k => $v) {
                if (count($v) > 30) {
                    $ip[$k] = $v;
                }
            }
        }

        return $ip;
    }

    /**
     * The analysis menu. The logs are read in the background (they can be
     * large): the menu shows the last scan if it is under 10 minutes old,
     * otherwise (or with $new) a scan starts and updates this message.
     */
    public function analysisIp(int $page = 0, $return = false, $new = false)
    {
        if (!empty($return)) {
            return $this->analysisScan();
        }
        $cache = is_file($this->analysisCache) ? json_decode((string) @file_get_contents($this->analysisCache), true) : null;
        if ($new || !is_array($cache) || time() - (int) ($cache['time'] ?? 0) > 600) {
            $this->update($this->input['from'], $this->input['message_id'], 'reading the logs...');
            return $this->logTask('analysis', (string) $page);
        }
        $pac = $this->getPacConf();
        $ip = (array) ($cache['ip'] ?? []);
        $ip = array_intersect_key($ip, array_flip($this->unlistedIps(array_keys($ip), $pac)));
        if (!empty($ip)) {
            foreach ($ip as $k => $v) {
                $data[] = [
                    [
                        'text'          => $k,
                        'callback_data' => "/searchLogs $k a $page 0",
                    ]
                ];
            }
            $limit = min($this->limit, 95); // navigation, refresh and back
            $all  = (int) ceil(count($data) / $limit);
            $page = min($page, $all - 1);
            $page = $page < 0 ? $all - 1 : $page;
            $data = array_slice($data, $page * $limit, $limit);
            if ($all > 1) {
                $data[] = $this->pageButtons('/analysisIp', $page, $all);
            }
        }
        $data[] = [
            [
                'text'          => '🔄 ' . date('H:i', (int) $cache['time']),
                'callback_data' => "/analysisIp 0 new",
            ],
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/ipMenu",
            ],
        ];
        $this->update($this->input['from'], $this->input['message_id'], count($ip) ?: 'empty', $data);
    }

    // A long IPv6 subnet and the return page may not fit in 64 bytes.
    // Resolve against the source list again so a stale tap never edits a
    // different entry or restores one that has already been removed.
    public function ipEntry(string $action, string $id, int $page, int $white)
    {
        foreach ($this->getPacConf()[$white ? 'white' : 'deny'] ?? [] as $ip) {
            if ($this->shortId($ip) !== $id) {
                continue;
            }
            return match ($action) {
                'view'   => $this->searchLogs($ip, 'd', $page, $white),
                'delete' => $this->allowIp($ip, $page, $white),
                'deny'   => $this->denyIp($ip, 'd', $page, $white),
                'white'  => $this->whiteIp($ip, 'd', $page, $white),
            };
        }
        $this->denyList($page, $white);
    }

    public function searchLogs($search, $fun = false, $page = 0, $white = 0)
    {
        if (!$this->validIpOrCidr($search)) {
            return $this->answer($this->input['callback_id'], 'wrong address');
        }

        $text = "<code>$search</code>";
        $single = !str_contains($search, '/');
        if ($single) {
            // Nothing goes to ipinfo.io unless this button is pressed.
            $data[] = [['text' => 'ipinfo.io', 'callback_data' => "/ipInfo $search"]];
        }
        $list = in_array($fun, ['d', 'denyList'], true);
        $key = $this->shortId($search) . " $page $white";
        $suffix = $fun ? " a $page 0" : '';
        $data[] = [
            [
                'text'          => $this->i18n('block'),
                'callback_data' => $list ? "/ipEntry deny $key" : "/denyIp $search$suffix",
            ],
            [
                'text'          => $this->i18n('ignore'),
                'callback_data' => $list ? "/ipEntry white $key" : "/whiteIp $search$suffix",
            ],
        ];
        if ($single) {
            $logs = [['text' => $this->i18n('all logs'), 'callback_data' => "/searchIp $search"]];
            if (filter_var($search, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $logs[] = ['text' => $this->i18n('suspicious log'), 'callback_data' => "/searchSuspiciousIp $search"];
            }
            $data[] = $logs;
            $data[] = [[
                'text'          => $this->i18n('clean logs') . " $search",
                'callback_data' => "/cleanLogs $search" . ($fun ? ' 1' : ''),
            ]];
        }
        if ($fun) {
            $data[] = [[
                'text'          => $this->i18n('back'),
                'callback_data' => $this->ipBackData($fun, $page, $white),
            ]];
            $this->update($this->input['from'], $this->input['message_id'], $text, button: $data);
        } else {
            if (empty($this->input['callback_id'])) {
                $this->delete($this->input['from'], $this->input['message_id']);
            }
            $this->send($this->input['from'], $text, button: $data);
        }
    }

    // what ipinfo.io knows about the address: only on the button
    public function ipInfo($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return;
        }
        $info = @file_get_contents("https://ipinfo.io/$ip/json", context: stream_context_create(['http' => ['timeout' => 3]]));
        $this->send($this->input['chat'], "$ip\n<pre>" . htmlspecialchars((string) $info ?: 'no answer') . '</pre>', $this->input['message_id']);
        $this->answer($this->input['callback_id']);
    }

    // every log line with the address, as a file (task.php logs ip)
    public function searchIp($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return $this->answer($this->input['callback_id'], 'wrong address');
        }
        $this->answer($this->input['callback_id'], 'reading the logs: a file follows');
        $this->logTask('ip', $ip);
    }

    // the suspicious log lines of the address, as a file (task.php logs suspicious)
    public function searchSuspiciousIp($ip)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $this->answer($this->input['callback_id'], 'wrong address');
        }
        $this->answer($this->input['callback_id'], 'reading the logs: a file follows');
        $this->logTask('suspicious', $ip);
    }

    // a log scan in the background: the bot keeps answering meanwhile
    public function logTask(string $kind, string $arg)
    {
        $chat = (int) ($this->input['chat'] ?? $this->input['from'] ?? 0);
        $msg  = (int) ($this->input['message_id'] ?? 0);
        exec('cd /app && nohup php task.php logs ' . escapeshellarg($kind) . ' ' . escapeshellarg($arg) . " $chat $msg > /dev/null 2>&1 &");
    }

    /**
     * Runs in task.php: the analysis (its cache, then the menu in the same
     * message) or the lines of one address, sent as a text file.
     */
    public function logScan(string $kind, string $arg)
    {
        $chat = (int) $this->input['chat'];
        if ($kind === 'analysis') {
            $ip = array_map('count', $this->analysisScan());
            bot_write($this->analysisCache, json_encode(['time' => time(), 'ip' => $ip ?: new stdClass()]));
            return $this->analysisIp((int) $arg);
        }
        if (!filter_var($arg, FILTER_VALIDATE_IP)) {
            return;
        }
        $res = [];
        if ($kind === 'ip') {
            foreach ($this->logs as $v) {
                if ($r = @fopen("/logs/$v", 'r')) {
                    while (($l = fgets($r)) !== false) {
                        if (preg_match($this->ipRegex($arg), $l)) {
                            $res[$v][] = $l;
                        }
                    }
                    fclose($r);
                }
            }
        } elseif ($kind === 'suspicious') {
            foreach ([
                $this->suspicious('~\d+\.\d+\.\d+\.\d+.+200\s\d+\s0$~', '/logs/upstream_access', "$arg/32", 'possibly a Reality Degenerate'),
                $this->suspicious($this->reg, '/logs/nginx_default_access', "$arg/32", 'possibly a scanner', true),
                $this->suspicious($this->reg, '/logs/nginx_domain_access', "$arg/32", 'possibly a scanner', true),
            ] as $r) {
                foreach ((array) $r as $v) {
                    foreach ($v as $k) {
                        $res[$k['title']][] = $k['log'];
                    }
                }
            }
        }
        if (!$res) {
            return $this->send($chat, "<code>$arg</code>: nothing found");
        }
        // Telegram takes documents up to 50 MB; a few MB are enough to read
        $text = '';
        $max  = 10 * 1048576;
        foreach ($res as $k => $v) {
            $text .= "== $k: " . count($v) . " lines\n" . implode('', $v) . "\n";
            if (strlen($text) > $max) {
                $text = substr($text, 0, $max) . "\n... cut at 10 MB\n";
                break;
            }
        }
        $this->upload(($kind === 'ip' ? 'logs' : 'suspicious') . '_' . str_replace(':', '-', $arg) . '.txt', $text, $chat);
    }

    public function importIps($type)
    {
        $url = match ($type) {
            'telegram' => 'https://core.telegram.org/resources/cidr.txt',
            'gcore' => 'https://api.gcore.com/cdn/public-ip-list',
            'cloudflare' => 'https://api.cloudflare.com/client/v4/ips',
            default => '',
        };
        $context = stream_context_create(['http' => ['timeout' => 5]]);
        $body = $url === '' ? '' : (string) @file_get_contents($url, context: $context);
        $ranges = match ($type) {
            'telegram' => explode("\n", $body),
            'gcore' => json_decode($body, true)['addresses'] ?? [],
            'cloudflare' => json_decode($body, true)['result']['ipv4_cidrs'] ?? [],
            default => [],
        };
        $domains = [];
        foreach (is_array($ranges) ? $ranges : [] as $range) {
            if (is_string($range) && preg_match('~^[0-9.]+/\d{1,2}$~D', trim($range)) && $this->validIpOrCidr(trim($range))) {
                $domains[] = trim($range);
            }
        }
        if ($domains) {
            $this->addInclude(implode(',', $domains), 'white');
        } else {
            $this->answer($this->input['callback_id'], "$type: download failed", true);
        }
    }

    public function denyList($page = 0, $white = 0)
    {
        $text    = $this->i18n('Menu') . ' -> IP -> ' . $this->i18n($white ? 'ignorelist' : 'blocklist');
        $domains = $this->getPacConf()[$white ? 'white' : 'deny'] ?? [];
        $limit   = $this->listPageSize();
        $all     = (int) ceil(count($domains) / $limit);
        $page    = min($page, $all - 1);
        $page    = $page < 0 ? $all - 1 : $page;

        if (!empty($white)) {
            $data[] = [
                [
                    'text'          => $this->i18n('telegram IPs'),
                    'callback_data' => "/importIps telegram",
                ],
            ];
            $data[] = [
                [
                    'text'          => $this->i18n('gcore IPs'),
                    'callback_data' => "/importIps gcore",
                ],
            ];
            $data[] = [
                [
                    'text'          => $this->i18n('cloudflare IPs'),
                    'callback_data' => "/importIps cloudflare",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/include " . ($white ? 'white' : 'deny'),
            ],
        ];
        if (!empty($domains)) {
            foreach (array_slice($domains, $page * $limit, $limit) as $v) {
                $key = $this->shortId($v) . " $page $white";
                $data[] = [
                    [
                        'text'          => $v,
                        'callback_data' => "/ipEntry view $key",
                    ],
                    [
                        'text'          => $this->i18n('delete'),
                        'callback_data' => "/ipEntry delete $key",
                    ],
                ];
            }
            if ($all > 1) {
                $data[] = $this->pageButtons('/denyList', $page, $all, $white ? ' 1' : ' 0');
            }
            $data[] = [
                [
                    'text'          => $this->i18n('delete all'),
                    'callback_data' => "/cleanDeny" . ($white ? " 1" : ''),
                ],
            ];
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/ipMenu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $text,
            $data ?: false,
        );
    }

    public function cleanDeny($white = 0)
    {
        $this->changeLogSettings(function (&$pac) use ($white) {
            $pac[$white ? 'white' : 'deny'] = [];
        });
        $this->ipMenu();
    }

    /**
     * The menu to go back to after a button in an IP card: a short code in
     * the button data (a analysis, d block/ignore list), a known method
     * only, never a name taken from the data as it is.
     */
    public function ipBack($fun, $page = 0, $white = 0)
    {
        switch ($fun) {
            case 'a':
            case 'analysisIp':
                return $this->analysisIp((int) $page);
            case 'd':
            case 'denyList':
                return $this->denyList((int) $page, (int) $white);
        }
    }

    // the callback that opens that menu
    public function ipBackData($fun, $page = 0, $white = 0): string
    {
        return in_array($fun, ['d', 'denyList'], true) ? "/denyList $page " . ($white ? 1 : 0) : "/analysisIp $page";
    }

    // Keep both lists and the nginx includes in the same commit order.
    private function changeLogSettings(callable $change, bool $sync = true): void
    {
        bot_lock($this->pac, function () use ($change, $sync) {
            $pac = $before = $this->getPacConf();
            $change($pac);
            if ($pac !== $before) {
                $this->setPacConf($pac);
                if ($sync) {
                    $this->syncDeny();
                }
            }
        });
    }

    // The scan reads IPv4 addresses. Recheck both exact entries and
    // ranges that may have changed since that snapshot was collected.
    private function unlistedIps(array $addresses, array $pac): array
    {
        $known = array_merge($pac['white'] ?? [], $pac['deny'] ?? [], [$pac['bridge'] ?? '']);
        $addresses = array_diff($addresses, $known);
        foreach ($known as $range) {
            if (str_contains($range, '/') && !str_contains($range, ':') && $this->validIpOrCidr($range)) {
                $addresses = array_filter($addresses, fn($ip) => str_contains($ip, ':') || !$this->ipInRange($ip, $range));
            }
        }
        return $addresses;
    }

    private function moveAddresses(array $addresses, string $list, bool $automatic = false): array
    {
        $moved = [];
        $this->changeLogSettings(function (&$pac) use ($addresses, $list, $automatic, &$moved) {
            $other = $list === 'deny' ? 'white' : 'deny';
            $addresses = array_filter($addresses, [$this, 'validIpOrCidr']);
            if ($automatic) {
                // A manual exemption or disabled autoblock may be newer than the scan.
                if (empty($pac['autodeny']) || empty($pac['autoscan'])) {
                    return;
                }
                $addresses = $this->unlistedIps($addresses, $pac);
            }
            $moved = array_values(array_unique($addresses));
            $pac[$list] = array_values(array_unique(array_merge($pac[$list] ?? [], $moved)));
            $pac[$other] = array_values(array_diff($pac[$other] ?? [], $moved));
        });
        return $moved;
    }

    public function denyIp($ip, $fun = false, $page = 0, $white = 0)
    {
        $this->moveIp($ip, 'deny', $fun, $page, $white);
    }

    public function whiteIp($ip, $fun = false, $page = 0, $white = 0)
    {
        $this->moveIp($ip, 'white', $fun, $page, $white);
    }

    private function moveIp($ip, string $list, $fun, $page, $white)
    {
        if (!is_array($ip) && !$this->validIpOrCidr($ip)) {
            return $this->answer($this->input['callback_id'], 'wrong IP', true);
        }
        $this->moveAddresses((array) $ip, $list);
        if (empty($fun) && !empty($this->input['message_id'])) {
            $this->delete($this->input['from'], $this->input['message_id']);
        }
        if (!empty($fun)) {
            $this->ipBack($fun, $page, $white);
        }
    }

    public function allowIp($ip, $page, $white = 0)
    {
        $this->changeLogSettings(function (&$pac) use ($white, $ip) {
            $list = $white ? 'white' : 'deny';
            $pac[$list] = array_values(array_diff($pac[$list] ?? [], [$ip]));
        });
        $this->denyList($page, $white);
    }

    // a regex that finds the address itself, not a longer one containing it
    public function ipRegex(string $ip): string
    {
        return strpos($ip, ':') !== false
            ? '~(?<![0-9A-Fa-f:])' . preg_quote($ip, '~') . '(?![0-9A-Fa-f:])~'
            : '~(?<![\d.])' . preg_quote($ip, '~') . '(?![\d])~';
    }

    // nginx and Xray keep their append descriptors open. Never truncate,
    // move the tail or change offsets used by the IP monitor. Erase only
    // complete matching records in the original range. Normal rotation
    // reclaims the space and uses the same lock as manual clears.
    protected function redactLog($file, string $ip, int $end): int
    {
        $re = $this->ipRegex($ip);
        $count = 0;
        while (($offset = ftell($file)) !== false && $offset < $end) {
            $line = fgets($file);
            if ($line === false || $offset + strlen($line) > $end || !str_ends_with($line, "\n")) {
                break;
            }
            if (preg_match($re, $line)) {
                $size = strlen($line);
                if (fseek($file, $offset) !== 0 ||
                    fwrite($file, str_repeat(' ', $size - 1) . "\n") !== $size ||
                    fseek($file, $offset + $size) !== 0) {
                    throw new RuntimeException('Cannot redact log record');
                }
                $count++;
            }
        }
        return $count;
    }

    public function cleanLogs($ip, $nodelete = false)
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return $this->answer($this->input['callback_id'], 'wrong address');
        }
        $count = bot_lock(BOT_DATA . '/logrotate.status', function () use ($ip) {
            $count = 0;
            foreach ($this->logs as $v) {
                $path = "/logs/$v";
                if (!is_file($path) || is_link($path) || !($file = fopen($path, 'r+'))) {
                    continue;
                }
                try {
                    $count += $this->redactLog($file, $ip, fstat($file)['size']);
                } finally {
                    fclose($file);
                }
            }
            return $count;
        });
        $this->answer($this->input['callback_id'], $this->i18n('log lines cleared') . " · $count");
        if (empty($nodelete)) {
            $this->delete($this->input['from'], $this->input['message_id']);
        }
    }

    /**
     * An IPv4/IPv6 address or CIDR: the only thing allowed into the nginx
     * allow/deny include.
     */
    public function validIpOrCidr($v): bool
    {
        if (!is_string($v) || !preg_match('~^([0-9A-Fa-f:.]+)(?:/(\d{1,3}))?$~D', $v, $m)) {
            return false;
        }
        if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return !isset($m[2]) || (int) $m[2] <= 32;
        }
        if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return !isset($m[2]) || (int) $m[2] <= 128;
        }
        return false;
    }

    public function syncDeny()
    {
        bot_lock($this->pac, fn() => $this->applyDeny());
    }

    private const ACCESS_INCLUDES = ['up' => '/up/deny', 'ng' => '/ng/limit_exempt.conf'];

    private function accessRulesPending(): bool
    {
        clearstatcache();
        foreach (self::ACCESS_INCLUDES as $path) {
            if (is_file(BOT_DATA . $path . '.pending')) {
                return true;
            }
        }
        return false;
    }

    private function applyDeny(bool $retry = false): void
    {
        $before = $pac = $this->getPacConf();
        $pac['white'] = array_values(array_filter(($pac['white'] ?? null) ?: [], [$this, 'validIpOrCidr']));
        $pac['deny']  = array_values(array_filter(($pac['deny'] ?? null) ?: [], [$this, 'validIpOrCidr']));
        // Keep the bridge after an ignorelist reset, without undoing an explicit ban.
        if (filter_var($pac['bridge'] ?? '', FILTER_VALIDATE_IP) && !in_array($pac['bridge'], $pac['deny'], true)) {
            $pac['white'][] = $pac['bridge'];
        }
        $text = '';
        if (!empty($pac['white'])) {
            $pac['white'] = array_unique($pac['white']);
            sort($pac['white']);
            foreach ($pac['white'] as $v) {
                $text .= "allow $v;\n";
            }
        }
        if (!empty($pac['deny'])) {
            $pac['deny'] = array_unique($pac['deny']);
            sort($pac['deny']);
            foreach ($pac['deny'] as $k => $v) {
                if (!in_array($v, ($pac['white'] ?? null) ?: [])) {
                    $text .= "deny $v;\n";
                } else {
                    unset($pac['deny'][$k]);
                }
            }
        }
        if ($pac !== $before) {
            $this->setPacConf($pac);
        }
        $changes = [];
        foreach (self::ACCESS_INCLUDES as $service => $path) {
            $file = BOT_DATA . $path;
            $pending = "$file.pending";
            clearstatcache();
            if ($retry && (!is_file($pending) || is_link($pending))) {
                continue;
            }
            $content = $service === 'up' ? $text : $this->limitExemptConf();
            // Even an empty list needs a confirmed reload. Stage both before
            // contacting either container so an interrupted edit can recover.
            if (!is_file($pending) || is_link($pending) || bot_read($pending) !== $content) {
                bot_write($pending, $content);
            }
            $changes[$service] = [$file, $content];
        }
        foreach ($changes as $service => [$file, $content]) {
            $command = $service === 'up' ? self::NGINX_UP : self::NGINX_NG;
            try {
                $ok = $this->applyNginxInclude($file, $content, $service, fn() =>
                    $this->sshRun("sh /scripts/check_nginx_reload.sh /var/run/nginx.pid $command -s reload", $service)['rc'] === 0);
            } catch (RuntimeException $e) {
                if ($this->restoring) {
                    throw $e;
                }
                $ok = false;
            }
            if (!$ok && !$retry) {
                error_log("nginx $service: IP rules pending validation or reload");
            }
        }
    }

    // geo entries for nginx: the ignorelist (with the bridge IP) has no request limits
    public function limitExemptConf(): string
    {
        $pac = $this->getPacConf();
        $ips = array_filter(array_merge($pac['white'] ?? [], [$pac['bridge'] ?? '']), [$this, 'validIpOrCidr']);
        return implode('', array_map(fn($v) => "$v 1;\n", array_values(array_unique($ips))));
    }

    public function autoScanTimeout()
    {
        $this->prompt($this->i18n('send time like 1 hour or 1 day etc'), $this->i18n('ph: send time like 1 hour or 1 day etc'), 'setAutoScanTimeout');
    }

    public function setAutoScanTimeout($time)
    {
        $t = empty($time) ? 0 : strtotime($time, 0);
        if (!empty($time) && $t < 300) {
            $this->send($this->input['from'], htmlspecialchars($time) . ' - wrong format, 5 minutes at least', $this->input['message_id']);
        } else {
            $this->changeLogSettings(function (&$pac) use ($t) {
                if ($t) {
                    $pac['autoscan_timeout'] = $t;
                    $pac['autoscan'] = 1;
                } else {
                    unset($pac['autoscan_timeout'], $pac['autoscan']);
                }
            }, false);
        }
        $this->ipMenu();
    }

    /**
     * The menu lists the current files. The size includes the
     * rotated copies. Cleaning a log removes its copies too.
     */
    public function logs()
    {
        foreach (scandir('/logs/') as $v) {
            if ($this->logFile($v) === null || preg_match('~\.(\d+|\d+\.gz)$~', $v)) {
                continue;
            }
            $size = 0;
            foreach (array_merge(["/logs/$v"], $this->logCopies($v)) as $f) {
                $size += (int) @filesize($f);
            }
            $data[] = [
                [
                    'text'          => $this->getBytes($size) . " $v",
                    'callback_data' => "/getLog $v",
                ],
                [
                    'text'          => $this->i18n('clean'),
                    'callback_data' => "/clearLog $v",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('clean all'),
                'callback_data' => "/cleanLog",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $this->i18n('logs') . ' · ' . $this->i18n('log rotation'),
            $data ?: false,
        );
    }

    // rotated copies of a log: name.1, name.2.gz ...
    public function logCopies(string $name): array
    {
        return array_values(array_filter(glob('/logs/' . str_replace(['*', '?', '['], '', $name) . '.*') ?: [], fn($f) => preg_match('~\.(\d+|\d+\.gz)$~', $f) && is_file($f)));
    }

    // cron loop: logrotate (system/logrotate.conf) every 15 minutes
    public function rotateLogs()
    {
        if (!empty($this->time_logrotate) && time() - $this->time_logrotate < 900) {
            return;
        }
        $this->time_logrotate = time();
        bot_lock(BOT_DATA . '/logrotate.status', function () {
            exec('logrotate -s ' . escapeshellarg(BOT_DATA . '/logrotate.status') . ' /system/logrotate.conf 2>&1', $out, $code);
            if ($code) {
                error_log('logrotate: ' . implode("\n", $out));
            }
        });
    }

    // a log in /logs by its name: a plain file there, not a dot file
    public function logFile($name): ?string
    {
        $name = (string) $name;
        return preg_match('~^[\w-][\w.-]{0,47}$~D', $name) && is_file("/logs/$name") && !is_link("/logs/$name") ? "/logs/$name" : null;
    }

    /**
     * A log as a file. Telegram takes files up to 50 MB: a bigger one is
     * sent gzip-compressed, and if that is still too big, its last part.
     */
    public function getLog($name)
    {
        if (($f = $this->logFile($name)) === null) {
            return $this->logs();
        }
        if (filesize($f) === 0) {
            return $this->answer($this->input['callback_id'], $this->i18n('empty log'));
        }
        $limit = 45 * 1048576;
        if (filesize($f) <= $limit) {
            return $this->sendFile($this->input['chat'], curl_file_create($f));
        }
        $gz = tempnam(sys_get_temp_dir(), 'log');
        foreach ([0, max(0, filesize($f) - 4 * $limit)] as $from) {
            $in  = fopen($f, 'r');
            $out = gzopen($gz, 'wb6');
            fseek($in, $from);
            if ($from > 0) {
                fgets($in); // from the start of a line
            }
            while (!feof($in)) {
                gzwrite($out, (string) fread($in, 1048576));
            }
            fclose($in);
            gzclose($out);
            clearstatcache();
            if (filesize($gz) <= $limit) {
                break;
            }
        }
        $this->sendFile($this->input['chat'], curl_file_create($gz, 'application/gzip', basename($f) . ($from > 0 ? '.tail' : '') . '.gz'), $from > 0 ? 'the last part of the log' : false);
        @unlink($gz);
    }

    public function clearLog($name)
    {
        if (($f = $this->logFile($name)) !== null) {
            bot_lock(BOT_DATA . '/logrotate.status', fn() => file_put_contents($f, ''));
            foreach ($this->logCopies(basename($f)) as $c) {
                @unlink($c);
            }
        }
        $this->logs();
    }

    public function cleanLog()
    {
        foreach (scandir('/logs/') as $v) {
            // the listed logs only: not . / .. or service files like .warp_status
            if ($this->logFile($v) !== null) {
                if (preg_match('~\.(\d+|\d+\.gz)$~', $v)) {
                    @unlink("/logs/$v");
                } else {
                    bot_lock(BOT_DATA . '/logrotate.status', fn() => file_put_contents("/logs/$v", ''));
                }
            }
        }
        $this->logs();
    }
}
