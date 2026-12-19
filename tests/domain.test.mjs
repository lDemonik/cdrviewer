import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createDemoCalls } from './fixtures/demo-data.js';
import { localDate, periodDates, duration, talkDurationLabel, escapeHtml, callResult, chainLabel, QUEUE_STATUS, queueSummary } from '../public/assets/domain.js';

const now = new Date(2026, 10, 2, 15, 32);
const calls = createDemoCalls(now);
test('live queue distinguishes availability, conversations and pause flags', () => {
  const members = [
    {status: 'ready', paused: false, callsTaken: 3}, {status: 'paused', paused: true, callsTaken: 1},
    {status: 'talking', paused: true, callsTaken: 2}, {status: 'offline', paused: false, callsTaken: 0},
  ];
  assert.deepEqual(queueSummary(members), {total: 4, ready: 1, ringing: 0, talking: 1, paused: 2, calls: 6});
  assert.deepEqual(queueSummary([]), {total: 0, ready: 0, ringing: 0, talking: 0, paused: 0, calls: 0});
  assert.equal(queueSummary([{status: 'ready', paused: true}]).ready, 0);
  assert.deepEqual(queueSummary([
    {status: 'ringing', paused: false, callsTaken: 0}, {status: 'talking', paused: false, callsTaken: 1},
  ]), {total: 2, ready: 0, ringing: 1, talking: 1, paused: 0, calls: 1});
  assert.deepEqual(queueSummary([{status: 'ringing', paused: true, callsTaken: 0}]),
    {total: 1, ready: 0, ringing: 1, talking: 0, paused: 1, calls: 0});
  assert.equal(QUEUE_STATUS.ringing.label, 'Звонит');
  assert.equal(QUEUE_STATUS.ringing.className, 'ringing');
  assert.equal(QUEUE_STATUS.talking.label, 'Разговаривает');
  assert.equal(QUEUE_STATUS.ready.label, 'На линии');
  assert.equal(QUEUE_STATUS.paused.label, 'На паузе');
  assert.equal(QUEUE_STATUS.offline.label, 'Не в сети');
});
test('conversation duration labels use Russian second forms', () => {
  for (const [seconds, text] of [
    [0, '0 секунд'], [1, '1 секунда'], [2, '2 секунды'], [4, '4 секунды'], [5, '5 секунд'],
    [11, '11 секунд'], [13, '13 секунд'], [14, '14 секунд'], [21, '21 секунда'],
    [22, '22 секунды'], [25, '25 секунд'], [101, '101 секунда'], [111, '111 секунд'],
    [112, '112 секунд'], [3600, '3600 секунд'], [-1, '0 секунд'], [13.9, '13 секунд'],
    [undefined, '0 секунд'], ['14', '14 секунд'],
  ]) assert.equal(talkDurationLabel(seconds), `Время разговора: ${text}`);
});
test('call result prints the outcome key the server settled', () => {
  assert.deepEqual(callResult({ result: 'answered', answeredBy: '1000' }), { label: 'Ответил 1000', className: 'answered' });
  assert.equal(callResult({ result: 'answered' }).label, 'Отвечен');
  assert.equal(callResult({ result: 'answered-nobody' }).label, 'Ответ без сотрудника');
  assert.equal(callResult({ result: 'left-before-queue' }).label, 'Не дождался ответа');
  assert.equal(callResult({ result: 'left-in-queue' }).label, 'Без ответа оператора');
  assert.equal(callResult({ result: 'queue-no-answer' }).label, 'Никто не ответил');
  assert.equal(callResult({ result: 'no-answer' }).label, 'Нет ответа');
  assert.equal(callResult({ result: 'busy' }).label, 'Занято');
  assert.equal(callResult({ result: 'failed' }).label, 'Ошибка');
  // Older payloads without the key still render a readable label.
  assert.equal(callResult({ status: 'BUSY' }).label, 'Занято');
});
test('outcome labels match the server wording', () => {
  // The status filter lists these words and the row prints them, so the two maps must not drift.
  const php = readFileSync(new URL('../src/cdr.php', import.meta.url), 'utf8');
  const block = php.match(/const CDR_RESULT_LABELS = \[([\s\S]*?)\];/);
  assert.ok(block, 'the server keeps a label map');
  const server = Object.fromEntries([...block[1].matchAll(/'([a-z-]+)' => '([^']+)'/g)].map(([, key, label]) => [key, label]));
  assert.equal(Object.keys(server).length, 8);
  for (const [key, label] of Object.entries(server)) {
    assert.equal(callResult({ result: key }).label, label, `label for ${key}`);
  }
});
test('chain labels mark queues, simultaneous calls and transfers without marking simple calls', () => {
  assert.equal(chainLabel({}), '');
  assert.equal(chainLabel({ rung: 1, transfers: 0 }), '');
  assert.equal(chainLabel({ queue: { name: 'demo_queue' } }), 'Очередь');
  assert.equal(chainLabel({ queue: {}, rung: 2, transfers: 1 }), 'Очередь · 2 сотр. · Перевод');
  assert.equal(chainLabel({ rung: 4, transfers: 2 }), '4 сотр. · 2 перевода');
});
test('period presets cover calendar weeks, months and year boundaries', () => {
  const date = new Date(2026, 0, 31, 12);
  assert.deepEqual(periodDates('last-month', date), { from: '2025-12-01', to: '2025-12-31' });
  assert.deepEqual(periodDates('three-months', date), { from: '2025-11-01', to: '2026-01-31' });
  assert.deepEqual(periodDates('this-week', new Date(2026, 10, 1)), { from: '2026-10-26', to: '2026-11-01' });
  assert.deepEqual(periodDates('last-week', new Date(2026, 10, 2)), { from: '2026-10-26', to: '2026-11-01' });
  assert.deepEqual(periodDates('yesterday', new Date(2026, 0, 1)), { from: '2025-12-31', to: '2025-12-31' });
  assert.deepEqual(periodDates('week', date), { from: '2026-01-25', to: '2026-01-31' });
  assert.deepEqual(periodDates('month', date), { from: '2026-01-02', to: '2026-01-31' });
});
test('demo contains seven days of fictional, consistent CDR', () => {
  assert.equal(calls.length, 366);
  assert.equal(new Set(calls.map(call => call.id)).size, calls.length);
  assert.equal(new Set(calls.map(call => call.day)).size, 7);
  assert.deepEqual(createDemoCalls(now), calls);
  for (const call of calls) {
    assert.ok(call.timestamp <= now.getTime());
    assert.equal(call.day, localDate(new Date(call.timestamp)));
    assert.ok(call.billsec >= 0);
    if (call.status !== 'ANSWERED') { assert.equal(call.billsec, 0); assert.equal(call.recording, false); }
  }
});
test('demo does not create future calls in early morning', () => {
  for (const hour of [0, 3, 7, 8, 12, 23]) {
    const date = new Date(2026, 10, 2, hour, 0);
    assert.ok(createDemoCalls(date).every(call => call.timestamp <= date.getTime()));
  }
});
test('IVR answer without an employee is its own outcome, not a queue loss', () => {
  const menu = { result: 'answered-nobody', status: 'NO ANSWER', direction: 'in', disposition: 'ANSWERED', billsec: 0 };
  assert.equal(callResult(menu).label, 'Ответ без сотрудника');
});
test('durations and HTML are safely formatted', () => {
  assert.equal(duration(125), '02:05'); assert.equal(duration(-1), '00:00');
  assert.equal(duration(3601), '60:01');
  assert.equal(escapeHtml('<img src="x" onerror=\'x\'>&'), '&lt;img src=&quot;x&quot; onerror=&#39;x&#39;&gt;&amp;');
});
