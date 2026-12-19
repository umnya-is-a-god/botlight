<?php
// Run via stdin in the isolated Compose fixture from checks.yml only.
if (getenv('VER') !== 'ci' || getenv('TELEGRAM_API') !== '127.0.0.1') {
    exit(1);
}
require '/app/storage.php';
require '/app/bot.php';
require '/app/i18n.php';
if (bot_config()['key'] !== '12345:test' || is_file('/certs/cert_public')) {
    exit(1);
}

$bot = new class('12345:test', $i) extends Bot {
    public function request($method, $data, $json_header = 0) { return ['ok' => true]; }
};
$bot->input = ['chat' => 1, 'from' => 1, 'message_id' => 1, 'callback_id' => 1];
function expectStatus(bool $ok, string $step): void
{
    echo ($ok ? 'ok ' : 'FAIL ') . $step . "\n";
    if (!$ok) {
        exit(1);
    }
}
$menu = fn() => $bot->menu(return: true)[0];
$first = $menu();
expectStatus(str_contains($first, '🟡 Vless') && str_contains($first, '🟡 OpenConnect'), 'fresh installation waits for setup');
$empty = $bot->getXray();
$active = $empty;
$active['inbounds'][0]['settings']['clients'][] = ['email' => 'fixture', 'id' => $bot->uuid()];
expectStatus($bot->xrayApplyUsers($active) && $bot->xrayRunning() && str_contains($menu(), '🟢 Vless'), 'first user starts Xray');
expectStatus($bot->xrayApplyUsers($empty) && str_contains($menu(), '🟡 Vless'), 'last user removed returns Xray to idle');

$bot->chocpass('fixture-password');
$bot->chockey('fixture-secret');
expectStatus(str_contains($menu(), '🟡 OpenConnect') && is_file('/data/ocserv/ocserv.conf.pending'), 'OC waits for TLS');
$bot->installCert(bot_read('/certs/self_private'), bot_read('/certs/self_public'), 'self');
expectStatus($bot->secret('oc_camouflage') === 'fixture-secret' && str_contains($menu(), '🟢 OpenConnect')
    && $bot->sshRun('occtl show status', 'oc')['rc'] === 0, 'certificate starts OC and refreshes the menu');
