<?php

// The active snapshot lives in the same file as the Xray rules, including
// during rollback and restore. The cron cache cannot enable the filter.
trait BotTorrents
{
    private const TRACKER_URL = 'https://raw.githubusercontent.com/MetaCubeX/meta-rules-dat/sing/geo/geosite/category-public-tracker.srs';
    private const TRACKER_INTERVAL = 86400;

    private function validateTrackers(array $domains): void
    {
        if (!$domains || !array_is_list($domains) || count($domains) > 10000) {
            throw new RuntimeException('Invalid tracker list');
        }
        foreach ($domains as $entry) {
            if (!is_string($entry) || !preg_match('/^(?:domain|full):(.+\.[a-zA-Z0-9-]+)$/D', $entry, $match)
                || !$this->validHost($match[1]) || filter_var($match[1], FILTER_VALIDATE_IP)) {
                throw new RuntimeException('Invalid tracker hostname');
            }
        }
    }

    private function torrentRules(array $xr): array
    {
        $this->validateTrackers($xr['blockedTrackers']);
        $tags = [];
        foreach ($xr['inbounds'] as $in) {
            if (($in['protocol'] ?? '') !== 'vless') {
                continue;
            }
            if (empty($in['tag']) || empty($in['sniffing']['enabled']) || !empty($in['sniffing']['metadataOnly'])) {
                throw new RuntimeException('VLESS packet sniffing required');
            }
            $tags[] = $in['tag'];
        }
        if (!$tags) {
            throw new RuntimeException('Missing VLESS inbound');
        }
        $block = ['type' => 'field', 'inboundTag' => $tags, 'outboundTag' => 'block'];
        return [
            $block + ['ruleTag' => 'torrent-protocol', 'protocol' => ['bittorrent']],
            $block + ['ruleTag' => 'torrent-trackers', 'domain' => $xr['blockedTrackers']],
        ];
    }

    private function downloadTrackers(): array
    {
        $data = $this->fetchRuleSet(['srs' => self::TRACKER_URL]);
        if (!empty($data['matches']['ip'])) {
            throw new RuntimeException('Unexpected tracker IP range');
        }
        $domains = $data['matches']['domain'] ?? [];
        $this->validateTrackers($domains);
        return $domains;
    }

    // Download outside the lock. A concurrent disable always wins over a
    // refresh. Re-read all users and other routes under the common lock.
    private function applyTrackers(?array $expected, ?array $domains): bool
    {
        return $this->withXrayLock(function () use ($expected, $domains) {
            $xr = $this->getXray();
            if (($xr['blockedTrackers'] ?? null) !== $expected) {
                return false;
            }
            if ($domains === $expected) {
                return true;
            }
            if ($domains === null) {
                unset($xr['blockedTrackers']);
            } else {
                $xr['blockedTrackers'] = $domains;
            }
            try {
                if (!$this->xrayUpdateRules($xr)) {
                    throw new RuntimeException('Cannot apply tracker rules');
                }
            } catch (Throwable $e) {
                // A local write or SSH exception can interrupt the normal
                // restart/rollback path after the candidate has been installed.
                if (($this->getXray()['blockedTrackers'] ?? null) === $domains
                    && $this->rollbackConfig(BOT_DATA . '/xray/xray.json')) {
                    $this->startXray();
                    $this->saveXrayView($this->getXray());
                }
                throw $e;
            }
            return true;
        });
    }

    private function rememberTrackers(?array $domains): void
    {
        try {
            $this->updateState(function ($s) use ($domains) {
                if ($domains === null) {
                    $s['torrentRetry'] = time() + 3600;
                } else {
                    $s['torrentCache'] = ['updated' => time(), 'domains' => $domains];
                    unset($s['torrentRetry']);
                }
                return $s;
            });
        } catch (Throwable $e) {
            // Cache metadata is independent of the validated Xray config.
            error_log('Cannot update tracker cache.');
        }
    }

    public function setTorrentFilter(bool $enable): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $this->callbackCheck();
        try {
            $active = $this->getXray()['blockedTrackers'] ?? null;
            if ($enable && $active === null) {
                $this->enableTorrentFilter();
            } elseif (!$enable && $active !== null) {
                // Turning off must work offline, even with no cache or new image.
                $this->applyTrackers($active, null);
            }
        } catch (Throwable $e) {
            $this->send($this->input['chat'], $this->i18n('torrent failed'));
        }
        $this->routes();
    }

    private function enableTorrentFilter(): void
    {
        $rc = $this->sshRun('test -x /usr/bin/xray-bt', 'xr')['rc'];
        if ($rc !== 0) {
            $this->send($this->input['chat'], $this->i18n($rc === 1 ? 'torrent image' : 'torrent failed'));
            return;
        }
        $cache = $this->getState()['torrentCache'] ?? [];
        $domains = $cache['domains'] ?? null;
        $fresh = false;
        if (!$domains || ($cache['updated'] ?? 0) + self::TRACKER_INTERVAL <= time()) {
            try {
                $domains = $this->downloadTrackers();
                $fresh = true;
            } catch (Throwable $e) {
                if (!$domains) {
                    $this->send($this->input['chat'], $this->i18n('torrent unavailable'));
                    return;
                }
                $this->rememberTrackers(null);
            }
        }
        if ($this->applyTrackers(null, $domains) && $fresh) {
            $this->rememberTrackers($domains);
        }
    }

    public function refreshTorrentTrackers(): void
    {
        $current = $this->getXray()['blockedTrackers'] ?? null;
        if ($current === null) {
            return;
        }
        $state = $this->getState();
        $cache = $state['torrentCache'] ?? [];
        if (($state['torrentRetry'] ?? 0) > time()
            || (($cache['domains'] ?? null) === $current && ($cache['updated'] ?? 0) + self::TRACKER_INTERVAL > time())) {
            return;
        }
        try {
            $domains = $this->downloadTrackers();
            if ($this->applyTrackers($current, $domains)) {
                $this->rememberTrackers($domains);
            }
        } catch (Throwable $e) {
            $this->rememberTrackers(null);
            error_log('Tracker refresh failed. Retrying in one hour.');
        }
    }
}
