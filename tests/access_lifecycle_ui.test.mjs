import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');

const setViewCode = source.slice(source.indexOf('function setView(view)'), source.indexOf('function renderChart('));
const bootCode = source.slice(source.indexOf('let bootAttempt = 0;'), source.indexOf("$('boot-retry').onclick"));
const viewGuards = source.slice(source.indexOf('function sectionProtected('), source.indexOf('async function handleUnauthorized('));
const accountBlock = source.slice(source.indexOf('function normalizeAccount('), source.indexOf('function sectionProtected('));
const accountPrelude = `const ACCESS_VIEWS = ['calls', 'monitoring', 'analytics', 'directory'];\n${accountBlock}`;
const validAccess = access => access && ['calls', 'monitoring', 'analytics', 'directory'].every(section => typeof access[section] === 'boolean');

function setViewContext(overrides = {}) {
  const elements = new Map();
  const element = id => {
    if (!elements.has(id)) {
      elements.set(id, { id, hidden: false, textContent: '', value: id === 'date-from' || id === 'date-to' ? '2026-12-18' : '',
        setAttribute() {}, removeAttribute() {}, classList: { toggle() {} } });
    }
    return elements.get(id);
  };
  const loads = [];
  const body = { dataset: {} };
  const context = createContext({
    $: element,
    document: { body, title: '', querySelectorAll: () => [] },
    state: { view: 'calls', searched: false },
    account: { user: null, csrf: '', access: {} },
    booted: false,
    currentViewAllowed: () => true,
    fallbackView: () => 'calls',
    loadAccount: async () => true,
    load: (showSummary, keepQuery) => { loads.push([showSummary, keepQuery]); },
    render: () => {},
    loadQueue: () => {}, loadAnalytics: () => {}, loadCabinet: () => {}, loadDirectory: () => {},
    renderAnalytics: () => {}, stopQueue: () => {}, stopDirectory: () => {}, stopCabinet: () => {},
    resetUserForm: () => {}, resetDepartmentForm: () => {},
    accessDirty: false,
    ...overrides,
  });
  return { context, elements, element, loads, body };
}

test('opening the directory refreshes cached card actions for the current account before fetching', () => {
  const steps = [];
  const { context } = setViewContext({
    directoryExtensions: [],
    refreshDirectoryView: () => steps.push('render'),
    loadDirectory: () => steps.push('load'),
  });
  runInContext(setViewCode, context);
  context.setView('directory');
  assert.deepEqual(steps, ['load']);
  context.setView('calls');
  context.directoryExtensions.push({ extension: '1001' });
  context.setView('directory');
  assert.deepEqual(steps, ['load', 'render', 'load']);
});

test('bootstrap loads the journal after applying access settings instead of rendering an empty page', async () => {
  assert.match(dashboard, /<body data-view="calls" data-boot="pending">/);
  assert.match(dashboard, /id="boot-state"[\s\S]*id="boot-text"[\s\S]*id="boot-retry"/);
  const { context, body, loads, element } = setViewContext();
  await runInContext(`(async () => {
    ${setViewCode}
    ${bootCode}
    await boot();
  })()`, context);
  assert.equal(body.dataset.boot, 'ready');
  assert.equal(element('boot-state').hidden, true);
  assert.equal(element('boot-retry').hidden, true);
  assert.deepEqual(loads, [[false, true]], 'initial calls view must request the journal');
});

test('bootstrap failure shows a retry state and does not open an empty section', async () => {
  const { context, body, loads, element } = setViewContext({ loadAccount: async () => false });
  await runInContext(`(async () => {
    ${setViewCode}
    ${bootCode}
    await boot();
  })()`, context);
  assert.equal(body.dataset.boot, 'error');
  assert.equal(element('boot-state').hidden, false);
  assert.equal(element('boot-retry').hidden, false);
  assert.match(element('boot-text').textContent, /Не удалось загрузить настройки/);
  assert.deepEqual(loads, []);
});

