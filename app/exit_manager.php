<?php

// Runs only in the local CLI or the private socket worker, never in PHP-FPM.
class ExitManager extends Bot
{
    private const FLAG = '[\x{1F1E6}-\x{1F1FF}]{2}';

    public function configRejected(string $what, string $error)
    {
        throw new RuntimeException('Rejected configuration');
    }

    private function inventory(array $xr): array
    {
        $nodes = $this->exitNodes($xr);
        $flags = array_intersect_key($this->getState()['exitFlags'] ?? [], $nodes);
        $items = [];
        foreach ($nodes as $tag => $node) {
            $item = [
                'name' => substr($tag, 5),
                'protocol' => $node['protocol'],
                'used' => $this->exitInUse($xr, $tag),
            ];
            if (isset($flags[$tag])) {
                $item['flag'] = $flags[$tag];
            }
            $items[] = $item;
        }
        // Reject stale edits, including replacement under the same name.
        return ['nodes' => $items, 'revision' => hash_hmac('sha256', json_encode([$nodes, $flags]), $this->key)];
    }

    private function setExitFlag(string $tag, string $flag): void
    {
        if (($this->getState()['exitFlags'][$tag] ?? '') === $flag) {
            return;
        }
        $this->updateState(static function ($state) use ($tag, $flag) {
            if ($flag === '') {
                unset($state['exitFlags'][$tag]);
            } else {
                $state['exitFlags'][$tag] = $flag;
            }
            return $state;
        });
    }

    public function executeExit(string $action, string $name, #[SensitiveParameter] string $input, ?string $revision = null): array
    {
        if ($action === 'list') {
            return $this->inventory($this->getXray());
        }
        $flag = '';
        if ($action === 'add' && preg_match('/^(' . self::FLAG . ') ?/u', $name, $match)) {
            $flag = $match[1];
            $name = substr($name, strlen($match[0]));
        } elseif ($action === 'flag') {
            if ($input !== '' && !preg_match('/^' . self::FLAG . '$/uD', $input)) {
                return ['error' => 'invalid'];
            }
            $flag = $input;
        }
        if (!in_array($action, ['add', 'replace', 'remove', 'flag'], true)
            || !$this->validExitName($name)) {
            return ['error' => 'invalid'];
        }
        try {
            $node = in_array($action, ['add', 'replace'], true) ? $this->parseExit($name, $input) : null;
        } catch (InvalidArgumentException|ValueError $e) {
            return ['error' => 'invalid'];
        }
        $tag = "node-$name";
        return $this->withXrayLock(function () use ($action, $tag, $node, $revision, $flag) {
            $xr = $this->getXray();
            if ($revision !== null && !hash_equals($this->inventory($xr)['revision'], $revision)) {
                return ['error' => 'stale'];
            }
            $nodes = $this->exitNodes($xr);
            if (($action === 'add') === isset($nodes[$tag])) {
                return ['error' => $action === 'add' ? 'duplicate' : 'missing'];
            }
            if ($action === 'flag') {
                $this->setExitFlag($tag, $flag);
                return $this->inventory($xr);
            }
            if ($action === 'remove') {
                if ($this->exitInUse($xr, $tag)) {
                    return ['error' => 'used'];
                }
                unset($nodes[$tag]);
            } else {
                $nodes[$tag] = $node;
            }
            $xr['outbounds'] = array_values($nodes);
            if (!$this->restartXray($xr)) {
                return ['error' => 'failed'];
            }
            if ($action !== 'replace') {
                $this->setExitFlag($tag, $flag);
            }
            return $this->inventory($this->getXray()) + ['xray' => $this->xrayState];
        });
    }

    public function webExit(#[SensitiveParameter] array $request): array
    {
        // Recheck the signed identity against the current owner, independently of FPM.
        $owner = $this->adminConfig()['admin'][0] ?? 0;
        $ws = ['admins' => [$owner], 'initdata_key' => hash_hmac('sha256', $this->key, 'WebAppData')];
        if (!webapp_admin($ws, $request['initData'] ?? null)) {
            return ['error' => 'denied'];
        }
        foreach (['action', 'name', 'input', 'revision'] as $field) {
            if (!is_string($request[$field] ?? '')) {
                return ['error' => 'invalid'];
            }
        }
        if (($request['action'] ?? '') === 'flag' && !isset($request['input'])) {
            return ['error' => 'invalid'];
        }
        return $this->executeExit($request['action'] ?? '', $request['name'] ?? '', $request['input'] ?? '', $request['revision'] ?? '');
    }
}
