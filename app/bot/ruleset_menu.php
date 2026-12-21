<?php

trait BotRuleSetMenu
{
    private function rsButton(string $text, string $action, string $token, string $value = ''): array
    {
        return ['text' => $text, 'callback_data' => rtrim("/rs $action $token $value")];
    }

    private function rsTargetLabel(string $tag): string
    {
        return match ($tag) {
            'warp' => 'WARP',
            'server-direct' => 'Server direct',
            'proxy', 'direct', 'block' => strtoupper($tag),
            default => $this->isExitNodeTag($tag) ? substr($tag, 5) : $tag,
        };
    }

    private function rsRevision(string $key, $value): string
    {
        return $this->shortId($key . "\n" . json_encode($value));
    }

    private function rsRow(string $key, array $card): array
    {
        $token = $this->rsRevision($key, $card);
        $format = isset($card['links']['srs']) ? (isset($card['links']['mrs']) ? 'S+M' : 'S') : 'M';
        $label = $this->i18n($card['enabled'] ? 'on' : 'off') . " {$card['name']} [$format]";
        return [
            $this->rsButton($label, 'toggle', $token),
            $this->rsButton('→ ' . $this->rsTargetLabel($card['target']), 'open', $token),
        ];
    }

    // Central access check for cards, stale Telegram keyboards and CSV actions.
    private function saveRules(array $before, array $next): bool
    {
        $protected = fn($list) => array_filter($list, fn($v) => is_array($v) && $this->serverTarget($v['target'] ?? ''));
        if ($protected($before) !== $protected($next) && !$this->mainAdminOnly()) {
            return false;
        }
        $this->callbackCheck();
        try {
            $this->commitRuleList($before, $next);
            return true;
        } catch (Throwable $e) {
            $this->send($this->input['chat'], $this->i18n($e instanceof InvalidArgumentException ? 'rs invalid' : 'rs failed'));
            return false;
        }
    }

    private function newRuleDraft(array $card, ?string $key = null, ?string $revision = null, int $page = 0): array
    {
        return ['card' => $card, 'key' => $key ?? 'rs' . bin2hex(random_bytes(6)),
            'revision' => $revision, 'page' => $page, 'step' => 'edit'];
    }

    public function ruleName(string $name): void
    {
        $name = trim($name);
        if (preg_match('~^.+:.+:https?://~i', $name)) {
            $this->addInclude($name, 'rulessetlist');
            return;
        }
        if (!$this->validRuleName($name)) {
            $this->send($this->input['chat'], $this->i18n('rs invalid'));
            $this->include('rulessetlist');
            return;
        }
        $draft = $this->newRuleDraft(['name' => $name, 'enabled' => true, 'links' => [],
            'target' => 'proxy', 'seconds' => 86400, 'behavior' => 'domain']);
        $draft['step'] = 'new';
        $this->askRuleField($draft, 'links');
    }

    private function askRuleField(array $draft, string $field): void
    {
        $hint = match ($field) {
            'seconds' => '12h',
            'name' => 'YouTube',
            default => 'https://…/youtube.' . ($field === 'mrs' ? 'mrs' : 'srs'),
        };
        $this->prompt($this->i18n("rs ask $field"), $hint, 'ruleInput', [$draft, $field]);
    }

    public function ruleInput(string $text, array $draft, string $field): void
    {
        $text = trim($text);
        $card = $draft['card'];
        $ok = false;
        if ($field === 'name') {
            $ok = $this->validRuleName($text);
            $card['name'] = $text;
        } elseif ($field === 'seconds') {
            $card['seconds'] = $this->ruleSeconds(strtolower($text));
            $ok = $card['seconds'] >= 60 && $card['seconds'] <= 31536000;
            $draft['step'] = 'edit';
        } else {
            $links = [];
            foreach (preg_split('/\s+/', $text) as $url) {
                $kind = $this->ruleLinkType($url);
                if (!$kind || isset($links[$kind]) || ($field !== 'links' && $kind !== $field)) {
                    $links = [];
                    break;
                }
                $links[$kind] = $url;
            }
            $ok = (bool) $links;
            $card['links'] = $links + $card['links'];
            if (isset($links['mrs'])) {
                $card['behavior'] = str_contains(strtolower($links['mrs']), '/geoip/') ? 'ipcidr' : 'domain';
            }
        }
        if (!$ok) {
            $this->send($this->input['chat'], $this->i18n('rs invalid'));
            $this->askRuleField($draft, $field);
            return;
        }
        $draft['card'] = $card;
        if ($draft['step'] === 'new') {
            $draft['step'] = count($card['links']) === 1 ? 'second' : 'target';
        } elseif ($draft['step'] === 'second') {
            $draft['step'] = 'target';
        }
        $this->ruleEditor($draft);
    }

    private function rsExisting(string $action, string $token): void
    {
        $list = $this->getPacConf()['rulessetlist'] ?? [];
        $index = 0;
        foreach ($list as $key => $value) {
            if ($this->rsRevision($key, $value) !== $token) {
                $index++;
                continue;
            }
            $page = intdiv($index, $this->listPageSize());
            if (!is_array($value)) {
                break;
            }
            if ($action === 'open') {
                $this->ruleEditor($this->newRuleDraft($value, $key, $token, $page));
                return;
            }
            $next = $list;
            if ($action === 'remove') {
                unset($next[$key]);
            } else {
                $next[$key]['enabled'] = !$value['enabled'];
            }
            $this->saveRules($list, $next);
            $this->xtlsrulesset($page);
            return;
        }
        $this->xtlsrulesset();
    }

    private function rsChoices(): array
    {
        $choices = ['proxy', 'direct', 'block'];
        if ($this->isMainAdmin()) {
            $choices = [...$choices, 'server-direct', 'warp', ...array_keys($this->exitNodes($this->getXray()))];
        }
        return $choices;
    }

