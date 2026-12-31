<?php
require __DIR__ . '/lib.php';
define('BOT_DATA', sys_get_temp_dir() . '/rules-' . bin2hex(random_bytes(6)));
mkdir(BOT_DATA, 0700);
mkdir(BOT_DATA . '/web');
mkdir(BOT_DATA . '/xray');
register_shutdown_function(function () {
    $tree = new RecursiveDirectoryIterator(BOT_DATA, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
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

class RulesTestBot extends Bot
{
    public array $xr;
    public array $buttons = [];
    public string $message = '';
    public int $calls = 0;
    public int $starts = 0;
    public bool $fail = false;
    public bool $reject = false;
    public string $csv = '';
    public function downloadInput(int $max): ?string { return $this->csv; }
    public function writeWebSecrets() {}
    public function writeWarpKey() {}
    public function setUpstreamDomainOcserv($domain) {}
    public function cloakNginx($reload = true) {}
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array { return ['rc' => 0]; }
    public function config(): array { return ['admin' => [1, 2]]; }
    public function getXray() { return $this->xr; }
    public function originTemplate(string $type): array { return bot_read_json(__DIR__ . "/../config/$type.json"); }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        if ($this->reject) {
            return false;
        }
        $this->xr = $this->xrayNormalize($c);
        $this->starts++;
        return true;
    }
    protected function fetchRuleSet(array $links): array
    {
        $this->calls++;
        if ($this->fail) {
            throw new RuntimeException('provider unavailable');
        }
        $files = ['srs' => base64_encode('SRS-test'), 'mrs' => base64_encode("\x28\xb5\x2f\xfd-test")];
        return ['files' => array_intersect_key($files, $links), 'behavior' => 'domain',
            'matches' => ['domain' => ['domain:example.org', 'full:www.example.net', 'regexp:^video[0-9]+\.example$'],
                'ip' => ['2001:db8:1::/48']]];
    }
    public function request($method, $data, $json_header = 0)
    {
        if ($method === 'sendDocument') {
            $this->csv = $data['document']->data;
        }
        $rows = json_decode($data['reply_markup'] ?? '{}', true)['inline_keyboard'] ?? [];
        if ($rows) {
            $this->message = $data['text'] ?? '';
            $this->buttons = array_column(array_merge(...$rows), 'text', 'callback_data');
            foreach ($this->buttons as $command => $label) {
                if (strlen($command) > 64 || $label === '' || count($this->buttons) > 100) {
                    throw new RuntimeException('Broken inline keyboard');
                }
            }
        }
        return ['ok' => true, 'result' => ['message_id' => 51]];
    }
    public function tap(string $action, string $arg = ''): string
    {
        foreach ($this->buttons as $command => $label) {
            if (preg_match('~^/rs ' . $action . ' [0-9a-f]{10}' . ($arg === '' ? '' : " $arg") . '$~D', $command)) {
                $this->input['callback'] = $command;
                $this->action();
                return $command;
            }
        }
        throw new RuntimeException("Missing $action $arg " . json_encode($this->buttons));
    }
    public function respond(string $text): void
    {
        $reply = $_SESSION['reply'][51];
        unset($_SESSION['reply'][51]);
        $this->{$reply['callback']}($text, ...$reply['args']);
    }
    public function profile(string $type, string $id): array
    {
        $_GET = ['s' => $id, 't' => $type];
        ob_start();
        $this->subscription();
        $body = ob_get_clean();
        return $type === 'cl' && function_exists('yaml_parse') ? yaml_parse($body) : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }
}

ob_start();
bot_write_json(BOT_DATA . '/pac.json', ['hashbot' => 'test', 'domain' => 'vpn.example.org', 'letsencrypt' => 'letsencrypt']);
$b = new RulesTestBot('', $i);
$b->ip = '192.0.2.10';
$b->input = ['from' => 1, 'chat' => 1, 'message_id' => 9, 'message' => '', 'callback' => '/include rulessetlist'];
$xr = bot_read_json(__DIR__ . '/../config/xray.json');
$uid = $b->uuid();
$xr['inbounds'][0]['settings']['clients'][] = ['email' => 'client', 'id' => $uid, 'serverExit' => 'warp'];
$xr['outbounds'][] = $b->parseExit('DE', 'vless://' . $b->uuid() . '@exit.example.net:443?security=tls&type=ws');
$xr['exitRules'] = ['special.example.org' => 'direct'];
$xr['exitDefault'] = 'node-DE';
$b->xr = $xr;
$m = 'https://raw.githubusercontent.com/MetaCubeX/meta-rules-dat/meta/geo/geosite/youtube.mrs';
$s = 'https://github.com/MetaCubeX/meta-rules-dat/raw/refs/heads/sing/geo/geosite/youtube.srs';
$b->action();
$b->respond('YouTube');
$b->respond($s);
$b->tap('step', 'target');
$b->tap('choose', 'node-DE');
$b->tap('interval', '6h');
$b->tap('save');
$list = fn() => $b->getPacConf()['rulessetlist'];
$id = array_key_first($list());
check('single SRS card', $list()[$id]['links'] === ['srs' => $s] && $b->calls === 1 && $b->starts === 1);
check('no synthetic mrs', !isset($b->profile('cl', $uid)['rule-providers']['YouTube-node-DE']));
$b->tap('open');
$b->tap('field', 'mrs');
$b->respond($m);
$b->tap('save');
check('second link preserves first', $list()[$id]['links']['srs'] === $s && $list()[$id]['links']['mrs'] === $m);
check('unchanged matches need no restart', $b->calls === 2 && $b->starts === 1);
$rules = $b->xr['routing']['rules'];
check('explicit > card > user > default > DNS failure', array_column(array_slice($rules, -6), 'outboundTag') === [
    'direct', 'node-DE', 'node-DE', 'warp', 'node-DE', 'block',
] && $rules[3]['domain'][2] === 'regexp:^video[0-9]+\.example$' && $rules[4]['ip'] === ['2001:db8:1::/48']);
foreach (['si', 'cl'] as $type) {
    $profile = $b->profile($type, $uid);
    $name = 'YouTube-node-DE';
    $urls = $type === 'si' ? array_column($profile['route']['rule_set'], 'url', 'tag')
        : array_map(fn($p) => $p['url'] ?? '', $profile['rule-providers']);
    $params = json_decode(base64_decode(strtr(basename($urls[$name]), '-_', '+/')), true);
    check("$type only alias and authenticated list URL", $params === ['t' => $type, 's' => $uid, 'r' => "ruleset.$id"]
        && !str_contains(json_encode($profile), 'exit.example.net'));
    $_GET = $params;
    ob_start();
    $b->subscription();
    check("$type serves approved snapshot", str_ends_with(ob_get_clean(), '-test'));
}
$happ = function ($uid) use ($b) {
    $link = $b->happProfile($b->getPacConf(), $uid);
    return json_decode(base64_decode(substr($link, strlen('happ://routing/onadd/'))), true, 10, JSON_THROW_ON_ERROR);
};
$_GET['cdn'] = 'untrusted.example';
$p = $happ($uid);
$doh = "https://vpn.example.org/dns-querytest/$uid";
check('Happ de-duplicates S+M and defaults to DIRECT', $p['ProxySites'] === ['geosite:youtube'] && $p['GlobalProxy'] === 'false');
check('Happ pinned DoH for both routes, never taken from request', $p['RemoteDNSDomain'] === $doh
    && $p['DomesticDNSDomain'] === $doh && $p['DnsHosts']['vpn.example.org'] === $b->ip
    && !str_contains(json_encode($happ($b->uuid())), $uid));
$manual = 'happ://routing/add/' . base64_encode('{"Name":"My","ProxySites":["custom"]}');
check('upgrade preserves manual profile', str_starts_with($b->happProfile(['happrouting' => $manual], $uid), 'happ://routing/add/'));
$b->setHappRouting($manual);
$b->happRouting('auto');
check('manual profile retained while auto is active', $b->getPacConf()['happrouting'] === $manual && $happ($uid) === $p);
$b->happRouting('manual');
check('return to manual', $b->happProfile($b->getPacConf(), $uid) === $b->happRoutingLink($manual));
$b->happRouting('off');
check('explicit off', $b->happProfile($b->getPacConf(), $uid) === 'happ://routing/off');
$b->happRouting('auto');

$click = function (string $callback) use ($b) {
    $b->input['callback'] = $callback;
    $b->action();
};
$before = $b->getPacConf();
$click('/ruleUpdate');
check('rule update opens without writing and offers only three intervals', $b->getPacConf() === $before
    && $b->buttons === ['/ruleUpdate 1' => '1 min', '/ruleUpdate 5' => '✓ 5 min', '/ruleUpdate 30' => '30 min', '/routes' => 'back']
    && str_contains($b->message, 'Domains and subnets') && str_contains($b->message, 'SRS/MRS'));
foreach ([1, 5, 30] as $minutes) {
    $click("/ruleUpdate $minutes");
    check("select $minutes min without changing other settings", $b->buttons["/ruleUpdate $minutes"] === "✓ $minutes min"
        && $b->getPacConf() === $before + ['ruleUpdateMinutes' => $minutes]);
    $si = array_column($b->profile('si', $uid)['route']['rule_set'], 'update_interval', 'tag');
    $cl = $b->profile('cl', $uid)['rule-providers'];
    foreach (['pac', 'block', 'server-direct'] as $name) {
        check("$name updates every $minutes min in both clients",
            $si[$name] === $minutes . 'm' && $cl[$name]['interval'] === $minutes * 60);
    }
    check("card interval, Happ and Xray unchanged at $minutes min", $si['YouTube-node-DE'] === '21600s'
        && $cl['YouTube-node-DE']['interval'] === 21600 && $happ($uid) === $p && $b->calls === 2 && $b->starts === 1);
}
$click('/ruleUpdate 15');
$b->language = 'ru';
$click('/routes');
check('invalid choice ignored and back shows saved interval', $b->buttons['/ruleUpdate'] === 'Автообновление правил · 30 мин');
$click('/ruleUpdate');
check('Russian update scope and selection', $b->buttons['/ruleUpdate 30'] === '✓ 30 мин'
    && str_contains($b->message, 'PAC') && str_contains($b->message, 'Блокировка')
    && str_contains($b->message, 'Домены и подсети') && str_contains($b->message, 'подписки'));
$b->language = 'en';
$backup = $b->exportPac();
check('snapshot in backup, credentials absent', isset($backup['ruleSnapshots'][$id]) && !str_contains(json_encode($backup), 'exit.example.net'));
$b->xtlsrulesset();
$original = $b->xr;
$startsBeforeView = $b->starts;
check('existing Ruleset node has its usual label', in_array('→ DE', $b->buttons, true));
$b->xr = $b->withoutExitNodes($b->xr);
$b->xtlsrulesset();
check('missing node marked in list', in_array('⛔ node-DE', $b->buttons, true));
$b->tap('open');
check('missing node explained on card', in_array('⛔ node-DE', $b->buttons, true)
    && str_contains($b->message, 'Node missing') && !str_contains($b->message, 'exit.example.net'));
$b->tap('step', 'process');
check('process editor warns about missing node', str_contains($b->message, '⛔ node-DE'));
$b->language = 'ru';
$b->tap('step', 'edit');
$b->tap('step', 'package');
check('package editor warns in Russian', str_contains($b->message, 'Нода отсутствует'));
$b->tap('step', 'edit');
$b->tap('step', 'exit');
check('absent node cannot be selected', !str_contains(implode(' ', array_keys($b->buttons)), 'choose node-DE'));
$b->language = 'en';
$b->xr = $original;
$b->xtlsrulesset();
check('restored node clears warning without editing or restarting', in_array('→ DE', $b->buttons, true)
    && $b->starts === $startsBeforeView && $list() === $backup['rulessetlist']);
$b->input['from'] = 2;
$b->tap('toggle');
check('secondary admin cannot disable server rules', $list()[$id]['enabled']);
$b->input['from'] = 1;
$b->reject = true;
$b->tap('toggle');
check('rejected Xray candidate does not change subscription', $list()[$id]['enabled'] && $happ($uid) === $p);
$b->reject = false;
$token = $b->tap('toggle');
$b->input['callback'] = $token;
$b->action();
check('repeated callback cannot invert toggle', !$list()[$id]['enabled'] && empty($happ($uid)['ProxySites'])
    && $b->ruleBinary($b->getPacConf(), $id, 'srs') === null);
check('disabled cards still reserve the exit', $b->exitInUse(['outbounds'=>[]], 'node-DE'));
$b->tap('toggle');
$cache = BOT_DATA . '/web/rulesets.json';
$stale = bot_read_json($cache);
$stale[$id]['updated'] = 0;
bot_write_json($cache, $stale);
$b->fail = true;
$b->refreshRuleSets();
check('network failure retains verified data and backs off', bot_read_json($cache) === $stale && $b->getState()['ruleRetry'][$id] > time());
$b->fail = false;
$b->updateState(fn() => []);
$b->refreshRuleSets();
check('successful refresh', bot_read_json($cache)[$id]['updated'] > 0);
$b->tap('open');
$b->tap('unlink', 'mrs');
$b->tap('save');
check('remove one link', $list()[$id]['links'] === ['srs' => $s]);
$b->tap('open');
$b->tap('remove');
check('delete clears routing and snapshot', !$list() && !bot_read_json($cache) && !$b->exitInUse(bot_read_json(__DIR__ . '/../config/xray.json'), 'node-DE'));
$b->csv = "card;1;YouTube;proxy;86400;domain;$s;$m\ndirect:86400:https://cdn.jsdelivr.net/gh/MetaCubeX/meta-rules-dat@sing/geo/geoip/ru.srs;1";
$b->importListFile('', 'rulessetlist');
check('old and new CSV in one file', count($list()) === 2 && $happ($uid)['DirectIp'] === ['geoip:ru']);
$b->csv = "card;1;bad;warp;86400;domain;http://localhost/bad.srs;";
$b->importListFile('', 'rulessetlist');
check('invalid upload keeps prior list', count($list()) === 2);
$prior = $b->getPacConf();
$fetches = $b->calls;
$b->applyBackup(['pac' => $backup], true);
check('offline restore loads matching snapshot and re-applies Xray', $b->calls === $fetches && $list() === $backup['rulessetlist']
    && $b->ruleBinary($b->getPacConf(), $id, 'srs') === 'SRS-test'
    && in_array("$id-domain", array_column($b->xr['routing']['rules'], 'ruleTag'), true));
$bad = $backup;
unset($bad['ruleSnapshots']);
try {
    $b->applyBackup(['pac' => $bad], true);
    check('missing snapshot rejected', false);
} catch (RuntimeException $e) {
    check('missing snapshot rejected before writes', $e->getMessage() === 'restore rejected' && $list() === $backup['rulessetlist']);
}
$b->applyBackup(['pac' => $prior], true);
check('restore without forced cards removes their routes', !in_array("$id-domain", array_column($b->xr['routing']['rules'], 'ruleTag'), true)
    && !bot_read_json($cache));
$b->deleteYes('rulessetlist');
$b->ruleName('Video');
$b->respond($s . "\n" . $m);
$b->tap('choose', 'proxy');
$b->tap('field', 'seconds');
$b->respond('90m');
check('MRS editor has no manual type switch', !preg_grep('~^/rs behavior ~', array_keys($b->buttons)));
$b->tap('save');
$both = $list();
$entry = reset($both);
check('both links in one message with a custom interval', $entry['seconds'] === 5400 && count($entry['links']) === 2);
check('normal PROXY uses original providers with no downloads or restart', $b->calls === $fetches
    && $b->profile('cl', $uid)['rule-providers']['Video']['url'] === $m);
check('GeoSite MRS uses domain', $b->profile('cl', $uid)['rule-providers']['Video']['behavior'] === 'domain');
$providers = $b->addClashRuleSet(['rule-providers' => ['Video' => ['url' => 'custom']], 'rules' => [], 'add-rule-providers' => true]);
$sing = $b->addRuleSet(['rules' => [['outbound' => 'proxy', 'addruleset' => true]], 'rule_set' => [['tag' => 'Video']]]);
check('custom template names are preserved', $providers['rule-providers']['Video']['url'] === 'custom'
    && $providers['rule-providers']['rs-Video.2']['url'] === $m && $sing['rule_set'][1]['tag'] === 'rs-Video.2');
$b->tap('open');
$b->tap('field', 'name');
$b->respond('New name');
$b->tap('step', 'exit');
$b->tap('choose', 'direct');
$b->tap('save');
$rows = $list();
$entry = reset($rows);
check('rename and client-only DIRECT', $entry['name'] === 'New name' && $happ($uid)['DirectSites'] === ['geosite:youtube']
    && !isset($happ($uid)['ProxySites']));
$saved = $b->getPacConf();
$oldSrs = 'proxy:86400:https://example.org/legacy.srs';
$withLists = $saved;
$withLists['outbound'] = 'MyProxy';
unset($withLists['letsencrypt']);
$withLists['includelist'] = ['youtube.com' => true];
$withLists['rulessetlist'][$oldSrs] = true;
$b->setPacConf($withLists);
$mihomo = $b->profile('cl', $uid);
$clRules = $mihomo['rules'];
check('MRS DIRECT wins over plain PAC without apps, after explicit exits',
    array_slice($clRules, -3) === ['RULE-SET, New name, DIRECT', 'RULE-SET, pac, PROXY', 'MATCH, DIRECT']
    && in_array('RULE-SET, server-direct, PROXY', array_slice($clRules, 0, -3), true));
$route = $b->profile('si', $uid)['route'];
check('old profiles cannot downgrade rule URLs to HTTP after certificate removal',
    str_starts_with($mihomo['rule-providers']['pac']['url'], 'https://')
    && !str_contains(json_encode([$route['rule_set'], $mihomo['rule-providers']], JSON_UNESCAPED_SLASHES), 'http://'));
check('legacy proxy SRS follows the renamed main outbound',
    in_array($oldSrs, array_column($route['rule_set'], 'tag'), true)
    && count(array_filter($route['rules'], fn($r) => ($r['outbound'] ?? '') === 'MyProxy'
        && in_array($oldSrs, $r['rule_set'] ?? [], true))) === 1);
$b->setPacConf($saved);
$b->tap('open');
$b->tap('step', 'exit');
$b->tap('choose', 'block');
$b->tap('save');
check('client-only BLOCK', $happ($uid)['BlockSites'] === ['geosite:youtube']);
$b->tap('open');
$b->tap('unlink', 'srs');
$b->tap('field', 'mrs');
$b->respond('https://raw.githubusercontent.com/MetaCubeX/meta-rules-dat/meta/geo/geoip/telegram.mrs');
$click('/rs behavior ' . $_SESSION['ruleDraft'][0]);
$b->tap('save');
check('old button cannot override automatic GeoIP type',
    $b->profile('cl', $uid)['rule-providers']['New name']['behavior'] === 'ipcidr');

// Add apps to a card with no URLs, then to a card with both formats.
$b->deleteYes('rulessetlist');
$withoutApps = $b->getPacConf();
$b->ruleName('Browsers');
$b->respond('-');
$b->tap('step', 'process');
$b->tap('field', 'process');
$b->respond("chrome.exe, BAD,REJECT,not/a/process");
$b->respond("chrome.exe, Firefox.exe\nother.exe");
$b->tap('flip', '1');
$b->tap('drop', '2');
$b->tap('step', 'edit');
$b->tap('step', 'package');
$b->tap('field', 'package');
$b->respond('com.android.chrome, org.mozilla.firefox');
$b->tap('flip', '1');
$b->tap('step', 'edit');
$b->tap('step', 'exit');
$b->tap('choose', 'warp');
$oldStarts = $b->starts;
$b->tap('save');
$apps = $list();
$browser = array_key_first($apps);
check('app-only card, literal names, toggles, no provider', $apps[$browser]['links'] === []
    && $apps[$browser]['process'] === ['chrome.exe' => true, 'Firefox.exe' => false]
    && $apps[$browser]['package'] === ['com.android.chrome' => true, 'org.mozilla.firefox' => false]
    && $b->calls === $fetches && $b->starts === $oldStarts + 1);
$b->refreshRuleSets();
check('no refresh for local criteria', $b->calls === $fetches);
$b->tap('open');
$b->tap('field', 'srs');
$b->respond($s);
$b->tap('field', 'mrs');
$b->respond($m);
$b->tap('save');
check('attach links later', count($list()[$browser]['links']) === 2 && $list()[$browser]['process'] === $apps[$browser]['process']);
$b->tap('open');
$b->tap('unlink', 'srs');
$b->tap('unlink', 'mrs');
$b->tap('save');
check('remove both links without losing apps', $list() === $apps && empty($happ($uid)['ProxySites']));
$b->exportList('rulessetlist');
$export = $b->csv;
$b->deleteYes('rulessetlist');
check('removing last forced app retires UUIDs', empty($b->xr['inbounds'][0]['settings']['clients'][0]['appIds']));
$b->importListFile('', 'rulessetlist');
$restoredApps = array_values($list())[0];
check('app CSV includes disabled items', $restoredApps == $apps[$browser]
    && $restoredApps['process'] === $apps[$browser]['process'] && $restoredApps['package'] === $apps[$browser]['package']);
$appOnlyPac = $b->getPacConf();
$b->applyBackup(['pac' => $withoutApps], true);
check('PAC-only restore revokes old app profiles', empty($b->xr['inbounds'][0]['settings']['clients'][0]['appIds'])
    && !in_array('app-warp', array_column($b->xr['routing']['rules'], 'ruleTag'), true));
$b->applyBackup(['pac' => $appOnlyPac], true);
check('restore of app-only PAC creates usable profiles', !empty($b->xr['inbounds'][0]['settings']['clients'][0]['appIds']['warp']));
$prior = $list();
$b->csv = str_replace('chrome.exe', 'chrome.exe,REJECT', $export);
$b->importListFile('', 'rulessetlist');
check('invalid app CSV cannot inject rules', $list() === $prior);

$b->ruleName('Video');
$b->respond("$m $s");
$b->tap('choose', 'node-DE');
$b->tap('interval', '6h');
$b->tap('step', 'process');
$b->tap('field', 'process');
$b->respond('player.exe');
$b->tap('step', 'edit');
$b->tap('save');
$video = array_key_last($list());
$tags = array_column($b->xr['routing']['rules'], 'ruleTag');
check('Xray list overrides app, then user and default',
    in_array('app-warp', $tags, true) && in_array('app-node-DE', $tags, true)
    && array_search("$video-ip", $tags) < array_search('app-warp', $tags)
    && array_search('app-warp', $tags) < array_search('user-warp', $tags));
$ids = $b->xr['inbounds'][0]['settings']['clients'][0]['appIds'];
check('distinct UUID per exit', count(array_unique([...array_values($ids), $uid])) === 3);
$collision = $b->xr;
$collision['inbounds'][0]['settings']['clients'][0]['appIds']['warp'] = $uid;
try {
    $b->xrayNormalize($collision);
    check('app credential collision rejected', false);
} catch (InvalidArgumentException $e) {
    check('app credential collision rejected', $e->getMessage() === 'Invalid application UUID');
}
$b->setPacConf(['outbound' => 'MyProxy', 'includelist' => ['pac.example' => true]] + $b->getPacConf());
$cl = $b->profile('cl', $uid);
$si = $b->profile('si', $uid);
$clRules = array_map(fn($line) => str_replace(' ', '', $line), $cl['rules']);
$siRules = $si['route']['rules'];
$siApps = array_values(array_filter($siRules, fn($r) => isset($r['process_name']) || isset($r['package_name'])));
$clApp = array_search('PROCESS-NAME,chrome.exe,app-WARP', $clRules, true);
check('strict pcgate, MRS and explicit exits before apps, then PAC and MATCH', $clApp !== false
    && in_array('RULE-SET,pcgate,DIRECT', $clRules, true)
    && in_array('RULE-SET,server-direct,PROXY', $clRules, true)
    && array_search('RULE-SET,server-direct,PROXY', $clRules, true) < $clApp
    && array_slice($clRules, -2) === ['RULE-SET,pac,PROXY', 'MATCH,DIRECT']
    && array_search('RULE-SET,pcgate,DIRECT', $clRules, true) < $clApp
    && in_array('RULE-SET,Video-node-DE,PROXY', $clRules, true)
    && array_search('RULE-SET,Video-node-DE,PROXY', $clRules, true) < $clApp
    && in_array('PROCESS-NAME,com.android.chrome,app-WARP', $clRules, true)
    && in_array('PROCESS-NAME,player.exe,app-node-DE', $clRules, true)
    && !in_array('PROCESS-NAME,Firefox.exe,app-WARP', $clRules, true)
    && end($clRules) === 'MATCH,DIRECT' && $cl['rule-providers']['pcgate'] === $b->originTemplate('clash')['rule-providers']['pcgate']);
check('SRS and explicit exits before apps, independent desktop/Android matches, then PAC',
    $siApps === array_slice($siRules, -4, 3)
    && array_column(array_slice($siRules, -6, 2), 'rule_set') === [['server-direct'], ['Video-node-DE']]
    && end($siRules) == ['outbound' => 'MyProxy', 'rule_set' => ['pac']]
    && $siApps[0]['process_name'] === ['chrome.exe'] && $siApps[1]['package_name'] === ['com.android.chrome']
    && array_column($siApps, 'outbound') === ['app-WARP', 'app-WARP', 'app-node-DE']
    && in_array('Video-node-DE', array_column($si['route']['rule_set'], 'tag'), true));
foreach (['cl' => $cl['proxies'], 'si' => $si['outbounds']] as $type => $profiles) {
    $proxies = array_column($profiles, null, $type === 'cl' ? 'name' : 'tag');
    check("$type reuses the main VLESS endpoint and keeps node credentials private",
        $proxies['MyProxy']['uuid'] === $uid && $proxies['app-WARP']['uuid'] === $ids['warp']
        && $proxies['app-node-DE']['uuid'] === $ids['node-DE']
        && $proxies['app-node-DE']['server'] === $proxies['MyProxy']['server']
        && !str_contains(json_encode($profiles), 'exit.example.net'));
}
$b->ruleName('Private');
$b->respond('-');
$b->tap('step', 'package');
$b->tap('field', 'package');
$b->respond('org.example.private');
$b->tap('step', 'edit');
$b->tap('step', 'exit');
$b->tap('choose', 'direct');
$before = $b->starts;
$b->tap('save');
check('app DIRECT stays local', $b->starts === $before && in_array('PROCESS-NAME, org.example.private, DIRECT', $b->profile('cl', $uid)['rules'], true));
unset($b->xr['exitRules']);
$siRules = $b->profile('si', $uid)['route']['rules'];
$clRules = $b->profile('cl', $uid)['rules'];
check('application overrides plain PAC even without any explicit exit providers',
    array_slice($clRules, -3) === ['PROCESS-NAME, org.example.private, DIRECT', 'RULE-SET, pac, PROXY', 'MATCH, DIRECT']
    && array_slice($siRules, -2)[0]['package_name'] === ['org.example.private']
    && end($siRules) == ['outbound' => 'MyProxy', 'rule_set' => ['pac']]);
done();
