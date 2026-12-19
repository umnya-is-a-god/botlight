<?php

// DNSTT tunnel: methods of class Bot (app/bot.php)
trait BotDnstt
{
    // BusyBox passwd -l fails if the account is already locked, including
    // the fresh account created by adduser -D in the DNSTT image.
    private const DNSTT_LOCK = "grep -q '^vpnbot:[!*]' /etc/shadow || passwd -l vpnbot";

    public function dnsttDomain()
    {
        $this->prompt($this->i18n('enter domain'), $this->i18n('enter domain'), 'setdnsttDomain');
    }

    public function dnsttPassword()
    {
        $this->prompt($this->i18n('enter password'), $this->i18n('enter password'), 'setdnsttPassword');
    }

    public function setdnsttPassword(#[SensitiveParameter] $text)
    {
        // the SSH password of the tunnel account, open to anyone who finds the domain
        $text = trim((string) $text);
        if ($text !== '0' && !$this->validSecret($text, 12)) {
            $this->send($this->input['chat'], 'wrong password: 12-128 printable characters, no ":"');
            return;
        }
        $this->dnsttStart($text);
        $this->dnstt(true); // edits the DNSTT menu message
    }

    public function setdnsttDomain($text)
    {
        $c = $this->getPacConf();
        if ($text && !$this->validHost($text = trim((string) $text))) {
            $this->send($this->input['chat'], 'wrong domain');
            return;
        }
        if ($text) {
            $c['dnsttDomain'] = $text;
        } else {
            unset($c['dnsttDomain']);
        }
        $this->setPacConf($c);
        $this->dnsttStart();
        $this->dnstt(true); // edits the DNSTT menu message
    }

    public function dnsttStart(#[SensitiveParameter] ?string $password = null): bool
    {
        $ok = bot_lock(BOT_DATA . '/dnstt/server.key', function () use ($password) {
            $domain = $this->getPacConf()['dnsttDomain'] ?? '';
            $pass = $password ?? $this->secret('dnsttPassword');
            // Older versions could also have saved the reset marker during a password change.
            $reset = $pass === '0';
            if ($reset) {
                $pass = '';
            }
            $run = fn($cmd) => $this->sshRun($cmd, 'dnstt')['rc'] === 0;
            if (!$run('pkill -x dnstt-server 2>/dev/null; [ $? -le 1 ]')) {
                return false;
            }
            $enabled = $domain !== '' && $pass !== '' && $this->validHost($domain);
            if (!$enabled) {
                if (!$run(self::DNSTT_LOCK)) {
                    return false;
                }
            } else {
                if (!file_exists(BOT_DATA . '/dnstt/server.key') &&
                    !$run('dnstt-server -gen-key -privkey-file /dnstt/server.key -pubkey-file /dnstt/server.pub')) {
                    return false;
                }
                if (!$run("printf '%s\\n' " . escapeshellarg("vpnbot:$pass") . ' | chpasswd')) {
                    // A previous login must not stay usable after a failed rotation.
                    $run(self::DNSTT_LOCK);
                    return false;
                }
            }
            if ($password !== null || $reset) {
                $this->setSecret('dnsttPassword', $pass);
            }
            if ($enabled) {
                $this->ssh('dnstt-server -udp :53 -privkey-file /dnstt/server.key ' . escapeshellarg($domain) . ' 127.0.0.1:22', 'dnstt', false, '/logs/dnstt');
            }
            return true;
        });
        if (!$ok) {
            $message = 'DNSTT: SSH account or key update failed. Startup cancelled. Check the DNSTT container.';
            error_log($message);
            if (!empty($this->input['chat'])) {
                $this->send($this->input['chat'], $message);
            }
        }
        return $ok;
    }

    public function dnsttDownload()
    {
        $file = BOT_DATA . '/dnstt/server.pub';
        if (!is_readable($file) || !filesize($file)) {
            return $this->answer($this->input['callback_id'], $this->i18n('dnstt key unavailable'), true);
        }
        $this->sendFile($this->input['from'], curl_file_create($file));
    }

    public function dnstt($update = false)
    {
        $c      = $this->getPacConf();
        $pubkey = (string) @file_get_contents(BOT_DATA . '/dnstt/server.pub');
        $text[] = "dnstt";
        if (!empty($c['dnsttDomain']) && $this->secret('dnsttPassword') !== '') {
            if (!empty($c['domain'])) {
                $text[] = "<pre>set the NS record for {$c['dnsttDomain']}: tns.{$c['domain']}\nset A record for tns.{$c['domain']}: {$this->ip}</pre>";
            }
            // the password: in the Mini App (secrets)
            $text[] = 'account: <code>vpnbot</code>, password: ' . $this->mask($this->secret('dnsttPassword'));
            $text[] = "server name: <code>{$c['dnsttDomain']}</code>";
            $text[] = $pubkey === '' ? $this->i18n('dnstt key unavailable') : "public key: <code>$pubkey</code>";
            $data[] = [
                [
                    'text'          => $this->i18n('download pubkey'),
                    'callback_data' => "/dnsttDownload",
                ],
                $this->secretsButton('dnstt'),
            ];
        } else {
            $text[] = "set subdomain and password";
        }

        $data[] = [
            [
                'text'          => $this->i18n('set subdomain'),
                'callback_data' => "/dnsttDomain",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('set password'),
                'callback_data' => "/dnsttPassword",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu",
            ],
        ];
        if ($update) {
            $this->update(
                $this->input['chat'],
                $this->input['message_id'],
                implode("\n", $text),
                $data ?: false,
            );
        } else {
            $this->send(
                $this->input['chat'],
                implode("\n", $text),
                $this->input['message_id'],
                $data ?: false,
            );
        }
    }
}
