<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';

class FeatureBot extends Bot
{
    public array $pacData = ['hashbot' => 'test', 'domain' => 'example.org', 'transport' => 'Reality'];
    public array $xr;
    public array $stats = [];
    public array $calls = [];
    public array $reply = [];
    public array $sshReply = [];
    public ?array $counters = [];
    public array $qr = [];

    public function getPacConf() { return $this->pacData; }
    public function getXray() { return $this->xr; }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        $this->xr = $this->xrayNormalize($c);
        return true;
    }
    public function qrXray($i, $s = false) { $this->qr = [$i, (int) $s]; }
    public function request($method, $data, $json_header = 0)
    {
        $this->calls[] = $method;
        return $this->reply;
    }
    public function updateXrayStats(callable $fn) { $this->stats = $fn($this->stats); }
    public function xrayCounters(): ?array { return $this->counters; }
    public function xrayUptime(): ?int { return 7; }
    public function sshRun($cmd, $service, $wait = true, $log = '/dev/null'): array
    {
        $this->calls[] = $cmd;
        return $this->sshReply;
    }
    public function originTemplate(string $type): array
    {
        return bot_read_json(__DIR__ . "/../config/$type.json");
    }
}

$b = new FeatureBot('', []);
$b->xr = bot_read_json(__DIR__ . '/../config/xray.json');
$uid = $b->uuid();
$b->xr['inbounds'][0]['settings']['clients'] = [
    ['id' => $uid, 'email' => 'first', 'warpExit' => true],
    ['id' => $b->uuid(), 'email' => 'second'],
];
foreach (['_2', ' 2'] as $suffix) {
    $b->qr = [];
    $b->input = ['message' => '', 'callback' => "/qrXray $uid$suffix"];
    $b->action();
    check('QR callback ' . $suffix, $b->qr === [0, 2]);
}
check('ML-KEM in Reality URL', str_contains($b->linkXray(0), 'support-x25519mlkem768=true'));
$b->pacData['warplist'] = ['example.net' => true];
$b->pacData['blocklist'] = ['example.org' => true];
$beforeMigration = $b->xr;
foreach (['rules', 'direct', 'all'] as $mode) {
    $b->pacData['warp_mode'] = $mode;
    $b->xr = $b->xrayNormalize($beforeMigration);
    check("inactive entries kept $mode", $b->xr['exitRules']['example.net'] === 'warp'
        && isset($b->xr['exitRulesOff']['example.net']) === ($mode !== 'rules'));
    $rules = $b->xr['routing']['rules'];
    check("priority $mode", array_column(array_slice($rules, 0, 4), 'outboundTag') === ['api','block','block','warp']
        && $rules[$mode === 'rules' ? 4 : 3]['user'] === ['first']);
    check("default $mode", match ($mode) {
        'rules' => $rules[3]['domain'] === ['domain:example.net'],
        'all' => $rules[4]['network'] === 'tcp,udp',
        'direct' => $rules[4]['outboundTag'] === 'direct' && $rules[5]['ruleTag'] === 'dns-unresolved',
    });
}
$b->xr['inbounds'][0]['settings']['clients'][0]['email'] = 'renamed';
$b->xr = $b->xrayNormalize($b->xr);
check('rename preserves exit', $b->xr['routing']['rules'][3]['user'] === ['renamed']);
unset($b->xr['inbounds'][0]['settings']['clients'][0]);
$b->xr = $b->xrayNormalize($b->xr);
check('delete clears exit', !in_array('user-warp', array_column($b->xr['routing']['rules'], 'ruleTag'), true));

$b->stats = $old = ['users' => ['first' => ['global' => ['upload' => 100]], 'second' => []]];
$b->xr['inbounds'][0]['settings']['clients'][] = ['email' => 'first'];
$b->counters = null;
check('API failure preserves totals', !$b->resetCounters('first') && $b->stats === $old);
$key = 'user>>>first>>>traffic>>>uplink';
$b->counters = [$key => 80];
check('incomplete snapshot preserves totals', !$b->resetCounters('first') && $b->stats === $old);
$b->counters += ['user>>>second>>>traffic>>>downlink' => 42,
    'inbound>>>vless_tls>>>traffic>>>uplink' => 100, 'inbound>>>vless_tls>>>traffic>>>downlink' => 50];