function tabContext(hash, overrides = {}) {
  const changes = [];
  const location = { hash };
  const history = { replaceState(...args) { changes.push(args); location.hash = args[2]; } };
  const ui = setViewContext({
    location, history, ACCESS_VIEWS: ['calls', 'monitoring', 'analytics', 'directory'], ...overrides,
  });
  runInContext(`${viewGuards}\n${setViewCode}\n${bootCode}`, ui.context);
  return { ...ui, changes };
}

test('tab navigation replaces the hash once per change and leaves it alone when locked', () => {
  const { context, changes, body } = tabContext('', { account: { user: { login: 'test' }, access: {} } });
  const views = ['calls', 'monitoring', 'analytics', 'directory', 'cabinet'];
  for (const view of views) {
    context.setView(view);
    context.setView(view);
    assert.equal(body.dataset.view, view);
    assert.equal(context.location.hash, `#${view}`);
  }
  context.account.user = null;
  context.account.access = { calls: true, monitoring: true, analytics: true, directory: true };
  context.setView('locked');
  assert.equal(body.dataset.view, 'locked');
  assert.deepEqual(changes, views.map(view => [null, '', `#${view}`]));
});

test('navigation still opens the requested tab without working history or location APIs', () => {
  for (const overrides of [
    {}, { location: { hash: '#calls' } }, { history: { replaceState: assert.fail } },
    { location: { hash: '' }, history: {} },
    { location: { hash: '' }, history: { replaceState() { throw new Error('URL updates blocked'); } } },
  ]) {
    const { context, body } = setViewContext(overrides);
    runInContext(`${setViewCode}\nsetView('directory');`, context);
    assert.equal(body.dataset.view, 'directory');
  }
});

test('boot restores an allowed hash after loading the account without an extra history update', async () => {
  for (const view of ['calls', 'monitoring', 'analytics', 'directory', 'cabinet']) {
    const opened = [];
    const { context, body, changes, loads } = tabContext(`#${view}`, {
      loadQueue: () => opened.push('monitoring'), loadAnalytics: () => opened.push('analytics'),
      loadDirectory: () => opened.push('directory'), loadCabinet: () => opened.push('cabinet'),
      loadAccount: async () => {
        context.account.user = { login: 'admin' };
        return true;
      },
    });
    await context.boot();
    assert.equal(body.dataset.boot, 'ready');
    assert.equal(body.dataset.view, view);
    assert.deepEqual(opened, view === 'calls' ? [] : [view]);
    assert.equal(loads.length, view === 'calls' ? 1 : 0);
    assert.deepEqual(changes, []);
  }
});

test('boot falls back for an invalid hash, protected tab or signed-out cabinet', async () => {
  for (const hash of ['#unknown', '#locked', '##directory', '#monitoring?x=1', '#cabinet', '#monitoring', '']) {
    const { context, body, changes, loads } = tabContext(hash, {
      account: { user: null, access: { calls: true, monitoring: true } },
      loadQueue: assert.fail, loadCabinet: assert.fail,
    });
    await context.boot();
    assert.equal(body.dataset.view, 'analytics', hash);
    assert.deepEqual(changes, [[null, '', '#analytics']]);
    assert.deepEqual(loads, []);
  }
  const { context, changes } = tabContext('#cabinet', {
    account: { user: null, access: { calls: true, monitoring: true, analytics: true, directory: true } },
  });
  await context.boot();
  assert.equal(context.state.view, 'locked');
  assert.deepEqual(changes, []);
});

test('the locked view does not offer the journal refresh button', () => {
  const { context, loads, element } = setViewContext({ currentViewAllowed: () => true });
  runInContext(`${setViewCode}\nsetView('locked');`, context);
  assert.equal(element('refresh').hidden, true);
  assert.equal(element('calls-panel').hidden, true);
  assert.deepEqual(loads, []);
});

test('reopening the active cabinet keeps unsaved access edits; entering it fresh resets them', () => {
  const { context } = setViewContext({
    state: { view: 'cabinet', searched: false },
    accessAdminKey: 'base', accessDirty: true, accessAdminBase: { calls: false },
  });
  runInContext(`${setViewCode}\nsetView('cabinet');`, context);
  assert.equal(context.accessDirty, true, 'clicking the active cabinet tab must not discard unsaved switches');
  assert.equal(context.accessAdminKey, 'base');

  context.state.view = 'calls';
  runInContext(`setView('cabinet');`, context);
  assert.equal(context.accessDirty, false, 'entering the cabinet from another tab reloads the form');
  assert.equal(context.accessAdminKey, '');
});

