<?php

// Legacy string => bool rows and named cards share the same ordered list.
// Only cards with a forced server exit need server-side downloads.
trait BotRuleSets
{
    private const RS_CACHE = BOT_DATA . '/web/rulesets.json';
    private const RS_LIMIT = 50000;
    private const RS_BYTES = 8388608;

    private function serverTarget(string $target): bool
    {
        return in_array($target, ['warp', 'server-direct'], true) || $this->isExitNodeTag($target);
    }

    // Server direct, WARP and nodes all use the proxy on the client.
    private function ruleSetGroup(string $target): string
    {
        return match (strtolower($target)) {
            'block', 'reject', 'reject-drop' => 'block',
            'direct' => 'direct',
            default => 'proxy',
        };
    }

    // Keep IDs and insertion order within each group. Xray uses the
    // original stored order for overlapping server exits.
    private function orderedRuleSets(array $list): array
    {
        $groups = ['block' => [], 'direct' => [], 'proxy' => []];
        foreach ($list as $id => $entry) {
            $target = is_array($entry) ? $entry['target'] : ($this->parseRuleSetKey((string) $id)[0] ?? '');
            $groups[$this->ruleSetGroup($target)][$id] = $entry;
        }
        return $groups['block'] + $groups['direct'] + $groups['proxy'];
    }

    private function ruleSeconds(string $input): int
    {
        if (!preg_match('/^(\d{1,8})([smhd]?)$/D', $input, $m)) {
            return 0;
        }
        return (int) $m[1] * (['m' => 60, 'h' => 3600, 'd' => 86400][$m[2]] ?? 1);
    }

    // Only the standard MetaCubeX geo tree corresponds to the full DAT files.
    // A filename alone (or the same name under geo-lite) proves nothing.
    private function metaCategory(string $url): ?string
    {
        $path = explode('?', $url, 2)[0];
        $prefix = '(?:raw\.githubusercontent\.com/MetaCubeX/meta-rules-dat/(?:refs/heads/)?'
            . '|github\.com/MetaCubeX/meta-rules-dat/raw/(?:refs/heads/)?'
            . '|(?:cdn|fastly|testingcf|gcore)\.jsdelivr\.net/gh/MetaCubeX/meta-rules-dat@)';
        if (preg_match('~^https://' . $prefix . '(sing|meta)/geo/(geosite|geoip)/([a-z0-9_!@.+-]+)\.(srs|mrs)$~iD', $path, $m)
            && (strtolower($m[1]) === 'sing') === (strtolower($m[4]) === 'srs')) {
            return strtolower("$m[2]:$m[3]");
        }
        return null;
    }

    private function ruleLinkType(string $url): ?string
    {
        if (strlen($url) > 1024 || !filter_var($url, FILTER_VALIDATE_URL) ||
            !preg_match('~^https://[a-z0-9.-]+(?::443)?/[^#\s\\\\]+$~iD', $url)) {
            return null;
        }
        $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return in_array($ext, ['srs', 'mrs'], true) ? $ext : null;
    }

    private function validRuleName(string $name): bool
    {
        return (bool) preg_match('/^[\pL\pN][\pL\pN ._+@!-]{0,31}$/uD', $name);
    }

    private function checkCard(array $card): void
    {
        $this->checkAppLists($card);
        $links = $card['links'] ?? null;
        $target = $card['target'] ?? '';
        if (!is_string($card['name'] ?? null) || !$this->validRuleName($card['name'])
            || !is_string($target) || (!$this->serverTarget($target) && !in_array($target, ['proxy', 'direct', 'block'], true))
            || !is_bool($card['enabled'] ?? null) || !is_int($card['seconds'] ?? null)
            || $card['seconds'] < 60 || $card['seconds'] > 31536000
            || !in_array($card['behavior'] ?? '', ['domain', 'ipcidr'], true)
            || !is_array($links) || count($links) > 2 || (!$links && empty($card['process']) && empty($card['package']))) {
            throw new InvalidArgumentException('Invalid ruleset');
        }
        foreach ($links as $kind => $url) {
            if (!is_string($url) || $this->ruleLinkType($url) !== $kind) {
                throw new InvalidArgumentException('Invalid provider');
            }
        }
    }

