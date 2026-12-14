<?php
require __DIR__ . '/lib.php';
require __DIR__ . '/../app/storage.php';
require __DIR__ . '/../app/bot.php';

function checkFile(string $json, string $pass = ''): bool
{
    $p = proc_open([PHP_BINARY, __DIR__ . '/../app/restore.php', '--check'], [
        ['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']
    ], $pipes);
    fwrite($pipes[0], "$pass\n$json");
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return proc_close($p) === 0 && $err === '' && str_contains($out, 'Valid backup');
}

$plain = json_encode(['pac' => ['language' => 'ru']]);
check('plain backup', checkFile($plain));
check('incomplete OC', !checkFile('{"oc":"config"}'));
check('malformed backup', !checkFile('{'));
check('unknown backup', !checkFile('{"other":1}'));
$pass = bin2hex(random_bytes(24));
$salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
$seed = sodium_crypto_pwhash(SODIUM_CRYPTO_BOX_SEEDBYTES, $pass, $salt, 1, 8388608, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
$pk = sodium_crypto_box_publickey(sodium_crypto_box_seed_keypair($seed));
$encrypted = json_encode([
    'vpnbot_backup' => 2, 'kdf' => 'argon2id', 'salt' => base64_encode($salt), 'ops' => 1,
    'mem' => 8388608, 'pk' => base64_encode($pk), 'data' => base64_encode(sodium_crypto_box_seal($plain, $pk)),
]);
check('encrypted backup', checkFile($encrypted, $pass));
check('wrong password', !checkFile($encrypted, $pass . 'x'));
done();
