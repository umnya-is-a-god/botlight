<?php

// Only the client knows which application opened a connection. A forced
// exit gets an extra credential to the same VLESS server, never the node's
// own credentials. Treat that credential as usable by its owner in any app.
trait BotAppRoutes
{
    private ?array $candidateAppTargets = null;

    private function validAppName(string $field, string $name): bool
    {
        if (strlen($name) > 255) {
            return false;
        }
        // Mihomo uses comma-delimited rules. Accept literal names only.
        return $field === 'package'
            ? (bool) preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*)*$/D', $name)
            : $name === trim($name) && (bool) preg_match('/^[\pL\pN._+-][\pL\pN ._+@()-]*$/uD', $name);
    }

    private function checkAppLists(array $card): void
    {
        foreach (['process', 'package'] as $field) {
            if (!array_key_exists($field, $card)) {
                continue;
            }
            if (!is_array($card[$field])) {
                throw new InvalidArgumentException('Invalid application list');
            }
            foreach ($card[$field] as $name => $enabled) {
                if (!is_bool($enabled) || !$this->validAppName($field, (string) $name)) {
                    throw new InvalidArgumentException('Invalid application');
                }
            }
        }
    }

    private function appTargets(array $list): array
    {
        $targets = [];
        foreach ($list as $card) {
            if (is_array($card) && !empty($card['enabled']) && $this->serverTarget($card['target'])
                && (array_filter($card['process'] ?? []) || array_filter($card['package'] ?? []))) {
                $targets[$card['target']] = true;
            }
        }
        ksort($targets);
        return array_keys($targets);
    }

    // ':' is not a valid character in a user name or an exit tag.
    private function appEmail(string $target, string $email): string
    {
        return "app:$target:$email";
    }

    private function appOwner(string $email): string
    {
        return preg_replace('/^app:[A-Za-z0-9_-]+:/', '', $email);
    }

    // One random id per (user, exit), shared by all matching cards and
    // both subscription formats. Retire it when the last use disappears.
    private function bindAppProfiles(array &$xr, array $targets): array
    {
        $groups = $reserved = [];
        $clients = &$xr['inbounds'][0]['settings']['clients'];
        foreach ($clients as $client) {
            if (!empty($client['appProfile']) || str_starts_with($client['email'] ?? '', 'app:')) {
                throw new InvalidArgumentException('Reserved application identity');
            }
            if ($targets) {
                $reserved[strtolower($client['id'] ?? '')] = true;
                $reserved[strtolower($client['off'] ?? '')] = true;
            }
        }
        foreach ($clients as &$client) {
            $ids = [];
            foreach ($targets as $tag) {
                $id = $client['appIds'][$tag] ?? $this->uuid();
                if (!is_string($id) || isset($reserved[$id]) || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $id)) {
                    throw new InvalidArgumentException('Invalid application UUID');
                }
                $reserved[$id] = true;
                $ids[$tag] = $id;
                if (empty($client['off'])) {
                    $groups[$tag][] = $this->appEmail($tag, $client['email']);
                }
            }
            if ($ids) {
                $client['appIds'] = $ids;
            } else {
                unset($client['appIds']);
            }
        }
        return $groups;
    }

    // Expand only for the on-disk Xray file and its validation. Menus,
    // backups, AdGuard and subscription authentication see primary users.
    private function runtimeXray(array $xr): array
    {
        $profiles = [];
        foreach ($xr['inbounds'][0]['settings']['clients'] as $client) {
            if (!empty($client['off'])) {
                continue;
            }
            foreach ($client['appIds'] ?? [] as $target => $id) {
                $profiles[] = ['id' => $id, 'email' => $this->appEmail($target, $client['email']),
                    'appProfile' => true] + array_intersect_key($client, ['flow' => true, 'level' => true]);
            }
        }
        if ($profiles) {
            array_push($xr['inbounds'][0]['settings']['clients'], ...$profiles);
        }
        return $xr;
    }

    private function appCredentials(array $xr): array
    {
        $ids = [];
        foreach ($xr['inbounds'][0]['settings']['clients'] ?? [] as $client) {
            if (empty($client['off']) && !empty($client['appIds'])) {
                $ids[$client['email']] = $client['appIds'];
            }
        }
        return $ids;
    }

    private function plainClashPac(array $rule, bool $hasExits): bool
    {
        return ($rule['name'] ?? '') === 'pac' && (!$hasExits || isset($rule['exitSource']))
            && ($rule['type'] ?? '') === 'RULE-SET' && ($rule['action'] ?? '') === 'PROXY';
    }

    // Append only after the client-specific address rules have been built.
    // Separate process/package entries are alternatives, never an AND.
    private function addAppRoutes(array $c, array $pac, array $client, bool $sing, int $index, bool $hasExits): array
    {
        $section = $sing ? 'outbounds' : 'proxies';
        $name = $sing ? 'tag' : 'name';
        $used = array_merge(array_column($c[$section], $name), array_column($c['proxy-groups'] ?? [], 'name'));
        $labels = $rules = [];
        foreach ($this->orderedRuleSets($pac['rulessetlist'] ?? []) as $card) {
            if (!is_array($card) || empty($card['enabled'])) {
                continue;
            }
            foreach (['process', 'package'] as $field) {
                $names = array_keys(array_filter($card[$field] ?? []));
                if (!$names) {
                    continue;
                }
                $tag = $card['target'];
                if ($this->serverTarget($tag) && !isset($labels[$tag])) {
                    $uuid = $client['appIds'][$tag] ?? null;
                    if (!$uuid || ($c[$section][$index]['type'] ?? '') !== 'vless') {
                        throw new RuntimeException('Application profile unavailable');
                    }
                    $base = 'app-' . ($tag === 'warp' ? 'WARP' : $tag);
                    $label = $base;
                    for ($n = 2; in_array($label, $used, true); $n++) {
                        $label = "$base.$n";
                    }
                    $labels[$tag] = $used[] = $label;
                    $c[$section][] = [$name => $label, 'uuid' => $uuid] + $c[$section][$index];
                }
                if ($sing) {
                    $route = $tag === 'block' ? ['action' => 'reject'] : [
                        'action' => 'route',
                        'outbound' => $labels[$tag] ?? ($tag === 'proxy' ? $c[$section][$index][$name] : 'direct'),
                    ];
                    $rules[] = [$field . '_name' => array_map('strval', $names)] + $route;
                } else {
                    $action = $labels[$tag] ?? ($tag === 'block' ? 'REJECT' : strtoupper($tag));
                    foreach ($names as $item) {
                        $rules[] = ['PROCESS-NAME', $item, $action];
                    }
                }
            }
        }
        if (!$rules) {
            return $c;
        }
        // Explicit destinations and remote lists win over applications.
        // Defer only ordinary PAC. A custom template may still have explicit
        // destinations mixed into PAC if its provider could not be split.
        $before = $after = [];
        foreach (($sing ? $c['route']['rules'] ?? [] : $c['rules'] ?? []) as $i => $rule) {
            $provider = $rule['createruleset'][0] ?? [];
            if ($sing && ($provider['name'] ?? '') === 'pac' && (!$hasExits || isset($provider['exitSource']))
                && count($rule['createruleset']) === 1 && ($rule['outbound'] ?? null) === $c[$section][$index][$name]) {
                // addRuleSet merges SRS and PAC into one rule. Keep SRS
                // in the original slot, and only move the PAC provider.
                if (!empty($rule['rule_set'])) {
                    $remote = $rule;
                    unset($remote['createruleset']);
                    $before[] = $remote;
                    unset($rule['rule_set']);
                }
                $after[] = $rule;
                continue;
            }
            if (!$sing && $this->plainClashPac($rule, $hasExits)) {
                $after[] = $rule;
                continue;
            }
            if (!$sing && in_array(strtoupper($rule['type'] ?? $rule[0] ?? ''), ['MATCH', 'FINAL'], true)) {
                array_push($after, ...array_slice($c['rules'], $i));
                break;
            }
            $before[] = $rule;
        }
        if ($sing) {
            $c['route']['rules'] = array_merge($before, $rules, $after);
        } else {
            $c['rules'] = array_merge($before, $rules, $after);
        }
        return $c;
    }
}
