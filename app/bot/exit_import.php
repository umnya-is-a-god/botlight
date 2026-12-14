<?php

// The CLI and private Mini App worker share this importer. Build a restricted outbound from
// supported connection fields, never accept arbitrary Xray settings or hooks.
trait BotExitImport
{
    private function exitEndpoint(string $host, int $port): void
    {
        if ($port < 1 || $port > 65535 || $host === $this->ip
            || (filter_var($host, FILTER_VALIDATE_IP)
                ? !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                : (!str_contains($host, '.') || !$this->validHost($host) || preg_match('/^[0-9.]+$/', $host)))) {
            throw new InvalidArgumentException('Invalid remote endpoint');
        }
    }

    public function parseExit(string $name, #[SensitiveParameter] string $input): array
    {
        if (!preg_match('/^[a-z][a-z0-9_-]{0,11}$/D', $name) || strlen($input) > 32768) {
            throw new InvalidArgumentException('Invalid node name or input size');
        }
        $input = trim($input);
        $node = str_starts_with($input, 'vless://') ? $this->vlessExit($input) : $this->wireguardExit($input);
        return ['tag' => "node-$name"] + $node;
    }

    private function vlessExit(#[SensitiveParameter] string $link): array
    {
        $url = parse_url($link);
        $host = trim((string) ($url['host'] ?? ''), '[]');
        $port = (int) ($url['port'] ?? 443);
        $this->exitEndpoint($host, $port);
        $id = $url['user'] ?? '';
        if (!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id)
            || isset($url['pass']) || preg_match('/[\r\n]/', $link)) {
            throw new InvalidArgumentException('Invalid VLESS link');
        }
        parse_str($url['query'] ?? '', $q);
        foreach ($q as $value) {
            if (!is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new InvalidArgumentException('Invalid parameter');
            }
        }
        $network = $q['type'] ?? 'tcp';
        $security = $q['security'] ?? '';
        $flow = $q['flow'] ?? '';
        $sni = ($q['sni'] ?? '') ?: $host;
        if (!in_array($network, ['tcp', 'raw', 'ws', 'xhttp', 'grpc'], true)
            || !in_array($security, ['tls', 'reality'], true)
            || !in_array($flow, ['', 'xtls-rprx-vision'], true)
            || ($q['encryption'] ?? 'none') !== 'none'
            || (!$this->validHost($sni) && !filter_var($sni, FILTER_VALIDATE_IP))
            || (!empty($q['host']) && !$this->validHost($q['host']))) {
            throw new InvalidArgumentException('Unsupported VLESS settings');
        }
        $stream = ['network' => $network, 'security' => $security];
        $tls = ['serverName' => $sni, 'fingerprint' => ($q['fp'] ?? '') ?: 'chrome'];
        if ($security === 'reality') {
            if (!preg_match('/^[a-zA-Z0-9_-]{43}$/D', $q['pbk'] ?? '')
                || !preg_match('/^(?:[a-f0-9]{2}){0,8}$/iD', $q['sid'] ?? '')) {
                throw new InvalidArgumentException('Invalid REALITY parameters');
            }
            $tls += ['publicKey' => $q['pbk'], 'shortId' => $q['sid'] ?? '', 'spiderX' => $q['spx'] ?? ''];
        } elseif (!empty($q['alpn'])) {
            $tls['alpn'] = explode(',', $q['alpn']);
        }
        $stream[$security . 'Settings'] = $tls;
        if ($network === 'ws' || $network === 'xhttp') {
            $settings = ['path' => $q['path'] ?? '/', 'host' => ($q['host'] ?? '') ?: $sni];
            if ($network === 'xhttp') {
                $settings['mode'] = $q['mode'] ?? 'auto';
            }
            $stream[$network . 'Settings'] = $settings;
        } elseif ($network === 'grpc') {
            $stream['grpcSettings'] = ['serviceName' => $q['serviceName'] ?? ''];
        }
        return [
            'protocol' => 'vless',
            'settings' => ['vnext' => [[
                'address' => $host, 'port' => $port,
                'users' => [['id' => $id, 'encryption' => 'none', 'flow' => $flow]],
            ]]],
            'streamSettings' => $stream,
        ];
    }

    private function wireguardExit(#[SensitiveParameter] string $text): array
    {
        $parts = [];
        $section = '';
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\[(Interface|Peer)\]$/iD', $line, $m)) {
                $section = strtolower($m[1]);
                if (isset($parts[$section])) {
                    throw new InvalidArgumentException('Only one WireGuard peer is supported');
                }
                $parts[$section] = [];
                continue;
            }
            if (!$section || !preg_match('/^(\w+)\s*=\s*(.+)$/D', $line, $m)) {
                throw new InvalidArgumentException('Invalid WireGuard configuration');
            }
            $key = strtolower($m[1]);
            if (!in_array($key, ['privatekey','address','mtu','dns','listenport','publickey','presharedkey','endpoint','allowedips','persistentkeepalive'], true)
                || isset($parts[$section][$key])) {
                throw new InvalidArgumentException('Unsupported or duplicate WireGuard field');
            }
            $parts[$section][$key] = $m[2];
        }
        $local = $parts['interface'] ?? [];
        $remote = $parts['peer'] ?? [];
        foreach ([$local['privatekey'] ?? '', $remote['publickey'] ?? '', $remote['presharedkey'] ?? null] as $key) {
            if ($key !== null && (strlen((string) base64_decode($key, true)) !== 32 || strlen($key) !== 44)) {
                throw new InvalidArgumentException('Invalid WireGuard key');
            }
        }
        if (!preg_match('/^(\[[0-9a-f:]+\]|[^:]+):(\d{1,5})$/iD', $remote['endpoint'] ?? '', $m)) {
            throw new InvalidArgumentException('Invalid WireGuard endpoint');
        }
        $this->exitEndpoint(trim($m[1], '[]'), (int) $m[2]);
        $address = array_map('trim', explode(',', $local['address'] ?? ''));
        $allowed = array_map('trim', explode(',', $remote['allowedips'] ?? ''));
        foreach (array_merge($address, $allowed) as $cidr) {
            if (!$this->validIpOrCidr($cidr)) {
                throw new InvalidArgumentException('Invalid WireGuard address or AllowedIPs');
            }
        }
        $peer = ['endpoint' => $remote['endpoint'], 'publicKey' => $remote['publickey'], 'allowedIPs' => $allowed];
        if (isset($remote['presharedkey'])) {
            $peer['preSharedKey'] = $remote['presharedkey'];
        }
        $peer['keepAlive'] = (int) ($remote['persistentkeepalive'] ?? 0);
        return ['protocol' => 'wireguard', 'settings' => [
            'secretKey' => $local['privatekey'], 'address' => $address, 'peers' => [$peer],
            'noKernelTun' => true, 'mtu' => (int) ($local['mtu'] ?? 1420),
        ]];
    }
}
