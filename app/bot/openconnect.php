<?php

// OpenConnect (ocserv): config, users, traffic: methods of class Bot (app/bot.php)
trait BotOpenconnect
{
    public function changeCamouflage()
    {
        $this->prompt($this->i18n('enter camouflage key'), $this->i18n('enter camouflage key'), 'chockey');
    }

    public function changeOcDomain()
    {
        $this->prompt($this->i18n('enter subdomain'), $this->i18n('enter subdomain'), 'chOcSubdomain');
    }


    public function changeOcPass()
    {
        $this->prompt($this->i18n('enter pass'), $this->i18n('enter password'), 'chocpass');
    }

    public function addOcUser()
    {
        if ($this->secret('ocserv') === '') {
            return $this->answer($this->input['callback_id'], $this->i18n('oc password first'), true);
        }
        $this->prompt($this->i18n('enter name'), $this->i18n('enter name'), 'addocus');
    }

    /**
     * ocserv.conf in the current format: the disconnect script that counts
     * the traffic (scripts/oc_disconnect.sh), unless one of its own is set.
     */
    public function ocservConf(string $t): string
    {
        // No HTTP Basic challenge for requests without the VPN URL secret.
        $t = preg_replace('~^[ \t]*camouflage_realm[ \t]*=.*(?:\n|$)~m', '', $t);
        if (preg_match('~^disconnect-script\s*=~m', $t)) {
            return $t;
        }
        $line = 'disconnect-script = /scripts/oc_disconnect.sh';
        $n    = preg_replace('~^#disconnect-script\s*=.*$~m', $line, $t, 1, $count);
        return $count ? $n : rtrim($t) . "\n\n$line\n";
    }

    public function restartOcserv($conf)
    {
        // ocserv -t loads the certificate. Without it, keep a candidate.
        $test = $this->ocHasCertificate() ? 'ocserv -t -c %s' : '';
        if (!$this->applyConfig(BOT_DATA . '/ocserv/ocserv.conf', $this->ocservConf((string) $conf), 'oc', $test)) {
            return false;
        }
        if ($this->ocDisabled()) {
            return true;
        }
        $action = $this->secret('ocserv') !== '' && !empty($this->getHashSubdomain('oc')) ? 'restart' : 'stop';
        $rc = $this->sshRun("sh /scripts/oc_service.sh $action", 'oc')['rc'];
        if ($this->restoring && $rc !== 0) {
            throw new RuntimeException('OpenConnect startup unconfirmed');
        }
        if ($rc === 1 && $action === 'restart') {
            if ($this->rollbackConfig(BOT_DATA . '/ocserv/ocserv.conf')) {
                $this->ssh('sh /scripts/oc_service.sh restart', 'oc');
            }
            $this->configRejected('ocserv.conf', 'ocserv did not start with the new config, the previous one is back');
            return false;
        }
        return true;
    }

    // On first boot ocserv could not load a certificate yet. Reloading
    // alone cannot start it. Use the same validated candidate as cron.
    private function applyPendingOcserv(string $content): bool
    {
        if (!$this->restartOcserv($content)) {
            return false;
        }
        if (preg_match('~^camouflage_secret\s*=\s*"([^"\n]*)"~m', $content, $m)) {
            $this->setSecret('oc_camouflage', $m[1]);
        }
        return true;
    }

    private function ocCertificateInstalled(): void
    {
        if ($this->ocDisabled()) {
            return;
        }
        $file = BOT_DATA . '/ocserv/ocserv.conf';
        bot_lock($file, function () use ($file) {
            clearstatcache();
            $pending = "$file.pending";
            if (is_file($pending) && !is_link($pending) && $this->applyPendingOcserv(bot_read($pending))) {
                return;
            }
            $this->ssh('sh /scripts/oc_service.sh reload', 'oc');
        });
    }


