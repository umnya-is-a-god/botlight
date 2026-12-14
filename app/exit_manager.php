<?php

// Runs only in the local CLI or the private socket worker, never in PHP-FPM.
class ExitManager extends Bot
{
    public function configRejected(string $what, string $error)
    {
        throw new RuntimeException('Rejected configuration');
    }

    private function inventory(array $xr): array
    {
        $nodes = $this->exitNodes($xr);
        $items = [];
        foreach ($nodes as $tag => $node) {
            $items[] = [
                'name' => substr($tag, 5),
                'protocol' => $node['protocol'],
                'used' => $this->exitInUse($xr, $tag),
            ];
        }
        // Reject stale edits, including replacement under the same name.
        return ['nodes' => $items, 'revision' => hash_hmac('sha256', json_encode($nodes), $this->key)];
    }

    public function executeExit(string $action, string $name, #[SensitiveParameter] string $input, ?string $revision = null): array
    {
        if ($action === 'list') {
            return $this->inventory($this->getXray());
        }
        if (!in_array($action, ['add', 'replace', 'remove'], true)
            || !preg_match('/^[a-z][a-z0-9_-]{0,11}$/D', $name)) {
            return ['error' => 'invalid'];
        }
        try {
            $node = $action === 'remove' ? null : $this->parseExit($name, $input);
        } catch (InvalidArgumentException|ValueError $e) {
            return ['error' => 'invalid'];
        }
        $tag = "node-$name";
        return bot_lock(BOT_DATA . '/xray.stats', function () use ($action, $tag, $node, $revision) {
            $xr = $this->getXray();
            if ($revision !== null && !hash_equals($this->inventory($xr)['revision'], $revision)) {
                return ['error' => 'stale'];
            }
            $nodes = $this->exitNodes($xr);
            if (($action === 'add') === isset($nodes[$tag])) {
                return ['error' => $action === 'add' ? 'duplicate' : 'missing'];
            }
            if ($node === null) {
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
            return $this->inventory($this->getXray());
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
        return $this->executeExit($request['action'] ?? '', $request['name'] ?? '', $request['input'] ?? '', $request['revision'] ?? '');
    }
}
