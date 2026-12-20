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
    public array $commands = [];
    public function hostCommand($cmd, $draft) { $this->commands[] = [$cmd, $draft]; }
    public array $ocUsers = ['test'];
    public function getClientsOc() { return $this->ocUsers; }
    public array $credentials = ['ocserv' => 'fake-password', 'oc_camouflage' => 'fake-link-secret'];
    public bool $ocCert = true;
    public array $listeners = ['xr' => true, 'oc' => true];
    public function secret(string $name): string { return $this->credentials[$name] ?? ''; }
    protected function ocHasCertificate(): bool { return $this->ocCert; }
    protected function listening(string $service): bool { return $this->listeners[$service]; }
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
putenv('VER=1.2.3');
$b = new MonitorBot('', $i);
$b->settings += ['oc_domain' => 'vpn', 'domain' => 'example.org', 'adminhash' => 'test'];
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

// Keep the cached status deliberately stale through the setup transitions.
$setup = new class('', $i) extends MonitorBot {
    public array $clients = [];
    public ?int $idleCheck = 0;
    public function getXray() { return ['inbounds' => [['settings' => ['clients' => $this->clients]]]]; }
    public function getXrayStats() { return []; }
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        return ['rc' => $service === 'xr' && str_contains($cmd, 'xray_service.sh check') ? $this->idleCheck : null,
            'out' => '', 'err' => ''];
    }
};
$setup->input = ['chat' => 1, 'from' => 1, 'message_id' => 42];
$setup->settings = $b->settings;
$setup->listeners = ['xr' => false, 'oc' => false];
$setup->credentials = [];
$setup->ocOff = false;
check('empty services wait despite a green cache', str_contains($setup->menu(return: true)[0],
    "🟡 Vless        🟢 443\n🟡 OpenConnect  🟢 443"));
$setup->xray();
check('VLESS explains idle', str_contains($setup->calls[0][1]['text'], '🟡 Add the first user'));
$setup->idleCheck = 1;
check('a broken supervisor is red even without users', str_contains($setup->menu(return: true)[0], '🔴 Vless'));
$setup->clients = [['email' => 'demo']];
$setup->idleCheck = 0;
check('configured but down is red', str_contains($setup->menu(return: true)[0], '🔴 Vless'));
$setup->listeners['xr'] = true;
check('first client starts VLESS', str_contains($setup->menu(return: true)[0], '🟢 Vless'));
$setup->language = 'ru';
$oc = $setup->ocMenu();
check('OC waiting keeps the stop button', $oc['data'][0][0] === ['text' => '🟡 вкл', 'callback_data' => '/ocPower stop']
    && str_contains($oc['text'], 'Задайте пароль и секретное слово'));
$setup->ocOff = true;
check('disabled wins over incomplete setup', str_contains($setup->menu(return: true)[0], '🔴 OpenConnect  🔴 выключено'));
$setup->ocOff = false;
$setup->credentials['ocserv'] = 'fake-password';
$setup->listeners['oc'] = true;
check('an open port cannot substitute for link setup', str_contains($setup->ocMenu()['text'], 'Задайте секретное слово')
    && str_contains($setup->menu(return: true)[0], '🟡 OpenConnect'));
$setup->credentials['oc_camouflage'] = 'fake-link-secret';
$setup->ocCert = false;
check('OC explains missing TLS', str_contains($setup->ocMenu()['text'], 'TLS-сертификат'));
$setup->ocCert = true;
$setup->ocUsers = [];
check('empty OpenConnect waits for its first user even with all credentials',
    str_contains($setup->menu(return: true)[0], '🟡 OpenConnect  🟢 443')
    && $setup->ocMenu()['data'][0][0] === ['text' => '🟡 вкл', 'callback_data' => '/ocPower stop']
    && str_contains($setup->ocMenu()['text'], 'добавьте первого пользователя'));
$setup->ocOff = true;
check('empty disabled OC remains off', str_contains($setup->menu(return: true)[0], '🔴 OpenConnect  🔴 выключено')
    && $setup->ocMenu()['data'][0][0]['text'] === '🔴 выкл');