test('resetCabinetView removes the previous user cabinet data, stats and admin panels', () => {
  const code = source.slice(source.indexOf('function clearCabinetState()'), source.indexOf('async function loadAccount()'));
  const elements = {};
  const stop = [];
  const renders = [];
  const forms = [];
  const context = createContext({
    $: id => elements[id] || (elements[id] = { hidden: false, innerHTML: '', textContent: '', value: '' }),
    stopCabinet: () => stop.push(1),
    cabinetController: {}, cabinetData: { user: { login: 'admin' } }, cabinetUsersKey: 'k', departmentAdminKey: 'd',
    accessAdminKey: 'a', accessAdminBase: {}, accessDirty: true, accessSaving: true,
    cabinetStats: { summary: { total: 42 } }, cabinetStatsToken: 7, EMPTY_CABINET_STATS: { summary: null },
    renderCabinetStats: () => renders.push(1),
    resetUserForm: () => forms.push('user'), resetDepartmentForm: () => forms.push('department'),
  });
  runInContext(`${code}\nresetCabinetView();`, context);
  assert.deepEqual(stop, [1]);
  assert.equal(context.cabinetData, null);
  assert.equal(context.accessDirty, false);
  assert.equal(context.accessSaving, false);
  assert.equal(context.cabinetStatsToken, 8, 'in-flight stats responses are invalidated');
  assert.equal(JSON.stringify(context.cabinetStats), JSON.stringify({ summary: null }));
  assert.equal(renders.length, 1);
  assert.deepEqual(forms, ['user', 'department']);
  assert.equal(elements['cabinet-admin'].hidden, true);
  assert.equal(elements['access-admin'].hidden, true);
  assert.equal(elements['department-admin'].hidden, true);
  assert.equal(elements['admin-users'].innerHTML, '');
  assert.equal(elements['cabinet-stats-from'].value, '');
});

test('saving access before the form baseline is loaded is rejected', async () => {
  const code = source.slice(source.indexOf("$('access-form').onsubmit"), source.indexOf("$('locked-login').onclick"));
  let posts = 0;
  const error = { hidden: true, textContent: '' };
  const status = { textContent: '' };
  const submit = { disabled: false };
  const form = {};
  const context = createContext({
    $: id => ({ 'access-error': error, 'access-status': status, 'access-submit': submit, 'access-form': form }[id]),
    document: { querySelectorAll: () => [{ dataset: { accessSection: 'calls' }, checked: true, disabled: false }] },
    cabinetPost: async () => { posts += 1; return {}; },
    account: { user: { admin: true }, access: { calls: false } }, cabinetData: null,
    validAccessMap: validAccess, renderAccount: () => {}, renderAccessAdmin: () => {}, toast: () => {},
  });
  runInContext(`let accessDirty = true, accessSaving = false, accessAdminBase = null, accessAdminKey = '', account = {}, cabinetData = null;\n${code}`, context);
  await runInContext(`$('access-form').onsubmit({ preventDefault() {} })`, context);
  assert.equal(posts, 0, 'no POST is sent without a loaded baseline');
  assert.equal(error.hidden, false);
  assert.match(error.textContent, /ещё загружаются/);
});

