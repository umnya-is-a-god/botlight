<?php
// Real data files and locks, simulated SSH and Telegram results.
require __DIR__ . '/lib.php';
define('BOT_DATA', sys_get_temp_dir() . '/botlight-stats-' . bin2hex(random_bytes(8)));
mkdir(BOT_DATA, 0700);
register_shutdown_function(function () {
    $tree = new RecursiveDirectoryIterator(BOT_DATA, FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree, RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir(BOT_DATA);
});
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
foreach (['xray', 'web', 'octraffic'] as $dir) {
    mkdir(BOT_DATA . "/$dir");
}

class AccountingBot extends Bot
{
    public ?array $counts = [];
    public string $epoch = 'boot-101-201';
    public ?string $oc = null;
    public int $backups = 0;
    public int $queries = 0;
    public bool $accept = true;
    public bool $locked = true;
    public bool $trackWrites = false;

    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        if ($service === 'oc') {
            return ['rc' => $this->oc === null ? 1 : 0, 'out' => $this->oc ?? ''];
        }
        if ($cmd === 'sh /scripts/xray_service.sh restart') {
            return ['rc' => null, 'out' => ''];
        }
        if ($cmd === 'sh /scripts/xray_service.sh stats') {
            $this->queries++;
            $stat = [];
            foreach ($this->counts ?? [] as $key => $value) {
                $stat[] = ['name' => $key] + ($value ? ['value' => (string) $value] : []);
            }
            return ['rc' => $this->counts === null ? null : 0,
                'out' => $this->epoch . "\n" . json_encode(['stat' => $stat])];
        }
        if (str_contains($cmd, 'xray_service.sh validate')) {
            return ['rc' => $this->accept ? 0 : 1, 'err' => '', 'out' => ''];
        }
        throw new LogicException("Unexpected command: $cmd");
    }
    public function config(): array { return ['admin' => []]; }
    public function configRejected(string $what, string $error) {}
    public function userXr($i) {}
    public function ocDisabled(): bool { return false; }
    public function getClientsOc() { return ['alice', 'bob', 'renamed']; }
    public function backupKey(): array { return ['test']; }
    public function sendBackup(): bool { return ++$this->backups === 2; }
    public function syncDeny() { $this->checkLock(); }
    public function getPacConf()
    {
        if ($this->trackWrites) {
            $this->checkLock();
        }
        return parent::getPacConf();
    }
    private function checkLock(): void
    {
        if (bot_try_lock(BOT_DATA . '/pac.json', fn() => null)) {
            $this->locked = false;
        }
    }
}

$pac = ['backup' => date('Y-m-d H:i:s', time() - 300) . ' / 1 day', 'reset_monthly' => true,
    'rulessetlist' => ['rs123456789abc' => ['enabled' => true, 'target' => 'warp',
        'links' => [], 'process' => ['player.exe' => true]]]];
bot_write_json(BOT_DATA . '/pac.json', $pac);
$b = new AccountingBot('test', []);
$b->trackWrites = true;
$b->denyIp(['192.0.2.1']);
$b->whiteIp('192.0.2.2');
$b->trackWrites = false;
check('access list read and publish hold the PAC lock', $b->locked
    && $b->getPacConf()['deny'] === ['192.0.2.1'] && $b->getPacConf()['white'] === ['192.0.2.2']);
$scan = new class('test', []) extends AccountingBot {
    public function config(): array { return ['admin' => [1]]; }
    public function analysisIp(int $page = 0, $return = false, $new = false)
    {
        $this->whiteIp('198.51.100.0/24');
        return array_fill_keys(['198.51.100.5', '203.0.113.1'], [['title' => 'demo']]);
    }
};
$scan->setPacConf($scan->getPacConf() + ['autodeny' => true, 'autoscan' => true, 'silence' => 2]);
$scan->autoAnalyzeLogs();
check('scan respects a subnet exempted before the ban was written',
    $scan->getPacConf()['deny'] === ['192.0.2.1', '203.0.113.1']);

$xr = bot_read_json(__DIR__ . '/../config/xray.json');
foreach (['alice', 'bob'] as $user) {
    $xr['inbounds'][0]['settings']['clients'][] = ['email' => $user, 'id' => $b->uuid()];
}
$b->saveXray($b->xrayNormalize($xr));
$path = BOT_DATA . '/xray/xray.json';
foreach (['sing', 'clash'] as $type) {
    foreach (['o', 'd'] as $choice) {
        $b->choiceTemplate($type, 0, $choice);
        $config = json_decode(bot_read($path));
        $clients = $config->inbounds[0]->settings->clients;
        check("$type $choice preserves Xray objects and profile ownership",
            is_object($config->stats) && is_object($config->policy->levels)
            && ($clients[0]->{$type . 'template'} ?? null) === ($choice === 'o' ? base64_encode('origin') : null)
            && $clients[2]->email === 'app:warp:alice');
    }
}
$before = bot_read($path);
$b->accept = false;
$b->choiceTemplate('sing', 0, 'o');
check('rejected template leaves validated file intact', bot_read($path) === $before);
check('traffic units extend past a TiB', $b->getBytes(1024 ** 4) === '1 TB' && $b->getBytes(1.5 * 1024 ** 5) === '1.5 PB');

$b->checkBackup();
$b->checkBackup();
check('backup delivery failure has a retry, no completion time', $b->backups === 1
    && $b->getState()['backup_retry'] > time() && !isset($b->getState()['last_backup_time']));
