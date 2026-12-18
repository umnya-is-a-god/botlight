<?php

trait BotExitMenu
{
    private function defaultExitLabel(array $xr): string
    {
        $mode = $xr['exitDefault'] ?? 'direct';
        return $mode === 'direct' ? $this->getDomain() : $this->exitLabel($mode, $this->exitNodes($xr));
    }

    private function exitLabel(string $tag, array $nodes): string
    {
        return match ($tag) {
            'direct' => $this->i18n('exit direct'),
            'warp' => 'WARP',
            'enable' => $this->i18n('exit enable'),
            'disable' => $this->i18n('exit disable'),
            'delete' => $this->i18n('delete'),
            default => isset($nodes[$tag]) ? '↗ ' . substr($tag, 5) : '⛔ ' . htmlspecialchars($tag),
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
        $nodes = $this->exitNodes($xr);
        $rules = $xr['exitRules'] ?? [];
        $last = max(0, (int) ceil(count($rules) / 10) - 1);
        $page = min($last, max(0, $page));
        $rows = [[['text' => $this->i18n('add'), 'callback_data' => '/ex add']]];
        foreach (array_slice($rules, $page * 10, 10, true) as $dest => $target) {
            $rows[] = [[
                'text' => (isset($xr['exitRulesOff'][$dest]) ? '🔴 ' : '') . "$dest → " . $this->exitLabel($target, $nodes),
                'callback_data' => '/ex r' . $this->shortId($dest),
            ]];
        }
        $nav = [];
        if ($page) {
            $nav[] = ['text' => '‹', 'callback_data' => '/exRules ' . ($page - 1)];
        }
        if ($page < $last) {
            $nav[] = ['text' => '›', 'callback_data' => '/exRules ' . ($page + 1)];
        }
        if ($nav) {
            $rows[] = $nav;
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
        $nodes = $this->exitNodes($xr);
        $options = ['direct', 'warp', ...array_keys($nodes)];
        $current = '';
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
            foreach ($xr['exitRules'] ?? [] as $key => $value) {
                if ($scope === 'r' . $this->shortId($key)) {
                    $dest = $key;
                    $current = $value;
                    break;
                }
            }
            if (!isset($dest)) {
                return fn() => $this->exitRulesMenu();
            }
            $heading = htmlspecialchars($dest);
            $options[] = isset($xr['exitRulesOff'][$dest]) ? 'enable' : 'disable';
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
                } elseif ($choice === 'enable') {
                    unset($xr['exitRulesOff'][$dest]);
                } elseif ($choice === 'disable') {
                    $xr['exitRulesOff'][$dest] = true;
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
            return $scope === 'global' ? fn() => $this->routes() : fn() => $this->exitRulesMenu();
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
        return (int) floor((count($rules) - 1) / 10);
    }
}
