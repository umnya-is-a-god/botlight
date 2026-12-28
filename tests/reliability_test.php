<?php
// Use a private data directory with real locks, file writes and
// configuration paths, with injected replies in place of SSH and Telegram.
require __DIR__ . '/lib.php';
define('BOT_DATA', sys_get_temp_dir() . '/botlight-test-' . bin2hex(random_bytes(8)));
if (!mkdir(BOT_DATA, 0700)) {
    exit(1);
}
register_shutdown_function(function () {
    $tree = new RecursiveDirectoryIterator(BOT_DATA, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir(BOT_DATA);
});
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
require __DIR__ . '/../app/exit_manager.php';
foreach (['xray', 'web', 'ng', 'up', 'ocserv', 'adguard', 'dnstt', 'secrets', 'templates'] as $dir) {
    if (!mkdir(BOT_DATA . "/$dir")) {
        exit(1);
    }
}
if (!function_exists('yaml_emit')) {
    function yaml_emit($value) { return json_encode($value); }
}

class ReliabilityBot extends ExitManager
{
    public ?int $rc = 0;
    public ?int $restart = 0;
    public bool $lateFailure = false;
    public bool $passwordFailed = false;
    public int $passwordWrites = 0;
    public bool $launched = false;
    public int $unlockedReads = 0;
    public bool $monitor = false;
    public int $restarts = 0;
    public array $messages = [];

    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        $rc = $this->rc;
        if ($service === 'xr' && str_contains($cmd, 'xray_service.sh restart')) {
            $rc = $this->restart;
            $this->restarts++;
        }
        if ($service === 'dnstt' && str_contains($cmd, 'chpasswd')) {
            $this->passwordWrites++;
            if ($this->passwordFailed) {
                $rc = 1;
            }
        }
        if ($service === 'dnstt' && str_contains($cmd, 'passwd -l vpnbot')) {
            // Run the lock check on a fixture. A failed passwd is only OK
            // when the account is already locked, as on a fresh Alpine image.
            $probe = str_replace(['/etc/shadow', 'passwd -l vpnbot'],
                [escapeshellarg(BOT_DATA . '/dnstt/shadow'), 'false'], $cmd);
            exec($probe, $output, $rc);
        }
        if (str_starts_with($cmd, 'dnstt-server -udp')) {
            $this->launched = true;
        }
        return ['rc' => $rc, 'err' => '', 'out' => ''];
    }
    public function getXray()
    {
        if ($this->monitor && bot_try_lock(BOT_DATA . '/xray.stats', fn() => null)) {
            $this->unlockedReads++;
        }
        return parent::getXray();
    }
    public function mainAdminOnly(): bool { return true; }
    public function config(): array { return ['admin' => [1]]; }
    public function routes() {}
    public function exitRulesMenu(int $page = 0): void {}
    public function xrayCounters(): ?array { return null; }
    public function writeWarpKey() {}
    public function update($chat, $message_id, $text, $button = false, $reply = false, $mode = 'HTML') {}
    public function request($method, $data, $json_header = 0)
    {
        $this->messages[] = $data['text'] ?? '';
        return ['ok' => true];
    }
    public function adguardUp(): bool { return true; }
    public function adguardXrayClients() {}
    public function cloakNginx($reload = true)
    {
        if ($this->lateFailure) {
            throw new RuntimeException('late failure');
        }
    }
    public function dnstt($update = false) {}
    public function redact($f, $end) { $this->redactLog($f, '192.0.2.1', $end); }
}

bot_write_json(BOT_DATA . '/pac.json', ['language' => 'en', 'dnsttDomain' => 'd.example.org']);
bot_write_json(BOT_DATA . '/xray/xray.json', ['inbounds' => [['settings' => ['clients' => []]]]]);
bot_write(BOT_DATA . '/up/upstream.conf', "#domain\nt reality;\n#domain\n");
bot_write(BOT_DATA . '/adguard/AdGuardHome.yaml', "old\n");
$b = new ReliabilityBot('test', []);
$b->input = ['chat' => 1, 'message_id' => 1, 'from' => 1];
$url = fn() => 'vless://' . $b->uuid() . '@edge.example.org:443?security=tls&type=ws';
$b->monitor = true;
$b->restart = 3;
$added = $b->executeExit('add', 'de', $url());
check('saved but blocked by firewall', $added['xray'] === 'blocked' && $added['nodes'][0]['name'] === 'de');
$b->restart = null;
check('lost SSH reply is not proof of startup', $b->executeExit('replace', 'de', $url())['xray'] === 'unknown');
$b->restart = 0;
$b->exitMenu('global', 'warp');
$b->addExitRules('example.org', 'node-de');
$b->monitor = false;
$xr = $b->getXray();
check('menu and Mini App lock before first read', $b->unlockedReads === 0);
check('node, global exit and explicit rule preserved', isset($b->exitNodes($xr)['node-de'])
    && $xr['exitDefault'] === 'warp' && $xr['exitRules']['example.org'] === 'node-de');
