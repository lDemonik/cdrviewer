import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { duration, periodDates } from '../public/assets/domain.js';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
const renderAccount = source.slice(source.indexOf('function renderAccount()'), source.indexOf('\nfunction renderFilterTemplates('));

test('user management is inside the personal cabinet and the users tab is gone', () => {
  const nav = dashboard.match(/<nav\b[^>]*class="nav"[^>]*>([\s\S]*?)<\/nav>/)?.[1] || '';
  assert.ok(nav.includes('data-view="cabinet"'));
  assert.doesNotMatch(nav, /data-view="users"|id="nav-users"/);
  assert.doesNotMatch(dashboard, /id="users-view"|<symbol id="i-user-settings"/);
  assert.ok(dashboard.includes('./assets/app.js?v='));

  const cabinetStart = dashboard.indexOf('<section id="cabinet-view"');
  const adminPanel = dashboard.indexOf('id="cabinet-admin"');
  const statsPanel = dashboard.indexOf('id="cabinet-stats"');
  const callsPanel = dashboard.indexOf('class="panel calls-panel"');
  assert.ok(cabinetStart >= 0 && cabinetStart < adminPanel && adminPanel < statsPanel && statsPanel < callsPanel);
  assert.ok(dashboard.slice(cabinetStart, statsPanel).includes('id="admin-users"'));
  assert.match(dashboard, /привязка учётной записи к номеру Asterisk/);
  assert.match(dashboard, /<option value="operator">Оператор<\/option>/);
  assert.match(dashboard, /<option value="supervisor">Руководитель смены<\/option>/);
  assert.match(dashboard, /<option value="admin">Администратор<\/option>/);
  assert.match(dashboard, /<button class="button" type="button" id="user-cancel" hidden>Отменить<\/button>/);
  assert.doesNotMatch(dashboard, /Управление пользователями/);
});

test('the personal cabinet is available to administrators and operators', () => {
  const navCabinet = { hidden: true };
  const saveTemplate = { hidden: true };
  const label = { textContent: '' };
  const button = { title: '' };
  const elements = {
    'nav-cabinet': navCabinet,
    'save-filter-template': saveTemplate,
    'account-label': label,
    'account-button': button,
  };
  const redirects = [];
  const context = {
    account: { user: { admin: true, name: 'Admin', login: 'admin' }, access: {} },
    booted: true,
    state: { view: 'cabinet' },
    $: id => elements[id],
    document: { querySelectorAll: () => [] },
    sectionAllowed: view => view === 'cabinet' ? Boolean(context.account.user) : true,
    currentViewAllowed: view => view === 'cabinet' ? Boolean(context.account.user) : true,
    fallbackView: () => 'calls',
    setView: view => redirects.push(view),
  };
  runInNewContext(`${renderAccount}\nrenderAccount();`, context);
  assert.equal(navCabinet.hidden, false);
  assert.equal(saveTemplate.hidden, false);
  assert.equal(label.textContent, 'Выйти · Admin');
  assert.deepEqual(redirects, []);

  context.account.user.admin = false;
  runInNewContext(`${renderAccount}\nrenderAccount();`, context);
  assert.equal(navCabinet.hidden, false);
  assert.deepEqual(redirects, []);

  context.account.user = null;
  redirects.length = 0;
  runInNewContext(`${renderAccount}\nrenderAccount();`, context);
  assert.equal(navCabinet.hidden, true);
  assert.deepEqual(redirects, ['calls']);
});

test('cabinet connection errors keep the admin panel on the cabinet polling cycle', async () => {
  const loadCabinet = source.slice(source.indexOf('async function loadCabinet()'), source.indexOf('\nfunction stopCabinet('));
  const error = { hidden: true, textContent: '' };
  const updated = { textContent: '' };
  const delays = [];
  const context = {
    state: { view: 'cabinet' },
    account: { user: { admin: true } },
    document: { hidden: false },
    cabinetTimer: null,
    cabinetController: null, cabinetSeq: 0, accountSeq: 0,
    validUserPayload: () => true, validAccessMap: () => true, clearCabinetState: () => {},
    $: id => ({ 'cabinet-error': error, 'cabinet-updated': updated }[id]),
    AbortController,
    TypeError,
    clearTimeout: () => {},
    setTimeout: (_, delay) => { delays.push(delay); return 1; },
    fetch: async () => { throw new TypeError('Network error'); },
  };
  await runInNewContext(`${loadCabinet}\nloadCabinet();`, context);
  assert.equal(error.hidden, false);
  assert.match(error.textContent, /Нет связи с сервером/);
  assert.match(error.textContent, /Повторим подключение автоматически/);
  assert.deepEqual(delays, [7000, 5000]);
});

