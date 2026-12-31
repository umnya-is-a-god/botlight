<?php

// Main menu, settings menu, ports, mirror: methods of class Bot (app/bot.php)
trait BotMenu
{
    public function setLang($lang)
    {
        $this->patchPacConf(['language' => $lang]);
        $this->language = $lang;
        $this->menu('config');
    }

    // Callbacks use zero-based pages. Only the displayed number starts at one.
    private function pageButtons(string $command, int $page, int $total, string $suffix = '', bool $wrap = true): array
    {
        $buttons = [];
        if ($wrap || $page > 0) {
            $prev = $page > 0 ? $page - 1 : $total - 1;
            $buttons[] = ['text' => $wrap ? '<<' : '‹', 'callback_data' => "$command $prev$suffix"];
        }
        $buttons[] = ['text' => ($page + 1) . "/$total", 'callback_data' => "$command $page$suffix"];
        if ($wrap || $page < $total - 1) {
            $next = $page < $total - 1 ? $page + 1 : 0;
            $buttons[] = ['text' => $wrap ? '>>' : '›', 'callback_data' => "$command $next$suffix"];
        }
        return $buttons;
    }

    // Keep short menus unchanged. Only page lists that could overflow
    // Telegram's keyboard limit, preserving template names as keys.
    private function menuPage(array $items, int $page, int $size, string $command): array
    {
        $pages = (int) ceil(count($items) / $size);
        $page = max(0, min($page, $pages - 1));
        return [
            array_slice($items, $page * $size, $size, true),
            $pages > 1 ? $this->pageButtons($command, $page, $pages) : [],
        ];
    }

    public function enterPage()
    {
        $this->prompt($this->i18n('enter limit on page'), $this->i18n('enter limit on page'), 'setPage');
    }

    public function setPage($text) {
        if (!preg_match('~^\d{1,3}$~D', $text = trim((string) $text)) || $text < 1 || $text > 100) {
            $this->send($this->input['chat'], 'wrong number: 1-100');
            return;
        }
        $this->patchPacConf(['limitpage' => (int) $text]);
        // the polling process keeps one Bot object: apply without a restart
        $this->limit = (int) $text;
        $this->menu('config');
    }

