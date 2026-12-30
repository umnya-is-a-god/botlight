<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';

// The plain PHP CI runner has no YAML extension.
if (!function_exists('yaml_emit')) {
    function yaml_emit($value) { return json_encode($value); }
}

class ExitTestBot extends Bot
{
    protected function listening(string $service): bool { return true; }
    public array $xr;
    public array $pacData = ['hashbot' => 'demo', 'transport' => 'Reality', 'domain' => 'vpn.example.org'];
    public array $buttons = [];
    public string $message = '';
    public array $allowedClients = [];
    public array $adClients = [];
    public bool $dotOpen = false;
    public array $adTls = ['enabled' => true];
    public function portSwitches(): array { return ['ad' => $this->dotOpen, 'dnstt' => false]; }
    public function getAdguard(): array
    {
        return [
            'dns' => ['allowed_clients' => $this->allowedClients],
            'clients' => ['persistent' => $this->adClients],
            'tls' => $this->adTls,
        ];
    }
    public int $changes = 0;
    public bool $reject = false;
    public bool $legacyTemplate = false;
    public array $sets = [];
    public function setPacConf(array $conf) { $this->pacData = $conf; }
    // These fixtures exercise route migration without running containers.
    protected function checkRestore(array $json): void {}
    public function writeWebSecrets() {}
    public function importPac(array $pac) { $this->pacData = $pac; }
    public function cloakNginx($reload = true) {}
    public function setUpstreamDomain($domain) {}
    public function adguardXrayClients() {}
    public function config(): array { return ['admin' => [1, 2]]; }
    public function getPacConf() { return $this->pacData; }
    public function getXray() { return $this->xr; }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        if ($this->reject) {
            return false;
        }
        $this->xr = $this->xrayNormalize($c);
        $this->changes++;
        return true;
    }
    public function request($method, $data, $json_header = 0)
    {
        if (isset($data['reply_markup'])) {
            $this->message = $data['text'] ?? '';
            $this->buttons = json_decode($data['reply_markup'], true)['inline_keyboard'];
        }
        return ['ok' => true];
    }
    public function originTemplate(string $type): array
    {
        $c = bot_read_json(__DIR__ . "/../config/$type.json");
        if ($this->legacyTemplate && $type === 'clash') {
            array_splice($c['rules'], -1, 0, [[
                'type' => 'RULE-SET', 'list' => '~warp~', 'action' => 'PROXY', 'interval' => 60,
                'behavior' => 'classical', 'name' => 'warp',
            ]]);
        } elseif ($this->legacyTemplate) {
            $c['route']['rules'][] = ['outbound' => '~outbound~', 'addruleset' => true, 'createruleset' => [[
                'name' => 'warp', 'interval' => '30s', 'rules' => [['domain_suffix' => '~warp~']],
            ]]];
        }
        return $c;
    }
    public function createRuleSet($route, $uid, $domain)
    {
        $this->sets = [];
        foreach ($route['rules'] as $rule) {
            foreach ($rule['createruleset'] ?? [] as $set) {
                $this->sets[$set['name']] = $set['rules'][0]['domain_suffix'];
            }
        }
        return parent::createRuleSet($route, $uid, $domain);
    }
    public function createClashRules(string $name, array $list): void
    {
        $this->sets[$name] = $list;
    }
    public function createSrs(string $name, array $rules)
    {
        $this->sets[$name] = $rules[0]['domain_suffix'];
    }
}

ob_start();
require __DIR__ . '/../app/i18n.php';
$b = new ExitTestBot('', $i);
$b->ip = '192.0.2.10';
$xr = bot_read_json(__DIR__ . '/../config/xray.json');
$uid = $b->uuid();
$remote = $b->uuid();
$key = fn() => base64_encode(random_bytes(32));
$private = $key();
$psk = $key();
$pbk = rtrim(strtr($key(), '+/', '-_'), '=');
$url = "vless://$remote@edge.example.org:443?security=reality&type=tcp&pbk=$pbk&sid=aabb&sni=site.example.org&flow=xtls-rprx-vision";
$wg = "[Interface]\nPrivateKey = $private\nAddress = 10.1.1.2/32\n[Peer]\nPublicKey = " . $key()
    . "\nEndpoint = wg.example.org:51820\nAllowedIPs = 0.0.0.0/0, ::/0\nPresharedKey = $psk";