test('access switches are disabled while saving and keep the chosen values on failure', async () => {
  const code = source.slice(source.indexOf("$('access-list').addEventListener"), source.indexOf("$('locked-login').onclick"));
  const inputs = ['calls', 'monitoring'].map(section => ({ dataset: { accessSection: section }, checked: section === 'calls', disabled: false }));
  const error = { hidden: true, textContent: '' };
  const status = { textContent: '' };
  const submit = { disabled: false };
  const form = { onsubmit: null };
  const list = { addEventListener(type, handler) { this.handler = handler; } };
  let resolveSave;
  const calls = [];
  const context = createContext({
    $: id => ({ 'access-error': error, 'access-status': status, 'access-submit': submit, 'access-form': form, 'access-list': list }[id]),
    document: { querySelectorAll: selector => selector === '[data-access-section]' ? inputs : [] },
    syncAccessRow: () => {},
    cabinetPost: (action, body) => { calls.push([action, body]); return new Promise((resolve, reject) => { resolveSave = { resolve, reject }; }); },
    account: { user: { admin: true }, access: { calls: false, monitoring: false } },
    cabinetData: { user: { admin: true }, access: { calls: false, monitoring: false } },
    accessAdminKey: '', accessAdminBase: { calls: false, monitoring: false }, accessDirty: true, accessSaving: false,
    validAccessMap: validAccess,
    renderAccount: () => {}, renderAccessAdmin: () => {}, toast: () => {},
  });
  runInContext(`let accessDirty = false, accessSaving = false, accessSaveSeq = 0, accessAdminBase = { calls: false, monitoring: false }; let account = { user: null, access: {} }; let cabinetData = null; let accessAdminKey = '';\n${code}`, context);
  const pending = runInContext(`$('access-form').onsubmit({ preventDefault() {} })`, context);
  assert.equal(inputs.every(input => input.disabled), true, 'switches are locked during the request');
  assert.equal(submit.disabled, true, 'save button is locked during the request');
  assert.equal(JSON.stringify(calls), JSON.stringify([['saveAccess', { sections: { calls: true } }]]),
    'only the switch changed by this administrator is sent');
  resolveSave.resolve({ access: { calls: true, monitoring: false, analytics: false, directory: false } });
  await pending;
  assert.equal(inputs.every(input => !input.disabled), true);
  assert.equal(submit.disabled, false);
  assert.equal(status.textContent, 'Сохранено');

  // A failed save keeps the switches clickable and the edited values intact.
  inputs[0].checked = false; inputs[1].checked = true;
  const failed = runInContext(`$('access-form').onsubmit({ preventDefault() {} })`, context);
  assert.equal(inputs.every(input => input.disabled), true);
  resolveSave.reject(new Error('Сервер недоступен'));
  await failed;
  assert.equal(inputs.every(input => !input.disabled), true);
  assert.equal(error.hidden, false);
  assert.match(error.textContent, /Сервер недоступен/);
  assert.equal(inputs[1].checked, true, 'the user selection survives a failed save');
});

test('invalid access save response is an error, not a successful save', async () => {
  const code = source.slice(source.indexOf("$('access-form').onsubmit"), source.indexOf("$('locked-login').onclick"));
  const inputs = [{ dataset: { accessSection: 'calls' }, checked: true, disabled: false }];
  const error = { hidden: true, textContent: '' };
  const status = { textContent: '' };
  const submit = { disabled: false };
  const form = {};
  const context = createContext({
    $: id => ({ 'access-error': error, 'access-status': status, 'access-submit': submit, 'access-form': form }[id]),
    document: { querySelectorAll: () => inputs },
    cabinetPost: async () => ({ access: {} }),
    account: { user: { admin: true }, access: {} },
    cabinetData: null,
    validAccessMap: validAccess,
    renderAccount: () => {}, renderAccessAdmin: () => {}, toast: () => {},
  });
  runInContext(`let accessDirty = true, accessSaving = false, accessSaveSeq = 0, accessAdminBase = { calls: false }, accessAdminKey = 'old', account = { user: null, access: {} }, cabinetData = null;\n${code}`, context);
  await runInContext(`$('access-form').onsubmit({ preventDefault() {} })`, context);
  assert.equal(error.hidden, false);
  assert.match(error.textContent, /некорректные настройки/);
  assert.notEqual(status.textContent, 'Сохранено');
  assert.equal(inputs[0].checked, true);
  assert.equal(inputs[0].disabled, false);
});

test('background cabinet polls do not overwrite access switches being edited', () => {
  const code = source.slice(source.indexOf('function syncAccessRow('), source.indexOf('\nfunction renderCabinet('));
  const input = { dataset: { accessSection: 'calls' }, checked: true, closest: () => null };
  const panel = { hidden: false };
  const context = createContext({
    account: { access: { calls: true } },
    accessAdminKey: '', accessDirty: true, accessSaving: false,
    $: id => ({ 'access-admin': panel }[id]),
    document: { querySelectorAll: () => [input], querySelector: () => ({ textContent: '' }) },
  });
  runInContext(`${code}\nrenderAccessAdmin({ user: { admin: true }, access: { calls: false } });`, context);
  assert.equal(input.checked, true, 'unsaved switch state stays as the administrator left it');
});