check('confirmed startup', $b->executeExit('replace', 'de', $url())['xray'] === 'running');

$b->rc = null;
foreach (['ng', 'up', 'ad', 'oc'] as $service) {
    $file = BOT_DATA . "/test-$service";
    bot_write($file, 'old');
    check("$service offline: only a candidate", !$b->applyConfig($file, 'candidate', $service, 'test %s') &&
        bot_read($file) === 'old' && bot_read("$file.pending") === 'candidate' && !file_exists("$file.new"));
    $b->rc = 0;
    check("$service confirmed: clear pending", $b->applyConfig($file, 'verified', $service, 'test %s') &&
        bot_read($file) === 'verified' && !file_exists("$file.pending") && bot_read("$file.prev") === 'old');
    $b->rc = null;
}
check('unknown process is not running', !$b->xrayRunning());
try {
    $b->applyConfig(BOT_DATA . '/test-xr', 'new', 'xr', 'test %s');
    check('Xray must validate', false);
} catch (RuntimeException $e) {
    check('Xray never pending', !file_exists(BOT_DATA . '/test-xr') && !file_exists(BOT_DATA . '/test-xr.pending'));
}
$boot = new class('test', []) extends Bot {
    public ?int $rc = null;
    public array $commands = [];
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        $this->commands[] = [$service, $cmd];
        return ['rc' => $this->rc, 'err' => '', 'out' => ''];
    }
    public function configRejected(string $what, string $error) {}
};
$ng = BOT_DATA . '/ng/nginx.conf';
check('first boot without a candidate cannot activate nginx', !$boot->bootstrapNginx() && !file_exists($ng));
bot_write("$ng.pending", 'initial');
check('first boot waits for SSH without activating nginx', !$boot->bootstrapNginx() &&
    !file_exists($ng) && bot_read("$ng.pending") === 'initial');
$boot->rc = 1;
check('rejected initial nginx config stays inactive', !$boot->bootstrapNginx() &&
    !file_exists($ng) && !file_exists("$ng.pending") && !file_exists("$ng.new"));
bot_write("$ng.pending", 'initial');
$boot->rc = 0;
$boot->commands = [];
check('first boot tests and activates nginx without reload', $boot->bootstrapNginx() &&
    $boot->commands === [['ng', "nginx -t -q -c '/etc/nginx/bot/nginx.conf.new'"]] &&
    bot_read($ng) === 'initial' && !file_exists("$ng.pending"));
$boot->commands = [];
bot_write("$ng.pending", 'later change');
check('delayed bootstrap leaves active and pending configs alone', $boot->bootstrapNginx() &&
    !$boot->commands && bot_read($ng) === 'initial' && bot_read("$ng.pending") === 'later change');

$b->applyConfig($ng, 'nginx candidate', 'ng', 'nginx -t -q -c %s');
$b->rc = 0;
$b->retryPendingConfigs();
check('retry validates and activates candidate', bot_read(BOT_DATA . '/ng/nginx.conf') === 'nginx candidate'
    && !file_exists(BOT_DATA . '/ng/nginx.conf.pending'));

bot_write(BOT_DATA . '/dnstt/shadow', "vpnbot:!:20000:0:99999:7:::\n");
check('fresh and repeated disabled DNSTT startup', $b->dnsttStart() && $b->dnsttStart() && !$b->launched);
bot_write(BOT_DATA . '/dnstt/shadow', "vpnbot:unlocked:20000:0:99999:7:::\n");
check('DNSTT cannot ignore failure to lock an active account', !$b->dnsttStart() && !$b->launched);
$b->messages = [];
$b->setSecret('dnsttPassword', 'old-test-password');
$b->passwordFailed = true;
$b->setdnsttPassword('new-test-password');
check('chpasswd failure stops DNSTT and keeps old credential', !$b->launched && $b->secret('dnsttPassword') === 'old-test-password');
check('DNSTT error reported without secret', str_contains(implode('', $b->messages), 'DNSTT')
    && !str_contains(implode('', $b->messages), 'new-test-password'));
$b->passwordFailed = false;
$b->setdnsttPassword('new-test-password');
check('DNSTT starts with confirmed credential', $b->launched && $b->secret('dnsttPassword') === 'new-test-password');

