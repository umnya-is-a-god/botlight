<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
require __DIR__ . '/../app/i18n.php';

class WarpTestBot extends Bot
{
    public string $cache;
    public array $traces = [];
    public string $state = '';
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
        if ($service === 'wp' && str_contains($cmd, '/run/warp-state')) { return $this->state; }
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
check('IP alone is insufficient', array_slice($b->cachedWarp(), 0, 4) === ['off', '', '192.0.2.1:1234', 'domain']);
$b->traces = ['cloudflare.com' => ['errno' => 28, 'error' => 'private'], '1.1.1.1' => ['errno' => 97]];
$b->action();
check('only safe diagnostic codes', str_contains($b->lastRequest['text'], 'cURL 28')
    && str_contains($b->lastRequest['text'], 'cURL 97') && !str_contains($b->lastRequest['text'], 'private'));
$b->endpoint = 'untrusted output';
$b->traces = ['cloudflare.com' => ['errno' => 7]];
$b->checkWarpStatus(true);
check('SOCKS failure and safe endpoint', $b->cachedWarp() === ['off', '', '', 'proxy']);
foreach (['profile', 'route', 'handshake', 'dns', 'egress', 'untrusted'] as $state) {
    $b->state = $state;
    $b->action();
    $reason = $state === 'untrusted' ? 'proxy' : $state;
    check("wp $state", $b->cachedWarp()[3] === $reason && str_contains($b->lastRequest['text'], $b->i18n("warp $reason")));
}
$b->traces = ['cloudflare.com' => ['warp' => 'off', 'ip' => '192.0.2.3']];
$b->checkWarpStatus(true);
check('non-WARP IP never displayed', $b->cachedWarp() === ['off', '', '', 'inactive']);
check('unknown status fails closed', $b->warpStatus(['warp' => 'other']) === 'off');
file_put_contents($b->cache, "on\nold\n");
check('compatible cache', $b->cachedWarpStatus() === 'on');
touch($b->cache, time() - 181);
check('expired cache', $b->cachedWarp()[3] === 'stale');
unlink($b->cache);
class WarpSwitchBot extends WarpTestBot
{
    public int $probes = 0;
    public array $settings = ['warplist' => ['example.org' => true]];
    protected function warpPowerFile(): string { return $this->cache . '.power'; }
    public function config(): array { return ['admin' => [1, 2]]; }
    public function getPacConf() { return $this->settings; }
    public function setPacConf(array $conf) { $this->settings = $conf; }
    public function warpTrace(string $host = 'cloudflare.com'): array
    {
        $this->probes++;
        return ['warp' => 'on'];
    }
    public function request($method, $data, $json_header = 0)
    {
        $this->lastRequest = [$method] + $data;
        return ['ok' => true];
    }
}
$b = new WarpSwitchBot('', $i);
$b->cache = tempnam(sys_get_temp_dir(), 'warp-');
$b->pac = $b->cache . '.pac';
$b->input = ['chat' => 1, 'from' => 1, 'message_id' => 42, 'callback_id' => 5, 'callback' => '/warpPower stop', 'message' => ''];
$toggle = fn() => json_decode($b->lastRequest['reply_markup'], true)['inline_keyboard'][0][0];
$b->checkWarpStatus(true);
$b->action();
check('switch off without a new menu', $b->lastRequest[0] === 'editMessageText' && $b->lastRequest['message_id'] === 42
    && $toggle() === ['text' => 'WARP 🔴', 'callback_data' => '/warpPower start']);
check('off hides old endpoint and exit', $b->cachedWarpStatus() === 'off' && !str_contains($b->lastRequest['text'], 'endpoint'));
$b->action();
$b->checkWarpStatus(true);
$b->addWarpPlus('-');
check('off skips probes and registration', $b->probes === 1 && $b->settings['warpoff'] === 1 && trim(file_get_contents($b->cache . '.power')) === '1');
$b->input['callback'] = '/warpPower start';
$b->action();
check('switch on preserves rules and waits for check', $b->settings === ['warplist' => ['example.org' => true]]
    && file_get_contents($b->cache . '.power') === '' && $b->cachedWarp()[3] === 'starting'
    && $toggle() === ['text' => 'WARP 🟢', 'callback_data' => '/warpPower stop']);
$b->checkWarpStatus(true);
$b->refreshWarpStart();
check('start status after check', $b->probes === 2 && str_contains($b->lastRequest['text'], '🟢 on'));
$b->warpPower('stop');
$b->warpPower('start');
$b->update(1, 42, 'Other menu');
$b->checkWarpStatus(true);
$b->refreshWarpStart();
check('startup does not reopen menu after navigation', $b->lastRequest['text'] === 'Other menu');
$b->input['from'] = 2;
$b->warpPower('stop');
check('switch main admin only', empty($b->settings['warpoff']) && $b->lastRequest[0] === 'answerCallbackQuery');
foreach (glob(dirname($b->cache) . '/.' . basename($b->cache) . '*.lock') as $file) {
    unlink($file);
}
unlink($b->cache . '.power');
unlink($b->cache);

class RegistrationBot extends WarpTestBot
{
    public array $messages = [];
    public array $commands = [];
    public string $failAt = '';
    public int $saved = 0;
    public function setSecret(string $name, ?string $value) { $this->saved++; }
    public function writeWarpKey() {}
    public function request($method, $data, $json_header = 0)
    {
        $this->messages[] = [$method, $data['message_id']];
        $this->lastRequest = $data;
        return ['ok' => true];
    }
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        $this->commands[] = $cmd;
        return ['rc' => $this->failAt !== '' && str_contains($cmd, $this->failAt) ? 1 : 0];
    }
}
foreach (['ok', 'socks', 'registration', 'rollback'] as $case) {
    $b = new RegistrationBot('', $i);
    $b->cache = tempnam(sys_get_temp_dir(), 'warp-');
    $b->input = ['chat' => 1, 'from' => 1, 'message_id' => 42];
    $b->failAt = match ($case) {
        'registration' => 'wgcf register',
        'rollback' => 'cp -p old/',
        default => '',
    };
    $b->traces = $case === 'ok' ? ['cloudflare.com' => ['warp' => 'on']] : [];
    $b->registerWarp('-');
    $calls = implode("\n", $b->commands);
    check("$case only one menu", array_unique(array_column($b->messages, 0)) === ['editMessageText']
        && array_unique(array_column($b->messages, 1)) === [42] && str_contains($b->lastRequest['reply_markup'], 'warpCheck'));
    check("$case saves license only after proxy success", $b->saved === (int) ($case === 'ok'));
    check("$case rollback", str_contains($calls, 'cp -p old/') === in_array($case, ['socks', 'rollback'], true));
    check("$case status", match ($case) {
        'ok' => $b->cachedWarpStatus() === 'on' && str_contains($calls, 'warp_tunnel.sh connect'),
        'rollback' => str_contains($b->lastRequest['text'], 'Previous profile unavailable'),
        'socks' => str_contains($b->lastRequest['text'], 'SOCKS check') && substr_count($calls, 'warp_tunnel.sh connect') === 2,
        default => str_contains($b->lastRequest['text'], 'Previous profile restored'),
    });
    unlink($b->cache);
}
done();
