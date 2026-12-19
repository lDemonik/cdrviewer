import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { QUEUE_STATUS, queueSummary, escapeHtml } from '../public/assets/domain.js';

const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const buttons = source.slice(source.indexOf('function monitorButtons('), source.indexOf('\nfunction renderQueues('));
const queue = buttons + source.slice(source.indexOf('function renderQueues('), source.indexOf('\nfunction renderInternal('));
const profile = source.slice(source.indexOf('function renderProfile('), source.indexOf('\nfunction renderAdmin('));
const internal = buttons + source.slice(source.indexOf('function renderInternal('), source.indexOf('\nfunction queueFailure('));

test('many queues become cards, the cabinet shows only own queues and wide layout is chosen', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}\n${internal}`, context);
  const member = (extension, extra = {}) => ({ name: `Сотрудник ${extension}`, extension, status: 'ready', paused: false, callsTaken: 0, ...extra });
  const queues = [
    { name: 'sales', waiting: 2, members: [member('1001'), member('1002')] },
    { name: 'support', waiting: 0, members: [member('1003')] },
  ];
  context.renderQueues(queues);
  assert.match(content.innerHTML, /queue-groups many/);
  assert.match(content.innerHTML, /queue-group has-waiting/);
  assert.match(content.innerHTML, /title="Сотрудник 1001, доб. 1001 · На линии · принято 0"/);
  assert.match(content.innerHTML, /queue-legend/);
  context.renderQueues([queues[1]]);
  assert.match(content.innerHTML, /queue-legend/);
  assert.match(content.innerHTML, /data-status-filter="ready"/);
  assert.match(content.innerHTML, /data-status-filter="talking"/);
  assert.match(content.innerHTML, /data-status-filter="paused"/);
  assert.match(content.innerHTML, /data-status-filter="offline"/);
  context.renderQueues(queues, 'cabinet-queue', '1003');
  assert.ok(content.innerHTML.includes('support') && !content.innerHTML.includes('sales'));
  assert.ok(!content.innerHTML.includes('queue-groups many'));
  context.renderQueues(queues, 'cabinet-queue', '1999');
  assert.ok(content.innerHTML.includes('sales') && content.innerHTML.includes('support'));
  assert.equal(context.liveWidgetsWide([queues[1]], [member('1003')]), false);
  assert.equal(context.liveWidgetsWide(queues, []), true);
  assert.equal(context.liveWidgetsWide([queues[1]], Array.from({ length: 17 }, (_, i) => member(String(2000 + i)))), true);
  context.renderInternal([member('1001', { online: true }), member('1002', { online: false })]);
  assert.match(content.innerHTML, /В сети <b>1<\/b>/);
  assert.match(content.innerHTML, /Не в сети <b>1<\/b>/);
});

test('empty Asterisk widgets explain the missing data', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}\n${internal}`, context);
  context.renderQueues([]);
  assert.match(content.innerHTML, /Очереди не найдены в Asterisk/);
  assert.ok(!content.innerHTML.includes('queue-legend'));
  context.renderQueues([{ name: 'one', waiting: 0, members: [] }]);
  assert.match(content.innerHTML, /queue-legend/);
  assert.match(content.innerHTML, /data-status-filter="ready"/);
  assert.match(content.innerHTML, /data-status-filter="talking"/);
  assert.match(content.innerHTML, /data-status-filter="paused"/);
  assert.match(content.innerHTML, /data-status-filter="offline"/);
  context.renderInternal([]);
  assert.match(content.innerHTML, /Внутренние абоненты не найдены в Asterisk/);
});

