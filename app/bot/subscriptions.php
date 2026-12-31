<?php

// Subscriptions (sing-box, mihomo, Happ) and their templates: methods of class Bot (app/bot.php)
trait BotSubscription
{
    private const RULE_UPDATE_MINUTES = [1, 5, 30];

    private function ruleUpdateMinutes(array $pac): int
    {
        $minutes = $pac['ruleUpdateMinutes'] ?? null;
        return in_array($minutes, self::RULE_UPDATE_MINUTES, true) ? $minutes : 5;
    }

    public function templateAdd($type)
    {
        $this->prompt($this->i18n('send the template file:'), $this->i18n('send the template file:'), 'addTemplate', [$type]);
    }

    public function templateCopy($type)
    {
        $this->prompt($this->i18n('send the template name'), $this->i18n('send the template name'), 'copyTemplate', [$type]);
    }

    /**
     * Template names go into button data (base64, Telegram allows 64 bytes
     * per button): short, plain characters, and not the built-in "origin".
     */
    public function validTemplateName($name): bool
    {
        return is_string($name) && $name !== 'origin' && strlen($name) <= 24
            && (bool) preg_match('~^[\p{L}\p{N}][\p{L}\p{N} ._+-]*$~uD', $name);
    }

    public function addTemplate($n, $type)
    {
        if (!$this->validTemplateName($name = trim((string) $this->input['caption']))) {
            $this->send($this->input['chat'], $this->i18n('send the template file:') . "\n" . $this->i18n('template name rules'));
            return;
        }
        $f = $this->downloadInput(1048576);
        if ($f === null) {
            return;
        }
        $json = json_decode($f, true);
        if (!is_array($json)) {
            $this->send($this->input['chat'], 'wrong format');
            return;
        }
        $t = $this->getTemplates($type);
        $t[$name] = $json;
        $this->saveTemplates($type, $t);
        $this->templates($type);
    }

    /**
     * Named sing-box / mihomo templates (/data/templates/<type>.json). The
     * folder belongs to the web pools' group: the Mini App editor saves
     * into it without access to the other settings.
     */
    public function getTemplates(string $type): array
    {
        $f = BOT_DATA . "/templates/$type.json";
        return is_file($f) ? bot_read_json($f) : [];
    }

    public function saveTemplates(string $type, array $t)
    {
        bot_write_json(BOT_DATA . "/templates/$type.json", $t, 0660, BOT_GID_WEB);
    }

    // the built-in template: as edited in the Mini App, else config/<type>.json
    public function originTemplate(string $type): array
    {
        $f = BOT_DATA . "/templates/$type.origin.json";
        return bot_read_json(is_file($f) ? $f : "/config/$type.json");
    }

    public function saveTemplate($name, $type, $json)
    {
        if (!in_array($type, ['sing', 'clash'], true)) {
            return ['status' => false, 'message' => 'wrong template type'];
        }
        if ($name !== 'origin' && !$this->validTemplateName($name)) {
            return ['status' => false, 'message' => 'wrong template name'];
        }
        if (!is_array(json_decode($json, true))) {
            return [
                'status'  => false,
                'message' => 'wrong format',
            ];
        }
        switch ($name) {
            case 'origin':
                bot_write_json(BOT_DATA . "/templates/$type.origin.json", json_decode($json, true), 0660, BOT_GID_WEB);
                break;

            default:
                bot_lock(BOT_DATA . "/templates/$type.json", function () use ($type, $name, $json) {
                    $t = $this->getTemplates($type);
                    $t[$name] = json_decode($json, true);
                    $this->saveTemplates($type, $t);
                });
                break;
        }
        return [
            'status' => true,
        ];
    }

    public function delTemplate($type, $name)
    {
        $t = $this->getTemplates($type);
        unset($t[base64_decode((string) $name)]);
        $this->saveTemplates($type, $t);
        $this->templates($type);
    }

    public function copyTemplate($name, $type)
    {
        if (!$this->validTemplateName($name = trim((string) $name))) {
            $this->send($this->input['chat'], $this->i18n('template name rules'));
            return $this->templates($type);
        }
        $t = $this->getTemplates($type);
        $t[$name] = $this->originTemplate($type);
        $this->saveTemplates($type, $t);
        $this->templates($type);
    }

