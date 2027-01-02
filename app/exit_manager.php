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
        $labels = $this->exitNodeLabels($xr);
        $items = [];
        foreach ($nodes as $tag => $node) {
            $item = [
                'name' => substr($tag, 5),
                'protocol' => $node['protocol'],
                'used' => $this->exitInUse($xr, $tag),
            ];
            if ($labels[$tag] !== $item['name']) {
                $item['label'] = $labels[$tag];
            }
            $items[] = $item;
        }
        // Reject stale edits, including replacement under the same name.
        return ['nodes' => $items, 'revision' => hash_hmac('sha256', json_encode([$nodes, $labels]), $this->key)];
    }

    private function setExitLabel(string $tag, string $label): void
    {
        $state = $this->getState();
        if ($label === substr($tag, 5)) {
            $label = '';
        }
        if (!isset($state['exitFlags'][$tag]) && ($state['exitLabels'][$tag] ?? '') === $label) {
            return;
        }
        $this->updateState(static function ($state) use ($tag, $label) {
            unset($state['exitFlags'][$tag]);
            if ($label === '') {
                unset($state['exitLabels'][$tag]);
            } else {
                $state['exitLabels'][$tag] = $label;
            }
            return $state;
        });
    }

    public function executeExit(string $action, string $name, #[SensitiveParameter] string $input, ?string $revision = null): array
    {
        if ($action === 'list') {
            return $this->inventory($this->getXray());
        }
        $label = '';
        if ($action === 'add' || $action === 'edit') {
            // Preserve the typed label. Xray and all assignments use the plain alias.
            $label = trim($name, ' ');
            $name = preg_replace('/ ?' . self::FLAG . ' ?/u', '', $label, 1) ?? '';
            if ($action === 'edit' && $input === '') {
                $action = 'flag';
            }
        } elseif ($action === 'flag') {
            if ($input !== '' && !preg_match('/^' . self::FLAG . '$/uD', $input)) {
                return ['error' => 'invalid'];
            }
            $label = $input === '' ? '' : "$input $name";
        }
        if (!in_array($action, ['add', 'edit', 'replace', 'remove', 'flag'], true)
            || !$this->validExitName($name)) {
            return ['error' => 'invalid'];
        }
        try {
            $node = in_array($action, ['add', 'edit', 'replace'], true) ? $this->parseExit($name, $input) : null;
        } catch (InvalidArgumentException|ValueError $e) {
            return ['error' => 'invalid'];
        }
        $tag = "node-$name";
        return $this->withXrayLock(function () use ($action, $tag, $node, $revision, $label) {
            $xr = $this->getXray();
            if ($revision !== null && !hash_equals($this->inventory($xr)['revision'], $revision)) {
                return ['error' => 'stale'];
            }
            $nodes = $this->exitNodes($xr);
            if (($action === 'add') === isset($nodes[$tag])) {
                return ['error' => $action === 'add' ? 'duplicate' : 'missing'];
            }
            if ($action === 'flag') {
                $this->setExitLabel($tag, $label);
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
                $this->setExitLabel($tag, $label);
            }
            return $this->inventory($this->getXray()) + ['xray' => $this->xrayState];
        });
    }

    public function webExit(#[SensitiveParameter] array $request, ?array &$lastWrite = null): array
    {
        // Recheck the signed identity against the current owner, independently of FPM.
        $owner = $this->adminConfig()['admin'][0] ?? 0;
        $ws = ['admins' => [$owner], 'initdata_key' => hash_hmac('sha256', $this->key, 'WebAppData')];
        if (!webapp_admin($ws, $request['initData'] ?? null)) {
            return ['error' => 'denied'];
        }
        foreach (['action', 'name', 'input', 'revision', 'operation'] as $field) {
            if (!is_string($request[$field] ?? '')) {
                return ['error' => 'invalid'];
            }
        }
        $action = $request['action'] ?? '';
        $operation = $request['operation'] ?? '';
        if (($operation !== '' && !preg_match('/^[a-f0-9]{32}$/D', $operation))
            || (in_array($action, ['edit', 'flag'], true) && !isset($request['input']))) {
            return ['error' => 'invalid'];
        }
        $result = $this->executeExit($action, $request['name'] ?? '', $request['input'] ?? '', $request['revision'] ?? '');
        if (!isset($result['revision'])) {
            return $result;
        }
        // Keep only the receipt in worker memory. Never retain the import or Telegram data.
        if ($action !== 'list') {
            $lastWrite = $operation === '' ? null : [
                'operation' => $operation, 'revision' => $result['revision'], 'xray' => $result['xray'] ?? null,
            ];
        } elseif ($lastWrite && $lastWrite['operation'] === $operation && $lastWrite['revision'] === $result['revision']) {
            $result['confirmed'] = $operation;
            if (isset($lastWrite['xray'])) {
                $result['xray'] = $lastWrite['xray'];
            }
        }
        return $result;
    }
}
