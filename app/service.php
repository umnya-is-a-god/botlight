<?php

require __DIR__ . '/timezone.php';

require __DIR__ . '/bot.php';
require __DIR__ . '/storage.php';
$c = bot_config();
require __DIR__ . '/i18n.php';


$bot = new Bot($c['key'], $i);

// A targeted port change recreates only DNSTT. Restore its runtime
// configuration without running the other startup steps or sending a menu.
if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'dnstt') {
    if (!$bot->dnsttStart()) {
        exit(1);
    }
    if (!empty($bot->getPacConf()['dnsttDomain']) && $bot->secret('dnsttPassword')) {
        for ($i = 0; $i < 5; $i++) {
            if ($bot->ssh('pgrep dnstt-server', 'dnstt')) {
                exit(0);
            }
            sleep(1);
        }
        exit(1);
    }
    exit(0);
}

// each step on its own: one failing step must not stop the others
// (or the start message and the menu)
$steps = [
    'selfUpdate'     => fn() => $bot->selfUpdate(),
    'sslip'          => function () use ($bot) {
        $bot->dontshowcron = 1;
        $bot->sslip();
    },
    'adguardSync'    => fn() => $bot->adguardSync(),
    'cloakNginx'     => fn() => $bot->cloakNginx(),
    'syncDeny'       => fn() => $bot->syncDeny(),
    'dnsttStart'     => fn() => $bot->dnsttStart(),
    'upstream'       => function () use ($bot) {
        $c = $bot->getPacConf();
        $bot->setUpstreamDomain(($c['transport'] ?? '') != 'Reality' ? 't' : ($c['reality']['domain'] ?? ''));
        $bot->setUpstreamDomainOcserv($c['domain'] ?? '');
    },
    'xrayUpdateRules' => fn() => $bot->xrayUpdateRules(),
];
foreach ($steps as $name => $step) {
    try {
        $step();
    } catch (Throwable $e) {
        error_log("service.php $name: $e");
    }
}