    public function downloadOrigin($type)
    {
        $f = new \CURLStringFile(json_encode($this->originTemplate($type), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'origin.json', 'application/json');
        $this->sendFile($this->input['chat'], $f);
    }

    public function downloadTemplate($type, $name)
    {
        $t = $this->getTemplates($type)[base64_decode((string) $name)] ?? null;
        if (!is_array($t)) {
            return $this->templates($type);
        }
        $f = new \CURLStringFile(json_encode($t, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), base64_decode($name) . '.json', 'application/json');
        $this->sendFile($this->input['chat'], $f);
    }

    public function defaultTemplate($type, $name)
    {
        $this->patchPacConf(["default{$type}template" => $name ?: null]);
        $this->templates($type);
    }

    public function templates($type, int $page = 0)
    {
        $pac    = $this->getPacConf();
        $pac["{$type}templates"] = $this->getTemplates($type);
        $domain = $this->getDomain();
        $hash   = $this->getHashBot();
        $text[] = $this->i18n('Menu') . ' -> ' . $this->i18n('xray') . ' -> ' . $this->i18n("$type templates");
        $text[] = <<<TEXT
            <code>~outbound~</code>
            <code>~pac~</code>
            <code>~block~</code>
            <code>~dns~</code>
            <code>~dnspath~</code>
            <code>~uid~</code>
            <code>~domain~</code>
            <code>~directdomain~</code>
            <code>~cdndomain~</code>
            <code>~short_id~</code>
            <code>~email~</code>
            <code>~public_key~</code>
            <code>~server_name~</code>
            <code>~ip~</code>
            TEXT;
        [$templates, $nav] = $this->menuPage($pac["{$type}templates"], $page, 22, "/templates $type");

        $data[] = [
            [
                'text'          => $this->i18n('add'),
                'callback_data' => "/templateAdd $type",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('origin'),
                'web_app' => ['url' => "https://$domain/webapp{$this->getAdminHash()}/editor?ty=$type"],
            ],
            [
                'text'          => $this->i18n('download'),
                'callback_data' => "/downloadOrigin $type",
            ],
            [
                'text'          => $this->i18n('copy'),
                'callback_data' => "/templateCopy $type",
            ],
            [
                'text'          => $this->i18n(!empty($pac["default{$type}template"]) && !empty($pac["{$type}templates"][base64_decode($pac["default{$type}template"])]) ? 'off' : 'on'),
                'callback_data' => "/defaultTemplate $type",
            ],
        ];
        foreach ($templates ?: [] as $k => $v) {
            $data[] = [
                [
                    'text'          => $k,
                    'web_app' => ['url' => "https://$domain/webapp{$this->getAdminHash()}/editor?ty=$type&te=" . urlencode($k)],
                ],
                [
                    'text'          => $this->i18n('download'),
                    'callback_data' => "/downloadTemplate $type " . base64_encode($k),
                ],
                [
                    'text'          => $this->i18n('delete'),
                    'callback_data' => "/delTemplate $type " . base64_encode($k),
                ],
                [
                    'text'          => $this->i18n(($pac["default{$type}template"] ?? null) == base64_encode($k) ? 'on' : 'off'),
                    'callback_data' => "/defaultTemplate $type " . base64_encode($k),
                ],
            ];
        }
        if ($nav) {
            $data[] = $nav;
        }

        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/xray",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    /**
     * The user's template: $tid 'd' the default, 'o' the built-in one, or
     * the id of a named template (templateId). Stored as before: base64 of
     * the name.
     */
    public function choiceTemplate($type, $i, $tid)
    {
        return $this->withXrayLock(fn() => $this->applyTemplateChoice($type, $i, $tid));
    }

    private function applyTemplateChoice($type, $i, $tid)
    {
        $c = $this->getXray();
        if (!isset($c['inbounds'][0]['settings']['clients'][$i])) {
            return $this->xray();
        }
        $name = $tid === 'o' ? 'origin' : null;
        foreach (array_keys($this->getTemplates($type)) as $k) {
            if ($tid === $this->templateId((string) $k)) {
                $name = (string) $k;
            }
        }
        if ($name !== null) {
            $c['inbounds'][0]['settings']['clients'][$i]["{$type}template"] = base64_encode($name);
        } elseif ($tid === 'd') {
            unset($c['inbounds'][0]['settings']['clients'][$i]["{$type}template"]);
        } else {
            // the template was deleted meanwhile
            return $this->templateUser($type, $i);
        }
        // A JSON round trip through arrays loses empty objects such as stats.
        // Use the normal validation and atomic publish path without disconnecting clients.
        if (!$this->restartXray($c, true)) {
            return;
        }
        $this->userXr($i);
    }

    // short id of a template name for button data (64 bytes at most)
    public function templateId(string $name): string
    {
        return substr(hash('sha256', $name), 0, 10);
    }

    public function templateUser($type, $i, int $page = 0)
    {
        $c         = $this->getXray();
        $pac       = $this->getPacConf();
        $pac["{$type}templates"] = $this->getTemplates($type);
        $text[]    = $this->i18n('Menu') . ' -> ' . $this->i18n('xray') . " -> {$c['inbounds'][0]['settings']['clients'][$i]['email']}\n";
        $uid       = $this->xrUid($c['inbounds'][0]['settings']['clients'][$i] ?? []);
        [$templates, $nav] = $this->menuPage($pac["{$type}templates"], $page, 94, "/templateUser $type $uid");
        $t         = $type == 'sing' ? 's' : 'c';
        $data[]    = [
            [
                'text'          => $this->i18n('default'),
                'callback_data' => "/chT $t $uid d",
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('origin'),
                'callback_data' => "/chT $t $uid o",
            ],
        ];
        foreach ($templates ?: [] as $k => $v) {
            $data[] = [
                [
                    'text'          => $k,
                    'callback_data' => "/chT $t $uid " . $this->templateId((string) $k),
                ],
            ];
        }
        if ($nav) {
            $data[] = $nav;
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/userXr $uid",
            ],
        ];
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            implode("\n", $text ?: ['...']),
            $data ?: false,
        );
    }

    public function getDomain($cdn = false)
    {
        $c = $this->getPacConf();
        if ($cdn && !empty($c['linkdomain'])) {
            return $c['linkdomain'];
        }
        return ($c['domain'] ?? null) ?: $this->ip;
    }