$traffic = fn($name) => $b->userTraffic($b->stats, ['email' => $name]);
check('only selected user reset', $b->resetCounters('first') && $traffic('first') === [0, 0]
    && $traffic('second') === [42, 0] && $b->stats['session']['upload'] === 100);
$b->counters[$key] += 10;
$b->xrayStatsUser(true);
check('next poll counts only new traffic', $traffic('first') === [0, 10] && $traffic('second') === [42, 0]);
check('confirmed global reset', $b->resetCounters(null) && $traffic('second') === [0, 0]);
$b->xrayStatsUser(true);
check('unchanged values stay reset', $traffic('first') === [0, 0] && array_sum($b->stats['session']) === 0);
$b->reply = ['ok' => true, 'result' => [['update_id' => 123]]];
check('skip last queued event', $b->cleanQueue() === 124);
$b->reply = ['ok' => false, 'error_code' => 401];
check('startup failure retries', $b->cleanQueue() === null && $b->retryDelay($b->reply) === 60);
check('retry_after', $b->retryDelay(['error_code' => 429, 'parameters' => ['retry_after' => 42]]) === 42);
$b->calls = [];
$b->retryDelay(['error_code' => 409, 'description' => 'Conflict: webhook active']);
check('webhook conflict', $b->calls === ['deleteWebhook']);

require __DIR__ . '/../app/i18n.php';
$cert = new class('', $i) extends FeatureBot {
    public string $outcome = 'unchanged';
    public function setPacConf(array $conf) { $this->pacData = $conf; }
    public function adguardSync() {}
    public function chocdomain($domain) {}
    public function setUpstreamDomainOcserv($domain) {}
    public function menu($type = false, $arg = false, $return = false) {}
    public function certTask(bool $force = false, int $chat = 0, bool $newName = false)
    {
        $this->calls[] = ['schedule', $force, $newName];
    }
    public function request($method, $data, $json_header = 0)
    {
        $this->calls[] = [$method, $data['chat_id'], $data['message_id'] ?? $data['text']];
        return ['ok' => true, 'result' => ['message_id' => 100 + count($this->calls)]];
    }
    public function renewCert(bool $force, int $chat = 0): bool
    {
        $this->calls[] = ['renew', $chat, $force];
        if ($this->outcome === 'throw') {
            throw new RuntimeException('certbot');
        }
        if ($this->outcome !== 'unchanged') {
            $this->send($chat, $this->outcome);
        }
        return $this->outcome !== 'failed';
    }
};
$cert->input = ['chat' => 7];
$cert->pacData['letsencrypt'] = 'letsencrypt';
$cert->setAdKey('phone');
$cert->chOcSubdomain('vpn');
$cert->setAdKey('-');
check('only new names schedule a certificate notice', $cert->calls === array_fill(0, 2, ['schedule', false, true]));
foreach (['installed', 'failed', 'unchanged', 'throw'] as $outcome) {
    $cert->calls = [];
    $cert->outcome = $outcome;
    $threw = false;
    try {
        $cert->runCertTask('name', 7);
    } catch (RuntimeException $e) {
        $threw = $e->getMessage() === 'certbot';
    }
    $expected = [['sendMessage', 7, $cert->i18n('certificate for new name')], ['renew', 7, false]];
    if (in_array($outcome, ['installed', 'failed'], true)) {
        $expected[] = ['sendMessage', 7, $outcome];
    }
    $expected[] = ['deleteMessage', 7, 101];
    check("certificate $outcome: delete only the temporary notice", $cert->calls === $expected && $threw === ($outcome === 'throw'));
}
$cert->calls = [];
$cert->outcome = 'unchanged';
$cert->runCertTask('due', 0);
$cert->runCertTask('force', 7);
check('normal and forced renewals unchanged', $cert->calls === [['renew', 0, false], ['renew', 7, true]]);
done();
