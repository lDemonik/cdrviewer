import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { escapeHtml } from '../public/assets/domain.js';

const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
const reset = source.match(/function resetFilters\(\) \{[\s\S]*?\n\}/)[0];
const change = source.match(/\$\('filter-template'\)\.onchange = \(\) => \{[\s\S]*?\n\};/)[0];

test('selecting no template uses the full reset and reloads the journal', () => {
  const state = { sort: 'duration', ascending: true, page: 4 };
  const select = { value: '' };
  const events = [];
  const context = {
    state,
    $: id => id === 'filter-template' ? select : {
      reset: () => events.push('form reset'),
    },
    updateFilterTemplateActions: () => events.push('actions'),
    syncSort: () => events.push('sort'),
    updateFilterCount: () => events.push('count'),
    setPeriod: period => events.push(period),
    load: summary => events.push(['load', summary]),
    applyFilterTemplate: () => events.push('apply'),
  };
  runInNewContext(`${reset}\n${change}`, context);
  select.onchange();
  assert.deepEqual(state, { sort: 'date', ascending: false, page: 1 });
  assert.deepEqual(events, ['actions', 'form reset', 'actions', 'sort', 'count', 'today', ['load', false]]);

  events.length = 0;
  select.value = 'saved-template';
  select.onchange();
  assert.deepEqual(events, ['actions', 'apply']);
});

test('the journal explains private saves and offers an accessible owner action beside the template list', () => {
  const controls = dashboard.match(/<div\b[^>]*id="filter-template-controls"[^>]*>[\s\S]*?<\/div>/)?.[0];
  assert.ok(controls);
  const select = controls.match(/<select\b[^>]*id="filter-template"[^>]*>/)?.[0];
  assert.match(select, /aria-label="Шаблоны фильтров"/);
  const status = controls.match(/<[^>]*id="filter-template-status"[^>]*>/)?.[0];
  assert.match(status, /role="status"/);
  assert.match(status, /\bhidden\b/);
  for (const id of ['toggle-filter-template-public', 'delete-filter-template', 'save-filter-template']) {
    const tag = controls.match(new RegExp(`<button\\b[^>]*id="${id}"[^>]*>`))?.[0];
    assert.match(tag, /type="button"/);
    assert.match(tag, /class="[^"]*\btext-button\b/);
    assert.match(tag, /\bhidden\b/);
  }
  const dialog = dashboard.match(/<form id="filter-template-form"[\s\S]*?<\/form>/)?.[0];
  assert.match(dialog, /(?:^|[\s>])личн|только вам/i);
  assert.match(dialog, /публичн|открыть доступ/i);
  assert.doesNotMatch(dialog, /будет доступен всем вошедшим/);
  assert.doesNotMatch(source, /Общий шаблон сохранён|Удалить общий шаблон|сохранять общие шаблоны фильтров/);
  assert.match(styles, /\.sf-template-controls\{[^}]*flex-wrap:wrap/);
  assert.match(styles, /\.sf-template-controls[^{]*\{[^}]*gap:var\(--ui-control-gap\)/);
});

function slice(start, end) {
  const first = source.indexOf(start), last = source.indexOf(end, first);
  assert.ok(first >= 0 && last > first, `missing template code between ${start} and ${end}`);
  return source.slice(first, last);
}

function template(id, isOwner, isPublic, filters = { src: '1101' }) {
  return { id, isOwner, isPublic, canDelete: isOwner, filters, name: `Шаблон <${id}>`, createdBy: isOwner ? 'author' : 'reader' };
}

