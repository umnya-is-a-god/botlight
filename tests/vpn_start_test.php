<?php
// Run via stdin in the isolated Compose fixture from checks.yml only.
if (getenv('VER') !== 'ci' || getenv('TELEGRAM_API') !== '127.0.0.1') {
    exit(1);
}
require '/app/storage.php';
require '/app/bot.php';
require '/app/i18n.php';
if (bot_config()['key'] !== '12345:test' || is_file('/certs/cert_public')) {
    exit(1);
}

// Keep output buffered while subscription() sets its response headers.
ob_start();
$bot = new class('12345:test', $i) extends Bot {
    public function request($method, $data, $json_header = 0) { return ['ok' => true]; }
    public function userXr($i) {}
    public function testRules(array $list): void
    {
        $this->commitRuleList($this->getPacConf()['rulessetlist'] ?? [], $list);
    }
};
$bot->input = ['chat' => 1, 'from' => 1, 'message_id' => 1, 'callback_id' => 1];
function expectStatus(bool $ok, string $step): void
{
    echo ($ok ? 'ok ' : 'FAIL ') . $step . "\n";
    if (!$ok) {
        exit(1);
    }
}
// Check the generated process rule with the actual sing-box binary in the
// PHP image. Keep the whole connection on loopback. A second rule rejects
// all traffic that misses the process match.
function checkProcessRoute(array $profile, string $alias): bool
{
    $routes = array_values(array_filter($profile['route']['rules'], fn($r) => isset($r['process_name'])));
    $tag = $routes[0]['outbound'] ?? '';
    $out = array_column($profile['outbounds'], null, 'tag');
    if (($out[$tag]['uuid'] ?? null) !== $alias) {
        return false;
    }
    $target = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) explode(':', stream_socket_get_name($target, false))[1];
    $cfg = [
        'log' => ['level' => 'debug'],
        'inbounds' => [['type' => 'socks', 'listen' => '127.0.0.1', 'listen_port' => 18963]],
        'outbounds' => [['type' => 'direct', 'tag' => $tag]],
        'route' => ['rules' => [$routes[0], ['network' => 'tcp', 'action' => 'reject']]],
    ];
    $file = tempnam('/tmp', 'process-route');
    file_put_contents($file, json_encode($cfg, JSON_THROW_ON_ERROR));
    $proc = proc_open(['sing-box', 'run', '-c', $file], [], $pipes);
    try {
        for ($i = 0; $i < 50; $i++) {
            $s = @stream_socket_client('tcp://127.0.0.1:18963', $errno, $errstr, 0.3);
            if ($s) {
                stream_set_timeout($s, 2);
                fwrite($s, "\x05\x01\x00");
                if (fread($s, 2) !== "\x05\x00") {
                    return false;
                }
                fwrite($s, "\x05\x01\x00\x01" . inet_pton('127.0.0.1') . pack('n', $port) . 'local');
                $peer = @stream_socket_accept($target, 3);
                if (!$peer) {
                    return false;
                }
                stream_set_timeout($peer, 2);
                return fread($peer, 5) === 'local';
            }
            usleep(50000);
        }
        return false;
    } finally {
        proc_terminate($proc);
        proc_close($proc);
        unlink($file);
        fclose($target);
    }
}

$menu = fn() => $bot->menu(return: true)[0];
$first = $menu();
expectStatus(str_contains($first, '🟡 Vless') && str_contains($first, '🟡 OpenConnect'), 'fresh installation waits for setup');
$adUsers = array_column($bot->getAdguard()['users'], 'password', 'name');
expectStatus($bot->secret('adpswd') !== '' && $bot->secret('adguard_proxy') !== ''
    && password_verify($bot->secret('adpswd'), $adUsers['admin'] ?? '')
    && password_verify($bot->secret('adguard_proxy'), $adUsers['bot'] ?? ''),
    'AdGuard replaces the locked template account with per-installation credentials');
$bot->adguardSync();
expectStatus($adUsers === array_column($bot->getAdguard()['users'], 'password', 'name'), 'AdGuard keeps existing hashes on sync');
$empty = $bot->getXray();
$active = $empty;
$active['inbounds'][0]['settings']['clients'][] = ['email' => 'fixture', 'id' => $bot->uuid()];
expectStatus($bot->xrayApplyUsers($active) && $bot->xrayRunning() && str_contains($menu(), '🟢 Vless'), 'first user starts Xray');
expectStatus($bot->resetCounters('fixture') && $bot->resetCounters(null), 'read Xray counters through the container API');
foreach (['sing', 'clash'] as $type) {
    foreach (['o', 'd'] as $choice) {
        $bot->choiceTemplate($type, 0, $choice);
        $saved = json_decode(bot_read('/data/xray/xray.json'));
        $user = $saved->inbounds[0]->settings->clients[0];
        expectStatus(is_object($saved->stats) && is_object($saved->policy->levels)
            && ($user->{$type . 'template'} ?? null) === ($choice === 'o' ? base64_encode('origin') : null),
            "$type template $choice keeps the validated config");
    }
}
expectStatus($bot->sshRun('sh /scripts/xray_service.sh restart', 'xr')['rc'] === 0 && $bot->xrayRunning(),
    'standalone Xray restart after individual template changes');