    public function chOcSubdomain($domain)
    {
        $pac = $this->getPacConf();
        // a DNS label: it goes into the nginx SNI map, ocserv.conf and the certificate
        $domain = strtolower(trim((string) $domain));
        if ($domain !== '-1' && !preg_match('~^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$~D', $domain)) {
            $this->send($this->input['chat'], 'wrong subdomain: a-z, 0-9, -');
            return $this->menu('oc');
        }
        if ($domain === '-1') {
            unset($pac["oc_domain"]);
        } else {
            $pac["oc_domain"] = $domain;
        }
        $this->setPacConf($pac);
        // addDomain() applies the saved label once a base domain exists.
        if (empty($pac['domain'])) {
            return $this->menu('oc');
        }
        $this->chocdomain($pac['domain']);
        $this->setUpstreamDomainOcserv($pac['domain']);
        // the OpenConnect name is in the certificate: a new one with it
        if (($pac['letsencrypt'] ?? '') === 'letsencrypt') {
            $this->certTask(newName: true);
        }
        $this->menu('oc');
    }

    private function ocConfigForEdit(): string
    {
        $file = BOT_DATA . '/ocserv/ocserv.conf';
        return bot_read(is_file("$file.pending") ? "$file.pending" : $file);
    }

    public function chockey($pass)
    {
        // a quoted value in ocserv.conf and a query string in the client link
        if (!preg_match('#^[A-Za-z0-9._~-]{1,64}$#D', $pass = trim((string) $pass))) {
            $this->send($this->input['chat'], 'wrong secret: 1-64 characters A-Z a-z 0-9 . _ ~ -');
            return $this->menu('oc');
        }
        $c = $this->ocConfigForEdit();
        $t = preg_replace('~^camouflage_secret[^\n]+~sm', "camouflage_secret = \"$pass\"", $c);
        if ($this->restartOcserv($t)) {
            $this->setSecret('oc_camouflage', $pass);
        }
        $this->menu('oc');
    }

    public function chocdomain($domain)
    {
        if ($domain && !$this->validHost($domain)) {
            return;
        }
        $oc = $this->getHashSubdomain('oc');
        $c  = $this->ocConfigForEdit();
        $t  = preg_replace('~^default-domain[^\n]+~sm', "default-domain = $oc.$domain", $c);
        $this->restartOcserv($t);
    }

    public function chocpass($pass)
    {
        // one password for every user: long enough not to be guessed
        if (!$this->validSecret($pass = trim((string) $pass), 12)) {
            $this->send($this->input['chat'], 'wrong password: 12-128 printable characters, no ":"');
            return;
        }
        $this->setSecret('ocserv', $pass);
        $this->ocPasswd(array_fill_keys($this->getClientsOc(), $pass));
        $this->restartOcserv($this->ocConfigForEdit());
        $this->menu('oc');
    }

    public function ocDisabled(): bool
    {
        clearstatcache(true, '/update/oc.disabled');
        return is_dir('/update/oc.disabled');
    }

    protected function ocHasCertificate(): bool
    {
        return is_file('/certs/cert_public') && is_file('/certs/cert_private');
    }

    // The container can be enabled before the VPN has login settings.
    // Only the name of the missing setting is used in the UI.
    private function ocSetupHint(?array $clients = null): string
    {
        $password = $this->secret('ocserv') !== '';
        $needsSecret = $this->secret('oc_camouflage') === ''
            && !preg_match('~^\s*camouflage\s*=\s*false\b~mi', (string) @file_get_contents(BOT_DATA . '/ocserv/ocserv.conf'));
        if (!$password) {
            return $needsSecret ? 'oc credentials needed' : 'oc password first';
        }
        if (empty($this->getPacConf()['domain'])) {
            return 'oc domain needed';
        }
        if (!$this->ocHasCertificate()) {
            return 'oc cert needed';
        }
        if ($needsSecret) {
            return 'oc secret needed';
        }
        return ($clients ?? $this->getClientsOc()) ? '' : 'oc first user';
    }

    private function ocReady(string $hint): ?bool
    {
        return $hint === '' ? $this->listening('oc') : null;
    }

    // A delayed host response must not reopen a menu the user has left.
    private ?array $ocPending = null;

