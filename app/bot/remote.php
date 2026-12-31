<?php

// Commands in the other containers (SSH) and configs applied with a test and a way back: methods of class Bot (app/bot.php)
trait BotRemote
{
    private bool $restoring = false;
    private int $lastPendingCheck = 0;

    // A missing result never authorizes a rename. Backups and Xray must
    // succeed now. Other offline services can validate the candidate later.
    public function applyConfig(string $file, string $content, string $service, string $test, int $mode = 0600, ?int $gid = null, bool $checkOnly = false, ?Closure $activate = null): bool
    {
        $dir = [
            'xr' => '/xray',
            'ng' => '/etc/nginx/bot',
            'up' => '/etc/nginx/bot',
            'oc' => '/etc/ocserv',
            'ad' => '/config',
        ][$service];
        return bot_lock($file, function () use ($file, $content, $service, $test, $mode, $gid, $dir, $checkOnly, $activate) {
            bot_write("$file.new", $content, $mode, $gid, false);
            try {
                $r = $test === '' ? ['rc' => null] :
                    $this->sshRun(sprintf($test, escapeshellarg($dir . '/' . basename($file) . '.new')), $service);
                if ($r['rc'] !== 0) {
                    if ($this->restoring || $checkOnly) {
                        throw new RuntimeException("Cannot validate $service configuration");
                    }
                    // This caller maintains a durable pending file until activation.
                    if ($activate !== null) {
                        return false;
                    }
                    if ($r['rc'] === null && $service !== 'xr') {
                        if (!rename("$file.new", "$file.pending")) {
                            throw new RuntimeException("Cannot stage $file");
                        }
                        if (!empty($this->input['chat'])) {
                            $this->send($this->input['chat'], basename($file) . ': ' . $this->i18n('config pending'));
                        }
                        return false;
                    }
                    if (is_file("$file.pending") && !is_link("$file.pending") && bot_read("$file.pending") === $content) {
                        @unlink("$file.pending");
                    }
                    $this->configRejected(basename($file), $service === 'xr' ? 'Xray validation failed. Check the server locally.' : trim($r['err'] . "\n" . $r['out']));
                    return false;
                }
                if ($checkOnly) {
                    return true;
                }
                RestoreJournal::remember($file);
                RestoreJournal::remember("$file.pending");
                if ($this->restoring) {
                    $this->restoreServices[$service] = true;
                }
                $previous = is_file($file) ? bot_read($file) : null;
                // A reload retry must not overwrite the previous good file.
                if ($activate === null || $previous !== $content) {
                    if ($previous !== null) {
                        bot_write("$file.prev", $previous, $mode, $gid, false);
                    }
                    if (!rename("$file.new", $file)) {
                        throw new RuntimeException("cannot write $file");
                    }
                }
                if ($activate !== null && !$activate()) {
                    if ($this->restoring) {
                        throw new RuntimeException("Failed to activate $file");
                    }
                    return false;
                }
                @unlink("$file.pending");
                return true;
            } finally {
                @unlink("$file.new");
            }
        });
    }

    // Only fixed paths and validation commands. No commands from queued data.
    public function retryPendingConfigs(): void
    {
        if (time() - $this->lastPendingCheck < 60) {
            return;
        }
        $this->lastPendingCheck = time();
        foreach ([
            'ocserv/ocserv.conf' => 'oc', 'adguard/AdGuardHome.yaml' => 'ad',
            'ng/nginx.conf' => 'ng', 'up/upstream.conf' => 'up',
            'ng/adguard.conf' => 'ng',
        ] as $path => $service) {
            $file = BOT_DATA . '/' . $path;
            clearstatcache();
            if (!is_file("$file.pending") || ($service === 'oc' && ($this->ocDisabled() || !$this->ocHasCertificate()))) {
                continue;
            }
            $syncPath = bot_lock($file, function () use ($file, $service) {
                clearstatcache();
                if (!is_file("$file.pending") || is_link("$file.pending") || $this->sshRun('true', $service)['rc'] !== 0) {
                    return;
                }
                $content = bot_read("$file.pending");
                // Leave the candidate in place until the validator responds.
                if ($service === 'oc') {
                    $this->applyPendingOcserv($content);
                } elseif ($service === 'ad') {
                    $this->stopAd();
                    try {
                        $this->adguardChanged = $this->applyConfig($file, $content, 'ad', self::AD_TEST);
                    } finally {
                        $this->startAd();
                    }
                } else {
                    $main = in_array(basename($file), ['nginx.conf', 'upstream.conf'], true);
                    $ok = $main ? $this->applyConfig($file, $content, $service, 'nginx -t -q -c %s')
                        : $this->applyNginxInclude($file, $content, $service);
                    if ($ok) {
                        $this->reloadNginx($service);
                        if (basename($file) === 'adguard.conf') {
                            $this->writeWebSecrets();
                        }
                        return basename($file) === 'nginx.conf';
                    }
                }
                return false;
            });
            if ($syncPath) {
                $this->withXrayLock(fn() => $this->syncXrayPath());
            }
        }
        // A bridge or IP list may have changed since validation. Regenerate
        // these two includes under the same lock as the interactive edit.
        if ($this->accessRulesPending()) {
            bot_lock($this->pac, fn() => $this->applyDeny(true));
        }
    }

