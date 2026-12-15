<?php

// Long jobs in the background, started by the bot or the cron loop:
//   php task.php cert force|due CHAT   (Bot::certTask)
//   php task.php warp CHAT MESSAGE   (license or +/- on stdin)
//   php task.php logs KIND ARG CHAT MESSAGE   (Bot::logTask)
require __DIR__ . '/timezone.php';

require __DIR__ . '/storage.php';
$c = bot_config();
require __DIR__ . '/bot.php';
require __DIR__ . '/i18n.php';

$bot = new Bot($c['key'], $i);
switch ($argv[1] ?? '') {
    case 'warp':
        $chat = (int) ($argv[2] ?? 0);
        $message = (int) ($argv[3] ?? 0);
        $key = trim((string) fgets(STDIN, 67));
        if ($message <= 0 || $chat <= 0 || $key === '' || !in_array($chat, $bot->adminConfig()['admin'], true)) {
            exit(1);
        }
        $bot->input = ['chat' => $chat, 'from' => $chat, 'message_id' => $message, 'callback_id' => false];
        try {
            if (!bot_try_lock(BOT_DATA . '/warp-registration', function () use ($bot, $key) {
                // Wait for a running probe to finish, then pause automatic
                // repairs in wp until the new profile or rollback is ready.
                bot_lock('/etc/warp/warp-registration', fn() => $bot->registerWarp($key));
            })) {
                $bot->warp($bot->i18n('warp busy'));
            }
        } catch (Throwable $e) {
            // Neither the command nor the exception belongs in a chat.
            $bot->warp($bot->i18n('warp failed'));
        }
        break;

    case 'cert':
        $chat = (int) ($argv[3] ?? 0);
        // one certbot at a time, in either container (php or service)
        $ran = bot_try_lock(BOT_DATA . '/certbot', function () use ($bot, $argv, $chat) {
            try {
                $bot->renewCert(($argv[2] ?? '') === 'force', $chat);
            } catch (Throwable $e) {
                error_log("task cert: $e");
                $bot->send($chat ?: (int) ($bot->config()['admin'][0] ?? 0), 'certificate: ' . htmlspecialchars($e->getMessage()));
            }
        });
        if (!$ran && $chat) {
            $bot->send($chat, 'certificate: certbot is already running');
        }
        break;

    case 'logs':
        $chat = (int) ($argv[4] ?? 0);
        $bot->input = ['chat' => $chat, 'from' => $chat, 'message_id' => (int) ($argv[5] ?? 0), 'callback_id' => false];
        // one scan at a time: each reads the whole logs
        $ran = bot_try_lock(BOT_DATA . '/logscan', function () use ($bot, $argv, $chat) {
            try {
                $bot->logScan((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
            } catch (Throwable $e) {
                error_log("task logs: $e");
                $bot->send($chat, 'logs: ' . htmlspecialchars($e->getMessage()));
            }
        });
        if (!$ran && $chat) {
            $bot->send($chat, 'the logs are being read already: try again in a minute');
        }
        break;
}