    private function checkCards(array $list): void
    {
        $names = [];
        foreach ($list as $id => $card) {
            if (!is_array($card)) {
                continue;
            }
            $this->checkCard($card);
            $name = mb_strtolower($card['name']);
            if (!preg_match('/^rs[0-9a-f]{12}$/D', $id) || isset($names[$name])) {
                throw new InvalidArgumentException('Duplicate name or invalid id');
            }
            $names[$name] = true;
        }
    }

    private function forcedCards(array $list): array
    {
        return array_filter($list, fn($card) => is_array($card) && !empty($card['enabled'])
            && !empty($card['links']) && $this->serverTarget($card['target']));
    }

    private function ruleCache(): array
    {
        return is_file(self::RS_CACHE) ? bot_read_json(self::RS_CACHE) : [];
    }

    private function saveRuleCache(array $data): void
    {
        if ($data || is_file(self::RS_CACHE)) {
            bot_write_json(self::RS_CACHE, $data, 0640, BOT_GID_WEB, JSON_UNESCAPED_SLASHES);
        }
    }

    // Pass URLs on stdin. The helper drops privileges before resolving hosts
    // and never receives Telegram credentials or exit configurations.
    protected function fetchRuleSet(array $links): array
    {
        $process = proc_open(['python3', '-I', dirname(__DIR__) . '/ruleset_source.py'], [
            ['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w'],
        ], $pipes, '/tmp', ['PATH' => '/usr/local/bin:/usr/bin:/bin']);
        if (!is_resource($process)) {
            throw new RuntimeException('Rule helper unavailable');
        }
        fwrite($pipes[0], json_encode(['links' => $links, 'ip' => $this->ip], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1], self::RS_BYTES + 1);
        fclose($pipes[1]);
        if (proc_close($process) !== 0 || !$out || strlen($out) > self::RS_BYTES) {
            throw new RuntimeException('Rule download failed');
        }
        return json_decode($out, true, 12, JSON_THROW_ON_ERROR);
    }

    private function sourceKey(array $card): string
    {
        return hash('sha256', json_encode($card['links'], JSON_UNESCAPED_SLASHES));
    }

    private function pullRules(array $card): array
    {
        $data = $this->fetchRuleSet($card['links']);
        return ['key' => $this->sourceKey($card), 'updated' => time()] + $data;
    }

    // A partial, corrupt or missing snapshot must not turn a strict rule
    // into the personal/default exit. The Xray config test is the final gate.
    private function serverRuleSets(array $list, array $cache): array
    {
        $rules = [];
        $count = 0;
        foreach ($this->forcedCards($list) as $id => $card) {
            $data = $cache[$id] ?? [];
            if (($data['key'] ?? '') !== $this->sourceKey($card)
                || empty($data['matches']['ip']) && empty($data['matches']['domain'])) {
                throw new RuntimeException('No verified list');
            }
            $tag = $card['target'] === 'server-direct' ? 'direct' : $card['target'];
            foreach (['domain', 'ip'] as $field) {
                $values = $data['matches'][$field] ?? [];
                $count += count($values);
                if ($count > self::RS_LIMIT) {
                    throw new RuntimeException('Too many server rules');
                }
                if ($values) {
                    $rules[] = ['type' => 'field', 'outboundTag' => $tag, 'ruleTag' => "$id-$field", $field => $values];
                }
            }
        }
        return $rules;
    }

    private function checkRuleCache(array $list, array $cache): void
    {
        $active = $this->forcedCards($list);
        if (array_diff_key($cache, $active) || strlen(json_encode($cache, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)) > self::RS_BYTES) {
            throw new RuntimeException('Invalid provider cache');
        }
        foreach ($active as $id => $card) {
            $entry = $cache[$id] ?? [];
            foreach ($card['links'] as $kind => $url) {
                $raw = base64_decode($entry['files'][$kind] ?? '', true);
                if (!$raw || !str_starts_with($raw, $kind === 'srs' ? 'SRS' : "\x28\xb5\x2f\xfd")
                    || ($kind === 'mrs' && !in_array($entry['behavior'] ?? null, ['domain', 'ipcidr'], true))) {
                    throw new RuntimeException('Bad provider');
                }
            }
            foreach ($entry['matches']['domain'] ?? [] as $value) {
                if (!is_string($value) || !preg_match('/^(domain|full|regexp|keyword):.+$/D', $value)) {
                    throw new RuntimeException('Bad domain match');
                }
            }
            foreach ($entry['matches']['ip'] ?? [] as $value) {
                if (!is_string($value) || !$this->validIpOrCidr($value)) {
                    throw new RuntimeException('Bad network match');
                }
            }
        }
        $this->serverRuleSets($list, $cache);
    }

