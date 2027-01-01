<?php

trait BotExitMenu
{
    private const EXIT_RULES_PER_PAGE = 10;

    // Flags are for display only. All callbacks and routes keep the ASCII tag.
    protected function exitNodeLabels(array $xr): array
    {
        $state = $this->getState();
        $labels = [];
        foreach ($this->exitNodes($xr) as $tag => $node) {
            // Version 2.24 stored only a leading flag.
            $prefix = isset($state['exitFlags'][$tag]) ? $state['exitFlags'][$tag] . ' ' : '';
            $labels[$tag] = $state['exitLabels'][$tag] ?? $prefix . substr($tag, 5);
        }
        return $labels;
    }

    private function defaultExitLabel(array $xr): string
    {
        $mode = $xr['exitDefault'] ?? 'direct';
        return $mode === 'direct' ? $this->getDomain() : $this->exitLabel($mode, $this->exitNodeLabels($xr));
    }

    private function exitLabel(string $tag, array $nodes): string
    {
        return match ($tag) {
            'direct' => $this->i18n('exit direct'),
            'warp' => 'WARP',
            'delete' => $this->i18n('delete'),
            default => isset($nodes[$tag]) ? '↗ ' . $nodes[$tag] : '⛔ ' . htmlspecialchars($tag),
        };
    }

    private function exitPage(string $text, array $rows): void
    {
        $this->update($this->input['chat'], $this->input['message_id'], $text, $rows);
    }

