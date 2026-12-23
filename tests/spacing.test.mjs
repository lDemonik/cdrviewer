import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const ui = styles.slice(styles.indexOf('/* UI spacing system'));

test('global spacing tokens are defined', () => {
  assert.ok(styles.includes('--space-1:4px'));
  assert.ok(styles.includes('--space-2:8px'));
  assert.ok(styles.includes('--space-3:12px'));
  assert.ok(styles.includes('--space-4:16px'));
  assert.ok(styles.includes('--space-5:24px'));
  assert.ok(styles.includes('--ui-gap:var(--space-3)'));
  assert.ok(styles.includes('--ui-pad:var(--space-3)'));
  assert.ok(styles.includes('--ui-control-gap:var(--space-2)'));
  assert.ok(styles.includes('--ui-button-height:32px'));
  assert.ok(styles.includes('--ui-button-pad-x:14px'));
  assert.ok(styles.includes('--cabinet-gap:var(--ui-gap)'));
  assert.ok(styles.includes('--cabinet-pad:var(--ui-pad)'));
  assert.doesNotMatch(styles, /--cabinet-gap:12px|--cabinet-pad:12px/);
});

test('widgets, controls and buttons use shared spacing tokens', () => {
  assert.ok(ui.length > 0, 'missing UI spacing section');
  assert.match(ui, /\.panel-heading\{padding:var\(--ui-pad\) var\(--ui-pad\) 0;gap:var\(--ui-gap\)\}/);
  assert.match(ui, /\.filters\{padding:0 var\(--ui-pad\) var\(--ui-pad\);gap:var\(--ui-control-gap\)/);
  assert.match(ui, /\.metrics\{gap:var\(--ui-gap\)\}/);
  assert.match(ui, /\.overview\{gap:var\(--ui-gap\);margin:var\(--ui-gap\) 0\}/);
  assert.match(ui, /\.page-heading\{gap:var\(--ui-gap\);margin-bottom:var\(--ui-gap\)\}/);
  assert.match(ui, /\.call-route\{gap:var\(--ui-gap\);padding:var\(--ui-pad\)\}/);
  assert.match(ui, /\.button\{min-height:var\(--ui-button-height\);padding:0 var\(--ui-button-pad-x\);gap:var\(--ui-control-gap\)\}/);
  assert.match(ui, /\.sf-actions\{gap:var\(--ui-control-gap\) var\(--ui-gap\)\}/);
  assert.match(ui, /\.sf-template-controls,.+\.queue-tools\{gap:var\(--ui-control-gap\)\}/);
  assert.match(ui, /\.login-form input\{height:var\(--ui-button-height\)\}/);
  assert.match(styles, /\.queue-groups\.many \.queue-members\{[^}]*padding:var\(--space-1\) 6px/);
  assert.match(ui, /\.user-form\{[^}]*align-items:end;[^}]*padding:var\(--cabinet-pad\)/);
  assert.match(ui, /#user-form\{[^}]*gap:var\(--ui-control-gap\)/);
  assert.match(ui, /\.user-actions\{display:flex;flex-wrap:wrap;gap:var\(--ui-control-gap\)/);
  assert.match(dashboard, /styles\.css\?v=20261223-60/);
});

test('each live widget filters itself with a full-width search field', () => {
  assert.match(dashboard, /id="queue-filter"[^>]*aria-label="Фильтр по очередям и их абонентам"/);
  assert.match(dashboard, /id="internal-filter"[^>]*aria-label="Фильтр по внутренним абонентам"/);
  // The shared filter above both widgets is gone: a queue query must not hide subscribers.
  assert.doesNotMatch(dashboard, /id="live-filter"/);
  const row = styles.match(/\.queue-filter-row\{[^}]*\}/)[0];
  assert.match(row, /padding:0 var\(--ui-pad\) var\(--ui-gap\)/);
  assert.match(styles, /\.live-filter\{[^}]*width:100%[^}]*height:var\(--ui-button-height\)/);
});