test('a failed logout keeps the session and never reports a successful sign-out', async () => {
  const code = source.slice(source.indexOf("$('account-button').onclick"), source.indexOf("$('close-login').onclick"));
  const toasts = [];
  let loadAccountCalls = 0;
  let resetCalls = 0;
  const button = {};
  const context = createContext({
    $: id => id === 'account-button' ? button : {},
    account: { user: { login: 'admin', name: 'Администратор' }, csrf: 'token', access: { calls: false, monitoring: false, analytics: false, directory: false } },
    accountSeq: 0,
    cabinetPost: async () => { throw new TypeError('Network error'); },
    loadAccount: async () => { loadAccountCalls += 1; return true; },
    resetCabinetView: () => { resetCalls += 1; },
    renderAccount: () => {}, refreshTemplatesForAccess: async () => {},
    toast: message => toasts.push(message),
    TypeError,
  });
  runInContext(`${accountPrelude}\n${code}`, context);
  await button.onclick();
  assert.equal(loadAccountCalls, 1, 'account state is re-read after a failed logout');
  assert.equal(context.account.user?.login, 'admin');
  assert.equal(resetCalls, 0, 'a failed logout must not clear the signed-in cabinet');
  assert.doesNotMatch(toasts.join(' '), /Вы вышли/);
  assert.match(toasts.join(' '), /не удалось/);

  context.cabinetPost = async () => ({ user: null, csrf: 'next', setupRequired: false, access: { calls: false, monitoring: false, analytics: false, directory: false } });
  await button.onclick();
  assert.equal(context.account.user, null);
  assert.equal(resetCalls, 1, 'successful logout clears the previous cabinet state');
  assert.match(toasts.at(-1), /Вы вышли/);
});

test('an invalid logout response is reported as failure', async () => {
  const code = source.slice(source.indexOf("$('account-button').onclick"), source.indexOf("$('close-login').onclick"));
  const toasts = [];
  const button = {};
  const context = createContext({
    $: id => id === 'account-button' ? button : {},
    account: { user: { login: 'admin', name: 'Администратор' }, csrf: 'token', access: { calls: false, monitoring: false, analytics: false, directory: false } },
    accountSeq: 0,
    cabinetPost: async () => ({}),
    loadAccount: async () => true,
    resetCabinetView: () => {},
    renderAccount: () => {}, refreshTemplatesForAccess: async () => {},
    toast: message => toasts.push(message),
    TypeError,
  });
  runInContext(`${accountPrelude}\n${code}`, context);
  await button.onclick();
  assert.equal(context.account.user?.login, 'admin');
  assert.doesNotMatch(toasts.join(' '), /Вы вышли/);
  assert.match(toasts.join(' '), /не завершил|не удалось/i);
});

test('a stale 401 from an older session does not clear the current account', async () => {
  const code = source.slice(source.indexOf('async function handleUnauthorized('), source.indexOf('\nasync function refreshTemplatesForAccess'));
  const resets = [], toasts = [];
  const context = createContext({
    account: { user: { login: 'new-user' }, csrf: 'new-token', access: { calls: false, monitoring: false, analytics: false, directory: false } },
    accountSeq: 5, state: { view: 'directory' }, ACCESS_VIEWS: ['calls', 'monitoring', 'analytics', 'directory'],
    resetCabinetView: () => resets.push(1), loadAccount: async () => true, renderAccount: () => {},
    currentViewAllowed: () => true, setView: () => {}, fallbackView: () => 'calls',
    toast: message => toasts.push(message),
  });
  runInContext(code, context);
  assert.equal(await runInContext('handleUnauthorized({ status: 401 }, 4)', context), true);
  assert.equal(context.account.user?.login, 'new-user');
  assert.equal(context.account.csrf, 'new-token');
  assert.deepEqual(resets, []);
  assert.deepEqual(toasts, []);
});