$a = $b->parseExit('de', $url);
$w = $b->parseExit('nl', $wg);
check('REALITY imported', $a['streamSettings']['realitySettings']['shortId'] === 'aabb');
check('WG userspace with PSK', $w['settings']['noKernelTun'] && $w['settings']['peers'][0]['preSharedKey'] === $psk);
foreach (['ws','xhttp'] as $type) {
    $out = $b->parseExit('test', "vless://$remote@node.example.org:443?type=$type&security=tls&path=%2Fdemo");
    check("VLESS $type", $out['streamSettings'][$type . 'Settings']['path'] === '/demo');
}
foreach (['empty' => '', 'missing key' => str_replace($pbk, '', $url),
    'private endpoint' => str_replace('edge.example.org', '127.0.0.1', $url),
    'plaintext' => str_replace('security=reality', 'security=none', $url),
    'second peer' => $wg . "\n[Peer]", 'hook' => $wg . "\nPostUp = false"] as $name => $bad) {
    try {
        $b->parseExit('test', $bad);
        check("reject $name", false);
    } catch (InvalidArgumentException $e) {
        check("reject $name", true);
    }
}
check('normalize CIDR', $b->exitDestination('192.0.2.55/24') === '192.0.2.0/24');
check('normalize IPv6', $b->exitDestination('2001:db8::8/64') === '2001:db8::/64');
check('reject invalid destinations', $b->exitDestination('192.0.2.1/38') === '' && $b->exitDestination('https://example.org') === '');
$xr['inbounds'][0]['settings']['clients'] = [['id' => $uid, 'email' => 'alpha'], ['id' => $b->uuid(), 'email' => 'beta']];
$xr['outbounds'] = [$a, $w];
$b->xr = $b->xrayNormalize($xr);
check('Xray flat SOCKS and VLESS settings',
    $b->xr['outbounds'][2]['settings'] === ['address' => '10.10.0.13', 'port' => 1080]
    && $a['settings'] === ['address' => 'edge.example.org', 'port' => 443, 'id' => $remote,
        'encryption' => 'none', 'flow' => 'xtls-rprx-vision']);
$legacyNodes = $xr;
$legacyNodes['outbounds'][0]['settings'] = ['vnext' => [[
    'address' => 'edge.example.org', 'port' => 443,
    'users' => [['id' => $remote, 'encryption' => 'none', 'flow' => 'xtls-rprx-vision']],
]]];
$legacyNodes['outbounds'][] = ['tag' => 'warp', 'protocol' => 'socks',
    'settings' => ['servers' => [['address' => '10.10.0.13', 'port' => 1080]]]];
$migrated = $b->xrayNormalize($legacyNodes);
check('legacy nodes migrate once without changing credentials, stream or WG',
    $migrated == $b->xr && $b->xrayNormalize($migrated) == $migrated);
$legacyNodes['outbounds'][0]['settings']['vnext'][0]['users'][] = ['id' => $b->uuid()];
try {
    $b->xrayNormalize($legacyNodes);
    check('ambiguous legacy VLESS node rejected', false);
} catch (InvalidArgumentException $e) {
    check('ambiguous legacy VLESS node rejected', true);
}
$b->input = ['from' => 1, 'chat' => 1, 'message_id' => 3, 'callback_id' => 4, 'message' => ''];
$click = function ($value) use ($b) {
    $b->input['callback'] = $value;
    $b->action();
};
$b->userXr(0);
$noCertButtons = json_encode($b->buttons);
check('no certificate keeps VLESS and hides all subscription entry points',
    str_contains($b->message, "vless://$uid@") && str_contains($b->message, $b->i18n('subscription certificate required'))
    && !str_contains($b->message, '/pac') && !str_contains($b->message, 'import://')
    && !str_contains($noCertButtons, 'qrXray') && !str_contains($noCertButtons, 'web_app'));
$b->message = '';
$click("/qrXray $uid 2");
check('stale QR button returns to the certificate hint', str_contains($b->message, $b->i18n('subscription certificate required')));
$b->pacData['letsencrypt'] = 'letsencrypt';
foreach (['Reality', 'Websocket', 'xhttp'] as $transport) {
    $b->pacData['transport'] = $transport;
    $b->userXr(0);
    $rows = array_map(fn($row) => array_column($row, 'callback_data'), $b->buttons);
    check("$transport subscriptions and imports use only HTTPS",
        !str_contains($b->message, 'http://') && !str_contains($b->message, $b->i18n('subscription certificate required'))
        && substr_count($b->message, 'https://vpn.example.org/pacdemo') === ($transport === 'xhttp' ? 4 : 6));
    check("$transport pairs exit and user stats", $rows[0] === ["/ex u$uid", "/resetXrUser $uid"]);
    $links = $transport === 'xhttp' ? ["/newSubXr $uid"] : ["/qrXray $uid 2", "/newSubXr $uid"];
    check("$transport subscription buttons share a row", in_array($links, $rows, true)
        && !in_array([], $b->buttons, true));
}
$b->pacData['transport'] = 'Reality';
$disabled = clone $b;
$qr = $disabled->linkXray(0, 2);
check('QR embeds HTTPS from the first request', str_starts_with($qr, 'sing-box://import-remote-profile/?url=https://vpn.example.org/pacdemo/'));
$disabled->xr['inbounds'][0]['settings']['clients'][0]['off'] = $uid;
$disabled->xr['inbounds'][0]['settings']['clients'][0]['id'] = $b->uuid();
$disabled->userXr(0);
check('disabled profile keeps its real links and QR without opening a disabled endpoint',
    str_starts_with($disabled->linkXray(0), "vless://$uid@") && $disabled->linkXray(0, 2) === $qr
    && !str_contains(json_encode($disabled->buttons), 'web_app'));
