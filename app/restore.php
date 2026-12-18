<?php

if (PHP_SAPI !== 'cli' || !in_array($argv[1] ?? '', ['--check', '--apply'], true)) {
    exit(2);
}
require __DIR__ . '/timezone.php';
require __DIR__ . '/bot.php';
require __DIR__ . '/storage.php';
$i = [];
require __DIR__ . '/i18n.php';

// Never send the progress of a local import or configuration errors to Telegram.
final class RestoreBot extends Bot
{
    public function getPacConf()
    {
        // Checking a file is possible even if the current settings are damaged.
        return $this->key === '' ? [] : parent::getPacConf();
    }

    public function request($method, $data, $json_header = 0)
    {
        return [];
    }

    public function configRejected(string $what, string $error)
    {
        throw new RuntimeException('Configuration rejected');
    }

    public function update($chat, $message_id, $text, $button = false, $reply = false, $mode = 'HTML')
    {
        $lines = explode("\n", $text);
        echo end($lines), PHP_EOL;
    }
}

$applying = false;
try {
    $pass = rtrim((string) fgets(STDIN, 4097), "\r\n");
    $raw = stream_get_contents(STDIN, 20971521);
    if ($raw === false || strlen($raw) > 20971520) {
        throw new RuntimeException('Input error');
    }
    $json = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    $bot = new RestoreBot($argv[1] === '--apply' ? bot_config()['key'] : '', $i);
    if (!empty($json['vpnbot_backup'])) {
        $json = json_decode((string) $bot->decryptBackup($json, $pass), true, 512, JSON_THROW_ON_ERROR);
    }
    unset($pass, $raw);
    $problems = is_array($json) ? $bot->backupProblems($json) : ['invalid backup'];
    if ($problems) {
        fwrite(STDERR, implode("\n", $problems) . "\n");
        exit(1);
    }
    echo "Valid backup structure\n";
    if ($argv[1] === '--apply') {
        $applying = true;
        $bot->input = ['chat' => 0, 'message_id' => 0];
        $bot->applyBackup($json, true);
    }
} catch (Throwable $e) {
    $message = match ($e->getMessage()) {
        'restore rejected', 'restore reverted', 'restore incomplete' => $i[$e->getMessage()]['en'],
        default => $applying ? 'Restore stopped. Check server logs.' : 'Cannot read backup. Check file and password.',
    };
    fwrite(STDERR, "$message\n");
    exit(1);
}