$setup->ocOff = false;
$setup->ocUsers = ['test'];
$setup->listeners['oc'] = false;
check('OC failure keeps the stop action', str_contains($setup->menu(return: true)[0], '🔴 OpenConnect  🟢 443')
    && $setup->ocMenu()['data'][0][0] === ['text' => '🔴 вкл · не отвечает', 'callback_data' => '/ocPower stop']);
$setup->listeners['oc'] = true;
check('working OC clears the hint', $setup->ocMenu()['data'][0][0]['text'] === '🟢 вкл'
    && !str_contains($setup->ocMenu()['text'], 'Задайте'));

$b->language = 'en';
$b->input = ['chat' => 1, 'from' => 1, 'message_id' => 7, 'callback_id' => 1, 'callback' => '/ocPower stop', 'message' => ''];
$b->ocOff = false;
$b->language = 'ru';
check('OC status in Russian', $b->ocMenu(false)['data'][0][0]['text'] === '🟢 вкл'
    && $b->ocMenu(true)['data'][0][0]['text'] === '🔴 выкл');
$b->language = 'en';
$on = $b->ocMenu();
check('OC running switch stops the service', $on['data'][0][0] === ['text' => '🟢 on', 'callback_data' => '/ocPower stop']);
$b->reply = ['ok' => true];
$b->action();
check('OC one click shows red before host response', $b->commands === [['4', null]] && count($b->calls) === 1
    && json_decode($b->calls[0][1]['reply_markup'], true)['inline_keyboard'][0][0]['text'] === '🔴 off');
$b->ocOff = true;
$b->refreshOcButton(1, 7);
$off = $b->ocMenu();
check('OC keeps clients and settings', $on['text'] === $off['text'] && array_slice($on['data'], 1) === array_slice($off['data'], 1)
    && str_contains(json_encode($off), 'ocUser') && $off['data'][0][0] === ['text' => '🔴 off', 'callback_data' => '/ocPower start']);
check('OC only edits original keyboard', count($b->calls) === 1 && $b->calls[0][0] === 'editMessageReplyMarkup'
    && $b->calls[0][1]['message_id'] === 7 && json_decode($b->calls[0][1]['reply_markup'], true)['inline_keyboard'] === $off['data']);
$b->input['callback'] = '/ocPower start';
$b->action();
check('OC start immediately shows green', json_decode(end($b->calls)[1]['reply_markup'], true)['inline_keyboard'][0][0]['text'] === '🟢 on');
$b->refreshOcButton(1, 7);
check('OC failure restores red', json_decode(end($b->calls)[1]['reply_markup'], true)['inline_keyboard'][0][0]['text'] === '🔴 off');
$b->action();
$b->update(1, 7, 'other menu');
$b->refreshOcButton(1, 7);
check('OC does not reopen after leaving', $b->commands[1] === ['5', null] && count($b->calls) === 5 && end($b->calls)[0] === 'editMessageText');
$b->action();
check('OC receives host completion even after navigation', count($b->commands) === 4);
$b->input['from'] = 2;
$b->action();
check('OC main admin only', count($b->commands) === 4);
$b->calls = [];
$b->input = [];
$b->reply = [];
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
check('disabled OC is red in the widget', $services['OC'] === false && $services['VLESS'] && !$services['WARP']);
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

$b->input = ['chat' => 2, 'from' => 2, 'message_id' => 42, 'callback_id' => 1, 'callback' => '/metrics 0', 'message' => ''];
$b->settings['domain'] = 'vpn.example.org';
$settings = $b->configMenu();
$rows = $settings['data'];
$callbacks = array_map(fn($row) => array_column($row, 'callback_data'), $rows);
check('automation controls share a row', in_array(['/backup', '/autoupdate', '/switchMonthlyStats'], $callbacks, true));
$html = is_file(BOT_DATA . '/www/override.html') ? ['/addOverrideHtml', '/delOverrideHtml'] : ['/addOverrideHtml'];
check('cover page controls share a row', in_array($html, $callbacks, true));
check('version and branch only above domains in Settings', str_starts_with($settings['text'], "v1.2.3 dev\n<blockquote>\nDomains:")
    && !str_contains($b->menu(return: true)[0], 'v1.2.3 dev'));