$bot->testRules(['rs123456789abc' => [
    'enabled' => true, 'name' => 'Test', 'target' => 'server-direct', 'seconds' => 86400,
    'behavior' => 'domain', 'links' => [], 'process' => [basename(readlink('/proc/self/exe')) => true],
]]);
$clients = $bot->getXray()['inbounds'][0]['settings']['clients'];
$primary = $clients[0]['id'];
$alias = $clients[0]['appIds']['server-direct'] ?? '';
$runtimeIds = fn() => array_column(bot_read_json('/data/xray/xray.json')['inbounds'][0]['settings']['clients'], 'id');
expectStatus($alias !== '' && $alias !== $primary && count($clients) === 1
    && $runtimeIds() === [$primary, $alias] && $bot->xrayRunning(), 'one visible user with a working application profile');
$_GET = ['s' => $primary, 't' => 'si'];
ob_start();
$bot->subscription();
$profile = json_decode(ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
$_GET = [];
expectStatus(checkProcessRoute($profile, $alias), 'sing-box identifies the running PHP process and uses the generated route');
$bot->testRules([]);
expectStatus($runtimeIds() === [$primary] && $bot->xrayRunning(), 'removing app rule also removes its Xray identity');
expectStatus($bot->xrayApplyUsers($empty) && str_contains($menu(), '🟡 Vless'), 'last user removed returns Xray to idle');

$bot->chocpass('fixture-password');
$bot->chockey('fixture-secret');
$bot->addocus('first');
expectStatus(str_contains($menu(), '🟡 OpenConnect') && is_file('/data/ocserv/ocserv.conf.pending'), 'OC waits for TLS');
$bot->installCert(bot_read('/certs/self_private'), bot_read('/certs/self_public'), 'self');
expectStatus($bot->secret('oc_camouflage') === 'fixture-secret' && str_contains($menu(), '🟢 OpenConnect')
    && $bot->sshRun('occtl show status', 'oc')['rc'] === 0, 'certificate starts OC and refreshes the menu');
expectStatus($bot->sshRun('ID=42 USERNAME=first STATS_BYTES_IN=30 STATS_BYTES_OUT=90 sh /scripts/oc_disconnect.sh', 'oc')['rc'] === 0,
    'write a synthetic OpenConnect disconnect through the installed hook');
$bot->ocTraffic();
expectStatus($bot->ocUserTraffic('first') === [90, 30]
    && $bot->resetOcStats($bot->shortId('first'), true) && $bot->ocUserTraffic('first') === [0, 0],
    'read the disconnect counters and reset from a fresh occtl sample');

$idle = fn() => str_contains($menu(), '🟡 OpenConnect') && str_contains($bot->ocMenu()['text'], 'Add the first user')
    && $bot->sshRun('! pgrep -x ocserv && ! occtl show status', 'oc')['rc'] === 0
    && !preg_match('/^\s*[^#\s]+ ocserv;/m', bot_read('/data/up/upstream.conf'));
$bot->deloc($bot->shortId('first'));
expectStatus($idle(), 'last OC user removed stops the VPN and removes the upstream route');
$bot->chockey('updated-secret');
expectStatus($bot->sshRun('sh /scripts/oc_service.sh sync', 'oc')['rc'] === 0 && $idle(),
    'OC stays idle on config change and boot with no users');
$bot->addocus('new');
$pid = $bot->ssh('cat /run/ocserv.pid', 'oc');
expectStatus((int) $pid > 0 && str_contains($menu(), '🟢 OpenConnect')
    && preg_match('/^\s*[^#\s]+ ocserv;/m', bot_read('/data/up/upstream.conf')), 'first OC user starts VPN and enables its route');
$bot->addocus('second');
$bot->deloc($bot->shortId('new'));
$bot->renOcUs('renamed', $bot->shortId('second'));
expectStatus($bot->getClientsOc() === ['renamed'] && $bot->ssh('cat /run/ocserv.pid', 'oc') === $pid
    && str_contains($menu(), '🟢 OpenConnect'), 'other OC user edits keep the original process');
$bot->deloc($bot->shortId('renamed'));
expectStatus($idle(), 'OC returns to idle after the last renamed user is deleted');