    private function ruleEditor(array $draft): void
    {
        $token = bin2hex(random_bytes(5));
        $_SESSION['ruleDraft'] = [$token, $draft];
        $card = $draft['card'];
        $step = $draft['step'];
        $rows = [];
        $button = fn($label, $action, $value = '') => $this->rsButton($label, $action, $token, $value);
        $text = ['<b>' . htmlspecialchars($card['name']) . '</b>'];
        $categories = [];
        foreach ($card['links'] as $kind => $url) {
            $text[] = strtoupper($kind) . ' <code>' . htmlspecialchars($url) . '</code>';
            if ($category = $this->metaCategory($url)) {
                $categories[$category] = true;
            }
        }
        $text[] = 'Happ · ' . ($categories ? implode(', ', array_keys($categories)) : '—');
        $tag = $this->rsTargetLabel($card['target']);
        if ($step === 'second') {
            $kind = isset($card['links']['srs']) ? 'mrs' : 'srs';
            $rows[] = [$button('+ ' . strtoupper($kind), 'field', $kind), $button($this->i18n('rs skip'), 'step', 'target')];
        } elseif ($step === 'target' || $step === 'exit') {
            $text[] = $this->i18n('rs scope');
            $choices = [];
            foreach ($this->rsChoices() as $option) {
                $label = ($option === $card['target'] ? '✓ ' : '') . ($this->isExitNodeTag($option) ? '↗ ' : '') . $this->rsTargetLabel($option);
                $choices[] = $button($label, 'choose', $option);
            }
            $rows = array_chunk($choices, 2);
        } elseif ($step === 'time') {
            foreach ([6, 12, 24] as $hours) {
                $rows[0][] = $button($hours . 'h', 'interval', $hours . 'h');
            }
            $rows[] = [$button($this->i18n('rs other'), 'field', 'seconds')];
        } else {
            if ($this->serverTarget($card['target'])) {
                $text[] = $this->i18n('rs scope');
                if (!empty($this->getState()['ruleRetry'][$draft['key']])) {
                    $text[] = $this->i18n('rs retry');
                }
            }
            $rows[] = [$button($this->i18n('rs rename'), 'field', 'name')];
            foreach (['srs', 'mrs'] as $kind) {
                $has = isset($card['links'][$kind]);
                $line = [$button(($has ? '✏️ ' : '+ ') . strtoupper($kind), 'field', $kind)];
                if ($has && count($card['links']) > 1) {
                    $line[] = $button('✖ ' . strtoupper($kind), 'unlink', $kind);
                }
                $rows[] = $line;
            }
            if (isset($card['links']['mrs']) && !$this->serverTarget($card['target'])) {
                $rows[] = [$button('MRS · ' . $card['behavior'], 'behavior')];
            }
            $time = $card['seconds'] % 3600 ? $card['seconds'] . 's' : ($card['seconds'] / 3600) . 'h';
            $rows[] = [$button('→ ' . $tag, 'step', 'exit'), $button('⏱ ' . $time, 'step', 'time')];
            $row = [$button($this->i18n('rs save'), 'save')];
            if ($draft['revision'] !== null) {
                $row[] = $this->rsButton($this->i18n('delete'), 'remove', $draft['revision']);
            }
            $rows[] = $row;
        }
        if ($step === 'exit' || $step === 'time') {
            $rows[] = [$button($this->i18n('back'), 'step', 'edit')];
        } else {
            $rows[] = [['text' => $this->i18n('back'), 'callback_data' => '/xtlsrulesset ' . $draft['page']]];
        }
        $this->exitPage(implode("\n", $text), $rows);
    }

    public function ruleButton(string $action, string $token, string $arg): void
    {
        if (in_array($action, ['toggle', 'open', 'remove'], true)) {
            $this->rsExisting($action, $token);
            return;
        }
        if (($_SESSION['ruleDraft'][0] ?? '') !== $token) {
            $this->xtlsrulesset();
            return;
        }
        $draft = $_SESSION['ruleDraft'][1];
        unset($_SESSION['ruleDraft']);
        $card = &$draft['card'];
        if ($action === 'field' && in_array($arg, ['srs', 'mrs', 'seconds', 'name'], true)) {
            $this->askRuleField($draft, $arg);
            return;
        }
        if ($action === 'step' && in_array($arg, ['target', 'exit', 'time', 'edit'], true)) {
            $draft['step'] = $arg;
        } elseif ($action === 'choose' && in_array($arg, $this->rsChoices(), true)) {
            $card['target'] = $arg;
            $draft['step'] = $draft['step'] === 'target' ? 'time' : 'edit';
        } elseif ($action === 'interval' && in_array($arg, ['6h', '12h', '24h'], true)) {
            $card['seconds'] = $this->ruleSeconds($arg);
            $draft['step'] = 'edit';
        } elseif ($action === 'unlink' && count($card['links']) > 1) {
            unset($card['links'][$arg]);
        } elseif ($action === 'behavior') {
            $card['behavior'] = $card['behavior'] === 'domain' ? 'ipcidr' : 'domain';
        } elseif ($action === 'save' && $draft['step'] === 'edit') {
            $list = $next = $this->getPacConf()['rulessetlist'] ?? [];
            $id = $draft['key'];
            $revision = isset($list[$id]) ? $this->rsRevision($id, $list[$id]) : null;
            if ($revision !== $draft['revision']) {
                $this->xtlsrulesset();
                return;
            }
            $next[$id] = $card;
            if ($this->saveRules($list, $next)) {
                $this->backXtlsList('rulessetlist', focus: $id);
                return;
            }
        }
        $this->ruleEditor($draft);
    }
}