unset($b->settings['domain']);
$preferences = array_values(array_filter($rows, fn($row) => in_array('/menu lang', array_column($row, 'callback_data'), true)));
check('widget switch in language row', in_array('/metrics 0', array_column($preferences[0], 'callback_data'), true));
$b->action();
check('switch removes current widget', empty($b->state['widget']) && in_array('deleteMessage', array_column($b->calls, 0), true));
$count = count($b->calls);
$b->updateMetricsWidget();
[$menu] = $b->menu(return: true);
check('disabled skips updates and preserves services', count($b->calls) === $count && !str_contains($menu, ' cpu ') && str_contains($menu, 'Vless'));
$b->input['callback'] = '/metrics 1';
$b->input['from'] = 3;
$b->action();
check('secondary admin cannot enable widget', !$b->metricsEnabled());
$b->input['from'] = 2;
$b->action();
check('enabling restores text before next widget update', str_contains($b->menu(return: true)[0], ' cpu '));
$b->updateMetricsWidget();
check('enabling resumes refresh', end($b->calls)[0] === 'sendWidget');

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
    === ['direct', 'direct', 'bot-rules', 'bot-rules']);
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
$b->limit = 1;
$b->settings['includelist'] = ['unrelated.org' => true, 'one.example' => true, 'two.example' => false, 'xn--e1afmkfd.xn--p1ai' => true];
$b->input = ['from' => 2, 'chat' => 2, 'message_id' => 8, 'callback_id' => 7, 'message' => '', 'callback' => '/pacMenu 0'];
$buttons = function () use ($b) {
    $rows = json_decode(end($b->calls)[1]['reply_markup'], true)['inline_keyboard'];
    return array_column(array_merge(...$rows), 'text', 'callback_data');
};
$b->action();
check('PAC search shows total', $buttons()['/pacSearch'] === '🔍 Search (4)');
check('PAC shows the current page and total', $buttons()['/pacMenu 0'] === '1/4');
$main = array_column(array_merge(...$b->menu(return: true)[1]), 'text', 'callback_data');
check('no PAC count in main menu', $main['/pacMenu 0'] === 'PAC');
$b->filterPac('EXAMPLE');
check('PAC counts only matching pages', $buttons()['/pacMenu 0'] === '1/2');
check('PAC before pagination, includes disabled', $buttons()['/pacSearch'] === '🔍 EXAMPLE (2)' && isset($buttons()['/pacMenu 1'])
    && !isset($buttons()['/deleteAll includelist']));
$b->input['callback'] = '/pacMenu 1';
$b->action();
check('PAC shows the last matching page', $buttons()['/pacMenu 1'] === '2/2');
$id = $b->shortId('two.example');
check('filtered page has stable id', isset($buttons()["/changeincludelist $id 1"]));
$b->input['callback'] = "/changeincludelist $id 1";
$b->action();
check('toggle correct result', $b->settings['includelist']['two.example'] && isset($buttons()['/pacClear']));
$b->input['callback'] = "/deleteincludelist $id 1";
$b->action();
check('delete clamps page', !isset($b->settings['includelist']['two.example']) && $buttons()['/pacSearch'] === '🔍 EXAMPLE (1)');
check('single page needs no navigation', !isset($buttons()['/pacMenu 0']));
$b->filterPac('ПРИМЕР');
check('unicode search', $buttons()['/pacSearch'] === '🔍 ПРИМЕР (1)');
$b->filterPac('nothing');
check('empty result can be reset', $buttons()['/pacSearch'] === '🔍 nothing (0)' && isset($buttons()['/pacClear']));
foreach (['blocklist', 'rulessetlist'] as $type) {
    check("no search outside PAC: $type", !str_contains(json_encode($b->listPac($type, 0, 'test')), 'pacSearch'));
}
$b->input['callback'] = '/pacClear';
$b->action();
check('reset all pages', isset($buttons()['/pacMenu 2']) && !isset($buttons()['/pacClear']));
$b->filterPac('nothing');
$b->addInclude('new.example', 'includelist');
check('adding domain clears filter', !isset($_SESSION['pacSearch']));
$ips = ['192.0.2.1', '192.0.2.2', '192.0.2.3'];
$b->settings['deny'] = $ips;
$b->denyList();
check('blocklist wraps from first to last', $buttons()['/denyList 0 0'] === '1/3'
    && $buttons()['/denyList 2 0'] === '<<' && $buttons()['/denyList 1 0'] === '>>');