$writes = $b->passwordWrites;
$b->launched = false;
$b->messages = [];
$b->setdnsttPassword('0');
check('failed account lock reports an error without changing the saved password',
    !$b->launched && $b->passwordWrites === $writes && $b->secret('dnsttPassword') === 'new-test-password'
    && str_contains(implode('', $b->messages), 'DNSTT'));
bot_write(BOT_DATA . '/dnstt/shadow', "vpnbot:!:20000:0:99999:7:::\n");
$b->setdnsttPassword('0');
check('DNSTT reset clears the password, keeps the domain and stays stopped',
    $b->secret('dnsttPassword') === '' && $b->getPacConf()['dnsttDomain'] === 'd.example.org'
    && $b->dnsttStart() && !$b->launched && $b->passwordWrites === $writes);
$b->setSecret('dnsttPassword', '0');
check('startup clears a previously stored reset marker without setting an SSH password',
    $b->dnsttStart() && !$b->launched && $b->passwordWrites === $writes && $b->secret('dnsttPassword') === '');
$b->setdnsttPassword('0-valid-password');
check('a valid password beginning with zero still enables DNSTT',
    $b->launched && $b->passwordWrites === $writes + 1 && $b->secret('dnsttPassword') === '0-valid-password');

$f = tmpfile();
$path = stream_get_meta_data($f)['uri'];
fwrite($f, "192.0.2.1 remove\n192.0.2.10 keep\n192.0.2.1 partial");
$end = ftell($f);
rewind($f);
file_put_contents($path, " record\n192.0.2.3 late\n", FILE_APPEND);
$b->redact($f, $end);
check('concurrent append, partial record and similar IP survive',
    trim(file_get_contents($path)) === "192.0.2.10 keep\n192.0.2.1 partial record\n192.0.2.3 late");
fclose($f);

$backup = ['pac' => ['language' => 'ru', 'dnsttPassword' => 'restored-only', 'singtemplates' => ['demo' => []]],
    'xray' => ['inbounds' => [['settings' => ['clients' => []]]]], 'ad' => ['dns' => []]];
$paths = ['pac.json', 'xray/xray.json', 'xray/xray.json.prev', 'xray.stats', 'web/xray.json',
    'up/upstream.conf', 'adguard/AdGuardHome.yaml', 'secrets/secrets.json'];