test('cabinet contains admin management before its period controls and statistics cards', () => {
  const cabinetStart = dashboard.indexOf('<section id="cabinet-view"');
  const callsStart = dashboard.indexOf('class="panel calls-panel"');
  const cabinet = dashboard.slice(cabinetStart, callsStart);
  assert.match(cabinet, /id="cabinet-admin"/);
  assert.match(cabinet, /id="cabinet-stats"/);
  assert.match(cabinet, /id="admin-users"/);
  assert.match(cabinet, /id="cabinet-stats-dates"/);
  assert.doesNotMatch(cabinet, />Показать</);
  assert.match(cabinet, /data-cabinet-period="yesterday"/);
  assert.match(cabinet, /data-cabinet-period="today"/);
  assert.match(cabinet, /data-cabinet-period="week"/);
  assert.match(cabinet, /data-cabinet-period="month"/);
  assert.match(cabinet, /id="cabinet-stats-from"/);
  assert.match(cabinet, /id="cabinet-stats-to"/);
  assert.match(cabinet, /id="cabinet-metric-total"/);
  assert.match(cabinet, /id="cabinet-metric-answered"/);
  assert.match(cabinet, /id="cabinet-metric-missed"/);
  assert.match(cabinet, /id="cabinet-metric-talk"/);
  assert.match(cabinet, /id="cabinet-metric-average"/);
  assert.doesNotMatch(cabinet, /Звонки, в которых вы были сотрудником/);
});

