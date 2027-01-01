<?php

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/timezone.php';
require __DIR__ . '/storage.php';
require __DIR__ . '/bot.php';
require __DIR__ . '/exit_manager.php';

if (($argv[1] ?? '') === '--serve') {
    require __DIR__ . '/webauth.php';
    require __DIR__ . '/exit_socket.php';
    exit_serve();
    exit;
}

try {
    $cmd = $argv[1] ?? '';
    $input = in_array($cmd, ['exit-add', 'exit-replace', 'exit-flag'], true) ? stream_get_contents(STDIN, 32769) : '';
    $result = (new ExitManager('', []))->executeExit(str_starts_with($cmd, 'exit-') ? substr($cmd, 5) : '', $argv[2] ?? '', $input);
    if (isset($result['error'])) {
        $message = match ($result['error']) {
            'invalid' => 'Invalid name, country flag, VLESS link or single-peer WireGuard configuration.',
            'duplicate', 'missing' => 'Check the alias with make exit-list. Use exit-replace for an existing node.',
            'used' => 'Node in use. Reassign all routes and users before removal.',
            default => 'Failed to apply exit configuration. Check Xray on this server.',
        };
        fwrite(STDERR, "$message\n");
        exit(1);
    }
    if ($cmd === 'exit-list') {
        foreach ($result['nodes'] as $item) {
            echo $item['name'], ' ', $item['protocol'], isset($item['label']) ? ' ' . $item['label'] : '', PHP_EOL;
        }
    } elseif ($cmd === 'exit-flag') {
        echo $input === '' ? "Flag removed.\n" : "Flag saved.\n";
    } else {
        echo "Saved. Xray ", $result['xray'], PHP_EOL;
    }
} catch (Throwable $e) {
    fwrite(STDERR, "Failed to apply exit configuration. Check Xray on this server.\n");
    exit(1);
}
