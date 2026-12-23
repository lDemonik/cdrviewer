import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';
import { escapeHtml } from '../public/assets/domain.js';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const archiveName = 'cdrviewer-backup-20261221-141516.tar.gz';
const backup = { name: archiveName, size: 1536, version: '0.4.5', createdAt: '2026-12-21T14:15:16Z' };
const list = { available: true, writable: true, backups: [], keep: 7, dir: '/srv/cdr-backups' };
const populated = { ...list, backups: [backup] };
const update = {
  current: '0.4.5', latest: '0.5.0', status: 'update_available', updateAvailable: true,
  command: 'set -eu\nsudo bash /opt/cdrviewer/deploy/update.sh archive /opt/cdrviewer',
  source: 'release', dateSource: 'release', url: 'https://github.com/lDemonik/cdrviewer/releases/tag/v0.5.0',
  publishedAt: '2026-12-21T14:15:16Z', checkedAt: '2026-12-21T14:20:00Z', cached: true,
};
const xss = '<img src=x onerror="alert(1)">';
const tick = () => new Promise(resolve => setImmediate(resolve));
const json = (body, status = 200) => ({ status, ok: status === 200, json: async () => body });
const gzip = (type = 'application/gzip', name = archiveName, size = 123) => ({
  ok: true, status: 200, blob: async () => ({ size }),
  headers: new Headers({ 'Content-Type': type, 'Content-Disposition': `attachment; filename="${name}"` }),
});

function slice(start, end) {
  const first = source.indexOf(start);
  const last = source.indexOf(end, first);
  assert.ok(first >= 0 && last > first, `Cannot find ${start} … ${end}`);
  return source.slice(first, last);
}

const code = [
  slice('function renderCabinet()', 'async function loadCabinet()'),
  slice('function clearCabinetState()', 'function resetCabinetView()'),
  slice('let maintenanceState = emptyMaintenanceState()', "setAnalyticsPeriod('today');"),
  'globalThis.stateOfPanel = () => maintenanceState;',
].join('\n');

function cabinet() {
  const elements = new Map();
  for (const [tag, id] of dashboard.matchAll(/<[^<>]*\bid="([^"]+)"[^<>]*>/g)) {
    elements.set(id, {
      id, hidden: /\bhidden\b/.test(tag), disabled: false, textContent: '', innerHTML: '',
      removeAttribute(name) { delete this[name]; },
      addEventListener(type, handler) { this[`on${type}`] = handler; },
    });
  }
  const $ = id => elements.get(id);
  const account = { user: { login: 'admin', admin: true }, csrf: 'session-token' };
  const requests = [], replies = [], toasts = [], downloads = [], urls = [], revoked = [], unauthorized = [];
  const confirmations = [];
  const timers = new Map();
  const context = createContext({
    $, e: escapeHtml, TypeError, AbortController, account, accountSeq: 13,
    cabinetData: account, queueStatusFilter: '', liveFiltered: () => ({ queues: [] }),
    renderProfile: () => '', renderAdmin() {}, renderAccessAdmin() {}, renderDepartmentAdmin() {}, renderCabinetStats() {},
    toast: message => toasts.push(message),
    confirm(message) { confirmations.push(message); return true; },
    handleUnauthorized: (response, seq) => unauthorized.push([response.status, seq]),
    navigator: {}, window: {},
    document: {
      body: { append(node) { node.attached = true; } },
      createElement(tag) {
        return {
          tag, click() { downloads.push({ tag, href: this.href, name: this.download, attached: this.attached }); },
          remove() { this.attached = false; },
        };
      },
    },
    URL: {
      createObjectURL(blob) { urls.push(blob); return `blob:fixture/${urls.length}`; },
      revokeObjectURL: url => revoked.push(url),
    },
    setTimeout(callback, ms) { timers.set(callback, ms); return callback; },
    clearTimeout(callback) { timers.delete(callback); },
    async fetch(url, options) {
      requests.push({ url, ...options });
      const reply = replies.shift();
      if (!reply) throw new Error('Unexpected request');
      return typeof reply === 'function' ? reply(options.signal) : reply;
    },
  });
  runInContext(code, context);
  function fire(ms) {
    const timer = [...timers.keys()].find(key => timers.get(key) === ms);
    assert.ok(timer, `Missing ${ms} ms timer`);
    timers.delete(timer);
    timer();
  }
  function post(index, action, body = {}, csrf = 'session-token') {
    const request = requests.at(index);
    assert.equal(request.url, 'cabinet.php');
    assert.equal(request.method, 'POST');
    assert.equal(request.cache, 'no-store');
    assert.deepEqual({ ...request.headers }, {
      'Content-Type': 'application/json', Accept: 'application/json', 'X-CDRViewer': '1', 'X-CSRF-Token': csrf,
    });
    assert.deepEqual(JSON.parse(request.body), { action, ...body });
    assert.ok(request.signal instanceof AbortSignal);
    return request.signal;
  }
  function clickRow(action, name = archiveName) {
    const key = action === 'delete' ? 'backupDelete' : 'backupDownload';
    $('backup-list').onclick({ target: {
      closest(selector) {
        return selector === `[data-backup-${action}]` ? { dataset: { [key]: name } } : null;
      },
    } });
  }
  function checkBusy(busy) {
    for (const id of ['backup-save', 'backup-refresh', 'backup-download']) assert.equal($(id).disabled, busy, id);
    const buttons = $('backup-list').innerHTML.match(/<button\b[^>]*>/g) ?? [];
    assert.equal(buttons.length, 2);
    for (const action of ['download', 'delete']) {
      const button = buttons.find(tag => tag.includes(`data-backup-${action}="${archiveName}"`));
      assert.ok(button, action);
      assert.equal(/\bdisabled\b/.test(button), busy, action);
    }
  }
  return { $, context, account, requests, replies, toasts, downloads, urls, revoked, unauthorized, timers, fire, post,
    confirmations, clickRow, checkBusy };
}