    // Download outside both locks. Commit only if the list is still current.
    // The timer never writes PAC, so unrelated settings cannot revert a refresh.
    protected function commitRuleList(array $before, array $next, ?string $refresh = null): void
    {
        $this->checkCards($next);
        $old = $this->forcedCards($before);
        $new = $this->forcedCards($next);
        $loaded = [];
        $existing = $this->ruleCache();
        $bytes = 0;
        foreach ($new as $id => $card) {
            if ($id === $refresh || ($existing[$id]['key'] ?? '') !== $this->sourceKey($card)) {
                $loaded[$id] = $this->pullRules($card);
            }
            $bytes += strlen(json_encode($loaded[$id] ?? $existing[$id], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if ($bytes > self::RS_BYTES) {
                throw new RuntimeException('Provider cache too large');
            }
        }
        $this->withXrayLock(fn() => bot_lock($this->pac, function () use ($before, $next, $old, $new, $loaded, $existing) {
            $pac = $this->getPacConf();
            $cache = $this->ruleCache();
            if (($pac['rulessetlist'] ?? []) !== $before || $existing !== $cache) {
                throw new RuntimeException('Stale list');
            }
            $updated = $loaded + array_intersect_key($cache, $new);
            $this->checkRuleCache($next, $updated);
            $candidate = $this->serverRuleSets($next, $updated);
            $apps = $this->appTargets($next);
            $restart = $apps !== $this->appTargets($before)
                || array_diff_key($old, $cache) || $this->serverRuleSets($before, $cache) !== $candidate;
            $xr = $restart ? $this->getXray() : [];
            if ($restart) {
                $nodes = $this->exitNodes($xr);
                foreach ($next as $id => $card) {
                    if (!is_array($card) || !$card['enabled']) {
                        continue;
                    }
                    $tag = $card['target'];
                    if ($this->isExitNodeTag($tag) && !isset($nodes[$tag])
                        && (empty($before[$id]['enabled']) || ($before[$id]['target'] ?? '') !== $tag)) {
                        throw new RuntimeException('Missing node');
                    }
                }
            }
            // Validate and start before publishing new downloads to clients.
            $applied = $published = false;
            try {
                if ($restart) {
                    $this->candidateRules = $candidate;
                    $this->candidateAppTargets = $apps;
                    $applied = $this->xrayUpdateRules($xr);
                    if (!$applied) {
                        throw new RuntimeException('Xray rejected rules');
                    }
                }
                if ($cache !== $updated) {
                    $this->saveRuleCache($updated);
                    $published = true;
                }
                if ($before !== $next) {
                    $this->patchPacConf(['rulessetlist' => $next]);
                }
            } catch (Throwable $e) {
                $this->candidateRules = $this->candidateAppTargets = null;
                if ($published) {
                    $this->saveRuleCache($cache);
                }
                if ($applied && !$this->xrayUpdateRules($xr)) {
                    error_log('Ruleset rollback failed. Check Xray.');
                }
                throw $e;
            } finally {
                $this->candidateRules = $this->candidateAppTargets = null;
            }
        }));
    }

    private ?array $candidateRules = null;

    // One download per tick. Stale data remains usable during retries.
    public function refreshRuleSets(): void
    {
        $list = $this->getPacConf()['rulessetlist'] ?? [];
        $active = $this->forcedCards($list);
        if (!$active) {
            return;
        }
        $cache = $this->ruleCache();
        $retry = $this->getState()['ruleRetry'] ?? [];
        foreach ($active as $id => $card) {
            if (($retry[$id] ?? 0) > time() || ($cache[$id]['updated'] ?? 0) + $card['seconds'] > time()) {
                continue;
            }
            try {
                $this->commitRuleList($list, $list, $id);
                unset($retry[$id]);
            } catch (Throwable $e) {
                $retry[$id] = time() + 300;
                error_log("Ruleset $id refresh failed, keeping previous version");
            }
            $this->updateState(function ($s) use ($retry, $active) {
                $s['ruleRetry'] = array_intersect_key($retry, $active);
                return $s;
            });
            return;
        }
    }
}