unset($b->pacData['letsencrypt']);
$b->xr['outbounds'][] = $b->parseExit('West_123-ABC', $url);
$click("/ex u$uid node-West_123-ABC");
check('mixed-case name can be selected for a user', ($b->xr['inbounds'][0]['settings']['clients'][0]['serverExit'] ?? '') === 'node-West_123-ABC'
    && in_array('node-West_123-ABC', array_column($b->xr['routing']['rules'], 'outboundTag'), true));
$b->xr = $b->xrayNormalize($xr);
$b->pacData['adminhash'] = bin2hex(random_bytes(16));
$ad = $b->adguardMenu();
$panel = 'https://vpn.example.org/webapp' . $b->pacData['adminhash'] . '/';
$controls = array_merge(...$ad['data']);
check('AdGuard has exactly seven controls', array_map(fn($button) => $button['callback_data'] ?? $button['web_app']['url'], $controls)
    === [$panel, '/adguardpsswd', '/secrets adguard', '/setAdguardKey', '/adguardreset', '/adgAllowed', '/menu']);
check('AdGuard ClientID and reset share a row', array_column($ad['data'][2], 'callback_data') === ['/setAdguardKey', '/adguardreset']
    && array_column($ad['data'][3], 'callback_data') === ['/adgAllowed']);
check('AdGuard no browser link or configured clients', !str_contains($ad['text'], 'https://') && !str_contains($ad['text'], 'tls://')
    && $controls[3]['text'] === 'ClientID' && str_ends_with($controls[5]['text'], ' · 0 ' . $b->i18n('off')));
$b->pacData['letsencrypt'] = 'letsencrypt';
$b->adClients = $b->adguardClientsConf([])['clients']['persistent'];
$b->allowedClients = ['10.10.0.0/24', '10.0.2.0/24', $uid];
$ad = $b->adguardMenu();
check('only allowed client names are shown', str_contains($ad['text'], 'VLESS · alpha') && !str_contains($ad['text'], 'beta'));
check('AdGuard DoH without ClientID and closed DoT', str_contains($ad['text'], 'https://vpn.example.org/dns-querydemo</code>')
    && str_contains($ad['text'], $b->i18n('adguard client required')) && !str_contains($ad['text'], 'tls://')
    && !str_contains($ad['text'], $b->pacData['adminhash']) && !str_contains($ad['text'], $uid));
$b->dotOpen = true;
$plain = $b->adguardMenu()['text'];
check('Without a ClientID each address occurs once', substr_count($plain, 'https://') === 1
    && substr_count($plain, 'tls://vpn.example.org</code>') === 1 && !str_contains($plain, '<b>With ClientID</b>'));
$b->pacData['adguardkey'] = 'demo';
$b->allowedClients = $b->adguardClientsConf([])['dns']['allowed_clients'];
$ad = $b->adguardMenu();
$controls = array_merge(...$ad['data']);
check('AdGuard Mini App secrets and active clients', $controls[2]['web_app']['url'] === $panel . 'secrets?s=adguard'
    && $controls[3]['text'] === 'ClientID: demo' && str_ends_with($controls[5]['text'], ' · 5 ' . $b->i18n('on')));
foreach (['en' => ['Without ClientID', 'With ClientID'], 'ru' => ['Без ClientID', 'С ClientID']] as $lang => [$plainTitle, $idTitle]) {
    $b->language = $lang;
    $text = $b->adguardMenu()['text'];
    preg_match_all('~<b>([^<]+)</b>|<code>((?:https|tls)://[^<]+)</code>~', $text, $matches, PREG_SET_ORDER);
    check("AdGuard $lang separates copyable DNS addresses by ClientID", array_map(fn($m) => $m[2] ?? $m[1], $matches) === [
        $plainTitle, 'https://vpn.example.org/dns-querydemo', 'tls://vpn.example.org',
        $idTitle, 'https://vpn.example.org/dns-querydemo/demo', 'tls://demo.vpn.example.org',
        $b->i18n('adguard allowed list'),
    ] && str_contains($text, $b->i18n('adguard client required')) && !str_contains($text, $uid));
    check("AdGuard $lang lists all five entries above the controls", str_ends_with(strip_tags($text),
        "Docker · 10.10.0.0/24\nOpenConnect · 10.0.2.0/24\nClientID · demo\nVLESS · alpha\nVLESS · beta"));
}
$list = clone $b;
$list->limit = 2;
$list->input['callback'] = '/adgClients 1';
$list->action();
check('allowed client navigation keeps the toggle and total', array_column($list->buttons[0], 'text') === ['<<', '2/3', '>>']
    && array_column($list->buttons[0], 'callback_data') === ['/adgClients 0', '/adgClients 1', '/adgClients 2']
    && $list->buttons[4][0]['callback_data'] === '/adgAllowed' && str_contains($list->buttons[4][0]['text'], ' · 5 '));