function templateUI() {
  const items = [template('mine', true, false), template('other', false, true)];
  const posts = [], messages = [], loads = [];
  const select = {
    value: '',
    get innerHTML() { return this.html; },
    set innerHTML(html) { this.html = html; this.value = ''; },
  };
  const fields = [{ name: 'src', value: '' }, { name: 'userfield', value: '' }];
  fields.sort_field = { value: 'date' };
  fields.sort_order = { value: 'desc' };
  const dialog = { open: false, showModal() { this.open = true; }, close() { this.open = false; } };
  const elements = {
    'filter-template': select,
    'filter-template-dialog': dialog,
    'filter-template-form': { elements: { name: { value: 'Новый', focus() {} } }, reset() {} },
    'extra-filters': { elements: fields, reset() { select.value = ''; }, querySelector() { return null; } },
    'page-size': { value: '50' }, 'date-from': { value: '2026-01-01' }, 'date-to': { value: '2026-01-02' },
  };
  const $ = id => elements[id] ??= { hidden: true, disabled: false, textContent: '', setAttribute() {} };
  const context = {
    $, e: escapeHtml, AbortController, setTimeout, clearTimeout, FILTER_ROWS: [],
    account: { user: { login: 'author' }, csrf: 'session', access: {} },
    state: { view: 'calls', sort: 'date', ascending: false, page: 3 }, journal: { total: 0 },
    document: { getElementById: $, querySelectorAll: () => [] },
    FormData: class { constructor() { return [['src', '1101'], ['size', '50'], ['dst', '']]; } },
    toast: message => messages.push(message), confirm: () => true,
    activeJournalPeriod: () => '', syncJournalPeriod() {}, updateFilterCount() {}, syncSort() {},
    toggleExtra() {}, load: submit => loads.push(submit), resetFilters() {},
    fetch: async url => {
      assert.equal(url, 'cabinet.php?templates=1');
      return { ok: true, json: async () => ({ templates: structuredClone(items) }) };
    },
    cabinetPost: async (action, body) => {
      posts.push({ action, ...structuredClone(body) });
      if (action === 'saveFilterTemplate') {
        const saved = template('new', true, false, body.filters);
        items.push(saved);
        return { template: structuredClone(saved) };
      }
      const index = items.findIndex(item => item.id === body.id);
      if (action === 'deleteFilterTemplate') {
        items.splice(index, 1);
        return { deleted: true };
      }
      items[index].isPublic = body.isPublic;
      return { id: body.id, isPublic: body.isPublic };
    },
  };
  runInNewContext([
    slice('let filterTemplates', 'function normalizeAccount('),
    slice('function sectionProtected(', 'async function handleUnauthorized('),
    slice('async function refreshTemplatesForAccess(', 'async function cabinetPost('),
    slice('function accessOwnerKey()', 'function clearCabinetState()'),
    slice('function applyJournalRightsUI()', 'function openLogin()'),
  ].join('\n'), context);
  return { $, context, items, posts, messages, loads, select, dialog, fields,
    toggle: $('toggle-filter-template-public'), status: $('filter-template-status'), remove: $('delete-filter-template') };
}

test('only the owner can change or delete a selection; readers can still apply it', async () => {
  const { context, items, select, status, toggle, remove, posts, loads, fields } = templateUI();
  await context.loadFilterTemplates();
  assert.ok(status.hidden && toggle.hidden && remove.hidden);
  assert.match(select.innerHTML, /Шаблон &lt;other&gt;/);
  select.value = 'other';
  await select.onchange();
  assert.equal(fields[0].value, '1101');
  assert.deepEqual(loads, [true]);
  assert.ok(!status.hidden && toggle.hidden && remove.hidden);
  assert.match(status.textContent, /Публичный/);
  assert.match(status.textContent, /reader/);
  items[1].createdBy = context.account.user.login;
  await context.loadFilterTemplates();
  assert.ok(toggle.hidden && remove.hidden, 'a reused login alone must never expose owner actions');
  await toggle.onclick();
  await remove.onclick();
  assert.deepEqual(posts, [], 'hidden controls are also guarded inside their handlers');
});

test('publish, revoke and publish again keep the selection without rerunning the search', async () => {
  const { context, select, toggle, remove, status, posts, loads } = templateUI();
  await context.loadFilterTemplates('mine');
  assert.ok(!status.hidden && !toggle.hidden && !remove.hidden);
  assert.match(status.textContent, /Личный/);
  assert.match(status.textContent, /author/);
  for (const isPublic of [true, false, true]) {
    assert.equal(toggle.textContent.trim(), isPublic ? 'Сделать публичным' : 'Сделать личным');
    await toggle.onclick();
    assert.deepEqual(posts.at(-1), { action: 'setFilterTemplatePublic', id: 'mine', isPublic });
    assert.equal(select.value, 'mine');
    assert.match(status.textContent, isPublic ? /Публичный/ : /Личный/);
    assert.ok(!toggle.disabled && !toggle.hidden && !remove.hidden);
  }
  await remove.onclick();
  assert.deepEqual(posts.at(-1), { action: 'deleteFilterTemplate', id: 'mine' });
  assert.equal(select.value, '');
  assert.ok(status.hidden && toggle.hidden && remove.hidden);
  assert.deepEqual(loads, []);
});

