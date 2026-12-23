import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { escapeHtml } from '../public/assets/domain.js';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
const renderDirectory = source.slice(source.indexOf('function renderDirectory('), source.indexOf('\nfunction directoryFailure('));

function setup(extra = {}) {
  const content = { innerHTML: '' };
  const context = { $: () => content, e: escapeHtml, ...extra };
  runInNewContext(renderDirectory, context);
  return { content, context };
}

test('the address book is a separate tab with a department tree and no queue column', () => {
  const nav = dashboard.match(/<nav\b[^>]*class="nav"[^>]*>([\s\S]*?)<\/nav>/)?.[1] || '';
  assert.match(nav, /data-view="directory"[\s\S]*Адресная книга/);
  const start = dashboard.indexOf('<section id="directory-view"');
  assert.ok(start > dashboard.indexOf('class="panel calls-panel"'), 'the address book is not mixed into the journal');
  const section = dashboard.slice(start, dashboard.indexOf('<footer class="page-footer"'));
  assert.match(section, /class="directory-layout"/);
  assert.match(section, /id="directory-body"/);
  assert.match(section, /id="directory-filter"/);
  assert.match(section, /<nav class="panel directory-departments" id="directory-departments"/);
  assert.match(section, /<section class="panel directory-main"/);
  assert.doesNotMatch(section, /<table/);
  assert.doesNotMatch(section, /Очереди/);
  assert.match(section, /callerid эндпоинта PJSIP/);
  assert.match(styles, /#directory-view\{display:grid;gap:var\(--ui-gap\)\}/);
  assert.match(styles, /\.directory-main\{display:grid;gap:var\(--ui-gap\);min-width:0;padding:var\(--ui-pad\)\}/);
  assert.match(styles, /\.directory-cards\{display:grid/);
  assert.match(styles, /\.directory-card\{[^}]*border:1px solid var\(--ui-border\)/);
  assert.match(styles, /\.directory-departments\{display:flex;flex-direction:column/);
});

test('each extension is a card with its name, number and live status', () => {
  const { content, context } = setup();
  const departments = [{ id: 'sales', name: 'Продажи', parent: '' }];
  const extensions = [
    { extension: '1001', name: 'Анна · демо', online: true, departmentId: 'sales' },
    { extension: '1002', name: '1002', online: false, departmentId: 'sales' },
    { extension: '1003', name: 'Пётр · демо', online: null },
    { extension: '1004', name: 'Олег · демо', online: true, channelStatus: 'talking' },
  ];
  assert.equal(context.renderDirectory(extensions, '', false, departments), 4);
  assert.match(content.innerHTML, /directory-card-ready/);
  assert.match(content.innerHTML, /directory-card-busy/);
  assert.match(content.innerHTML, /directory-card-offline/);
  assert.match(content.innerHTML, /directory-card-unknown/);
  assert.match(content.innerHTML, /Анна · демо/);
  assert.match(content.innerHTML, /<span class="directory-card-ext">1001<\/span>/);
  // A number without a callerid name stays visible and says so instead of repeating the digits.
  assert.match(content.innerHTML, /Без подписи/);
  // Statuses are explained on the card title, not by a queue column.
  assert.match(content.innerHTML, /title="Занят"/);
  assert.match(content.innerHTML, /title="Недоступен"/);
  assert.match(content.innerHTML, /title="Состояние неизвестно"/);
  assert.doesNotMatch(content.innerHTML, /Очереди/);
  // A regular visitor or operator sees the department read-only, with no way to change it.
  assert.doesNotMatch(content.innerHTML, /data-assign-card/);
  assert.match(content.innerHTML, /<span class="directory-card-department-readonly" title="Отдел">Продажи<\/span>/);
  assert.match(content.innerHTML, /<span class="directory-card-department-readonly" title="Отдел">Без отдела<\/span>/);
});

test('an administrator assigns a department right on the card', () => {
  const { content, context } = setup({
    account: { user: { admin: true } },
    departmentTree: departments => departments.map(item => ({ ...item, depth: item.parent ? 1 : 0 })),
    departmentIndent: depth => '·'.repeat(depth),
  });
  const departments = [{ id: 'sales', name: 'Продажи', parent: '' }, { id: 'retail', name: 'Розница', parent: 'sales' }];
  const extensions = [{ extension: '1001', name: 'Анна · демо', online: true, departmentId: 'retail' }];
  assert.equal(context.renderDirectory(extensions, '', false, departments, ''), 1);
  assert.match(content.innerHTML, /<select class="directory-card-department" data-assign-card="1001"[^>]*aria-label="Отдел абонента 1001"/);
  assert.doesNotMatch(content.innerHTML, /directory-card-department-readonly/);
  assert.match(content.innerHTML, /<option value="">Без отдела<\/option>/);
  assert.match(content.innerHTML, /<option value="sales">Продажи<\/option>/);
  assert.match(content.innerHTML, /<option value="retail" selected>·Розница<\/option>/);
});

const invalidNumbers = [undefined, null, '', true, 100, ['100'], '1', '123456', '１２', '+12', '12 ', '12\n', '12,25,i', '12" autofocus'];

test('only signed-in users with a valid string extension see callback actions', () => {
  const account = { user: null };
  const { context, content } = setup({ account });
  for (const user of [null, {}, ...invalidNumbers.map(extension => ({ extension }))]) {
    account.user = user;
    context.renderDirectory([{ extension: user?.extension, dialable: true }, { extension: '1001', dialable: true }]);
    assert.doesNotMatch(content.innerHTML, /data-call-extension|directory-card-actions|directory-card-callable/);
  }
  account.user = { extension: '100', role: 'operator', canMonitor: false };
  context.renderDirectory([
    { extension: '100', dialable: true }, { extension: '200', dialable: false },
    ...invalidNumbers.map(extension => ({ extension, dialable: true })),
    { extension: '1000', online: true }, { extension: '01', online: false, dialable: true },
    { extension: '00100', online: true, channelStatus: 'talking' }, { extension: '101', online: null },
  ]);
  const html = content.innerHTML;
  assert.deepEqual([...html.matchAll(/data-call-extension="([^"]*)"/g)].map(match => match[1]), ['1000', '01', '00100', '101']);
  assert.doesNotMatch(html, /data-monitor|data-assign-card| disabled|aria-busy|12" autofocus/);
  assert.equal(html.match(/<\/span><div class="queue-member-actions directory-card-actions">/g).length, 4);
  for (const number of ['1000', '01', '00100', '101']) {
    const tag = html.match(new RegExp(`<button\\b[^>]*data-call-extension="${number}"[^>]*>.*?</button>`))?.[0];
    assert.ok(tag?.includes('type="button"') && tag.includes('class="monitor-button"'));
    for (const attr of ['title', 'aria-label']) assert.ok(tag.includes(`${attr}="Позвонить на номер ${number}"`));
    assert.match(tag, /<svg aria-hidden="true"><use href="#i-phone"\/><\/svg>/);
  }
  assert.match(dashboard, /id="i-phone"/);
  assert.match(styles, /\.directory-card \.monitor-button:focus-visible\{[^}]*outline:2px solid var\(--green\)/);
});

function slice(start, end) {
  const from = source.indexOf(start);
  const to = source.indexOf(end, from);
  assert.ok(from >= 0 && to > from, `Missing app.js section ${start}`);
  return source.slice(from, to);
}

function callDirectory(admin = false) {
  const requests = [], prompts = [], toasts = [];
  const elements = new Map();
  const $ = id => {
    if (!elements.has(id)) elements.set(id, {
      innerHTML: '', value: '', addEventListener(type, handler) { this[type] = handler; },
    });
    return elements.get(id);
  };
  const account = { user: { login: 'alice', name: 'Alice', extension: '010', admin }, csrf: 'session' };
  const context = {
    $, e: escapeHtml, TypeError, document: { querySelectorAll: () => [] },
    account, accountSeq: 1, state: { view: 'directory' }, sectionAllowed: () => true, currentViewAllowed: () => true,
    directoryCallPending: null, directoryFilter: '', directoryDepartmentFilter: '',
    directoryDepartments: [{ id: 'sales', name: 'Sales & <team>' }, { id: 'shop', name: 'Shop', parent: 'sales' }],
    directoryExtensions: [
      { extension: '010', name: 'Alice' },
      { extension: '020', name: '<img src=x> "Bob"', departmentId: 'shop', dialable: true },
      { extension: '030', name: 'Carol', online: false, dialable: true },
    ],
    cabinetData: { extensions: [{ extension: '020', departmentId: 'shop' }] },
    toast: message => toasts.push(message),
    confirm(message) { prompts.push(message); return true; },
    fetch(url, options) {
      return new Promise((resolve, reject) => requests.push({
        url, options, reject,
        reply(status, data) { resolve({ ok: status >= 200 && status < 300, status, json: async () => data }); },
      }));
    },
  };
  runInNewContext([
    renderDirectory,
    slice('function departmentTree(', 'function renderDepartmentParentOptions('),
    slice('function renderAccount()', 'function renderFilterTemplates('),
    slice('async function cabinetPost(', 'function invalidateJournal('),
    slice('async function startDirectoryCall(', 'async function startMonitor('),
    slice("$('directory-filter').oninput", "document.addEventListener('visibilitychange'"),
    'renderAccount();',
  ].join('\n'), context);
  const body = $('directory-body');
  const button = extension => ({ dataset: { callExtension: extension } });
  const start = extension => context.startDirectoryCall(button(extension));
  function checkButtons(numbers, busy = false) {
    const tags = body.innerHTML.match(/<button\b[^>]*>/g) ?? [];
    assert.deepEqual(tags.map(tag => tag.match(/data-call-extension="(\d+)"/)?.[1]), numbers);
    assert.doesNotMatch(body.innerHTML, /\bdirectory-card-(?:name-row|callable)\b/);
    for (const tag of tags) {
      assert.equal(/\bdisabled\b/.test(tag), busy);
      assert.equal(tag.includes('aria-busy="true"'), busy);
    }
  }
  return { $, context, body, account, requests, prompts, toasts, button, start, checkButtons };
}

test('the call action is the last child of the info grid after name, extension and department', () => {
  for (const admin of [false, true]) {
    const { context, body, checkButtons } = callDirectory(admin);
    context.directoryFilter = 'Carol';
    const target = context.directoryExtensions.find(member => member.extension === '030');
    target.dialable = false;
    context.refreshDirectoryView();
    checkButtons([]);
    const original = body.innerHTML;
    const info = '<div class="directory-card-info"><strong class="directory-card-name">Carol</strong>'
      + '<span class="directory-card-ext">030</span>';
    assert.match(original, /^<article class="directory-card directory-card-offline"[^>]*><span class="directory-avatar">/);
    assert.ok(original.includes(`</span>${info}`));
    const department = original.split(info)[1];
    if (admin) {
      assert.match(department, /^<select class="directory-card-department" data-assign-card="030"[^>]*>(?:<option\b[^>]*>[^<]*<\/option>)+<\/select><\/div><\/article>$/);
    } else {
      assert.equal(department, '<span class="directory-card-department-readonly" title="Отдел">Без отдела</span></div></article>');
    }

    target.dialable = true;
    context.refreshDirectoryView();
    checkButtons(['030']);
    const action = /<div class="queue-member-actions directory-card-actions"><button\b[^>]*data-call-extension="030"[^>]*>.*?<\/button><\/div>(?=<\/div><\/article>$)/;
    assert.match(body.innerHTML, action);
    assert.equal(body.innerHTML.replace(action, ''), original, 'The rest of the card is identical with or without the button');
  }
});

test('the second grid column centers the call action across the name and extension only', () => {
  assert.match(styles, /\.directory-card-info\{position:relative;min-width:0;flex:1;display:grid;grid-template-columns:minmax\(0,1fr\) auto;column-gap:var\(--space-2\);gap:2px var\(--space-2\)\}/);
  assert.match(styles, /\.directory-card-info>\.directory-card-name,\.directory-card-info>\.directory-card-ext\{grid-column:1;min-width:0\}/);
  assert.match(styles, /\.directory-card-info>\.directory-card-actions\{grid-column:2;grid-row:1 \/ span 2;align-self:center;justify-self:end\}/);
  assert.match(styles, /\.directory-card \.directory-card-actions\{[^}]*margin:0;flex-shrink:0/);
});

test('the department select and read-only label span both columns below the call button', () => {
  const department = '.directory-card-info>.directory-card-department';
  assert.ok(styles.includes(`${department},${department}-readonly{grid-column:1 / -1;min-width:0}`));
});

test('directory rows size to their content without absolute positioning or reserved button padding', () => {
  assert.doesNotMatch(styles, /\.directory-card-(?:name-row|callable)\b/);
  assert.doesNotMatch(styles, /\.directory-card-info\s*\{[^}]*(?:grid-template-rows|grid-auto-rows|padding-right)\s*:/);
  assert.doesNotMatch(styles, /\.directory-card-(?:info|name|ext|actions)\s*\{[^}]*\b(?:height|block-size)\s*:/);
  assert.doesNotMatch(styles, /\.(?:directory-card-actions|queue-member-actions|monitor-button)\s*\{[^}]*(?:position\s*:\s*(?:absolute|fixed)\b|transform\s*:\s*translate)/);
});

test('a directory refresh removes the call button when a target becomes unavailable for callbacks', () => {
  for (const admin of [false, true]) {
    const { context, checkButtons } = callDirectory(admin);
    checkButtons(['020', '030']);
    context.directoryExtensions[1].dialable = false;
    context.refreshDirectoryView();
    checkButtons(['030']);
  }
});

test('callback buttons require a dialable own card in the full directory, even when filtered', () => {
  for (const admin of [false, true]) {
    const { context, body, checkButtons } = callDirectory(admin);
    const [own, ...others] = context.directoryExtensions;
    context.directoryFilter = 'Bob';
    for (const cards of [others, [{ ...own, dialable: false }, ...others], [{ ...own, extension: '10' }, ...others]]) {
      context.directoryExtensions = cards;
      context.refreshDirectoryView();
      assert.match(body.innerHTML, /Bob/);
      assert.equal(body.innerHTML.includes('data-assign-card="020"'), admin);
      assert.doesNotMatch(body.innerHTML, /directory-card-actions/);
      checkButtons([]);
    }
    // Filtering out the caller's card does not remove it from the server snapshot.
    for (const card of [own, { ...own, dialable: true, online: false }]) {
      context.directoryExtensions = [...others, card];
      context.refreshDirectoryView();
      assert.doesNotMatch(body.innerHTML, /Alice/);
      checkButtons(['020']);
    }
  }
});

test('card actions preserve escaped names, department paths and admin selects through filtering', () => {
  for (const admin of [false, true]) {
    const { $, body, checkButtons } = callDirectory(admin);
    $('directory-departments').onclick({ target: { closest: () => ({ dataset: { directoryDepartment: 'sales' } }) } });
    checkButtons(['020']);
    assert.match(body.innerHTML, /&lt;img src=x&gt; &quot;Bob&quot;/);
    assert.match(body.innerHTML, /Sales &amp; &lt;team&gt;/);
    assert.doesNotMatch(body.innerHTML, /<img|<team>|data-monitor/);
    assert.equal(body.innerHTML.includes('data-assign-card="020"'), admin);
    if (admin) assert.match(body.innerHTML, /value="shop" selected>[^<]*Shop<\/option>/);
    else assert.match(body.innerHTML, /&lt;team&gt; › Shop/);
    for (const value of ['BOB', '020', 'sales', 'Carol']) {
      $('directory-filter').value = value;
      $('directory-filter').oninput();
      checkButtons(value === 'Carol' ? [] : ['020']);
    }
  }
});

test('invalid, self and cancelled calls do not post; confirmation identifies both numbers', async () => {
  const { context, account, start, prompts, requests, toasts, checkButtons } = callDirectory();
  for (const number of [...invalidNumbers, '010']) await start(number);
  for (const user of [null, { extension: '' }, { extension: 10 }]) {
    account.user = user;
    await start('020');
  }
  assert.deepEqual(toasts, Array(3).fill('К кабинету не привязан внутренний номер'));
  assert.deepEqual(prompts, []);
  account.user = { login: 'alice', extension: '010' };
  context.confirm = message => { prompts.push(message); return false; };
  await start('020');
  assert.equal(prompts.length, 1);
  assert.match(prompts[0], /Позвонить абоненту 020\?[\s\S]+ваш номер 010[\s\S]+Ответьте/);
  assert.equal(requests.length, 0);
  assert.equal(context.directoryCallPending, null);
  checkButtons(['020', '030']);
});

test('one target-only POST locks all cards across refreshes and restores them after acceptance', async () => {
  const { context, start, requests, prompts, toasts, checkButtons } = callDirectory();
  const pending = start('020');
  checkButtons(['020', '030'], true);
  const token = context.directoryCallPending;
  assert.deepEqual({ ...token }, { extension: '020', owner: 'alice|session', own: '010' });
  context.renderAccount();
  assert.equal(context.directoryCallPending, token);
  context.directoryFilter = 'Carol';
  context.refreshDirectoryView();
  checkButtons(['030'], true);
  await start('020');
  await start('030');
  assert.equal(requests.length, 1);
  assert.equal(prompts.length, 1);
  const { url, options } = requests[0];
  assert.equal(url, 'cabinet.php');
  assert.equal(options.method, 'POST');
  assert.equal(options.headers['Content-Type'], 'application/json');
  assert.equal(options.headers['X-CSRF-Token'], 'session');
  assert.equal(options.headers['X-CDRViewer'], '1');
  assert.deepEqual(JSON.parse(options.body), { action: 'callExtension', extension: '020' });
  assert.deepEqual(toasts, []);
  requests[0].reply(202, { accepted: true, extension: '020' });
  await pending;
  assert.deepEqual(toasts, ['АТС приняла запрос. Ответьте на вызов на номере 010.']);
  assert.equal(context.directoryCallPending, null);
  checkButtons(['030']);
});

test('unconfirmed calls, API errors, rate limits and connection loss release buttons without retrying', async () => {
  const { context, requests, start, toasts, checkButtons } = callDirectory();
  for (const [status, payload, expected] of [
    [202, { accepted: false }, 'Сервер не подтвердил запуск вызова'],
    [202, { accepted: 1 }, 'Сервер не подтвердил запуск вызова'],
    [503, { error: 'АТС не приняла запрос на вызов' }, 'АТС не приняла запрос на вызов'],
    [429, { code: 'callback_rate_limit', error: 'Повторите через 2 сек.' }, 'Повторите через 2 сек.'],
    [0, null, 'Не удалось подтвердить запуск вызова. Дождитесь звонка перед повторной попыткой.'],
  ]) {
    const before = requests.length;
    const pending = start('030');
    checkButtons(['020', '030'], true);
    if (status) requests[before].reply(status, payload);
    else requests[before].reject(new TypeError('network'));
    await pending;
    assert.equal(requests.length, before + 1);
    assert.deepEqual(toasts.splice(0), [expected]);
    assert.equal(context.directoryCallPending, null);
    checkButtons(['020', '030']);
  }
});

test('reassigning the same account clears pending and isolates a new call from late replies', async () => {
  for (const status of [202, 503]) {
    const { account, context, requests, start, toasts, checkButtons } = callDirectory();
    const first = start('020');
    checkButtons(['020', '030'], true);
    account.user.extension = '030';
    context.renderAccount();
    assert.equal(context.directoryCallPending, null);
    checkButtons(['010', '020']);
    const next = start('020');
    const current = context.directoryCallPending;
    assert.deepEqual({ ...current }, { extension: '020', owner: 'alice|session', own: '030' });
    requests[0].reply(status, status === 202 ? { accepted: true } : { error: 'Ошибка старого вызова' });
    await first;
    assert.deepEqual(toasts, []);
    assert.equal(context.directoryCallPending, current);
    checkButtons(['010', '020'], true);
    requests[1].reply(202, { accepted: true });
    await next;
    assert.deepEqual(toasts, ['АТС приняла запрос. Ответьте на вызов на номере 030.']);
    assert.equal(context.directoryCallPending, null);
    checkButtons(['010', '020']);
  }
});

test('an accepted call cannot prompt for an old extension even before renderAccount runs', async () => {
  const { account, context, requests, start, toasts, checkButtons } = callDirectory();
  const first = start('020');
  account.user.extension = '030';
  requests[0].reply(202, { accepted: true });
  await first;
  assert.deepEqual(toasts, []);
  assert.equal(context.directoryCallPending, null);
  checkButtons(['010', '020']);
});

for (const change of ['login', 'csrf', 'logout']) {
  test(`a ${change} change clears pending and late responses cannot affect the next session`, async () => {
    const { account, context, requests, start, toasts, checkButtons } = callDirectory();
    const first = start('020');
    context.accountSeq++;
    if (change === 'logout') account.user = null;
    else if (change === 'csrf') account.csrf = 'next';
    else account.user = { login: 'carol', extension: '030' };
    context.renderAccount();
    assert.equal(context.directoryCallPending, null);
    checkButtons(change === 'logout' ? [] : change === 'csrf' ? ['020', '030'] : ['010', '020']);
    if (!account.user) {
      requests[0].reject(new TypeError('network'));
      await first;
      assert.deepEqual(toasts, []);
      checkButtons([]);
      return;
    }
    const next = start('020');
    const current = context.directoryCallPending;
    assert.equal(current.owner, `${account.user.login}|${account.csrf}`);
    if (change === 'csrf') requests[0].reply(401, { error: 'Старый сеанс завершён' });
    else requests[0].reply(202, { accepted: true });
    await first;
    assert.equal(context.directoryCallPending, current);
    assert.equal(account.user.login, change === 'csrf' ? 'alice' : 'carol');
    assert.equal(account.csrf, change === 'csrf' ? 'next' : 'session');
    assert.deepEqual(toasts, []);
    checkButtons(change === 'csrf' ? ['020', '030'] : ['010', '020'], true);
    requests[1].reply(202, { accepted: true });
    await next;
    assert.deepEqual(toasts, [`АТС приняла запрос. Ответьте на вызов на номере ${account.user.extension}.`]);
    assert.equal(context.directoryCallPending, null);
  });
}

test('delegated SVG clicks start calls, while select changes only assign departments', async () => {
  const { context, body, button, requests, prompts, checkButtons } = callDirectory(true);
  const select = { value: 'sales', dataset: { assignCard: '020' },
    closest(selector) { return selector === '[data-assign-card]' ? this : null; } };
  body.click({ target: select });
  const phone = button('020');
  const icon = tagName => ({ tagName, closest: selector => selector === 'button[data-call-extension]' ? phone : null });
  phone.disabled = true;
  body.click({ target: icon('use') });
  assert.equal(requests.length, 0);
  assert.equal(prompts.length, 0);
  const assignment = body.change({ target: select });
  assert.equal(select.disabled, true);
  assert.deepEqual(JSON.parse(requests[0].options.body), { action: 'assignDepartment', extension: '020', departmentId: 'sales' });
  requests[0].reply(200, {});
  await assignment;
  assert.equal(context.cabinetData.extensions[0].departmentId, 'sales');
  assert.match(body.innerHTML, /data-assign-card="020"[^<]*>.*?value="sales" selected/);
  assert.equal(prompts.length, 0);
  phone.disabled = false;
  for (const tag of ['use', 'svg']) {
    body.click({ target: icon(tag) });
    assert.deepEqual(JSON.parse(requests.at(-1).options.body), { action: 'callExtension', extension: '020' });
    checkButtons(['020', '030'], true);
    requests.at(-1).reply(202, { accepted: true });
    await new Promise(resolve => setImmediate(resolve));
    checkButtons(['020', '030']);
  }
  assert.equal(requests.length, 3);
  assert.equal(prompts.length, 2);
});

test('the department chips narrow the book to a department and its sub-departments', () => {
  const { content, context } = setup();
  const departments = [
    { id: 'sales', name: 'Продажи', parent: '' },
    { id: 'retail', name: 'Розница', parent: 'sales' },
    { id: 'service', name: 'Сервис', parent: '' },
  ];
  const extensions = [
    { extension: '1001', name: 'Анна · демо', online: true, departmentId: 'retail' },
    { extension: '1002', name: 'Ольга · демо', online: true, departmentId: 'sales' },
    { extension: '2000', name: 'Пётр · демо', online: true, departmentId: 'service' },
    { extension: '3000', name: 'Иван · демо', online: false },
  ];
  // The root shows every extension.
  assert.equal(context.renderDirectory(extensions, '', false, departments, ''), 4);
  // A parent department includes its own and its nested members, but not siblings.
  assert.equal(context.renderDirectory(extensions, '', false, departments, 'sales'), 2);
  assert.ok(content.innerHTML.includes('Анна · демо') && content.innerHTML.includes('Ольга · демо'));
  assert.ok(!content.innerHTML.includes('Пётр · демо') && !content.innerHTML.includes('Иван · демо'));
  // A leaf shows only its own members.
  assert.equal(context.renderDirectory(extensions, '', false, departments, 'retail'), 1);
  assert.ok(content.innerHTML.includes('Анна · демо') && !content.innerHTML.includes('Ольга · демо'));
});

test('the book can show only extensions without a department', () => {
  const { content, context } = setup();
  const departments = [{ id: 'sales', name: 'Продажи', parent: '' }];
  const extensions = [
    { extension: '1001', name: 'Анна · демо', departmentId: 'sales' },
    { extension: '1002', name: 'Пётр · демо' },
  ];
  assert.equal(context.renderDirectory(extensions, '', false, departments, 'none'), 1);
  assert.ok(content.innerHTML.includes('Пётр · демо') && !content.innerHTML.includes('Анна · демо'));
  assert.equal(context.renderDirectory([], '', false, departments, 'none'), 0);
  assert.match(content.innerHTML, /Нет абонентов без отдела/);
});

test('the address book filters by name and number and explains an empty result', () => {
  const { content, context } = setup();
  const extensions = [
    { extension: '1001', name: 'Анна · демо', online: true },
    { extension: '1002', name: 'Пётр · демо', online: true },
  ];
  assert.equal(context.renderDirectory(extensions, 'пётр'), 1);
  assert.ok(content.innerHTML.includes('Пётр · демо') && !content.innerHTML.includes('Анна · демо'));
  assert.equal(context.renderDirectory(extensions, '1001'), 1);
  assert.ok(content.innerHTML.includes('Анна · демо'));
  assert.equal(context.renderDirectory(extensions, '999', true), 0);
  assert.match(content.innerHTML, /По фильтру никого не найдено/);
  assert.equal(context.renderDirectory([], ''), 0);
  assert.match(content.innerHTML, /Абоненты не найдены в Asterisk/);
});

test('the department tree covers the root and every nested department with counts and depth', () => {
  const code = source.slice(source.indexOf('function renderDirectoryDepartments('), source.indexOf('\nfunction directoryFailure('));
  const content = { innerHTML: '' };
  const context = {
    $: id => ({ 'directory-departments': content }[id]),
    e: escapeHtml,
    departmentTree: departments => {
      const byParent = new Map();
      departments.forEach(item => {
        const parent = item.parent || '';
        if (!byParent.has(parent)) byParent.set(parent, []);
        byParent.get(parent).push(item);
      });
      const ordered = [];
      const walk = (parent, depth) => (byParent.get(parent) || []).forEach(item => { ordered.push({ ...item, depth }); walk(item.id, depth + 1); });
      walk('', 0);
      return ordered;
    },
  };
  runInNewContext(`${code}\nrenderDirectoryDepartments([{ id: 'sales', name: 'Продажи', parent: '' }, { id: 'retail', name: 'Розница', parent: 'sales' }], '', [{ extension: '1001', departmentId: 'retail' }, { extension: '1002', departmentId: 'sales' }, { extension: '1003' }]);`, context);
  assert.match(content.innerHTML, /data-directory-department="" data-depth="0"[^>]*aria-pressed="true"><span class="directory-department-name">Все абоненты<\/span><span class="directory-department-count">3<\/span>/);
  assert.match(content.innerHTML, /data-directory-department="sales" data-depth="0"[^>]*><span class="directory-department-name">Продажи<\/span><span class="directory-department-count">1<\/span>/);
  assert.match(content.innerHTML, /class="directory-department nested"[^>]*data-directory-department="retail" data-depth="1"[^>]*><span class="directory-department-name">Розница<\/span><span class="directory-department-count">1<\/span>/);
  // The unassigned inbox sits right below the root and counts the extensions without a department.
  assert.match(content.innerHTML, /data-directory-department="none" data-depth="0"[^>]*><span class="directory-department-name">Без отдела<\/span><span class="directory-department-count">1<\/span>/);
  assert.match(content.innerHTML, /data-depth="1"/);
  assert.match(styles, /\.directory-department\[data-depth="1"\]\{--department-depth:1\}/);
  assert.match(content.innerHTML, /active/);
  // Nesting is drawn by the indented row and the tree guide, not by invisible non-breaking spaces.
  assert.match(styles, /\.directory-department\.nested::before\{content:"└"/);
  assert.match(styles, /padding:0 var\(--space-2\) 0 calc\(var\(--space-2\) \+ var\(--department-depth,0\) \* var\(--space-4\)\)/);
});