$b->settings['white'] = $ips;
$b->denyList(2, 1);
check('ignorelist wraps to first without changing list', $buttons()['/denyList 2 1'] === '3/3'
    && $buttons()['/denyList 0 1'] === '>>');
$b->analysisCache = tempnam(sys_get_temp_dir(), 'analysis');
file_put_contents($b->analysisCache, json_encode(['time' => time(), 'ip' => array_fill_keys($ips, 1)]));
$b->settings['deny'] = [$ips[0]];
$b->settings['white'] = [];
$b->analysisIp(1);
unlink($b->analysisCache);
check('analysis page count excludes blocked IPs', $buttons()['/analysisIp 1'] === '2/2');
$b->input['callback'] = '/rebuild';
foreach (['ru' => ['05:23 МСК', '24 часа', 'пакетов Alpine'], 'en' => ['02:23 UTC', '24 hours', 'Alpine package']] as $lang => $terms) {
    $b->language = $lang;
    $b->action();
    $text = end($b->calls)[1]['text'];
    check("image schedule and update policy in $lang", array_filter($terms, fn($term) => !str_contains($text, $term)) === []
        && isset($buttons()['/rebuildYes']));
}
// No network calls. Feed the cron step GitHub releases and Telegram replies.
class SeriesBot extends MonitorBot
{
    public array $releases = [];
    public int $checks = 0;
    public string $installed = '1.14.9';
    protected function installedSingBoxVersion(): string { return $this->installed; }
    protected function singBoxReleases(): array { $this->checks++; return $this->releases; }
}
$now = 1800000000;
$stable = static fn(string $tag, int $age = 72 * 3600) => [
    'tag_name' => $tag, 'draft' => false, 'prerelease' => false,
    'published_at' => gmdate('Y-m-d\TH:i:s\Z', $now - $age),
];
$preview = new SeriesBot('', $i);
$preview->reply = ['ok' => true];
$preview->releases = [
    $stable('v1.15.0-alpha.3'), $stable('v1.15.0-beta.4'), $stable('v1.15.0-rc.1'),
    ['prerelease' => true] + $stable('v1.15.0'), ['draft' => true] + $stable('v1.16.0'),
];
$preview->checkSingBoxSeries($now);
check('alpha, beta, RC, GitHub prereleases and drafts never alert', !$preview->calls && !$preview->state);
$preview->releases = [$stable('v1.15.0', 0)];
$preview->checkSingBoxSeries($now + 86400);
$preview->checkSingBoxSeries($now + 72 * 3600 - 1);
check('older previews do not shorten the stable wait', !$preview->calls);
$preview->checkSingBoxSeries($now + 72 * 3600);
check('stable release after previews gets its own 72-hour timer', count($preview->calls) === 1);

$s = new SeriesBot('', $i);
$s->language = 'ru';
$s->mockAdmin = 42;
$s->reply = ['ok' => true];
$s->state = ['image_versions' => ['php' => '8.3.38']];
$s->releases = [
    $stable('v1.15.1', 300), $stable('v1.15.0'), $stable('v1.14.10'), $stable('v1.9.9'),
    $stable('v1.16.0-beta.1'), ['prerelease' => true] + $stable('v2.0.0'),
    ['draft' => true] + $stable('v3.0.0'), $stable('v4.0.0<a>'), ['tag_name' => 'v5.0.0'],
    ['published_at' => 'last year'] + $stable('v6.0.0'),
];
$s->checkSingBoxSeries($now - 2);
$s->checkSingBoxSeries($now - 1);
check('no early or non-stable alerts and no per-tick API calls', !$s->calls && $s->checks === 1);
$s->checkSingBoxSeries($now);
$notice = $s->calls[0][1] ?? [];
check('first stable patch triggers one main-admin alert at 72h despite a newer patch', count($s->calls) === 1
    && $notice['chat_id'] === 42 && str_contains($notice['text'], 'Новая серия sing-box 1.15.x')
    && str_contains($notice['text'], 'releases/tag/v1.15.0"') && str_contains($notice['text'], '1.14.9')
    && $s->state['image_versions'] === ['php' => '8.3.38'] && !$s->commands);

