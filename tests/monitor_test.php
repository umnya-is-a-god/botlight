<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';

class MonitorBot extends Bot
{
    public array $state = [];
    public array $calls = [];
    public array $reply = [];
    public int $mockAdmin = 1;
    public array $settings = ['hashbot' => 'demo'];
    public function config(): array { return ['admin' => [$this->mockAdmin]]; }
    public string $mockFile = '';
    public function downloadInput(int $max): ?string { return $this->mockFile; }
    public function setPacConf(array $conf) { $this->settings = $conf; }
    public function getPacConf() { return $this->settings; }
    public function getState(): array { return $this->state; }
    public function updateState(callable $fn): array { return $this->state = $fn($this->state); }
    public bool $ocOff = true;
    public bool $dot = false;
    public function gitState(): array { return ['behind' => 0, 'branch' => 'dev']; }
    public function portSwitches(): array { return ['ad' => $this->dot, 'dnstt' => false]; }
    public function cachedStatus(): ?array { return ['xray' => true, 'ocserv' => true, 'adguard' => true]; }
    public function ocDisabled(): bool { return $this->ocOff; }
    public function cachedWarpStatus() { return 'off'; }
    public function serverMetrics(): array { return ['cpu' => 19, 'io' => 0]; }
    public function request($method, $data, $json_header = 0)
    {
        $this->calls[] = [$method, $data];
        return $this->reply;
    }
}

require __DIR__ . '/../app/i18n.php';
$b = new MonitorBot('', $i);
$b->ocOff = false;
[$menu] = $b->menu(return: true);
check('menu shows both 443 indicators and no nginx', !str_contains($menu, 'nginx')
    && str_contains($menu, "🟢 Vless        🟢 443\n🟢 OpenConnect  🟢 443\n🟢 AdGuard      🔴 off"));
check('port and automation columns aligned', str_contains($menu, "🔴 Warp\n\n🔴 autobackup   🔴 autoblock"));
$b->ocOff = true;
$b->dot = true;
$b->language = 'ru';
[$menu] = $b->menu(return: true);
check('stopped OC and enabled DoT', str_contains($menu, "🔴 OpenConnect  🔴 выключено\n🟢 AdGuard      🟢 853"));
$b->language = 'en';
$d = $b::diskCounters([
    '8 0 sda 0 0 1000 0 0 0 1048 0 0 420 0',
    '8 1 sda1 0 0 1000 0 0 0 1048 0 0 420 0',
    '7 0 loop0 0 0 500 0 0 0 0 0 0 10 0',
]);
check('whole disks only', $d === ['sda' => [2048, 420]]);
$m = $b::usageDelta([0, 100, 25, ['sda' => [0, 0]], 10], [1000000000, 200, 100, $d, 40]);
check('CPU and I/O deltas', $m === ['cpu' => 25, 'iowait' => 30, 'io' => 1.0, 'busy' => 42]);
check('missing disks shown as unknown', $b::usageDelta([0, 0, 0, []], [1, 0, 0, []])['io'] === null);
check('I/O wait threshold', str_contains($b->metricsText($m), '🔴 io'));
$sample = ['cpu' => 14, 'load' => 0.15, 'ram' => 79, 'ramUsed' => 756.8 * 1048576, 'ramTotal' => 960.7 * 1048576,
    'disk' => 43, 'diskFree' => 5.6 * 1073741824, 'io' => 0, 'busy' => 0, 'iowait' => 0];