    // Each include gets its own test file. Validate it in the parent
    // configuration, even if a different include is being changed.
    private function applyNginxInclude(string $file, string $content, string $service, ?Closure $activate = null): bool
    {
        return bot_lock($file, function () use ($file, $content, $service, $activate) {
            $parent = dirname($file) . ($service === 'up' ? '/upstream.conf' : '/nginx.conf');
            $conf = bot_read($parent);
            $include = '/etc/nginx/bot/' . basename($file);
            $conf = str_replace("include $include;", "include $include.new;", $conf, $count);
            if (!$count) {
                throw new RuntimeException('Missing nginx include ' . basename($file));
            }
            bot_write("$file.test", $conf);
            try {
                return $this->applyConfig($file, $content, $service, "nginx -t -q -c $include.test", activate: $activate);
            } finally {
                @unlink("$file.test");
            }
        });
    }

    private function reloadNginx(string $service): string
    {
        $command = $service === 'ng' ? self::NGINX_NG : self::NGINX_UP;
        $r = $this->sshRun("$command -s reload", $service);
        if ($r['rc'] !== 0 && $this->restoring) {
            throw new RuntimeException("Failed to reload $service");
        }
        return $r['out'];
    }

    // the config before the last applyConfig back in place
    public function rollbackConfig(string $file): bool
    {
        return bot_lock($file, fn() => is_file("$file.prev") && rename("$file.prev", $file));
    }

    // a config was not applied: the admin who changed it (or the main admin) is told why
    public function configRejected(string $what, string $error)
    {
        if ($this->restoring) {
            throw new RuntimeException("Rejected configuration $what");
        }
        error_log("config $what rejected: $error");
        try {
            $chat = (int) ($this->input['chat'] ?? 0) ?: (int) ($this->config()['admin'][0] ?? 0);
        } catch (Throwable $e) {
            return;
        }
        if ($chat) {
            $this->send($chat, "$what: the change was not applied, the old config is kept\n<pre>" . htmlspecialchars(mb_substr($error, -3000)) . '</pre>');
        }
    }

    // stdout of a command in a container (see sshRun)
    public function ssh($cmd, $service, $wait = true, $log = '/dev/null')
    {
        return $this->sshRun($cmd, $service, $wait, $log)['out'];
    }

    /**
     * A command in a container over SSH. Returns ['out' => stdout,
     * 'err' => stderr, 'rc' => exit code]; rc is null when the container
     * could not be reached or the command was started in the background
     * ($wait false, its output goes to $log).
     */
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        $res = ['out' => '', 'err' => '', 'rc' => null];
        if ($service === 'oc' && $this->ocDisabled()) {
            return $res;
        }
        try {
            $c = @ssh2_connect($service, 22, ['hostkey' => 'ssh-ed25519']);
            if (empty($c)) {
                throw new Exception("no connection to $service");
            }
            // the container must show its own host key (made by php, ./sshhost)
            $pub = preg_match('~^[a-z]+$~', $service) ? @file_get_contents("/ssh/host_$service.pub") : false;
            $blob = base64_decode(explode(' ', trim((string) $pub))[1] ?? '', true);
            if (!$blob || strcasecmp(ssh2_fingerprint($c, SSH2_FINGERPRINT_SHA1 | SSH2_FINGERPRINT_HEX), sha1($blob)) !== 0) {
                error_log("ssh $service: host key mismatch, command not sent");
                throw new Exception("host key mismatch: $service");
            }
            $a = @ssh2_auth_pubkey_file($c, 'root', '/ssh/key.pub', '/ssh/key');
            if (empty($a)) {
                throw new Exception("auth fail: $service");
            }

            if (!$wait) {
                // nohup: independent of the SSH session, & in the background,
                // the output into $log and the container's log
                $cmd = "nohup sh -c \"$cmd 2>&1 | tee -a $log >&3\" 3>/proc/1/fd/1 </dev/null &";
            } else {
                // the exit code comes as the last line of stdout; the
                // subshell keeps it even if the command calls exit
                $cmd = "(\n$cmd\n)\nprintf '\\n__botrc=%d' \"\$?\"";
            }

            $s = ssh2_exec($c, $cmd);
            if (empty($s)) {
                throw new Exception("exec fail: $service");
            }

            if ($wait) {
                // both streams without blocking: a blocking read of stdout
                // does not see its end while stderr is open (php-ssh2), and
                // a process left in the background may keep stdout open;
                // the exit code line ends the command
                $e = ssh2_fetch_stream($s, SSH2_STREAM_STDERR);
                stream_set_blocking($s, false);
                stream_set_blocking($e, false);
                $deadline = time() + 300;
                while (true) {
                    $o = fread($s, 8192);
                    $r = fread($e, 8192);
                    $res['out'] .= (string) $o;
                    $res['err'] .= (string) $r;
                    if (preg_match('~\n__botrc=(\d+)$~', $res['out'], $m)) {
                        $res['rc']  = (int) $m[1];
                        $res['out'] = substr($res['out'], 0, -strlen($m[0]));
                        break;
                    }
                    if (feof($s) || time() > $deadline) {
                        break;
                    }
                    if ((string) $o === '' && (string) $r === '') {
                        usleep(20000);
                    }
                }
                // what is left on stderr
                for ($i = 0; $i < 5; $i++) {
                    $r = fread($e, 8192);
                    if ((string) $r !== '') {
                        $res['err'] .= $r;
                        $i = 0;
                    } else {
                        usleep(10000);
                    }
                }
                fclose($e);
            } else {
                // a moment for the background command to start
                stream_set_blocking($s, false);
                usleep(100000);
            }

            fclose($s);
            ssh2_disconnect($c);
        } catch (Exception | Error $e) {
            $res['err'] = $e->getMessage();
            if ($this->debugOn()) {
                $this->send($this->input['chat'], htmlspecialchars("ssh $service: " . $e->getMessage()), $this->input['message_id']);
            }
        }
        return $res;
    }
}