    // socat accepts IPv4 clients even when its connection to this server
    // uses IPv6. Never substitute the server IP for an incomplete bridge.
    private function subscriptionIp(array $pac): ?string
    {
        $bridge = $pac['bridge'] ?? '';
        if ($bridge === '') {
            return $this->ip;
        }
        $ip = filter_var($bridge, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
            ? ($pac['bridge_ipv4'] ?? '') : $bridge;
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null;
    }

    // Keys for a subdomain or a narrower network start with their parent's
    // key. Sorting them lets us find the closest parent in a single pass.
    private function exitPrefix(string $dest): string
    {
        if (!$this->validIpOrCidr($dest)) {
            return 'd.' . strrev($dest) . '.';
        }
        [$ip, $length] = array_pad(explode('/', $dest, 2), 2, null);
        $bytes = unpack('C*', inet_pton($ip));
        $bits = implode('', array_map(fn($byte) => sprintf('%08b', $byte), $bytes));
        return (str_contains($ip, ':') ? 'v6.' : 'v4.') . substr($bits, 0, $length === null ? null : (int) $length);
    }

    private function exitProviders(array $routes, array $pac): array
    {
        $sorted = [];
        foreach ($routes as $dest => $target) {
            $name = match ($target) {
                'warp' => 'WARP',
                'direct' => 'server-direct',
                default => is_string($target) && $this->isExitNodeTag($target) ? $target : null,
            };
            if ($name !== null) {
                $sorted[$this->exitPrefix($dest)] = [$dest, $name];
                unset($pac[$dest]);
            } else {
                // Older web views only recorded that a destination needs VLESS.
                $pac[$dest] = true;
            }
        }
        ksort($sorted, SORT_STRING);
        $ancestors = $layers = [];
        foreach ($sorted as $prefix => [$dest, $name]) {
            while ($ancestors && !str_starts_with($prefix, end($ancestors)[0])) {
                array_pop($ancestors);
            }
            $parent = end($ancestors);
            $depth = $parent ? $parent[2] + (int) ($parent[1] !== $name) : 0;
            $ancestors[] = [$prefix, $name, $depth];
            $layers[$prefix[0] === 'd' ? 0 : 1][$depth][$name][] = $dest;
        }

        // Match Xray's priority: domains before networks, exceptions before
        // their parents. Repeated names can occur for nested A -> B -> A.
        $sets = $counts = [];
        $last = null;
        foreach ([$layers[0] ?? [], $layers[1] ?? []] as $levels) {
            krsort($levels);
            foreach ($levels as $groups) {
                ksort($groups);
                foreach ($groups as $name => $items) {
                    if ($last === $name) {
                        array_push($sets[array_key_last($sets)], ...$items);
                        continue;
                    }
                    $n = $counts[$name] = ($counts[$name] ?? 0) + 1;
                    $sets[$n === 1 ? $name : "$name.$n"] = $items;
                    $last = $name;
                }
            }
        }
        $sets['pac'] = array_keys($pac);
        // Only a change to the set of names or their priority requires a new
        // subscription. Edits within those sets use the same refresh URLs.
        $source = 'exit.' . substr(hash('sha256', implode(',', array_keys($sets))), 0, 16) . '.';
        return [$source, $sets];
    }

    // Set the interval before splitting PAC into per-exit lists. Match the
    // template placeholders so unrelated providers keep their own schedules.
    private function applyRuleInterval(array &$c, int $minutes): void
    {
        $lists = ['~pac~', '~block~', '~warp~'];
        foreach ($c['rules'] ?? [] as $i => $rule) {
            if (($rule['type'] ?? '') === 'RULE-SET' && in_array($rule['list'] ?? null, $lists, true)) {
                $c['rules'][$i]['interval'] = $minutes * 60;
            }
        }
        foreach ($c['route']['rules'] ?? [] as $i => $rule) {
            foreach ($rule['createruleset'] ?? [] as $j => $set) {
                foreach ($set['rules'] ?? [] as $match) {
                    if (in_array($match['domain_suffix'] ?? null, $lists, true)) {
                        $c['route']['rules'][$i]['createruleset'][$j]['interval'] = $minutes . 'm';
                        break;
                    }
                }
            }
        }
    }

    // Expand only a standard ~pac~ provider. Preserve its outbound and position
    // relative to the template's own block, process and direct rules.
    private function labelExitProviders(array $c, bool $sing, array $sets, string $source): array
    {
        $rules = $sing ? ($c['route']['rules'] ?? []) : ($c['rules'] ?? []);
        $taken = $sing ? array_column($c['route']['rule_set'] ?? [], 'tag') : array_keys($c['rule-providers'] ?? []);
        $slots = [];
        foreach ($rules as $i => $rule) {
            if ($sing) {
                $providers = $rule['createruleset'] ?? [];
                $taken = array_merge($taken, array_column($providers, 'name'));
                if (count($providers) !== 1 || !isset($providers[0]) || isset($rule['rule_set'])) {
                    continue;
                }
                $provider = $providers[0];
                $list = $provider['rules'][0]['domain_suffix'] ?? null;
                if (($provider['rules'] ?? []) !== [['domain_suffix' => $list]]) {
                    continue;
                }
            } else {
                $provider = $rule;
                $taken[] = $rule['name'] ?? '';
                $list = $rule['list'] ?? null;
                if (($rule['type'] ?? '') !== 'RULE-SET' || ($rule['behavior'] ?? '') !== 'classical') {
                    continue;
                }
            }
            $name = $provider['name'] ?? '';
            if (in_array($name, ['pac', 'warp'], true) && $list === "~$name~") {
                if (isset($slots[$name])) {
                    return $c;
                }
                $slots[$name] = $i;
            }
        }
        if (!isset($slots['pac']) || array_intersect($taken, array_diff(array_keys($sets), ['pac']))) {
            return $c;
        }
        $base = $rules[$slots['pac']];
        // Old templates often include a second, identical rule for ~warp~.
        // Leave custom actions and independent WARP filters alone.
        if (str_contains(json_encode($c), '"~warp~"')) {
            if (!isset($slots['warp'])) {
                return $c;
            }
            $action = $sing ? 'outbound' : 'action';
            $legacy = $rules[$slots['warp']];
            if (($legacy[$action] ?? null) !== ($base[$action] ?? null)
                || abs($slots['pac'] - $slots['warp']) !== 1
                || ($sing && array_diff_key($legacy + $base, array_flip(['outbound', 'createruleset', 'addruleset'])))) {
                return $c;
            }
            unset($rules[$slots['warp']]);
        }
        $result = [];
        foreach ($rules as $i => $rule) {
            if ($i !== $slots['pac']) {
                $result[] = $rule;
                continue;
            }
            // In the stock sing-box layout the DIRECT list slot immediately
            // precedes PAC. Explicit server destinations must win over it.
            $direct = null;
            if ($sing && end($result) == ['addruleset' => true, 'outbound' => 'direct']) {
                $direct = array_pop($result);
            }
            foreach ($sets as $name => $items) {
                if ($direct !== null && $name === 'pac') {
                    $result[] = $direct;
                }
                $copy = $base;
                $provider = ['name' => $name, 'exitSource' => $source . $name];
                if ($sing) {
                    $provider['rules'] = [['domain_suffix' => $items]];
                    $copy['createruleset'][0] = $provider + $base['createruleset'][0];
                    if ($name !== 'pac') {
                        unset($copy['addruleset']);
                    }
                } else {
                    $copy = $provider + ['list' => $items] + $base;
                }
                $result[] = $copy;
            }
        }
        if ($sing) {
            $c['route']['rules'] = $result;
        } else {
            $c['rules'] = $result;
        }
        return $c;
    }

    public function subscription()
    {
        switch ($_GET['t']) {
            case 'si':
                $type = 'sing';
                break;
            case 'cl':
                $type = 'clash';
                break;
            default:
                header('404', true, 404);
                exit;
        }
        // the user first: nothing else is read for an unknown or disabled one
        $xr     = $this->getXray();
        $client = null;
        $sid = is_string($_GET['s'] ?? null) ? $_GET['s'] : '';
        foreach ($xr['inbounds'][0]['settings']['clients'] as $v) {
            if ($sid !== '' && hash_equals((string) $v['id'], $sid)) {
                $client = $v;
                break;
            }
        }
        if ($client === null || !empty($client['off'])) {
            header('404', true, 404);
            exit;
        }
        $template = base64_decode((string) ($client["{$type}template"] ?? ''));
        $uid      = $client['id'];
        $email    = $client['email'];
        $pac    = $this->getPacConf();
        if ($type == 'sing' && ($pac['transport'] ?? '') == 'xhttp') {
            // sing-box has no XHTTP transport: an error, not a config it rejects
            header('Content-Type: text/plain', true, 404);
            echo 'sing-box does not support the XHTTP transport';
            exit;
        }
        $routes = $this->activeExitRules($xr);
        $included = array_filter($pac['includelist'] ?? []);
        $destinations = $included + $routes;
        $requested = is_string($_GET['r'] ?? null) ? $_GET['r'] : '';
        if (str_starts_with($requested, 'ruleset.')) {
            $id = substr($requested, 8);
            $format = $type === 'sing' ? 'srs' : 'mrs';
            $file = $this->ruleBinary($pac, $id, $format);
            if ($file === null) {
                http_response_code(404);
                return;
            }
            header('Content-Type: application/octet-stream');
            header('Cache-Control: private, no-store');
            echo $file;
            return;
        }
        if (preg_match('/^(exit\.[a-f0-9]{16}\.)([A-Za-z0-9_.-]+)$/D', $requested, $match)) {
            [$source, $sets] = $this->exitProviders($routes, $included);
            $name = isset($sets[$match[2]]) ? $match[2] : 'empty';
            // Stale providers must not lose destinations or claim a wrong
            // exit. Route the current union through PAC until the next import.
            $items = $match[1] === $source ? ($sets[$name] ?? [])
                : ($name === 'pac' ? array_keys($destinations) : []);
            if ($type === 'sing') {
                $this->createSrs($name, [['domain_suffix' => $items]]);
            } else {
                $this->createClashRules($name, $items);
            }
            return;
        }
        $pac["{$type}templates"] = $this->getTemplates($type);
        $domain = $this->requestDomain($pac);
        $hash   = $this->getHashBot();

        if (!empty($_GET['r'])) {
            $si = $this->subLink($domain, 'si', $uid);
            $cl = $this->subLink($domain, 'cl', $uid);
            switch ($_GET['r']) {
                case 'si':
                    header("Location: sing-box://import-remote-profile/?url=$si");
                    exit;
                case 'c':
                    header("Location: clash://install-config/?url=$cl&overwrite=no&name=" . rawurlencode((string) $email));
                    exit;
            }
        }
        switch (true) {
            case !empty($template) && $template == 'origin':
            case empty($template) && empty($pac["default{$type}template"]):
            case empty($template) && empty($pac["{$type}templates"][base64_decode($pac["default{$type}template"])]):
            case !empty($template) && empty($pac["{$type}templates"][$template]):
                $c = $this->originTemplate($type);
                break;
            case !empty($template):
                $c = $pac["{$type}templates"][$template];
                break;

            default:
                $c = $pac["{$type}templates"][base64_decode($pac["default{$type}template"])];
                break;
        }

        $outbound = ($pac['outbound'] ?? null) ?: 'proxy';
        $c = json_decode($this->replaceTags(json_encode($c), [
            '~outbound~' => $outbound,
        ]), true);
        foreach ($c['outbounds'] ?? [] as $k => $v) {
            if (($v['tag'] ?? null) == $outbound) {
                $index = $k;
                break;
            }
        }
        if (!isset($index)) {
            foreach ($c['proxies'] ?? [] as $k => $v) {
                if (($v['name'] ?? null) == $outbound) {
                    $index = $k;
                    break;
                }
            }
        }
        if (!isset($index)) {
            // the template has no outbound/proxy with the main outbound tag
            error_log("subscription: template has no outbound \"$outbound\"");
            header('500', true, 500);
            exit;
        }

        switch ($_GET['t']) {
            case 'si':
                $c['outbounds'][$index]['uuid'] = '~uid~';
                switch ($pac['transport'] ?? '') {
                    case 'Reality':
                        unset($c['outbounds'][$index]["transport"]);
                        $c['outbounds'][$index]['flow']                         = 'xtls-rprx-vision';
                        $c['outbounds'][$index]['tls']['reality']['public_key'] = '~public_key~';
                        $c['outbounds'][$index]['tls']['server_name']           = '~server_name~';
                        $c['outbounds'][$index]['tls']['reality']['short_id']   = '~short_id~';
                        break;
                    case 'xhttp':
                        unset($c['outbounds'][$index]['flow']);
                        unset($c['outbounds'][$index]['tls']['reality']);

                        $c['outbounds'][$index]["transport"] = [
                            "type" => "xhttp",
                            "host" => "~domain~",
                            "mode" => "packet-up",
                            "path" => "/ws$hash",  // ← путь WS + hash
                            "xmux" => [
                                "max_concurrency"   => "16-32",
                                "c_max_reuse_times" => "0",
                                "h_max_request_times" => "600-900",
                                "h_max_reusable_secs" => "1800-3000",
                                "h_keep_alive_period" => 0
                            ]
                        ];

                        $c['outbounds'][$index]['tls'] = [
                            "enabled"     => true,
                            "insecure"    => false,
                            "server_name" => "~domain~",
                            "alpn"        => ["h2"]
                        ];
                        break;

                    default:
                        unset($c['outbounds'][$index]['tls']['reality']);
                        unset($c['outbounds'][$index]['flow']);
                        $c['outbounds'][$index]["transport"] = [
                            "type" => "ws",
                            "path" => "/ws$hash"
                        ];
                        $c['outbounds'][$index]['tls']['server_name'] = '~domain~';
                        break;
                }
                break;
            case 'cl':
                $c['proxies'][$index]['server'] = '~domain~';
                $c['proxies'][$index]['uuid']   = '~uid~';
                switch (true) {
                    case ($pac['transport'] ?? null) == 'Reality':
                        unset($c['proxies'][$index]["ws-opts"]);
                        unset($c['proxies'][$index]["skip-cert-verify"]);
                        $c['proxies'][$index]["network"]      = "tcp";
                        $c['proxies'][$index]['flow']         = 'xtls-rprx-vision';
                        $c['proxies'][$index]['servername']  = '~server_name~';
                        $c['proxies'][$index]['reality-opts'] = [
                            'public-key' => '~public_key~',
                            'short-id'   => '~short_id~',
                            'support-x25519mlkem768' => true,
                        ];
                        break;
                    case ($pac['transport'] ?? null) == 'xhttp':
                        unset($c['proxies'][$index]['ws-opts']);
                        unset($c['proxies'][$index]['flow']);
                        unset($c['proxies'][$index]['reality-opts']);

                        $c['proxies'][$index]['network']            = 'xhttp';
                        $c['proxies'][$index]['client-fingerprint'] = 'chrome';
                        $c['proxies'][$index]['tls']                = true;
                        $c['proxies'][$index]['alpn']               = ['h2'];
                        $c['proxies'][$index]['servername']         = '~domain~';
                        $c['proxies'][$index]['skip-cert-verify']   = false;

                        $c['proxies'][$index]['xhttp-opts'] = [
                            'host'                   => '~domain~',
                            'path'                   => "/ws$hash",
                            'mode'                   => 'packet-up',
                            'no-grpc-header'         => false,
                            'x-padding-bytes'        => '100-1000',
                            'sc-max-each-post-bytes' => 1000000,
                            'reuse-settings'         => [
                                'max-concurrency'     => '16-32',
                                'c-max-reuse-times'   => '0',
                                'h-max-request-times' => '600-900',
                                'h-max-reusable-secs' => '1800-3000',
                            ],
                        ];
                        break;

                    default:
                        unset($c['proxies'][$index]['flow']);
                        unset($c['proxies'][$index]['reality-opts']);
                        $c['proxies'][$index]["network"]          = "ws";
                        $c['proxies'][$index]["ws-opts"]['path']  = "/ws$hash";
                        $c['proxies'][$index]["skip-cert-verify"] = false;
                        $c['proxies'][$index]['servername']       = '~domain~';
                        break;
                }
                break;
        }
        if ($requested === '') {
            $this->applyRuleInterval($c, $this->ruleUpdateMinutes($pac));
            if ($routes) {
                [$source, $sets] = $this->exitProviders($routes, $included);
                if (count($sets) > 1) {
                    $c = $this->labelExitProviders($c, $type === 'sing', $sets, $source);
                }
            }
        }
        $templateJson = json_encode($c);
        $ip = $this->subscriptionIp($pac);
        $warp = array_filter($routes, fn($tag) => $tag === 'warp');
        // Older custom templates have a separate provider for WARP.
        if (str_contains($templateJson, '"~warp~"')) {
            $destinations = array_diff_key($destinations, $warp);
        }
        $c = json_decode($this->replaceTags($templateJson, [
            '"~pac~"'        => json_encode(array_keys($destinations)),
            '"~block~"'      => json_encode(array_keys(array_filter(($pac['blocklist'] ?? null) ?: []))),
            '"~warp~"'       => json_encode(array_keys($warp)),
            '~dns~'          => "https://$domain/dns-query$hash/$uid",
            '~dnspath~'      => "/dns-query$hash/$uid",
            '~uid~'          => $uid,
            '~domain~'       => $domain,
            '~directdomain~' => $pac['domain'],
            '~cdndomain~'    => $pac['linkdomain'] ?? '',
            '~short_id~'     => $xr['inbounds'][0]['streamSettings']['realitySettings']['shortIds'][0] ?? '',
            '~email~'        => $email,
            '~public_key~'   => $pac['xray'] ?? '',
            '~server_name~'  => $xr['inbounds'][0]['streamSettings']['realitySettings']['serverNames'][0] ?? '',
            '~ip~'           => $ip,
            '~outbound~'     => $outbound,
        ]), true);

        if ($type === 'sing') {
            $c['route'] = $this->addRuleSet($c['route'], $uid, $domain);
        } else {
            $c = $this->addClashRuleSet($c, $uid, $domain, (bool) $routes);
        }
        if ($requested === '') {
            try {
                $c = $this->addAppRoutes($c, $pac, $client, $type === 'sing', $index, (bool) $routes);
            } catch (RuntimeException $e) {
                // Publication may be between two file replacements. Never
                // publish a fallback to DIRECT or a different user's UUID.
                http_response_code(503);
                return;
            }
        }
        switch ($_GET['t']) {
            case 'si':
                $c['route'] = $this->createRuleSet($c['route'], $uid, $domain);
                $c          = $this->singHttpClients($c);
                $c          = $this->singRuleDns($c, $domain);
                if (!empty($c['route']['rules'])) {
                    foreach ($c['route']['rules'] as $k => $v) {
                        if (count($v) == 1 && array_key_exists('outbound', $v)) {
                            unset($c['route']['rules'][$k]);
                        }
                    }
                    $c['route']['rules'] = array_values($c['route']['rules']);
                }
                if (empty($c['route'])) {
                    unset($c['route']);
                }
                break;
            case 'cl':
                if (!empty($c['rules'])) {
                    $c = $this->clashRules($c, $uid, $domain);
                }
                break;
        }
        // Installed profiles can still refresh the old provider URL. A
        // matching provider in a custom template already responded above.
        if (($_GET['r'] ?? '') === 'warp') {
            if ($type === 'sing') {
                $this->createSrs('warp', [['domain_suffix' => array_keys($warp)]]);
            } else {
                $this->createClashRules('warp', array_keys($warp));
            }
            return;
        }
        // Existing clients can still fetch their rule providers above.
        if ($ip === null && str_contains($templateJson, '~ip~')) {
            http_response_code(503);
            return;
        }
        if (($_GET['t'] ?? null) == 'cl') {
            if (count($c['rules'] ?? []) === 1 && preg_match('/^\s*(MATCH|FINAL)\s*,/i', $c['rules'][0])) {
                unset($c['rules']);
            }
            header('Content-type: text/yaml');
            echo yaml_emit($c);
            return;
        }

        header('Content-type: application/json');
        // readable when the link is opened in a browser; apps do not care
        echo json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // Split only the prefix. Ports and colons in the URL belong to the URL.
    private function parseRuleSetKey(string $key): ?array
    {
        if (!preg_match('~^([^:]+):(?:(domain|ipcidr|classical):)?([^:]+):(https?://\S+)$~iD', $key, $m)) {
            return null;
        }
        $path = (string) parse_url($m[4], PHP_URL_PATH);
        return [$m[1], strtolower($m[2] ?: 'domain'), $m[3], $m[4], strtolower(pathinfo($path, PATHINFO_EXTENSION))];
    }

    public function ruleBinary(array $pac, string $id, string $format): ?string
    {
        $card = $pac['rulessetlist'][$id] ?? null;
        if (!is_array($card) || empty($card['enabled']) || !$this->serverTarget($card['target'])
            || !isset($card['links'][$format])) {
            return null;
        }
        $entry = $this->ruleCache()[$id] ?? [];
        if (($entry['key'] ?? '') !== $this->sourceKey($card)) {
            return null;
        }
        return base64_decode($entry['files'][$format] ?? '', true) ?: null;
    }

    private function clientRuleSets(array $pac, string $format, string $uid, string $domain, array $reserved): Generator
    {
        $cache = null;
        $used = array_fill_keys([...$reserved, 'pac', 'block', 'warp', 'WARP', 'server-direct', 'tun0guard', 'pcgate'], true);
        foreach ($pac['rulessetlist'] ?? [] as $id => $entry) {
            if (!is_array($entry)) {
                $set = $this->parseRuleSetKey($id);
                if ($entry && $set && ($format === 'srs' ? $set[4] === 'srs' : in_array($set[4], ['mrs', 'yaml', 'yml'], true))) {
                    yield ($format === 'srs' ? $id : $set[3]) => $set;
                }
                continue;
            }
            if (empty($entry['enabled']) || !isset($entry['links'][$format])) {
                continue;
            }
            $type = $entry['target'];
            $name = $entry['name'];
            $behavior = $entry['behavior'];
            $url = $entry['links'][$format];
            if ($this->serverTarget($type)) {
                // Both formats are served from the same tested snapshot.
                $cache ??= $this->ruleCache();
                $behavior = $cache[$id]['behavior'] ?? $behavior;
                $url = $this->subLink($domain, $format === 'srs' ? 'si' : 'cl', $uid, "ruleset.$id");
                $name .= '-' . ($type === 'warp' ? 'WARP' : $type);
                $type = 'proxy';
            }
            $tag = preg_match('/^[0-9]+$/D', $name) ? "rs-$name" : $name;
            for ($n = 2; isset($used[$tag]) || str_starts_with($tag, 'node-'); $n++) {
                $tag = "rs-$name.$n";
            }
            $used[$tag] = true;
            yield $tag => [$type, $behavior, (string) $entry['seconds'], $url, $format];
        }
    }

    public function addClashRuleSet($c, string $uid = '', string $domain = '', bool $hasExits = false)
    {
        $p = $this->getPacConf();
        if (!empty($c['add-rule-providers'])) {
            // Lists take precedence over ordinary PAC even with no apps.
            // An unsplit custom PAC can still carry explicit exit rules.
            $c['rules'] ??= [];
            $at = count($c['rules']);
            foreach ($c['rules'] as $i => $rule) {
                if ($this->plainClashPac($rule, $hasExits)
                    || in_array(strtoupper($rule['type'] ?? $rule[0] ?? ''), ['MATCH', 'FINAL'], true)) {
                    $at = $i;
                    break;
                }
            }
            $reserved = array_merge(array_keys($c['rule-providers'] ?? []), array_column($c['rules'] ?? [], 'name'));
            $groups = ['block' => [], 'direct' => [], 'proxy' => []];
            foreach ($this->clientRuleSets($p, 'mrs', $uid, $domain, $reserved) as $name => $set) {
                [$type, $behavior, $time, $url, $format] = $set;
                if (!preg_match('/^(\d+)([smhd]?)$/D', $time, $interval) || (int) $interval[1] < 1) {
                    continue;
                }
                $seconds = (int) $interval[1] * (['m' => 60, 'h' => 3600, 'd' => 86400][$interval[2]] ?? 1);
                $target = match (strtolower($type)) {
                    'reject', 'block' => 'REJECT',
                    'direct', 'proxy', 'reject-drop' => strtoupper($type),
                    default => $type,
                };
                $c['rule-providers'][$name] = [
                    'type'     => 'http',
                    'url'      => $url,
                    'interval' => $seconds,
                    'behavior' => $behavior,
                    'format'   => $format === 'mrs' ? 'mrs' : 'yaml',
                ];
                $groups[$this->ruleSetGroup($target)][] = ['RULE-SET', $name, $target];
            }
            // Blocks precede the template guards. Direct and proxy lists
            // follow explicit destinations and precede the ordinary PAC.
            array_splice($c['rules'], $at, 0, array_merge($groups['direct'], $groups['proxy']));
            $c['rules'] = array_merge($groups['block'], $c['rules']);
        }
        unset($c['add-rule-providers']);
        if (empty($c['rule-providers'])) {
            unset($c['rule-providers']);
        }
        return $c;
    }

    public function createClashRules(string $name, array $list): void
    {
        header("Content-Disposition: attachment; filename=$name.yaml");
        header('Content-Type: text/yaml');
        $processes = in_array($name, ['process', 'package'], true);
        $payload = array_map(function ($item) use ($processes) {
            if ($processes) {
                return "PROCESS-NAME,$item";
            }
            if (!$this->validIpOrCidr($item)) {
                return "DOMAIN-SUFFIX,$item";
            }
            $ipv6 = str_contains($item, ':');
            $cidr = str_contains($item, '/') ? $item : $item . ($ipv6 ? '/128' : '/32');
            return ($ipv6 ? 'IP-CIDR6,' : 'IP-CIDR,') . $cidr;
        }, $list);
        echo yaml_emit(['payload' => $payload]);
    }

    public function clashRules($c, $uid, $domain)
    {
        $tmp    = [];
        foreach ($c['rules'] as $v) {
            if (array_key_exists('list', $v)) {
                if (($v['type'] ?? null) == 'RULE-SET') {
                    if (!empty($_GET['r']) && ($v['name'] ?? null) == $_GET['r']) {
                        $this->createClashRules($v['name'], $v['list']);
                        exit;
                    }
                    $c['rule-providers'][$v['name']] = [
                        'type'     => 'http',
                        'url'      => $this->subLink($domain, 'cl', $uid, $v['exitSource'] ?? $v['name']),
                        'interval' => $v['interval'],
                        'behavior' => $v['behavior'],
                        'format'   => 'yaml',
                    ];
                    $tmp[] = "{$v['type']}, {$v['name']}, {$v['action']}";
                } else {
                    if (!empty($v['list'])) {
                        foreach ($v['list'] as $j) {
                            $tmp[] = "{$v['type']}, $j, {$v['action']}";
                        }
                    }
                }
            } else {
                $tmp[] = implode(', ', $v);
            }
        }
        $c['rules'] = $tmp;
        return $c;
    }

    public function replaceTags($subject, $tags)
    {
        // $subject is JSON: a tag written with quotes ("~pac~") is replaced by
        // a ready JSON value, any other tag sits inside a JSON string and its
        // value is escaped so it cannot break out of that string
        foreach ($tags as $k => $v) {
            if (($k[0] ?? null) !== '"') {
                $tags[$k] = substr(json_encode((string) $v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1);
            }
        }
        return str_replace(array_keys($tags), array_values($tags), $subject);
    }

    /**
     * sing-box 1.14: remote rule-sets download through http_client instead of
     * the deprecated download_detour (removed in 1.16). Converts every
     * download_detour (also ones coming from user templates) and declares the
     * referenced clients in top-level http_clients. A client without detour
     * dials directly, which is what download_detour "direct" meant.
     */
    public function singHttpClients(array $c): array
    {
        if (empty($c['route']['rule_set'])) {
            return $c;
        }
        $clients = [];
        foreach ($c['http_clients'] ?? [] as $v) {
            if (!empty($v['tag'])) {
                $clients[$v['tag']] = true;
            }
        }
        $add = function ($tag, $detour = null) use (&$c, &$clients) {
            if (empty($clients[$tag])) {
                $client = ['tag' => $tag];
                if ($detour !== null) {
                    $client['detour'] = $detour;
                }
                $c['http_clients'][] = $client;
                $clients[$tag]       = true;
            }
            return $tag;
        };
        foreach ($c['route']['rule_set'] as $k => $v) {
            if (($v['type'] ?? '') != 'remote') {
                continue;
            }
            if (array_key_exists('download_detour', $v)) {
                $detour = $v['download_detour'];
                unset($c['route']['rule_set'][$k]['download_detour']);
                if (empty($v['http_client'])) {
                    $c['route']['rule_set'][$k]['http_client'] = (empty($detour) || $detour == 'direct') ? 'direct' : "via-$detour";
                }
                if (!empty($detour) && $detour != 'direct') {
                    $add("via-$detour", $detour);
                }
            }
            if (($c['route']['rule_set'][$k]['http_client'] ?? '') == 'direct') {
                $add('direct');
            }
        }
        if (!empty($clients['direct']) && empty($c['route']['default_http_client'])) {
            $c['route']['default_http_client'] = 'direct';
        }
        return $c;
    }

    // DoH itself and the server's own lists must bootstrap from the
    // template's fixed IPv4 entry. Never use hosts-only DNS for GitHub.
    public function singRuleDns(array $c, string $domain): array
    {
        $servers = $c['dns']['servers'] ?? [];
        $byTag = array_column($servers, null, 'tag');
        $hosts = $byTag['dns-hosts'] ?? [];
        $ip = $hosts['predefined'][$domain] ?? null;
        if (($hosts['type'] ?? '') !== 'hosts' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || ($c['dns']['strategy'] ?? '') !== 'ipv4_only') {
            return $c;
        }
        // store_dns can retain the previous server/mirror IP across profile
        // updates. Bypass that cache only for this fixed hosts entry.
        $resolver = ['server' => 'dns-hosts', 'strategy' => 'ipv4_only', 'disable_cache' => true];
        foreach ($c['outbounds'] ?? [] as $i => $outbound) {
            if (($outbound['type'] ?? '') !== 'vless' || ($outbound['server'] ?? '') !== $domain) {
                continue;
            }
            $current = $outbound['domain_resolver'] ?? null;
            if ($current === 'dns-hosts') {
                $c['outbounds'][$i]['domain_resolver'] = $resolver;
            } elseif (($current['server'] ?? '') === 'dns-hosts') {
                $c['outbounds'][$i]['domain_resolver']['disable_cache'] = true;
            }
        }
        foreach ($servers as $i => $server) {
            if (($server['type'] ?? '') === 'https' && ($server['server'] ?? '') === $domain
                && ($server['domain_resolver'] ?? '') === 'dns-hosts'
                && !isset($server['tls']) && !isset($server['detour'])
                && !filter_var($domain, FILTER_VALIDATE_IP)) {
                // Reach DoH without a DNS lookup, preserving HTTPS certificate verification.
                unset($c['dns']['servers'][$i]['domain_resolver']);
                $c['dns']['servers'][$i]['server'] = $ip;
                $c['dns']['servers'][$i]['tls'] = ['enabled' => true, 'server_name' => $domain];
            }
        }
        $clients = array_column($c['http_clients'] ?? [], null, 'tag');
        if (isset($clients['bot-rules']) || ($clients['direct'] ?? null) !== ['tag' => 'direct']) {
            return $c;
        }
        $added = false;
        foreach ($c['route']['rule_set'] ?? [] as $k => $set) {
            if (($set['http_client'] ?? '') === 'direct' && parse_url($set['url'] ?? '', PHP_URL_HOST) === $domain) {
                if (!$added) {
                    $c['http_clients'][] = ['tag' => 'bot-rules', 'domain_resolver' => $resolver];
                    $added = true;
                }
                $c['route']['rule_set'][$k]['http_client'] = 'bot-rules';
            }
        }
        return $c;
    }

    public function addRuleSet($route, string $uid = '', string $domain = '')
    {
        if (!empty($route['rules'])) {
            // the outbound => the rule the remote rule-sets join
            $t = [];
            $reserved = array_column($route['rule_set'] ?? [], 'tag');
            foreach ($route['rules'] as $k => $v) {
                $reserved = array_merge($reserved, array_column($v['createruleset'] ?? [], 'name'));
                if (!empty($v['addruleset'])) {
                    $t[($v['outbound'] ?? '') ?: 'block'] = $k;
                }
            }
            $p = $this->getPacConf();
            foreach ($this->clientRuleSets($p, 'srs', $uid, $domain, $reserved) as $k => $set) {
                [$type, , $time, $url] = $set;
                // "proxy" refers to the main tag in both old rows and cards.
                if ($type === 'proxy') {
                    $type = ($p['outbound'] ?? '') ?: 'proxy';
                }
                if (!isset($t[$type])) {
                    continue;
                }
                $route['rule_set'][] = [
                    'tag' => $k,
                    'type' => 'remote',
                    'format' => 'binary',
                    'url' => $url,
                    'http_client' => 'direct',
                    'update_interval' => preg_match('~^\d+$~D', $time) ? "{$time}s" : $time,
                ];
                $route['rules'][$t[$type]]['rule_set'][] = $k;
            }
            foreach ($route['rules'] as $k => $v) {
                unset($route['rules'][$k]['addruleset']);
            }
        }
        return $route;
    }

    public function cleanEmptyKeys(array $arr)
    {
        foreach ($arr as $k => $v) {
            if (empty($v)) {
                unset($arr[$k]);
            } elseif (is_array($v)) {
                $arr[$k] = $this->cleanEmptyKeys($v);
                if (empty($arr[$k])) {
                    unset($arr[$k]);
                }
            }
        }
        return $arr;
    }

    public function createSrs(string $name, array $rules)
    {
        $rules = $this->cleanEmptyKeys($rules);
        $name = preg_replace('~[^A-Za-z0-9_.-]~', '', $name) ?: 'ruleset';
        header("Content-Disposition: attachment; filename=$name.srs");
        header('Content-Type: application/binary');
        foreach ($rules as $k => $v) {
            if (array_key_exists('domain_suffix', $v)) {
                $domains = $ips = [];
                foreach ($v['domain_suffix'] as $j) {
                    if ($this->validIpOrCidr($j)) {
                        $ips[] = str_contains($j, '/') ? $j : $j . (str_contains($j, ':') ? '/128' : '/32');
                    } else {
                        $domains[] = $j;
                    }
                }
                unset($rules[$k]['domain_suffix']);
                if (!empty($domains)) {
                    $rules[$k]['domain_suffix'] = $domains;
                }
                if (!empty($ips)) {
                    $rules[$k]['ip_cidr'] = $ips;
                }
            }
        }
        $json = json_encode([
            'version' => 1,
            'rules'   => $rules ?: [],
        ]);
        // compiled once per content: clients refresh rule-sets often and
        // compiling on every request would let them load the server
        $dir = '/tmp/srs';
        @mkdir($dir, 0700);
        $f = "$dir/" . hash('sha256', $json);
        if (!is_file("$f.srs")) {
            $tmp = "$f." . bin2hex(random_bytes(6));
            file_put_contents($tmp, $json);
            exec('sing-box rule-set compile --output ' . escapeshellarg("$tmp.srs") . ' ' . escapeshellarg($tmp));
            @unlink($tmp);
            if (is_file("$tmp.srs")) {
                rename("$tmp.srs", "$f.srs");
            }
            // keep the cache small: drop compiled sets not used for a day
            foreach (glob("$dir/*.srs") ?: [] as $old) {
                if (filemtime($old) < time() - 86400) {
                    @unlink($old);
                }
            }
        } else {
            @touch("$f.srs");
        }
        if (!is_file("$f.srs")) {
            // compile failed: an error, not an empty file the client cannot parse
            error_log("rule-set $name: sing-box compile failed");
            http_response_code(500);
            exit;
        }
        readfile("$f.srs");
        exit;
    }

    public function createRuleSet($route, $uid, $domain)
    {
        $ruleset = [];

        foreach ($route['rules'] as $k => $v) {
            if (!empty($v['createruleset'])) {
                foreach ($v['createruleset'] as $r) {
                    if (!empty($_GET['r']) && ($r['name'] ?? null) == $_GET['r']) {
                        $this->createSrs($r['name'], $r['rules']);
                    }
                    $ruleset[] = [
                        "tag"             => $r['name'],
                        "url"             => $this->subLink($domain, 'si', $uid, $r['exitSource'] ?? $r['name']),
                        "update_interval" => $r['interval'],
                        "type"            => "remote",
                        "format"          => "binary",
                        "http_client"     => "direct",
                    ];
                    $route['rules'][$k]['rule_set'][] = $r['name'];
                }
                unset($route['rules'][$k]['createruleset']);
                if (empty($route['rules'][$k]['rule_set'])) {
                    unset($route['rules'][$k]);
                }
            }
        }
        if (!empty($route['rules'])) {
            $route['rules']    = array_values($route['rules']);
        }
        $route['rule_set'] = array_merge(($route['rule_set'] ?? null) ?: [], $ruleset ?: []);
        if (empty($route['rule_set'])) {
            unset($route['rule_set']);
        }
        return $route;
    }

    /**
     * Domain for links in a subscription: ?cdn= or the request Host,
     * only when it is a valid host name, else the configured one.
     */
    public function requestDomain($pac)
    {
        foreach ([$_GET['cdn'] ?? null, $_SERVER['SERVER_NAME'] ?? null] as $d) {
            if (is_string($d) && $d !== '' && $this->validHost($d)) {
                return $d;
            }
        }
        return $this->getDomain(($pac['transport'] ?? null) != 'Reality');
    }
}