    public function ocPower(string $action, int $page = 0)
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        if (($this->ocPending['until'] ?? 0) > time() || trim((string) @file_get_contents('/update/pipe')) !== '') {
            return $this->answer($this->input['callback_id'], 'Busy', true);
        }
        $start = $action === 'start';
        if ($start !== $this->ocDisabled()) {
            return $this->menu('oc', $page);
        }
        $chat = (int) $this->input['chat'];
        $id = (int) $this->input['message_id'];
        $this->hostCommand($start ? '5' : '4', null);
        // Show the requested switch position immediately. The host can
        // reject it, in which case we restore the actual position below.
        $this->ocPending = ['chat' => $chat, 'id' => $id, 'until' => time() + 60, 'shown' => null, 'page' => $page];
        if ($this->editOcSwitch($chat, $id, !$start, $page)) {
            $this->ocPending['shown'] = !$start;
        }
    }

    private function editOcSwitch(int $chat, int $id, bool $disabled, int $page): bool
    {
        $menu = $this->ocMenu($disabled, $page);
        $r = $this->request('editMessageReplyMarkup', [
            'chat_id' => $chat,
            'message_id' => $id,
            'reply_markup' => json_encode(['inline_keyboard' => $menu['data']]),
        ]);
        if (empty($r['ok']) && !str_contains($r['description'] ?? '', 'message is not modified')) {
            // Retry on the same message, never send a second menu.
            $r = $this->update($chat, $id, $menu['text'], $menu['data']);
        }
        return !empty($r['ok']) || str_contains($r['description'] ?? '', 'message is not modified');
    }

    public function refreshOcButton(int $chat, int $id): void
    {
        $pending = $this->ocPending;
        if (!$pending || $pending['chat'] !== $chat || ($id && $pending['id'] && $pending['id'] !== $id)) {
            return;
        }
        $this->ocPending = null;
        $actual = $this->ocDisabled();
        // After a start the container may be running but ocserv might not be.
        if ($pending['id'] && ($pending['shown'] !== $actual || !$actual)) {
            $this->editOcSwitch($chat, $pending['id'], $actual, $pending['page']);
        }
    }

    public function ocMenu(?bool $disabled = null, int $page = 0)
    {
        $domain = $this->getDomain();
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('ocserv');
        $disabled ??= $this->ocDisabled();
        $users = $this->getClientsOc();
        $hint = $this->ocSetupHint($users);
        if ($hint !== '') {
            $text[] = $this->i18n($hint);
        }
        if (is_file(BOT_DATA . '/ocserv/ocserv.conf.pending')) {
            $text[] = $this->i18n('config pending');
        }
        $data = [];
        if ($this->isMainAdmin()) {
            $ready = $disabled ? false : $this->ocReady($hint);
            if (!$disabled && !$ready && $this->ocPending) {
                $ready = null;
            }
            $label = $this->serviceLight($ready) . ' ' . $this->i18n($disabled ? 'state off' : 'state on');
            if (!$disabled && $ready === false) {
                $label .= ' · ' . $this->i18n('oc unavailable');
            }
            $data[] = [[
                'text' => $label,
                'callback_data' => ($disabled ? '/ocPower start' : '/ocPower stop') . ($page ? " $page" : ''),
            ]];
        }
        // the login link (with the camouflage secret) and the password: in
        // the Mini App (secrets), here only masked
        $oc     = $this->getHashSubdomain('oc');
        $secret = $this->secret('oc_camouflage');
        $password = $this->secret('ocserv');
        $text[] = "https://$oc.$domain/" . ($secret === '' ? '' : '?' . $this->mask($secret));
        $text[] = 'password: ' . ($password === '' ? '—' : $this->mask($password));
        [$down, $up] = $this->ocUserTraffic(null);
        $text[] = '↓' . $this->getBytes($down) . '  ↑' . $this->getBytes($up);
        $data[] = [
            [
                'text'          => $this->i18n('reset stats'),
                'callback_data' => '/resetOcStats',
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('change subdomain'),
                'callback_data' => "/changeOcDomain",
            ],
            [
                'text'          => $this->i18n('change secret'),
                'callback_data' => "/changeCamouflage",
            ],
            [
                'text'          => $this->i18n('change password'),
                'callback_data' => "/changeOcPass",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('add peer'),
                'callback_data' => "/addOcUser",
            ],
            $this->secretsButton('ocserv'),
        ];
        [$clients, $nav] = $this->menuPage($users, $page, 44, '/ocPage');
        $st      = $this->ocTrafficState();
        foreach ($clients as $k => $v) {
            // the traffic next to the name, as in the Xray list
            [$down, $up] = array_map([$this, 'getBytes'], $this->ocUserTraffic($v, $st));
            $data[] = [
                [
                    'text'          => "$v (↓$down  ↑$up)",
                    'callback_data' => '/ocUser ' . $this->shortId($v),
                ],
                [
                    'text'          => $this->i18n('delete'),
                    'callback_data' => '/deloc ' . $this->shortId($v),
                ],
            ];
        }
        if ($nav) {
            $data[] = $nav;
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


    /*
     * OpenConnect traffic, per user (data/octraffic.json):
     *   users:  name => [in, out]   counted so far (in: from the client)
     *   seen:   session id => user, in, out (the tun device's counters at
     *           the last look) and base_in, base_out (what of them is
     *           counted already, or was before a reset)
     *   folded: sessions gone before their final count came: what of
     *           them is counted, to add only the rest when it comes
     * Once a minute (cron) the open sessions are read from occtl and their
     * tun devices; when a session ends, ocserv's disconnect script leaves
     * its exact count in data/octraffic (scripts/oc_disconnect.sh). Without
     * it (ocserv stopped) the last look is what counts.
     */
    public function ocTrafficFile(): string
    {
        return BOT_DATA . '/octraffic.json';
    }

    public function ocTrafficState(): array
    {
        $f = $this->ocTrafficFile();
        $s = is_file($f) ? bot_read_json($f) : [];
        return $s + ['users' => [], 'seen' => [], 'folded' => []];
    }

    public function updateOcTraffic(callable $fn): array
    {
        return bot_update_json($this->ocTrafficFile(), function ($s) use ($fn) {
            return $fn($s + ['users' => [], 'seen' => [], 'folded' => []]);
        }, 0600, null, true);
    }

    // [download, upload] of a user, or of all with null; open sessions included
    public function ocUserTraffic(?string $name, ?array $s = null): array
    {
        $s  ??= $this->ocTrafficState();
        $down = $up = 0;
        foreach ($s['users'] as $u => $t) {
            if ($name === null || (string) $u === $name) {
                $down += (int) ($t['out'] ?? 0);
                $up   += (int) ($t['in'] ?? 0);
            }
        }
        foreach ($s['seen'] as $t) {
            if ($name === null || (string) ($t['user'] ?? '') === $name) {
                $down += max(0, (int) $t['out'] - (int) $t['base_out']);
                $up   += max(0, (int) $t['in'] - (int) $t['base_in']);
            }
        }
        return [$down, $up];
    }

    // cron, once a minute: the open sessions and the ended ones
    public function ocTraffic()
    {
        if (!empty($this->time_oc_traffic) && time() - $this->time_oc_traffic < 60) {
            return;
        }
        $this->time_oc_traffic = time();

        bot_lock($this->ocTrafficFile(), fn() => $this->sampleOcTraffic());
    }

    // The sample, final files and a possible reset are serialized with cron.
    private function sampleOcTraffic(): bool
    {
        // the open sessions: occtl and the counters of their tun devices
        $r = $this->sshRun(<<<'SH'
            occtl --json show users 2>/dev/null || exit 1
            printf '\n__dev\n'
            for d in /sys/class/net/vpns*; do
                [ -d "$d" ] || continue
                echo "${d##*/} $(cat "$d/statistics/rx_bytes") $(cat "$d/statistics/tx_bytes")"
            done
            SH, 'oc');
        $list = null;
        $devs = [];
        if ($r['rc'] === 0 && str_contains($r['out'], "\n__dev\n")) {
            [$json, $dev] = explode("\n__dev\n", $r['out'], 2);
            // no JSON (occtl does not reach ocserv): the sessions are left as they were
            $list = str_starts_with(ltrim($json), '[') ? json_decode($json, true) : null;
            foreach (explode("\n", $dev) as $l) {
                if (preg_match('~^(\S+) (\d+) (\d+)$~', trim($l), $m)) {
                    // rx: what the client sent (ocserv writes it to the device)
                    $devs[$m[1]] = [(int) $m[2], (int) $m[3]];
                }
            }
        }
        $dir   = BOT_DATA . '/octraffic';
        $files = array_filter(glob("$dir/*-*") ?: [], fn ($f) => !str_ends_with($f, '.tmp'));
        $users = $this->getClientsOc();
        if ($this->ocDisabled() || !$users) {
            $list = [];
        }
        $complete = is_array($list) && array_is_list($list);
        foreach ($complete ? $list : [] as $row) {
            if (!isset($row['ID'], $row['Username'], $devs[$row['Device'] ?? ''])) {
                $complete = false;
                break;
            }
        }
        if (!$complete) {
            $list = null; // A partial sample cannot establish a reset boundary.
        }
        $processed = [];
        $this->updateOcTraffic(function ($s) use ($files, $list, $devs, $users, &$processed) {
            $add = function ($user, $in, $out) use (&$s) {
                $s['users'][$user]['in']  = (int) ($s['users'][$user]['in'] ?? 0) + max(0, (int) $in);
                $s['users'][$user]['out'] = (int) ($s['users'][$user]['out'] ?? 0) + max(0, (int) $out);
            };
            // Keep the last reading per (PID, login) for late disconnects.
            // Older versions indexed these records only by PID.
            foreach ($s['folded'] as $id => $t) {
                if (!str_contains((string) $id, ':')) {
                    $s['folded'][$id . ':' . ($t['login'] ?? $t['user'])] = $t;
                    unset($s['folded'][$id]);
                }
            }
            $retire = function ($id, $t) use (&$s, $add) {
                $add($t['user'], $t['in'] - $t['base_in'], $t['out'] - $t['base_out']);
                unset($t['base_in'], $t['base_out']);
                $s['folded'][$id . ':' . ($t['login'] ?? $t['user'])] = $t + ['time' => time()];
            };
            $done = [];
            foreach ($files as $f) {
                $id = substr(basename($f), strpos(basename($f), '-') + 1);
                $l  = explode("\n", (string) @file_get_contents($f));
                if (count($l) < 3 || !preg_match('/^[0-9]+$/D', $l[1]) || !preg_match('/^[0-9]+$/D', $l[2])) {
                    continue;
                }
                $processed[] = $f;
                $login = trim($l[0]);
                $key = "$id:$login";
                $b = $s['seen'][$id] ?? null;
                if ($b !== null && ($b['login'] ?? $b['user']) === $login) {
                    unset($s['seen'][$id]);
                } else {
                    $b = $s['folded'][$key] ?? null;
                }
                $user = (string) ($b['user'] ?? $login);
                $add($user, (int) $l[1] - (int) ($b['base_in'] ?? $b['in'] ?? 0), (int) $l[2] - (int) ($b['base_out'] ?? $b['out'] ?? 0));
                unset($s['folded'][$key]);
                $done[$key] = true;
            }
            if (is_array($list)) {
                $now = [];
                foreach ($list as $u) {
                    $id  = (string) ($u['ID'] ?? '');
                    $dev = (string) ($u['Device'] ?? '');
                    $login = (string) $u['Username'];
                    $started = (int) ($u['raw_connected_at'] ?? 0);
                    $key = "$id:$login";
                    if (isset($done[$key])) {
                        continue;
                    }
                    [$in, $out] = $devs[$dev];
                    $live = isset($s['seen'][$id]);
                    $old = $s['seen'][$id] ?? $s['folded'][$key] ?? null;
                    unset($s['folded'][$key]);
                    if ($old !== null && (($old['login'] ?? $old['user']) !== $login
                        || ($started && !empty($old['started']) && $old['started'] !== $started)
                        || $in < $old['in'] || $out < $old['out'])) {
                        if ($live) {
                            $retire($id, $old);
                            unset($s['folded'][$key]);
                        }
                        $old = null;
                    }
                    $now[$id] = [
                        'user'     => (string) ($old['user'] ?? $login),
                        'login'    => $login,
                        'started'  => $started,
                        'in'       => $in,
                        'out'      => $out,
                        'base_in'  => (int) ($old['base_in'] ?? $old['in'] ?? 0),
                        'base_out' => (int) ($old['base_out'] ?? $old['out'] ?? 0),
                    ];
                }
                // gone without a final count (yet): counted as last seen
                foreach ($s['seen'] as $id => $t) {
                    if (!isset($now[$id])) {
                        $retire($id, $t);
                    }
                }
                $s['seen'] = $now;
            }
            // a final count a day late is not coming
            $s['folded'] = array_filter($s['folded'], fn ($f) => time() - (int) ($f['time'] ?? 0) < 86400);
            // deleted users
            $s['users'] = array_intersect_key($s['users'], array_flip($users));
            return $s;
        });
        foreach ($processed as $f) {
            @unlink($f);
        }
        return $complete && count($processed) === count($files);
    }

    // the traffic of a renamed user goes with the name
    public function ocTrafficRename(string $old, string $new)
    {
        $this->updateOcTraffic(function ($s) use ($old, $new) {
            if (isset($s['users'][$old])) {
                $s['users'][$new] = $s['users'][$old];
                unset($s['users'][$old]);
            }
            foreach (['seen', 'folded'] as $k) {
                foreach ($s[$k] as $id => $t) {
                    if (($t['user'] ?? '') === $old) {
                        $s[$k][$id]['login'] ??= $old;
                        $s[$k][$id]['user'] = $new;
                    }
                }
            }
            return $s;
        });
    }

    // the traffic counted from zero: of all users, or of one (shortId of the name)
    public function resetOcStats(?string $id = null, $nomenu = false)
    {
        $name = $id !== null ? $this->ocName($id) : null;
        if ($id !== null && $name === null) {
            return $this->menu('oc');
        }
        $ok = bot_lock($this->ocTrafficFile(), function () use ($name) {
            if (!$this->sampleOcTraffic()) {
                return false;
            }
            $this->updateOcTraffic(function ($s) use ($name) {
                if ($name === null) {
                    $s['users'] = [];
                } else {
                    unset($s['users'][$name]);
                }
                foreach ($s['seen'] as $sid => $t) {
                    if ($name === null || $t['user'] === $name) {
                        $s['seen'][$sid]['base_in']  = $t['in'];
                        $s['seen'][$sid]['base_out'] = $t['out'];
                    }
                }
                return $s;
            });
            return true;
        });
        if ($nomenu) {
            return $ok;
        }
        if (!$ok) {
            $this->answer($this->input['callback_id'], $this->i18n('oc reset failed'), true);
        }
        return $name !== null ? $this->ocUser($id) : $this->menu('oc');
    }

    // the OpenConnect user with this shortId() of the name, null if gone
    public function ocName(string $id): ?string
    {
        foreach ($this->getClientsOc() as $v) {
            if ($id === $this->shortId($v)) {
                return $v;
            }
        }
        return null;
    }

    public function ocUser(string $id)
    {
        if (($name = $this->ocName($id)) === null) {
            return $this->menu('oc');
        }
        [$down, $up] = $this->ocUserTraffic($name);
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $this->i18n('Menu') . ' -> ' . $this->i18n('ocserv') . ' -> ' . htmlspecialchars($name)
                . "\n↓" . $this->getBytes($down) . '  ↑' . $this->getBytes($up),
            [
                [
                    [
                        'text'          => $this->i18n('rename'),
                        'callback_data' => "/renameOcUser $id",
                    ],
                    [
                        'text'          => $this->i18n('reset stats'),
                        'callback_data' => "/resetOcStats $id",
                    ],
                ],
                [
                    [
                        'text'          => $this->i18n('back'),
                        'callback_data' => '/menu oc',
                    ],
                ],
            ],
        );
    }

    public function renameOcUser(string $i)
    {
        if ($this->secret('ocserv') === '') {
            return $this->answer($this->input['callback_id'], $this->i18n('oc password first'), true);
        }
        $this->prompt($this->i18n('enter name'), $this->i18n('enter name'), 'renOcUs', [$i]);
    }

    // all OpenConnect users share one password: the new name gets it, the old one is removed
    public function renOcUs($name, $i)
    {
        if (($old = $this->ocName((string) $i)) === null) {
            return $this->menu('oc');
        }
        $clients = $this->getClientsOc();
        if (!preg_match('~^[A-Za-z0-9._@-]{1,64}$~D', $name = trim((string) $name))) {
            $this->send($this->input['chat'], 'wrong name: A-Z a-z 0-9 . _ @ -');
            return $this->ocUser($i);
        }
        if ($name === $old) {
            return $this->ocUser($i);
        }
        if (in_array($name, $clients, true)) {
            $this->send($this->input['chat'], "user $name already exists");
            return $this->ocUser($i);
        }
        if (($pass = $this->secret('ocserv')) === '') {
            return $this->menu('oc');
        }
        $this->ocPasswd([$name => $pass], [$old]);
        $this->ocTrafficRename($old, $name);
        return $this->ocUser($this->shortId($name));
    }

    public function deloc($id)
    {
        if (($name = $this->ocName((string) $id)) !== null) {
            $this->ocPasswd([], [$name]);
        }
        $this->menu('oc');
    }

    /**
     * ocserv.passwd ("user:group:hash" lines), written here and not by
     * ocpasswd in the oc container, which gets its configs read-only. The
     * hash is SHA-256 crypt, as ocpasswd makes it. ocserv reads the file on
     * every login. $set: user => password, $delete: users.
     */
    public function ocPasswd(array $set = [], array $delete = [])
    {
        $f = BOT_DATA . '/ocserv/ocserv.passwd';
        $changed = bot_lock($f, function () use ($f, $set, $delete) {
            $before = bot_read($f);
            $lines = [];
            foreach (explode("\n", $before) as $l) {
                if (($l = trim($l)) !== '') {
                    $lines[explode(':', $l)[0]] = $l;
                }
            }
            foreach ($delete as $u) {
                unset($lines[$u]);
            }
            foreach ($set as $u => $p) {
                $group = explode(':', $lines[$u] ?? '')[1] ?? '*';
                $salt  = strtr(substr(base64_encode(random_bytes(12)), 0, 16), '+', '.');
                $lines[$u] = "$u:" . ($group !== '' ? $group : '*') . ':' . crypt((string) $p, '$5$' . $salt . '$');
            }
            $after = $lines ? implode("\n", $lines) . "\n" : '';
            bot_write($f, $after);
            return (bool) $this->ocUserNames($before) !== (bool) $this->ocUserNames($after);
        });
        // Only the first addition and last deletion affect the listener.
        // Other edits must not disconnect users already online.
        if ($changed && !$this->ocDisabled()) {
            $action = $this->ocHasCertificate() ? 'sync' : 'stop';
            $this->ssh("sh /scripts/oc_service.sh $action", 'oc');
            $this->setUpstreamDomainOcserv($this->getPacConf()['domain'] ?? '');
        }
    }

    private function ocUserNames(string $records): array
    {
        preg_match_all('~^([^:#\s]+):[^:\r\n]*:\S~m', $records, $users);
        return $users[1];
    }

    public function getClientsOc()
    {
        return $this->ocUserNames(bot_read(BOT_DATA . '/ocserv/ocserv.passwd'));
    }

    public function addocus($user)
    {
        if (!preg_match('~^[A-Za-z0-9._@-]{1,64}$~D', $user = trim((string) $user))) {
            $this->send($this->input['chat'], 'wrong name: A-Z a-z 0-9 . _ @ -');
            return;
        }
        if (($pass = $this->secret('ocserv')) === '') {
            // a user without the shared password could log in with an empty one
            return $this->menu('oc');
        }
        $this->ocPasswd([$user => $pass]);
        $this->menu('oc');
    }

    public function setUpstreamDomainOcserv($domain)
    {
        if ($domain && !$this->validHost($domain)) {
            return;
        }
        if ($this->ocDisabled() || ($domain && !$this->getClientsOc())) {
            $domain = '';
        }
        $sub   = $this->getHashSubdomain('oc');
        $nginx = bot_read(BOT_DATA . '/up/upstream.conf');
        $t     = preg_replace('~#ocserv.+#ocserv~s', $domain ? "#ocserv\n" . ($sub ? '' : '#' ) . "$sub.$domain ocserv;\n#ocserv" : "#ocserv\n#$sub.\$domain ocserv;\n#ocserv", $this->upstreamConf($nginx));
        $this->applyUpstream($t);
    }
}
