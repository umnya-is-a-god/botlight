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
if (!function_exists('yaml_emit')) {
    function yaml_emit($value) { return json_encode($value); }
}
if (!class_exists('CURLStringFile')) {
    class CURLStringFile {
        public function __construct(public string $data, public string $postname, public string $mime) {}
    }
}

class MirrorBot extends Bot
{
    public array $xr;
    public array $switches = ['ad' => false, 'dnstt' => false];
    public bool $ocOff = false;
    public bool $reject = false;
    public int $restarts = 0;
    public int $clears = 0;
    public array $calls = [];
    public array $results = [];
    public array $commands = [];
    public function request($method, $data, $json_header = 0)
    {
        $this->calls[] = [$method, $data];
        return ['ok' => true, 'result' => ['message_id' => 90 + count($this->calls)]];
    }
    public function portSwitches(): array { return $this->switches; }
    public function ocDisabled(): bool { return $this->ocOff; }
    public function getXray() { return $this->xr; }
    public function originTemplate(string $type): array { return bot_read_json(__DIR__ . "/../config/$type.json"); }
    public function respond(string $text): void
    {
        $this->input['callback'] = '';
        $this->input['reply'] = array_key_last($_SESSION['reply']);
        $this->input['message'] = $text;
        $this->reply();
    }
    public function profile(string $type, string $rule = ''): string
    {
        $_GET = ['t' => $type, 's' => $this->xr['inbounds'][0]['settings']['clients'][0]['id'], 'r' => $rule];
        http_response_code(200);
        ob_start();
        $type === 'hp' ? $this->happSubscription() : $this->subscription();
        return ob_get_clean();
    }
    protected function clearIpLimitLog(): void { $this->clears++; }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        $this->restarts++;
        return !$this->reject;
    }
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        $action = $service . (str_contains($cmd, '-s reload') ? ' reload' : ' validate');
        $this->commands[] = $action;
        return ['rc' => array_key_exists($action, $this->results) ? $this->results[$action] : 0, 'err' => '', 'out' => ''];
    }
}

ob_start();
$initial = ['hashbot' => 'fixture', 'domain' => 'vpn.example.org', 'white' => ['192.0.2.3'], 'ip_limit' => 60, 'ip_count' => 2];
bot_write_json(BOT_DATA . '/pac.json', $initial);
$b = new MirrorBot('', $i);
$uid = $b->uuid();
$b->xr = bot_read_json(__DIR__ . '/../config/xray.json');
$b->xr['inbounds'][0]['settings']['clients'][] = ['email' => 'tester', 'id' => $uid];
foreach (['up' => 'upstream.conf', 'ng' => 'nginx.conf'] as $dir => $file) {
    mkdir(BOT_DATA . "/$dir");
    $conf = file_get_contents(__DIR__ . '/../config/' . ($dir === 'up' ? 'upstream.conf' : 'nginx_default.conf'));
    bot_write(BOT_DATA . "/$dir/$file", $dir === 'up' ? $b->upstreamConf($conf) : $conf);
}
$b->ip = '192.0.2.1';
$profiles = function (string $expected) use ($b, $uid): void {
    $host = 'vpn.example.org';
    $si = json_decode($b->profile('si'), true, 512, JSON_THROW_ON_ERROR);
    $cl = $b->profile('cl');
    $cl = function_exists('yaml_parse') ? yaml_parse($cl) : json_decode($cl, true, 512, JSON_THROW_ON_ERROR);
    $routing = $b->happProfile($b->getPacConf(), $uid);
    $hp = json_decode(base64_decode(substr($routing, strlen('happ://routing/onadd/'))), true, 512, JSON_THROW_ON_ERROR);
    check("sing-box uses $expected and keeps TLS host", $si['dns']['servers'][0]['predefined'][$host] === $expected
        && $si['outbounds'][0]['server'] === $host && $si['outbounds'][0]['tls']['server_name'] === $host
        && $si['dns']['servers'][1]['server'] === $expected && $si['dns']['servers'][1]['tls']['server_name'] === $host);
    $rules = array_column($si['http_clients'], null, 'tag')['bot-rules'];
    check('VLESS and local lists skip stale addresses without disabling general DNS caching',
        $si['outbounds'][0]['domain_resolver']['disable_cache'] && $rules['domain_resolver']['disable_cache']
        && $si['experimental']['cache_file']['store_dns']);
    check("Mihomo uses $expected and keeps TLS host", $cl['hosts'][$host] === $expected
        && $cl['proxies'][0]['server'] === $host && $cl['proxies'][0]['servername'] === $host);
    check("Happ Auto uses $expected for both resolvers", $hp['DnsHosts'][$host] === $expected
        && $hp['RemoteDNSIP'] === $expected && $hp['DomesticDNSIP'] === $expected
        && $hp['RemoteDNSDomain'] === "https://$host/dns-queryfixture/$uid"
        && str_contains(base64_decode($b->profile('hp')), "@$host:443"));
    if ($expected !== $b->ip) {
        check('profiles exclude the backend IP', !str_contains(json_encode([$si, $cl, $hp]), $b->ip));
    }
};
$profiles($b->ip);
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
check('bridge prompt', end($_SESSION['reply'])['callback'] === 'setBridge');
$b->setBridge('host.example');
check('invalid bridge does not change settings', $b->getPacConf() === $initial);
$b->reject = true;
$b->setBridge('192.0.2.7');
check('rejected Xray settings leave the old limit and IPs intact', $b->getPacConf() === $initial && !$b->clears
    && !file_exists(BOT_DATA . '/up/deny'));