check('allowed client pages clamp after changes', str_ends_with($list->adguardMenu(99)['text'], "VLESS · beta"));
$list->allowedClients = ['2001:db8::/64', $remote];
$text = $list->adguardMenu()['text'];
check('address is visible, unknown client IDs are private', str_contains($text, '2001:db8::/64')
    && str_contains($text, 'Неизвестный клиент') && !str_contains($text, $remote));
$list->adTls = ['enabled' => false];
$list->limit = 100;
$list->allowedClients = $list->adClients = [];
foreach (range(1, 100) as $n) {
    $list->allowedClients[] = $id = $list->uuid();
    $list->adClients[] = ['ids' => [$id], 'name' => '<&>' . str_repeat('а', 54) . $n];
}
$long = $list->adguardMenu();
check('long names stay inside one escaped Telegram message without TLS', mb_strlen($long['text']) < 3096
    && str_contains($long['text'], '&lt;&amp;&gt;') && $long['data'][0][0]['text'] === '<<'
    && str_ends_with($list->adguardMenu(99)['text'], '100'));
$list->allowedClients = [];
$empty = $list->adguardMenu(1);
check('unrestricted DNS hides the list and navigation', !str_contains($empty['text'], $list->i18n('adguard allowed list'))
    && count($empty['data']) === 5 && $empty['data'][3][0]['callback_data'] === '/adgAllowed');
$b->language = 'en';
$b->dotOpen = false;
$text = $b->adguardMenu()['text'];
check('Closed DoT has one off row and both DoH URLs', substr_count($text, 'DoT (853)') === 1
    && !str_contains($text, 'tls://') && substr_count($text, 'https://') === 2);
$b->dotOpen = true;
$b->allowedClients = [];
$b->adTls['port_https'] = 0;
$text = $b->adguardMenu()['text'];
check('Disabled DoH leaves both DoT URLs and no access warning when unrestricted', !str_contains($text, 'https://')
    && substr_count($text, 'tls://') === 2 && !str_contains($text, $b->i18n('adguard client required')));
$b->adTls['port_dns_over_tls'] = 0;
check('Disabled listeners leave no ClientID headings or addresses', !str_contains($b->adguardMenu()['text'], '://')
    && !str_contains($b->adguardMenu()['text'], 'ClientID'));
$b->adTls = ['enabled' => false];
check('No DNS links if AdGuard TLS disabled', !str_contains($b->adguardMenu()['text'], '://'));
$b->dotOpen = false;
unset($b->pacData['letsencrypt'], $b->pacData['adguardkey']);
$old = "camouflage = true\n camouflage_realm = \"old\"\ncamouflage_secret = \"demo\"\n";
$new = $b->ocservConf($old);
check('ocserv keeps client URL without browser login', !str_contains($new, 'camouflage_realm')
    && str_contains($new, 'camouflage_secret = "demo"') && $new === $b->ocservConf($new));
$b->pacData['bridge'] = 'example.org';
$b->xray();
check('Vless first row pairs stats with the current outbound', array_column($b->buttons[0], 'callback_data') === ['/resetXrStats', '/mainOutbound']
    && $b->buttons[0][1]['text'] === $b->i18n('main outbound name: ') . 'proxy');
check('exit HTTPS setup prompt', str_contains(json_encode($b->buttons), 'exitHttps'));
$b->pacData['letsencrypt'] = 'letsencrypt';
$b->xray();
check('owner Mini App', in_array($panel . 'exits', array_column(array_column(array_merge(...$b->buttons), 'web_app'), 'url'), true));
$blocks = clone $b;
$blocks->pacData['blocklist'] = ['blocked.example.org' => true, '192.0.2.0/24' => true, 'off.org' => false];
$blockRules = $blocks->xrayNormalize($blocks->xr)['routing']['rules'];
check('block uses a domain suffix, not a substring, and keeps CIDR separate',
    $blockRules[2]['domain'] === ['domain:blocked.example.org'] && $blockRules[3]['ip'] === ['192.0.2.0/24']);
$blocks->pacData['blocklist'] = ['blocked.example.org' => true];
$blocks->xrayUpdateRules();
$changes = $blocks->changes;
$blocked = fn() => str_contains(json_encode($blocks->xr['routing']['rules']), 'blocked.example.org');
$blocks->input['callback'] = '/deleteAll blocklist';
$blocks->action();
check('block list stays active until confirmed', $blocked() && $changes === $blocks->changes
    && $blocks->buttons[0][0]['callback_data'] === '/deleteYes blocklist');
$blocks->input['callback'] = $blocks->buttons[0][0]['callback_data'];
$blocks->reject = true;
$blocks->action();
check('rejected clear keeps the old list and rules', $blocked() && !empty($blocks->pacData['blocklist'])
    && $blocks->changes === $changes);
