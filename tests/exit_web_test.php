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
foreach (['1Invalid', 'Bad name', 'Bad/name', 'LongerThan012', 'Bad,name', '🇩🇪', '🇩🇪🇫🇷 West', '🚀 West', 'West🇦', 'W🇩🇪est🇦🇹', '🇩🇪1W'] as $name) {
    check("reject invalid name $name", $b->webExit(['name' => $name] + $mixed) === ['error' => 'invalid']);
}
$flagged = $b->webExit(['name' => '🇩🇪 Frankfurt', 'revision' => $added['revision']] + $add);
check('flag is display-only on add', $flagged['nodes'][1] === ['name' => 'Frankfurt', 'protocol' => 'vless', 'used' => false, 'label' => '🇩🇪 Frankfurt']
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
check('in-use flag changes without restart or keys', $changed['nodes'][1]['label'] === '🇳🇱 Frankfurt' && $changed['nodes'][1]['used']
    && $b->xr === $before && $b->restarts === $starts && !isset($changed['xray']));
check('stale flag change rejected', $b->webExit(['input' => ''] + $change) === ['error' => 'stale']);
$blank = $b->webExit(['input' => '', 'revision' => $changed['revision']] + $change);
check('explicit clear on active node keeps all assignments', !isset($blank['nodes'][1]['label']) && $b->xr === $before && $b->restarts === $starts);
$b->state['exitFlags']['node-Frankfurt'] = '🇩🇪';
$current = $b->webExit($owner + ['action' => 'list']);
check('2.24 flag preserved on upgrade', $current['nodes'][1]['label'] === '🇩🇪 Frankfurt');
$edit = $owner + ['action' => 'edit', 'name' => 'Frankfurt 🇦🇹', 'revision' => $current['revision']];
check('missing edit input does not change the label', $b->webExit($edit) === ['error' => 'invalid']);
check('invalid replacement does not change the label', $b->webExit(['input' => 'invalid'] + $edit) === ['error' => 'invalid']);
foreach (['Frankfurt 🇦🇹', 'Frank🇩🇪furt', 'Frank 🇳🇱 furt', '🇩🇪Frankfurt', 'Frankfurt'] as $display) {
    $current = $b->webExit(['input' => '', 'name' => $display, 'revision' => $current['revision']] + $edit);
    check('edit inline without a restart or reassignment ' . $display, ($current['nodes'][1]['label'] ?? $current['nodes'][1]['name']) === $display
        && $current['nodes'][1]['name'] === 'Frankfurt' && $current['nodes'][1]['used'] && !isset($current['xray'])
        && $b->xr === $before && $b->restarts === $starts);
}
check('old edit rejected after removing the flag', $b->webExit(['input' => ''] + $edit) === ['error' => 'stale']);
check('removing the inline flag clears both formats', empty($b->state['exitFlags']) && empty($b->state['exitLabels']));
$marked = $b->webExit(['name' => $mixed['name'], 'input' => '🇫🇷', 'revision' => $blank['revision']] + $change);
$replaced = $b->webExit(['action' => 'replace', 'input' => $url(), 'revision' => $marked['revision']] + $mixed);
check('replace keeps flag on existing 12 character name', ($replaced['nodes'][0]['label'] ?? '') === '🇫🇷 West_123-ABC');
$starts = $b->restarts;
$both = $b->webExit(['action' => 'edit', 'name' => 'West 🇫🇷 _123-ABC', 'input' => $url(), 'revision' => $replaced['revision']] + $owner);
check('connection and flag can change in one save', $both['nodes'][0]['label'] === 'West 🇫🇷 _123-ABC'
    && $b->restarts === $starts + 1 && isset($b->exitNodes($b->xr)['node-West_123-ABC']));
$removed = $b->webExit(['action' => 'remove', 'name' => $mixed['name'], 'revision' => $both['revision']] + $owner);
check('removed node leaves no label and preserves other state', count($removed['nodes']) === 1 && empty($b->state['exitLabels']) && $b->state['lastCheck'] === 42);
foreach (['DE🇩🇪01', 'DE01🇩🇪', 'DE01 🇩🇪'] as $display) {
    $created = $b->webExit(['name' => $display, 'revision' => $removed['revision']] + $add);
    check('add preserves flag placement ' . $display, $created['nodes'][1]['label'] === $display
        && $created['nodes'][1]['name'] === 'DE01' && isset($b->exitNodes($b->xr)['node-DE01']));
    $removed = $b->webExit(['action' => 'remove', 'name' => 'DE01', 'revision' => $created['revision']] + $owner);
}
// The socket worker creates a new manager for every request. Only the receipt survives.
$receipt = null;
$operation = bin2hex(random_bytes(16));
$save = $owner + ['action' => 'edit', 'name' => 'Frankfurt', 'input' => $url(), 'revision' => $removed['revision'], 'operation' => $operation];
$read = $owner + ['action' => 'list', 'operation' => $operation];
$saved = $b->webExit($save, $receipt);
check('receipt contains no credentials or user data', $receipt === [
    'operation' => $operation, 'revision' => $saved['revision'], 'xray' => 'unknown',
]);
$reader = new TestExitManager($token, []);
$reader->xr = $b->xr;
$reader->state = $b->state;
$again = $reader->webExit($read, $receipt);
check('lost edit reply recovers with original startup status and no restart',
    ($again['confirmed'] ?? null) === $operation && ($again['xray'] ?? null) === $saved['xray']
    && $again['revision'] === $saved['revision'] && $again['nodes'] === $saved['nodes'] && $reader->restarts === 0);
check('plain list does not expose a receipt', !isset($reader->webExit($owner + ['action' => 'list'], $receipt)['confirmed']));
check('only owner can check an operation', $reader->webExit(['initData' => $sign(2)] + $read, $receipt) === ['error' => 'denied']);
check('unrelated request is not confirmed', !isset($reader->webExit(['operation' => bin2hex(random_bytes(16))] + $read, $receipt)['confirmed']));
check('invalid operation ID is rejected before applying', $reader->webExit(['operation' => 'bad', 'revision' => $saved['revision']] + $save, $receipt)
    === ['error' => 'invalid'] && $reader->restarts === 0);
$reader->webExit(['action' => 'replace', 'input' => $url(), 'revision' => $saved['revision']] + $save);
check('replacing credentials under the same name invalidates the previous receipt',
    !isset($reader->webExit($read, $receipt)['confirmed']));
$bad = ['operation' => bin2hex(random_bytes(16)), 'input' => 'invalid'] + $save;
check('rejected operation is never confirmed', $reader->webExit($bad, $receipt) === ['error' => 'invalid']
    && !isset($reader->webExit(['operation' => $bad['operation']] + $read, $receipt)['confirmed']));
done();