$after = new SeriesBot('', $i);
$after->state = $s->state;
$after->releases = [$stable('v1.15.2'), $stable('v1.15.0')];
$after->checkSingBoxSeries($now);
check('restart and further patches do not repeat the series', !$after->calls);
$after->releases = [$stable('v2.0.0'), $stable('v1.16.0')];
$after->reply = ['ok' => false];
$after->checkSingBoxSeries($now + 86400);
check('failed Telegram delivery leaves the next series pending', count($after->calls) === 1 && $after->state === $s->state);
$after->reply = ['ok' => true];
$after->checkSingBoxSeries($now + 86400 + 3600);
check('next minor and major each notify once in order', count($after->calls) === 3
    && str_contains($after->calls[1][1]['text'], 'New sing-box series 1.16.x')
    && str_contains($after->calls[2][1]['text'], 'New sing-box series 2.0.x')
    && $after->state['singbox_series_notified'] === '2.0' && !$after->commands);
$after->checkSingBoxSeries($now + 2 * 86400 + 3600);
check('no repeat after 24 hours', count($after->calls) === 3);
$s = new SeriesBot('', $i);
$s->installed = '2.1.0';
$s->releases = [$stable('v1.16.0'), $stable('v2.1.1')];
$s->checkSingBoxSeries($now);
check('installed version sets the comparison floor', !$s->calls);
$s = new SeriesBot('', $i);
$s->mockAdmin = 0;
$s->checkSingBoxSeries($now);
check('no release request without an admin', !$s->checks);
$s->mockAdmin = 42;
$s->checkSingBoxSeries($now + 3600);
$s->checkSingBoxSeries($now + 3601);
check('empty upstream response backs off without advancing state', $s->checks === 1 && !$s->state && !$s->calls);

$b->calls = [];
$report = "v2.1.1 → v2.2\nUpdating 123abcd..abcdef0\nFast-forward\n"
    . str_repeat(" app/a&b<1>.php | 42 +++++++-----\n", 120) . " 120 files changed";
$b->sendUpdateReport(1, $report, 42);
$parts = [];
$valid = true;
foreach ($b->calls as [$method, $data]) {
    $html = $data['text'];
    $valid = $valid && $method === 'sendMessage' && $data['chat_id'] === 1
        && $data['reply_to_message_id'] === ($parts ? null : 42)
        && $data['parse_mode'] === 'HTML' && mb_strlen($html) <= 3096
        && str_starts_with($html, '<pre>') && str_ends_with($html, '</pre>') && !str_contains($html, '<1>');
    $parts[] = html_entity_decode(substr($html, 5, -6));
}
check('long update reports keep complete escaped file rows in each code block',
    $valid && count($parts) > 1 && implode("\n", $parts) === $report);
$b->calls = [];
$b->sendUpdateReport(1, "not updated: <conflict>");
check('update errors remain visible', $b->calls[0][1]['text'] === '<pre>not updated: &lt;conflict&gt;</pre>');

// Feed Telegram updates to the real router. Keep sessions, templates and
// address lists in memory and leave the nginx includes alone.
class ButtonBot extends MonitorBot
{
    public array $templates = [];
    public function session() {}
    public function getTemplates(string $type): array { return $this->templates; }
    public function saveTemplates(string $type, array $t) { $this->templates = $t; }
    public function originTemplate(string $type): array { return ['type' => $type]; }
    public function syncDeny()
    {
        foreach (['deny', 'white'] as $list) {
            $this->settings[$list] = array_unique($this->settings[$list] ?? []);
            sort($this->settings[$list]);
        }
    }
}

