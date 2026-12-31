<?php
require __DIR__ . '/lib.php';
define('BOT_DATA', sys_get_temp_dir() . '/asn-' . bin2hex(random_bytes(6)));
mkdir(BOT_DATA, 0700);
register_shutdown_function(function () {
    foreach (new FilesystemIterator(BOT_DATA) as $entry) {
        unlink($entry->getPathname());
    }
    rmdir(BOT_DATA);
});
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
require __DIR__ . '/../app/i18n.php';

class AsnBot extends Bot
{
    public array $calls = [];
    public bool $ok = true;
    public function config(): array { return ['admin' => [10, 11]]; }
    public function request($method, $data, $json_header = 0)
    {
        $this->calls[] = [$method, $data];
        return ['ok' => $this->ok, 'result' => ['message_id' => count($this->calls)]];
    }
    public function click(string $button, int $admin = 10): array
    {
        $this->input = ['chat' => 10, 'from' => $admin, 'callback' => $button,
            'callback_id' => 123, 'message_id' => 99, 'message' => ''];
        $this->action();
        $data = end($this->calls)[1];
        return [$data['text'] ?? '', array_column(array_merge(...(json_decode($data['reply_markup'] ?? '{}', true)['inline_keyboard'] ?? [])), 'text', 'callback_data')];
    }
    public function respond(string $answer, int $admin = 10): void
    {
        $this->input['from'] = $admin;
        $this->input['callback'] = '';
        $this->input['message'] = $answer;
        $this->input['reply'] = array_key_last($_SESSION['reply']);
        $this->action();
    }
}

$initial = ['language' => 'ru', 'deny' => ['192.0.2.1'], 'white' => ['192.0.2.2']];
bot_write_json(BOT_DATA . '/pac.json', $initial);
$b = new AsnBot('', $i);
$status = BOT_DATA . '/asn-status.json';
check('main admin can open ASN from IP ban', isset($b->click('/ipMenu')[1]['/asn']));
check('secondary admin has no control', !isset($b->click('/ipMenu', 11)[1]['/asn']));
[$text, $buttons] = $b->click('/asn');
check('fresh list has no presets or enable button', str_contains($text, 'Список пуст') && str_contains($text, '🔴')
    && array_keys($buttons) === ['/asn add', '/ipMenu', '/asn page 0']);
$b->click('/asn on');
$b->checkAsnReports();
check('stale enable on empty list does nothing', !is_file($status) && $b->getPacConf() === $initial);
$b->click('/asn add');
$b->respond('AS64512', 11);
check('recheck permissions on reply', $b->getPacConf() === $initial);
$b->click('/asn add');
foreach (['', 'AS0', 'AS4294967295', 'AS64512,not-valid', 'AS64512/24', implode(',', range(64512, 64544))] as $answer) {
    $b->respond($answer);
}
check('invalid/oversized batches are atomic', $b->getPacConf() === $initial);
$b->respond("AS64513,64512\nas64513");
check('deduplicated custom list is still off', $b->getPacConf()['asnBlock'] === ['asns' => [64512, 64513], 'enabled' => false] && !is_file($status));
$b->click('/asn on', 11);
check('forged secondary callback ignored', !$b->getPacConf()['asnBlock']['enabled']);
check('waiting for server after explicit enable', str_contains($b->click('/asn on')[0], '🟡') && is_file($status));
$ready = ['updated' => time(), 'active' => [64512, 64513], 'requested' => [64512, 64513]];
bot_write_json($status, $ready);
check('server confirms the requested ASNs', str_contains($b->click('/asn')[0], '🟢'));
bot_write_json($status, ['failed' => [64512]] + $ready);
check('failed refresh is visible', str_contains($b->click('/asn')[0], 'AS64512'));
[, $buttons] = $b->click('/asn');
check('statistics and deletion are separate', $buttons['/asn stats 64512 0'] === 'AS64512'
    && $buttons['/asn del 64512 0'] === 'удалить');
$cached = $b->click('/asn stats 64512 0')[0];
check('cached prefixes remain green with the refresh warning',
    str_contains($cached, '🟢') && str_contains($cached, 'ранее проверенные')
    && str_contains($b->click('/asn')[0], '🟢 AS64512  🟢 AS64513'));
bot_write_json($status, ['failed' => [64512, 64513], 'active' => [64512]] + $ready);
check('one cached ASN keeps the overall indicator green even if both refreshes failed',
    $b->click('/ipMenu')[1]['/asn'] === 'ASN Block 🟢'
    && str_contains($b->click('/asn')[0], '🟢 AS64512  🔴 AS64513'));
