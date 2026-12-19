<?php
// The real menu, rendered script, settings and nginx includes. No live services.
require __DIR__ . '/lib.php';
define('BOT_DATA', sys_get_temp_dir() . '/mirror-' . bin2hex(random_bytes(6)));
mkdir(BOT_DATA, 0700);
register_shutdown_function(function () {
    $files = new RecursiveDirectoryIterator(BOT_DATA, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($files, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir(BOT_DATA);
});
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
require __DIR__ . '/../app/i18n.php';
if (!class_exists('CURLStringFile')) {
    class CURLStringFile {
        public function __construct(public string $data, public string $postname, public string $mime) {}
    }
}

class MirrorBot extends Bot
{
    public array $switches = ['ad' => false, 'dnstt' => false];
    public bool $ocOff = false;
    public bool $reject = false;
    public int $restarts = 0;
    public int $clears = 0;
    public array $calls = [];
    public function request($method, $data, $json_header = 0)
    {
        $this->calls[] = [$method, $data];
        return ['ok' => true, 'result' => ['message_id' => 91]];
    }
    public function portSwitches(): array { return $this->switches; }
    public function ocDisabled(): bool { return $this->ocOff; }
    public function getXray() { return []; }
    protected function clearIpLimitLog(): void { $this->clears++; }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        $this->restarts++;
        return !$this->reject;
    }
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        return ['rc' => 0, 'err' => '', 'out' => ''];
    }
}

$initial = ['hashbot' => 'fixture', 'white' => ['192.0.2.3'], 'ip_limit' => 60, 'ip_count' => 2];
bot_write_json(BOT_DATA . '/pac.json', $initial);
$b = new MirrorBot('', $i);
foreach (['up' => 'upstream.conf', 'ng' => 'nginx.conf'] as $dir => $file) {
    mkdir(BOT_DATA . "/$dir");
    $conf = file_get_contents(__DIR__ . '/../config/' . ($dir === 'up' ? 'upstream.conf' : 'nginx_default.conf'));
    bot_write(BOT_DATA . "/$dir/$file", $dir === 'up' ? $b->upstreamConf($conf) : $conf);
}
$b->ip = '192.0.2.1';
$b->input = ['chat' => 1, 'from' => 1, 'message_id' => 7, 'message' => '/mirror', 'username' => 'tester', 'callback' => '', 'callback_id' => false];
$b->action();
[$method, $menu] = end($b->calls);
$rows = json_decode($menu['reply_markup'], true)['inline_keyboard'];
check('mirror command and all controls', $method === 'sendMessage'
    && array_column(array_merge(...$rows), 'callback_data') === ['/getMirror', '/setBridge', '/menu']);
$b->input['message'] = '';
$b->input['callback_id'] = 'button';
$b->input['callback'] = '/getMirror';
foreach ([false, true] as $disabled) {
    $b->ocOff = $disabled;
    foreach ([false, true] as $ad) {
        foreach ([false, true] as $dnstt) {
            $b->switches = compact('ad', 'dnstt');
            $b->action();
            [$method, $data] = end($b->calls);
            $file = $data['document'];
            $tcp = $ad ? '80 443 853' : '80 443';
            $udp = trim(($disabled ? '' : '443') . ($dnstt ? ' 53' : ''));
            check("mirror downloads TCP [$tcp], UDP [$udp]", $method === 'sendDocument' && $file->postname === 'socat.sh'
                && str_contains($file->data, "TARGET=\"192.0.2.1\"\nTCP_PORTS=\"$tcp\"\nUDP_PORTS=\"$udp\"")
                && str_contains($file->data, "\nNAME=bridge\n")
                && !str_contains($file->data, '~ip~') && !str_contains($file->data, 'fixture'));
        }
    }
}
$b->ip = '2001:db8::1';
$b->action();
check('IPv6 server can download the script', str_contains(end($b->calls)[1]['document']->data, 'TARGET="2001:db8::1"'));
$b->ip = '';
$b->action();
check('missing server IP refuses download', end($b->calls)[0] === 'answerCallbackQuery');
$b->ip = '192.0.2.1';
$b->input['callback'] = '/setBridge';
$b->action();
check('bridge prompt', $_SESSION['reply'][91]['callback'] === 'setBridge');
$b->setBridge('host.example');
check('invalid bridge does not change settings', $b->getPacConf() === $initial);
$b->reject = true;
$b->setBridge('192.0.2.7');
check('rejected Xray settings leave the old limit and IPs intact', $b->getPacConf() === $initial && !$b->clears
    && !file_exists(BOT_DATA . '/up/deny'));
$b->reject = false;
$b->input['callback'] = '';
$b->input['reply'] = 91;
$b->input['message'] = '192.0.2.3';
$b->reply();
$c = $b->getPacConf();
check('reply saves the bridge once and disables limit', $c['bridge'] === '192.0.2.3'
    && !isset($c['ip_limit']) && !isset($c['ip_count']) && $c['white'] === ['192.0.2.3'] && $b->restarts === 2 && $b->clears === 1);
$b->setBridge('2001:db8::7');
check('switch keeps a manually ignored IP', $b->getPacConf()['white'] === ['192.0.2.3', '2001:db8::7']);
$b->setBridge('192.0.2.9');
check('old automatic exception removed from both nginx configs',
    bot_read(BOT_DATA . '/up/deny') === "allow 192.0.2.3;\nallow 192.0.2.9;\n"
    && bot_read(BOT_DATA . '/ng/limit_exempt.conf') === "192.0.2.3 1;\n192.0.2.9 1;\n");
$b->setBridge('-');
check('removing a bridge preserves earlier manual exceptions', !isset($b->getPacConf()['bridge'])
    && $b->getPacConf()['white'] === ['192.0.2.3'] && $b->restarts === 2);
$b->setBridge('192.0.2.8');
$c = $b->getPacConf();
unset($c['white']);
$b->setPacConf($c);
$b->syncDeny();
check('active bridge stays exempt on ignorelist reset', $b->getPacConf()['white'] === ['192.0.2.8']);
$b->denyIp('192.0.2.8');
check('an explicit block is not silently removed', bot_read(BOT_DATA . '/up/deny') === "deny 192.0.2.8;\n");
done();