test('a current 401 clears the journal cache and fails closed if the profile cannot be refreshed', async () => {
  const invalidate = source.slice(source.indexOf('function invalidateJournal()'), source.indexOf('\nfunction resetCabinetView'));
  const handler = source.slice(source.indexOf('async function handleUnauthorized('), source.indexOf('\nasync function refreshTemplatesForAccess'));
  const views = [];
  const context = createContext({
    journalLoaded: true, loadToken: 4, calls: [{ id: 'old' }], journal: { total: 1 }, EMPTY_JOURNAL: { total: 0 },
    account: { user: { login: 'guest' }, csrf: 'old', access: { calls: false, monitoring: false, analytics: false, directory: false } },
    accountSeq: 1, state: { view: 'calls' }, ACCESS_VIEWS: ['calls', 'monitoring', 'analytics', 'directory'],
    resetCabinetView: () => {}, loadAccount: async () => false, renderAccount: () => {}, toast: () => {},
    currentViewAllowed: () => false, fallbackView: () => 'locked', setView: view => views.push(view),
  });
  runInContext(`${invalidate}\n${handler}`, context);
  await runInContext('handleUnauthorized({ status: 401 }, 1)', context);
  assert.equal(context.journalLoaded, false);
  assert.equal(context.loadToken, 5, 'late journal responses are made stale');
  assert.deepEqual(JSON.parse(JSON.stringify(context.calls)), []);
  assert.equal(JSON.stringify(context.account.access), JSON.stringify({ calls: true, monitoring: true, analytics: true, directory: true }));
  assert.deepEqual(JSON.parse(JSON.stringify(views)), ['locked']);
});

test('loadAccount validates the payload and keeps the current account on failure', async () => {
  const code = source.slice(source.indexOf('async function loadAccount()'), source.indexOf('function renderAccount()'));
  const account = { user: { login: 'admin' }, csrf: 'token', access: { calls: false, monitoring: false, analytics: false, directory: false } };
  let templates = 0;
  const context = createContext({
    AbortController, setTimeout, clearTimeout,
    account, accountSeq: 0, state: { view: 'calls' },
    resetCabinetView: () => {}, renderAccount: () => {},
    refreshTemplatesForAccess: async () => { templates += 1; },
    fetch: async () => ({ ok: true, json: async () => ({}) }),
  });
  runInContext(`${accountPrelude}\n${code}`, context);
  assert.equal(await runInContext('loadAccount()', context), false);
  assert.equal(context.account.user?.login, 'admin', 'invalid response does not wipe the account');
  assert.equal(templates, 0);

  // An empty user object and an empty CSRF must not be accepted as a signed-in account.
  context.fetch = async () => ({ ok: true, json: async () => ({ user: {}, csrf: '', setupRequired: false,
    access: { calls: false, monitoring: false, analytics: false, directory: false } }) });
  assert.equal(await runInContext('loadAccount()', context), false);
  assert.equal(context.account.user?.login, 'admin');

  context.fetch = async () => ({ ok: true, json: async () => ({ user: null, csrf: 'new', setupRequired: false,
    access: { calls: false, monitoring: false, analytics: false, directory: false } }) });
  assert.equal(await runInContext('loadAccount()', context), true);
  assert.equal(context.account.user, null);
  assert.equal(templates, 1, 'templates load in the background and do not block bootstrap');
});

test('a stale loadAccount response is reported separately and does not block the UI', async () => {
  const code = source.slice(source.indexOf('async function loadAccount()'), source.indexOf('function renderAccount()'));
  let resolveFetch;
  let renders = 0;
  const account = { user: { login: 'admin' }, csrf: 'old', access: { calls: false, monitoring: false, analytics: false, directory: false } };
  const context = createContext({
    AbortController, setTimeout: () => 1, clearTimeout: () => {},
    account, accountSeq: 0, state: { view: 'calls' },
    resetCabinetView: () => {}, renderAccount: () => { renders += 1; },
    refreshTemplatesForAccess: async () => {},
    fetch: () => new Promise(resolve => { resolveFetch = resolve; }),
  });
  runInContext(`${accountPrelude}\n${code}`, context);
  const pending = runInContext('loadAccount()', context);
  context.accountSeq += 1;
  resolveFetch({ ok: true, json: async () => ({ user: null, csrf: 'new', setupRequired: false,
    access: { calls: false, monitoring: false, analytics: false, directory: false } }) });
  assert.equal(await pending, 'stale', 'stale result is distinguished from a network error');
  assert.equal(context.account.user?.login, 'admin');
  assert.equal(renders, 0);
});