test('queue cards show a separate ringing status with a halo and a legend filter', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}\n${profile}`, context);
  const member = { name: 'Operator', extension: '1000', callsTaken: 1, paused: false };
  const talking = { ...member, status: 'talking' };
  // A ring-all queue call puts every free phone into ringing; those members must stay on screen.
  context.renderQueues([{ name: 'demo_queue', members: [{ ...member, status: 'ringing' }, talking], waiting: 1 }], 'queue-content', '1000');
  assert.ok(content.innerHTML.includes('queue-group has-waiting'));
  assert.ok(content.innerHTML.includes('queue-member-talking own'));
  assert.ok(content.innerHTML.includes('queue-member-ringing own'));
  assert.ok(content.innerHTML.includes('Разговаривает'));
  assert.ok(content.innerHTML.includes('Звонит'));
  assert.ok(content.innerHTML.includes('Клиентов в очереди <b>1</b>'));
  assert.ok(!content.innerHTML.includes('Ожидают'));
  assert.ok(content.innerHTML.includes('Участников <b>2</b>'));
  assert.ok(content.innerHTML.includes('Звонит <b>1</b>'));
  assert.ok(content.innerHTML.includes('На линии <b>0</b>'));
  assert.ok(content.innerHTML.includes('Разговаривают <b>1</b>'));
  assert.ok(content.innerHTML.includes('class="queue-status queue-ringing" data-status-filter="ringing"'));
  assert.ok(!content.innerHTML.includes('is-static'));
  assert.ok(!content.innerHTML.includes('Идёт вызов'));

  const cabinet = context.renderProfile({
    user: { login: 'op1', name: 'Operator', extension: '1000' }, member: { ...member, status: 'ringing' },
  });
  assert.ok(cabinet.includes('Звонит'));
  assert.ok(cabinet.includes('queue-ringing'));
  assert.ok(!cabinet.includes('Идёт вызов'));
  assert.ok(cabinet.includes('queue-member-count'));

  context.renderQueues([{ name: 'demo_queue', waiting: 0, members: [{ ...member, status: 'ringing', paused: true }] }]);
  assert.ok(content.innerHTML.includes('queue-member-ringing is-paused'));
  assert.ok(content.innerHTML.includes('Участников <b>1</b>'));
  assert.ok(content.innerHTML.includes('Звонит <b>1</b>'));
  assert.ok(content.innerHTML.includes('На паузе <b>1</b>'));
  assert.ok(!content.innerHTML.includes('В очереди нет участников'));
  const css = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
  assert.match(css, /@keyframes queue-state-pulse/);
  assert.match(css, /\.queue-member\.queue-member-ringing\{[^}]*--queue-glow:#2f6fa859/);
  assert.match(css, /\.queue-member-ringing::after[^{]*\{[^}]*animation:queue-state-pulse/);
  assert.match(css, /prefers-reduced-motion:reduce[^}]*animation:none!important/);
});

test('live filter matches queue names, member names and extensions', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}\n${internal}`, context);
  const member = (extension, name) => ({ name, extension, status: 'ready', paused: false, callsTaken: 0 });
  const queues = [
    { name: 'sales', waiting: 0, members: [member('1001', 'Анна · демо'), member('1002', 'Борис · демо')] },
    { name: 'support', waiting: 0, members: [member('1003', 'Антон · демо')] },
  ];
  let out = context.liveFiltered(queues, [], 'SAL');
  assert.equal(out.queues.length, 1);
  assert.equal(out.queues[0].members.length, 2);
  out = context.liveFiltered(queues, [], 'антон');
  assert.equal(out.queues.length, 1);
  assert.equal(out.queues[0].name, 'support');
  assert.equal(out.queues[0].members.length, 1);
  out = context.liveFiltered(queues, [], '1002');
  assert.equal(out.queues.length, 1);
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1002']);
  out = context.liveFiltered([], [{ name: 'Анна · демо', extension: '1001' }, { name: 'Борис · демо', extension: '1002' }], 'борис');
  assert.deepEqual(out.extensions.map(item => item.extension), ['1002']);
  out = context.liveFiltered(queues, [], 'zzz');
  assert.equal(out.queues.length, 0);
  context.renderQueues(out.queues, 'queue-content', '', true);
  assert.match(content.innerHTML, /По фильтру ничего не найдено/);
  context.renderInternal([], true);
  assert.match(content.innerHTML, /По фильтру никого не найдено/);
  out = context.liveFiltered(queues, [], '  ');
  assert.equal(out.queues.length, 2);
});
test('the queue and the subscriber search boxes are independent', () => {
  const queueHandler = source.slice(source.indexOf("$('queue-filter').oninput"), source.indexOf("$('internal-filter').oninput"));
  const internalHandler = source.slice(source.indexOf("$('internal-filter').oninput"), source.indexOf('// The queue legend'));
  assert.ok(queueHandler.includes("queueFilter = $('queue-filter').value"));
  assert.ok(queueHandler.includes('renderQueues('));
  assert.ok(!queueHandler.includes('renderInternal('), 'a queue query must not touch the subscriber list');
  assert.ok(internalHandler.includes("internalFilter = $('internal-filter').value"));
  assert.ok(internalHandler.includes('renderInternal('));
  assert.ok(!internalHandler.includes('renderQueues('), 'a subscriber query must not touch the queues');
  // The refresh cycle reads the same two variables, so both boxes survive a reload.
  assert.ok(source.includes('liveFiltered(data.queues, [], queueFilter, queueStatusFilter)'));
  assert.ok(source.includes('liveFiltered([], data.extensions, internalFilter)'));
});
test('talking, ringing and paused compact member dots blink while ready stays static', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}\n${internal}`, context);
  const member = (extension, extra = {}) => ({ name: `Сотрудник ${extension}`, extension, status: 'ready', paused: false, callsTaken: 0, ...extra });
  context.renderQueues([
    { name: 'a', waiting: 0, members: [member('1001')] },
    { name: 'b', waiting: 0, members: [member('1002', { paused: true }), member('1003', { status: 'paused', paused: true }), member('1004', { status: 'talking' }), member('1005', { status: 'ringing' })] },
  ]);
  assert.match(content.innerHTML, /queue-member queue-member-ready"/);
  assert.match(content.innerHTML, /queue-member queue-member-ready is-paused"/);
  assert.match(content.innerHTML, /queue-member queue-member-paused is-paused"/);
  assert.match(content.innerHTML, /queue-member queue-member-talking"/);
  assert.match(content.innerHTML, /queue-member queue-member-ringing"/);
  assert.ok(!content.innerHTML.includes('Идёт вызов'));
  const css = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
  assert.match(css, /@keyframes live-member-blink/);
  assert.match(css, /\.queue-paused\{color:#9b753c/);
  assert.match(css, /\.queue-member\.is-paused \.queue-member-state \.queue-status i[^{]*\{[^}]*animation:live-member-blink/);
  assert.match(css, /\.queue-member-talking \.queue-member-state \.queue-status i[^{]*\{[^}]*animation:live-member-blink/);
  assert.match(css, /\.queue-member-ringing \.queue-member-state \.queue-status i[^{]*\{[^}]*animation:live-member-blink/);
  assert.match(css, /\.queue-member-ringing::after/);
  assert.match(css, /\.queue-legend \.queue-status\{[^}]*cursor:pointer/);
  assert.doesNotMatch(css, /\.queue-member-ready \.queue-member-state \.queue-status i[^{]*\{[^}]*animation:live-member-blink/);
  assert.doesNotMatch(css, /\.queue-member-ready \.queue-member-title[^{]*\{[^}]*animation:live-member-blink/);
});

test('normal queue members show visible status dots with the required motion', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}\n${internal}`, context);
  const member = (extension, extra = {}) => ({ name: `Сотрудник ${extension}`, extension, status: 'ready', paused: false, callsTaken: 0, ...extra });
  context.renderQueues([{ name: 'one', waiting: 0, members: [member('1001'), member('1002', { status: 'talking' }), member('1003', { paused: true }), member('1004', { status: 'ringing' }), member('1005', { status: 'offline' })] }]);
  assert.ok(!content.innerHTML.includes('queue-groups many'));
  assert.match(content.innerHTML, /queue-member queue-member-ready"/);
  assert.match(content.innerHTML, /queue-member queue-member-talking"/);
  assert.match(content.innerHTML, /queue-member queue-member-ready is-paused"/);
  assert.match(content.innerHTML, /queue-member queue-member-ringing"/);
  assert.match(content.innerHTML, /queue-member queue-member-offline"/);
  const css = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-member\{[^}]*display:flex[^}]*min-height:26px/);
  // The state halo draws outside the row, so stacked rows need a real row gap or the halos overlap.
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-members\{[^}]*gap:var\(--ui-control-gap\)/);
  assert.match(css, /\.queue-groups\.many \.queue-members\{[^}]*gap:var\(--ui-control-gap\)/);
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-member-state\{order:-1/);
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-member \.queue-status\{font-size:0/);
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-member \.queue-status i\{width:8px;height:8px\}/);
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-member-actions\{margin:0 0 0 auto;flex-shrink:0\}/);
  assert.ok(!css.includes('.queue-groups:not(.many) .queue-member::before'), 'the dot sits in the row, not as an absolute marker');
  assert.match(css, /\.queue-groups:not\(\.many\) \.queue-member\.queue-member-ringing\{background:#eaf3fd\}/);
  assert.doesNotMatch(css, /\.queue-groups:not\(\.many\) \.queue-member-ready::before[^{]*\{[^}]*animation:live-member-blink/);
});

test('legend and internal status chips filter only their own widget', () => {
  const content = { innerHTML: '' };
  const context = { $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary, e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '' };
  runInNewContext(`${queue}
${internal}`, context);
  const member = (extension, extra = {}) => ({ name: `Сотрудник ${extension}`, extension, status: 'ready', paused: false, callsTaken: 0, ...extra });
  const queues = [
    { name: 'a', waiting: 0, members: [member('1001'), member('1002', { status: 'talking' })] },
    { name: 'b', waiting: 0, members: [member('1003', { status: 'paused', paused: true }), member('1004', { status: 'offline' })] },
  ];
  // The queue legend renders clickable chips.
  context.renderQueues(queues);
  assert.match(content.innerHTML, /<button type="button" class="queue-status queue-ready" data-status-filter="ready"/);
  assert.match(content.innerHTML, /<button type="button" class="queue-status queue-ringing" data-status-filter="ringing"/);
  // A status filter keeps only matching members and drops queues without them.
  let out = context.liveFiltered(queues, [], '', 'talking');
  assert.equal(out.queues.length, 1);
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1002']);
  // Paused matches the flag, ready excludes paused members.
  out = context.liveFiltered(queues, [], '', 'paused');
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1003']);
  out = context.liveFiltered([{ name: 'c', waiting: 0, members: [member('1005'), member('1006', { paused: true })] }], [], '', 'ready');
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1005']);
  // Text and status combine: a queue name hit still drops members in other statuses.
  out = context.liveFiltered(queues, [], 'a', 'ready');
  assert.equal(out.queues.length, 1);
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1001']);
  // The ringing status is a normal filter chip and keeps only ringing members.
  context.queueStatusFilter = 'ringing';
  assert.ok(context.QUEUE_STATUS_FILTERS.includes('ringing'));
  const ringingQueues = [{ name: 'c', waiting: 0, members: [member('1007', { status: 'ringing' }), member('1008')] }];
  out = context.liveFiltered(ringingQueues, [], '', 'ringing');
  assert.equal(out.queues.length, 1);
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1007']);
  context.renderQueues(out.queues, 'queue-content', '', true);
  assert.match(content.innerHTML, /queue-member-ringing/);
  assert.match(content.innerHTML, /class="queue-status queue-ringing active" data-status-filter="ringing"/);
  // Ringing is its own status, so the ready filter does not include it.
  out = context.liveFiltered(ringingQueues, [], '', 'ready');
  assert.deepEqual(out.queues[0].members.map(item => item.extension), ['1008']);
  // Internal chips count and filter only the internal list.
  context.renderInternal([member('2001', { online: true }), member('2002', { online: false })]);
  assert.match(content.innerHTML, /data-internal-filter="ready"/);
  assert.match(content.innerHTML, /В сети <b>1<\/b>/);
  assert.match(content.innerHTML, /Не в сети <b>1<\/b>/);
  assert.match(content.innerHTML, /<li class="internal-online"/);
  context.internalStatusFilter = 'offline';
  context.renderInternal([member('2001', { online: true }), member('2002', { online: false })]);
  assert.ok(!content.innerHTML.includes('Сотрудник 2001</strong>'));
  assert.ok(content.innerHTML.includes('Сотрудник 2002'));
  const css = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
  assert.doesNotMatch(css, /\.internal-members \.internal-online [^{]*\{[^}]*animation:live-member-blink/);
});

test('listening and whispering are offered for online staff and only live for a call', () => {
  const content = { innerHTML: '' };
  const context = {
    $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary,
    e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '',
    account: { user: { admin: false, role: 'supervisor', canMonitor: true, extension: '1000' } },
  };
  runInNewContext(queue, context);
  const member = (extension, status) => ({ name: `Сотрудник ${extension}`, extension, status, paused: false, callsTaken: 1 });
  // `aria-disabled` marks an icon that exists but has nothing to join yet; it stays hoverable for its hint.
  const tag = (mode, extension) => content.innerHTML.match(new RegExp(`<button[^>]*data-monitor="${mode}"[^>]*data-extension="${extension}"[^>]*>`))?.[0] || '';
  const enabled = (mode, extension) => tag(mode, extension) !== '' && !tag(mode, extension).includes('aria-disabled="true"');

  context.renderQueues([{ name: 'sales', waiting: 0, members: [member('1001', 'talking'), member('1002', 'ready'), member('1003', 'offline'), member('1000', 'talking')] }]);
  assert.ok(enabled('listen', '1001') && enabled('whisper', '1001'), 'a live call offers both actions');
  assert.ok(tag('listen', '1002') !== '' && !enabled('listen', '1002'), 'an idle colleague keeps a disabled button');
  assert.ok(tag('listen', '1003') !== '' && !enabled('listen', '1003'), 'an offline colleague keeps a disabled button');
  assert.match(content.innerHTML, /сотрудник не разговаривает/);
  assert.match(content.innerHTML, /абонент не в сети/);
  assert.equal(tag('listen', '1000'), '', 'never your own number');
  // The actions are icons: a headset for listening and a microphone for whispering.
  assert.match(content.innerHTML, /<use href="#i-headphones"/);
  assert.match(content.innerHTML, /<use href="#i-mic"/);
  assert.match(tag('listen', '1001'), /class="monitor-button"/);
  assert.match(tag('listen', '1001'), /aria-label="Слушать"/);

  context.account.user.canMonitor = false;
  context.renderQueues([{ name: 'sales', waiting: 0, members: [member('1001', 'talking')] }]);
  assert.deepEqual((content.innerHTML.match(/data-monitor=/g) || []).length, 0);
  // A shift lead without a bound number has nowhere to call, so no buttons either.
  context.account.user.canMonitor = true;
  context.account.user.extension = '';
  context.renderQueues([{ name: 'sales', waiting: 0, members: [member('1001', 'talking')] }]);
  assert.deepEqual((content.innerHTML.match(/data-monitor=/g) || []).length, 0);
  context.account.user.extension = '1000';
  // A page rendered without a signed-in account stays quiet too.
  delete context.account;
  context.renderQueues([{ name: 'sales', waiting: 0, members: [member('1001', 'talking')] }]);
  assert.deepEqual((content.innerHTML.match(/data-monitor=/g) || []).length, 0);
});

test('the subscriber list offers the same buttons for a live call', () => {
  const content = { innerHTML: '' };
  const context = {
    $: () => content, QUEUE_STATUS, QUEUE_STATUS_FILTERS: ['ready', 'ringing', 'talking', 'paused', 'offline'], queueSummary,
    e: escapeHtml, queueStatusFilter: '', internalStatusFilter: '',
    account: { user: { admin: false, role: 'supervisor', canMonitor: true, extension: '1000' } },
  };
  runInNewContext(`${queue}\n${internal}`, context);
  const subscriber = (extension, extra = {}) => ({ name: `Сотрудник ${extension}`, extension, online: true, channelStatus: null, ...extra });
  const tag = (mode, extension) => content.innerHTML.match(new RegExp(`<button[^>]*data-monitor="${mode}"[^>]*data-extension="${extension}"[^>]*>`))?.[0] || '';
  const enabled = (mode, extension) => tag(mode, extension) !== '' && !tag(mode, extension).includes('aria-disabled="true"');

  context.renderInternal([
    subscriber('1001', { channelStatus: 'talking' }),
    subscriber('1002', { channelStatus: 'ringing' }),
    subscriber('1003'),
    subscriber('1004', { online: false }),
    subscriber('1000', { channelStatus: 'talking' }),
  ]);
  assert.ok(enabled('listen', '1001') && enabled('whisper', '1001'), 'a live call is joinable');
  assert.ok(tag('listen', '1002') !== '' && !enabled('listen', '1002'), 'a ringing phone keeps a disabled button');
  assert.ok(tag('listen', '1003') !== '' && !enabled('listen', '1003'), 'an idle colleague keeps a disabled button');
  assert.ok(tag('listen', '1004') !== '' && !enabled('listen', '1004'), 'an offline colleague keeps a disabled button');
  assert.equal(tag('listen', '1000'), '', 'never your own number');
  context.account.user.canMonitor = false;
  context.renderInternal([subscriber('1001', { channelStatus: 'talking' })]);
  assert.deepEqual((content.innerHTML.match(/data-monitor=/g) || []).length, 0);
});