$bot = new ButtonBot('', $i);
$bot->settings += ['domain' => 'vpn.example.org', 'oc_domain' => 'vpn', 'adminhash' => str_repeat('a', 32)];
$bot->reply = ['ok' => true, 'result' => ['message_id' => 55]];
$msg = ['message_id' => 42, 'chat' => ['type' => 'private', 'id' => 1], 'from' => ['id' => 1]];
$_SESSION = [];
$tap = function (string $command) use ($bot, $msg) {
    $bot->calls = [];
    $bot->input(['callback_query' => ['message' => $msg, 'id' => 'tap', 'from' => $msg['from'], 'data' => $command]]);
    $keys = [];
    $acks = 0;
    foreach ($bot->calls as [$method, $data]) {
        if ($method === 'answerCallbackQuery') {
            $acks++;
        }
        if (in_array($method, ['sendMessage', 'editMessageText'], true) && trim($data['text']) === '') {
            throw new RuntimeException("blank message after $command");
        }
        $rows = json_decode($data['reply_markup'] ?? '{}', true)['inline_keyboard'] ?? [];
        if (count(array_merge(...$rows)) > 100) {
            throw new RuntimeException("too many buttons after $command");
        }
        foreach (array_merge(...$rows) as $key) {
            if (isset($key['callback_data'])) {
                if (strlen($key['callback_data']) > 64 || trim($key['text']) === '') {
                    throw new RuntimeException("bad button after $command");
                }
                $keys[$key['callback_data']] = $key['text'];
            }
        }
    }
    if ($acks !== 1) {
        throw new RuntimeException("expected one acknowledgement after $command, got $acks");
    }
    return $keys;
};
set_error_handler(function ($level, $error) {
    if (error_reporting() & $level) {
        throw new RuntimeException($error);
    }
    return false;
});
$tap('/exitHttps');
check('an alert is the only callback answer', count($bot->calls) === 1 && $bot->calls[0][1]['show_alert']);
$bot->credentials = [];
foreach (['/addOcUser', '/renameOcUser ' . $bot->shortId('test')] as $command) {
    $tap($command);
    check('no persistent password warning for ' . $command, array_column($bot->calls, 0) === ['answerCallbackQuery']
        && $bot->calls[0][1]['show_alert'] && str_contains($bot->calls[0][1]['text'], 'OpenConnect password'));
}
$bot->credentials = ['ocserv' => 'fake-password', 'oc_camouflage' => 'fake-link-secret'];
$tap('/addOcUser');
check('OC asks for a name once a password is set', isset($_SESSION['reply'][55]) && $_SESSION['reply'][55]['callback'] === 'addocus');
$_SESSION = [];
$tap('/menu pac');
check('legacy PAC button only renders once', array_column($bot->calls, 0) === ['editMessageText', 'answerCallbackQuery']);
$bot->limit = 1;
$bot->settings['includelist'] = ['b.example' => true, 'z.example' => true];
$tap('/include includelist');
check('prompt works without a Telegram username', isset($_SESSION['reply'][55]) && !str_starts_with($bot->calls[0][1]['text'], '@'));
$bot->calls = [];
$bot->input(['message' => ['text' => 'A.example', 'reply_to_message' => ['message_id' => 55], 'message_id' => 56] + $msg]);
check('reply edits original menu on first sorted page without answering a message ID',
    array_column($bot->calls, 0) === ['deleteMessage', 'deleteMessage', 'editMessageText']
    && $bot->calls[2][1]['message_id'] === 42 && str_contains($bot->calls[2][1]['reply_markup'], 'a.example'));
$bot->reply = ['ok' => false];
$tap('/include includelist');
check('failed prompt leaves no reply handler', empty($_SESSION['reply']));
$bot->reply = ['ok' => true, 'result' => ['message_id' => 55]];
check('empty block and ignore lists still open', isset($tap('/denyList 0 0')['/include deny'], $tap('/denyList 0 1')['/include white']));
$cidr = '1111:2222:3333:4444:5555:6666:100.100.100.100/128';
$bot->settings['deny'] = ['10.0.0.0/8', $cidr];
$card = array_search($cidr, $tap('/denyList 1 0'), true);
$actions = $tap($card);
$ignore = array_search($bot->i18n('ignore'), $actions, true);
check('CIDR card has list actions and the right back page, no single-IP lookups',
    isset($actions['/denyList 1 0']) && $ignore && !preg_grep('~^/(ipInfo|searchIp|searchSuspiciousIp|cleanLogs) ~', array_keys($actions)));
