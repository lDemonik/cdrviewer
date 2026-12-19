import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const queuePhp = readFileSync(new URL('../public/queue.php', import.meta.url), 'utf8');

test('monitoring is a separate tab with the live queue and subscriber widgets', () => {
  const nav = dashboard.slice(dashboard.indexOf('<nav'), dashboard.indexOf('</nav>'));
  assert.match(nav, /data-view="monitoring"[\s\S]*Мониторинг/);
  assert.ok(nav.indexOf('data-view="monitoring"') < nav.indexOf('data-view="analytics"'), 'monitoring comes before analytics');

  const monitoring = dashboard.slice(dashboard.indexOf('id="monitoring-view"'), dashboard.indexOf('id="analytics-view"'));
  assert.match(monitoring, /id="live-queue"/);
  assert.match(monitoring, /id="internal-widget"/);

  const analytics = dashboard.slice(dashboard.indexOf('id="analytics-view"'), dashboard.indexOf('id="cabinet-view"'));
  assert.doesNotMatch(analytics, /id="live-queue"|id="internal-widget"/, 'the live widgets are not part of the report');
});

test('the monitoring tab polls the public queue endpoint', () => {
  const loadQueue = source.slice(source.indexOf('async function loadQueue()'), source.indexOf('function stopQueue()'));
  assert.match(loadQueue, /state\.view !== 'monitoring'/, 'the live widgets load only on their own tab');
  assert.doesNotMatch(loadQueue, /state\.view !== 'analytics'/, 'the old analytics guard is gone');
  assert.match(loadQueue, /queueTimer = setTimeout\(loadQueue, 5000\)/);

  const setView = source.slice(source.indexOf('function setView('), source.indexOf('function renderChart('));
  assert.match(setView, /view === 'monitoring'\) loadQueue\(\)/);
  assert.match(setView, /\$\('monitoring-view'\)\.hidden = view !== 'monitoring'/);
  assert.match(setView, /view === 'cabinet' \|\| view === 'directory' \|\| view === 'monitoring'/, 'report export stays hidden on monitoring');

  // The endpoint is guarded by the configurable section access switch, not a hard-coded public route.
  assert.match(loadQueue, /queue\.php\?section=monitoring/);
  assert.match(queuePhp, /access\.php/);
  assert.match(queuePhp, /section === 'monitoring'/);
  assert.match(queuePhp, /cdr_access_requires\('monitoring'\)/);
});
