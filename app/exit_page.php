<?php
if (!isset($bot) || !$bot->web) {
    http_response_code(404);
    exit;
}
// The form receives no node credentials from the server. Keep third-party
// scripts off this page and send the launch data and import only in a POST.
$nonce = base64_encode(random_bytes(18));
header('Content-Type: text/html; charset=utf-8');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors https://web.telegram.org https://*.telegram.org");
?>
<!doctype html>
<html lang="<?= $bot->language === 'ru' ? 'ru' : 'en' ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= htmlspecialchars($bot->i18n('exit nodes')) ?></title>
<style nonce="<?= $nonce ?>">
:root{color-scheme:light dark;--bg:#eff3f8;--card:#fff;--line:#d5dfeb;--ink:#17283c;--hint:#516478;--accent:#1266b5;--red:#b52230}
@media(prefers-color-scheme:dark){:root{--bg:#101b28;--card:#1b2b3c;--line:#35485d;--ink:#eff6fc;--hint:#afc3d6;--accent:#65baff;--red:#ff9396}}
*{box-sizing:border-box}
body{max-width:560px;margin:0 auto;padding:18px 16px calc(28px + env(safe-area-inset-bottom));background:var(--bg);color:var(--ink);font:15px/1.45 system-ui,sans-serif}
h1{font-size:24px;margin:0}h2{font-size:18px;margin:0 0 12px}
p{margin:6px 0 12px;color:var(--hint);font-size:14px}
section,form{padding:16px;border:1px solid var(--line);border-radius:16px;background:var(--card);margin-top:14px}
label{display:block;font-weight:600;margin:12px 0 5px}
button,input,textarea{font:inherit;border:1px solid var(--line);border-radius:10px;color:inherit;padding:10px 12px;background:var(--card);min-height:44px}
input,textarea{width:100%;font-size:16px}textarea{resize:vertical;font:14px/1.4 monospace}textarea:not(:placeholder-shown){-webkit-text-security:disc}
button{color:var(--accent);cursor:pointer;font-weight:600}
button:disabled{opacity:.5;cursor:default}
.primary{flex:1;background:#1266b5;color:white;border-color:transparent}
.danger,#status.error{color:var(--red)}
.actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:8px}
.node{border-top:1px solid var(--line);padding:12px 0}
.node:last-child{padding-bottom:0}
small{display:block;color:var(--hint);margin-top:3px}
#status{overflow-wrap:anywhere;font-weight:600;color:var(--accent)}
dialog{max-width:min(90%,420px);border:1px solid var(--line);background:var(--card);color:inherit;border-radius:16px}
dialog::backdrop{background:#0007}
dialog form{margin:0;padding:0;border:none}
</style>
</head>
<body>
<h1><?= htmlspecialchars($bot->i18n('exit nodes')) ?></h1>
<p id="status" role="status" aria-live="polite">…</p>
<button id="refresh" hidden></button>
<main hidden>
<form autocomplete="off">
<h2 id="heading"></h2>
<label for="alias" id="nameLabel"></label>
<input id="alias" placeholder="🇩🇪 Frankfurt" maxlength="17" pattern="(?:[\u{1F1E6}-\u{1F1FF}]{2} ?)?[A-Za-z][A-Za-z0-9_\-]{0,11}" required autocapitalize="none" spellcheck="false">
<small id="hint"></small>
<label id="sourceLabel" for="source"></label>
<textarea id="source" rows="3" maxlength="32768" autocapitalize="none" spellcheck="false" autocorrect="off" placeholder="vless://…" required></textarea>
<label for="file" id="fileLabel"></label>
<input type="file" id="file" accept=".conf">
<p id="notice"></p>
<div class="actions"><button type="submit" class="primary" id="save"></button><button type="button" id="cancel" hidden></button></div>
</form>
<section><h2 id="listTitle"></h2><div id="nodes"></div></section>
</main>
<dialog><h2 id="question"></h2><p id="warning"></p><div class="actions"><button id="no"></button><button id="yes" class="danger"></button></div></dialog>
<dialog id="flagDialog" aria-labelledby="flagTitle">
<form id="flagForm" autocomplete="off">
<h2 id="flagTitle"></h2>
<label for="flag" id="flagLabel"></label>
<input id="flag" placeholder="🇩🇪" pattern="[\u{1F1E6}-\u{1F1FF}]{2}" aria-describedby="flagHint" spellcheck="false" autofocus>
<small id="flagHint"></small>
<div class="actions"><button type="button" id="flagCancel"></button><button type="submit" class="primary" id="flagSave"></button></div>
</form>
</dialog>
<script nonce="<?= $nonce ?>">
'use strict';
const text = (en, ru) => document.documentElement.lang === 'ru' ? ru : en;
const byId = id => document.getElementById(id);
const form = document.querySelector('form'), main = document.querySelector('main'), dialog = document.querySelector('dialog');
const alias = byId('alias'), source = byId('source'), file = byId('file');
const flagDialog = byId('flagDialog'), flagInput = byId('flag');
const flagButton = text('Flag', 'Флаг');
const plainName = name => name.replace(/^[\u{1F1E6}-\u{1F1FF}]{2} ?/u, '');
const launch = new URLSearchParams(location.hash.slice(1));
const initData = launch.get('tgWebAppData');
const add = text('Add node', 'Добавить ноду'), replace = text('Replace', 'Заменить'), remove = text('Remove', 'Удалить');
const errors = {
    denied: text('Open this screen from the main administrator’s private chat.', 'Откройте экран из личного чата главного администратора с ботом.'),
    invalid: text('Check the name and VLESS link or single-peer WireGuard profile.', 'Проверьте имя и ссылку VLESS или профиль WireGuard с одним пиром.'),
    used: text('Reassign the node before removal.', 'Сначала снимите назначения этой ноды.'),
    duplicate: text('Name already taken. Use Replace.', 'Имя занято. Используйте «Заменить».'),
    missing: text('Node not found.', 'Нода не найдена.'),
    refresh: text('Could not refresh the node list.', 'Не удалось обновить список нод.'),
    failed: text('Could not apply the configuration.', 'Не удалось применить настройки.')
};
const refresh = byId('refresh');
refresh.textContent = text('Refresh list', 'Обновить список');
refresh.onclick = () => request('list');
byId('nameLabel').textContent = text('Node name', 'Имя ноды');
byId('hint').textContent = text('Start with a letter. Use up to 12 characters (A–Z, a–z, 0–9, _ or -). You can put a country flag before the name.', 'Начните имя с латинской буквы. До 12 знаков (A–Z, a–z, 0–9, _ и -). Перед именем можно поставить флаг страны.');
byId('flagLabel').textContent = text('Country flag', 'Флаг страны');
byId('flagHint').textContent = text('Enter one flag emoji or clear the field to remove it. Connections stay active.', 'Вставьте один флаг или очистите поле, чтобы убрать его. Подключения сохранятся.');
byId('flagCancel').textContent = text('Cancel', 'Отмена');
byId('flagSave').textContent = text('Save', 'Сохранить');
byId('flagCancel').onclick = () => flagDialog.close();
byId('sourceLabel').textContent = text('VLESS link or WireGuard profile', 'Ссылка VLESS или профиль WireGuard');
byId('fileLabel').textContent = text('Or choose a .conf file', 'Или выберите файл .conf');
byId('listTitle').textContent = text('Saved nodes', 'Сохранённые ноды');
byId('notice').textContent = text('Saving may interrupt active connections. Assign the exit in Vless. Names used in domain or subnet rules appear in subscriptions.', 'При сохранении активные соединения могут прерваться. Назначьте выход в Vless. Имена нод из правил для доменов и подсетей видны в подписках.');
byId('cancel').textContent = byId('no').textContent = text('Cancel', 'Отмена');
let revision = '', editing = '', pending = false;
// Keep only the name if the automatic list refresh failed after an add.
let refreshAddName = '';
function setStatus(message, error = false) {
    byId('status').textContent = message;
    byId('status').classList.toggle('error', error);
}
function edit(name = '', flag = '') {
    refreshAddName = '';
    form.reset();
    source.required = true;
    editing = name;
    alias.value = flag ? flag + ' ' + name : name;
    alias.readOnly = !!name;
    byId('heading').textContent = name ? replace + ' · ' + alias.value : add;
    byId('save').textContent = name ? replace : add;
    byId('cancel').hidden = !name;
}
function editFlag(name, flag) {
    byId('flagTitle').textContent = flagButton + ' · ' + name;
    flagInput.value = flag;
    byId('flagForm').onsubmit = event => {
        event.preventDefault();
        flagDialog.close();
        request('flag', name, flagInput.value);
    };
    flagDialog.showModal();
    flagInput.select();
}
function showListedAdd(name) {
    edit();
    // The list confirms the name, not which request created the node.
    setStatus(text('“' + name + '” is on the list.', 'Нода «' + name + '» есть в списке.'));
}
function confirmAction(label, name, apply) {
    byId('question').textContent = label + ' · ' + name + '?';
    byId('warning').textContent = text('Active connections may close.', 'Активные соединения могут прерваться.');
    byId('yes').textContent = label;
    byId('yes').onclick = () => { dialog.close(); apply(); };
    dialog.showModal();
}
function showInventory({nodes, revision: nextRevision}) {
    const list = document.createDocumentFragment();
    if (!nodes.length) list.append(text('No nodes yet', 'Нод пока нет'));
    for (const {name, protocol, used, flag = ''} of nodes) {
        const row = document.createElement('div'), label = document.createElement('strong');
        row.className = 'node';
        const display = flag ? flag + ' ' + name : name;
        if (editing === name) {
            alias.value = display;
            byId('heading').textContent = replace + ' · ' + display;
        }
        label.textContent = display + ' · ' + (protocol === 'vless' ? 'VLESS' : 'WireGuard');
        row.append(label);
        if (used) {
            const info = document.createElement('small');
            info.textContent = text('In use', 'Используется');
            row.append(info);
        }
        const actions = document.createElement('div');
        actions.className = 'actions';
        const change = document.createElement('button');
        change.textContent = replace;
        change.onclick = () => { edit(name, flag); source.focus(); window.scrollTo(0,0); };
        actions.append(change);
        const badge = document.createElement('button');
        badge.textContent = flagButton;
        badge.onclick = () => editFlag(name, flag);
        actions.append(badge);
        if (!used) {
            const del = document.createElement('button');
            del.className = 'danger';
            del.textContent = remove;
            del.onclick = () => confirmAction(remove, display, () => request('remove', name));
            actions.append(del);
        }
        row.append(actions);
        list.append(row);
    }
    byId('nodes').replaceChildren(list);
    revision = nextRevision;
    main.hidden = false;
    refresh.hidden = true;
}
async function post(action, {name, input, timeout = 50000} = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeout);
    try {
        const response = await fetch(location.pathname, {
            method:'POST', headers:{'Content-Type':'application/json'}, redirect:'error', credentials:'omit', cache:'no-store',
            signal:controller.signal, body:JSON.stringify({action, name, input, revision, initData})
        });
        if (response.status === 401 || response.status === 403) return {error:'denied'};
        const result = await response.json();
        if (result?.error) return result;
        if (response.ok && typeof result?.revision === 'string' && result.revision &&
            Array.isArray(result.nodes) && result.nodes.every(node => typeof node?.name === 'string' &&
                (node.flag === undefined || typeof node.flag === 'string') &&
                ['vless', 'wireguard'].includes(node.protocol) && typeof node.used === 'boolean')) {
            return result;
        }
        if (action === 'list' && response.ok) return {error:'failed'};
    } catch {
        // A request can reach the server even when its reply is lost.
    } finally {
        clearTimeout(timer);
    }
    return {error:'offline'};
}
// A lost write reply and the first read can both hit the same outage.
// Retry only reads, within one time budget, without resending the import.
async function readList(recover = false) {
    const deadline = Date.now() + 20000;
    const read = () => post('list', {timeout: recover ? Math.min(6000, deadline - Date.now()) : 50000});
    let result = await read();
    if (recover) {
        for (const delay of [500, 1500, 3000, 5000, 6000]) {
            if (result.error !== 'offline' || Date.now() + delay >= deadline) break;
            setStatus(text('Reconnecting to refresh the list…', 'Восстанавливаю связь, чтобы обновить список…'));
            await new Promise(resolve => setTimeout(resolve, delay));
            if (Date.now() >= deadline) break;
            result = await read();
        }
    }
    if (result.error) {
        const denied = result.error === 'denied';
        if (denied) main.hidden = true;
        refresh.hidden = denied;
        setStatus(denied ? errors.denied : errors.refresh, true);
        return null;
    }
    showInventory(result);
    if (editing && !result.nodes.some(node => node.name === editing)) edit();
    setStatus('');
    return result.nodes;
}
function showSuccess(action, state) {
    const message = action === 'remove' ? text('Node removed', 'Нода удалена') : text('Node saved', 'Нода сохранена');
    if (state === 'running' || state === 'idle') return setStatus(message);
    const warning = state === 'blocked'
        ? text('Xray failed to start: blocked by the firewall', 'Xray не запустился: запуск заблокирован сетевым фильтром')
        : text('Xray startup was not confirmed', 'Запуск Xray не подтверждён');
    setStatus(message + '. ' + warning, true);
}
async function request(action, name = '', flag = '') {
    if (pending) return;
    if (!initData) return setStatus(errors.denied, true);
    pending = true;
    main.inert = true;
    refresh.hidden = true;
    setStatus(action === 'list' ? '…' : text('Applying…', 'Применяю…'));
    window.scrollTo(0,0);
    let keepInput = action === 'list' || action === 'flag';
    try {
        if (action === 'list') {
            const nodes = await readList();
            if (nodes && refreshAddName) {
                if (alias.value === refreshAddName && !source.value && !file.files.length &&
                    nodes.some(node => node.name === plainName(refreshAddName))) showListedAdd(refreshAddName);
                refreshAddName = '';
            }
            return;
        }
        refreshAddName = '';
        let input = action === 'flag' ? flag : '';
        if (action === 'add' || action === 'replace') {
            const selected = file.files[0];
            if (selected && selected.size > 32768) return setStatus(errors.invalid, true);
            input = selected ? await selected.text().catch(() => '') : source.value.trim();
            if (!input) return setStatus(errors.invalid, true);
        }
        const result = await post(action, {name, input});
        if (result.error === 'stale' || result.error === 'offline') {
            setStatus(text('Refreshing the node list…', 'Обновляю список нод…'));
            const nodes = await readList(true);
            if (!nodes) {
                if (action === 'add' && !refresh.hidden) refreshAddName = name;
                return;
            }
            const present = nodes.some(node => node.name === plainName(name));
            if (result.error === 'offline') {
                if (action === 'add' && present) return showListedAdd(name);
                if (action === 'remove') {
                    if (!present) return setStatus(text('List refreshed. No node named “' + name + '” is listed.', 'Список обновлён. Ноды «' + name + '» в нём нет.'));
                    return setStatus(text('Removal not confirmed. “' + name + '” is still listed.', 'Удаление не подтверждено. Нода «' + name + '» осталась в списке.'), true);
                }
                return setStatus(text('List refreshed. The operation could not be confirmed.', 'Список обновлён. Результат операции не подтверждён.'), true);
            }
            if (action === 'add') {
                if (present) {
                    edit();
                    return setStatus(text('List refreshed. A node with this name already exists.', 'Список обновлён. Нода с таким именем уже есть.'));
                }
                keepInput = true;
                return setStatus(text('List refreshed. Node not added', 'Список обновлён. Нода не добавлена'), true);
            }
            return setStatus(text('List refreshed. Changes were not applied.', 'Список обновлён. Изменения не применены.'), true);
        }
        if (result.error) {
            if (result.error === 'denied') main.hidden = true;
            return setStatus(errors[result.error] || errors.failed, true);
        }
        showInventory(result);
        if (action === 'flag') {
            return setStatus(flag ? text('Flag saved', 'Флаг сохранён') : text('Flag removed', 'Флаг удалён'));
        }
        edit();
        showSuccess(action, result.xray);
    } finally {
        if (!keepInput) {
            source.value = file.value = '';
            source.required = true;
        }
        pending = main.inert = false;
    }
}
file.onchange = () => { source.required = !file.files.length; if (file.files.length) source.value = ''; };
source.oninput = () => { file.value = ''; source.required = true; };
byId('cancel').onclick = () => edit();
byId('no').onclick = () => dialog.close();
form.onsubmit = e => {
    e.preventDefault();
    if (editing) confirmAction(replace, alias.value, () => request('replace', editing));
    else request('add', alias.value);
};
window.addEventListener('pagehide', () => edit());
const ready = JSON.stringify({eventType:'web_app_ready', eventData:{}});
if (window.TelegramWebviewProxy) window.TelegramWebviewProxy.postEvent('web_app_ready', '{}');
else if (window.parent !== window) window.parent.postMessage(ready, 'https://web.telegram.org');
else if (window.external && window.external.notify) window.external.notify(ready);
edit();
request('list');
</script>
</body></html>