test('saving from the journal starts private, selects the new item and excludes page size', async () => {
  const { $, context, dialog, posts, select, status, toggle } = templateUI();
  await context.loadFilterTemplates('other');
  $('save-filter-template').onclick();
  assert.ok(dialog.open);
  await $('filter-template-form').onsubmit({ preventDefault() {} });
  assert.equal(posts.length, 1);
  assert.equal(posts[0].action, 'saveFilterTemplate');
  assert.equal(posts[0].name, 'Новый');
  assert.deepEqual(posts[0].filters, { src: '1101' });
  assert.ok(posts[0].isPublic === undefined || posts[0].isPublic === false);
  assert.ok(!dialog.open && !toggle.hidden);
  assert.equal(select.value, 'new');
  assert.match(status.textContent, /Личный/);
});

test('a failed grant is retryable; duplicate clicks and a stale success cannot affect a new session', async () => {
  const { context, toggle, status, messages, select } = templateUI();
  await context.loadFilterTemplates('mine');
  context.cabinetPost = async () => { throw new Error('Доступ запрещён'); };
  await toggle.onclick();
  assert.match(messages.at(-1), /Доступ запрещён/);
  assert.match(status.textContent, /Личный/);
  assert.equal(toggle.disabled, false);
  let finish, requests = 0;
  const pending = new Promise(resolve => { finish = resolve; });
  context.cabinetPost = () => { requests++; return pending; };
  const first = toggle.onclick();
  assert.equal(toggle.disabled, true);
  const duplicate = toggle.onclick();
  context.account.csrf = 'next-session';
  context.invalidateAccessData();
  const before = messages.length;
  finish({ id: 'mine', isPublic: true });
  await Promise.all([first, duplicate]);
  assert.equal(requests, 1);
  assert.equal(messages.length, before);
  assert.equal(select.value, '');
  assert.ok(toggle.hidden && status.hidden);
  assert.doesNotMatch(select.innerHTML, /mine/);
});

test('a revoked template disappears on refresh; late failures from a previous user leave the new list intact', async () => {
  const { context, items, select, status, toggle, messages } = templateUI();
  await context.loadFilterTemplates('other');
  items.pop();
  await context.loadFilterTemplates();
  assert.equal(select.value, '');
  assert.ok(status.hidden && toggle.hidden);
  const fetch = context.fetch;
  let fail;
  context.fetch = () => new Promise((resolve, reject) => { fail = reject; });
  const late = context.loadFilterTemplates();
  context.account.user = { login: 'next' };
  context.invalidateAccessData();
  items.splice(0, items.length, template('current', false, true));
  context.fetch = fetch;
  await context.loadFilterTemplates('current');
  fail(new Error('old session'));
  await late;
  assert.equal(select.value, 'current');
  assert.equal(status.hidden, false);
  assert.deepEqual(messages, []);
});

test('applying a cached template respects newly restricted fields before populating the form', async () => {
  for (const filters of [{ userfield: 'Закрытый' }, { sort_field: 'comment' }, { recorded: '1' }]) {
    const { context, items, loads, fields, $ } = templateUI();
    items[1].filters = filters;
    await context.loadFilterTemplates('other');
    context.account.user.journal = { policyMode: 'personal', mode: 'own', canView: true,
      canReadComments: false, canListen: false };
    await context.applyFilterTemplate();
    assert.deepEqual(loads, []);
    assert.equal(fields[1].value, '');
    assert.notEqual($('recorded-only').checked, true);
    assert.notEqual(context.state.sort, 'comment');
  }
});
