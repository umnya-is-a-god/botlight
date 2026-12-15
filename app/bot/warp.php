<?php

// WARP: account, WARP+ key, status: methods of class Bot (app/bot.php)
trait BotWarp
{
    /**
     * The WARP+ license key for scripts/start_wp.sh, in the warp volume
     * (shared by php and wp only): wp needs no access to the settings.
     */
    public function writeWarpKey()
    {
        $key = $this->secret('warp');
        if (is_dir('/etc/warp')) {
            $this->syncWarpPower();
            bot_write('/etc/warp/license_key', preg_match('~^[A-Za-z0-9-]{1,64}$~D', $key) ? "$key\n" : '');
        }
    }

    protected function warpPowerFile(): string
    {
        return '/etc/warp/disabled';
    }

    private function warpDisabled(): bool
    {
        return !empty($this->getPacConf()['warpoff']);
    }

    // Only the switch crosses into wp. Never mount pac.json there.
    private function syncWarpPower(): void
    {
        bot_write($this->warpPowerFile(), $this->warpDisabled() ? "1\n" : '');
    }

    private ?array $warpStarting = null;

    public function warpPower(string $action): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $this->reapWarpWorker();
        if (is_resource($this->warpWorker)) {
            $this->warp($this->i18n('warp busy'));
            return;
        }
        $disable = $action === 'stop';
        if ($disable !== $this->warpDisabled()) {
            try {
                bot_lock($this->pac, function () use ($disable) {
                    $previous = $conf = $this->getPacConf();
                    if ($disable) {
                        $conf['warpoff'] = 1;
                    } else {
                        unset($conf['warpoff']);
                    }
                    $this->setPacConf($conf);
                    try {
                        $this->syncWarpPower();
                    } catch (Throwable $e) {
                        $this->setPacConf($previous);
                        throw $e;
                    }
                });
            } catch (Throwable $e) {
                $this->warp($this->i18n('warp power failed'));
                return;
            }
            // Never reuse an earlier green status after a stop/start.
            $reason = $disable ? 'disabled' : 'starting';
            bot_write($this->warpCacheFile(), "off\n\n\n$reason\n");
            $this->warpStarting = $disable ? null : $this->input;
        }
        $this->warp();
    }

    // Refresh only the original menu, once cron has verified the proxy.
    public function refreshWarpStart(): void
    {
        if ($this->warpStarting && $this->cachedWarp()[3] !== 'starting') {
            $this->input = $this->warpStarting;
            $this->warpStarting = null;
            $this->warp();
        }
    }

    public function warpPlus()
    {
        if ($this->warpDisabled()) {
            $this->warp();
            return;
        }
        $this->prompt($this->i18n('prompt warp'), $this->i18n('enter key'), 'addWarpPlus');
    }

    // Keep polling while Cloudflare registers the new profile. Pass a key
    // through stdin only, never on a command line or in a job file.
    private $warpWorker = null;

    public function reapWarpWorker(): void
    {
        if (is_resource($this->warpWorker) && !proc_get_status($this->warpWorker)['running']) {
            proc_close($this->warpWorker);
            $this->warpWorker = null;
        }
    }

    public function addWarpPlus(#[SensitiveParameter] $key): void
    {
        if ($this->warpDisabled()) {
            $this->warp();
            return;
        }
        $key = trim((string) $key);
        if ($key !== '+' && $key !== '-' && !preg_match('~^[A-Za-z0-9-]{1,64}$~D', $key)) {
            $this->warp('wrong license key');
            return;
        }
        $this->reapWarpWorker();
        if (is_resource($this->warpWorker)) {
            $this->warp($this->i18n('warp busy'));
            return;
        }
        $this->warpWorker = proc_open([PHP_BINARY, __DIR__ . '/../task.php', 'warp',
            (string) (int) $this->input['chat'], (string) (int) $this->input['message_id']], [
                0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
            ], $pipes);
        if (!is_resource($this->warpWorker)) {
            $this->warp($this->i18n('warp failed'));
            return;
        }
        fwrite($pipes[0], $key . "\n");
        fclose($pipes[0]);
    }

    // Edit the original message throughout. Failure and rollback return
    // to the same keyboard, with only a short result above the buttons.
    public function registerWarp(#[SensitiveParameter] string $key): void
    {
        if ($this->warpDisabled()) {
            $this->warp();
            return;
        }
        $key = $key === '+' ? $this->secret('warp') : ($key === '-' ? '' : $key);
        if ($key !== '' && !preg_match('~^[A-Za-z0-9-]{1,64}$~D', $key)) {
            $this->warp('wrong license key');
            return;
        }
        $progress = function (string $stage) {
            $this->update($this->input['chat'], $this->input['message_id'], "WARP · " . $this->i18n("warp $stage") . '…');
        };
        $step = fn($cmd) => $this->sshRun($cmd, 'wp')['rc'] === 0;
        $up = 'sh /scripts/warp_tunnel.sh connect';
        $down = 'sh /scripts/warp_tunnel.sh down';
        $result = ['warp failed'];
        $restore = false;
        $switched = false;
        try {
            $progress('register');
            $restore = true;
            if (!$step($down)
                || !$step('cd /etc/warp && rm -rf new && mkdir -m 700 new && cd new && timeout -k 3 35 wgcf register --accept-tos >/dev/null 2>&1')) {
                return;
            }
            if ($key !== '') {
                // Both wgcf 2.2 and 2.3 read the license from the account.
                // Keep it out of the SSH command and process list.
                $file = '/etc/warp/new/wgcf-account.toml';
                $toml = preg_replace('/^\h*license_key\h*=.*$/m', '', bot_read($file));
                bot_write($file, rtrim($toml) . "\nlicense_key = \"$key\"\n", lock: false);
                if (!$step('cd /etc/warp/new && timeout -k 3 35 wgcf update >/dev/null 2>&1')) {
                    return;
                }
            }
            if (!$step('cd /etc/warp/new && timeout -k 3 15 wgcf generate >/dev/null 2>&1 && sh /scripts/warp_profile.sh wgcf-profile.conf')) {
                return;
            }
            $progress('switch');
            if (!$step('cd /etc/warp && rm -rf old && mkdir -m 700 old && { [ ! -f wgcf-profile.conf ] || cp -p wgcf-account.toml wgcf-profile.conf old/; }')) {
                return;
            }
            $switched = true;
            if (!$step('cd /etc/warp && mv new/wgcf-account.toml new/wgcf-profile.conf . && rmdir new')
                || !$step($up)) {
                return;
            }
            $progress('probe');
            // The tunnel and its SOCKS listener are separate checks. Allow
            // one retry for the socket that has just started accepting.
            $this->checkWarpStatus(true);
            if ($this->cachedWarpStatus() === 'off') {
                $this->checkWarpStatus(true);
                if ($this->cachedWarpStatus() === 'off') {
                    $result = ['warp socks failed'];
                    return;
                }
            }
            $restore = false;
            $this->setSecret('warp', $key !== '' ? $key : null);
            $this->writeWarpKey();
            $step('rm -rf /etc/warp/old');
            $result = [];
        } finally {
            if ($restore) {
                $step('rm -rf /etc/warp/new');
                if ($switched) {
                    $restored = $step('cd /etc/warp && test -s old/wgcf-profile.conf && test -s old/wgcf-account.toml')
                        && $step($down)
                        && $step('cd /etc/warp && cp -p old/wgcf-account.toml old/wgcf-profile.conf .')
                        && $step($up);
                    if ($restored) {
                        $step('rm -rf /etc/warp/old');
                    }
                } else {
                    $restored = $step($up);
                }
                if ($restored) {
                    $result[] = 'warp restored';
                } else {
                    $result[] = 'warp rollback failed';
                }
                $this->checkWarpStatus(true);
            }
            $this->warp(implode(' ', array_map([$this, 'i18n'], $result)));
        }
    }

    protected function warpCacheFile(): string
    {
        return '/logs/.warp_status';
    }

    // Only the active peer endpoint is returned, never WireGuard keys or the profile.
    public function warpEndpoint(): string
    {
        $endpoint = trim((string) $this->ssh("wg show all endpoints | awk 'NR == 1 {print \$3}'", 'wp'));
        if (preg_match('/^([0-9.]+):([0-9]{1,5})$/D', $endpoint, $m)
            && filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $m[2] > 0 && $m[2] <= 65535) {
            return $endpoint;
        }
        return '';
    }

    public function checkWarpStatus($force = false)
    {
        if ($this->warpDisabled()) {
            return;
        }
        // Give the supervisor a moment to bring the interface back first.
        $starting = $this->cachedWarp()[3] === 'starting';
        if (!$force && ($starting ? time() - filemtime($this->warpCacheFile()) < 4 : time() - (int) $this->time_warp_status <= 60)) {
            return;
        }
        $this->time_warp_status = time();
        $f = $this->warpCacheFile();
        $trace = $this->warpTrace();
        $st = $this->warpStatus($trace);
        // Ignore one transient error. A confirmed non-WARP exit is never healthy.
        if ($st === 'off' && !isset($trace['warp']) && !$force && ++$this->warp_fails < 2 && $this->cachedWarpStatus() !== 'off') {
            return;
        }
        $this->warp_fails = 0;
        $reason = '';
        $exit = '';
        if ($st !== 'off') {
            $ip = filter_var($trace['ip'] ?? '', FILTER_VALIDATE_IP) ?: '?';
            $loc = preg_match('/^[A-Z]{2}$/D', $trace['loc'] ?? '') ? $trace['loc'] : '?';
            $colo = preg_match('/^[A-Z]{3}$/D', $trace['colo'] ?? '') ? $trace['colo'] : '?';
            $exit = "$ip · $loc ($colo)";
        } elseif (isset($trace['warp'])) {
            $reason = 'inactive';
        } elseif (in_array($trace['errno'] ?? 0, [5, 7], true)) {
            $state = trim((string) $this->ssh('cat /run/warp-state 2>/dev/null', 'wp'));
            $reason = in_array($state, ['profile', 'route', 'handshake', 'dns', 'egress'], true) ? $state : 'proxy';
        } else {
            // An IP-only success does not prove that domain traffic works.
            $ipTrace = $this->warpTrace('1.1.1.1');
            $reason = $this->warpStatus($ipTrace) !== 'off' ? 'domain' : 'trace';
        }
        $endpoint = $this->warpEndpoint();
        $details = '';
        if ($st === 'off' && isset($ipTrace)) {
            // Fixed numeric diagnostics only. A curl error string or a
            // trace body may include private endpoints or an unmasked IP.
            $code = static fn($t) => 'cURL ' . (int) ($t['errno'] ?? 0) . ' / HTTP ' . (int) ($t['http'] ?? 0);
            $details = 'DNS: ' . $code($trace) . ' · IP: ' . $code($ipTrace);
        }
        bot_write($f, "$st\n$exit\n$endpoint\n$reason\n" . ($details ? "$details\n" : ''));
    }

    // Read older two-line caches too. Do not retain stale successes.
    public function cachedWarp(): array
    {
        if ($this->warpDisabled()) {
            return ['off', '', '', 'disabled'];
        }
        $f = $this->warpCacheFile();
        clearstatcache(true, $f);
        if (is_file($f) && time() - filemtime($f) < 180) {
            $lines = file($f, FILE_IGNORE_NEW_LINES);
            if (in_array($lines[0] ?? '', ['on', 'plus', 'off'], true)) {
                return array_pad($lines, 4, '');
            }
        }
        return ['off', '', '', 'stale'];
    }

    public function cachedWarpStatus()
    {
        return $this->cachedWarp()[0];
    }

    public function warpStatus(?array $trace = null)
    {
        $trace ??= $this->warpTrace();
        return in_array($trace['warp'] ?? '', ['on', 'plus'], true) ? $trace['warp'] : 'off';
    }

    // Same SOCKS listener as Xray, including remote DNS. Never bypass it
    // through NO_PROXY. Neither SSH to xr nor a curl executable is required.
    public function warpTrace(string $host = 'cloudflare.com'): array
    {
        $ch = curl_init("https://$host/cdn-cgi/trace");
        curl_setopt_array($ch, [
            CURLOPT_PROXY => 'socks5h://10.10.0.13:1080',
            CURLOPT_NOPROXY => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $body = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!is_string($body) || $http !== 200) {
            return ['errno' => curl_errno($ch), 'http' => $http];
        }
        preg_match_all('~^(warp|ip|loc|colo)=(.*)$~m', $body, $m);
        return array_combine($m[1], array_map('trim', $m[2])) + ['http' => $http];
    }

    /**
     * WARP: status and the masked WARP+ key. The account file (private key,
     * access token) and the WireGuard profile never go into the chat: the
     * key and the profile are in the Mini App (secrets).
     */
    public function warp(string $notice = '')
    {
        $this->syncWarpProfile();
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('warp');
        // from the cron check (checkWarpStatus): a check now takes seconds
        $cached = $this->cachedWarp();
        [$st, $exit, $endpoint, $reason] = $cached;
        $text[] = 'status: ' . ($reason === 'starting' ? '⏳' : ($st === 'off'
            ? $this->i18n('off') . ' off'
            : $this->i18n('on') . ' ' . ($st === 'plus' ? 'WARP+' : 'on')));
        $disabled = $reason === 'disabled';
        if (!$disabled) {
            $text[] = 'endpoint: ' . ($endpoint !== '' ? htmlspecialchars($endpoint) : '—');
        }
        if ($st === 'off' && in_array($reason, ['disabled', 'starting', 'stale', 'inactive', 'proxy', 'domain', 'trace', 'profile', 'route', 'handshake', 'dns', 'egress'], true)) {
            $text[] = $this->i18n("warp $reason");
            if (!empty($cached[4])) {
                $text[] = '<code>' . htmlspecialchars($cached[4]) . '</code>';
            }
        }
        if ($st !== 'off' && $exit !== '') {
            // where the traffic leaves WARP: address, country, Cloudflare data centre
            $text[] = 'exit: ' . htmlspecialchars($exit);
        }
        if ($notice !== '') {
            $text[] = htmlspecialchars($notice);
        }
        $text[] = 'warp+ key: ' . ($this->secret('warp') !== '' ? $this->mask($this->secret('warp')) : $this->i18n('off'));
        if ($this->isMainAdmin()) {
            $data[] = [[
                'text' => 'WARP ' . $this->i18n($disabled ? 'off' : 'on'),
                'callback_data' => $disabled ? '/warpPower start' : '/warpPower stop',
            ]];
        }
        if ($disabled) {
            $data[] = [$this->secretsButton('warp')];
        } else {
            $data[] = [
                ['text' => $this->i18n('warp+ / re-registration'), 'callback_data' => '/warpPlus'],
                $this->secretsButton('warp'),
            ];
            $data[] = [['text' => $this->i18n('warp check'), 'callback_data' => '/warpCheck']];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    /**
     * A copy of the WARP WireGuard profile for the Mini App download: the
     * warp volume is root only, the copy is in /data/secrets.
     */
    public function syncWarpProfile()
    {
        $p = @file_get_contents('/etc/warp/wgcf-profile.conf');
        $f = BOT_DATA . '/secrets/warp-profile.conf';
        if (is_string($p) && $p !== '' && $p !== @file_get_contents($f)) {
            bot_write($f, $p, 0640, BOT_GID_SECRET);
        } elseif (($p === false || $p === '') && is_file($f) && !is_file('/etc/warp/wgcf-profile.conf')) {
            @unlink($f);
        }
    }
}