check('four aligned metric rows', $b->metricsText($sample) === "<code>🟢 cpu   14%     load 0.15\n🟢 ram   79%     756.8MB/960.7MB\n🟢 disk  43%     5.6GB free\n🟢 io    0 MB/s  0% util</code>");
check('critical thresholds', substr_count($b->metricsText(['cpu' => 89, 'ram' => 90, 'disk' => 99, 'busy' => 90]), '🔴') === 3);
check('missing readings stay neutral', substr_count($b->metricsText([]), '⚪') === 4);
$b->input = ['chat' => 1];
check('no unconfirmed widget error', !str_contains($b->menu(return: true)[0], 'INPUT_MEDIA_WIDGET_NOT_ALLOWED'));
$b->reply = ['ok' => false, 'error_code' => 400, 'description' => 'INPUT_MEDIA_WIDGET_NOT_ALLOWED'];
$b->updateMetricsWidget();
$b->updateMetricsWidget();
check('denied widget backs off', count($b->calls) === 1 && $b->state['widget']['retry'] >= time() + 3599);
check('confirmed widget refusal shown in menu', str_contains($b->menu(return: true)[0], 'INPUT_MEDIA_WIDGET_NOT_ALLOWED'));
$b->state['widget']['retry'] = time() - 1;
$b->reply = ['ok' => true, 'result' => ['message_id' => 7]];
$b->updateMetricsWidget();
[$method, $request] = $b->calls[1];
check('automatic retry', $method === 'sendWidget' && $b->state['widget']['id'] === 7);
check('successful widget hides fallback and error', !preg_match('/INPUT_MEDIA_WIDGET_NOT_ALLOWED| MB\/s/', $b->menu(return: true)[0]));
check('size limits', strlen($request['chat_data']) <= 1024 && strlen($request['html']) <= 32768);
$services = json_decode($request['chat_data'], true)['services'];
check('no nginx in widget', !array_key_exists('nginx', $services));
check('service status distinguishes disabled', $services['OC'] === null && $services['VLESS'] && !$services['WARP']);
$b->reply = ['ok' => false, 'error_code' => 429, 'parameters' => ['retry_after' => 120]];
$b->updateMetricsWidget();
check('edits existing widget and respects flood control', $b->calls[2][0] === 'editMessageWidgetData'
    && $b->calls[2][1]['message_id'] === 7 && $b->state['widget']['retry'] >= time() + 119);
$b->state['widget']['retry'] = 1;
$b->reply = ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message to edit not found'];
$b->updateMetricsWidget();
check('deleted message', empty($b->state['widget']['id']));
$b->mockAdmin = 2;
$b->reply = ['ok' => true, 'result' => ['message_id' => 9]];
$b->updateMetricsWidget();
check('current main admin only', $b->calls[4][1]['chat_id'] === 2 && $b->calls[4][0] === 'sendWidget');

$b->settings['rulessetlist'] = array_fill_keys([
    'proxy:12h:https://example.org/list.srs',
    'direct:domain:86400:https://example.org:8443/two.srs',
    'block:3600:https://example.org/blocked.mrs',
    'TeamEU:domain:86400:https://example.org/group.mrs',
    'proxy:domain:86400:https://example.org/default.mrs',
    'bad'
], true);
$c = $b->addClashRuleSet(['add-rule-providers' => true, 'rules' => [['MATCH', 'DIRECT']]]);
check('mihomo destinations', array_column($c['rules'], 2) === ['REJECT', 'TeamEU', 'PROXY']);
check('mihomo default behavior', $c['rule-providers']['https://example.org/blocked.mrs']['behavior'] === 'domain');
$c = bot_read_json(__DIR__ . '/../config/sing.json');
$c = json_decode(str_replace(['~outbound~', '~domain~', '~ip~'], ['proxy', 'vpn.example.org', '192.0.2.1'], json_encode($c)), true);
$c['route'] = $b->addRuleSet($c['route']);
check('sing-box durations', array_column($c['route']['rule_set'], 'update_interval') === ['12h', '86400s']);
check('URL with port', $c['route']['rule_set'][1]['url'] === 'https://example.org:8443/two.srs');
$c['route'] = $b->createRuleSet($c['route'], 'demo', 'vpn.example.org');
$c = $b->singHttpClients($c);
$profile = $b->singRuleDns($c, 'vpn.example.org');
check('local bootstrap only', array_column($profile['route']['rule_set'], 'http_client')
    === ['direct', 'direct', 'bot-rules', 'bot-rules', 'bot-rules']);
$doh = $profile['dns']['servers'][1];
check('DoH uses pinned address and verifies original name', $doh['server'] === '192.0.2.1'
    && !isset($doh['domain_resolver']) && $doh['tls'] === ['enabled' => true, 'server_name' => 'vpn.example.org']);
unset($c['dns']['servers'][0]);
check('custom DNS left intact', $b->singRuleDns($c, 'vpn.example.org') === $c);
$url = 'https://github.com/MetaCubeX/meta-rules-dat/raw/refs/heads/sing/geo/geoip/ru.srs';
$b->input = ['chat' => 1, 'message_id' => 2];
$b->mockFile = "\xEF\xBB\xBFdirect:86400:$url\r\nproxy:60:https://example.org/off.srs;0";
$b->importListFile('', 'rulessetlist');
$sing = $b->addRuleSet(bot_read_json(__DIR__ . '/../config/sing.json')['route']);
check('SRS in seconds imported without enabled column', count($sing['rule_set']) === 1
    && $sing['rule_set'][0]['url'] === $url && $sing['rule_set'][0]['update_interval'] === '86400s');
done();
