<?php

// One bounded JSON line per connection. No listening TCP port, no files
// containing submitted links and no access from the public pool.
const EXIT_SOCKET = '/run/botlight-exits.sock';
const EXIT_MAX_REQUEST = 65536;

function exit_serve(): void
{
    umask(0077);
    @unlink(EXIT_SOCKET);
    $server = stream_socket_server('unix://' . EXIT_SOCKET);
    if (!$server || !chgrp(EXIT_SOCKET, 'botadmin') || !chmod(EXIT_SOCKET, 0660)) {
        throw new RuntimeException('Cannot initialize exit socket');
    }
    // This worker processes writes and follow-up reads serially, even across an Xray restart.
    $lastWrite = null;
    while ($client = @stream_socket_accept($server, -1)) {
        stream_set_timeout($client, 4);
        try {
            $line = fgets($client, EXIT_MAX_REQUEST + 2);
            if (!$line || !str_ends_with($line, "\n")) {
                throw new RuntimeException();
            }
            $request = json_decode($line, true, 6, JSON_THROW_ON_ERROR);
            $result = (new ExitManager(bot_config()['key'], []))->webExit($request, $lastWrite);
        } catch (Throwable $e) {
            $result = ['error' => 'failed'];
        }
        unset($request, $line);
        @fwrite($client, json_encode($result) . "\n");
        fclose($client);
    }
}

function exit_submit(#[SensitiveParameter] array $request): array
{
    $line = json_encode($request, JSON_UNESCAPED_SLASHES);
    if (!$line || strlen($line) > EXIT_MAX_REQUEST) {
        return ['error' => 'invalid'];
    }
    $client = @stream_socket_client('unix://' . EXIT_SOCKET, $errno, $err, 2);
    if (!$client) {
        return ['error' => 'offline'];
    }
    stream_set_timeout($client, 45);
    $response = @fwrite($client, $line . "\n") === strlen($line) + 1 ? @fgets($client, 1048576) : false;
    fclose($client);
    return json_decode((string) $response, true) ?: ['error' => 'offline'];
}