$b->reject = false;
$b->respond('192.0.2.3');
$c = $b->getPacConf();
check('reply saves the bridge once and disables limit', $c['bridge'] === '192.0.2.3'
    && !isset($c['ip_limit']) && !isset($c['ip_count']) && $c['white'] === ['192.0.2.3'] && $b->restarts === 2 && $b->clears === 1);
check('existing IPv4 setting needs no additional field or prompt', !isset($c['bridge_ipv4']) && empty($_SESSION['reply']));
$profiles('192.0.2.3');
$b->getMirror();
check('socat still targets the main server', str_contains(end($b->calls)[1]['document']->data, 'TARGET="192.0.2.1"'));
$b->bridgePrompt();
$b->respond('2001:db8::7');
check('IPv6 asks for the client IPv4 without applying changes', $b->getPacConf() === $c
    && end($_SESSION['reply'])['args'][0] === '2001:db8::7');
$b->respond('2001:db8::8');
check('invalid second reply preserves previous settings and asks again', $b->getPacConf() === $c && !empty($_SESSION['reply']));
$b->respond('-');
check('cancel leaves the active IPv4 bridge intact', $b->getPacConf() === $c && empty($_SESSION['reply']));
$b->setBridge('2001:db8::7');
$b->respond('198.51.100.8');
$v6 = $b->getPacConf();
check('only outbound IPv6 is exempt, earlier manual IP stays', $v6['bridge'] === '2001:db8::7'
    && $v6['bridge_ipv4'] === '198.51.100.8' && $v6['white'] === ['192.0.2.3', '2001:db8::7']
    && !str_contains(bot_read(BOT_DATA . '/ng/limit_exempt.conf'), '198.51.100.8'));
check('both mirror addresses are visible', str_contains($b->mirrorMenu()['text'], '198.51.100.8')
    && str_contains($b->mirrorMenu()['text'], '2001:db8::7'));
$profiles('198.51.100.8');
$b->setBridge('2001:db8::9');
$b->setBridge('192.0.2.9');
$b->respond('198.51.100.9');
check('stale IPv6 reply cannot overwrite a newer IPv4 bridge', $b->getPacConf()['bridge'] === '192.0.2.9'
    && !isset($b->getPacConf()['bridge_ipv4']));
check('old automatic exception removed from both nginx configs',
    bot_read(BOT_DATA . '/up/deny') === "allow 192.0.2.3;\nallow 192.0.2.9;\n"
    && bot_read(BOT_DATA . '/ng/limit_exempt.conf') === "192.0.2.3 1;\n192.0.2.9 1;\n");
$b->setBridge('-');
check('removing a bridge preserves earlier manual exceptions', !isset($b->getPacConf()['bridge'])
    && $b->getPacConf()['white'] === ['192.0.2.3'] && $b->restarts === 2);
$profiles($b->ip);
$legacy = $v6;
unset($legacy['bridge_ipv4']);
$b->setPacConf($legacy);
check('legacy IPv6 points admin to missing IPv4', str_contains($b->mirrorMenu()['text'], $b->i18n('mirror needs ipv4')));
foreach (['si', 'cl', 'hp'] as $type) {
    check("legacy IPv6 never falls back to backend for $type", $b->profile($type) === '' && http_response_code() === 503);
}
check('installed clients can still fetch rules', str_contains($b->profile('cl', 'warp'), 'payload') && http_response_code() === 200);
$manual = 'happ://routing/add/' . base64_encode('{"Name":"custom","RemoteDNSIP":"203.0.113.1"}');
check('manual and disabled Happ routing stay independent', $b->happProfile($legacy + ['happrouting' => $manual], $uid) === $b->happRoutingLink($manual)
    && $b->happProfile($legacy + ['happMode' => 'off'], $uid) === 'happ://routing/off');
