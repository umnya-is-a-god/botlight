<?php
// The production menu, Xray normalization, file commits and locks. Stub
// only the network: both the upstream list and the remote service replies.
require __DIR__ . '/lib.php';
define('BOT_DATA', sys_get_temp_dir() . '/torrents-' . bin2hex(random_bytes(6)));
mkdir(BOT_DATA, 0700);
mkdir(BOT_DATA . '/xray');
mkdir(BOT_DATA . '/web');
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

class TorrentTestBot extends Bot
{
    public int $downloads = 0;
    public int $starts = 0;
    public array $messages = [];
    public array $keyboard = [];
    public array $startsRc = [];
    public bool $oldImage = false;
    public bool $reject = false;
    public ?array $domains = ['full:tracker.example', 'domain:example.net'];
    public $onDownload;
    public function config(): array { return ['admin' => [1, 2]]; }
    public function xrayCounters(): ?array { return null; }
    public function request($method, $data, $json_header = 0)
    {
        $this->messages[] = $data['text'] ?? '';
        if ($method === 'editMessageText') {
            $rows = json_decode($data['reply_markup'], true)['inline_keyboard'];
            $this->keyboard = array_column(array_merge(...$rows), 'text', 'callback_data');
        }
        return ['ok' => true];
    }
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        if (str_contains($cmd, 'xray_service.sh restart')) {
            ++$this->starts;
            $rc = $this->startsRc ? array_shift($this->startsRc) : 0;
            if ($rc === 'throw') {
                throw new RuntimeException('Interrupted restart');
            }
        } elseif (str_contains($cmd, 'xray_service.sh validate')) {
            $rc = (int) $this->reject;
        } elseif ($cmd === 'test -x /usr/bin/xray-bt') {
            $rc = (int) $this->oldImage;
        } else {
            throw new LogicException('Unexpected command');
        }
        return ['rc' => $rc, 'err' => '', 'out' => ''];
    }
    protected function fetchRuleSet(array $links): array
    {
        ++$this->downloads;
        if ($this->onDownload) {
            ($this->onDownload)();
        }
        if ($this->domains === null) {
            throw new RuntimeException('Offline');
        }
        return ['matches' => ['domain' => $this->domains, 'ip' => []]];
    }
    public function click(string $cmd): void
    {
        $this->input['callback'] = $cmd;
        $this->action();
    }
}

bot_write_json(BOT_DATA . '/pac.json', ['hashbot' => 'demo', 'blocklist' => ['manual.example' => true], 'bridge' => '192.0.2.2']);
$b = new TorrentTestBot('', $i);
$b->input = ['chat' => 1, 'from' => 1, 'message_id' => 5, 'message' => ''];
$x = bot_read_json(__DIR__ . '/../config/xray.json');
$x['inbounds'][0]['settings']['clients'][] = ['email' => 'one', 'id' => $b->uuid(), 'serverExit' => 'warp'];
$x['exitRules'] = ['tracker.example' => 'direct'];
$x['exitDefault'] = 'warp';
$b->saveXray($b->xrayNormalize($x));
$original = $b->getXray();
$b->click('/routes');
check('off by default', $b->keyboard['/torrents on'] === 'Block torrents 🔴');
$b->input['from'] = 2;
$b->click('/torrents on');
check('only main admin', !$b->downloads && !$b->starts);
$b->input['from'] = 1;
$b->oldImage = true;
$b->click('/torrents on');
check('old image leaves it off', !$b->downloads && in_array($i['torrent image']['en'], $b->messages, true));
$b->oldImage = false;
$domains = $b->domains;
foreach ([null, [], ['regexp:.*'], ['domain:com'], ['full:127.0.0.1']] as $invalid) {
    $b->domains = $invalid;
    $b->click('/torrents on');
    check('no valid list, no partial activation', !$b->starts && $b->getXray() === $original);
}
$b->domains = $domains;
$b->reject = true;
$b->click('/torrents on');
check('invalid candidate leaves current config intact', !$b->starts && $b->getXray() === $original);
$b->reject = false;
foreach ([1, 3, 4, null, 'throw'] as $rc) {
    $before = $b->starts;
    $b->startsRc = [$rc, 0];
    $b->click('/torrents on');
    check('failure, firewall block or unknown rolls back', $b->starts === $before + 2 && $b->getXray() === $original
        && isset($b->keyboard['/torrents on']));
}
$b->click('/torrents on');
$active = $b->getXray();
$rules = $active['routing']['rules'];
check('all VLESS users before manual rules, private guard first', $rules[1]['ruleTag'] === 'private-block'
    && $rules[2]['protocol'] === ['bittorrent'] && $rules[3]['domain'] === $domains
    && $rules[2]['inboundTag'] === ['vless_tls'] && $rules[3]['inboundTag'] === ['vless_tls']
    && array_column(array_slice($rules, 2, 2), 'outboundTag') === ['block', 'block']
    && $rules[4]['domain'] === ['domain:manual.example'] && $rules[5]['outboundTag'] === 'direct');
check('saved on and not exported to public pool', $b->keyboard['/torrents off'] === 'Block torrents 🟢'
    && !isset(bot_read_json(BOT_DATA . '/web/xray.json')['blockedTrackers'])
    && $b->xrayNormalize($active)['routing'] === $active['routing']
    && $b->withoutExitNodes($active)['blockedTrackers'] === $domains);
$starts = $b->starts;
$downloads = $b->downloads;
$b->click('/torrents on');
$b->refreshTorrentTrackers();
check('repeated click and early cron do nothing', $b->starts === $starts && $b->downloads === $downloads);
$expire = function () use ($b) {
    $b->updateState(function ($s) {
        $s['torrentCache']['updated'] = 0;
        unset($s['torrentRetry']);
        return $s;
    });
};
$expire();
$b->refreshTorrentTrackers();
check('unchanged list needs no restart', $b->starts === $starts && $b->downloads === $downloads + 1);
$expire();
$b->domains = null;
$b->refreshTorrentTrackers();
$b->refreshTorrentTrackers();
check('failed refresh backs off and keeps previous list', $b->getXray() === $active && $b->downloads === $downloads + 2
    && $b->getState()['torrentRetry'] > time());
$expire();
$b->domains = ['full:new.example'];
$b->startsRc = [1, 0];
$b->refreshTorrentTrackers();
check('rejected refresh not published', $b->getXray() === $active && $b->getState()['torrentCache']['domains'] === $domains);
$expire();
$b->refreshTorrentTrackers();
check('accepted refresh published', $b->getXray()['blockedTrackers'] === $b->domains && !isset($b->getState()['torrentRetry']));
$expire();
$b->domains = null;
$b->click('/torrents off');
check('offline disable restores exact routing', $b->getXray() === $original);
$b->click('/torrents on');
check('offline re-enable uses verified snapshot', $b->getXray()['blockedTrackers'] === ['full:new.example']);
$expire();
$b->domains = $domains;
$b->onDownload = fn() => $b->click('/torrents off');
$b->refreshTorrentTrackers();
check('late download cannot undo disable', $b->getXray() === $original);
$downloads = $b->downloads;
$b->refreshTorrentTrackers();
check('no refresh when disabled', $downloads === $b->downloads);
$empty = $original;
$empty['inbounds'][0]['settings']['clients'] = [];
$b->saveXray($b->xrayNormalize($empty));
$b->onDownload = null;
$b->startsRc = [4, 4];
$b->click('/torrents on');
check('idle allowed with no clients', isset($b->keyboard['/torrents off']));
$b->click('/torrents off');
check('can disable with no clients', !isset($b->getXray()['blockedTrackers']));
done();