    public function exitRulesMenu(int $page = 0): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $xr = $this->getXray();
        $nodes = $this->exitNodeLabels($xr);
        $rules = $xr['exitRules'] ?? [];
        $last = max(0, (int) ceil(count($rules) / self::EXIT_RULES_PER_PAGE) - 1);
        $page = min($last, max(0, $page));
        $rows = [[['text' => $this->i18n('add'), 'callback_data' => '/ex add']]];
        foreach (array_slice($rules, $page * self::EXIT_RULES_PER_PAGE, self::EXIT_RULES_PER_PAGE, true) as $dest => $target) {
            $callback = '/ex r' . $this->shortId($dest);
            $off = isset($xr['exitRulesOff'][$dest]);
            $exit = $this->exitLabel($target, $nodes);
            $rows[] = [
                [
                    'text' => $this->i18n($off ? 'off' : 'on') . " $dest",
                    'callback_data' => $callback . ($off ? ' enable' : ' disable'),
                ],
                [
                    'text' => in_array($target, ['direct', 'warp'], true) ? "→ $exit" : $exit,
                    'callback_data' => $callback,
                ],
            ];
        }
        if ($last > 0) {
            $rows[] = $this->pageButtons('/exRules', $page, $last + 1, wrap: false);
        }
        $rows[] = [['text' => $this->i18n('back'), 'callback_data' => '/routes']];
        $this->exitPage($this->i18n('exit destinations') . ' · Strict' . "\n" . $this->i18n('exit priority'), $rows);
    }

    // Buttons carry a target alias and a stable user id or destination hash.
    // Re-check the current set on every click, including old messages.
    public function exitMenu(string $scope, string $choice = ''): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $select = fn() => $this->selectExit($scope, $choice);
        $render = $choice === '' ? $select() : $this->withXrayLock($select);
        $render();
    }

    private function selectExit(string $scope, string $choice): Closure
    {
        $xr = $this->getXray();
        $nodes = $this->exitNodeLabels($xr);
        $options = ['direct', 'warp', ...array_keys($nodes)];
        $current = '';
        $page = 0;
        $back = '/exRules';
        $heading = $this->i18n('exit destinations');
        if ($scope === 'global') {
            $heading = $this->i18n('exit global');
            $current = $xr['exitDefault'] ?? 'direct';
            $back = '/routes';
        } elseif ($scope[0] === 'u') {
            $uid = substr($scope, 1);
            $i = $this->xrIndex($uid);
            if ($i === null) {
                return fn() => $this->xray();
            }
            $client = $xr['inbounds'][0]['settings']['clients'][$i];
            $heading = $this->i18n('exit user') . ' · ' . htmlspecialchars($client['email']);
            $current = $this->userExit($client);
            array_unshift($options, 'inherit');
            $back = "/userXr $uid";
        } elseif ($scope[0] === 'r') {
            foreach (array_keys($xr['exitRules'] ?? []) as $index => $key) {
                if ($scope === 'r' . $this->shortId($key)) {
                    $dest = $key;
                    $current = $xr['exitRules'][$dest];
                    $page = intdiv($index, self::EXIT_RULES_PER_PAGE);
                    break;
                }
            }
            if (!isset($dest)) {
                return fn() => $this->exitRulesMenu();
            }
            if ($choice === 'enable' || $choice === 'disable') {
                // A stale or repeated tap must not reverse the requested state.
                $disable = $choice === 'disable';
                if ($disable !== isset($xr['exitRulesOff'][$dest])) {
                    if ($disable) {
                        $xr['exitRulesOff'][$dest] = true;
                    } else {
                        unset($xr['exitRulesOff'][$dest]);
                    }
                    $this->restartXray($xr);
                }
                return fn() => $this->exitRulesMenu($page);
            }
            $heading = htmlspecialchars($dest);
            $back = "/exRules $page";
            $options[] = 'delete';
        } elseif ($scope !== 'add') {
            return fn() => null;
        }
        if ($choice !== '' && in_array($choice, $options, true)) {
            if ($scope === 'add') {
                return fn() => $this->prompt($this->i18n('exit enter'), 'example.org, 192.0.2.0/24', 'addExitRules', [$choice]);
            }
            if ($scope === 'global') {
                $xr['exitDefault'] = $choice;
            } elseif (isset($i)) {
                unset($xr['inbounds'][0]['settings']['clients'][$i]['warpExit']);
                $xr['inbounds'][0]['settings']['clients'][$i]['serverExit'] = $choice;
            } elseif (isset($dest)) {
                if ($choice === 'delete') {
                    unset($xr['exitRules'][$dest], $xr['exitRulesOff'][$dest]);
                } else {
                    $xr['exitRules'][$dest] = $choice;
                }
            }
            if ($choice !== $current) {
                $this->restartXray($xr);
            }
            if (isset($i)) {
                return fn() => $this->userXr($i);
            }
            return $scope === 'global' ? fn() => $this->routes() : fn() => $this->exitRulesMenu($page);
        }
        $rows = [];
        foreach ($options as $tag) {
            $label = $tag === 'inherit'
                ? $this->i18n('exit default') . ' · ' . $this->defaultExitLabel($xr)
                : $this->exitLabel($tag, $nodes);
            $rows[] = [[
                'text' => ($current === $tag ? '✓ ' : '') . $label,
                'callback_data' => "/ex $scope $tag",
            ]];
        }
        $rows[] = [['text' => $this->i18n('back'), 'callback_data' => $back]];
        return fn() => $this->exitPage("$heading · Strict\n" . $this->i18n('exit priority') . "\n" . $this->i18n('exit local'), $rows);
    }

    public function addExitRules(string $message, string $choice): void
    {
        if (!$this->mainAdminOnly()) {
            return;
        }
        $page = $this->withXrayLock(fn() => $this->appendExitRules($message, $choice));
        $this->exitRulesMenu($page);
    }

    private function appendExitRules(string $message, string $choice): int
    {
        $xr = $this->getXray();
        if (!in_array($choice, ['direct', 'warp'], true) && !isset($this->exitNodes($xr)[$choice])) {
            return 0;
        }
        $rules = $xr['exitRules'] ?? [];
        foreach (explode(',', $message) as $raw) {
            $dest = $this->exitDestination($raw);
            if ($dest === '' || isset($rules[$dest])) {
                $this->send($this->input['chat'], $this->i18n('exit invalid'));
                return 0;
            }
            $rules[$dest] = $choice;
        }
        $xr['exitRules'] = $rules;
        $this->restartXray($xr);
        return intdiv(count($rules) - 1, self::EXIT_RULES_PER_PAGE);
    }
}