$tap($ignore);
check('moving subnet removes the block', $bot->settings['deny'] === ['10.0.0.0/8'] && $bot->settings['white'] === [$cidr]);
$bot->settings['deny'][] = '192.0.2.19';
$tap($ignore);
check('stale button never targets the replacement', $bot->settings['deny'][1] === '192.0.2.19');
$v6 = $tap('/searchLogs 2001:db8::1');
check('IPv6 card has no unsupported analysis', isset($v6['/searchIp 2001:db8::1']) && !isset($v6['/searchSuspiciousIp 2001:db8::1']));
$v4 = $tap('/searchLogs 192.0.2.19 a 2 0');
check('IPv4 analysis retains its original page', isset($v4['/analysisIp 2'], $v4['/searchSuspiciousIp 192.0.2.19'], $v4['/cleanLogs 192.0.2.19 1']));
$tap('/allowIp 192.0.2.19 1');
check('previous delete button stays usable', isset($tap('/cleanDeny')['/denyList 0 0']) && $bot->settings['deny'] === []);
foreach (['sing', 'clash'] as $type) {
    $name = 'Мой VPN+1.0_A-B+';
    $bot->mockFile = '{"custom":true}';
    $tap("/templateAdd $type");
    $bot->input(['message' => ['document' => ['file_id' => 'file', 'file_name' => 'test.json'],
        'caption' => $name, 'reply_to_message' => ['message_id' => 55], 'message_id' => 56] + $msg]);
    $rows = json_decode(end($bot->calls)[1]['reply_markup'] ?? '{}', true)['inline_keyboard'] ?? [];
    parse_str(parse_url($rows[2][0]['web_app']['url'] ?? '', PHP_URL_QUERY) ?? '', $query);
    check("$type upload and editor link preserve spaces and plus signs",
        ($bot->templates[$name]['custom'] ?? false) && ($query['te'] ?? null) === $name);
    $tap("/templateCopy $type");
    $bot->input(['message' => ['text' => 'VPN++', 'reply_to_message' => ['message_id' => 55], 'message_id' => 57] + $msg]);
    check("$type copy accepts plus signs", ($bot->templates['VPN++']['type'] ?? null) === $type);
    $bot->templates = [];
}
check('template names keep their byte limit, first character and reserved name checks',
    $bot->validTemplateName(str_repeat('a', 23) . '+') && !$bot->validTemplateName(str_repeat('я', 12) . '+')
    && !$bot->validTemplateName('-x') && !$bot->validTemplateName('origin') && !$bot->validTemplateName('a/b'));
$bot->limit = 100;
foreach (range(1, 101) as $n) {
    $bot->settings['includelist']["host$n.example"] = true;
    $bot->settings['rulessetlist']["proxy:86400:https://example.org/" . str_repeat('a', 120) . "/$n.srs"] = true;
    $bot->templates["name$n"] = [];
    $bot->ocUsers[] = "oc$n";
}
check('large PAC and ruleset lists keep navigation', isset($tap('/pacMenu 0')['/pacMenu 1'], $tap('/xtlsrulesset')['/xtlsrulesset 1'])
    && mb_strlen(strip_tags($bot->calls[0][1]['text'])) <= 4096);
$tap('/defaultTemplate sing ' . base64_encode('name1'));
check('origin restores default without a name argument', isset($tap('/defaultTemplate sing')['/templates sing 1'])
    && !isset($bot->settings['defaultsingtemplate']));
check('last template remains reachable', isset($tap('/templates sing 4')['/downloadTemplate sing ' . base64_encode('name101')]));
$bot->ocOff = false;
$oc = $tap('/ocPage 2');
$toggled = $tap('/ocPower stop 2');
check('OpenConnect switch keeps the user page', isset($oc['/ocPower stop 2'], $toggled['/ocPower start 2'])
    && $oc['/ocPage 2'] === '3/3' && $toggled['/ocPage 2'] === '3/3');
restore_error_handler();
done();