$blocks->reject = false;
$blocks->action();
check('delete all removes Xray blocks immediately', !$blocked() && $blocks->changes === $changes + 1
    && empty($blocks->pacData['blocklist']) && $blocks->buttons[0][0]['callback_data'] === '/include blocklist');
$blocks->action();
check('repeated clear skips restart', $blocks->changes === $changes + 1);

$pages = clone $b;
$pages->limit = 100;
$pages->xr['inbounds'][0]['settings']['clients'] = array_map(fn($i) => [
    'id' => $pages->uuid(), 'email' => "user$i",
], range(1, 101));
$pages->xray();
check('large VLESS keyboard fits with navigation', count(array_merge(...$pages->buttons)) <= 100
    && str_contains(json_encode($pages->buttons), 'xray 1'));
$pages->input['callback'] = '/xray 1';
$pages->action();
check('last VLESS profile accessible', str_contains(json_encode($pages->buttons), 'user101 '));
$pages->limit = 1;
$pages->xr['inbounds'][0]['settings']['clients'] = array_map(fn($i) => [
    'id' => $pages->uuid(), 'email' => "user$i", 'off' => $i === 4,
], range(1, 4));
$pages->xray();
check('Vless counts active profiles only', in_array(['<<', '1/3', '>>'],
    array_map(fn($row) => array_column($row, 'text'), $pages->buttons), true));
$pages->xr['exitRules'] = array_fill_keys(array_map(fn($i) => "host$i.example.org", range(1, 21)), 'direct');
$pages->exitRulesMenu(1);
$navigation = $pages->buttons[count($pages->buttons) - 2];
check('destination pages use ten rules and zero-based callbacks', array_column($navigation, 'text') === ['‹', '2/3', '›']
    && array_column($navigation, 'callback_data') === ['/exRules 0', '/exRules 1', '/exRules 2']);
$toggle = $pages->buttons[1][0]['callback_data'];
$pages->input['callback'] = $toggle;
$pages->action();
check('tap disables the destination on its own page', isset($pages->xr['exitRulesOff']['host11.example.org'])
    && str_starts_with($pages->buttons[1][0]['text'], '🔴 host11.example.org')
    && $pages->buttons[count($pages->buttons) - 2] === $navigation);
$changes = $pages->changes;
$pages->action();
check('repeated disable cannot reactivate a rule or open the editor', $pages->changes === $changes
    && isset($pages->xr['exitRulesOff']['host11.example.org']) && $pages->buttons[count($pages->buttons) - 2] === $navigation);
$pages->input['callback'] = $pages->buttons[1][0]['callback_data'];
$pages->action();
check('tap enables the same destination without losing its exit', !isset($pages->xr['exitRulesOff']['host11.example.org'])
    && $pages->xr['exitRules']['host11.example.org'] === 'direct' && $pages->changes === $changes + 1
    && str_starts_with($pages->buttons[1][0]['text'], '🟢 host11.example.org'));
$pages->input['callback'] = '/ex r' . $pages->shortId('host11.example.org');
$pages->action();
check('editor returns to the same destination page', end($pages->buttons)[0]['callback_data'] === '/exRules 1');
$pages->exitRulesMenu(99);
check('last destination page has no next arrow', array_column($pages->buttons[count($pages->buttons) - 2], 'text') === ['‹', '3/3']);
foreach ([[1, -1], [2, 2]] as [$from, $chat]) {
    $b->input['from'] = $from;
    $b->input['chat'] = $chat;
    $b->xray();
    check("no exit management in group or for secondary admin $from", !str_contains(json_encode($b->buttons), '/exits'));
}
$b->input['from'] = $b->input['chat'] = 1;
unset($b->pacData['letsencrypt']);
$b->xray();
check('no CDN or empty rows with Reality and a bridge', !str_contains(json_encode($b->buttons), 'addLinkDomain') && !in_array([], $b->buttons, true));
$b->pacData['transport'] = 'Websocket';
$b->xray();
check('CDN shown for WS', str_contains(json_encode($b->buttons), 'addLinkDomain'));
unset($b->pacData['bridge']);
$b->pacData['transport'] = 'Reality';
$base = $b->xr;
$settings = $b->pacData;
$b->pac = sys_get_temp_dir() . '/exit-test-' . bin2hex(random_bytes(6));
$b->xr['exitDefault'] = 'rules';
$b->xr['exitRules'] = ['example.org' => 'node-de', '192.0.2.0/24' => 'direct'];
$b->pacData['warplist'] = ['EXAMPLE.ORG.' => true, '192.0.2.35/24' => true, 'test.org' => false,
    '2001:db8::1/64' => false, '2001:db8::2/64' => true, 'new.example.org' => true];
