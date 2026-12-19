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
  assert.match(content.innerHTML, /--department-depth:1/);
  assert.match(content.innerHTML, /active/);
  // Nesting is drawn by the indented row and the tree guide, not by invisible non-breaking spaces.
  assert.match(styles, /\.directory-department\.nested::before\{content:"└"/);
  assert.match(styles, /padding:0 var\(--space-2\) 0 calc\(var\(--space-2\) \+ var\(--department-depth,0\) \* var\(--space-4\)\)/);
});
