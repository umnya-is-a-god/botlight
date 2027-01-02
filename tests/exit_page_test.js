// Exercise the inline Mini App script with queued server replies, without
// Telegram, real credentials or an Xray restart.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {test} = require('node:test');

const page = fs.readFileSync(__dirname + '/../app/exit_page.php', 'utf8');
const script = page.match(/<script nonce="[^"]*">([\s\S]*?)<\/script>/)[1];
const inventory = (revision, names, xray = 'running') => ({
    revision, xray, nodes: names.map(name => ({name, protocol: 'vless', used: false})),
});

async function openPage(lang, ui = {}) {
    const element = () => ({
        value: '', files: [], children: [], classList: {toggle(key, value) { this[key] = value; }},
        focus() {}, showModal() { this.open = true; }, close() { this.open = false; },
        append(child) { this.children.push(child); },
        replaceChildren(fragment) { this.children = fragment.children; },
    });
    const elements = new Map();
    const get = key => {
        if (!elements.has(key)) elements.set(key, element());
        return elements.get(key);
    };
    get('form').reset = () => { get('source').value = ''; get('file').files = []; };
    const replies = [inventory('r0', [])], sent = [];
    const app = {
        URLSearchParams, AbortController, crypto: require('node:crypto').webcrypto,
        // Run retry delays on the next tick. A completed fetch cancels its timeout.
        setTimeout: fn => setImmediate(fn), clearTimeout: clearImmediate,
        location: {hash: '#tgWebAppData=test', pathname: '/exits'},
        document: {documentElement: {lang}, querySelector: get, getElementById: get,
            createElement: element, createDocumentFragment: element},
        addEventListener() {}, scrollTo() {},
        async fetch(url, options) {
            sent.push(JSON.parse(options.body));
            const reply = replies.shift();
            const result = typeof reply === 'function' ? reply(sent.at(-1)) : reply;
            if (!result) throw new Error('Connection lost');
            return {ok: true, json: async () => result};
        },
    };
    app.window = app.parent = app;
    vm.runInNewContext(script, app);
    await new Promise(resolve => setImmediate(resolve));
    assert.deepEqual(sent.map(r => r.action), ['list']);
    assert.ok(get('save').textContent);
    Object.assign(ui, {get, replies, sent});

    return async (action, name, revision, responses, names, message, expected = {}) => {
        sent.length = 0;
        replies.push(...responses);
        if (action === 'add') get('alias').value = name;
        if (action === 'add' || action === 'edit') get('source').value = 'test import';
        await app.request(action, name);
        assert.deepEqual(sent.map(r => r.action), responses.map((_, i) => i ? 'list' : action));
        assert.equal(sent[0].revision, revision);
        for (const read of sent.slice(1)) assert.ok(!read.input && !read.name);
        const rows = get('nodes').children.filter(row => row.className === 'node');
        assert.deepEqual(rows.map(row => row.children[0].textContent), names.map(n => n + ' · VLESS'));
        assert.equal(get('status').textContent, message);
        if ('error' in expected) assert.equal(get('status').classList.error, expected.error);
        if ('alias' in expected) assert.equal(get('alias').value, expected.alias);
        if ('source' in expected) assert.equal(get('source').value, expected.source);
        return get('refresh').hidden;
    };
}

test('the name field accepts a flag anywhere, keeping the 12 character alias limit', async () => {
    const ui = {};
    await openPage('en', ui);
    const {get, sent, replies} = ui;
    const alias = page.match(/<input id="alias"[^>]+>/)[0];
    for (const value of ['West_123-ABC', '🇩🇪 West_123-ABC', '🇩🇪Frankfurt', 'DE🇩🇪01', 'West 🇩🇪 _123-ABC', 'Frankfurt 🇩🇪']) {
        assert.ok(value.length <= Number(alias.match(/maxlength="(\d+)"/)[1]));
        get('alias').value = value;
        get('source').value = 'test import';
        replies.push(inventory('r1', []));
        await get('form').onsubmit({preventDefault() {}});
        assert.equal(sent.at(-1).name, value);
    }
    const count = sent.length;
    for (const value of ['🎈 Frankfurt', '🇩🇪', '🇩🇪 🇫🇷 F', '🇫🇷 LongerThan012', 'DE🇩0', '1🇩🇪A']) {
        get('alias').value = value;
        get('source').value = 'test import';
        await get('form').onsubmit({preventDefault() {}});
        assert.equal(sent.length, count);
        assert.equal(get('status').classList.error, true);
    }
});

