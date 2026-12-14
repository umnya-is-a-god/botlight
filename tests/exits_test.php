<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';

class ExitTestBot extends Bot
{
    public array $xr;
    public array $pacData = ['hashbot' => 'demo', 'transport' => 'Reality', 'domain' => 'vpn.example.org'];
    public array $buttons = [];
    public array $allowedClients = [];
    public function getAdguard(): array { return ['dns' => ['allowed_clients' => $this->allowedClients]]; }
    public int $changes = 0;
    public function config(): array { return ['admin' => [1, 2]]; }
    public function getPacConf() { return $this->pacData; }
    public function getXray() { return $this->xr; }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        $this->xr = $this->xrayNormalize($c);
        $this->changes++;
        return true;
    }
    public function userXr($i) {}
    public function request($method, $data, $json_header = 0)
    {
        if (isset($data['reply_markup'])) {
            $this->buttons = json_decode($data['reply_markup'], true)['inline_keyboard'];
        }
        return ['ok' => true];
    }
    public function originTemplate(string $type): array
    {
        return bot_read_json(__DIR__ . "/../config/$type.json");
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
$b->input = ['from' => 1, 'chat' => 1, 'message_id' => 3, 'callback_id' => 4, 'message' => ''];
$click = function ($value) use ($b) {
    $b->input['callback'] = $value;
    $b->action();
};
$b->pacData['adminhash'] = bin2hex(random_bytes(16));
$ad = $b->adguardMenu();
$panel = 'https://vpn.example.org/webapp' . $b->pacData['adminhash'] . '/';
$controls = array_merge(...$ad['data']);
check('AdGuard has exactly seven controls', array_map(fn($button) => $button['callback_data'] ?? $button['web_app']['url'], $controls)
    === [$panel, '/adguardpsswd', '/secrets adguard', '/setAdguardKey', '/adguardreset', '/adgAllowed', '/menu']);
check('AdGuard ClientID and reset share a row', array_column($ad['data'][2], 'callback_data') === ['/setAdguardKey', '/adguardreset']
    && array_column($ad['data'][3], 'callback_data') === ['/adgAllowed']);
check('AdGuard no browser link or configured clients', !str_contains($ad['text'], 'https://')
    && $controls[3]['text'] === 'ClientID' && str_ends_with($controls[5]['text'], $b->i18n('off')));
$b->pacData['letsencrypt'] = 'letsencrypt';
$b->pacData['adguardkey'] = 'demo';
$b->allowedClients = ['demo'];
$controls = array_merge(...$b->adguardMenu()['data']);
check('AdGuard Mini App secrets and active clients', $controls[2]['web_app']['url'] === $panel . 'secrets?s=adguard'
    && $controls[3]['text'] === 'ClientID: demo' && str_ends_with($controls[5]['text'], $b->i18n('on')));
unset($b->pacData['letsencrypt'], $b->pacData['adguardkey']);
$old = "camouflage = true\n camouflage_realm = \"old\"\ncamouflage_secret = \"demo\"\n";
$new = $b->ocservConf($old);
check('ocserv keeps client URL without browser login', !str_contains($new, 'camouflage_realm')
    && str_contains($new, 'camouflage_secret = "demo"') && $new === $b->ocservConf($new));
$b->pacData['bridge'] = 'example.org';
$b->xray();
check('exit HTTPS setup prompt', str_contains(json_encode($b->buttons), 'exitHttps'));
$b->pacData['letsencrypt'] = 'letsencrypt';
$b->xray();
check('owner Mini App', in_array($panel . 'exits', array_column(array_column(array_merge(...$b->buttons), 'web_app'), 'url'), true));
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
$b->pacData['warplist'] = ['test.org' => false, 'example.org' => true];
$b->pacData['blocklist'] = ['example.net' => true];
$click('/routes');
$counts = array_column(array_merge(...$b->buttons), 'text', 'callback_data');
check('routes totals include disabled', $counts['/xtlswarp'] === 'WARP · 2' && str_ends_with($counts['/xtlsblock'], ' · 1')
    && str_ends_with($counts['/xtlsrulesset'], ' · 0'));
unset($b->pacData['warplist'], $b->pacData['blocklist']);
$routes = array_column(array_merge(...$b->buttons), 'callback_data');
check('routes links to WARP list without duplicate selector', in_array('/xtlswarp', $routes, true) && !in_array('/ex global', $routes, true));
$click('/xtlswarp');
check('WARP list starts with default exit', $b->buttons[0][0]['callback_data'] === '/ex global');
$click('/ex global');
check('back to WARP list', end($b->buttons)[0]['callback_data'] === '/xtlswarp');
$click("/ex u$uid");
check('inherited server shown by domain', str_contains($b->buttons[0][0]['text'], 'vpn.example.org'));
$click('/ex global node-de');
check('selection returns to updated WARP list', $b->buttons[0][0]['callback_data'] === '/ex global'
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
    === ['api','block','block','warp','node-de','direct','node-de','node-nl','node-de']);
check('specific first', $rules[3]['domain'] === ['domain:news.example.org'] && $rules[5]['ip'] === ['192.0.2.9']);
check('personal by Xray user', $rules[7]['user'] === ['alpha'] && $rules[8]['network'] === 'tcp,udp');
check('no bypass through IPIfNonMatch', $active['routing']['domainStrategy'] === 'IPOnDemand');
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
    === ['api','block','block','warp','block','direct','block','block','block']);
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
