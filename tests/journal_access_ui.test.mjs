import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createContext, runInContext } from 'node:vm';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');

test('administrator cabinet exposes journal policy and per-user access controls', () => {
  const cabinet = dashboard.slice(dashboard.indexOf('<section id="cabinet-view"'), dashboard.indexOf('class="panel calls-panel"'));
  for (const id of ['journal-policy-form', 'journal-policy-standard', 'journal-policy-personal',
    'journal-policy-submit', 'journal-policy-status', 'journal-policy-error', 'user-journal-access',
    'user-journal-mode', 'user-journal-departments', 'user-journal-children', 'user-journal-masks',
    'user-journal-listen', 'user-journal-download', 'user-journal-read-comments',
    'user-journal-edit-comments', 'user-journal-export', 'user-journal-preview',
    'user-journal-preview-result', 'user-journal-warning']) {
    assert.ok(cabinet.includes(`id="${id}"`), `missing #${id}`);
  }
  assert.match(cabinet, /<th>Журнал звонков<\/th>/);
  assert.match(dashboard, /id="calls-access-note"/);
  assert.ok(styles.includes('.journal-access-fields{'));
  assert.ok(styles.includes('.calls-access-note{'));
});

const guards = source.slice(source.indexOf('function sectionProtected('), source.indexOf('async function handleUnauthorized('));

function viewContext(account) {
  const context = createContext({ account, ACCESS_VIEWS: ['calls', 'monitoring', 'analytics', 'directory'] });
  runInContext(`${guards}\naccount = ${JSON.stringify(account)};`, context);
  return context;
}

test('personal journal profile hides tabs and falls back to cabinet for none', () => {
  const access = { calls: true, monitoring: true, analytics: true, directory: false };
  const none = viewContext({ user: { login: 'op', journal: { policyMode: 'personal', mode: 'none', label: 'Нет доступа', revision: 'r', canView: false, canViewAnalytics: false, canViewMonitoring: false, canListen: false, canDownload: false, canReadComments: false, canEditComments: false, canExport: false } }, access });
  assert.equal(runInContext('sectionAllowed("calls")', none), false);
  assert.equal(runInContext('sectionAllowed("analytics")', none), false);
  assert.equal(runInContext('sectionAllowed("monitoring")', none), false);
  assert.equal(runInContext('sectionAllowed("directory")', none), true);
  assert.equal(runInContext('fallbackView()', none), 'directory');

  const allProtected = viewContext({ user: { login: 'op', journal: { policyMode: 'personal', mode: 'none', label: 'Нет доступа', revision: 'r', canView: false, canViewAnalytics: false, canViewMonitoring: false } }, access: { calls: true, monitoring: true, analytics: true, directory: true } });
  assert.equal(runInContext('sectionAllowed("directory")', allProtected), true, 'Address book contacts stay available after login');
  assert.equal(runInContext('fallbackView()', allProtected), 'directory');

  const own = viewContext({ user: { login: 'op', extension: '1101', journal: { policyMode: 'personal', mode: 'own', label: 'Только свои звонки', revision: 'r', canView: true, canViewAnalytics: false, canViewMonitoring: true, canListen: true, canDownload: false, canReadComments: true, canEditComments: false, canExport: false } }, access });
  assert.equal(runInContext('sectionAllowed("calls")', own), true);
  assert.equal(runInContext('sectionAllowed("analytics")', own), false);
  assert.equal(runInContext('fallbackView()', own), 'calls');
  assert.equal(runInContext('journalCan("canListen")', own), true);
  assert.equal(runInContext('journalCan("canDownload")', own), false);
  assert.equal(runInContext('journalCan("canEditComments")', own), false);
});

test('guest personal mode stays locked while standard mode keeps legacy switches', () => {
  const access = { calls: true, monitoring: false, analytics: true, directory: false };
  const guest = viewContext({ user: null, csrf: '', access });
  assert.equal(runInContext('sectionAllowed("calls")', guest), false);
  assert.equal(runInContext('sectionAllowed("monitoring")', guest), true);
  assert.equal(runInContext('fallbackView()', guest), 'monitoring');

  const standard = viewContext({ user: { login: 'op1', journal: { policyMode: 'standard', mode: 'all', label: 'Все звонки', revision: 'all' } }, access });
  assert.equal(runInContext('sectionAllowed("calls")', standard), true);
  assert.equal(runInContext('sectionAllowed("analytics")', standard), true);
  assert.equal(runInContext('journalCan("canExport")', standard), true);
});

test('journal UI hides forbidden comment and recording controls and clears data on rights change', () => {
  assert.match(source, /const recording = call\.recording && canListen/);
  assert.match(source, /const comment = canReadComments/);
  assert.match(source, /canEditComments[\s\S]*?data-comment/);
  assert.match(source, /X-CSRF-Token': account\.csrf/);
  assert.match(source, /function invalidateAccessData\(\)/);
  assert.match(source, /audio\.removeAttribute\('src'\)/);
  assert.match(source, /response\.status === 403/);
  assert.match(source, /setRow\('\[data-filter-row="userfield"\]', canReadComments\)/);
  assert.match(source, /setRow\('#recorded-only-row', canListen\)/);
  assert.match(source, /querySelectorAll\?\.\('\[data-col="recording"\]'\)/);
  assert.match(source, /data-filter-row="\$\{row\.field \|\| row\.kind\}"/);
  assert.match(dashboard, /data-col="recording"/);
  assert.match(dashboard, /data-col="comment"/);
  assert.match(source, /cabinetPost\('previewJournalAccess'/);
  assert.match(source, /cabinetPost\('saveJournalMode'/);
});
