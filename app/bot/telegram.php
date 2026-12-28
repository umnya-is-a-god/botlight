<?php

// Telegram Bot API: messages, files, prompts for input: methods of class Bot (app/bot.php)
trait BotTelegram
{
    private const MESSAGE_SIZE = 3096;
    private int $pollDelay = 0;
    private bool $callbackAnswered = false;

    // Skip commands queued before startup. Do not lose the next live update.
    public function cleanQueue(): ?int
    {
        @touch('/tmp/heartbeat');
        $this->request('deleteWebhook', []);
        $r = $this->request('getUpdates', ['offset' => -1, 'limit' => 1, 'timeout' => 0]);
        if (empty($r['ok'])) {
            $this->pollDelay = $this->retryDelay(is_array($r) ? $r : null);
            return null;
        }
        $this->pollDelay = 0;
        return (int) ($r['result'][0]['update_id'] ?? -1) + 1;
    }

    public function retryDelay(?array $response): int
    {
        $code = (int) ($response['error_code'] ?? 0);
        if ($code === 409) {
            if (stripos((string) ($response['description'] ?? ''), 'webhook') !== false) {
                $this->request('deleteWebhook', []);
            }
            return 3;
        }
        if ($code === 429) {
            return max(1, (int) ($response['parameters']['retry_after'] ?? 30));
        }
        return in_array($code, [401, 404], true) ? 60 : min(30, max(3, 2 * $this->pollDelay));
    }

    public function upload($name, $code, $chat = false)
    {
        return $this->sendFile($chat ?: $this->input['chat'], new CURLStringFile($code, $name));
    }

    /**
     * Asks the admin for an answer (a forced reply in the chat): the answer
     * goes to $callback($answer, ...$args), see reply().
     */
    public function prompt(string $text, string $placeholder, string $callback, array $args = [])
    {
        $r = $this->send(
            $this->input['chat'],
            (empty($this->input['username']) ? '' : "@{$this->input['username']} ") . $text,
            $this->input['message_id'],
            reply: $placeholder,
        );
        if (empty($r['result']['message_id'])) {
            return;
        }
        $_SESSION['reply'][$r['result']['message_id']] = [
            'start_message'  => $this->input['message_id'],
            'callback'       => $callback,
            'args'           => $args,
        ];
    }

    public function reply()
    {
        if (!empty($_SESSION['reply'][$this->input['reply']])) {
            $this->delete($this->input['chat'], $this->input['reply']);
            $this->delete($this->input['chat'], $this->input['message_id']);
            $callback = $_SESSION['reply'][$this->input['reply']]['callback'];
            // The button was acknowledged when we sent the prompt. This
            // update is a message and has no callback query of its own.
            $this->input['message_id'] = $_SESSION['reply'][$this->input['reply']]['start_message'];
            $this->{$callback}($this->input['message'], ...$_SESSION['reply'][$this->input['reply']]['args']);
            unset($_SESSION['reply'][$this->input['reply']]);
        }
    }

    // messages to delete later; the polling loop does it (deleteDue)
    public function deleteLater($chat, $message, int $seconds)
    {
        $this->later[] = [$chat, $message, time() + $seconds];
    }

    public function deleteDue()
    {
        foreach ($this->later as $k => [$chat, $message, $at]) {
            if ($at <= time()) {
                $this->delete($chat, $message);
                unset($this->later[$k]);
            }
        }
    }