test('edit the flag in the name field of an active node without a separate button or new credentials', async () => {
    const ui = {};
    const run = await openPage('en', ui);
    const {get, sent, replies} = ui;
    const node = (revision, label) => ({revision, nodes:[{name:'Frankfurt', protocol:'vless', label, used:true}]});
    await run('add', '🇩🇪 Frankfurt', 'r0', [{...node('r1', '🇩🇪 Frankfurt'), xray:'running'}], ['🇩🇪 Frankfurt'], 'Node saved');
    assert.equal(sent[0].name, '🇩🇪 Frankfurt');
    const actions = () => get('nodes').children[0].children.at(-1).children;
    assert.deepEqual(actions().map(button => button.textContent), ['Edit']);
    for (const [before, revision, next, display] of [
        ['🇩🇪 Frankfurt','r1','r2','Frankfurt 🇫🇷'], ['Frankfurt 🇫🇷','r2','r3','Frank🇩🇪furt'],
        ['Frank🇩🇪furt','r3','r4','Frankfurt'], ['Frankfurt','r4','r5','🇩🇪Frankfurt'],
    ]) {
        actions()[0].onclick();
        assert.equal(get('heading').textContent, 'Edit · ' + before);
        assert.equal(get('alias').value, before);
        assert.ok(!get('alias').readOnly);
        assert.equal(get('source').required, false);
        assert.equal(get('save').textContent, 'Save');
        get('alias').value = display;
        replies.push(node(next, display === 'Frankfurt' ? undefined : display));
        await get('form').onsubmit({preventDefault() {}});
        assert.ok(!get('dialog').open);
        const {operation, ...body} = sent.at(-1);
        assert.match(operation, /^[0-9a-f]{32}$/);
        assert.deepEqual(body, {action:'edit', name:display, input:'', revision, initData:'test'});
        assert.equal(get('nodes').children[0].children[0].textContent, display + ' · VLESS');
        assert.equal(get('source').required, true);
        assert.equal(get('status').textContent, 'Node saved');
    }
    actions()[0].onclick();
    get('alias').value = '🇳🇱 Amsterdam';
    await get('form').onsubmit({preventDefault() {}});
    assert.equal(get('status').classList.error, true);
    get('cancel').onclick();
    assert.equal(sent.length, 5);
});

test('changing both the label and connection takes one confirmed write', async () => {
    const ui = {};
    const run = await openPage('ru', ui);
    const {get, sent, replies} = ui;
    await run('add', 'de', 'r0', [inventory('r1', ['de'])], ['de'], 'Нода сохранена');
    const actions = get('nodes').children[0].children.at(-1).children;
    assert.deepEqual(actions.map(button => button.textContent), ['Изменить', 'Удалить']);
    actions[0].onclick();
    get('alias').value = 'de 🇩🇪';
    get('source').value = 'new import';
    get('form').onsubmit({preventDefault() {}});
    assert.ok(get('dialog').open);
    assert.equal(sent.length, 1);
    const updated = inventory('r2', ['de']);
    updated.nodes[0].label = 'de 🇩🇪';
    replies.push(updated);
    get('yes').onclick();
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(sent.length, 2);
    const {operation, ...body} = sent[1];
    assert.match(operation, /^[0-9a-f]{32}$/);
    assert.deepEqual(body, {action:'edit', name:'de 🇩🇪', input:'new import', revision:'r1', initData:'test'});
    assert.equal(get('source').value, '');
    assert.equal(get('status').textContent, 'Нода сохранена');
});

test('confirmed changes use the returned list and revision, with warnings only for startup problems', async () => {
    const run = await openPage('ru');
    await run('add', 'de', 'r0', [inventory('r1', ['de'])], ['de'], 'Нода сохранена');
    await run('edit', 'de', 'r1', [inventory('r2', ['de'], 'idle')], ['de'], 'Нода сохранена');
    await run('remove', 'de', 'r2', [inventory('r3', [])], [], 'Нода удалена');
    await run('add', 'it', 'r3', [inventory('r4', ['it'], 'blocked')], ['it'],
        'Нода сохранена. Xray не запустился: запуск заблокирован сетевым фильтром');
    await run('remove', 'it', 'r4', [inventory('r5', [], 'unknown')], [], 'Нода удалена. Запуск Xray не подтверждён');
});

test('a lost edit reply is confirmed only for the same operation, without another import', async () => {
    const ui = {};
    const run = await openPage('en', ui);
    await run('add', 'de', 'r0', [inventory('r1', ['de'])], ['de'], 'Node saved');
    const proof = ({operation}) => ({...inventory('r2', ['de']), confirmed:operation});
    await run('edit', 'de', 'r1', [null, null, proof], ['de'], 'Node saved', {error:false, alias:'', source:''});
    const [write, ...reads] = ui.sent;
    assert.match(write.operation, /^[0-9a-f]{32}$/);
    for (const read of reads) {
        assert.deepEqual(read, {action:'list', operation:write.operation, revision:'r1', initData:'test'});
    }
    await run('edit', 'de', 'r2', [null, {...inventory('r3', ['de']), confirmed:write.operation}], ['de'],
        'List refreshed. The operation could not be confirmed.', {error:true});
    assert.notEqual(ui.sent[0].operation, write.operation);
});

