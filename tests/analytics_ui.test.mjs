import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');

test('analytics period presets follow the journal order', () => {
  const form = dashboard.match(/<form id="analytics-dates"[^>]*>[\s\S]*?<\/form>/)?.[0];
  assert.ok(form);
  assert.deepEqual([...form.matchAll(/data-period="([^"]+)"/g)].map(match => match[1]),
    ['yesterday', 'today', 'week', 'month']);
  assert.ok(source.includes("setAnalyticsPeriod('today');"));
});

test('analytics keeps only the report essentials', () => {
  const ids = ['quality-title', 'missed-without', 'callback-average', 'queue-average', 'queue-sla',
    'queue-abandoned', 'queue-max', 'missed-numbers-button', 'missed-numbers-dialog'];
  for (const id of ids) assert.ok(dashboard.includes(`id="${id}"`), `missing analytics element #${id}`);

  for (const id of ['queue-reasons-body', 'clients-title', 'numbers-body', 'operators-body',
    'pauses-panel', 'duration-bars', 'analytics-sla', 'analytics-work-start', 'analytics-work-end',
    'load-title', 'peak-max', 'after-total', 'after-missed', 'weekend-total', 'heatmap', 'peak-chart']) {
    assert.ok(!dashboard.includes(`id="${id}"`), `removed analytics element #${id} is back`);
  }
  assert.ok(!dashboard.includes('Нагрузка'), 'the load section is gone');
  assert.ok(!dashboard.includes('name="analytics-work-day"'), 'the work-day settings are gone');
  assert.ok(!dashboard.includes('Настройки отчёта'));
  assert.ok(!dashboard.includes('Причины выхода из очереди'));
  assert.ok(!dashboard.includes('Команда на связи'));
  assert.ok(!dashboard.includes('Паузы сотрудников'));

  for (const className of ['insight-card', 'metric-change']) {
    assert.ok(styles.includes(`.${className}`), `missing analytics style .${className}`);
  }
  assert.ok(!styles.includes('.analytics-settings'));
  assert.ok(dashboard.includes('styles.css?v=20261223-55'));
  assert.ok(dashboard.includes('app.js?v=20261223-51'));
  assert.ok(source.includes('./domain.js?v=20261223-51'));
  assert.ok(dashboard.includes('id="analytics-loading"'));
  assert.ok(dashboard.includes('Пропущено без перезвона сегодня'));
  assert.ok(dashboard.includes('Брошенные клиентом'));
  assert.ok(dashboard.includes('title="Клиент положил трубку, не дождавшись ответа"'));

  const opens = (dashboard.match(/<section\b/g) || []).length;
  const closes = (dashboard.match(/<\/section>/g) || []).length;
  assert.equal(opens, closes, 'every section is closed, so the journal is not nested in analytics');
  const analytics = dashboard.slice(dashboard.indexOf('id="analytics-view"'), dashboard.indexOf('id="cabinet-view"'));
  assert.equal((analytics.match(/<section\b/g) || []).length,
    (analytics.match(/<\/section>/g) || []).length, 'analytics closes before the cabinet');
});

test('analytics requests use the fixed SLA and working schedule', () => {
  const paramsSource = source.slice(source.indexOf('const ANALYTICS_SLA'), source.indexOf('async function loadAnalytics()'));
  const fields = {
    'analytics-from': { value: '2026-11-01' },
    'analytics-to': { value: '2026-11-05' },
  };
  const result = JSON.parse(runInNewContext(
    `${paramsSource}\nJSON.stringify(Object.fromEntries(analyticsParams()));`,
    { $: id => fields[id], URLSearchParams }));
  assert.deepEqual(result, {
    from: '2026-11-01', to: '2026-11-05', view: 'analytics', profile: 'dashboard', sla: '30',
    work_days: '1,2,3,4,5', work_start: '09:00', work_end: '18:00',
  });
  const load = source.slice(source.indexOf('async function loadAnalytics()'), source.indexOf('function setText('));
  assert.match(source, /function stopAnalytics\(\)/);
  assert.match(load, /signal: controller\.signal/);
  assert.match(load, /document\.hidden/);
  assert.doesNotMatch(load, /setConnection\(true, 'Загрузка…'\)/, 'analytics uses its local loading indicator');
  assert.match(source, /view !== 'analytics' && typeof stopAnalytics === 'function'\) stopAnalytics\(\)/);
});