test('directory timeout shows the no-response warning instead of aborting silently', async () => {
  const code = source.slice(source.indexOf('async function loadDirectory()'), source.indexOf('function stopDirectory()'));
  let timeoutFn;
  const failures = [];
  const view = { setAttribute() {}, removeAttribute() {}, classList: { add() {}, remove() {} } };
  const ctx = createContext({
    $: id => ({ 'directory-view': view, 'directory-refresh': { disabled: false }, 'directory-error': { hidden: true, textContent: '' },
      'directory-updated': { textContent: '' } }[id]),
    state: { view: 'directory' },
    document: { hidden: false },
    directoryTimer: null, directoryController: null, directoryUpdatedAt: '', directoryExtensions: [], directoryDepartments: [],
    AbortController, clearTimeout: () => {}, setTimeout: fn => { timeoutFn = fn; return 1; },
    fetch: (url, options) => new Promise((resolve, reject) => {
      options.signal.addEventListener('abort', () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' })));
    }),
    handleUnauthorized: () => false,
    refreshDirectoryView: () => {}, directoryFailure: message => failures.push(message),
  });
  runInContext(`${code}\npending = loadDirectory();`, ctx);
  await Promise.resolve();
  timeoutFn();
  await ctx.pending;
  assert.deepEqual(failures, ['Нет ответа от сервера']);

  // Headers arrived, but reading the JSON body hangs until the same timeout.
  failures.length = 0;
  let bodyAbort;
  const ctx2 = createContext({
    $: id => ({ 'directory-view': view, 'directory-refresh': { disabled: false }, 'directory-error': { hidden: true, textContent: '' },
      'directory-updated': { textContent: '' } }[id]),
    state: { view: 'directory' },
    document: { hidden: false },
    directoryTimer: null, directoryController: null, directoryUpdatedAt: '', directoryExtensions: [], directoryDepartments: [],
    AbortController, clearTimeout: () => {}, setTimeout: fn => { timeoutFn = fn; return 1; },
    fetch: async (url, options) => ({ ok: true, async json() {
      if (options.signal.aborted) throw Object.assign(new Error('aborted'), { name: 'AbortError' });
      return new Promise((resolve, reject) => {
        bodyAbort = () => reject(Object.assign(new Error('aborted'), { name: 'AbortError' }));
        options.signal.addEventListener('abort', bodyAbort);
      });
    } }),
    handleUnauthorized: () => false,
    refreshDirectoryView: () => {}, directoryFailure: message => failures.push(message),
  });
  runInContext(`${code}\npending = loadDirectory();`, ctx2);
  for (let i = 0; i < 10 && typeof bodyAbort !== 'function'; i += 1) await Promise.resolve();
  assert.equal(typeof bodyAbort, 'function', 'body reading has started before the timeout fires');
  timeoutFn();
  await ctx2.pending;
  assert.deepEqual(failures, ['Нет ответа от сервера']);
});

test('protected access label meets WCAG AA contrast', () => {
  const match = styles.match(/\.access-row\.is-protected \.access-state\{color:#([0-9a-f]{6})/i);
  assert.ok(match, 'protected state colour is defined');
  const luminance = hex => {
    const parts = hex.match(/\w\w/g).map(part => parseInt(part, 16) / 255)
      .map(value => value <= 0.03928 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
    return 0.2126 * parts[0] + 0.7152 * parts[1] + 0.0722 * parts[2];
  };
  const foreground = luminance(match[1]), background = luminance('fdf7ec');
  const contrast = (Math.max(foreground, background) + 0.05) / (Math.min(foreground, background) + 0.05);
  assert.ok(contrast >= 4.5, `contrast ${contrast.toFixed(2)} must be at least 4.5`);
});