$b->setBridge('2001:db8::7');
$b->respond('198.51.100.8');
mkdir(BOT_DATA . '/templates');
foreach (['si' => 'sing', 'cl' => 'clash'] as $type => $template) {
    $b->saveTemplates($template, ['mine' => $b->originTemplate($template) + ['marker' => 'client-~ip~']]);
    $b->xr['inbounds'][0]['settings']['clients'][0][$template . 'template'] = base64_encode('mine');
    check("custom $template template uses bridge IPv4", str_contains($b->profile($type), 'client-198.51.100.8'));
}
$b->setBridge('-');
check('removal clears both addresses', !isset($b->getPacConf()['bridge']) && !isset($b->getPacConf()['bridge_ipv4']));
$profiles($b->ip);
$b->setBridge('192.0.2.8');
$c = $b->getPacConf();
unset($c['white']);
$b->setPacConf($c);
$b->syncDeny();
check('active bridge stays exempt on ignorelist reset', $b->getPacConf()['white'] === ['192.0.2.8']);
$b->denyIp('192.0.2.8');
check('an explicit block is not silently removed', bot_read(BOT_DATA . '/up/deny') === "deny 192.0.2.8;\n");

// Removing the last automatic exception generates two empty files. The
// active workers may still have the previous IP until each reload succeeds.
$up = BOT_DATA . '/up/deny';
$ng = BOT_DATA . '/ng/limit_exempt.conf';
$b->setPacConf(['hashbot' => 'fixture', 'domain' => 'vpn.example.org']);
$b->setBridge('192.0.2.7');
$b->results = ['up reload' => 1, 'ng reload' => null];
$b->bridgePrompt();
$b->respond('-');
$menu = $b->mirrorMenu();
check('removal saved, both failed reloads pending', !isset($b->getPacConf()['bridge'])
    && bot_read("$up.pending") === '' && bot_read("$ng.pending") === '');
check('no false off on failed reload', str_contains($menu['text'], $b->i18n('nginx access pending'))
    && !str_contains($menu['text'], '🔴') && str_contains($menu['data'][0][1]['text'], '🟡')
    && $menu['data'][1][0]['callback_data'] === '/menu mirror');
$profiles($b->ip);
$retry = new MirrorBot('', $i);
$retry->results = ['up reload' => 1];
$retry->retryPendingConfigs();
check('one confirmed reload only clears its own queue', is_file("$up.pending") && !is_file("$ng.pending")
    && bot_read("$up.prev") === "allow 192.0.2.7;\n" && !$retry->calls);
check('partial recovery still yellow', str_contains($b->mirrorMenu()['data'][0][1]['text'], '🟡'));
$retry = new MirrorBot('', $i);
$retry->retryPendingConfigs();
check('only remaining include retried, confirmed off', $retry->commands === ['up validate', 'up reload']
    && !is_file("$up.pending") && str_contains($b->mirrorMenu()['data'][0][1]['text'], '🔴'));

$b->results = ['ng validate' => 1, 'up validate' => null];
$b->commands = [];
$b->setBridge('192.0.2.8');
check('rejected and unavailable validators leave old files untouched', $b->commands === ['up validate', 'ng validate']
    && bot_read($up) === '' && bot_read($ng) === '' && is_file("$up.pending") && is_file("$ng.pending"));
$b->results = ['ng reload' => 1];
$b->setBridge('192.0.2.9');
check('replacement supersedes pending bridge', !is_file("$up.pending")
    && bot_read("$ng.pending") === "192.0.2.9 1;\n" && str_contains($b->mirrorMenu()['data'][0][1]['text'], '🟡'));
bot_write("$ng.pending", "192.0.2.8 1;\n");
$retry = new MirrorBot('', $i);
$retry->retryPendingConfigs();
check('retry uses current settings instead of stale file', $retry->commands === ['ng validate', 'ng reload']
    && bot_read($ng) === "192.0.2.9 1;\n" && bot_read($up) === "allow 192.0.2.9;\n"
    && !is_file("$ng.pending") && str_contains($b->mirrorMenu()['data'][0][1]['text'], '🟢'));
done();