async function admin(payload = list) {
  const ui = cabinet();
  ui.replies.push(json(payload));
  ui.context.renderCabinet();
  await tick();
  ui.post(0, 'backupList');
  assert.equal(ui.context.stateOfPanel().listLoaded, true);
  return ui;
}

test('maintenance is hidden inside the cabinet between departments and stats, with a secret warning', () => {
  const sections = [];
  let inside = false;
  for (const [tag, id] of dashboard.matchAll(/<section\b[^>]*?\bid="([^"]+)"[^>]*>|<section\b[^>]*>|<\/section>/g)) {
    if (tag === '</section>') sections.pop();
    else {
      if (id === 'maintenance-admin') {
        assert.equal(sections.at(-1), 'cabinet-view');
        assert.match(tag, /\bhidden\b/);
        inside = true;
      }
      sections.push(id);
    }
  }
  assert.ok(inside);
  const start = dashboard.indexOf('id="maintenance-admin"');
  const end = dashboard.indexOf('id="cabinet-stats"');
  assert.ok(dashboard.indexOf('id="department-admin"') > 0 && dashboard.indexOf('id="department-admin"') < start && start < end);
  const panel = dashboard.slice(start, end);
  for (const id of ['backup-save', 'backup-download', 'backup-refresh', 'version-check', 'version-copy']) {
    assert.match(panel, new RegExp(`<button\\b[^>]*type="button"[^>]*id="${id}"`));
  }
  for (const id of ['backup-list', 'backup-empty', 'backup-error', 'backup-retention', 'backup-location', 'backup-status', 'version-current',
    'version-status', 'version-error', 'version-result', 'version-summary', 'version-meta', 'version-command-wrap',
    'version-command', 'version-copy-status', 'version-link-wrap', 'version-link']) assert.equal(panel.split(`id="${id}"`).length, 2, id);
  assert.match(panel, /id="version-link-wrap"[^>]*hidden>\s*<a id="version-link"[^>]*target="_blank"[^>]*rel="noopener noreferrer"/);
  assert.match(panel, /id="backup-warning"[^>]*>[^<]*пароли БД и AMI[^<]*хеши пользователей/);
  assert.match(panel, /id="backup-location"[^>]*hidden/);
  assert.match(panel, /id="version-current">\{\{APP_VERSION\}\}/);
});

test('guests and operators cannot start maintenance or load admin data', async () => {
  const { $, context, account, requests, confirmations } = cabinet();
  for (const user of [null, { login: 'agent', admin: false }]) {
    account.user = user;
    context.renderMaintenanceAdmin(account);
    assert.equal($('maintenance-admin').hidden, true);
    for (const id of ['backup-refresh', 'backup-save', 'backup-download', 'version-check']) await $(id).onclick();
    await context.deleteBackup(archiveName);
  }
  assert.equal(requests.length, 0);
  assert.deepEqual(confirmations, []);
});

test('cabinet polling coalesces the initial list, never auto-checks versions and preserves results', async () => {
  const { $, context, requests, replies, post } = cabinet();
  replies.push(json({ ...list, backups: [backup] }));
  context.renderCabinet();
  context.renderCabinet();
  assert.equal($('maintenance-admin').hidden, false);
  assert.equal($('backup-refresh').disabled, true);
  assert.equal($('backup-save').disabled, true);
  assert.equal($('backup-empty').hidden, true);
  assert.equal(post(0, 'backupList'), context.stateOfPanel().listController.signal);
  await tick();
  context.renderCabinet();
  assert.equal(requests.length, 1);
  assert.equal($('backup-refresh').disabled, false);
  assert.equal($('backup-save').disabled, false);
  assert.match($('backup-retention').textContent, /последние 7 копий/);
  const html = $('backup-list').innerHTML;
  assert.ok(html.includes(`data-backup-download="${archiveName}"`));
  assert.ok(html.includes(`data-backup-delete="${archiveName}">Удалить</button>`));
  assert.match(html, /0\.4\.5.*1\.5 КБ/);
  assert.equal($('backup-list').hidden, false);
  replies.push(json(update));
  await $('version-check').onclick();
  const writes = [];
  for (const [id, key] of [['backup-list', 'innerHTML'], ['backup-location', 'textContent'], ['version-command', 'textContent'],
    ['version-link', 'textContent'], ['version-meta', 'textContent'], ['version-summary', 'textContent']]) {
    let value = $(id)[key];
    Object.defineProperty($(id), key, {
      get: () => value,
      set(next) { writes.push(id); value = next; },
    });
  }
  context.renderCabinet();
  assert.deepEqual(writes, [], 'Polling must preserve focused list buttons and selected command text');
  assert.equal(requests.length, 2);
  assert.equal($('version-command').textContent, update.command);
  assert.equal($('backup-list').innerHTML, html);
  assert.equal(context.formatBytes(1023), '1023 Б');
  assert.equal(context.formatBytes(1024), '1.0 КБ');
  assert.equal(context.formatBytes(1048576), '1.0 МБ');
  replies.push(json(list));
  await $('backup-refresh').onclick();
  assert.deepEqual(writes, ['backup-list'], 'A changed list is rendered exactly once');
});