$b->updateState(fn($st) => array_replace($st, ['backup_retry' => time() - 1]));
$b->checkBackup();
$b->checkBackup();
check('successful retry completes the same period once', $b->backups === 2
    && isset($b->getState()['last_backup_time']) && !isset($b->getState()['backup_due']));

$counts = [
    'inbound>>>vless_tls>>>traffic>>>uplink' => 130, 'inbound>>>vless_tls>>>traffic>>>downlink' => 0,
    'user>>>alice>>>traffic>>>uplink' => 40, 'user>>>app:warp:alice>>>traffic>>>uplink' => 30,
    'user>>>bob>>>traffic>>>uplink' => 50,
];
$b->counts = $counts;
$b->xrayStatsUser(true);
$traffic = fn($user) => $b->userTraffic($b->getXrayStats(), ['email' => $user]);
check('profile traffic belongs to its owner', $traffic('alice') === [0, 70] && $traffic('bob') === [0, 50]);
$b->xrayStatsUser();
$b->time_xray_stats = time() - 10;
$b->xrayStatsUser();
check('one new poll after ten seconds', $b->queries === 2);
$b->counts = null;
check('lost reset reply leaves both users unchanged', !$b->resetCounters('alice')
    && $traffic('alice') === [0, 70] && $traffic('bob') === [0, 50]);
$b->counts = $counts;
$b->xrayStatsUser(true);
check('first complete poll after outage preserves totals', $traffic('bob') === [0, 50]);
check('one snapshot resets all profiles', $b->resetCounters('alice') && $traffic('alice') === [0, 0]);
$b->counts['user>>>app:warp:alice>>>traffic>>>uplink'] += 3;
$b->xrayStatsUser(true);
check('read-only baseline survives a poll', $traffic('alice') === [0, 3] && $traffic('bob') === [0, 50]);
$b->accept = true;
$b->restartXray($b->getXray());
$b->xrayStatsUser(true);
check('missing restart acknowledgement with unchanged process preserves baseline',
    $traffic('alice') === [0, 3] && $traffic('bob') === [0, 50]);
$b->epoch = 'boot-101-202';
$b->counts['inbound>>>vless_tls>>>traffic>>>uplink'] = 300;
$b->xrayStatsUser(true);
check('new process with higher readings and reused PID', $traffic('alice') === [0, 76] && $traffic('bob') === [0, 100]);

$session = function ($login, $in, $out, $start = 123) {
    return json_encode([['ID' => 9, 'Username' => $login, 'Device' => 'vpns0', 'raw_connected_at' => $start]])
        . "\n__dev\nvpns0 $in $out\n";
};
$sample = function ($data) use ($b) {
    $b->oc = $data;
    $b->time_oc_traffic = 0;
    $b->ocTraffic();
};
$sample($session('alice', 500, 100));
$b->oc = $session('alice', 750, 200);
check('OC reset samples fresh bytes', $b->resetOcStats($b->shortId('alice'), true));
$sample($session('alice', 790, 210));
check('OC counts only the new period', $b->ocUserTraffic('alice') === [10, 40]);
$b->oc = $session('alice', '', '');
check('missing device counters cancel reset', !$b->resetOcStats(null, true) && $b->ocUserTraffic('alice') === [10, 40]);
$sample($session('bob', 810, 250));
check('PID reused before a disconnect file', $b->ocUserTraffic('alice') === [10, 40] && $b->ocUserTraffic('bob') === [250, 810]);
$final = BOT_DATA . '/octraffic/123-9';
file_put_contents($final, "alice\n800\n225\n");
$sample($session('bob', 812, 255));
check('late disconnect adds only the remaining bytes to the old owner', $b->ocUserTraffic('alice') === [25, 50]
    && $b->ocUserTraffic('bob') === [255, 812] && !file_exists($final));
$sample("[]\n__dev\n");
$sample($session('bob', 900, 300, 555));
check('same PID and login with new connection time', $b->ocUserTraffic('bob') === [555, 1712]);
$b->ocTrafficRename('bob', 'renamed');
file_put_contents($final, "bob\n930\n335\n");
$sample("[]\n__dev\n");
check('disconnect after rename', $b->ocUserTraffic('renamed') === [590, 1742] && $b->ocUserTraffic('bob') === [0, 0]);

$b->updateState(fn($st) => $st + ['last_reset_month' => '2000-01']);
$b->counts = null;
$b->checkResetXrayStats();
check('monthly OC reset is independent of an Xray outage', $b->ocUserTraffic(null) === [0, 0]
    && $b->getState()['last_reset_oc_month'] === date('Y-m') && $b->getState()['last_reset_month'] === '2000-01');
$sample($session('alice', 4, 7));
$b->counts = $counts;
$b->checkResetXrayStats();
check('Xray retry does not reset OC twice', $b->getState()['last_reset_month'] === date('Y-m')
    && $traffic('bob') === [0, 0] && $b->ocUserTraffic(null) === [7, 4]);
$b->updateState(fn($st) => array_replace($st, ['last_reset_month' => '2000-01', 'last_reset_oc_month' => '2000-01']));
$b->oc = $b->counts = null;
$xr['inbounds'][0]['settings']['clients'] = [];
$b->saveXray($b->xrayNormalize($xr));
$b->checkResetXrayStats();
check('idle Xray completes, unavailable OC waits', $b->getState()['last_reset_month'] === date('Y-m')
    && $b->getState()['last_reset_oc_month'] === '2000-01' && $b->ocUserTraffic(null) === [7, 4]);
done();
