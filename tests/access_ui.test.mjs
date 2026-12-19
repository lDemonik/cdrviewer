import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');

test('administrator cabinet has access switches for every main section', () => {
  const cabinet = dashboard.slice(dashboard.indexOf('<section id="cabinet-view"'), dashboard.indexOf('class="panel calls-panel"'));
  assert.match(cabinet, /id="access-admin"/);
  assert.match(cabinet, /id="access-form"/);
  assert.match(cabinet, /id="access-status"/);
  assert.match(cabinet, /id="access-error"/);
  for (const section of ['calls', 'monitoring', 'analytics', 'directory']) {
    assert.match(cabinet, new RegExp(`data-access-section="${section}"`), `missing switch for ${section}`);
    assert.match(cabinet, new RegExp(`data-access-state="${section}"`), `missing state label for ${section}`);
  }
  assert.ok(cabinet.indexOf('id="access-admin"') < cabinet.indexOf('id="cabinet-stats"'), 'access panel is before statistics');
  assert.match(dashboard, /id="locked-view"[\s\S]*id="locked-login"/);
  assert.match(styles, /\.access-form\{[^}]*padding:var\(--ui-pad\)/);
  assert.match(styles, /\.access-row\{[^}]*border:1px solid var\(--ui-border\)/);
  assert.match(styles, /\.access-row\.is-protected\{/);
  assert.match(styles, /\.access-row input\{[^}]*accent-color:var\(--green\)/);
});

function accessContext(account, view = 'calls') {
  const elements = {
    'nav-cabinet': { hidden: true },
    'save-filter-template': { hidden: true },
    'account-label': { textContent: '' },
    'account-button': { title: '' },
  };
  const nav = ['calls', 'monitoring', 'analytics', 'directory', 'cabinet'].map(viewName => ({ dataset: { view: viewName }, hidden: false }));
  const redirects = [];
  const context = createContext({
    account,
    booted: false,
    state: { view },
    $: id => elements[id],
    document: { querySelectorAll: selector => selector === '.nav [data-view]' ? nav : [] },
    directoryExtensions: [],
    refreshDirectoryView: () => {},
    setView: target => { redirects.push(target); context.state.view = target; },
    toast: () => {},
    renderAccount: () => {},
  });
  const helpers = source.slice(source.indexOf('let account ='), source.indexOf('let filterTemplates'))
    + '\n' + source.slice(source.indexOf('let booted = false;'), source.indexOf('async function refreshTemplatesForAccess'))
    + '\n' + source.slice(source.indexOf('function renderAccount()'), source.indexOf('\nfunction renderFilterTemplates('));
  runInContext(`${helpers}\naccount = ${JSON.stringify(account)};\nbooted = true;\nrenderAccount();`, context);
  return { context, elements, nav, redirects };
}

test('hidden sections disappear from navigation before login and return after login', () => {
  const { context, elements, nav, redirects } = accessContext({ user: null, csrf: '', access: { calls: true, monitoring: false, analytics: true, directory: false } }, 'monitoring');
  assert.equal(nav.find(button => button.dataset.view === 'calls').hidden, true);
  assert.equal(nav.find(button => button.dataset.view === 'monitoring').hidden, false);
  assert.equal(nav.find(button => button.dataset.view === 'analytics').hidden, true);
  assert.equal(nav.find(button => button.dataset.view === 'directory').hidden, false);
  assert.equal(nav.find(button => button.dataset.view === 'cabinet').hidden, true);
  assert.equal(elements['nav-cabinet'].hidden, true);
  assert.deepEqual(redirects, []);

  runInContext(`account.user = { login: 'op1', name: 'Оператор' };\nrenderAccount();`, context);
  assert.equal(nav.find(button => button.dataset.view === 'calls').hidden, false);
  assert.equal(nav.find(button => button.dataset.view === 'analytics').hidden, false);
  assert.equal(nav.find(button => button.dataset.view === 'cabinet').hidden, false);
  assert.equal(elements['save-filter-template'].hidden, false);
  assert.match(elements['account-label'].textContent, /Оператор/);
});

test('guests fall back to the first public section or the locked view', () => {
  const guest = accessContext({ user: null, csrf: '', access: { calls: true, monitoring: false, analytics: true, directory: false } }, 'analytics');
  assert.equal(runInContext('fallbackView()', guest.context), 'monitoring');
  assert.deepEqual(guest.redirects, ['monitoring']);

  const allHidden = accessContext({ user: null, csrf: '', access: { calls: true, monitoring: true, analytics: true, directory: true } });
  assert.equal(runInContext('fallbackView()', allHidden.context), 'locked');
  assert.deepEqual(allHidden.redirects, ['locked']);

  const allPublic = accessContext({ user: null, csrf: '', access: {} }, 'monitoring');
  assert.equal(runInContext('fallbackView()', allPublic.context), 'calls');
  assert.equal(runInContext('sectionAllowed("analytics")', allPublic.context), true);
  assert.equal(runInContext('sectionAllowed("cabinet")', allPublic.context), false);
});

test('access switches render for administrators and update state labels', () => {
  const code = source.slice(source.indexOf('function syncAccessRow('), source.indexOf('\nfunction renderCabinet('));
  const rows = {};
  const states = {};
  const inputs = ['calls', 'monitoring', 'analytics', 'directory'].map(section => {
    rows[section] = { classes: new Set(), classList: { toggle: (name, on) => on ? rows[section].classes.add(name) : rows[section].classes.delete(name) } };
    states[section] = { textContent: '' };
    return { dataset: { accessSection: section }, checked: false, closest: () => rows[section] };
  });
  const panel = { hidden: true };
  const status = { textContent: 'old' };
  const error = { hidden: false };
  const context = createContext({
    account: { access: {} },
    accessAdminKey: '',
    $: id => ({ 'access-admin': panel, 'access-status': status, 'access-error': error }[id]),
    document: {
      querySelectorAll: selector => selector === '[data-access-section]' ? inputs : [],
      querySelector: selector => states[selector.match(/data-access-state="(\w+)"/)?.[1]] || null,
    },
  });
  runInContext(`${code}\nrenderAccessAdmin({ user: { admin: true }, access: { calls: true, analytics: true, monitoring: false, directory: false } });`, context);
  assert.equal(panel.hidden, false);
  assert.equal(status.textContent, '');
  assert.equal(error.hidden, true);
  const bySection = Object.fromEntries(inputs.map(input => [input.dataset.accessSection, input]));
  assert.equal(bySection.calls.checked, true);
  assert.equal(bySection.analytics.checked, true);
  assert.equal(bySection.monitoring.checked, false);
  assert.equal(states.calls.textContent, 'Только после входа');
  assert.equal(states.monitoring.textContent, 'Открыт всем');
  assert.ok(rows.calls.classes.has('is-protected'));
  assert.equal(rows.monitoring.classes.has('is-protected'), false);

  runInContext('renderAccessAdmin({ user: { admin: false }, access: {} });', context);
  assert.equal(panel.hidden, true);
});

test('monitoring and directory poll section-specific endpoints through the access guard', () => {
  const loadQueue = source.slice(source.indexOf('async function loadQueue()'), source.indexOf('function stopQueue()'));
  const loadDirectory = source.slice(source.indexOf('async function loadDirectory()'), source.indexOf('function stopDirectory()'));
  assert.match(loadQueue, /queue\.php\?section=monitoring/);
  assert.match(loadDirectory, /queue\.php\?section=directory/);
  assert.match(loadQueue, /handleUnauthorized\(response/);
  assert.match(loadDirectory, /handleUnauthorized\(response/);
  const onsubmit = source.slice(source.indexOf("$('access-form').onsubmit"), source.indexOf("$('locked-login').onclick"));
  assert.match(onsubmit, /cabinetPost\('saveAccess'/);
  assert.match(onsubmit, /account\.access = data\.access/);
  assert.match(source, /loadAccount[\s\S]*refreshTemplatesForAccess/);
  assert.match(source, /function setView\(view\) \{\s*if \(!currentViewAllowed\(view\)\)/);
});