$b->pacData['blocklist'] = ['example.net' => true];
$b->pacData['warp_mode'] = 'direct';
$b->reject = true;
check('rejected migration retains the original list', !$b->xrayUpdateRules() && count($b->pacData['warplist']) === 6);
$b->reject = false;
$b->xrayUpdateRules();
check('explicit assignments win, old list merged once', $b->xr['exitDefault'] === 'direct'
    && $b->xr['exitRules'] === ['example.org' => 'node-de', '192.0.2.0/24' => 'direct',
        'test.org' => 'warp', '2001:db8::/64' => 'warp', 'new.example.org' => 'warp']
    && $b->xr['exitRulesOff'] === ['test.org' => true] && $b->pacData === $settings + ['blocklist' => ['example.net' => true]]);
$merged = $b->xr;
$b->xrayUpdateRules();
check('disabled entries stay out of Xray on restart', $b->xr == $merged && !str_contains(json_encode($b->xr['routing']), 'test.org'));
$click('/routes');
$counts = array_column(array_merge(...$b->buttons), 'text', 'callback_data');
check('routes place destinations directly below torrent blocking', count($b->buttons) === 8 && array_keys($counts) === [
    '/ex global', '/xtlsblock', '/torrents on', '/exRules', '/xtlsrulesset', '/ruleUpdate', '/happRouting', '/xray',
] && $counts['/ex global'] === 'Default exit · vpn.example.org' && $counts['/ruleUpdate'] === 'Rule auto-update · 5 min');
check('routes totals include disabled', str_ends_with($counts['/exRules'], ' · 5') && str_ends_with($counts['/xtlsblock'], ' · 1')
    && $counts['/xtlsrulesset'] === 'Ruleset · 0');
$click('/xtlswarp');
check('old button opens routes', $b->buttons[0][0]['callback_data'] === '/ex global');
$click('/ex global rules');
check('old default button cannot re-enable legacy mode', end($b->buttons)[0]['callback_data'] === '/routes'
    && !in_array('/ex global rules', array_column(array_merge(...$b->buttons), 'callback_data'), true) && $b->xr == $merged);
$b->addInclude('stale.example', 'warplist');
$b->importListFile('', 'warplist');
check('old prompts cannot write a second list', !isset($b->pacData['warplist']));
$b->pacData['includelist'] = ['new.example.org' => true, 'pac.example' => true];
$profile = function (string $type) use ($b, $uid) {
    $_GET = ['s' => $uid, 't' => $type];
    ob_start();
    $b->subscription();
    $text = ob_get_clean();
    return $type === 'cl' && function_exists('yaml_parse') ? yaml_parse($text) : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
};
$source = function ($url) {
    return json_decode(base64_decode(strtr(basename($url), '-_', '+/')), true)['r'];
};
$loadSet = function ($url) use ($b, $source) {
    $_GET['r'] = $source($url);
    $b->sets = [];
    $b->subscription();
    return $b->sets;
};
$expected = ['WARP' => ['new.example.org'], 'node-de' => ['example.org'], 'WARP.2' => ['2001:db8::/64'],
    'server-direct' => ['192.0.2.0/24'], 'pac' => ['pac.example']];
foreach (['si', 'cl'] as $type) {
    $config = $profile($type);
    if ($type === 'si') {
        $providers = array_column($config['route']['rule_set'], 'url', 'tag');
        $intervals = array_column($config['route']['rule_set'], 'update_interval', 'tag');
        $labels = [];
        foreach ($config['route']['rules'] as $r) {
            if (($r['outbound'] ?? '') === 'proxy') {
                $labels[] = $r['rule_set'];
            }
        }
        check('sing-box distinct labels retain VLESS', $labels === array_map(fn($name) => [$name], array_keys($expected)));
    } else {
        $providers = array_map(fn($p) => $p['url'] ?? '', $config['rule-providers']);
        $intervals = array_map(fn($p) => $p['interval'] ?? null, $config['rule-providers']);
        check('mihomo honours template order and original action',
            array_slice($config['rules'], 3, -1) === array_map(fn($name) => "RULE-SET, $name, PROXY", array_keys($expected)));
    }
    foreach ($expected as $name => $items) {
        check("$type $name inherits PAC interval", $intervals[$name] === ($type === 'si' ? '5m' : 300));
        check("$type $name refresh", $loadSet($providers[$name]) === [$name => $items]);
    }
    $b->xr['exitRules']['added.example'] = 'node-West_123-ABC';
    $fallback = $loadSet($providers['pac']);
    check("$type stale profile keeps every active destination", $fallback === ['pac' => [
        'new.example.org', 'pac.example', 'example.org', '192.0.2.0/24', '2001:db8::/64', 'added.example']]);
    check("$type stale label no longer claims traffic", $loadSet($providers['WARP']) === ['WARP' => []]);
    $refreshed = json_encode($profile($type));
    check("$type new alias shown after refresh", str_contains($refreshed, 'node-West_123-ABC'));
    unset($b->xr['exitRules']['added.example']);
}
$_GET = ['s' => $uid, 't' => 'si', 'r' => 'pac'];
$b->subscription();
check('old aggregate PAC provider still covers all active routes', $b->sets['pac'] === [
    'new.example.org', 'pac.example', 'example.org', '192.0.2.0/24', '2001:db8::/64']);