test('a delayed confirmation preserves the startup warning and uses only the operation ID', async () => {
    const ui = {};
    const run = await openPage('ru', ui);
    await run('edit', 'de', 'r0', [null, {error:'failed'}], [], 'Не удалось обновить список нод.', {source:''});
    const operation = ui.sent[0].operation;
    await run('list', '', 'r0', [{...inventory('r1', ['de'], 'blocked'), confirmed:operation}], ['de'],
        'Нода сохранена. Xray не запустился: запуск заблокирован сетевым фильтром', {error:true});
    assert.deepEqual(ui.sent[0], {action:'list', operation, revision:'r0', initData:'test'});
    await run('list', '', 'r1', [inventory('r1', ['de'])], ['de'], '');
    assert.ok(!ui.sent[0].operation);
});

test('stale or unconfirmed replies cause one read and no second write or success message', async () => {
    const run = await openPage('en');
    await run('add', 'de', 'r0', [{error:'stale'}, inventory('r1', ['it'])], ['it'], 'List refreshed. Node not added',
        {alias:'de', source:'test import', error:true});
    await run('add', 'de', 'r1', [{error:'stale'}, inventory('r2', ['de'])], ['de'],
        'List refreshed. A node with this name already exists.', {alias:'', source:'', error:false});
    await run('edit', 'de', 'r2', [null, inventory('r3', ['de'])], ['de'],
        'List refreshed. The operation could not be confirmed.');
    await run('remove', 'de', 'r3', [{error:'offline'}, {revision:'bad', nodes:[null]}], ['de'],
        'Could not refresh the node list.');
    await run('remove', 'de', 'r3', [{error:'failed'}], ['de'], 'Could not apply the configuration.');
});

test('a listed name after a lost add reply clears the form without claiming the write succeeded', async () => {
    const run = await openPage('en');
    await run('add', 'test_22', 'r0', [null, inventory('r1', ['test_22'])], ['test_22'],
        '“test_22” is on the list.', {alias:'', source:'', error:false});
    await run('add', 'test_23', 'r1', [{error:'offline'}, inventory('r1', ['test_22'])], ['test_22'],
        'List refreshed. The operation could not be confirmed.', {alias:'test_23', error:true});
    await run('add', 'test_23', 'r1', [inventory('r2', ['test_22', 'test_23'])], ['test_22', 'test_23'],
        'Node saved', {alias:'', source:'', error:false});
});

test('a delayed manual refresh can reconcile the submitted name', async () => {
    const run = await openPage('ru');
    await run('add', '🇩🇪 de', 'r0', [{error:'offline'}, {error:'failed'}], [],
        'Не удалось обновить список нод.', {alias:'🇩🇪 de', error:true});
    await run('list', '', 'r0', [inventory('r1', ['de'])], ['de'],
        'Нода «🇩🇪 de» есть в списке.', {alias:'', source:'', error:false});
});

test('lost removal and read replies recover without a second removal', async () => {
    const run = await openPage('ru');
    await run('add', 'de', 'r0', [inventory('r1', ['de'])], ['de'], 'Нода сохранена');
    assert.ok(await run('remove', 'de', 'r1', [null, {error:'offline'}, null, inventory('r2', [])], [],
        'Список обновлён. Ноды «de» в нём нет.'));
    await run('add', 'de', 'r2', [inventory('r3', ['de'])], ['de'], 'Нода сохранена');
    await run('remove', 'de', 'r3', [null, inventory('r3', ['de'])], ['de'],
        'Удаление не подтверждено. Нода «de» осталась в списке.');
});

test('outage preserves the last list and revision for manual refresh, denial stops retries', async () => {
    const run = await openPage('en');
    await run('add', 'de', 'r0', [inventory('r1', ['de'])], ['de'], 'Node saved');
    assert.equal(await run('remove', 'de', 'r1', Array(7).fill(null), ['de'], 'Could not refresh the node list.'), false);
    assert.ok(await run('list', '', 'r1', [inventory('r2', [])], [], 'List refreshed. No node named “de” is listed.'));
    await run('add', 'it', 'r2', [null, null, {error:'denied'}], [],
        'Open this screen from the main administrator’s private chat.');
});