test('missed without callback is shown for today and opens the number list', () => {
  const render = source.slice(source.indexOf('function plural('), source.indexOf('function setCabinetStatsPeriod('));
  assert.match(render, /current\.withoutCallback/);
  assert.match(render, /withoutNumbers/);
  assert.match(render, /missed-numbers-button/);
  assert.match(render, /function showMissedNumbers/);
  assert.match(render, /Клиент не дождался ответа/);

  const fields = {
    'missed-without': { textContent: '' },
    'missed-without-detail': { textContent: '' },
    'missed-numbers-button': { hidden: true },
    'callback-average': { textContent: '' },
    'callback-detail': { textContent: '' },
    'callback-change': { className: '', title: '' },
  };
  const setText = (id, value) => { if (fields[id]) fields[id].textContent = value; };
  const setChange = () => {};
  const EMPTY = { missed: 0, withoutCallback: 0, uniqueCount: 0, withoutUniqueCount: 0,
    callbackCount: 0, callbackAvgMinutes: 0, withoutNumbers: [], buckets: { 15: 0, 60: 0, more: 0 } };
  const context = { $: id => fields[id], setText, setChange, EMPTY_CALLBACKS: EMPTY, e: value => String(value) };
  runInNewContext(`${render}\nrenderMissed({ callbackCount: 0, callbackAvgMinutes: 0, buckets: { 15: 0, 60: 0, more: 0 } }, null, { withoutCallback: 2, missed: 5, withoutUniqueCount: 2, withoutNumbers: [] });`, context);
  assert.equal(fields['missed-without'].textContent, 2);
  assert.equal(fields['missed-without-detail'].textContent, 'из 5 пропущенных сегодня · 2 номера');
  assert.equal(fields['missed-numbers-button'].hidden, false);

  const forms = runInNewContext(`${render}\n[plural(1, 'номер', 'номера', 'номеров'), plural(3, 'номер', 'номера', 'номеров'), plural(11, 'номер', 'номера', 'номеров'), plural(24, 'номер', 'номера', 'номеров')].join(',');`, context);
  assert.equal(forms, 'номер,номера,номеров,номера');
});

test('showMissedNumbers lists the number and the time', () => {
  const show = source.slice(source.indexOf('function showMissedNumbers('), source.indexOf('function setCabinetStatsPeriod('));
  const target = { innerHTML: '' };
  const dialog = { showModal() {} };
  const context = { analytics: { today: { withoutNumbers: [{ number: '123', time: '2026-11-13 10:00:00' }] } },
    $: id => id === 'missed-numbers' ? target : dialog, e: value => String(value) };
  runInNewContext(`${show}\nshowMissedNumbers();`, context);
  assert.match(target.innerHTML, /info-warning/);
  assert.match(target.innerHTML, /123/);
  assert.match(target.innerHTML, /10:00:00/);
});

test('changes against a tiny previous period show the absolute difference', () => {
  const change = source.slice(source.indexOf('function setChange('), source.indexOf('function syncAnalyticsSettings('));
  const field = { textContent: '', className: '', title: '' };
  const context = { $: () => field };
  runInNewContext(`${change}\nsetChange('total-change', 65, 1);`, context);
  assert.equal(field.textContent, '+64 к прошлому периоду');
  assert.equal(field.title, 'Было 1, стало 65');
  runInNewContext(`${change}\nsetChange('total-change', 130, 100);`, context);
  assert.equal(field.textContent, '+30% к прошлому периоду');
});