test('backup location is plain text, remains visible offline and clears on reset or absent paths', async () => {
  const { $, context, replies } = await admin();
  const location = $('backup-location');
  assert.equal(location.textContent, `Серверные копии хранятся в: ${list.dir}`);
  assert.equal(location.hidden, false);
  assert.equal(context.stateOfPanel().backupDir, list.dir);
  for (const dir of [null, '', undefined, 12]) {
    replies.push(json({ ...list, dir }));
    await $('backup-refresh').onclick();
    assert.equal(location.hidden, true);
    assert.equal(location.textContent, '');
    assert.equal(context.stateOfPanel().backupDir, '');
  }
  replies.push(json({ ...list, available: false, writable: false, dir: `/srv/${xss}`, warning: 'Нет доступа' }));
  await $('backup-refresh').onclick();
  assert.equal(location.hidden, false);
  assert.equal(location.textContent, `Серверные копии хранятся в: /srv/${xss}`);
  assert.equal(location.innerHTML, '');
  assert.equal($('backup-save').disabled, true);
  context.clearCabinetState();
  assert.equal(location.hidden, true);
  assert.equal(location.textContent, '');
  assert.equal(context.stateOfPanel().backupDir, '');
});

test('list timeout releases the controller and permits a manual retry without polling retries', async () => {
  const { $, replies, context, fire, post, timers, requests } = cabinet();
  replies.push(signal => new Promise((resolve, reject) => {
    signal.addEventListener('abort', () => reject(signal.reason), { once: true });
  }));
  context.renderCabinet();
  const signal = post(0, 'backupList');
  assert.equal($('backup-refresh').disabled, true);
  fire(15000);
  await tick();
  assert.equal(signal.aborted, true);
  const state = context.stateOfPanel();
  assert.equal(state.listLoading, false);
  assert.equal(state.listController, null);
  assert.equal(state.listLoaded, true);
  assert.equal(state.available, false);
  assert.equal($('backup-refresh').disabled, false);
  assert.equal($('backup-save').disabled, true);
  assert.equal($('backup-download').disabled, false);
  assert.match($('backup-retention').textContent, /не ответил вовремя/);
  context.renderCabinet();
  assert.equal(requests.length, 1);
  replies.push(json(list));
  await $('backup-refresh').onclick();
  post(1, 'backupList');
  assert.equal(state.listError, '');
  assert.equal($('backup-save').disabled, false);
  assert.equal(timers.size, 0);
});

test('successful creation during list loading queues exactly one fresh request', async () => {
  const { $, context, replies, post, requests, timers } = await admin();
  let finish;
  replies.push(new Promise(resolve => { finish = resolve; }), json({ backup, warnings: [] }),
    json({ ...list, backups: [backup] }));
  const stale = $('backup-refresh').onclick();
  assert.equal($('backup-save').disabled, false);
  await $('backup-save').onclick();
  post(1, 'backupList');
  post(2, 'backupCreate');
  assert.equal(context.stateOfPanel().listPending, true);
  await context.loadMaintenanceBackups(true);
  context.renderCabinet();
  assert.equal(requests.length, 3);
  finish(json(list));
  await stale;
  await tick();
  post(3, 'backupList');
  assert.equal(requests.length, 4);
  assert.equal(context.stateOfPanel().listPending, false);
  assert.equal(context.stateOfPanel().listLoading, false);
  assert.equal($('backup-refresh').disabled, false);
  assert.ok($('backup-list').innerHTML.includes(archiveName));
  assert.equal($('backup-empty').hidden, true);
  assert.equal(timers.size, 0);
});