    /**
     * A Bot API call. One curl handle serves them all: the connection stays
     * open and the address is looked up about once a minute (curl's DNS
     * cache), not for every request. A request that did not reach Telegram
     * (no address, no connection) is sent once more; one that may have
     * reached it only if sending it twice changes nothing.
     */
    public function request($method, $data, $json_header = 0)
    {
        $this->tg ??= curl_init();
        $ch = $this->tg;
        $repeatable = in_array($method, ['getUpdates', 'editMessageText', 'editMessageReplyMarkup', 'answerCallbackQuery', 'deleteMessage', 'getFile', 'getMyName', 'setMyCommands', 'deleteWebhook'], true);
        for ($try = 1; $try <= 2; $try++) {
            // the options of the previous request go, the connection and the cached address stay
            curl_reset($ch);
            curl_setopt_array($ch, [
                CURLOPT_URL               => $this->api . $method,
                CURLOPT_CUSTOMREQUEST     => 'POST',
                CURLOPT_RETURNTRANSFER    => true,
                CURLOPT_CONNECTTIMEOUT    => 5,
                CURLOPT_TIMEOUT           => 15,
                // the containers have no IPv6: no waiting for its answer
                CURLOPT_IPRESOLVE         => CURL_IPRESOLVE_V4,
                CURLOPT_DNS_CACHE_TIMEOUT => 60,
                CURLOPT_HTTPHEADER        => $json_header ? [
                    'Content-Type: application/json'
                ] : [],
                CURLOPT_POSTFIELDS        => $data,
            ]);
            $res  = curl_exec($ch);
            $info = curl_getinfo($ch);
            if (is_array($this->timing)) {
                $this->timing[] = [
                    'm'   => $method,
                    'ms'  => (int) round($info['total_time'] * 1000),
                    'dns' => (int) round($info['namelookup_time'] * 1000),
                    'tcp' => (int) round($info['connect_time'] * 1000),
                ] + ($res === false ? ['err' => curl_error($ch)] : []);
            }
            // nothing sent yet (no address, no connection): safe to send again
            $unsent = $res === false && (float) $info['pretransfer_time'] == 0.0;
            if ($res !== false || $try == 2 || !($unsent || $repeatable)) {
                break;
            }
        }
        $r   = json_decode((string) $res, true);
        // log failed calls: no answer at all, or Telegram refused the request
        if (!is_array($r) || empty($r['ok'])) {
            // method and Telegram's answer only: the request itself may carry
            // links, keys or backups
            $why = $res === false ? 'curl: ' . curl_error($ch) : (is_array($r) ? ($r['error_code'] ?? '') . ' ' . ($r['description'] ?? '') : substr((string) $res, 0, 200));
            // where it came from: the script and the functions (names only, no arguments)
            $from = array_reverse(array_column(array_slice(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 12), 1), 'function'));
            $from = basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) . ': ' . implode(' > ', $from);
            file_put_contents('/logs/requests_error', date('Y-m-d H:i:s ') . "$method: $why [$from]\n", FILE_APPEND);
        }
        return $r;
    }

    public function polling()
    {
        $offset = null;
        while (true) {
            try {
                for ($wait = $this->pollDelay; $wait > 0; $wait -= 30) {
                    @touch('/tmp/heartbeat');
                    sleep(min(30, $wait));
                }
                $offset = $offset === null ? $this->cleanQueue() : $this->pollingRound($offset);
            } catch (Throwable $e) {
                error_log("polling: $e");
                sleep(3);
            }
        }
    }

    // one getUpdates and its updates; the next offset
    public function pollingRound(int $offset): int
    {
        $r = $this->request('getUpdates', [
            'offset'          => $offset,
            'limit'           => 3,
            'timeout'         => $this->ocPending ? 1 : 5,
            // explicit: without it Telegram keeps the list from an
            // earlier webhook or bot on this token, which may leave out
            // button presses (callback_query)
            'allowed_updates' => json_encode(['message', 'callback_query', 'inline_query', 'channel_post', 'my_chat_member']),
        ]);
        // the loop is alive: healthcheck and scripts/supervise.sh read it
        @touch('/tmp/heartbeat');
        $debug = $this->debugOn();
        $this->reapWarpWorker();
        $this->refreshWarpStart();
        $this->deleteDue();
        $this->menuAfterHost();
        if ($this->ocPending && $this->ocPending['until'] <= time()) {
            $this->input = ['chat' => $this->ocPending['chat'], 'from' => $this->ocPending['chat']];
            $this->refreshOcButton($this->ocPending['chat'], 0);
        }
        if (empty($this->time_warp_profile) || time() - $this->time_warp_profile > 600) {
            $this->time_warp_profile = time();
            $this->syncWarpProfile();
        }
        if (empty($r['ok'])) {
            $this->pollDelay = $this->retryDelay(is_array($r) ? $r : null);
            return $offset;
        }
        $this->pollDelay = 0;
        if (!empty($r['result'])) {
            foreach ($r['result'] as $v) {
                // with /debug on: how long the update took and each Telegram
                // request in it (the command only, not its data)
                $this->timing = $debug ? [] : null;
                $start        = microtime(true);
                try {
                    $this->input($v);
                } catch (Throwable $e) {
                    error_log($e);
                } finally {
                    session_write_close();
                }
                if ($debug) {
                    $what = isset($v['callback_query']) ? 'button ' . strtok((string) ($v['callback_query']['data'] ?? ''), ' ') : 'message';
                    error_log('timing: ' . json_encode(['update' => $what, 'ms' => (int) round((microtime(true) - $start) * 1000), 'requests' => $this->timing], JSON_UNESCAPED_SLASHES));
                }
                $this->timing = null;
                $offset = max($offset, $v['update_id']);
            }
            $offset++;
        }
        return $offset;
    }

    public function setcommands()
    {
        $data = [
            'commands' => [
                [
                    'command'     => 'menu',
                    'description' => '...',
                ],
                [
                    'command'     => 'id',
                    'description' => 'your id telegram',
                ],
            ]
        ];
        $this->request('setMyCommands', json_encode($data), 1);
    }

    public function send($chat, $text, ?int $to = 0, $button = false, $reply = false, $mode = 'HTML', $disable_notification = false)
    {
        if (is_null($text)) {
            $text = '';
        }
        $extra = null;
        $r     = [];
        if ($button) {
            $extra = ['inline_keyboard' => $button];
        }
        if (false !== $reply) {
            $extra = [
                'force_reply'             => true,
                'input_field_placeholder' => $reply,
                'selective'               => true,
            ];
        }
        $parts = $this->splitText($text, self::MESSAGE_SIZE, strtolower((string) $mode) === 'html');
        foreach ($parts as $index => $part) {
            $data = [
                'chat_id'                  => $chat,
                'text'                     => $part,
                'parse_mode'               => $mode,
                'link_preview_options'     => json_encode(['is_disabled' => true]),
                'disable_notification'     => $disable_notification,
                'reply_to_message_id'      => $index === 0 ? $to : false,
            ];
            if ($extra && $index === array_key_last($parts)) {
                $data['reply_markup'] = json_encode($extra);
            }
            $r = $this->request('sendMessage', $data);
            if (empty($r['ok'])) {
                return $r;
            }
        }
        return $r;
    }

    // Telegram counts text after parsing HTML. Keep whole lines when possible,
    // carry open tags across messages and never cut a character or an entity.
    public function splitText($text, $size = 4096, bool $html = true): array
    {
        $size = max(1, (int) $size);
        if (mb_strlen($text, 'UTF-8') <= $size) {
            return [$text];
        }
        $parts = $open = $close = [];
        $part = '';
        $used = 0;
        $flush = static function () use (&$parts, &$part, &$used, &$open, &$close, $html) {
            if (trim($html ? strip_tags($part) : $part) !== '') {
                $parts[] = $part . implode('', array_reverse($close));
            }
            $part = implode('', $open);
            $used = 0;
        };
        foreach (preg_split('~(?<=\n)~', $text, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $visible = $html ? html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8') : $line;
            $chars = mb_strlen($visible, 'UTF-8');
            if ($used && $used + $chars > $size) {
                $flush();
            }
            // An exact multiple followed by a newline would otherwise leave
            // that newline alone in an unsendable, blank message.
            $limit = $size > 1 && $chars > $size && $chars % $size === 1 && str_ends_with($visible, "\n")
                ? $size - 1 : $size;
            $tokens = $html ? preg_split('~(</?[a-z][a-z0-9-]*(?:\s+[^>]*)?>|&(?:amp|lt|gt|quot|#\d+|#x[\da-f]+);)~i',
                $line, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) : [$line];
            foreach ($tokens as $token) {
                if ($html && preg_match('~^<(/?)([a-z][a-z0-9-]*)\b~i', $token, $tag)) {
                    if ($tag[1] === '/') {
                        array_pop($open);
                        array_pop($close);
                    } else {
                        $open[] = $token;
                        $close[] = "</{$tag[2]}>";
                    }
                    $part .= $token;
                    continue;
                }
                $length = $html && $token[0] === '&' && str_ends_with($token, ';')
                    ? mb_strlen(html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'UTF-8')
                    : mb_strlen($token, 'UTF-8');
                while ($used + $length > $limit) {
                    $take = $limit - $used;
                    $part .= mb_substr($token, 0, $take, 'UTF-8');
                    $token = mb_substr($token, $take, null, 'UTF-8');
                    $length -= $take;
                    $flush();
                    $limit = $size;
                }
                $part .= $token;
                $used += $length;
            }
        }
        $flush();
        return $parts ?: [''];
    }

    public function sendPhoto($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendPhoto', [
            'chat_id'             => $chat,
            'photo'               => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
            'parse_mode'          => 'html',
        ]);
    }

    public function sendFile($chat, $id_url_cFile, $caption = false, $to = false)
    {
        return $this->request('sendDocument', [
            'chat_id'             => $chat,
            'document'            => $id_url_cFile,
            'caption'             => $caption,
            'reply_to_message_id' => $to,
            'parse_mode'          => 'html',
        ]);
    }

    public function update($chat, $message_id, $text, $button = false, $reply = false, $mode = 'HTML')
    {
        if ($button) {
            $extra = ['inline_keyboard' => $button];
        }
        if ($reply !== false) {
            $extra = [
                'force_reply'             => true,
                'input_field_placeholder' => $reply
            ];
        }
        $data = [
            'chat_id'                  => $chat,
            'message_id'               => $message_id,
            'text'                     => $text,
            'parse_mode'               => $mode,
            'link_preview_options'     => json_encode(['is_disabled' => true]),
        ];
        if (!empty($extra)) {
            $data['reply_markup'] = json_encode($extra);
        }
        $result = $this->request('editMessageText', $data);
        if (!empty($result['ok']) && $this->warpStarting && $this->warpStarting['chat'] === $chat
            && $this->warpStarting['message_id'] === $message_id && ($button[0][0]['callback_data'] ?? '') !== '/warpPower stop') {
            $this->warpStarting = null;
        }
        if (!empty($result['ok']) && $this->ocPending && $this->ocPending['chat'] === (int) $chat
            && $this->ocPending['id'] === (int) $message_id && ($button[0][0]['callback_data'] ?? '') !== '/ocPower start'
            && ($button[0][0]['callback_data'] ?? '') !== '/ocPower stop') {
            $this->ocPending['id'] = 0;
        }
        return $result;
    }

    public function answer($callback_id, $textNotify = false, $notify = false)
    {
        if (!$callback_id) {
            if ($textNotify && !empty($this->input['chat'])) {
                return $this->send($this->input['chat'], htmlspecialchars($textNotify));
            }
            return;
        }
        $this->callbackAnswered = true;
        return $this->request('answerCallbackQuery', [
            'callback_query_id' => $callback_id,
            'show_alert'        => $notify,
            'text'              => $textNotify,
        ]);
    }

    public function delete($chat, $message_id)
    {
        $data = [
            'chat_id'    => $chat,
            'message_id' => $message_id,
        ];
        return $this->request('deleteMessage', $data);
    }
}