test('internal subscriber rows keep the monitor icons next to the status', () => {
  const row = styles.match(/\.internal-members>li\{[^}]*\}/)[0];
  const name = styles.match(/\.internal-members>li>div:first-child\{[^}]*\}/)[0];
  assert.doesNotMatch(row, /justify-content:space-between/, 'row must not spread its parts apart');
  assert.match(row, /gap:var\(--space-2\)/);
  // Only the name block grows: the icon block is a div too, and sharing the free space left a gap before the icons.
  assert.match(name, /flex:1/, 'the name takes the free space, so controls stay together');
  assert.match(styles, /\.internal-members \.queue-member-actions\{margin:0;flex-shrink:0\}/);
});

test('a long subscriber list wraps into readable columns', () => {
  assert.match(styles, /\.live-widgets\.wide \.internal-members\{display:grid;grid-template-columns:repeat\(auto-fit,minmax\(min\(280px,100%\),1fr\)\)/);
  assert.match(styles, /\.live-widgets\.wide \.internal-members \.queue-status\{font-size:0/, 'the status shrinks to its dot in the dense list');
  assert.match(styles, /\.live-widgets\.wide \.internal-members>li>div:first-child\{flex-wrap:nowrap;overflow:hidden\}/);
});

test('compact queue rows keep the monitor buttons', () => {
  // Columns pack the tiles upwards, so a short queue leaves no hole beside a tall one.
  assert.match(styles, /\.queue-groups\.many\{columns:290px;column-gap:var\(--ui-gap\);padding:0 var\(--ui-pad\)\}/);
  assert.match(styles, /\.queue-groups\.many \.queue-group\{break-inside:avoid;margin:0 0 var\(--ui-gap\)/, 'a tile never splits across columns');
  assert.match(styles, /\.queue-groups\.many \.queue-member-actions\{margin:0 0 0 auto;flex-shrink:0\}/);
  assert.doesNotMatch(styles, /\.queue-groups\.many \.queue-member-actions\{display:none\}/, 'listening stays reachable when several queues are shown');
  assert.match(styles, /\.queue-groups\.many \.queue-member-title\{[^}]*flex:0 1 auto/);
});

test('a single queue keeps the same single-line member rows as the overload state', () => {
  assert.match(styles, /\.queue-groups:not\(\.many\) \.queue-members\{grid-template-columns:repeat\(auto-fit,minmax\(min\(280px,100%\),1fr\)\)/);
  assert.match(styles, /\.queue-groups:not\(\.many\) \.queue-member\{[^}]*display:flex[^}]*min-height:26px/, 'the name, extension and status share one row');
  assert.match(styles, /\.queue-groups:not\(\.many\) \.queue-member-state\{order:-1/, 'the status dot leads the row as in the compact list');
  assert.match(styles, /\.queue-groups:not\(\.many\) \.queue-member-actions\{margin:0 0 0 auto;flex-shrink:0\}/);
  assert.doesNotMatch(styles, /\.queue-groups:not\(\.many\) \.queue-member::before/, 'the row carries its own dot');
});

test('queue tiles and the subscriber list share one rounded container', () => {
  assert.match(styles, /\.queue-groups:not\(\.many\) \.queue-group\{border:1px solid var\(--ui-border\);border-radius:var\(--ui-radius\);overflow:hidden;background:#fff;margin:0 0 var\(--ui-gap\)\}/, 'a single queue is a tile like the overload ones');
  assert.match(styles, /\.queue-groups:not\(\.many\) \.queue-summary\{border-top:0\}/, 'the tile border replaces the inner header line');
  assert.match(styles, /\.internal-members\{[^}]*border:1px solid var\(--ui-border\);border-radius:var\(--ui-radius\)/, 'subscribers sit in a rounded widget in both states');
});

test('journal, analytics and the cabinet share one frame, icon size and heading step', () => {
  // One set of container values for every section instead of per-view numbers.
  assert.ok(styles.includes('--ui-border:#e3ebe6'));
  assert.ok(styles.includes('--ui-radius:8px'));
  assert.ok(styles.includes('--ui-icon-size:24px'));
  assert.ok(styles.includes('--ui-icon-radius:5px'));
  assert.ok(styles.includes('--ui-icon-line:#dbe9e1'));
  assert.match(styles, /\.panel\{background:white;border:1px solid var\(--ui-border\);border-radius:var\(--ui-radius\)/, 'panels use the shared frame');
  assert.match(styles, /\.insight-card\{[^}]*border:1px solid var\(--ui-border\);border-radius:var\(--ui-radius\)/);
  assert.match(styles, /\.queue-groups\.many \.queue-group\{[^}]*border:1px solid var\(--ui-border\);border-radius:var\(--ui-radius\)/);
  // Every icon button is the same 24px square, whatever the section.
  assert.match(styles, /\.icon-button\{[^}]*border:1px solid var\(--ui-icon-line\);border-radius:var\(--ui-icon-radius\);width:var\(--ui-icon-size\);height:var\(--ui-icon-size\)[^}]*padding:0/, 'refresh and dialog icons share the monitor frame');
  assert.match(styles, /\.icon-button svg\{width:14px;height:14px\}/);
  assert.match(styles, /\.queue-tools \.icon-button\{width:var\(--ui-icon-size\);height:var\(--ui-icon-size\)\}/);
  // Headings keep one padding and one title size.
  assert.match(styles, /\.panel-heading\{padding:var\(--ui-pad\) var\(--ui-pad\) 0/);
  assert.match(styles, /\.table-heading\{padding:var\(--ui-pad\) var\(--ui-pad\) 0\}/);
  assert.match(styles, /\.queue-heading\{padding:var\(--ui-gap\) var\(--ui-pad\);gap:var\(--ui-gap\)\}/);
  assert.match(styles, /\.queue-heading h2\{font-size:13px\}/);
  assert.match(styles, /\.analytics-block-heading h2\{font-size:13px\}/);
  assert.match(styles, /#cabinet-view \.queue-heading[^{]*\{padding:var\(--cabinet-pad\)\}/);
  // Dense table rows are the same height in the journal, the cabinet and the address book.
  assert.match(styles, /\.cdr-table td\{height:var\(--ui-button-height\)/);
  assert.match(styles, /\.admin-table td\{height:var\(--ui-button-height\)/);
  // The address book shows one card per extension with the same border and radius as every panel.
  assert.match(styles, /\.directory-card\{[^}]*border:1px solid var\(--ui-border\);border-radius:var\(--ui-radius\)/);
  assert.match(styles, /\.directory-cards\{display:grid;grid-template-columns:repeat\(auto-fill,minmax\(min\(220px,100%\),1fr\)\)/);
});

test('the queue and the subscriber list share the width by their content', () => {
  // A single short queue no longer holds two thirds of the row while the subscriber list is squeezed.
  assert.match(styles, /\.live-widgets\{display:grid;grid-template-columns:minmax\(0,auto\) minmax\(min\(320px,100%\),1fr\)/, 'the queue column shrinks to its content');
  assert.match(styles, /\.live-widgets\.wide\{grid-template-columns:minmax\(0,1fr\)\}/, 'many queues still take the full width');
});

test('journal icon buttons share the 24px frame of the monitor buttons', () => {
  assert.match(styles, /\.queue-member-actions \.monitor-button\{[^}]*width:24px;height:24px[^}]*border:1px solid #dbe9e1;border-radius:5px/);
  assert.match(styles, /\.cdr-table \.recording-button\{[^}]*width:24px;height:24px[^}]*border:1px solid #dbe9e1;border-radius:5px/, 'the play button matches a monitor button');
  assert.match(styles, /\.recording-download\{[^}]*width:24px;height:24px;border:1px solid #dbe9e1;border-radius:5px/, 'the download icon sits in the same frame');
  assert.match(styles, /\.cdr-table \.row-open\{[^}]*width:24px;height:24px[^}]*border:1px solid #dbe9e1;border-radius:5px/, 'the details button drops its one-off size');
  assert.match(styles, /\.cdr-table \.recording-button svg\{width:14px;height:14px/, 'both glyphs use the 14px icon size');
  assert.match(styles, /\.recording-actions \.recording-download svg\{width:14px;height:14px\}/);
});
