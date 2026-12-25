<?php

// The clean template has no WARP or VLESS outbound. Check the same format
// the bot writes after setup, using only disposable test credentials.
define('BOT_DATA', sys_get_temp_dir() . '/xray-smoke-' . bin2hex(random_bytes(8)));
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';
$bot = new class('', []) extends Bot {
    public function getPacConf() { return ['hashbot' => 'smoke']; }
};
$xr = bot_read_json(__DIR__ . '/../config/xray.json');
$xr['inbounds'][0]['settings']['clients'][] = [
    'email' => 'fixture', 'id' => $bot->uuid(), 'serverExit' => 'warp',
];
$xr['outbounds'][] = $bot->parseExit('DE', 'vless://' . $bot->uuid() . '@node.example.org:443?security=tls&type=ws');
$xr['exitRules'] = ['example.org' => 'node-DE'];
echo json_encode($bot->xrayNormalize($xr), JSON_THROW_ON_ERROR);
