<?php

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/timezone.php';
require __DIR__ . '/storage.php';
require __DIR__ . '/bot.php';

// CLI errors stay local. Neither connection details nor Xray diagnostics
// should be forwarded to the bot or printed to the terminal.
final class ExitCli extends Bot
{
    public function configRejected(string $what, string $error)
    {
        throw new RuntimeException('Rejected configuration');
    }
}

try {
    $cmd = $argv[1] ?? '';
    $name = $argv[2] ?? '';
    $bot = new ExitCli('', []);
    if ($cmd === 'exit-list') {
        foreach ($bot->exitNodes($bot->getXray()) as $tag => $node) {
            echo substr($tag, 5), ' ', $node['protocol'], PHP_EOL;
        }
        exit(0);
    }
    if (!in_array($cmd, ['exit-add', 'exit-replace', 'exit-remove'], true)
        || !preg_match('/^[a-z][a-z0-9_-]{0,11}$/D', $name)) {
        throw new InvalidArgumentException();
    }
    $tag = "node-$name";
    $node = $cmd === 'exit-remove' ? null : $bot->parseExit($name, stream_get_contents(STDIN, 32769));
    bot_lock(BOT_DATA . '/xray.stats', function () use ($bot, $cmd, $tag, $node) {
        $xr = $bot->getXray();
        $nodes = $bot->exitNodes($xr);
        if (($cmd === 'exit-add') === isset($nodes[$tag])) {
            throw new LogicException('Check the alias with make exit-list. Use exit-replace for an existing node.');
        }
        if ($node === null) {
            if ($bot->exitInUse($xr, $tag)) {
                throw new LogicException('Node in use. Reassign all routes and users before removal.');
            }
            unset($nodes[$tag]);
        } else {
            $nodes[$tag] = $node;
        }
        $xr['outbounds'] = array_values($nodes);
        if (!$bot->restartXray($xr)) {
            throw new RuntimeException();
        }
    });
    echo "OK\n";
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, "Invalid name, VLESS link or single-peer WireGuard configuration.\n");
    exit(1);
} catch (LogicException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, "Failed to apply exit configuration. Check Xray on this server.\n");
    exit(1);
}