$snapshot = fn() => array_map(fn($p) => bot_read(BOT_DATA . "/$p"), $paths);
$before = $snapshot();
$restore = function () use ($b, $backup) {
    try {
        $b->applyBackup($backup, true);
        return 'ok';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
};
$starts = $b->restarts;
$b->rc = 1;
check('failed preflight changes nothing', $restore() === 'restore rejected' && $before === $snapshot() && $starts === $b->restarts);
$b->rc = 0;
$b->lateFailure = true;
check('late failure rolls back every changed file and restarts Xray',
    $restore() === 'restore reverted' && $before === $snapshot() && $b->restarts === $starts + 2
    && !is_file(BOT_DATA . '/templates/sing.json') && !is_file(BOT_DATA . '/adguard/AdGuardHome.yaml.prev'));
$b->restart = null;
check('unconfirmed recovery is reported', $restore() === 'restore incomplete' && $before === $snapshot());
$b->lateFailure = false;
$b->restart = 0;
check('successful restore keeps local exits', $restore() === 'ok' && $b->getPacConf()['language'] === 'ru'
    && isset($b->exitNodes($b->getXray())['node-de']));
check('editor keeps plus and space template names distinct',
    $b->saveTemplate('A+B', 'sing', '{"id":1}')['status'] && $b->saveTemplate('A B', 'sing', '{"id":2}')['status']
    && $b->getTemplates('sing')['A+B']['id'] === 1 && $b->getTemplates('sing')['A B']['id'] === 2);

$settings = new class('test', []) extends Bot {
    public bool $track = false;
    public int $unlocked = 0;
    public function menu($type = false, $arg = false, $return = false) {}
    public function xray($page = 0) {}
    public function adguardXrayClients() {}
    public function getPacConf()
    {
        if ($this->track && bot_try_lock($this->pac, fn() => null)) {
            $this->unlocked++;
        }
        return parent::getPacConf();
    }
    public function setPacConf(array $conf)
    {
        if ($this->track && bot_try_lock($this->pac, fn() => null)) {
            $this->unlocked++;
        }
        return parent::setPacConf($conf);
    }
};
$settings->setPacConf(['hashbot' => 'demo', 'white' => ['192.0.2.1'], 'adg_allowed' => true]);
$settings->track = true;
$settings->setPage('12');
$settings->setMainOutbound('custom');
$settings->adgAllowed();
$settings->setLang('en');
$settings->setMainOutbound('');
$settings->track = false;
check('setting changes hold the PAC lock for both read and write', !$settings->unlocked);
check('switch and field deletion preserve sibling settings', $settings->getPacConf() === [
    'hashbot' => 'demo', 'white' => ['192.0.2.1'], 'adg_allowed' => false, 'limitpage' => 12, 'language' => 'en',
]);

// Two admins, real state.json, simulated Git and Telegram.
class DeliveryBot extends Bot
{
    public string $head = 'commit-a';
    public array $sent = [];
    public array $replies = [];
    public array $subjects = ['sample <change>'];
    public function config(): array { return ['admin' => [1, 2]]; }
    protected function upstreamCommit(): string { return $this->head; }
    public function newCommits($limit = 10, $to = '@{u}'): array { return $this->subjects; }
    public function versionChange(string $to): string { return 'v1 → v2'; }
    public function request($method, $data, $json_header = 0)
    {
        $this->sent[] = $data;
        return $this->replies ? array_shift($this->replies) : ['ok' => true];
    }
}

$tg = new DeliveryBot('test', []);
$tg->updateState(fn($state) => ['unrelated' => true] + $state);
$tg->replies = [['ok' => false], ['ok' => true]];
$tg->checkVersion();
$tg->checkVersion();
check('one failed delivery does not block the other admin or trigger an immediate retry',
    array_column($tg->sent, 'chat_id') === [1, 2] && str_contains($tg->sent[0]['text'], '&lt;change&gt;')
    && !isset($tg->getState()['bot_updates'][1]));
$tg->time = 0;
$tg->checkVersion();
check('next check retries just the failed chat', array_column($tg->sent, 'chat_id') === [1, 2, 1]);
$tg = new DeliveryBot('test', []);
$tg->checkVersion();
check('restart remembers delivered commit and preserves other state', !$tg->sent && $tg->getState()['unrelated']);
$tg->head = 'commit-b';
$tg->subjects = [str_repeat('я', 1500), str_repeat('ю', 2000), str_repeat('ф', 2500)];
$tg->time = 0;
$tg->replies = [['ok' => true], null];
$tg->checkVersion();
check('new commit split per chat, stop at first missing acknowledgment',
    array_column($tg->sent, 'chat_id') === [1, 1, 2, 2, 2]
    && !isset($tg->sent[0]['reply_markup']) && isset($tg->sent[4]['reply_markup']));
$retry = new DeliveryBot('test', []);
$retry->head = $tg->head;
$retry->subjects = $tg->subjects;
$retry->checkVersion();
check('restart resumes at first unconfirmed part, keyboard on last part',
    array_column($retry->sent, 'chat_id') === [1, 1] && $retry->sent[0]['text'] === $tg->sent[1]['text']
    && !isset($retry->sent[0]['reply_markup']) && isset($retry->sent[1]['reply_markup']));

$long = implode("\n", $tg->subjects);
$chunks = $tg->splitText($long, 3096);
check('uneven lines stay within budget including newlines', array_map('mb_strlen', $chunks) === [1501, 2001, 2500]
    && implode('', $chunks) === $long);
$line = str_repeat('ю😊', 3200);
$parts = $tg->splitText($line, 3096);
check('oversized UTF-8 line is lossless', count($parts) === 3 && implode('', $parts) === $line
    && max(array_map('mb_strlen', $parts)) <= 3096);
$exact = str_repeat('а', 3096) . "\n" . str_repeat('б', 3096);
$parts = $tg->splitText($exact, 3096);
check('newline on exact boundary survives without empty messages', implode('', $parts) === $exact
    && !array_filter($parts, fn($part) => trim($part) === ''));
$source = str_repeat('a', 3095) . '&amp;' . str_repeat('ж', 4000);
$parts = $tg->splitText("<pre><code>$source</code></pre>", 3096);
check('balanced HTML and intact entities', count($parts) === 3 && str_ends_with($parts[0], '&amp;</code></pre>')
    && implode('', array_map('strip_tags', $parts)) === $source
    && !array_filter($parts, fn($part) => !preg_match('~^<pre><code>[^<]+</code></pre>$~uD', $part)));
$plain = str_repeat('<b>текст</b>', 500);
check('plain text keeps literal tags', implode('', $tg->splitText($plain, 103, false)) === $plain);
$tg->sent = [];
$tg->replies = [['ok' => true], ['ok' => false]];
$result = $tg->send(1, $long, 17, [[['text' => 'ok', 'callback_data' => '/menu']]]);
check('a later success cannot hide failure of an earlier part', empty($result['ok']) && count($tg->sent) === 2
    && $tg->sent[0]['reply_to_message_id'] === 17 && !$tg->sent[1]['reply_to_message_id']
    && !isset($tg->sent[1]['reply_markup']));
done();