$_GET['r'] = 'warp';
$b->subscription();
$warp = ['2001:db8::/64', 'new.example.org'];
check('old sing-box provider URL still serves active WARP rules', $b->sets['warp'] === $warp);
$b->sets = [];
$_GET['t'] = 'cl';
$b->subscription();
check('old mihomo provider URL still serves active WARP rules', $b->sets === ['warp' => $warp]);
$_GET['t'] = 'si';
unset($_GET['r']);
$b->legacyTemplate = true;
$profile('si');
check('legacy template uses the same labels without duplicate warp',
    $b->sets === ['block' => ['example.net']] + $expected);
$clash = $profile('cl');
check('legacy mihomo template has just one WARP domain match', in_array('RULE-SET, WARP, PROXY', $clash['rules'], true)
    && !isset($clash['rule-providers']['warp']));
$b->legacyTemplate = false;
$b->xr['exitRules'] = ['192.0.2.0/24' => 'warp', '192.0.2.8' => 'node-de',
    '2001:db8::/32' => 'node-de', '2001:db8::/64' => 'warp', '2001:db8::1' => 'direct'];
$b->xr['exitDefault'] = 'node-Global';
$b->xr['inbounds'][0]['settings']['clients'][0]['serverExit'] = 'node-Personal';
foreach (['si', 'cl'] as $type) {
    $rendered = json_encode($profile($type));
    check("$type no personal or global alias in client", !str_contains($rendered, 'node-Global') && !str_contains($rendered, 'node-Personal'));
}
$profile('si');
check('specific IPs and subnets precede larger networks', array_slice($b->sets, 1, -1) === [
    'server-direct' => ['2001:db8::1'], 'WARP' => ['2001:db8::/64'], 'node-de' => ['192.0.2.8'],
    'WARP.2' => ['192.0.2.0/24'], 'node-de.2' => ['2001:db8::/32'],
]);
$b->xr = $merged;
$target = '/ex r' . $b->shortId('test.org');
$click('/exRules');
check('address and exit are separate buttons for domains and subnets',
    array_column($b->buttons[1], 'text') === ['🟢 example.org', '↗ de']
    && array_column($b->buttons[2], 'text') === ['🟢 192.0.2.0/24', '→ direct']
    && array_column($b->buttons[3], 'text') === ['🔴 test.org', '→ WARP']
    && array_column($b->buttons[3], 'callback_data') === ["$target enable", $target]);
$click($b->buttons[4][0]['callback_data']);
check('disabled subnet keeps WARP but leaves Xray routing',
    array_column($b->buttons[4], 'text') === ['🔴 2001:db8::/64', '→ WARP']
    && !in_array(['2001:db8::/64'], array_column($b->xr['routing']['rules'], 'ip'), true));
$click($b->buttons[4][0]['callback_data']);
check('enabled subnet returns to Xray routing', $b->xr == $merged && $b->buttons[4][0]['text'] === '🟢 2001:db8::/64');
$b->reject = true;
$click($b->buttons[3][0]['callback_data']);
check('failed write leaves the saved indicator in the list', $b->buttons[3][0]['text'] === '🔴 test.org' && $b->xr == $merged);
$b->reject = false;
$click($b->buttons[3][1]['callback_data']);
$editor = array_column(array_merge(...$b->buttons), 'callback_data');
check('exit opens the selector with delete and no second toggle', in_array("$target delete", $editor, true)
    && in_array("$target node-de", $editor, true) && !array_intersect(["$target enable", "$target disable"], $editor)
    && $b->xr == $merged);
$click("$target direct");
check('changing a disabled rule keeps it off', isset($b->xr['exitRulesOff']['test.org']) && $b->xr['exitRules']['test.org'] === 'direct'
    && array_column($b->buttons[3], 'text') === ['🔴 test.org', '→ direct']);
$click($b->buttons[3][0]['callback_data']);
check('enable migrated rule', $b->buttons[3][0]['text'] === '🟢 test.org' && str_contains(json_encode($b->xr['routing']), 'domain:test.org'));
$click($b->buttons[3][0]['callback_data']);
$click("$target delete");
$b->xrayUpdateRules();
check('deletion survives restart', !isset($b->xr['exitRules']['test.org']) && !isset($b->xr['exitRulesOff']['test.org']));
foreach (['direct', 'warp'] as $default) {
    $b->applyBackup(['pac' => ['warplist' => ['test.org' => true]], 'xray' => ['exitDefault' => $default] + $base], true);
    check("inactive list with $default remains off", $b->xr['exitDefault'] === $default && isset($b->xr['exitRulesOff']['test.org'])
        && !str_contains(json_encode($b->xr['routing']), 'test.org'));
}
$b->applyBackup(['pac' => ['warplist' => ['test.org' => true]], 'xray' => ['exitDefault' => 'node-nl'] + $base], true);
check('restore honours inactive external default', isset($b->xr['exitRulesOff']['test.org']) && $b->xr['exitDefault'] === 'node-nl'
    && count($b->exitNodes($b->xr)) === 2);
