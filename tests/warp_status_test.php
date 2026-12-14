<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
require __DIR__ . '/../app/i18n.php';

class WarpTestBot extends Bot
{
    public string $cache;
    public array $traces = [];
    public string $endpoint = '192.0.2.1:1234';
    public array $lastRequest;
    protected function warpCacheFile(): string { return $this->cache; }
    public function getPacConf() { return ['hashbot' => 'demo']; }
    public function secret(string $name): string { return ''; }
    public function syncWarpProfile() {}
    public function request($method, $data, $json_header = 0) { $this->lastRequest = $data; }
    public function warpTrace(string $host = 'cloudflare.com'): array { return $this->traces[$host] ?? []; }
    public function ssh($cmd, $service, $wait = true, $log = '/dev/null')
    {
        if ($service !== 'wp' || !str_contains($cmd, 'wg show all endpoints') || !str_contains($cmd, 'print $3')) {
            throw new RuntimeException('Unexpected command');
        }
        return $this->endpoint;
    }
}
$b = new WarpTestBot('', $i);
$b->cache = tempnam(sys_get_temp_dir(), 'warp-');
$b->input = ['from' => 1, 'chat' => 1, 'message_id' => 42, 'callback' => '/warpCheck', 'message' => ''];
check('missing status', $b->cachedWarp()[3] === 'stale');
$b->traces['cloudflare.com'] = ['warp' => 'plus', 'ip' => '192.0.2.2', 'loc' => 'DE', 'colo' => 'FRA'];
$b->action();
check('manual check shows endpoint and exit', str_contains($b->lastRequest['text'], 'endpoint: 192.0.2.1:1234')
    && str_contains($b->lastRequest['text'], 'WARP+') && str_contains($b->lastRequest['text'], '192.0.2.2 · DE (FRA)'));
$b->traces = ['1.1.1.1' => ['warp' => 'on']];
$b->time_warp_status = 0;
$b->checkWarpStatus();
check('transient failure', $b->cachedWarpStatus() === 'plus');
$b->time_warp_status = 0;
$b->checkWarpStatus();
check('IP alone is insufficient', $b->cachedWarp() === ['off', '', '192.0.2.1:1234', 'domain']);
$b->endpoint = 'untrusted output';
$b->traces = ['cloudflare.com' => ['errno' => 7]];
$b->checkWarpStatus(true);
check('SOCKS failure and safe endpoint', $b->cachedWarp() === ['off', '', '', 'proxy']);
$b->traces = ['cloudflare.com' => ['warp' => 'off', 'ip' => '192.0.2.3']];
$b->checkWarpStatus(true);
check('non-WARP IP never displayed', $b->cachedWarp() === ['off', '', '', 'inactive']);
check('unknown status fails closed', $b->warpStatus(['warp' => 'other']) === 'off');
file_put_contents($b->cache, "on\nold\n");
check('compatible cache', $b->cachedWarpStatus() === 'on');
touch($b->cache, time() - 181);
check('expired cache', $b->cachedWarp()[3] === 'stale');
unlink($b->cache);
done();