bot_write_json($status, ['failed' => [64512], 'empty' => [64512], 'active' => [64513]] + $ready);
$text = $b->click('/asn stats 64512 0')[0];
check('no announcements and no saved networks', str_contains($text, '🔴') && str_contains($text, 'RIPEstat')
    && str_contains($text, 'не блокируется') && str_contains($text, 'Нет данных'));
$overview = $b->click('/asn')[0];
check('one active ASN makes IP ban green and each ASN has its own light above the help',
    $b->click('/ipMenu')[1]['/asn'] === 'ASN Block 🟢'
    && str_starts_with($overview, "ASN Block 🟢\n\n<code>🔴 AS64512  🟢 AS64513</code>"));
bot_write_json($status, ['failed' => [64512, 64513], 'active' => []] + $ready);
check('no active networks', $b->click('/ipMenu')[1]['/asn'] === 'ASN Block 🔴'
    && str_contains($b->click('/asn')[0], '🔴 AS64512  🔴 AS64513'));
bot_write_json($status, ['failed' => [64512], 'empty' => [64512], 'active' => [64513]] + $ready);
$stats = BOT_DATA . '/asn-stats.json';
$row = ['packets' => 3, 'ports' => ['UDP/443' => 3], 'unique' => 2, 'partial' => false];
bot_write_json($stats, [
    'week' => ['start' => '2027-02-08 09:00', 'asns' => [64513 => $row]],
    'month' => ['start' => '2027-02-01 00:00', 'asns' => [64513 => ['packets' => 5, 'partial' => true] + $row]],
    'history' => [[64513 => 4], [64513 => 3]],
]);
[$text, $buttons] = $b->click('/asn stats 64513 0');
check('healthy card unaffected by a failed ASN, both periods and consecutive weeks', str_contains($text, '🟢')
    && str_contains($text, 'Уникальных IP · 2') && str_contains($text, 'UDP/443 · 3') && str_contains($text, 'пакетов · 5')
    && str_contains($text, '-25.0%') && str_contains($text, '⚠️') && isset($buttons['/asn page 0'], $buttons['/asn stats 64513 0']));
check('other admins cannot see statistics', !str_contains($b->click('/asn stats 64513 0', 11)[0], 'UDP/443'));
bot_write_json($status, ['updated' => time() - 150] + $ready);
check('stale status is not green', $b->click('/ipMenu')[1]['/asn'] === 'ASN Block 🟡'
    && !str_contains($b->click('/asn')[0], '🟢'));
$b->click('/asn del 64512 0');
$b->click('/asn del 64512 0');
check('remove by number, repeated tap safe', $b->getPacConf()['asnBlock'] === ['asns' => [64513], 'enabled' => true]);
$b->click('/asn off');
check('disable keeps the list', $b->getPacConf()['asnBlock'] === ['asns' => [64513], 'enabled' => false]);
$b->click('/asn on');
$b->click('/asn del 64513 0');
check('removing last turns off, IP ban unchanged', $b->getPacConf() === $initial);
unlink($status);
$b->language = 'en';
check('English empty state', str_contains($b->click('/asn')[0], 'list is empty'));
$b->click('/asn add');
$b->respond(implode(' ', range(64512, 64521)));
$disabled = $b->click('/ipMenu')[1]['/asn'];
[$overview, $second] = $b->click('/asn page 1');
check('overview includes all ASNs even on page two when disabled',
    str_contains($overview, '🔴 AS64512') && str_contains($overview, '🔴 AS64521')
    && $disabled === 'ASN Block 🔴');
check('list pagination', isset($second['/asn del 64521 1']) && !isset($second['/asn del 64512 0'])
    && in_array('2/2', array_column(array_merge(...json_decode(end($b->calls)[1]['reply_markup'], true)['inline_keyboard']), 'text'), true));
check('statistics return to the same page', isset($second['/asn stats 64521 1'], $b->click('/asn stats 64521 1')[1]['/asn page 1']));
$report = BOT_DATA . '/asn-report-w20270125.json';
bot_write_json($report, ['weekly' => true, 'period' => 'week', 'asns' => ['AS64512' => 3],
    'ports' => ['TCP/80' => 3], 'packets' => 3, 'previous' => 4, 'month' => 2, 'unique' => 1, 'partial' => false]);
$b->ok = false;
$b->checkAsnReports();
check('failed delivery retained', is_file($report));
$b->ok = true;
$b->checkAsnReports();
$sent = end($b->calls)[1];
check('main admin only, totals and change', !is_file($report) && $sent['chat_id'] === 10
    && str_contains($sent['text'], '-25.0%') && str_contains($sent['text'], 'TCP/80') && str_contains($sent['text'], 'AS64512'));
$count = count($b->calls);
$b->checkAsnReports();
check('no second send after success', $count === count($b->calls));
done();
