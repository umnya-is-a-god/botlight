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
            bot_write('/etc/warp/license_key', preg_match('~^[A-Za-z0-9-]{1,64}$~D', $key) ? "$key\n" : '');
        }
    }

    public function warpPlus()
    {
        $this->prompt($this->i18n('prompt warp'), $this->i18n('enter key'), 'addWarpPlus');
    }

    /**
     * New WARP account, profile and keys (wgcf register / generate), with
     * the WARP+ license key if given ("+": the current key, "-": none). It
     * is all made in /etc/warp/new first: only when everything worked does
     * it replace the running profile, and if WireGuard does not come up
     * with it, the previous profile goes back. The tunnel is down while
     * wgcf talks to Cloudflare's API: through a tunnel that does not work
     * the API does not answer either. The account file and the profile
     * never go into the chat.
     */
    public function addWarpPlus($key)
    {
        $chat = $this->input['chat'];
        $log  = '';
        $key  = trim((string) $key);
        if ($key === '+') {
            // re-registration with the current key
            $key = $this->secret('warp');
        } elseif ($key === '-') {
            $key = '';
        }
        // checked before anything starts: the key goes into a sed
        // expression, WARP+ keys are letters, digits and dashes
        if ($key !== '' && !preg_match('~^[A-Za-z0-9-]{1,64}$~D', $key)) {
            $this->send($chat, 'wrong license key');
            return $this->warp();
        }

        // the steps in one message, edited as they go (not a draft:
        // Telegram for Android crashed on those)
        $msg  = 0;
        $show = function ($text) use ($chat, &$msg) {
            if ($msg) {
                $this->update($chat, $msg, $text);
            } else {
                $msg = (int) ($this->send($chat, $text)['result']['message_id'] ?? 0);
            }
        };
        // a step in the wp container: only the exit code is safe to show, wgcf errors may contain secrets
        $step = function ($label, $cmd) use (&$log, $show) {
            $log .= "$label...";
            $show($log);
            $r  = $this->sshRun($cmd, 'wp');
            $ok = $r['rc'] === 0;
            $log .= $ok ? " ok\n" : "\n" . ($r['rc'] === null ? 'no connection to wp' : "exit code {$r['rc']}") . "\n";
            $show($log);
            return $ok;
        };
        $up = 'out=$(wg-quick up /etc/warp/wgcf-profile.conf 2>&1); ec=$?; [ "$ec" -ne 0 ] && printf "%s" "$out" | grep -v "skip sysctl" >&2; exit $ec';
        $fail = function () use (&$log, $step, $show, $up) {
            $this->ssh('rm -rf /etc/warp/new', 'wp');
            if ($step('starting warp with the previous profile', 'ip link show wgcf-profile > /dev/null 2>&1 || [ ! -f /etc/warp/wgcf-profile.conf ] || { ' . $up . '; }')) {
                $show($log . "\nnothing changed: WARP runs with the previous profile");
            }
        };

        $d = '/etc/warp/new';
        // wgcf goes to the API directly; clients going out through WARP wait meanwhile
        if (!$step('stopping warp (clients through it wait)', 'wg-quick down /etc/warp/wgcf-profile.conf > /dev/null 2>&1; ! ip link show wgcf-profile > /dev/null 2>&1')) {
            return $fail();
        }
        if (!$step('registering a new WARP account', "rm -rf $d && mkdir -p $d && cd $d && wgcf register --accept-tos > /dev/null")) {
            return $fail();
        }
        if ($key !== '' && !$step('applying the license key', "cd $d && sed -i 's/^license_key.*/license_key = \"$key\"/' wgcf-account.toml && wgcf update > /dev/null")) {
            return $fail();
        }
        // IPv4 only, no DNS line (scripts/warp_profile.sh, also used by start_wp.sh)
        if (!$step('generating the profile', "cd $d && wgcf generate > /dev/null && sh /scripts/warp_profile.sh wgcf-profile.conf")) {
            return $fail();
        }
        // up is not enough: Cloudflare must see the traffic come through WARP
        $works = 'for i in 1 2 3 4 5; do wgcf trace 2>/dev/null | grep -qE "^warp=(on|plus)$" && exit 0; sleep 2; done; echo "WARP does not answer through the new profile" >&2; exit 1';
        $checkProxy = function () use (&$log, $show) {
            $show($log . 'checking SOCKS…');
            $ok = $this->warpStatus() !== 'off';
            $log .= $ok ? "SOCKS ok\n" : "SOCKS check failed\n";
            $show($log);
            return $ok;
        };
        // the previous profile stays in old/ until the new one is up
        // (start_wp.sh goes back to it if the container restarts meanwhile)
        if (!$step('switching to the new profile', 'cd /etc/warp && wg-quick down /etc/warp/wgcf-profile.conf > /dev/null 2>&1; rm -rf old && mkdir old && { [ ! -f wgcf-profile.conf ] || cp -p wgcf-account.toml wgcf-profile.conf old/; } && mv new/wgcf-account.toml new/wgcf-profile.conf . && rmdir new')
            || !$step('starting warp', $up)
            || !$step('checking warp', $works)
            || !$checkProxy()) {
            // the new profile does not work here: the previous one back
            if ($step('back to the previous profile', 'cd /etc/warp && wg-quick down /etc/warp/wgcf-profile.conf > /dev/null 2>&1; rm -rf new; [ ! -f old/wgcf-profile.conf ] || cp -p old/wgcf-account.toml old/wgcf-profile.conf . ; ' . $up)) {
                $this->ssh('rm -rf /etc/warp/old', 'wp');
            }
            $this->checkWarpStatus(true);
            return $this->warp();
        }
        $this->ssh('rm -rf /etc/warp/old', 'wp');
        $this->setSecret('warp', $key !== '' ? $key : null);
        $this->writeWarpKey();
        $this->syncWarpProfile();
        // the menu shows the new account's exit, not the cached one
        $this->checkWarpStatus(true);

        // all went well: the steps are not needed any more
        if ($msg) {
            $this->delete($chat, $msg);
        }

        $this->warp();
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
        if (!$force && time() - (int) $this->time_warp_status <= 60) {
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
            $reason = 'proxy';
        } else {
            // An IP-only success does not prove that domain traffic works.
            $reason = $this->warpStatus($this->warpTrace('1.1.1.1')) !== 'off' ? 'domain' : 'trace';
        }
        $endpoint = $this->warpEndpoint();
        bot_write($f, "$st\n$exit\n$endpoint\n$reason\n");
    }

    // Read older two-line caches too. Do not retain stale successes.
    public function cachedWarp(): array
    {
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
        if (!is_string($body) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
            return ['errno' => curl_errno($ch)];
        }
        preg_match_all('~^(warp|ip|loc|colo)=(.*)$~m', $body, $m);
        return array_combine($m[1], array_map('trim', $m[2]));
    }

    /**
     * WARP: status and the masked WARP+ key. The account file (private key,
     * access token) and the WireGuard profile never go into the chat: the
     * key and the profile are in the Mini App (secrets).
     */
    public function warp()
    {
        $this->syncWarpProfile();
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('warp');
        // from the cron check (checkWarpStatus): a check now takes seconds
        [$st, $exit, $endpoint, $reason] = $this->cachedWarp();
        $text[] = 'status: ' . ($st === 'off' ? $this->i18n('off') . ' off' : $this->i18n('on') . ' ' . ($st === 'plus' ? 'WARP+' : 'on'));
        $text[] = 'endpoint: ' . ($endpoint !== '' ? htmlspecialchars($endpoint) : '—');
        if ($st === 'off' && in_array($reason, ['stale', 'inactive', 'proxy', 'domain', 'trace'], true)) {
            $text[] = $this->i18n("warp $reason");
        }
        if ($st !== 'off' && $exit !== '') {
            // where the traffic leaves WARP: address, country, Cloudflare data centre
            $text[] = 'exit: ' . htmlspecialchars($exit);
        }
        $text[] = 'warp+ key: ' . ($this->secret('warp') !== '' ? $this->mask($this->secret('warp')) : $this->i18n('off'));
        $data[] = [
            [
                'text'          => $this->i18n('warp+ / re-registration'),
                'callback_data' => "/warpPlus",
            ],
            $this->secretsButton('warp'),
        ];
        $data[] = [['text' => $this->i18n('warp check'), 'callback_data' => '/warpCheck']];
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