test('cabinet uses shared outer and inner spacing variables', () => {
  assert.match(dashboard, /\.\/assets\/styles\.css\?v=/);
  assert.ok(styles.includes('--ui-gap:var(--space-3)'));
  assert.ok(styles.includes('--ui-pad:var(--space-3)'));
  assert.ok(styles.includes('--ui-control-gap:var(--space-2)'));
  assert.ok(styles.includes('--cabinet-gap:var(--ui-gap)'));
  assert.ok(styles.includes('--cabinet-pad:var(--ui-pad)'));
  assert.match(styles, /#cabinet-view\{display:grid;gap:var\(--cabinet-gap\)\}/);
  assert.match(styles, /\.cabinet-grid\{[^}]*gap:var\(--cabinet-gap\)/);
  assert.match(styles, /\.cabinet-metrics\{[^}]*gap:var\(--cabinet-gap\)/);
  assert.match(styles, /#cabinet-view \.queue-heading[^{]*\{padding:var\(--cabinet-pad\)\}/);
  // Queue tiles keep the compact analytics padding; only the panel text uses the cabinet step.
  assert.doesNotMatch(styles, /#cabinet-view \.queue[^{]*\.queue-members/, 'the member list stays as dense as in the analytics widget');
  assert.doesNotMatch(styles, /#cabinet-view \.queue[^{]*\.queue-summary/, 'the tile header stays as dense as in the analytics widget');
  assert.match(styles, /\.cabinet-stats \.panel-heading\{padding:var\(--cabinet-pad\) var\(--cabinet-pad\) 0\}/);
  assert.match(styles, /\.cabinet-stats-toolbar\{[^}]*padding:0 var\(--cabinet-pad\)/);
  // The admin table now shares the dense row of the journal and the address book.
  assert.match(styles, /\.admin-table td\{height:var\(--ui-button-height\);padding:var\(--space-1\) var\(--ui-pad\)/);
  assert.match(styles, /\.user-form\{[^}]*padding:var\(--cabinet-pad\)/);
  assert.doesNotMatch(styles, /\.cabinet-stats\{margin-top/);
});

test('cabinet statistics apply immediately from periods and dates', () => {
  const bindings = source.slice(source.indexOf("document.querySelectorAll('[data-cabinet-period]').forEach(button => button.onclick"), source.indexOf("\n$('profile-content').onclick"));
  const calls = [];
  const buttons = ['yesterday', 'today'].map(period => {
    const classes = new Set(['selected']), attrs = {};
    return {
      dataset: { cabinetPeriod: period }, classes, attrs,
      classList: { remove: name => classes.delete(name) },
      setAttribute: (name, value) => { attrs[name] = value; },
    };
  });
  const form = {};
  const dates = { 'cabinet-stats-from': {}, 'cabinet-stats-to': {} };
  const context = {
    document: { querySelectorAll: selector => selector === '[data-cabinet-period]' ? buttons : [] },
    $: id => id === 'cabinet-stats-dates' ? form : dates[id],
    setCabinetStatsPeriod: period => calls.push(['period', period]),
    loadCabinetStats: () => calls.push(['load']),
  };
  runInNewContext(bindings, context);

  buttons[0].onclick();
  assert.deepEqual(calls, [['period', 'yesterday'], ['load']]);

  calls.length = 0;
  dates['cabinet-stats-from'].onchange();
  assert.deepEqual(calls, [['load']]);
  assert.equal(buttons[0].attrs['aria-pressed'], 'false');
  assert.equal(buttons[0].classes.has('selected'), false);

  let prevented = false;
  calls.length = 0;
  form.onsubmit({ preventDefault: () => { prevented = true; } });
  assert.equal(prevented, true);
  assert.deepEqual(calls, [['load']]);
});

test('cabinet statistics render summary and period labels', () => {
  const renderCabinetStats = source.slice(source.indexOf('function renderCabinetStats()'), source.indexOf('\nfunction renderQueues('));
  const elements = {
    'cabinet-metric-total': { textContent: '' },
    'cabinet-metric-answered': { textContent: '' },
    'cabinet-metric-missed': { textContent: '' },
    'cabinet-metric-talk': { textContent: '' },
    'cabinet-metric-average': { textContent: '', title: '' },
    'cabinet-answered-percent': { textContent: '' },
    'cabinet-missed-percent': { textContent: '' },
    'cabinet-stats-period': { textContent: '' },
  };
  const context = {
    cabinetStats: { summary: { total: 4, answered: 3, missed: 1, talk: 180, average: 60, unknownTalk: 0 }, period: { from: '2026-11-04', to: '2026-11-05' } },
    EMPTY_SUMMARY: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 },
    duration,
    $: id => elements[id],
  };
  runInNewContext(`${renderCabinetStats}\nrenderCabinetStats();`, context);
  assert.equal(elements['cabinet-metric-total'].textContent, 4);
  assert.equal(elements['cabinet-metric-answered'].textContent, 3);
  assert.equal(elements['cabinet-metric-missed'].textContent, 1);
  assert.equal(elements['cabinet-metric-talk'].textContent, '03:00');
  assert.equal(elements['cabinet-metric-average'].textContent, '01:00');
  assert.equal(elements['cabinet-answered-percent'].textContent, '75%');
  assert.equal(elements['cabinet-missed-percent'].textContent, '25%');
  assert.equal(elements['cabinet-stats-period'].textContent, 'Период: 2026-11-04 — 2026-11-05');
});

test('cabinet statistics load only the signed-in extension period', async () => {
  const loadCabinetStats = source.slice(source.indexOf('async function loadCabinetStats()'), source.indexOf('\nfunction renderCabinetStats('));
  const renderCabinetStats = source.slice(source.indexOf('function renderCabinetStats()'), source.indexOf('\nfunction renderQueues('));
  const requests = [];
  const error = { hidden: true, textContent: '' };
  const elements = {
    'cabinet-stats-from': { value: '2026-11-04' },
    'cabinet-stats-to': { value: '2026-11-05' },
    'cabinet-stats-error': error,
    'cabinet-metric-total': { textContent: '' },
    'cabinet-metric-answered': { textContent: '' },
    'cabinet-metric-missed': { textContent: '' },
    'cabinet-metric-talk': { textContent: '' },
    'cabinet-metric-average': { textContent: '', title: '' },
    'cabinet-answered-percent': { textContent: '' },
    'cabinet-missed-percent': { textContent: '' },
    'cabinet-stats-period': { textContent: '' },
  };
  const context = {
    account: { user: { extension: '1001' } },
    cabinetStats: null,
    cabinetStatsToken: 0,
    EMPTY_CABINET_STATS: { summary: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 }, period: null },
    EMPTY_SUMMARY: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 },
    duration,
    URLSearchParams,
    $: id => elements[id],
    fetch: async url => { requests.push(url); return { ok: true, json: async () => ({ summary: { total: 1, answered: 1, missed: 0, talk: 10, average: 10, unknownTalk: 0 }, period: { from: '2026-11-04', to: '2026-11-05' } }) }; },
  };
  await runInNewContext(`${loadCabinetStats}\n${renderCabinetStats}\nloadCabinetStats();`, context);
  assert.equal(requests.length, 1);
  assert.match(requests[0], /stats=1/);
  assert.match(requests[0], /from=2026-11-04/);
  assert.match(requests[0], /to=2026-11-05/);
  assert.equal(context.cabinetStats.summary.total, 1);
  assert.equal(error.hidden, true);
});

test('admin panel renders for administrators and stays hidden for operators', () => {
  const renderAdmin = source.slice(source.indexOf('function renderAdmin(data)'), source.indexOf('\nfunction fillExtensions('));
  const adminPanel = { hidden: true };
  const usersBody = { innerHTML: '' };
  const userForm = { contains: () => false };
  const extensionSelect = { value: '' };
  const elements = {
    'cabinet-admin': adminPanel,
    'admin-users': usersBody,
    'user-form': userForm,
    'user-extension': extensionSelect,
  };
  const context = {
    cabinetUsersKey: '',
    document: { activeElement: null },
    e: value => String(value),
    fillExtensions: () => {},
    $: id => elements[id],
  };
  runInNewContext(`${renderAdmin}\nrenderAdmin({ user: { admin: true }, users: [{ login: 'admin', name: 'Администратор', extension: '', admin: true, role: 'admin' }, { login: 'op1', name: 'Operator', extension: '1001', admin: false, role: 'operator' }, { login: 'boss', name: 'Boss', extension: '', admin: true, role: 'admin' }], extensions: [{ extension: '1001', name: 'Operator' }] });`, context);
  assert.equal(adminPanel.hidden, false);
  assert.match(usersBody.innerHTML, /op1/);
  assert.match(usersBody.innerHTML, /Изменить/);
  assert.match(usersBody.innerHTML, /Администратор/);
  assert.match(usersBody.innerHTML, /data-delete-user="op1"/);
  assert.match(usersBody.innerHTML, /data-delete-user="boss"/);
  assert.doesNotMatch(usersBody.innerHTML, /data-delete-user="admin"/);

  usersBody.innerHTML = '';
  runInNewContext(`${renderAdmin}\nrenderAdmin({ user: { admin: false }, users: [], extensions: [] });`, context);
  assert.equal(adminPanel.hidden, true);
  assert.equal(usersBody.innerHTML, '');
});

test('the department panel renders a nested tree and leaves assignments to the address book', () => {
  const departmentCode = source.slice(source.indexOf('function departmentTree('), source.indexOf('\nfunction renderAdmin('));
  const open = (data) => {
    const elements = {
      'department-admin': { hidden: true },
      'department-list': { innerHTML: '' },
      'department-parent': { innerHTML: '', value: '', contains: () => false },
      'department-form': { dataset: { id: '', parent: '' } },
    };
    const context = {
      cabinetData: null,
      departmentAdminKey: '',
      document: { activeElement: null },
      $: id => elements[id],
      e: value => String(value),
    };
    runInNewContext(`${departmentCode}\nrenderDepartmentAdmin(${JSON.stringify(data)});`, context);
    return elements;
  };
  const admin = open({ user: { admin: true }, departments: [{ id: 'sales', name: 'Продажи', parent: '' }, { id: 'retail', name: 'Розница', parent: 'sales' }], extensions: [{ extension: '1001', name: 'Анна · демо', departmentId: 'retail' }] });
  assert.equal(admin['department-admin'].hidden, false);
  assert.match(admin['department-list'].innerHTML, /Продажи/);
  assert.match(admin['department-list'].innerHTML, /Розница/);
  assert.match(admin['department-list'].innerHTML, /data-edit-department="retail"/);
  assert.match(admin['department-list'].innerHTML, /data-delete-department="retail"/);
  assert.match(admin['department-list'].innerHTML, /data-depth="1"/);
  assert.match(styles, /\.department-name-cell\[data-depth="1"\]\{padding-left:28px\}/);
  // The long assignment table moved to the address book; the cabinet keeps only the department tree.
  assert.doesNotMatch(dashboard, /department-assignments/);
  // An operator never sees the panel.
  const operator = open({ user: { admin: false }, departments: [], extensions: [] });
  assert.equal(operator['department-admin'].hidden, true);
  assert.equal(operator['department-list'].innerHTML, '');
});

test('the account editor keeps fields compact and role help outside the label and layout', () => {
  const form = dashboard.match(/<form id="user-form"[\s\S]*?<\/form>/)[0];
  assert.doesNotMatch(form, /\sstyle=/);
  assert.match(form, /<label for="user-role">Роль<\/label>/);
  assert.match(form, /<select name="role" id="user-role" aria-describedby="user-role-hint">/);
  assert.match(form, /<button type="button"[^>]+id="user-role-help"[^>]+aria-controls="user-role-hint" aria-expanded="false"/);
  assert.match(form, /id="user-role-hint" role="tooltip" aria-live="polite" hidden/);
  const row = form.slice(0, form.indexOf('<fieldset id="user-journal-access"'));
  assert.match(row, /<strong id="user-form-title">Новая учётная запись<\/strong>/);
  assert.deepEqual([...row.matchAll(/<(?:input|select) name="(\w+)"/g)].map(match => match[1]),
    ['login', 'name', 'extension', 'role', 'password']);
  assert.match(row, /name="password"[\s\S]*class="user-actions">\s*<button [^>]*type="submit">Сохранить<\/button>[\s\S]*id="user-cancel" hidden/);
  assert.match(styles, /#user-form\{display:grid;grid-template-columns:minmax\(0,1fr\);max-width:1104px/);
  assert.match(styles, /@container \(min-width:432px\)\{\s*#user-form\{grid-template-columns:repeat\(2,minmax\(0,240px\)\)/);
  assert.match(styles, /@container \(min-width:928px\)\{\s*#user-form\{grid-template-columns:repeat\(2,minmax\(0,150px\)\) minmax\(0,190px\) 196px 166px max-content\}/);
  assert.match(styles, /\.user-form>strong,\.user-form>\.queue-error\{[^}]*grid-column:1\/-1/);
  assert.match(styles, /\.role-hint\{position:absolute;/);
  assert.match(styles, /\.role-hint\{left:auto;right:0;width:272px\}/);
});

test('the cabinet form maps every role, dismisses help and locks the built-in administrator', () => {
  const resetUserForm = source.slice(source.indexOf('function resetUserForm('), source.indexOf('\nfunction renderCabinet('));
  const form = {
    dataset: {}, reset() {},
    elements: { login: {}, name: {}, role: {}, password: {} },
  };
  const events = {}, attrs = {}, scroll = [];
  const help = { setAttribute: (name, value) => { attrs[name] = value; } };
  const hint = { getBoundingClientRect: () => ({ top: -1 }), scrollIntoView: options => scroll.push(options.block) };
  const elements = {
    'user-form': form,
    'user-error': { hidden: true },
    'user-form-title': { textContent: '' },
    'user-password-label': { textContent: '' },
    'user-cancel': { hidden: true },
    'user-role-field': { contains: target => [form.elements.role, help, hint].includes(target) },
    'user-role-hint': hint,
    'user-role-help': help,
  };
  const context = { $: id => elements[id], fillExtensions: () => {},
    document: { addEventListener: (type, handler) => { events[type] = handler; } } };
  runInNewContext(`${resetUserForm}\nbindRoleHint();`, context);
  const open = context.resetUserForm;
  assert.equal(hint.hidden, true);

  open({ login: 'boss', name: 'Boss', extension: '', role: 'admin', admin: true });
  assert.equal(form.elements.role.value, 'admin');
  assert.equal(form.elements.role.disabled, false);
  assert.equal(hint.textContent, 'Полные права системы.');

  open({ login: 'admin', name: 'Администратор', extension: '', role: 'admin', admin: true });
  assert.equal(form.elements.role.value, 'admin');
  assert.equal(form.elements.role.disabled, true);
  help.onclick();
  assert.equal(hint.hidden, false);
  assert.equal(attrs['aria-expanded'], 'true');

  open({ login: 'lead', name: 'Lead', extension: '', role: 'supervisor', admin: false });
  assert.equal(form.elements.role.value, 'supervisor');
  assert.equal(form.elements.role.disabled, false);
  assert.equal(hint.hidden, true);
  assert.equal(attrs['aria-expanded'], 'false');
  assert.equal(hint.textContent, 'Дополнительно прослушивание (ChanSpy) и подсказки сотруднику (whisper) в разрешённой области.');

  open(null);
  assert.equal(form.elements.role.value, 'operator');
  assert.equal(form.elements.role.disabled, false);
  assert.equal(hint.textContent, 'Обычный пользователь с выданными правами.');
  form.elements.role.value = 'supervisor';
  form.elements.role.onchange();
  assert.equal(hint.hidden, false);
  assert.match(hint.textContent, /^Дополнительно .*ChanSpy.*whisper/);
  assert.deepEqual(scroll, ['nearest', 'nearest']);
  events.click({ target: form.elements.role });
  assert.equal(hint.hidden, false);
  events.keydown({ key: 'Escape' });
  assert.equal(hint.hidden, true);
  help.onclick();
  events.focusin({ target: form.elements.password });
  assert.equal(hint.hidden, true);
  help.onclick();
  events.click({ target: form });
  assert.equal(hint.hidden, true);
  help.onclick();
  form.elements.role.onpointerdown();
  assert.equal(hint.hidden, true);
  help.onclick();
  help.onclick();
  assert.equal(hint.hidden, true);
});

test('renderCabinet hides personal blocks for administrators and keeps statistics for operators', () => {
  const renderCabinet = source.slice(source.indexOf('function renderCabinet()'), source.indexOf('\nasync function loadCabinet('));
  const calls = [];
  const elements = {
    'cabinet-grid': { hidden: false },
    'profile-content': { innerHTML: '' },
    'cabinet-queue': { innerHTML: '' },
    'cabinet-stats': { hidden: true },
  };
  const context = {
    cabinetData: { user: { admin: true, extension: '1001' }, queues: [] },
    queueStatusFilter: '',
    liveFiltered: () => ({ queues: [] }),
    renderProfile: () => '',
    renderAdmin: data => calls.push(['admin', data.user.admin]),
    renderAccessAdmin: data => calls.push(['access', data.user.admin]),
    renderDepartmentAdmin: data => calls.push(['departments', data.user.admin]),
    renderQueues: () => calls.push(['queues']),
    renderCabinetStats: () => calls.push(['stats']),
    e: value => String(value),
    $: id => elements[id],
  };
  runInNewContext(`${renderCabinet}\nrenderCabinet();`, context);
  assert.equal(elements['cabinet-grid'].hidden, true);
  assert.equal(elements['cabinet-stats'].hidden, true);
  assert.equal(elements['profile-content'].innerHTML, '');
  assert.equal(elements['cabinet-queue'].innerHTML, '');
  assert.deepEqual(calls, [['admin', true], ['access', true], ['departments', true]]);

  calls.length = 0;
  elements['cabinet-stats'].hidden = true;
  context.cabinetData.user.admin = false;
  runInNewContext(`${renderCabinet}\nrenderCabinet();`, context);
  assert.equal(elements['cabinet-grid'].hidden, false);
  assert.equal(elements['cabinet-stats'].hidden, false);
  assert.deepEqual(calls, [['admin', false], ['access', false], ['departments', false], ['stats']]);
});

test('loadCabinet skips personal statistics for an administrator', async () => {
  const loadCabinet = source.slice(source.indexOf('async function loadCabinet()'), source.indexOf('\nfunction stopCabinet('));
  const requests = [], calls = [];
  const elements = {
    'cabinet-error': { hidden: true, textContent: '' },
    'cabinet-updated': { textContent: '' },
    'cabinet-stats-from': { value: '' },
  };
  const context = {
    state: { view: 'cabinet' }, account: { user: { admin: true } }, document: { hidden: false },
    cabinetTimer: null, cabinetController: null, cabinetSeq: 0, accountSeq: 0, AbortController, TypeError,
    validUserPayload: () => true, validAccessMap: () => true, clearCabinetState: () => {},
    $: id => elements[id], renderAccount: () => {}, renderCabinet: () => {},
    setCabinetStatsPeriod: period => { assert.equal(period, 'today'); elements['cabinet-stats-from'].value = '2026-11-07'; calls.push('period'); },
    loadCabinetStats: () => calls.push('stats'),
    clearTimeout: () => {}, setTimeout: () => 1,
    fetch: async url => { requests.push(String(url)); return { ok: true, json: async () => ({ csrf: 'token', user: { login: 'admin', name: 'Admin', extension: '1001', admin: true, role: 'admin' }, access: { calls: false, monitoring: false, analytics: false, directory: false }, queues: [] }) }; },
  };
  await runInNewContext(`${loadCabinet}\nloadCabinet();`, context);
  assert.deepEqual(requests, ['cabinet.php?data=1']);
  assert.deepEqual(calls, [], 'Administrator cabinet does not request the employee statistics');
});

test('cabinet rendering errors are not reported as network failures', async () => {
  const loadCabinet = source.slice(source.indexOf('async function loadCabinet()'), source.indexOf('\nfunction stopCabinet('));
  const error = { hidden: true, textContent: '' };
  const updated = { textContent: '' };
  const logged = [];
  const elements = {
    'cabinet-error': error,
    'cabinet-updated': updated,
    'cabinet-stats-from': { value: '' },
  };
  const context = {
    state: { view: 'cabinet' }, account: { user: { admin: true } }, document: { hidden: false },
    cabinetTimer: null, cabinetController: null, cabinetSeq: 0, accountSeq: 0, AbortController, TypeError,
    validUserPayload: () => true, validAccessMap: () => true, clearCabinetState: () => {},
    $: id => elements[id], renderAccount: () => {},
    renderCabinet: () => { throw new TypeError('missing cabinet element'); },
    setCabinetStatsPeriod: () => {}, loadCabinetStats: () => {},
    clearTimeout: () => {}, setTimeout: () => 1,
    fetch: async () => ({ ok: true, json: async () => ({ csrf: 'token', user: { login: 'admin', name: 'Admin', extension: '1001', admin: true, role: 'admin' }, access: { calls: false, monitoring: false, analytics: false, directory: false }, queues: [] }) }),
    console: { error: (...args) => logged.push(args) },
  };
  await runInNewContext(`${loadCabinet}\nloadCabinet();`, context);
  assert.equal(error.hidden, false);
  assert.match(error.textContent, /Не удалось отобразить личный кабинет/);
  assert.doesNotMatch(error.textContent, /Нет связи с сервером/);
  assert.equal(updated.textContent, 'Ошибка отображения');
  assert.equal(logged.length, 1);
});

test('refreshCabinet requests statistics for administrators and operators', () => {
  const refreshCabinet = source.slice(source.indexOf('function refreshCabinet()'), source.indexOf("\ndocument.querySelectorAll('[data-cabinet-period]'"));
  const calls = [];
  const context = {
    account: { user: { admin: true } },
    stopCabinet: () => calls.push('stop'),
    loadCabinet: () => calls.push('cabinet'),
    loadCabinetStats: () => calls.push('stats'),
  };
  runInNewContext(`${refreshCabinet}\nrefreshCabinet();`, context);
  assert.deepEqual(calls, ['stop', 'cabinet']);

  context.account.user.admin = false;
  calls.length = 0;
  runInNewContext(`${refreshCabinet}\nrefreshCabinet();`, context);
  assert.deepEqual(calls, ['stop', 'cabinet', 'stats']);
});

test('cabinet loads statistics only after the signed-in extension arrives', async () => {
  const loadCabinet = source.slice(source.indexOf('async function loadCabinet()'), source.indexOf('\nfunction stopCabinet('));
  const loadCabinetStats = source.slice(source.indexOf('async function loadCabinetStats()'), source.indexOf('\nfunction renderCabinetStats('));
  const renderCabinetStats = source.slice(source.indexOf('function renderCabinetStats()'), source.indexOf('\nfunction renderQueues('));
  const requests = [];
  const elements = {
    'cabinet-error': { hidden: true, textContent: '' }, 'cabinet-stats-error': { hidden: true, textContent: '' },
    'cabinet-updated': { textContent: '' }, 'cabinet-stats-from': { value: '' }, 'cabinet-stats-to': { value: '' },
    'cabinet-metric-total': { textContent: '' }, 'cabinet-metric-answered': { textContent: '' }, 'cabinet-metric-missed': { textContent: '' },
    'cabinet-metric-talk': { textContent: '' }, 'cabinet-metric-average': { textContent: '', title: '' },
    'cabinet-answered-percent': { textContent: '' }, 'cabinet-missed-percent': { textContent: '' }, 'cabinet-stats-period': { textContent: '' },
  };
  const context = {
    state: { view: 'cabinet' }, account: { user: { login: 'op1' } }, document: { hidden: false }, cabinetTimer: null, cabinetController: null, cabinetSeq: 0, accountSeq: 0,
    validUserPayload: () => true, validAccessMap: () => true, clearCabinetState: () => {},
    cabinetStats: null, cabinetStatsToken: 0, EMPTY_CABINET_STATS: { summary: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 }, period: null },
    EMPTY_SUMMARY: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 }, duration, URLSearchParams, AbortController, TypeError,
    $: id => elements[id], renderAccount: () => {}, renderCabinet: () => {}, setCabinetStatsPeriod: period => { assert.equal(period, 'today'); elements['cabinet-stats-from'].value = '2026-11-05'; elements['cabinet-stats-to'].value = '2026-11-05'; },
    clearTimeout: () => {}, setTimeout: () => 1,
    fetch: async url => { requests.push(String(url)); if (url === 'cabinet.php?data=1') return { ok: true, json: async () => ({ csrf: 'token', user: { login: 'op1', name: 'Operator', extension: '1001', admin: false, role: 'operator' }, queues: [] }) }; return { ok: true, json: async () => ({ summary: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 }, period: { from: '2026-11-05', to: '2026-11-05' } }) }; },
  };
  await runInNewContext(`${loadCabinet}\n${loadCabinetStats}\n${renderCabinetStats}\nloadCabinet();`, context);
  assert.equal(requests[0], 'cabinet.php?data=1');
  assert.equal(requests.length, 2);
  assert.match(requests[1], /stats=1/);
});

test('cabinet statistics explain an unbound extension', async () => {
  const loadCabinetStats = source.slice(source.indexOf('async function loadCabinetStats()'), source.indexOf('\nfunction renderCabinetStats('));
  const renderCabinetStats = source.slice(source.indexOf('function renderCabinetStats()'), source.indexOf('\nfunction renderQueues('));
  const error = { hidden: true, textContent: '' };
  const elements = { 'cabinet-stats-error': error, 'cabinet-metric-total': { textContent: '' }, 'cabinet-metric-answered': { textContent: '' }, 'cabinet-metric-missed': { textContent: '' }, 'cabinet-metric-talk': { textContent: '' }, 'cabinet-metric-average': { textContent: '', title: '' }, 'cabinet-answered-percent': { textContent: '' }, 'cabinet-missed-percent': { textContent: '' }, 'cabinet-stats-period': { textContent: '' } };
  const context = { account: { user: { extension: '' } }, cabinetStats: null, cabinetStatsToken: 0, EMPTY_CABINET_STATS: { summary: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 }, period: null }, EMPTY_SUMMARY: { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 }, duration, $: id => elements[id], fetch: async () => { throw new Error('must not be called'); } };
  await runInNewContext(`${loadCabinetStats}\n${renderCabinetStats}\nloadCabinetStats();`, context);
  assert.equal(error.hidden, false);
  assert.match(error.textContent, /Внутренний номер не привязан/);
});

test('cabinet queue rendering keeps the selected status filter', () => {
  const renderCabinet = source.slice(source.indexOf('function renderCabinet()'), source.indexOf('\nasync function loadCabinet('));
  const liveFiltered = source.slice(source.indexOf('function liveFiltered('), source.indexOf('\nfunction renderInternal('));
  let rendered;
  const queues = [{
    name: 'sales',
    members: [
      { extension: '1001', name: '1001', status: 'ready', paused: false },
      { extension: '1001', name: '1001', status: 'paused', paused: true },
      { extension: '1002', name: '1002', status: 'offline', paused: false },
    ],
  }, {
    name: 'support',
    members: [{ extension: '1001', name: '1001', status: 'offline', paused: false }],
  }];
  const context = {
    cabinetData: { user: { extension: '1001' }, queues },
    queueStatusFilter: 'paused',
    liveFilter: '',
    QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'],
    $: () => ({ innerHTML: '' }),
    renderProfile: () => '',
    renderAdmin: () => {},
    renderAccessAdmin: () => {},
    renderDepartmentAdmin: () => {},
    renderCabinetStats: () => {},
    renderQueues: (shown, target, own, filtered) => { rendered = { shown, target, own, filtered }; },
  };
  runInNewContext(`${liveFiltered}\n${renderCabinet}\nrenderCabinet();`, context);
  assert.equal(rendered.target, 'cabinet-queue');
  assert.equal(rendered.own, '1001');
  assert.equal(rendered.filtered, true);
  assert.deepEqual(rendered.shown.map(queue => queue.name), ['sales']);
  assert.deepEqual(rendered.shown.flatMap(queue => queue.members.map(member => member.status)), ['paused']);
});

test('help button and its modal are removed from the interface', () => {
  assert.ok(!dashboard.includes('id="help"'));
  assert.ok(!dashboard.includes('>Помощь<'));
  assert.ok(!dashboard.includes('id="info-dialog"'));
  assert.ok(!source.includes("$('help').onclick"));
});

test('switching to personal mode shows the journal area in the open form without reload', () => {
  const sync = source.slice(source.indexOf('function syncJournalFormPolicy('), source.indexOf('\nfunction renderJournalDepartmentOptions'));
  assert.ok(sync.length > 50);
  const box = { hidden: true, dataset: {} };
  const form = { dataset: { login: '' } };
  const resets = [];
  const elements = { 'user-journal-access': box, 'user-form': form };
  const context = { $: id => elements[id], cabinetData: { journalPolicy: { mode: 'standard' }, users: [] },
    journalEditorDirty: false, resetJournalAccessForm: user => resets.push(user) };
  runInNewContext(`${sync}\nsyncJournalFormPolicy(true, { journalPolicy: { mode: 'personal' }, users: [] });`, context);
  assert.equal(box.hidden, false);
  assert.equal(resets.length, 1);
  assert.match(source, /syncJournalFormPolicy\(mode === 'personal'/);
  runInNewContext(`syncJournalFormPolicy(true, { journalPolicy: { mode: 'personal' }, users: [] });`, context);
  assert.equal(resets.length, 1, 'unchanged policy does not reset the form on every poll');
  runInNewContext(`syncJournalFormPolicy(false, { journalPolicy: { mode: 'standard' }, users: [] });`, context);
  assert.equal(box.hidden, true);
});