$b->applyBackup(['pac' => ['warplist' => ['off.example' => true]]], true);
check('PAC-only restore keeps current assignments', isset($b->xr['exitRulesOff']['off.example'], $b->xr['exitRulesOff']['test.org']));
unlink(dirname($b->pac) . '/.' . basename($b->pac) . '.lock');
$b->pacData = $settings;
$b->xr = $base;
$click("/ex u$uid");
check('inherited server shown by domain', str_contains($b->buttons[0][0]['text'], 'vpn.example.org'));
$click('/ex global node-de');
check('selection returns to updated routes', $b->buttons[0][0]['callback_data'] === '/ex global'
    && str_contains($b->buttons[0][0]['text'], '↗ de'));
$click("/ex u$uid");
check('inherited external node shown by alias', str_contains($b->buttons[0][0]['text'], '↗ de'));
$click("/ex u$uid node-nl");
$b->addExitRules('example.org, news.example.org, 192.0.2.0/24, 192.0.2.9', 'node-de');
$click('/ex r' . $b->shortId('news.example.org') . ' warp');
$click('/ex r' . $b->shortId('192.0.2.9') . ' direct');
$b->pacData['blocklist'] = ['blocked.example.org' => true];
$b->xrayUpdateRules();
$active = $b->xr;
$rules = $active['routing']['rules'];
check('blocks, domains, subnets, personal, default', array_column($rules, 'outboundTag')
    === ['api','block','block','warp','node-de','direct','node-de','node-nl','node-de','block']);
check('specific first', $rules[3]['domain'] === ['domain:news.example.org'] && $rules[5]['ip'] === ['192.0.2.9']);
check('personal by Xray user', $rules[7]['user'] === ['alpha'] && $rules[8]['network'] === 'tcp,udp');
check('no bypass through IPIfNonMatch', $active['routing']['domainStrategy'] === 'IPOnDemand');
check('permitted exits require an IP and missing DNS ends in a block',
    !array_filter($rules, fn($r) => !in_array($r['outboundTag'], ['api', 'block'], true) && empty($r['ip']))
    && end($rules)['ruleTag'] === 'dns-unresolved');
$bulk = $active;
for ($n = 0; $n < 6000; $n++) {
    $bulk['exitRules']["item$n.example.org"] = $n % 2 ? 'warp' : 'node-de';
}
$grouped = $b->xrayNormalize($bulk)['routing']['rules'];
check('batch equal-depth domains by exit without shadowing a parent',
    count($grouped) === count($rules) + 1 && count($grouped[3]['domain']) === 3001
    && count($grouped[4]['domain']) === 3000 && $grouped[5]['domain'] === ['domain:example.org']);
unset($bulk, $grouped);
check('used nodes protected', $b->exitInUse($active, 'node-de') && $b->exitInUse($active, 'node-nl'));
check('rebuild is idempotent', $b->xrayNormalize($active) == $active);
$before = $b->changes;
$b->input['from'] = 2;
$click('/ex global direct');
$b->input['from'] = 1;
$click('/ex global node-stale');
check('admin and stale button checks', $b->changes === $before);
$click("/ex u$uid");
$buttons = json_encode($b->buttons);
check('short callbacks', max(array_map(fn($row) => strlen($row[0]['callback_data']), $b->buttons)) <= 64);
$backup = $b->withoutExitNodes($active);
$missing = $b->xrayNormalize($backup);
check('missing exits block', array_column($missing['routing']['rules'], 'outboundTag')
    === ['api','block','block','warp','block','direct','block','block','block','block']);
$backup['outbounds'] = array_values($b->exitNodes($active));
check('same-server restore reuses local nodes', $b->xrayNormalize($backup) == $active);
$b->xr['inbounds'][0]['settings']['clients'][0]['email'] = 'renamed';
$b->xrayUpdateRules();
check('rename preserves selection', $b->xr['routing']['rules'][7]['user'] === ['renamed']);
$click("/ex u$uid inherit");
check('inherit removes personal route', !array_column($b->xr['routing']['rules'], 'user'));
$click('/ex r' . $b->shortId('news.example.org') . ' delete');
check('delete one destination', count($b->xr['exitRules']) === 3);
$_GET = ['s' => $uid, 't' => 'si'];
ob_start();
$b->subscription();
$profile = ob_get_clean();
check('generated profile', !empty(json_decode($profile, true)['outbounds']));
foreach (['buttons' => $buttons, 'backup' => json_encode($b->withoutExitNodes($active)), 'subscription' => $profile] as $name => $value) {
    check("no external credentials in $name", !array_filter([$remote, $private, $psk, $pbk, 'edge.example.org'],
        fn($secret) => str_contains($value, $secret)));
}
ob_end_flush();
done();
