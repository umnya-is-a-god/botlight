<?php

// Bot updates, branches, restart, image rebuild: methods of class Bot (app/bot.php)
trait BotUpdate
{
    /**
     * New commits in the bot's own repository (origin, e.g. botlight), up to
     * $to (the tracked branch, or a tag). The host side scripts/update.sh
     * runs "git fetch" every hour, so here only the fetched refs are read.
     */
    public function newCommits($limit = 10, $to = '@{u}'): array
    {
        exec('git -C / log --no-merges --format=%s -n ' . (int) $limit . ' ' . escapeshellarg("HEAD..$to") . ' 2>/dev/null', $out);
        return array_values(array_filter(array_map('trim', $out)));
    }

    /**
     * The newest release tag after the running version on the tracked
     * branch: what the autoupdate installs (scripts/update.sh checks its
     * signature before anything stops).
     */
    public function newTag(): string
    {
        exec('git -C / tag --contains HEAD --merged @{u} --sort=-v:refname 2>/dev/null', $tags);
        exec('git -C / tag --points-at HEAD 2>/dev/null', $here);
        foreach ($tags as $t) {
            if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$~D', $t = trim($t)) && !in_array($t, array_map('trim', $here), true)) {
                return $t;
            }
        }
        return '';
    }

    // the key the release tags are signed with (scripts/update.sh, verify_tag)
    public function signingKey(): bool
    {
        return is_file(BOT_DATA . '/update-signing-key') && filesize(BOT_DATA . '/update-signing-key') > 0;
    }

    /**
     * What "update bot" moves to: the tracked branch (@{u}), or
     * origin/<branch> when another branch is chosen in manage updates.
     */
    public function updateTarget(): string
    {
        $branch  = trim((string) @file_get_contents('/update/branch'));
        $current = (string) exec('git -C / rev-parse --abbrev-ref HEAD 2>/dev/null');
        if ($branch !== '' && $branch !== $current && preg_match('~^[A-Za-z0-9._][A-Za-z0-9._/-]{0,99}$~D', $branch)) {
            return "origin/$branch";
        }
        return '@{u}';
    }

    // "v1.1 → v1.2" when the update changes VERSION, '' otherwise
    public function versionChange(string $to): string
    {
        $old = trim((string) exec('git -C / show HEAD:VERSION 2>/dev/null'));
        $new = trim((string) exec('git -C / show ' . escapeshellarg("$to:VERSION") . ' 2>/dev/null'));
        return $new !== '' && $new !== $old ? htmlspecialchars("v$old → v$new") : '';
    }

    public function changelog()
    {
        $to      = $this->updateTarget();
        $commits = $this->newCommits(30, $to);
        $text    = $commits
            ? "New in " . htmlspecialchars(exec('git -C / rev-parse --abbrev-ref ' . escapeshellarg($to) . ' 2>/dev/null')) . ":\n\n- " . implode("\n- ", array_map(fn($e) => htmlspecialchars($e), $commits))
            : 'no updates';
        $this->send($this->input['chat'], $text);
    }

    protected function upstreamCommit(): string
    {
        return trim((string) exec('git -C / rev-parse --verify @{u} 2>/dev/null'));
    }

    private function notifyBotUpdate(array $admins): void
    {
        $head = $this->upstreamCommit();
        if ($head === '' || !($commits = $this->newCommits(10, $head))) {
            return;
        }
        $title = $this->versionChange($head);
        $text = ($title === '' ? '' : "$title\n") . '- ' . implode("\n- ", array_map(fn($e) => htmlspecialchars($e), $commits));
        $parts = $this->splitText($text, self::MESSAGE_SIZE);
        $buttons = [[
            ['text' => $this->i18n('changelog'), 'callback_data' => '/changelog'],
            ['text' => $this->i18n('update bot'), 'callback_data' => '/applyupdatebot'],
        ]];
        $receipts = $this->getState()['bot_updates'] ?? [];
        foreach (array_unique($admins) as $chat) {
            // Resume on the next hourly check, even after a restart. Never
            // hold the state lock during a call to Telegram.
            $receipt = $receipts[$chat] ?? [];
            $start = ($receipt['commit'] ?? '') === $head ? $receipt['sent'] : 0;
            for ($i = $start; $i < count($parts); $i++) {
                $result = $this->send($chat, $parts[$i], 0, $i === array_key_last($parts) ? $buttons : false);
                if (empty($result['ok'])) {
                    break;
                }
                $this->updateState(function ($state) use ($chat, $head, $i) {
                    $state['bot_updates'][$chat] = ['commit' => $head, 'sent' => $i + 1];
                    return $state;
                });
            }
        }
    }

    public function checkVersion()
    {
        try {
            $c = $this->config();
            if (!empty($c['admin']) && (empty($this->time) || ((time() - $this->time) > 3600))) {
                $this->time = time();
                $this->notifyBotUpdate($c['admin']);
                // autoupdate: signed release tags only, never a plain commit
                $pac = $this->getPacConf();
                if (!empty($pac['autoupdate']) && $this->signingKey() && ($tag = $this->newTag()) !== '' && ($pac['autoupdate_tried'] ?? '') !== $tag) {
                    $this->patchPacConf(['autoupdate_tried' => $tag]);
                    $this->input['chat'] = $this->input['from'] = $c['admin'][0];
                    $this->send($c['admin'][0], "autoupdate to $tag:\n- " . implode("\n- ", array_map(fn($e) => htmlspecialchars($e), $this->newCommits(30, "refs/tags/$tag"))));
                    $this->startUpdate("tag:$tag");
                }
            }
        } catch (Throwable $e) {
            error_log("checkVersion: $e");
        }
    }

    // branch and commits behind origin: git is asked once a minute at most
    public function gitState(): array
    {
        static $c = null;
        if ($c === null || time() - $c['time'] > 60) {
            $c = [
                'time'   => time(),
                'behind' => (int) exec('git -C / rev-list --count HEAD..@{u} 2> /dev/null'),
                'branch' => (string) exec('git -C / rev-parse --abbrev-ref HEAD 2> /dev/null'),
            ];
        }
        return $c;
    }

    public function updatebot()
    {
        $b = exec('git -C / rev-parse --abbrev-ref HEAD');
        $track  = trim((string) @file_get_contents('/update/branch'));
        $data = [
            [
                [
                    'text'          => "$b => $track",
                    'callback_data' => "/branches",
                ],
                [
                    'text'          => $this->i18n('changelog'),
                    'callback_data' => "/changelog",
                ],
            ],
            [
                [
                    'text'          => $this->i18n('update bot'),
                    'callback_data' => "/applyupdatebot",
                ],
            ],
        ];
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu config",
            ],
        ];
        exec("git -C / branch -vv", $mm);
        $tag  = $this->newTag();
        $info = "\nrelease signing key: " . ($this->signingKey() ? 'set' : 'not set (autoupdate is off)')
            . ($tag !== '' ? "\nnew release: " . htmlspecialchars($tag) : '');
        return [
            'text' => '<pre>' . htmlentities(implode("\n", $mm)) . '</pre>' . $info,
            'data' => $data,
        ];
    }

    /**
     * The update button: what comes (changelog) and a confirmation first;
     * only the main admin installs it.
     */
    public function applyupdatebot($yes = false)
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        if (empty($yes)) {
            // on another branch: what that branch has and this one has not
            $to      = $this->updateTarget();
            $commits = $this->newCommits(30, $to);
            $current = exec('git -C / rev-parse --abbrev-ref HEAD 2>/dev/null');
            $text    = $this->i18n('Menu') . ' -> ' . $this->i18n('update bot') . "\n\n";
            if (($v = $this->versionChange($to)) !== '') {
                $text .= "$v\n";
            }
            if ($to !== '@{u}') {
                $text .= 'branch: ' . htmlspecialchars($current . ' → ' . substr($to, strlen('origin/'))) . "\n";
            }
            $text .= "\n" . ($commits
                ? "- " . implode("\n- ", array_map(fn($e) => htmlspecialchars($e), $commits))
                : 'no new commits');
            // and what the running version has that the other branch has not
            $gone = (int) exec('git -C / rev-list --no-merges --count ' . escapeshellarg("$to..HEAD") . ' 2>/dev/null');
            if ($to !== '@{u}' && $gone > 0) {
                $text .= "\n\nnot in that branch: $gone commits of the running version";
            }
            // the host fetches hourly (scripts/update.sh): the list is as of then
            $fetched = @filemtime('/.git/FETCH_HEAD');
            if ($fetched) {
                $text .= "\n(as of " . date('Y-m-d H:i', $fetched) . '; the update itself takes the latest)';
            }
            $text .= "\n\nThe bot and the VPN stop for the update (a minute or more). Settings in ./data are kept; if there is something new, a backup is sent before the stop.";
            return $this->update($this->input['chat'], $this->input['message_id'], $text, [
                [['text' => $this->i18n('update bot'), 'callback_data' => '/applyupdatebot yes']],
                [['text' => $this->i18n('back'), 'callback_data' => '/menu update']],
            ]);
        }
        $this->startUpdate('');
    }

    // $target: "tag:<name>" (a signed release) or '' (the tracked branch)
    public function startUpdate(string $target)
    {
        // the latest traffic into the stats: Xray stops for the update
        $this->xrayStatsUser(true);
        bot_write('/update/target', $target);
        $this->hostCommand('1', 'update...');
    }

    public function restart()
    {
        $this->xrayStatsUser(true);
        $this->hostCommand('2', 'restart...');
    }

    /**
     * The images the registry has newer versions of: scripts/images.sh
     * check, run daily on the host, leaves them in ./update/images.
     */
    public function newImages(): array
    {
        $s = trim((string) @file_get_contents('/update/images'));
        return array_values(array_filter(explode(' ', $s), fn($e) => (bool) preg_match('~^(?:ng|php|ad|xr|oc|wg|dnstt)@[v0-9][a-zA-Z0-9.+_-]{1,120}$~D', $e)));
    }

    // cron: the main admin is told once about each new set of images
    public function checkImages()
    {
        $new = $this->newImages();
        if (!$new) {
            return;
        }
        $old = (array) ($this->getState()['image_versions'] ?? []);
        $pending = [];
        foreach ($new as $item) {
            [$name, $version] = explode('@', $item, 2);
            if (($old[$name] ?? '') !== $version) {
                $pending[$name] = $version;
            }
        }
        if (!$pending || !($admin = (int) ($this->config()['admin'][0] ?? 0))) {
            return;
        }
        $text = [];
        foreach ($pending as $name => $version) {
            $text[] = "$name $version";
        }
        $r = $this->send($admin, "New versions: " . implode(', ', $text) . "\nSettings → " . $this->i18n('update images'));
        if (!empty($r['ok'])) {
            $this->updateState(function ($st) use ($pending) {
                $st['image_versions'] = $pending + (array) ($st['image_versions'] ?? []);
                return $st;
            });
        }
    }

    // Image builds stay on one series. Check upstream separately even when
    // there is no new PHP image. Never treat a release as an install request.
    private int $nextSingBoxCheck = 0;

    protected function installedSingBoxVersion(): string
    {
        exec('sing-box version 2>/dev/null', $lines, $rc);
        return $rc === 0 && preg_match('~^sing-box version v?(\d+\.\d+\.\d+)$~D', $lines[0] ?? '', $m) ? $m[1] : '';
    }

    protected function singBoxReleases(): array
    {
        // A newer patch must not restart the first release's 72-hour wait.
        $ch = curl_init('https://api.github.com/repos/SagerNet/sing-box/releases?per_page=20');
        curl_setopt_array($ch, [
            CURLOPT_USERAGENT => 'botlight',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_MAXFILESIZE => 10 * 1024 * 1024,
        ]);
        $body = curl_exec($ch);
        if (!is_string($body) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) {
            return [];
        }
        $releases = json_decode($body, true, 32);
        return is_array($releases) && array_is_list($releases) ? $releases : [];
    }

    public function checkSingBoxSeries(?int $now = null): void
    {
        $now ??= time();
        if ($now < $this->nextSingBoxCheck) {
            return;
        }
        // Back off for an hour on failure. Cron itself runs every ten seconds.
        $this->nextSingBoxCheck = $now + 3600;
        $admin = (int) ($this->config()['admin'][0] ?? 0);
        if (!$admin || ($installed = $this->installedSingBoxVersion()) === '') {
            return;
        }
        $releases = $this->singBoxReleases();
        if (!$releases) {
            return;
        }
        $last = $this->getState()['singbox_series_notified'] ?? '0.0';
        $next = $now + 86400;
        $pending = [];
        foreach ($releases as $release) {
            if (($release['draft'] ?? true) !== false || ($release['prerelease'] ?? true) !== false
                || !is_string($release['tag_name'] ?? null)
                || !preg_match('~^v((\d{1,6}\.\d{1,6})\.\d{1,6})$~D', $release['tag_name'], $m)
                || !is_string($release['published_at'] ?? null)) {
                continue;
            }
            [, $version, $series] = $m;
            if (version_compare($series, $installed, '<=') || version_compare($series, $last, '<=')) {
                continue;
            }
            $published = strtotime($release['published_at']);
            if (!$published || $published > $now || gmdate('Y-m-d\TH:i:s\Z', $published) !== $release['published_at']) {
                continue;
            }
            // Wake up at the 72-hour mark if it comes before tomorrow's poll.
            $due = $published + 72 * 3600;
            if ($due > $now) {
                $next = min($next, $due);
            } elseif (!isset($pending[$series]) || version_compare($version, $pending[$series], '>')) {
                $pending[$series] = $version;
            }
        }
        uksort($pending, 'version_compare');
        foreach ($pending as $series => $version) {
            $link = "<a href=\"https://github.com/SagerNet/sing-box/releases/tag/v$version\">$version</a>";
            $text = sprintf($this->i18n('sing-box new series'), $series, $link, $installed);
            if (empty($this->send($admin, $text)['ok'])) {
                return;
            }
            $this->updateState(function ($state) use ($series) {
                $state['singbox_series_notified'] = $series;
                return $state;
            });
        }
        $this->nextSingBoxCheck = $next;
    }

    public function rebuildMenu()
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $new = $this->newImages();
        $this->update(
            $this->input['chat'],
            $this->input['message_id'],
            $this->i18n('Menu') . ' -> ' . $this->i18n('config') . ' -> ' . $this->i18n('update images') . "\n\n"
            . ($new ? $this->i18n('images available') . ' ' . implode(', ', $new) : $this->i18n('images unchanged')) . "\n\n"
            . $this->i18n('images schedule') . "\n\n"
            . $this->i18n('images daily') . "\n\n"
            . $this->i18n('images install'),
            [
                [['text' => $this->i18n('update images'), 'callback_data' => '/rebuildYes']],
                [['text' => $this->i18n('back'), 'callback_data' => '/menu config']],
            ],
        );
    }

    public function rebuild()
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $this->xrayStatsUser(true);
        $this->hostCommand('3', 'update images...');
    }

    /**
     * scripts/update.sh is done (update, restart, images): the menu the
     * admin started from, as a new message under its report. It leaves
     * "chat:menu" or "chat:oc:message" in ./update/menu; read once, for an admin only.
     */
    public function menuAfterHost()
    {
        $s = trim((string) @file_get_contents('/update/menu'));
        if ($s === '') {
            return;
        }
        bot_write('/update/menu', '');
        if (!preg_match('~^(-?\d{1,20}):(config|update|oc|ports)(?::([1-9]\d{0,18}))?$~D', $s, $m)
            || !in_array((int) $m[1], array_map('intval', $this->config()['admin'] ?? []), true)) {
            return;
        }
        $this->input = ['chat' => (int) $m[1], 'from' => (int) $m[1], 'message_id' => null, 'callback_id' => false, 'callback' => false, 'message' => '', 'username' => ''];
        if ($m[2] === 'ports') {
            $this->time_status = 0;
            $this->statusCache();
            $this->ports();
            return;
        }
        if ($m[2] === 'oc') {
            $this->refreshOcButton((int) $m[1], (int) ($m[3] ?? 0));
            $this->setUpstreamDomainOcserv($this->getPacConf()['domain'] ?? '');
            $this->time_status = 0;
            $this->statusCache();
            return;
        }
        $this->menu($m[2]);
    }

    // hands a command to scripts/update.sh on the host: 1 update, 2 restart,
    // 3 new images, 4 stop OpenConnect, 5 start OpenConnect, ad/dnstt:0/1 ports
    public function hostCommand($cmd, $draft)
    {
        // the menu with the button becomes the note (not a draft: Telegram
        // for Android crashed on those);
        // the cron's autoupdate has no menu, a new message then
        $id = (int) ($this->input['message_id'] ?? 0);
        if ($draft !== null) {
            if ($id) {
                $this->update($this->input['chat'], $id, $draft);
            } else {
                $id = (int) ($this->send($this->input['from'], $draft)['result']['message_id'] ?? 0);
            }
            bot_write('/update/reload_message', "{$this->input['from']}:" . ($id ?: ''));
        }
        // the token for the "bot started" message; cleared by update.sh
        bot_write('/update/key', $this->key, 0600);
        bot_write('/update/curl', json_encode([
            'chat_id'    => $this->input['chat'],
            'message_id' => $id ?: null,
            'text'       => '~t~'
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        bot_write('/update/pipe', $cmd);
    }

    public function branches()
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        foreach ($this->remoteBranches() as $id => $v) {
            $data[] = [
                [
                    'text'          => $v,
                    'callback_data' => "/changeBranch $id",
                ]
            ];
        }
        $data[] = [
            [
                'text'          => $this->i18n('back'),
                'callback_data' => "/menu update",
            ]
        ];
        $this->update($this->input['from'], $this->input['message_id'], $this->i18n('manage updates'), $data);
    }

    // origin's branches by a short id that stays the same (button data)
    public function remoteBranches(): array
    {
        exec('git -C / branch -r --format="%(refname:short)" 2>/dev/null', $m);
        $r = [];
        foreach ($m as $v) {
            $v = trim($v);
            if (preg_match('~^origin/([A-Za-z0-9._/-]+)$~D', $v, $b) && $b[1] !== 'HEAD' && $b[1][0] !== '-') {
                $r[hash('crc32b', $b[1])] = $b[1];
            }
        }
        return $r;
    }

    /**
     * The branch the next update switches to: main admin only, after a
     * confirmation (another branch can be another bot).
     */
    public function changeBranch($id, $yes = false)
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $branch = $this->remoteBranches()[$id] ?? null;
        if ($branch === null) {
            return $this->branches();
        }
        if (empty($yes)) {
            return $this->update($this->input['chat'], $this->input['message_id'], $this->i18n('manage updates') . "\n\n" . 'track branch <b>' . htmlspecialchars($branch) . '</b>? The next update (update bot) switches to it.', [
                [['text' => $this->i18n('yes'), 'callback_data' => "/changeBranch $id yes"]],
                [['text' => $this->i18n('back'), 'callback_data' => '/branches']],
            ]);
        }
        bot_write('/update/branch', $branch);
        $this->menu('update');
    }

    // On the first update the previous update.sh still writes commit titles.
    // Only reconstruct an ordinary fast-forward, never a branch switch or error.
    private function upgradeOldReport(string $report): string
    {
        if (!preg_match('~\A((?:local changes saved: [^\n]+\n)?(?:v[\d.]+ → v[\d.]+\n)?)- ([^\n]+)~', $report, $m)) {
            return $report;
        }
        exec('git -C / merge-base --is-ancestor ORIG_HEAD HEAD 2>/dev/null'
            . ' && git -C / log --no-merges -1 --format=%s ORIG_HEAD..HEAD 2>/dev/null', $title, $rc);
        if ($rc || ($title[0] ?? '') !== $m[2]) {
            return $report;
        }
        $from = exec('git -C / rev-parse --short ORIG_HEAD 2>/dev/null');
        $to = exec('git -C / rev-parse --short HEAD 2>/dev/null');
        exec('LC_ALL=C git -C / diff --no-color --no-ext-diff --no-textconv --stat=52 ORIG_HEAD HEAD -- 2>/dev/null', $stats, $rc);
        if ($rc || !$from || !$to) {
            return $report;
        }
        return $m[1] . "Updating $from..$to\nFast-forward\n" . ($stats ? implode("\n", $stats) : '0 files changed');
    }

    // Each Telegram message needs its own complete <pre> block. Keep file
    // rows together and escape after splitting so entities cannot be cut.
    public function sendUpdateReport(int $chat, string $report, ?int $to = null): void
    {
        $block = '';
        foreach (explode("\n", $this->upgradeOldReport($report)) as $line) {
            // Even 500 quotes fit send()'s 3096-character limit after escaping.
            foreach (mb_str_split($line . "\n", 500, 'UTF-8') as $part) {
                $html = htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if (mb_strlen($block . $html, 'UTF-8') > 3000) {
                    $this->send($chat, '<pre>' . rtrim($block, "\n") . '</pre>', $to);
                    $to = null;
                    $block = '';
                }
                $block .= $html;
            }
        }
        if ($block !== '') {
            $this->send($chat, '<pre>' . rtrim($block, "\n") . '</pre>', $to);
        }
    }

    /**
     * After an update: the message of scripts/update.sh. Versions before
     * ./data reset the repository on update and left a plain settings
     * backup in /update/json, restored here once (this happens on the
     * first update to this version: the old update.sh does it). The file
     * is removed either way: it holds every key in plain text. A backup is
     * applied only over default settings; if the settings were changed
     * since, they are kept.
     */
    public function selfUpdate()
    {
        $rm = explode(':', trim((string) @file_get_contents('/update/reload_message')));
        $m  = trim((string) @file_get_contents('/update/message'));
        bot_write('/update/message', '');
        bot_write('/update/reload_message', '');
        $c = $this->config();
        $chat = preg_match('~^-?\d+$~D', $rm[0] ?? '') ? (int) $rm[0] : (int) ($c['admin'][0] ?? 0);
        $to   = preg_match('~^\d+$~D', $rm[1] ?? '') ? (int) $rm[1] : null;
        if ($m !== '') {
            $this->sendUpdateReport($chat, $m, $to);
        }
        if (file_exists($this->update)) {
            $this->selfupdate = true;
            if ($this->defaultSettings()) {
                $r = $this->send($chat, "import settings");
                $this->input['chat']        = $chat;
                $this->input['message_id']  = $r['result']['message_id'] ?? 0;
                $this->input['callback_id'] = false;
                try {
                    $this->importFile($this->update);
                } catch (Throwable $e) {
                    // a copy only root can read, outside the folder the containers write to
                    $kept = BOT_DATA . '/backup/legacy-update-' . date('Ymd-His') . '.json';
                    @mkdir(BOT_DATA . '/backup', 0700);
                    bot_write($kept, bot_read($this->update), 0600);
                    $this->send($chat, 'import settings failed: ' . htmlspecialchars($e->getMessage()) . "\nthe settings are kept in data/backup/" . basename($kept) . ' (plain text: delete it once restored)');
                }
            } else {
                $kept = $this->keepLegacyUpdate($this->update, 'unapplied-' . date('Ymd-His', (int) filemtime($this->update)));
                $this->send($chat, 'a settings backup from ' . date('Y-m-d H:i', (int) filemtime($this->update)) . ' was not applied: the current settings are not the defaults, so they were kept'
                    . ($kept ? "\nthe backup is kept in data/backup/$kept (plain text: delete it once not needed)" : ''));
            }
            @unlink($this->update);
        }
        // copies the earlier versions kept in ./update (writable by the
        // containers): moved where only root reads them, never just deleted
        // Alpine's glob() does not support brace expansion.
        foreach (array_merge(glob('/update/json.failed-*') ?: [], glob('/update/json.unapplied-*') ?: []) as $f) {
            if ($this->keepLegacyUpdate($f, 'old-' . basename($f))) {
                @unlink($f);
            }
        }
        $this->patchPacConf(['restart' => null]);
    }

    // a plain settings file of an earlier version into data/backup (root only); its name there, or '' if it could not be copied
    public function keepLegacyUpdate(string $file, string $suffix): string
    {
        $name = 'legacy-update-' . preg_replace('~[^A-Za-z0-9._-]~', '_', $suffix) . '.json';
        try {
            @mkdir(BOT_DATA . '/backup', 0700);
            bot_write(BOT_DATA . "/backup/$name", bot_read($file), 0600);
            return $name;
        } catch (Throwable $e) {
            error_log("keepLegacyUpdate $file: $e");
            return '';
        }
    }

    // settings as after a repository reset: Xray config of the repository, no own settings in pac.json
    public function defaultSettings(): bool
    {
        $repo = @file_get_contents('/config/xray.json');
        if (!empty($repo) && json_decode($repo, true) == $this->getXray()) {
            return true;
        }
        return !array_diff_key($this->getPacConf() ?: [], array_flip(['hashbot', 'oc_domain', 'restart', 'adminhash', 'debug_until']));
    }

    // autoupdate installs signed release tags only: not without the key
    public function autoupdate()
    {
        $blocked = false;
        $this->patchPacConf(function ($pac) use (&$blocked) {
            $blocked = empty($pac['autoupdate']) && !$this->signingKey();
            return $blocked ? [] : ['autoupdate' => empty($pac['autoupdate'])];
        });
        if ($blocked) {
            return $this->answer($this->input['callback_id'], 'autoupdate needs the release signing key: put it into data/update-signing-key on the server (a GPG public key or an SSH allowed signers line)', true);
        }
        $this->menu('config');
    }
}
