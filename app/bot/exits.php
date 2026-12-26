<?php

trait BotExits
{
    protected function validExitName(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,11}$/D', $name);
    }

    private function isExitNodeTag(string $tag): bool
    {
        return str_starts_with($tag, 'node-') && $this->validExitName(substr($tag, 5));
    }

    // One source of truth on the main server: the root-only Xray config.
    // The bot only uses aliases in callbacks, route preferences and backups.
    public function exitNodes(array $xr): array
    {
        $nodes = [];
        foreach ($xr['outbounds'] ?? [] as $out) {
            if ($this->isExitNodeTag($out['tag'] ?? '')
                && in_array($out['protocol'] ?? '', ['vless', 'wireguard'], true) && !empty($out['settings'])) {
                $nodes[$out['tag']] = $out;
            }
        }
        return $nodes;
    }

    public function withoutExitNodes(array $xr): array
    {
        $xr['outbounds'] = array_values(array_filter($xr['outbounds'] ?? [],
            fn($out) => !str_starts_with($out['tag'] ?? '', 'node-')));
        foreach ($xr['routing']['rules'] ?? [] as $i => $rule) {
            if (str_starts_with($rule['outboundTag'] ?? '', 'node-')) {
                $xr['routing']['rules'][$i]['outboundTag'] = 'block';
            }
        }
        return $xr;
    }

    // Before the unified menu, "rules" meant WARP for the old list and
    // direct for everything else. An explicit assignment always wins.
    private function migrateExitRules(array $xr, array $pac): array
    {
        $mode = $xr['exitDefault'] ?? match ($pac['warp_mode'] ?? 'rules') {
            'rules' => 'rules', 'all' => 'warp', 'direct' => 'direct', default => 'block',
        };
        $xr['exitDefault'] = $mode === 'rules' ? 'direct' : $mode;
        $import = [];
        foreach ($pac['warplist'] ?? [] as $raw => $enabled) {
            $dest = $this->exitDestination((string) $raw);
            if ($dest === '' || isset($xr['exitRules'][$dest])) {
                continue;
            }
            // Multiple spellings of a network can represent one destination.
            $import[$dest] = !empty($import[$dest]) || ($mode === 'rules' && $enabled);
        }
        foreach ($import as $dest => $enabled) {
            $xr['exitRules'][$dest] = 'warp';
            if (!$enabled) {
                $xr['exitRulesOff'][$dest] = true;
            }
        }
        return $xr;
    }

    private function activeExitRules(array $xr): array
    {
        return array_diff_key($xr['exitRules'] ?? [], $xr['exitRulesOff'] ?? []);
    }

    public function userExit(array $client): string
    {
        return $client['serverExit'] ?? (!empty($client['warpExit']) ? 'warp' : 'inherit');
    }

    public function exitDestination(string $input): string
    {
        $input = strtolower(trim($input));
        if ($this->validIpOrCidr($input)) {
            [$address, $prefix] = array_pad(explode('/', $input, 2), 2, null);
            $packed = inet_pton($address);
            $bits = strlen($packed) * 8;
            $prefix = $prefix === null ? $bits : (int) $prefix;
            for ($i = $prefix; $i < $bits; $i++) {
                $j = intdiv($i, 8);
                $packed[$j] = chr(ord($packed[$j]) & ~(128 >> ($i % 8)));
            }
            return inet_ntop($packed) . ($prefix === $bits ? '' : "/$prefix");
        }
        if (!str_contains($input, '.') || preg_match('/^[0-9.]+$/', $input)) {
            return '';
        }
        $host = rtrim($input, '.');
        if (function_exists('idn_to_ascii')) {
            $host = idn_to_ascii($host);
        }
        return $host && $this->validHost($host) ? $host : '';
    }

    // Xray 26.12.22 removed vnext. Older bot versions stored exactly
    // one server with one user. Never silently discard extra peers.
    private function normalizeExitNode(array $node): array
    {
        if ($node['protocol'] !== 'vless' || !isset($node['settings']['vnext'])) {
            return $node;
        }
        $servers = $node['settings']['vnext'];
        $users = $servers[0]['users'] ?? [];
        if (!is_array($servers) || count($servers) !== 1 || !is_array($users)
            || count($users) !== 1 || !is_array($users[0] ?? null)) {
            throw new InvalidArgumentException('Unsupported VLESS node layout');
        }
        unset($node['settings']['vnext'], $servers[0]['users']);
        $node['settings'] += $servers[0] + $users[0];
        return $node;
    }

    // Xray uses the first match. Never omit an assigned route or point it
    // at freedom when its profile is absent (e.g. after a remote restore).
    private function serverRouting(array $xr, array $pac, array $private): array
    {
        $xr = $this->migrateExitRules($xr, $pac);
        $nodes = array_map([$this, 'normalizeExitNode'], $this->exitNodes($xr));
        $default = $xr['exitDefault'];
        $target = static fn($tag) => isset($nodes[$tag]) || in_array($tag, ['direct', 'warp'], true) ? $tag : 'block';
        $xr['outbounds'] = [
            ['protocol' => 'freedom', 'tag' => 'direct'],
            ['protocol' => 'blackhole', 'tag' => 'block'],
            ['protocol' => 'socks', 'tag' => 'warp', 'settings' => ['address' => '10.10.0.13', 'port' => 1080]],
            ...array_values($nodes),
        ];
        $rules = [
            ['type' => 'field', 'inboundTag' => ['api'], 'outboundTag' => 'api'],
            $private,
        ];
        if (isset($xr['blockedTrackers'])) {
            $rules = array_merge($rules, $this->torrentRules($xr));
        }
        $blocked = array_map('strval', array_keys(array_filter($pac['blocklist'] ?? [])));
        $ips = array_values(array_filter($blocked, [$this, 'validIpOrCidr']));
        // Bare strings in Xray match substrings. Match the same suffixes as the clients.
        $blockedDomains = array_map(fn($host) => "domain:$host", array_values(array_diff($blocked, $ips)));
        foreach (['domain' => $blockedDomains, 'ip' => $ips] as $field => $list) {
            if ($list) {
                $rules[] = ['type' => 'field', 'outboundTag' => 'block', $field => $list];
            }
        }

        // Suffixes with equal depth cannot shadow one another. Likewise for
        // equal-length prefixes. Batch them by exit to keep validation fast.
        $domains = $networks = [];
        foreach ($this->activeExitRules($xr) as $value => $tag) {
            if ($this->validIpOrCidr($value)) {
                $bits = (int) (explode('/', $value)[1] ?? (str_contains($value, ':') ? 128 : 32));
                $networks[$bits][$target($tag)][] = $value;
            } elseif ($this->validHost($value)) {
                $domains[substr_count($value, '.')][$target($tag)][] = "domain:$value";
            } else {
                throw new InvalidArgumentException('Invalid route destination');
            }
        }
        foreach (['domain' => $domains, 'ip' => $networks] as $field => $groups) {
            krsort($groups, SORT_NUMERIC);
            foreach ($groups as $exits) {
                foreach ($exits as $tag => $list) {
                    $rules[] = ['type' => 'field', $field => $list, 'outboundTag' => $tag];
                }
            }
        }
        // A server card applies to all VLESS traffic reaching this server,
        // including Happ. Explicit destinations have already taken priority.
        $sets = $this->candidateRules ?? $this->serverRuleSets($pac['rulessetlist'] ?? [],
            $pac['ruleSnapshots'] ?? $this->ruleCache());
        foreach ($sets as $entry) {
            $entry['outboundTag'] = $target($entry['outboundTag']);
            $rules[] = $entry;
        }
        // Address rules override the application selected by the client.
        $appTargets = $this->candidateAppTargets ?? $this->appTargets($pac['rulessetlist'] ?? []);
        foreach ($this->bindAppProfiles($xr, $appTargets) as $tag => $names) {
            $rules[] = ['type' => 'field', 'ruleTag' => "app-$tag", 'user' => $names,
                'outboundTag' => $target($tag === 'server-direct' ? 'direct' : $tag)];
        }
        $users = [];
        foreach ($xr['inbounds'][0]['settings']['clients'] as $client) {
            $tag = $this->userExit($client);
            if ($tag === 'inherit' || !empty($client['off'])) {
                continue;
            }
            if ((string) ($client['email'] ?? '') === '') {
                throw new InvalidArgumentException('A personal exit needs an Xray user name');
            }
            $users[$target($tag)][] = (string) $client['email'];
        }
        foreach ($users as $tag => $names) {
            $rules[] = ['type' => 'field', 'ruleTag' => "user-$tag", 'user' => $names, 'outboundTag' => $tag];
        }
        $rules[] = ['type' => 'field', 'network' => 'tcp,udp', 'outboundTag' => $target($default)];
        // Xray skips IP rules on lookup failure. Require an IP on every
        // permitted exit, including direct, so an unchecked name cannot
        // bypass private ranges, blocklists or a more specific subnet.
        foreach ($rules as $index => $rule) {
            if (!in_array($rule['outboundTag'], ['api', 'block'], true) && !isset($rule['ip'])) {
                $rules[$index]['ip'] = ['0.0.0.0/0', '::/0'];
            }
        }
        $rules[] = ['type' => 'field', 'ruleTag' => 'dns-unresolved', 'network' => 'tcp,udp', 'outboundTag' => 'block'];
        $xr['routing']['domainStrategy'] = 'IPOnDemand';
        $xr['routing']['rules'] = $rules;
        return $xr;
    }

    public function exitInUse(array $xr, string $tag): bool
    {
        foreach ($this->getPacConf()['rulessetlist'] ?? [] as $card) {
            if (is_array($card) && ($card['target'] ?? '') === $tag) {
                return true;
            }
        }
        return ($xr['exitDefault'] ?? '') === $tag || in_array($tag, $xr['exitRules'] ?? [], true)
            || in_array($tag, array_column($xr['inbounds'][0]['settings']['clients'], 'serverExit'), true);
    }
}