test('empty, offline, read-only and malformed lists allow local download and manual refresh', async () => {
  const { $, replies, requests, context } = await admin();
  assert.equal($('backup-list').hidden, true);
  assert.equal($('backup-empty').hidden, false);
  for (const [payload, warning] of [
    [{ ...list, available: false }, /недоступен/],
    [{ ...list, writable: false, warning: 'Индекс повреждён' }, /Индекс повреждён/],
    [{ available: true, backups: null }, /некорректный список/],
  ]) {
    replies.push(json(payload));
    await $('backup-refresh').onclick();
    assert.match($('backup-retention').textContent, warning);
    assert.equal($('backup-empty').hidden, true);
    assert.equal($('backup-save').disabled, true);
    assert.equal($('backup-download').disabled, false);
    context.renderCabinet();
  }
  assert.equal(requests.length, 4);
});

test('backup names are filtered and untrusted dates, versions, commands and errors stay text', async () => {
  const { $, replies } = await admin({ ...list, backups: [
    { ...backup, name: `../${archiveName}` }, { ...backup, name: `${archiveName}" ${xss}` },
    { ...backup, version: xss, createdAt: '<script>bad()</script>' }, null,
  ] });
  const html = $('backup-list').innerHTML;
  assert.equal(html.match(/data-backup-download=/g).length, 1);
  assert.equal(html.match(/data-backup-delete=/g).length, 1);
  assert.doesNotMatch(html, /<img|<script|\.\.\//);
  assert.ok(html.includes(escapeHtml(xss)) && html.includes('&lt;script&gt;'));
  replies.push(json({ ...update, latest: xss, command: xss }), json({ error: xss }, 503));
  await $('version-check').onclick();
  assert.ok($('version-summary').textContent.includes(xss));
  assert.equal($('version-command').textContent, xss);
  await $('backup-save').onclick();
  assert.equal($('backup-error').textContent, xss);
  for (const id of ['version-summary', 'version-command', 'backup-error']) assert.equal($(id).innerHTML, '');
});

test('delete ignores invalid names and rows without actions, and cancellation sends no POST', async () => {
  const { $, context, clickRow, requests, timers, checkBusy } = await admin(populated);
  const prompts = [];
  context.confirm = message => { prompts.push(message); return false; };
  const html = $('backup-list').innerHTML;
  for (const invalid of ['', null, `../${archiveName}`, `${archiveName}.tmp`, xss]) {
    await context.deleteBackup(invalid);
  }
  clickRow('unrelated');
  assert.deepEqual(prompts, []);
  clickRow('delete');
  assert.equal(prompts.length, 1);
  assert.ok(prompts[0].includes(archiveName));
  assert.match(prompts[0], /Восстановить.*нельзя/);
  assert.equal(requests.length, 1);
  assert.equal(timers.size, 0);
  assert.equal($('backup-status').textContent, '');
  assert.equal($('backup-list').innerHTML, html);
  checkBusy(false);
});

test('delegated deletion confirms the name, locks all backup controls, warns and refreshes once', async () => {
  const { $, context, clickRow, checkBusy, confirmations, replies, post, requests, timers, downloads, toasts } = await admin(populated);
  const warning = 'Файл удалён, но индекс резервных копий не обновлён.';
  let finishRefresh;
  replies.push(json({ deleted: true, name: archiveName, warnings: [warning] }),
    new Promise(resolve => { finishRefresh = resolve; }));
  checkBusy(false);
  clickRow('delete');
  const signal = post(1, 'backupDelete', { name: archiveName });
  assert.equal(signal, context.stateOfPanel().backupController.signal);
  assert.equal($('backup-status').textContent, 'Удаляем резервную копию…');
  checkBusy(true);
  clickRow('delete');
  clickRow('download');
  context.createServerBackup();
  context.renderCabinet();
  assert.equal(confirmations.length, 1);
  assert.ok(confirmations[0].includes(archiveName));
  await tick();
  post(2, 'backupList');
  assert.deepEqual(toasts, [warning]);
  checkBusy(true);
  finishRefresh(json(list));
  await tick();
  assert.equal(requests.length, 3);
  assert.deepEqual(downloads, []);
  assert.equal($('backup-status').textContent, `Резервная копия удалена: ${archiveName}`);
  assert.equal($('backup-error').hidden, true);
  assert.equal($('backup-list').innerHTML, '');
  assert.equal($('backup-empty').hidden, false);
  assert.equal(context.stateOfPanel().backupController, null);
  assert.equal(context.stateOfPanel().backupBusy, false);
  for (const id of ['backup-save', 'backup-refresh', 'backup-download']) assert.equal($(id).disabled, false);
  assert.equal(timers.size, 0);
});

test('delete errors preserve the row, release controls and avoid an automatic retry', async () => {
  const { $, context, replies, checkBusy, requests, unauthorized, timers } = await admin(populated);
  for (const [reply, message] of [
    [json({ deleted: false }), /не подтвердил удаление/],
    [json({ error: xss, code: 'backup_changed' }, 409), /<img src=x/],
    [json({ error: 'Слишком часто' }, 429), /Слишком часто/],
    [() => { throw new TypeError('network'); }, /Сервер недоступен/],
    [json({ error: 'Требуется вход' }, 401), /Требуется вход/],
  ]) {
    replies.push(reply);
    const pending = context.deleteBackup(archiveName);
    assert.equal($('backup-error').hidden, true);
    await pending;
    assert.equal($('backup-status').textContent, '');
    assert.equal($('backup-error').hidden, false);
    assert.match($('backup-error').textContent, message);
    assert.equal($('backup-error').innerHTML, '');
    checkBusy(false);
    assert.equal(timers.size, 0);
  }
  assert.deepEqual(unauthorized, [[401, 13]]);
  assert.equal(requests.length, 6);
});

test('delete timeout aborts after 15 seconds and restores row actions', async () => {
  const { $, context, replies, checkBusy, post, fire, timers, requests } = await admin(populated);
  replies.push(signal => new Promise((resolve, reject) => {
    signal.addEventListener('abort', () => reject(signal.reason), { once: true });
  }));
  const pending = context.deleteBackup(archiveName);
  const signal = post(1, 'backupDelete', { name: archiveName });
  checkBusy(true);
  fire(15000);
  await pending;
  assert.equal(signal.aborted, true);
  assert.equal($('backup-status').textContent, '');
  assert.match($('backup-error').textContent, /Удаление заняло слишком много времени/);
  assert.equal($('backup-error').hidden, false);
  assert.equal(requests.length, 2);
  assert.equal(timers.size, 0);
  checkBusy(false);
});

test('a timed-out list still runs the single refresh queued by a successful deletion', async () => {
  const { $, context, replies, requests, post, fire, timers } = await admin(populated);
  replies.push(signal => new Promise((resolve, reject) => {
    signal.addEventListener('abort', () => reject(signal.reason), { once: true });
  }), json({ deleted: true, name: archiveName, warnings: [] }), json(list));
  const pending = $('backup-refresh').onclick();
  const signal = post(1, 'backupList');
  await context.deleteBackup(archiveName);
  post(2, 'backupDelete', { name: archiveName });
  assert.equal(context.stateOfPanel().listPending, true);
  assert.equal(requests.length, 3);
  fire(15000);
  await pending;
  await tick();
  assert.equal(signal.aborted, true);
  post(3, 'backupList');
  assert.equal(requests.length, 4);
  assert.equal(context.stateOfPanel().listPending, false);
  assert.equal(context.stateOfPanel().listError, '');
  assert.equal($('backup-list').hidden, true);
  assert.equal($('backup-empty').hidden, false);
  assert.equal($('backup-refresh').disabled, false);
  assert.equal(timers.size, 0);
});

for (const status of [200, 401]) {
  test(`late backupDelete ${status} cannot refresh, notify or sign out a different owner`, async () => {
    const { $, context, account, replies, post, requests, timers, toasts } = await admin(populated);
    runInContext(slice('async function handleUnauthorized(', 'async function refreshTemplatesForAccess('), context);
    context.loadAccount = async () => 'stale';
    let respond;
    replies.push(new Promise(resolve => { respond = resolve; }), json({ ...list, dir: '/srv/second' }));
    const pending = context.deleteBackup(archiveName);
    const signal = post(1, 'backupDelete', { name: archiveName });
    context.accountSeq++;
    account.user = { login: 'other', admin: true };
    account.csrf = 'next-session';
    context.renderCabinet();
    assert.equal(signal.aborted, true);
    post(2, 'backupList', {}, 'next-session');
    respond(status === 200 ? json({ deleted: true, name: archiveName, warnings: ['old warning'] })
      : json({ error: 'Old session expired' }, 401));
    await pending;
    await tick();
    assert.equal(account.user?.login, 'other');
    assert.equal(account.csrf, 'next-session');
    assert.equal(requests.length, 3);
    assert.deepEqual(toasts, []);
    assert.equal($('backup-location').textContent, 'Серверные копии хранятся в: /srv/second');
    assert.equal($('backup-status').textContent, '');
    assert.equal($('backup-error').hidden, true);
    assert.equal(timers.size, 0);
  });
}

test('creation blocks duplicate operations, reports warnings and refreshes the list on success', async () => {
  const { $, context, post, requests, replies, timers, toasts, checkBusy, confirmations } = await admin(populated);
  const created = { ...backup, name: 'cdrviewer-backup-20261221-141517.tar.gz' };
  replies.push(json({ backup: created, warnings: ['one', 'two'] }), json({ ...list, backups: [created, backup] }));
  const creating = $('backup-save').onclick();
  assert.equal(post(1, 'backupCreate'), context.stateOfPanel().backupController.signal);
  assert.match($('backup-status').textContent, /Создаём/);
  checkBusy(true);
  context.createServerBackup();
  context.downloadBackup();
  context.deleteBackup(archiveName);
  await creating;
  assert.deepEqual(confirmations, []);
  assert.equal(requests.length, 3);
  post(2, 'backupList');
  assert.deepEqual(toasts, ['one two']);
  assert.ok($('backup-status').textContent.includes(created.name));
  assert.match($('backup-status').textContent, /1\.5 КБ/);
  assert.ok($('backup-list').innerHTML.includes(`data-backup-delete="${created.name}"`));
  assert.equal($('backup-empty').hidden, true);
  assert.equal($('backup-error').hidden, true);
  for (const id of ['backup-save', 'backup-refresh', 'backup-download']) assert.equal($(id).disabled, false);
  assert.doesNotMatch($('backup-list').innerHTML, /\bdisabled\b/);
  assert.equal(timers.size, 0);
});

test('creation rejects malformed success, network failure and 401 without auto-retrying', async () => {
  const { $, replies, unauthorized, requests } = await admin();
  for (const [reply, message] of [
    [json({ backup: {} }), /некорректный результат/],
    [() => { throw new TypeError('network'); }, /Сервер недоступен/],
    [json({ error: 'Сеанс истёк' }, 401), /Сеанс истёк/],
  ]) {
    replies.push(reply);
    await $('backup-save').onclick();
    assert.equal($('backup-error').hidden, false);
    assert.match($('backup-error').textContent, message);
    assert.equal($('backup-save').disabled, false);
  }
  assert.deepEqual(unauthorized, [[401, 13]]);
  assert.equal(requests.length, 4);
});

for (const [id, action, ms, message] of [
  ['backup-save', 'backupCreate', 40000, /Обновите список/],
  ['backup-download', 'backupDownload', 90000, /Скачивание заняло/],
  ['version-check', 'checkVersion', 15000, /Проверка версии заняла/],
]) {
  test(`${action} timeout aborts the request, displays an error and unlocks controls`, async () => {
    const { $, replies, fire, post, timers, urls } = await admin();
    replies.push(signal => new Promise((resolve, reject) => {
      signal.addEventListener('abort', () => reject(signal.reason), { once: true });
    }));
    const pending = $(id).onclick();
    const signal = post(1, action, action === 'checkVersion' ? { refresh: true } : {});
    assert.equal($(id).disabled, true);
    assert.equal(signal.aborted, false);
    fire(ms);
    await pending;
    assert.equal(signal.aborted, true);
    assert.equal($(id).disabled, false);
    const prefix = id.split('-')[0];
    assert.equal($(`${prefix}-error`).hidden, false);
    assert.match($(`${prefix}-error`).textContent, message);
    assert.equal(timers.size, 0);
    assert.equal(urls.length, 0);
    assert.equal($(`${prefix}-status`).textContent, '', 'Finished operations must clear the in-progress message');
  });
}

test('new and delegated saved downloads use the response name and release the object URL', async () => {
  const { $, replies, post, downloads, revoked, urls, fire, timers, clickRow, confirmations, checkBusy } = await admin(populated);
  replies.push(gzip('Application/Gzip; charset=binary'), gzip());
  const pending = $('backup-download').onclick();
  checkBusy(true);
  assert.equal($('backup-save').disabled, true);
  assert.equal($('backup-refresh').disabled, true);
  assert.match($('backup-status').textContent, /Готовим архив/);
  post(1, 'backupDownload');
  await pending;
  assert.deepEqual(downloads, [{ tag: 'a', name: archiveName, href: 'blob:fixture/1', attached: true }]);
  assert.deepEqual(revoked, []);
  fire(1000);
  assert.deepEqual(revoked, ['blob:fixture/1']);
  clickRow('download');
  assert.deepEqual(confirmations, []);
  post(2, 'backupDownloadSaved', { name: archiveName });
  await tick();
  fire(1000);
  assert.deepEqual(urls, [{ size: 123 }, { size: 123 }]);
  assert.equal(downloads[1].name, archiveName);
  assert.deepEqual(revoked, ['blob:fixture/1', 'blob:fixture/2']);
  assert.equal($('backup-status').textContent, `Файл скачан: ${archiveName}`);
  assert.equal($('backup-download').disabled, false);
  checkBusy(false);
  assert.equal(timers.size, 0);
});

test('download rejects JSON, traversal, missing names, zero bytes and HTTP errors before creating URLs', async () => {
  const { $, replies, urls, downloads, unauthorized } = await admin();
  for (const [reply, message] of [
    [gzip('application/json'), /неожиданный ответ/],
    [gzip(undefined, `../${archiveName}`), /некорректное имя/],
    [gzip(undefined, ''), /некорректное имя/],
    [gzip(undefined, undefined, 0), /пустой архив/],
    [json({ error: 'Копия изменена' }, 409), /Копия изменена/],
    [json({ error: 'Повторите вход' }, 401), /Повторите вход/],
  ]) {
    replies.push(reply);
    await $('backup-download').onclick();
    assert.equal($('backup-error').hidden, false);
    assert.match($('backup-error').textContent, message);
    assert.equal($('backup-download').disabled, false);
  }
  assert.deepEqual(unauthorized, [[401, 13]]);
  assert.deepEqual(urls, []);
  assert.deepEqual(downloads, []);
});

test('download requires the complete gzip media type', async () => {
  const { $, replies, urls } = await admin();
  replies.push(gzip('application/gzip-invalid'));
  await $('backup-download').onclick();
  assert.deepEqual(urls, []);
  assert.match($('backup-error').textContent, /неожиданный ответ/);
});

test('late blobs and JSON cannot affect a reopened cabinet with the same login and CSRF', async () => {
  const { $, context, replies, post, urls, downloads, timers } = await admin();
  const { generation, owner } = context.stateOfPanel();
  let finishBlob, finishVersion;
  replies.push({ ...gzip(), blob: () => new Promise(resolve => { finishBlob = resolve; }) },
    new Promise(resolve => { finishVersion = resolve; }));
  const pending = [context.downloadBackup(archiveName), $('version-check').onclick()];
  await tick();
  assert.equal(typeof finishBlob, 'function', 'Response headers arrived and blob() is pending');
  const signal = post(1, 'backupDownloadSaved', { name: archiveName });
  context.clearCabinetState();
  assert.equal(signal.aborted, true);
  replies.push(json(list));
  context.cabinetData = context.account;
  context.renderCabinet();
  assert.equal(context.stateOfPanel().owner, owner);
  assert.ok(context.stateOfPanel().generation > generation);
  finishBlob({ size: 123 });
  finishVersion(json(update));
  await Promise.all(pending);
  await tick();
  assert.deepEqual(urls, []);
  assert.deepEqual(downloads, []);
  assert.equal($('backup-status').textContent, '');
  assert.equal($('version-command').textContent, '');
  assert.equal(context.stateOfPanel().versionResult, null);
  assert.equal(timers.size, 0);
});

test('manual version checks render cache metadata and hide the command for non-updates', async () => {
  const { $, context, replies, post, requests } = await admin();
  replies.push(json(update));
  const pending = $('version-check').onclick();
  assert.equal($('version-check').disabled, true);
  assert.match($('version-status').textContent, /Проверяем/);
  context.checkApplicationVersion();
  await pending;
  assert.equal(requests.length, 2);
  post(1, 'checkVersion', { refresh: true });
  assert.equal($('version-current').textContent, update.current);
  assert.equal($('version-result').hidden, false);
  assert.match($('version-summary').textContent, /Доступна версия 0\.5\.0/);
  assert.match($('version-meta').textContent, /GitHub Release.*Дата:.*Проверено:.*из кэша/);
  assert.equal($('version-link-wrap').hidden, false);
  assert.equal($('version-link').hidden, false);
  assert.equal($('version-link').href, update.url);
  assert.equal($('version-link').textContent, 'Страница релиза');
  assert.equal($('version-command-wrap').hidden, false);
  assert.equal($('version-copy').disabled, false);
  assert.equal($('version-command').textContent, update.command);
  for (const [status, latest, message] of [
    ['current', '0.4.5', /последняя версия 0\.4\.5/],
    ['ahead', '0.4.3', /новее.*0\.4\.3/],
    ['no_releases', null, /не опубликованы/],
  ]) {
    replies.push(json({ status, latest, current: update.current, source: 'tag', updateAvailable: false, command: null }));
    const checking = $('version-check').onclick();
    assert.equal($('version-command-wrap').hidden, true);
    await checking;
    assert.match($('version-summary').textContent, message);
    assert.match($('version-meta').textContent, /тег GitHub/);
    assert.doesNotMatch($('version-meta').textContent, /из кэша/);
    assert.equal($('version-command').textContent, '');
    assert.equal($('version-copy').disabled, true);
    assert.equal($('version-link-wrap').hidden, true);
    assert.equal($('version-link').href, '');
  }
});

test('tag link uses the commit date label and rejects untrusted GitHub URLs', async () => {
  const { $, replies } = await admin();
  const tag = { ...update, source: 'tag', dateSource: 'commit', url: 'https://github.com/lDemonik/cdrviewer/tree/0.5.0' };
  replies.push(json(tag));
  await $('version-check').onclick();
  assert.match($('version-meta').textContent, /тег GitHub.*Дата коммита:.*Проверено:/);
  assert.equal($('version-link-wrap').hidden, false);
  assert.equal($('version-link').hidden, false);
  assert.equal($('version-link').href, tag.url);
  assert.equal($('version-link').textContent, 'Тег на GitHub');
  for (const url of [null, 'javascript:alert(1)', 'http://github.com/lDemonik/cdrviewer/tree/v1.0.0',
    'https://github.com.evil.invalid/lDemonik/cdrviewer/tree/v1.0.0',
    'https://github.com/lDemonik/other/tree/v1.0.0', 'https://github.com/lDemonik/cdrviewer/issues/1',
    `${tag.url}/../other`, `${tag.url}?q=1`, `${tag.url}#fragment`, `${tag.url}" ${xss}`]) {
    replies.push(json({ ...tag, url, publishedAt: null, dateSource: null }));
    await $('version-check').onclick();
    assert.equal($('version-link-wrap').hidden, true, String(url));
    assert.equal($('version-link').hidden, true);
    assert.equal($('version-link').href, '');
    assert.equal($('version-link').textContent, '');
    assert.doesNotMatch($('version-meta').textContent, /Дата/);
  }
});

test('leaving the cabinet clears the previously displayed release link', async () => {
  const { $, replies, context } = await admin();
  replies.push(json(update));
  await $('version-check').onclick();
  assert.equal($('version-link').href, update.url);
  context.clearCabinetState();
  assert.equal($('version-link-wrap').hidden, true);
  assert.equal($('version-link').hidden, true);
  assert.equal($('version-link').textContent, '');
  assert.equal($('version-link').href ?? '', '');
});

test('a failed version check clears stale command and renders only plain error text', async () => {
  const { $, replies } = await admin();
  replies.push(json(update), json({ error: xss }, 429), json({ status: 'current' }));
  await $('version-check').onclick();
  await $('version-check').onclick();
  assert.equal($('version-error').textContent, xss);
  assert.equal($('version-error').innerHTML, '');
  assert.equal($('version-error').hidden, false);
  assert.equal($('version-status').textContent, '');
  assert.equal($('version-result').hidden, true);
  assert.equal($('version-command').textContent, '');
  await $('version-check').onclick();
  assert.match($('version-error').textContent, /некорректный результат/);
});

test('a late 401 from a previous session must not sign out the new administrator', async () => {
  const { $, account, context, replies } = await admin();
  runInContext(slice('async function handleUnauthorized(', 'async function refreshTemplatesForAccess('), context);
  context.loadAccount = async () => 'stale';
  let respond;
  const response = new Promise(resolve => { respond = resolve; });
  replies.push(response, response);
  const pending = [$('version-check').onclick(), $('backup-download').onclick()];
  context.accountSeq++;
  account.user = { login: 'other', admin: true };
  account.csrf = 'new-token';
  replies.push(json(list));
  context.renderCabinet();
  respond(json({ error: 'Old session expired' }, 401));
  await Promise.all(pending);
  assert.equal(account.user?.login, 'other');
  assert.equal(account.csrf, 'new-token');
});

test('copy uses Clipboard, falls back to selecting the command, and explains manual copy', async () => {
  const { $, replies, context } = await admin();
  const copied = [], selected = [];
  context.navigator.clipboard = { writeText: async text => copied.push(text) };
  await $('version-copy').onclick();
  assert.deepEqual(copied, []);
  replies.push(json(update));
  await $('version-check').onclick();
  await $('version-copy').onclick();
  assert.deepEqual(copied, [update.command]);
  assert.equal($('version-copy-status').textContent, 'Скопировано');
  context.navigator.clipboard.writeText = async () => { throw new Error('permission denied'); };
  context.document.createRange = () => ({ selectNodeContents(node) { this.node = node; } });
  context.window.getSelection = () => ({ removeAllRanges() {}, addRange: range => selected.push(range.node) });
  context.document.execCommand = action => action === 'copy';
  await $('version-copy').onclick();
  assert.deepEqual(selected, [$('version-command')]);
  assert.equal($('version-copy-status').textContent, 'Скопировано');
  delete context.navigator.clipboard;
  context.document.execCommand = () => false;
  await $('version-copy').onclick();
  assert.match($('version-copy-status').textContent, /Ctrl\+C/);
});

for (const change of ['login', 'csrf', 'logout', 'demotion']) {
  test(`${change} clears private state, aborts active requests and ignores late replies`, async () => {
    const { $, account, context, replies, requests, post } = await admin({ ...list, backups: [backup] });
    replies.push(json(update));
    await $('version-check').onclick();
    assert.equal($('version-command').textContent, update.command);
    const late = [];
    for (let i = 0; i < 3; i++) replies.push(() => new Promise(resolve => late.push(resolve)));
    const pending = [$('backup-refresh').onclick(), $('backup-save').onclick(), $('version-check').onclick()];
    const signals = requests.slice(-3).map(request => request.signal);
    assert.equal(late.length, 3);
    if (change === 'logout') {
      account.user = null;
      account.csrf = '';
      context.clearCabinetState();
    } else {
      if (change === 'demotion') account.user.admin = false;
      if (change === 'login') account.user.login = 'second';
      if (change === 'csrf') account.csrf = 'second-session';
      replies.push(json(list));
      context.renderCabinet();
    }
    assert.ok(signals.every(signal => signal.aborted));
    late[0](json({ ...list, backups: [backup] }));
    late[1](json({ backup }));
    late[2](json(update));
    await Promise.all(pending);
    await tick();
    const visible = change === 'login' || change === 'csrf';
    assert.equal($('maintenance-admin').hidden, !visible);
    assert.equal(requests.length, visible ? 6 : 5);
    if (visible) post(-1, 'backupList', {}, account.csrf);
    else assert.equal(context.stateOfPanel().owner, null);
    assert.equal($('backup-list').innerHTML, '');
    assert.equal($('backup-status').textContent, '');
    assert.equal($('version-result').hidden, true);
    assert.equal($('version-command').textContent, '');
    assert.equal(context.stateOfPanel().versionResult, null);
  });
}
