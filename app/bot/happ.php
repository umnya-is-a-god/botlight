<?php

trait BotHapp
{
    /**
     * Subscription for Happ: the user's vless link (base64 list, as Xray
     * clients expect) and, when set in the Xray menu, a routing profile in
     * the "routing" header (https://www.happ.su/main/dev-docs/routing).
     * ?r=hp redirects to happ://add/<this subscription>.
     */
    public function happSubscription()
    {
        $pac = $this->getPacConf();
        $xr  = $this->getXray();
        $sid = is_string($_GET['s'] ?? null) ? $_GET['s'] : '';
        $i   = null;
        foreach ($xr['inbounds'][0]['settings']['clients'] as $k => $v) {
            if ($sid !== '' && hash_equals((string) $v['id'], $sid)) {
                $i = empty($v['off']) ? $k : null;
                break;
            }
        }
        if ($i === null) {
            header('500', true, 500);
            exit;
        }
        if (($_GET['r'] ?? '') === 'hp') {
            $domain = $this->requestDomain($pac);
            header("Location: happ://add/https://$domain/pac{$this->getHashBot()}?t=hp&s=$sid");
            exit;
        }
        $routing = $this->happProfile($pac, $sid);
        if ($routing === null) {
            http_response_code(503);
            return;
        }
        $body = $this->linkXray($i) . "\n";
        // Oversized FastCGI response headers can cause a 502. Happ also
        // accepts a profile in the subscription body.
        if (strlen($routing) > 3200) {
            $body .= $routing . "\n";
        } elseif ($routing !== '') {
            header("routing: $routing");
        }
        header('Content-Type: text/plain');
        echo base64_encode($body);
    }

    // happ://routing/add|onadd/<base64 of a JSON object>
    public function validHappRouting($link): bool
    {
        if (!is_string($link) || !preg_match('~^happ://routing/(?:on)?add/([A-Za-z0-9+/_-]+={0,2})$~D', $link, $m)) {
            return false;
        }
        $json = json_decode((string) base64_decode(strtr($m[1], '-_', '+/'), true), true);
        return is_array($json) && !array_is_list($json);
    }

    /**
     * The routing link as Happ gets it: the profile is always named
     * "MYrouting", so a new link replaces the same profile in Happ (Happ
     * overwrites a profile with the same name) instead of adding another.
     */
    public function happRoutingLink($link): string
    {
        if (!$this->validHappRouting($link)) {
            return '';
        }
        preg_match('~^happ://routing/((?:on)?add)/(.+)$~D', $link, $m);
        $json = json_decode(base64_decode(strtr($m[2], '-_', '+/')), true);
        $json['Name'] = 'MYrouting';
        return "happ://routing/{$m[1]}/" . base64_encode(json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function happMode(array $pac): string
    {
        return $pac['happMode'] ?? (empty($pac['happrouting']) ? 'auto' : 'manual');
    }

    private function happCategories(array $pac): array
    {
        $items = [];
        foreach ($pac['rulessetlist'] ?? [] as $id => $entry) {
            if (is_array($entry)) {
                if (empty($entry['enabled'])) {
                    continue;
                }
                $urls = $entry['links'];
                $action = $this->serverTarget($entry['target']) ? 'proxy' : $entry['target'];
            } else {
                $row = $this->parseRuleSetKey($id);
                if (!$entry || !$row) {
                    continue;
                }
                $action = strtolower($row[0]);
                $urls = [$row[3]];
            }
            $type = match ($action) {
                'block', 'reject', 'reject-drop' => 'Block',
                'proxy', strtolower($pac['outbound'] ?? 'proxy') => 'Proxy',
                'direct' => 'Direct',
                default => null,
            };
            foreach ($urls as $url) {
                $category = $this->metaCategory($url);
                if ($type && $category) {
                    $field = $type . (str_starts_with($category, 'geoip:') ? 'Ip' : 'Sites');
                    $items[$field][$category] = true;
                }
            }
        }
        return array_map('array_keys', $items);
    }

    public function happProfile(array $pac, string $uid): ?string
    {
        switch ($this->happMode($pac)) {
            case 'off':
                return 'happ://routing/off';
            case 'manual':
                return $this->happRoutingLink($pac['happrouting'] ?? '');
        }
        $ip = $this->subscriptionIp($pac);
        if ($ip === null) {
            return null;
        }
        // Never put a UUID in a DoH URL supplied via the request Host or cdn.
        $host = $this->getDomain();
        $doh = "https://$host/dns-query" . $this->getHashBot() . "/$uid";
        $profile = [
            'Name' => 'MYrouting',
            'GlobalProxy' => 'false',
            'Geositeurl' => 'https://github.com/MetaCubeX/meta-rules-dat/releases/download/latest/geosite.dat',
            'Geoipurl' => 'https://github.com/MetaCubeX/meta-rules-dat/releases/download/latest/geoip.dat',
            'DomainStrategy' => 'IPIfNonMatch',
            'DnsHosts' => [$host => $ip],
        ] + $this->happCategories($pac);
        foreach (['Remote', 'Domestic'] as $side) {
            $profile[$side . 'DNSType'] = 'DoH';
            $profile[$side . 'DNSDomain'] = $doh;
            $profile[$side . 'DNSIP'] = $ip;
        }
        return 'happ://routing/onadd/' . base64_encode(json_encode($profile, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function happRouting(string $choice = ''): void
    {
        $pac = $this->getPacConf();
        if ($choice === 'edit' || ($choice === 'manual' && empty($pac['happrouting']))) {
            $this->prompt($this->i18n('prompt happ routing'), 'happ://routing/onadd/...', 'setHappRouting');
            return;
        }
        if (in_array($choice, ['manual', 'off', 'auto'], true)) {
            $pac = $this->patchPacConf(['happMode' => $choice]);
        }
        $rows = [];
        $mode = $this->happMode($pac);
        foreach (['auto', 'manual', 'off'] as $option) {
            $rows[] = [[
                'text' => ($mode === $option ? '✓ ' : '') . $this->i18n("happ $option"),
                'callback_data' => "/happRouting $option",
            ]];
        }
        if (!empty($pac['happrouting'])) {
            $rows[] = [['text' => $this->i18n('happ edit'), 'callback_data' => '/happRouting edit']];
        }
        $items = $this->happCategories($pac);
        $count = count($items['ProxySites'] ?? []) + count($items['ProxyIp'] ?? []);
        $rows[] = [['text' => $this->i18n('back'), 'callback_data' => '/routes']];
        $this->exitPage("Happ · MYrouting\n" . $this->i18n('happ note') . "\nProxy · $count", $rows);
    }

    public function setHappRouting($text)
    {
        $text = trim((string) $text);
        if ($text === '-' || $text === '') {
            $this->patchPacConf(fn($pac) => ['happrouting' => null]
                + ($this->happMode($pac) === 'manual' ? ['happMode' => 'off'] : []));
        } elseif ($this->validHappRouting($text)) {
            $this->patchPacConf(['happrouting' => $text, 'happMode' => 'manual']);
        } else {
            $this->send($this->input['chat'], $this->i18n('prompt happ routing'));
            $this->happRouting();
            return;
        }
        $this->happRouting();
    }
}
