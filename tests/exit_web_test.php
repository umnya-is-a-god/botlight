<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
require __DIR__ . '/../app/webauth.php';
require __DIR__ . '/../app/exit_manager.php';

class TestExitManager extends ExitManager
{
    public array $xr = ['inbounds' => [['settings' => ['clients' => []]]], 'outbounds' => []];
    public array $state = ['lastCheck' => 42];
    public int $restarts = 0;
    public function getState(): array { return $this->state; }
    public function updateState(callable $fn): array { return $this->state = $fn($this->state); }
    public function config(): array { return ['admin' => [1, 2]]; }
    public function getXray() { return $this->xr; }
    public function getPacConf() { return []; }
    public function restartXray($c, $norestart = false, $rename = null)
    {
        $this->restarts++;
        $this->xr = $c;
        return true;
    }
}

$token = bin2hex(random_bytes(32));
$b = new TestExitManager($token, []);
$sign = function ($id, $age = 0) use ($token) {
    $q = ['auth_date' => time() - $age, 'user' => json_encode(['id' => $id])];
    $q['hash'] = hash_hmac('sha256', "auth_date={$q['auth_date']}\nuser={$q['user']}", hash_hmac('sha256', $token, 'WebAppData', true));
    return http_build_query($q);
};
foreach (['secondary' => $sign(2), 'expired' => $sign(1, 4000), 'invalid' => $sign(1) . 'x', 'missing' => null] as $case => $init) {
    check("deny $case", $b->webExit(['initData' => $init, 'action' => 'list']) === ['error' => 'denied']);
}
$owner = ['initData' => $sign(1)];
$list = $b->webExit($owner + ['action' => 'list']);
check('empty inventory', $list['nodes'] === [] && !empty($list['revision']));
$url = fn() => 'vless://' . $b->uuid() . '@edge.example.org:443?security=tls&type=ws';
$add = $owner + ['action' => 'add', 'name' => 'de', 'input' => $url(), 'revision' => $list['revision']];
$result = $b->webExit($add);
check('inventory exposes only name, protocol and usage', $result['nodes'] === [['name' => 'de', 'protocol' => 'vless', 'used' => false]]
    && array_keys($result) === ['nodes', 'revision', 'xray'] && $result['xray'] === 'unknown' && preg_match('/^[a-f0-9]{64}$/D', $result['revision']));
check('stale add', $b->webExit($add) === ['error' => 'stale']);
$add['revision'] = $result['revision'];
check('duplicate alias', $b->webExit($add) === ['error' => 'duplicate']);
$next = $b->webExit(['action' => 'replace', 'input' => $url()] + $add);
check('replace changes revision', $next['revision'] !== $result['revision']);
$remove = $owner + ['name' => 'de', 'action' => 'remove', 'revision' => $next['revision']];
$b->xr['exitDefault'] = 'node-de';
check('cannot remove active exit', $b->webExit($remove) === ['error' => 'used']);
unset($b->xr['exitDefault']);
check('remove idle exit', $b->webExit($remove)['nodes'] === []);
$mixed = ['name' => 'West_123-ABC', 'revision' => $list['revision']] + $add;
$added = $b->webExit($mixed);
check('mixed-case name survives import and listing', ($added['nodes'][0]['name'] ?? '') === $mixed['name']);
foreach (['1Invalid', 'Bad name', 'Bad/name', 'LongerThan012', 'Bad,name', '🇩🇪', '🇩🇪🇫🇷 West', '🚀 West', 'West🇦🇹'] as $name) {
    check("reject invalid name $name", $b->webExit(['name' => $name] + $mixed) === ['error' => 'invalid']);
}
$flagged = $b->webExit(['name' => '🇩🇪 Frankfurt', 'revision' => $added['revision']] + $add);
check('flag is display-only on add', $flagged['nodes'][1] === ['name' => 'Frankfurt', 'protocol' => 'vless', 'used' => false, 'flag' => '🇩🇪']
    && isset($b->exitNodes($b->xr)['node-Frankfurt']) && !str_contains(serialize($b->xr), '🇩🇪'));
check('country does not disambiguate a duplicate', $b->webExit(['name' => '🇫🇷Frankfurt', 'revision' => $flagged['revision']] + $add) === ['error' => 'duplicate']);
$b->xr['exitDefault'] = 'node-Frankfurt';
$b->xr['exitRules'] = ['example.org' => 'node-Frankfurt'];
$before = $b->xr;
$starts = $b->restarts;
$change = $owner + ['action' => 'flag', 'name' => 'Frankfurt', 'revision' => $flagged['revision']];
check('only owner can set flags', $b->webExit(['initData' => $sign(2), 'input' => '🇦🇹'] + $change) === ['error' => 'denied']);
check('missing field never clears a flag', $b->webExit($change) === ['error' => 'invalid']);
foreach (['🇩', '🇩🇪🇦🇹', 'DE', '🇩🇪 ', '⭐'] as $symbol) {
    check('reject invalid flag ' . $symbol, $b->webExit(['input' => $symbol] + $change) === ['error' => 'invalid']);
}
$changed = $b->webExit(['input' => '🇳🇱'] + $change);
check('in-use flag changes without restart or keys', $changed['nodes'][1]['flag'] === '🇳🇱' && $changed['nodes'][1]['used']
    && $b->xr === $before && $b->restarts === $starts && !isset($changed['xray']));
check('stale flag change rejected', $b->webExit(['input' => ''] + $change) === ['error' => 'stale']);
$blank = $b->webExit(['input' => '', 'revision' => $changed['revision']] + $change);
check('explicit clear on active node keeps all assignments', !isset($blank['nodes'][1]['flag']) && $b->xr === $before && $b->restarts === $starts);
$marked = $b->webExit(['name' => $mixed['name'], 'input' => '🇫🇷', 'revision' => $blank['revision']] + $change);
$replaced = $b->webExit(['action' => 'replace', 'input' => $url(), 'revision' => $marked['revision']] + $mixed);
check('replace keeps flag on existing 12 character name', ($replaced['nodes'][0]['flag'] ?? '') === '🇫🇷');
$removed = $b->webExit(['action' => 'remove', 'name' => $mixed['name'], 'revision' => $replaced['revision']] + $owner);
check('removed node leaves no flag and preserves other state', count($removed['nodes']) === 1 && empty($b->state['exitFlags']) && $b->state['lastCheck'] === 42);
done();