    /**
     * Published ports the admin switched on (AdGuard DoT 853, dnstt 53/udp).
     * The host saves these flags after checking the new bindings.
     */
    public function portSwitches(): array
    {
        $r = array_fill_keys(array_keys($this->ports), false);
        foreach (@file('/update/ports', FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            if (preg_match('~^(\w+)=1$~', trim($l), $m) && array_key_exists($m[1], $r)) {
                $r[$m[1]] = true;
            }
        }
        return $r;
    }

    public function getPorts()
    {
        $s = $this->portSwitches();
        $r = [];
        foreach ($this->ports as $k => $v) {
            $r[$k] = [
                'port'   => explode('/', $v)[0],
                'enable' => $s[$k],
            ];
        }
        return $r;
    }

    protected function listening(string $service): bool
    {
        $socket = @fsockopen($service, 443, $errno, $error, 1);
        if (!$socket) {
            return false;
        }
        fclose($socket);
        return true;
    }

    // null means setup is incomplete. Never treat a failed probe as running.
    private function vpnStatus(): array
    {
        return [
            'xray' => $this->vlessReady(),
            'ocserv' => $this->ocDisabled() ? false : $this->ocReady($this->ocSetupHint()),
        ];
    }

    private function serviceLight(?bool $ready): string
    {
        return $this->i18n(match ($ready) {
            true => 'on', false => 'off', null => 'waiting',
        });
    }

    public function serviceStatus(): array
    {
        return [
            'time'    => time(),
            'metrics' => $this->metricsEnabled() ? $this->serverMetrics() : null,
            ...$this->vpnStatus(),
            'adguard' => $this->adguardUp(),
            'dnstt'   => (bool) $this->ssh('pgrep dnstt', 'dnstt'),
        ];
    }

    // cron, once a minute: the menu opens without the round trips
    public function statusCache()
    {
        if (!empty($this->time_status) && time() - $this->time_status < 60) {
            return;
        }
        $this->time_status = time();
        bot_write_json(BOT_DATA . '/status.json', $this->serviceStatus());
    }

    // the cron loop's last look if under 3 minutes old; null: the loop is not running
    public function cachedStatus(): ?array
    {
        $f = BOT_DATA . '/status.json';
        $s = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
        return is_array($s) && time() - (int) ($s['time'] ?? 0) < 180 ? $s : null;
    }

    public function menu($type = false, $arg = false, $return = false)
    {
        if ($type === 'pac') {
            return $this->pacMenu((int) $arg);
        }
        $conf   = $this->getPacConf();
        $domain = ($conf['domain'] ?? null) ?: $this->ip;
        $hash   = $this->getHashBot();
        if ($type == false) {
            $update = $this->gitState()['behind'];
            // A first/last client or new OC settings can change these two
            // services between cron rounds. Keep the slower probes cached.
            $st     = $this->cachedStatus();
            $cronOn = $st !== null;
            $st     = $cronOn ? $this->vpnStatus() + $st : $this->serviceStatus();
            $backup = '';
            if (!empty($conf['backup'])) {
                $b      = array_map('trim', explode('/', $conf['backup'], 2));
                $backup = $this->backupSchedule($conf['backup']) ? "{$b[0]} start / {$b[1]} period" : htmlspecialchars($conf['backup']) . ' - wrong format';
            }
            $cron   = $this->dontshowcron ? '' : $this->i18n($cronOn ? 'on' : 'off') . ' cron';
            $main = [];

            $widget = $this->getState()['widget'] ?? [];
            $ownWidget = isset($widget['chat']) && $widget['chat'] === (int) ($this->input['chat'] ?? 0);
            if ($this->metricsEnabled($conf) && (empty($widget['id']) || !empty($widget['retry']) || !$cronOn || !$ownWidget)) {
                $main[] = $this->metricsText($st['metrics'] ?? $this->serverMetrics());
                if ($ownWidget && !empty($widget['denied'])) {
                    $main[] = '<i>widget: ' . $this->i18n('widget off') . ' (INPUT_MEDIA_WIDGET_NOT_ALLOWED)</i>';
                }
            }

            if (!empty($conf['domain'])) {
                $main[] = '<blockquote>';
                array_push($main, ...$this->domainLines());
                $main[] = '</blockquote>';
            }

            $ports  = $this->getPorts();
            if ($main) {
                $main[] = '';
            }

            // DNSTT is opened with /dnstt; its status shows once it is set up
            $dnstt   = !empty($conf['dnsttDomain']) || !empty($ports['dnstt']['enable']);
            $ocEnabled = !$this->ocDisabled();
            $portLabel = fn(bool $enabled, $port) => $enabled
                ? $this->i18n('on') . ' ' . $port
                : $this->i18n('off') . ' ' . $this->i18n('port off');
            $status  = [
                $this->serviceLight($st['xray']) . ' ' . $this->i18n('xray'),
                $this->serviceLight($st['ocserv']) . ' ' . $this->i18n('ocserv'),
                $this->i18n(!empty($st['adguard']) ? 'on' : 'off') . ' ' . $this->i18n('ad_title'),
            ];
            $portcol = [
                $portLabel(true, 443),
                $portLabel($ocEnabled, 443),
                $portLabel(!empty($ports['ad']['enable']), $ports['ad']['port']),
            ];
            if ($dnstt) {
                $status[]  = $this->i18n(!empty($st['dnstt']) ? 'on' : 'off') . ' ' . $this->i18n('dnstt');
                $portcol[] = $portLabel(!empty($ports['dnstt']['enable']), $ports['dnstt']['port']);
            }
            // on, plus (WARP+) or off
            $status[]  = $this->i18n($this->cachedWarpStatus() === 'off' ? 'off' : 'on') . ' ' . $this->i18n('warp');
            $portcol[] = '';
            $bridgeReady = $this->subscriptionIp($conf) !== null;
            $accessPending = $this->accessRulesPending();
            if (!empty($conf['bridge'])) {
                $status[]  = $this->i18n($bridgeReady && !$accessPending ? 'on' : 'waiting') . ' bridge';
                $portcol[] = $conf['bridge'];
            }
            // Keep the second column at the same offset across both groups.
            $main[] = '<code>' . $this->alignColumns([
                [
                    ...$status, '',
                    $this->i18n($this->backupSchedule($conf['backup'] ?? '') ? 'on' : 'off') . ' autobackup',
                    $this->i18n(!empty($conf['autoupdate']) ? 'on' : 'off') . ' autoupdate',
                    $this->i18n(!empty($conf['autoscan']) ? 'on' : 'off') . ' autoscan',
                ],
                [
                    ...$portcol, '',
                    $this->i18n(!empty($conf['autodeny']) ? 'on' : 'off') . ' autoblock' . (!empty($conf['deny']) ? ': ' . count($conf['deny']) : ''),
                    $this->i18n(!empty($conf['reset_monthly']) ? 'on' : 'off') . ' autoreset',
                    $cron,
                ],
            ]) . '</code>';
            if (!$bridgeReady) {
                $main[] = $this->i18n('mirror needs ipv4');
            }
            if ($accessPending) {
                $main[] = '🟡 ' . $this->i18n('nginx access pending');
            }
        }
        $menu   = [
            'main' => [
                'text' => implode("\n", $main ?? []),
                'data' => array_merge(
                    [
                        [
                            [
                                'text'          => $this->i18n('xray'),
                                'callback_data' => "/xray",
                            ],
                            [
                                'text'          => $this->i18n('ocserv'),
                                'callback_data' => "/menu oc",
                            ],
                        ],
                        [
                            [
                                'text'          => $this->i18n('ad_title'),
                                'callback_data' => "/menu adguard",
                            ],
                            [
                                'text'          => $this->i18n('pac'),
                                'callback_data' => "/pacMenu 0",
                            ],
                        ],
                    ],
                    [
                        // DNSTT has no button here: it is opened with /dnstt
                        [
                            [
                                'text'          => $this->i18n('warp'),
                                'callback_data' => "/warp",
                            ],
                            [
                                'text'          => $this->i18n('config'),
                                'callback_data' => "/menu config",
                            ],
                        ],
                    ],
                )
            ],
            'adguard'      => $type == 'adguard' ? $this->adguardMenu((int) $arg)          : false,
            'config'       => $type == 'config'  ? $this->configMenu()                     : false,
            'lang'         => $type == 'lang'    ? $this->menuLang()                       : false,
            'oc'           => $type == 'oc'      ? $this->ocMenu(page: (int) $arg)         : false,
            'mirror'       => $type == 'mirror'  ? $this->mirrorMenu()                     : false,
            'update'       => $type == 'update'  ? $this->updatebot()                      : false,
        ];

        $text = $menu[$type ?: 'main']['text'] ?? '';
        $data = $menu[$type ?: 'main']['data'] ?? [];

        if (empty($type) && $update) {
            array_unshift($data, [
                [
                    'text'          => $this->i18n('changelog'),
                    'callback_data' => "/changelog",
                ],
                [
                    'text'          => $this->i18n('update bot'),
                    'callback_data' => "/applyupdatebot",
                ],
            ]);
        }

        if ($return) {
            return [$text, $data];
        }

        if (!empty($this->input['callback_id']) || !empty($this->input['reply'])) {
            $this->update(
                $this->input['chat'],
                $this->input['message_id'],
                $text,
                $data ?: false,
            );
        } else {
            $this->send(
                $this->input['chat'],
                $text,
                $this->input['message_id'],
                $data ?: false,
            );
        }
    }

    public function mirrorMenu()
    {
        $ports  = $this->mirrorPorts();
        $pac = $this->getPacConf();
        $bridge = $pac['bridge'] ?? '';
        $clientIp = $this->subscriptionIp($pac);
        $pending = $this->accessRulesPending();
        $color = $pending || $clientIp === null ? 'waiting' : ($bridge === '' ? 'off' : 'on');
        $status = $this->i18n($color) . ($bridge === '' ? '' : " $bridge");
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('Mirror');
        $text[] = $this->i18n('mirror route');
        $text[] = 'TCP · ' . implode(', ', $ports['tcp']);
        if ($ports['udp']) {
            $text[] = 'UDP · ' . implode(', ', $ports['udp']);
        }
        $text[] = $this->i18n('mirror setup');
        $text[] = '<code>sudo bash socat.sh</code>';
        $text[] = '<code>sudo bash socat.sh IPv6</code> — ' . $this->i18n('mirror ipv6');
        $text[] = '<code>sudo bash socat.sh remove</code> — ' . $this->i18n('mirror remove');
        $text[] = '';
        $text[] = $this->i18n('mirror dns');
        $text[] = $this->i18n('mirror effect');
        $text[] = '';
        $text[] = $this->i18n('bridge IP') . ' · ' . ($bridge !== '' ? '<code>' . htmlspecialchars($bridge) . '</code>' : $this->i18n($color));
        if ($pending) {
            $text[] = $this->i18n('nginx access pending');
        }
        if ($clientIp === null) {
            $text[] = $this->i18n('mirror needs ipv4');
        } elseif ($bridge !== '' && $bridge !== $clientIp) {
            $text[] = $this->i18n('mirror client ipv4') . ' · <code>' . $clientIp . '</code>';
        }
        $data[] = [
            [
                'text'          => $this->i18n('download'),
                'callback_data' => "/getMirror",
            ],
            [
                'text'          => $this->i18n('bridge IP') . ': ' . $status,
                'callback_data' => "/setBridge",
            ],
        ];
        if ($pending) {
            $data[] = [['text' => '🔄 ' . $this->i18n('mirror refresh'), 'callback_data' => '/menu mirror']];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    public function bridgePrompt()
    {
        $this->prompt($this->i18n('prompt bridge'), $this->i18n('bridge IP'), 'setBridge');
    }

    /**
     * Bridge mode: clients come through the mirror, all from its IP. The IP
     * limit is off (it cannot tell users apart) and the bridge IP is in the
     * ignorelist (the IP analysis would take it for a scanner).
     */
    public function setBridge($text, ?string $ipv6 = null, ?array $previous = null)
    {
        $ip = trim((string) $text);
        if ($ipv6 !== null) {
            if ($ip === '-') {
                return $this->menu('mirror');
            }
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return $this->prompt($this->i18n('mirror invalid ip') . "\n" . $this->i18n('prompt bridge ipv4'),
                    $this->i18n('mirror client ipv4'), 'setBridge', [$ipv6, $previous]);
            }
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // Only stage the IPv6 in the reply. Do not change the active
            // bridge, the ignorelist or the IP limit until both IPs are known.
            $pac = $this->getPacConf();
            $previous = [$pac['bridge'] ?? '', $pac['bridge_ipv4'] ?? ''];
            return $this->prompt($this->i18n('prompt bridge ipv4'), $this->i18n('mirror client ipv4'), 'setBridge', [$ip, $previous]);
        } elseif ($ip !== '-' && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $this->send($this->input['chat'], $this->i18n('mirror invalid ip'));
            return $this->menu('mirror');
        }
        $saved = $this->withXrayLock(fn() => bot_lock($this->pac,
            fn() => $this->applyBridge($ipv6 ?? $ip, $ipv6 !== null ? $ip : null, $previous)));
        if (!$saved) {
            $this->send($this->input['chat'], $this->i18n('mirror not saved'));
        }
        $this->menu('mirror');
    }

    private function applyBridge(string $ip, ?string $clientIp, ?array $previous): bool
    {
        $before = $pac = $this->getPacConf();
        $old = $pac['bridge'] ?? '';
        if ($previous !== null && $previous !== [$old, $pac['bridge_ipv4'] ?? '']) {
            return false;
        }
        $white = $pac['white'] ?? [];
        if ($old !== '' && empty($pac['bridge_white_manual'])) {
            $white = array_diff($white, [$old]);
        }
        unset($pac['bridge_white_manual'], $pac['bridge_ipv4']);
        if ($ip === '-') {
            unset($pac['bridge']);
        } else {
            // Removing a bridge must preserve an independently allowed IP.
            if (in_array($ip, $white, true)) {
                $pac['bridge_white_manual'] = true;
            }
            $pac['bridge'] = $ip;
            if ($clientIp !== null) {
                $pac['bridge_ipv4'] = $clientIp;
            }
            $white[]       = $ip;
            unset($pac['ip_limit'], $pac['ip_count']);
        }
        $pac['white'] = array_values(array_unique($white));
        $this->setPacConf($pac);
        if ($ip !== '-' && !empty($before['ip_limit'])) {
            // Xray reads ip_limit when building its config. Restore the old
            // settings if it rejects the change, before touching nginx.
            $applied = false;
            try {
                $applied = $this->restartXray($this->getXray());
            } finally {
                if (!$applied) {
                    $this->setPacConf($before);
                }
            }
            if (!$applied) {
                return false;
            }
            $this->clearIpLimitLog();
        }
        $this->syncDeny();
        return true;
    }

    // ports the server publishes (docker-compose.yml and the port switches)
    public function mirrorPorts(): array
    {
        $p   = $this->getPorts();
        $tcp = ['80', '443'];
        $udp = $this->ocDisabled() ? [] : ['443'];
        if (!empty($p['ad']['enable'])) {
            $tcp[] = $p['ad']['port'];
        }
        if (!empty($p['dnstt']['enable'])) {
            $udp[] = $p['dnstt']['port'];
        }
        return ['tcp' => $tcp, 'udp' => $udp];
    }

    public function getMirror()
    {
        if (!filter_var($this->ip, FILTER_VALIDATE_IP)) {
            return $this->answer($this->input['callback_id'], $this->i18n('mirror missing ip'), true);
        }
        $template = @file_get_contents(dirname(__DIR__, 2) . '/mirror/start_socat.sh');
        if (!$template) {
            return $this->answer($this->input['callback_id'], $this->i18n('mirror unavailable'), true);
        }
        $ports = $this->mirrorPorts();
        $t     = str_replace(
            ['~ip~', '~tcp~', '~udp~'],
            [$this->ip, implode(' ', $ports['tcp']), implode(' ', $ports['udp'])],
            $template
        );
        $r = $this->sendFile($this->input['from'], new CURLStringFile($t, 'socat.sh', 'application/x-sh'));
        if (empty($r['ok'])) {
            $this->answer($this->input['callback_id'], $this->i18n('mirror unavailable'), true);
        }
    }

    public function menuLang()
    {
        $data = [];
        $lang = [];
        foreach ($this->i18n as $k => $v) {
            $lang = array_merge($lang, array_keys($v));
        }
        $lang = array_unique($lang);
        foreach ($lang as $v) {
            if ($v != $this->language) {
                $data[] = [
                    [
                        'text'          => $v,
                        'callback_data' => "/lang $v",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        return [
            'text' => $this->i18n('Language'),
            'data' => $data,
        ];
    }

    public function configMenu()
    {
        $conf = $this->getPacConf();
        ['behind' => $update, 'branch' => $branch] = $this->gitState();
        $text = [htmlspecialchars('v' . getenv('VER') . " $branch") . ($update ? ' (have updates)' : '')];
        if (!empty($conf['domain'])) {
            $text[] = "<blockquote>";
            array_push($text, ...$this->domainLines());
            $text[] = "</blockquote>";
            $domainButtons = [[
                'text'          => "{$this->i18n('delete')} {$conf['domain']}",
                'callback_data' => '/deldomain',
            ]];
        } else {
            $text[] = $this->i18n('domain explain');
            $domainButtons = [['text' => $this->i18n('install domain'), 'callback_data' => '/domain']];
        }
        if (empty($conf['domain']) || preg_match('~(?:^|\.)nip\.io\.?$~iD', $conf['domain'])) {
            $domainButtons[] = ['text' => $this->i18n('nip.io'), 'callback_data' => '/addNipdomain'];
        }
        $data = [$domainButtons];
        if (!empty($conf['domain'])) {
            if ($cert = $this->nginxGetTypeCert()) {
                switch ($cert) {
                    case 'letsencrypt':
                        $data[] = [
                            [
                                'text'          => $this->i18n('renew SSL'),
                                'callback_data' => "/setSSL letsencrypt",
                            ],
                            [
                                'text'          => $this->i18n('delete SSL'),
                                'callback_data' => "/deletessl",
                            ],
                        ];
                        break;
                    case 'self':
                        $data[] = [
                            [
                                'text'          => $this->i18n('delete SSL'),
                                'callback_data' => "/deletessl",
                            ],
                        ];
                        break;
                }
            } else {
                $data[] = [
                    [
                        'text'          => $this->i18n('Letsencrypt SSL'),
                        'callback_data' => "/setSSL letsencrypt",
                    ],
                    [
                        'text'          => $this->i18n('Self SSL'),
                        'callback_data' => "/selfssl",
                    ],
                ];
            }
        }
        $data[] = [
            [
                'text'          => $this->i18n('Ports'),
                'callback_data' => "/ports",
            ],
            [
                'text'          => $this->i18n('logs'),
                'callback_data' => "/logs",
            ],
            [
                'text'          => $this->i18n('IP ban'),
                'callback_data' => "/ipMenu",
            ],
        ];

        $preferences = [
            [
                'text'          => $this->i18n('lang'),
                'callback_data' => "/menu lang",
            ],
            [
                'text'          => "{$this->i18n('page')}: " . (($conf['limitpage'] ?? null) ?: 5),
                'callback_data' => "/enterPage",
            ],
        ];
        if ($this->isMainAdmin()) {
            $enabled = $this->metricsEnabled($conf);
            $preferences[] = [
                'text' => $this->i18n('load widget') . ' ' . $this->i18n($enabled ? 'on' : 'off'),
                'callback_data' => $enabled ? '/metrics 0' : '/metrics 1',
            ];
        }
        $data[] = $preferences;
        $data[] = [
            [
                'text'          => $this->i18n('export'),
                'callback_data' => "/export",
            ],
            [
                'text'          => $this->i18n('import'),
                'callback_data' => "/import",
            ],
            [
                // backups are only sent encrypted with this password
                'text'          => '🔐 ' . $this->i18n($this->backupKey() ? 'on' : 'off'),
                'callback_data' => "/backupPassword",
            ],
        ];
        $backup = '';
        if (!empty($conf['backup'])) {
            $b      = array_map('trim', explode('/', $conf['backup'], 2));
            $backup = $this->backupSchedule($conf['backup']) ? "{$b[0]} start / {$b[1]} period" : $this->i18n('off') . " {$conf['backup']} - wrong format";
        }
        $data[] = [
            [
                'text'          => $this->i18n('backup') . ': ' . ($backup ?: $this->i18n('off')),
                'callback_data' => "/backup",
            ],
            [
                'text'          => $this->i18n('auto update') . ': ' .  $this->i18n(!empty($conf['autoupdate']) ? 'on' : 'off'),
                'callback_data' => "/autoupdate",
            ],
            [
                'text'          => $this->i18n('auto reset stats') . ': ' . $this->i18n(!empty($conf['reset_monthly']) ? 'on' : 'off'),
                'callback_data' => '/switchMonthlyStats',
            ],
        ];
        $fake = is_file(BOT_DATA . '/www/override.html');
        $cover = [[
            'text'          => $this->i18n('fake html') . ': ' . $this->i18n($fake ? 'on' : 'off'),
            'callback_data' => '/addOverrideHtml',
        ]];
        if ($fake) {
            $cover[] = [
                'text'          => $this->i18n('delete') . ' ' . $this->i18n('fake html'),
                'callback_data' => '/delOverrideHtml',
            ];
        }
        $data[] = $cover;
        $data[] = [
            [
                'text'          => $this->i18n('manage updates'),
                'callback_data' => "/menu update",
            ],
            [
                'text'          => $this->i18n('restart'),
                'callback_data' => "/restart",
            ],
            [
                // new images on GitHub (scripts/images.sh check): how many
                'text'          => $this->i18n('update images') . (($n = count($this->newImages())) ? " 🆕 $n" : ''),
                'callback_data' => "/rebuild",
            ],
        ];
        $data[] = [
            [
                'text'          => "{$this->i18n('add')} {$this->i18n('admin')}",
                'callback_data' => "/addadmin",
            ],
        ];
        $admins = $this->adminConfig();
        foreach ($admins['admin'] as $k => $v) {
            $data[] = [
                [
                    'text'          => ($k === 0 ? '👑 ' : '') . $this->adminLabel($admins, $v),
                    'callback_data' => "/adminCard $v",
                ],
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        return [
            'text' => implode("\n", $text),
            'data' => $data,
        ];
    }

    public function ports()
    {
        $text[] = $this->i18n('config') . ' -> ' . $this->i18n('Ports');
        $c      = $this->portSwitches();
        $data = [];
        foreach (['ad' => '853 AdGuard Home DoT', 'dnstt' => '53 DNSTT'] as $name => $label) {
            $data[] = [[
                'text' => $this->i18n($c[$name] ? 'on' : 'off') . " $label",
                'callback_data' => "/setPort $name " . (int) !$c[$name],
            ]];
        }
        $data[] = [['text' => $this->i18n('back'), 'callback_data' => '/menu config']];
        if (empty($this->input['message_id'])) {
            return $this->send($this->input['chat'], implode("\n", $text), null, $data);
        }
        return $this->update($this->input['chat'], $this->input['message_id'], implode("\n", $text), $data);
    }

    public function setPort(string $service, bool $open)
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $ports = $this->portSwitches();
        if (!isset($ports[$service]) || $ports[$service] === $open) {
            return $this->ports();
        }
        if (trim((string) @file_get_contents('/update/pipe')) !== '') {
            return $this->answer($this->input['callback_id'], 'Busy', true);
        }
        $this->hostCommand($service . ':' . (int) $open, $this->i18n('changing port'));
    }
}
