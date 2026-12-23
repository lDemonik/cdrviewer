import { DIRECTIONS, QUEUE_STATUS, queueSummary, localDate, periodDates, duration, talkDurationLabel, escapeHtml as e, callResult, chainLabel } from './domain.js?v=20261223-52';

const $ = id => document.getElementById(id);
const icon = (name, className = '') => `<svg class="${className}" aria-hidden="true"><use href="#i-${name}"/></svg>`;
const state = { view: 'calls', page: 1, sort: 'date', ascending: false, searched: false };
const EMPTY_SUMMARY = { total: 0, answered: 0, missed: 0, talk: 0, average: 0, unknownTalk: 0 };
const EMPTY_JOURNAL = { total: 0, page: 1, pages: 1, size: 100, summary: EMPTY_SUMMARY };
const EMPTY_QUEUE = { answered: 0, avgWait: 0, maxWait: 0, within: 0, withinPercent: 0, abandoned: 0,
  abandonAvgWait: 0, timeout: 0, timeoutAvgWait: 0, empty: 0, emptyAvgWait: 0, key: 0, keyAvgWait: 0,
  total: 0, available: true };
const EMPTY_CALLBACKS = { missed: 0, withoutCallback: 0, uniqueCount: 0, withoutUniqueCount: 0,
  callbackCount: 0, callbackAvgMinutes: 0, withoutNumbers: [], buckets: { 15: 0, 60: 0, more: 0 } };
const EMPTY_ANALYTICS = { summary: EMPTY_SUMMARY, hours: [], days: [], directions: { in: 0, out: 0, internal: 0 },
  operators: [], previous: null, threshold: 30, workingHours: { days: [1, 2, 3, 4, 5], start: '09:00', end: '18:00' },
  queue: EMPTY_QUEUE, missedCallbacks: EMPTY_CALLBACKS, today: EMPTY_CALLBACKS, pauses: [], heatmap: [], peak: [],
  afterHours: { total: 0, missed: 0, weekend: 0, afterHours: 0 }, numbers: [],
  durations: { lt30: 0, '30to119': 0, '120to299': 0, gte300: 0 },
  endedBy: { client: 0, employee: 0, ivr: 0, unknown: 0, ivrHangup: 0 }, period: null };
const EMPTY_CABINET_STATS = { summary: EMPTY_SUMMARY, period: null };
// calls holds only the current server page; lastQuery keeps the submitted filters for paging and sorting.
let calls = [], journal = EMPTY_JOURNAL, analytics = EMPTY_ANALYTICS, cabinetStats = EMPTY_CABINET_STATS, lastQuery = '', toastTimer, loadToken = 0, analyticsToken = 0, cabinetStatsToken = 0;
let analyticsController = null, journalLoaded = false, cabinetStatsKey = '', cabinetStatsReady = false, cabinetStatsLoading = false;
let queueTimer, queueController, queueUpdatedAt = '', internalUpdatedAt = '', queueFilter = '', internalFilter = '', queueStatusFilter = '', internalStatusFilter = '';
let directoryTimer, directoryController, directoryUpdatedAt = '', directoryFilter = '', directoryExtensions = [], directoryDepartments = [], directoryDepartmentFilter = '', directoryCallPending = null;
const liveSnapshot = { queues: [], extensions: [] };
const QUEUE_STATUS_FILTERS = ['ready', 'ringing', 'talking', 'paused', 'offline'];
const MODES = [['begins', 'Начинается с'], ['contains', 'Содержит'], ['ends', 'Заканчивается на'], ['exact', 'Равно']];
const OPTIONS = {
  // Values are the outcome keys the server puts in call.result, so the filter and the column always agree.
  result: [['', 'Любой'], ['answered', 'Ответил сотрудник'], ['answered-nobody', 'Ответ без сотрудника'],
    ['left-before-queue', 'Не дождался ответа'], ['left-in-queue', 'Без ответа оператора'],
    ['queue-no-answer', 'Никто не ответил'], ['no-answer', 'Нет ответа'], ['busy', 'Занято'], ['failed', 'Ошибка']],
};
// Order follows the original viewer; extra rows appear together with their sort option.
const FILTER_ROWS = [
  { sort: 'date', label: 'Дата', kind: 'period' },
  { sort: 'channel', label: 'Входящий канал', kind: 'text', field: 'channel', extra: true },
  { sort: 'src', label: 'Кто звонил', kind: 'text', field: 'src' },
  { sort: 'dst', label: 'Куда звонили', kind: 'text', field: 'dst' },
  { sort: 'dstchannel', label: 'Исходящий канал', kind: 'text', field: 'dstchannel', extra: true },
  { sort: 'comment', label: 'Комментарий', kind: 'text', field: 'userfield', extra: true },
  { sort: 'duration', label: 'Длительность разговора', kind: 'range', field: 'billsec', extra: true },
  { sort: 'total', label: 'Полная длительность', kind: 'range', field: 'duration', extra: true },
  { sort: 'status', label: 'Статус звонка', kind: 'select', field: 'result' },
];
const PAGE_SIZES = [10, 50, 100, 300, 500, 1000];
function normalize(call) {
  return { ...call, timestamp: new Date(call.calldate.replace(' ', 'T')).getTime(),
    day: call.calldate.slice(0, 10), time: call.calldate.slice(11, 16) };
}

function toast(message) {
  $('toast').textContent = message; $('toast').hidden = false;
  clearTimeout(toastTimer); toastTimer = setTimeout(() => { $('toast').hidden = true; }, 4500);
}

function setConnection(ok, text) {
  $('connection').classList.toggle('offline', !ok);
  $('connection-text').textContent = text;
}

/** keepQuery reuses the last submitted filters, so paging and sorting ignore unsubmitted edits. */
async function load(showSummary = state.searched, keepQuery = false) {
  const from = $('date-from').value, to = $('date-to').value, token = ++loadToken;
  // Nothing has been submitted yet, so there is nothing to keep.
  if (keepQuery && !lastQuery) keepQuery = false;
  if (!keepQuery && (!from || !to || from > to)) {
    state.searched = false; calls = []; journal = EMPTY_JOURNAL; journalLoaded = false;
    $('calls-panel').removeAttribute('aria-busy'); render(); return;
  }
  if (!keepQuery) lastQuery = serverParams().toString();
  state.searched = false; $('search-summary').hidden = true;
  $('calls-panel').setAttribute('aria-busy', 'true');
  setConnection(true, 'Загрузка…');
  try {
    const requestAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
    const response = await fetch(`api.php?${journalParams()}`, { headers: { Accept: 'application/json' } });
    if (await handleUnauthorized(response, requestAccountSeq)) return;
    const data = await response.json().catch(() => ({}));
    if (token !== loadToken) return;
    if (response.status === 403 && typeof loadAccount === 'function') {
      await loadAccount();
      throw new Error(data.error || 'Доступ к журналу ограничен');
    }
    if (!response.ok || !Array.isArray(data.calls) || !data.summary) throw new Error(data.error || `Ошибка сервера (${response.status})`);
    calls = data.calls.map(normalize); journal = data; state.page = data.page; state.searched = showSummary;
    journalLoaded = true;
    setConnection(true, 'АТС на связи');
  } catch (error) {
    if (token !== loadToken) return;
    calls = []; journal = EMPTY_JOURNAL; journalLoaded = false; setConnection(false, 'Нет связи с базой');
    toast(error instanceof TypeError ? 'Сервер недоступен' : error.message);
  } finally {
    if (token === loadToken) { $('calls-panel').removeAttribute('aria-busy'); render(); updateFiltersDirty(); }
  }
}

/** The form is a draft: anything that changes the row set waits for «Искать». */
function filtersDirty() {
  return lastQuery !== '' && serverParams().toString() !== lastQuery;
}

function markFiltersDirty(dirty = true) {
  $('filters-dirty').hidden = !dirty;
}

function updateFiltersDirty() {
  markFiltersDirty(filtersDirty());
}

function journalParams() {
  // Paging, sorting and export reuse the submitted search, never the draft form.
  const params = new URLSearchParams(lastQuery);
  params.set('sort', state.sort); params.set('order', state.ascending ? 'asc' : 'desc');
  params.set('page', String(state.page));
  return params;
}

function reloadPage(page = 1) {
  state.page = page; load(state.searched, true);
}

function activeJournalPeriod() {
  return document.querySelector('[data-journal-period].selected')?.dataset.journalPeriod || '';
}

function syncJournalPeriod(period) {
  document.querySelectorAll('[data-journal-period]').forEach(button => {
    const active = button.dataset.journalPeriod === period;
    button.classList.toggle('selected', active);
    button.setAttribute('aria-pressed', String(active));
  });
}

function setPeriod(period) {
  const dates = periodDates(period);
  $('date-from').value = dates.from; $('date-to').value = dates.to;
  syncJournalPeriod(period);
  state.searched = false; $('search-summary').hidden = true;
  markFiltersDirty();
}

function serverParams() {
  const params = new URLSearchParams({ from: $('date-from').value, to: $('date-to').value });
  for (const [name, value] of new FormData($('extra-filters'))) {
    if (!name.startsWith('sort_') && String(value).trim() !== '') params.set(name, String(value).trim());
  }
  return params;
}

function updateFilterCount() {
  const count = [...document.querySelectorAll('#sf-grid [data-extra] [name]')]
    .filter(el => el.type !== 'radio' && el.type !== 'checkbox' && el.value.trim() !== '').length;
  $('filter-count').textContent = count; $('filter-count').hidden = !count;
}

function syncSort() {
  $('extra-filters').elements.sort_field.value = state.sort;
  $('extra-filters').elements.sort_order.value = state.ascending ? 'asc' : 'desc';
}

function resetFilters() {
  $('extra-filters').reset();
  // reset() clears the template select without a change event.
  updateFilterTemplateActions();
  state.sort = 'date'; state.ascending = false; state.page = 1; syncSort(); updateFilterCount();
  setPeriod('today');
  load(false);
}

function render() {
  const from = $('date-from').value, to = $('date-to').value;
  const invalid = Boolean(from && to && from > to);
  $('date-error').hidden = state.view !== 'calls' || !invalid;
  $('date-from').setAttribute('aria-invalid', String(invalid));
  $('date-to').setAttribute('aria-invalid', String(invalid));
  const stats = journal.summary;
  $('search-summary').hidden = !state.searched;
  $('search-summary').textContent = `Результат поиска: всего ${stats.total}, отвечено ${stats.answered}, без ответа ${stats.missed}. Время разговора: ${duration(stats.talk)}, средний разговор: ${duration(stats.average)}.${stats.unknownTalk ? ` Длительность неизвестна у ${stats.unknownTalk} отвеченных звонков, они исключены из среднего.` : ''}`;
  $('nav-count').textContent = journal.total;
  if (state.view === 'calls') $('export').disabled = !journal.total || !journalCan('canExport');
  const canListen = journalCan('canListen'), canDownload = journalCan('canDownload');
  const canReadComments = journalCan('canReadComments'), canEditComments = journalCan('canEditComments');
  const size = journal.size, page = journal;
  $('calls-body').innerHTML = calls.map(call => {
    const status = callResult(call), chain = chainLabel(call);
    const recording = call.recording && canListen
      ? `<button class="recording-button" data-play="${e(call.recordingId)}" title="Прослушать" aria-label="Прослушать запись">${icon('play')}</button>${canDownload ? `<a class="recording-download" href="recording.php?id=${encodeURIComponent(call.recordingId)}&amp;download=1" aria-label="Скачать запись">${icon('download')}</a>` : ''}`
      : '';
    const comment = canReadComments
      ? (canEditComments
        ? `<button class="comment-edit${call.comment ? '' : ' comment-add'}" data-comment="${e(call.id)}" title="${call.comment ? 'Изменить комментарий' : 'Добавить комментарий'} (Enter — сохранить, Escape — отменить)">${call.comment ? e(call.comment) : '+ Добавить'}</button>`
        : (call.comment ? `<span class="comment-readonly">${e(call.comment)}</span>` : '—'))
      : '';
    return `<tr>
      <td class="date-cell">${e(call.calldate)}</td>
      <td><span class="status ${status.className}" title="${e(DIRECTIONS[call.direction])}"><i></i>${status.label}</span></td>
      <td title="${e(call.srcName)}">${e(call.src)}</td><td title="${e(call.dstName)}">${e(call.dst)}</td>
      <td>${duration(call.waitsec)}</td><td>${call.talkKnown === false ? '—' : duration(call.billsec)}</td>
      <td class="channel-cell" title="${e(call.channel)}">${e(call.channel || '—')}</td>
      <td class="channel-cell" title="${e(call.dstchannel)}">${e(call.dstchannel || '—')}</td>
      <td data-col="recording">${recording ? `<span class="recording-actions">${recording}</span>` : '—'}</td>
      <td data-col="comment" class="comment-cell${canReadComments && call.comment ? '' : ' empty'}">${comment}</td>
      <td class="card-cell"><button class="row-open${chain ? ' has-chain' : ''}" data-call="${e(call.id)}" title="${e(chain ? `Детали звонка: ${chain}` : 'Детали звонка')}" aria-label="Детали звонка ${e(call.calldate)}${chain ? `: ${e(chain)}` : ''}">${icon('card')}${chain ? '<span class="chain-dot"></span>' : ''}</button></td></tr>`;
  }).join('');
  syncPlayButtons();
  if (typeof applyJournalRightsUI === 'function') applyJournalRightsUI();
  $('empty-state').hidden = Boolean(journal.total);
  $('page-summary').textContent = journal.total ? `${(page.page - 1) * size + 1}–${Math.min(page.page * size, journal.total)} из ${journal.total} звонков` : '0 звонков';
  $('page-number').textContent = `${page.page} / ${page.pages}`;
  $('prev-page').disabled = page.page === 1; $('next-page').disabled = page.page === page.pages;
  $('sort-date').textContent = state.sort === 'date' ? (state.ascending ? '↑' : '↓') : '';
  $('sort-duration').textContent = state.sort === 'duration' ? (state.ascending ? '↑' : '↓') : '';
  document.querySelectorAll('th:has(.sort-button)').forEach(th => {
    const active = th.querySelector('button').dataset.sort === state.sort;
    th.setAttribute('aria-sort', active ? (state.ascending ? 'ascending' : 'descending') : 'none');
  });
}

function setAnalyticsPeriod(period) {
  const dates = periodDates(period);
  $('analytics-from').value = dates.from; $('analytics-to').value = dates.to;
  document.querySelectorAll('[data-period]').forEach(button => {
    const active = button.dataset.period === period;
    button.classList.toggle('selected', active); button.setAttribute('aria-pressed', String(active));
  });
}

function analyticsFacts(data = {}) {
  return { ...EMPTY_ANALYTICS, ...data,
    summary: { ...EMPTY_SUMMARY, ...(data.summary || {}) },
    directions: { ...EMPTY_ANALYTICS.directions, ...(data.directions || {}) },
    queue: { ...EMPTY_QUEUE, ...(data.queue || {}) },
    missedCallbacks: { ...EMPTY_CALLBACKS, ...(data.missedCallbacks || {}),
      buckets: { ...EMPTY_CALLBACKS.buckets, ...(data.missedCallbacks?.buckets || {}) } },
    today: { ...EMPTY_CALLBACKS, ...(data.today || {}),
      buckets: { ...EMPTY_CALLBACKS.buckets, ...(data.today?.buckets || {}) } },
    afterHours: { ...EMPTY_ANALYTICS.afterHours, ...(data.afterHours || {}) },
    durations: { ...EMPTY_ANALYTICS.durations, ...(data.durations || {}) },
    endedBy: { ...EMPTY_ANALYTICS.endedBy, ...(data.endedBy || {}) },
    workingHours: { ...EMPTY_ANALYTICS.workingHours, ...(data.workingHours || {}) },
    previous: null };
}
function normalizeAnalytics(data) {
  const current = analyticsFacts(data);
  current.previous = data?.previous ? analyticsFacts(data.previous) : null;
  return current;
}
// The report has no tuning controls: SLA and the working schedule are fixed defaults.
const ANALYTICS_SLA = 30, ANALYTICS_WORK_DAYS = '1,2,3,4,5', ANALYTICS_WORK_START = '09:00', ANALYTICS_WORK_END = '18:00';
function analyticsParams() {
  return new URLSearchParams({
    from: $('analytics-from').value, to: $('analytics-to').value, view: 'analytics', profile: 'dashboard',
    sla: String(ANALYTICS_SLA), work_days: ANALYTICS_WORK_DAYS,
    work_start: ANALYTICS_WORK_START, work_end: ANALYTICS_WORK_END,
  });
}

function stopAnalytics() {
  analyticsToken += 1;
  analyticsController?.abort();
  analyticsController = null;
  const loading = $('analytics-loading'); if (loading) loading.hidden = true;
  const view = $('analytics-view'); if (view) view.removeAttribute('aria-busy');
}

function setAnalyticsLoading(loading) {
  const element = $('analytics-loading'); if (element) element.hidden = !loading;
  if (loading) $('analytics-view').setAttribute('aria-busy', 'true');
  else $('analytics-view').removeAttribute('aria-busy');
}

async function loadAnalytics() {
  if (typeof document !== 'undefined' && document.hidden && state.view === 'analytics') return;
  const from = $('analytics-from').value, to = $('analytics-to').value;
  analyticsController?.abort();
  analyticsController = null;
  const controller = new AbortController();
  analyticsController = controller;
  const token = ++analyticsToken;
  $('analytics-error').hidden = true;
  if (!from || !to || from > to) {
    analytics = EMPTY_ANALYTICS; renderAnalytics();
    setAnalyticsLoading(false);
    if (analyticsController === controller) analyticsController = null;
    $('analytics-error').textContent = 'Проверьте даты начала и окончания периода.';
    $('analytics-error').hidden = false; return;
  }
  setAnalyticsLoading(true);
  try {
    const requestAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
    const response = await fetch(`api.php?${analyticsParams()}`, { signal: controller.signal, headers: { Accept: 'application/json' } });
    if (controller.signal.aborted || token !== analyticsToken) return;
    if (await handleUnauthorized(response, requestAccountSeq)) return;
    if (controller.signal.aborted || token !== analyticsToken) return;
    const data = await response.json().catch(() => ({}));
    if (controller.signal.aborted || token !== analyticsToken) return;
    if (!response.ok || !data.summary || !Array.isArray(data.operators)) throw new Error(data.error || 'Ошибка загрузки аналитики');
    analytics = normalizeAnalytics(data); setConnection(true, 'АТС на связи');
  } catch (error) {
    if (controller.signal.aborted || token !== analyticsToken || error.name === 'AbortError') return;
    analytics = EMPTY_ANALYTICS; setConnection(false, 'Нет связи с базой');
    $('analytics-error').textContent = error instanceof TypeError ? 'Сервер недоступен' : error.message;
    $('analytics-error').hidden = false;
  } finally {
    if (analyticsController === controller) analyticsController = null;
    if (token === analyticsToken) { setAnalyticsLoading(false); renderAnalytics(); }
  }
}

function setText(id, value) {
  const element = $(id);
  if (element) element.textContent = value;
}

function setChange(id, current, previous, invert = false) {
  const element = $(id);
  if (!element) return;
  current = Number(current) || 0;
  element.title = '';
  if (previous === null || previous === undefined || !Number.isFinite(Number(previous))) {
    element.textContent = ''; element.className = 'metric-change'; return;
  }
  previous = Number(previous) || 0;
  element.title = `Было ${previous}, стало ${current}`;
  const delta = current - previous;
  if (previous === 0) {
    const hasValue = current > 0;
    element.textContent = hasValue ? 'новое' : '0%';
    element.className = `metric-change ${hasValue ? (invert ? 'negative' : 'positive') : ''}`;
    return;
  }
  // A tiny base turns any growth into a huge percentage; show the absolute change instead.
  if (previous < 10) {
    const good = invert ? delta < 0 : delta > 0;
    element.textContent = `${delta > 0 ? '+' : ''}${delta} к прошлому периоду`;
    element.className = `metric-change ${delta === 0 ? '' : good ? 'positive' : 'negative'}`;
    return;
  }
  const change = Math.round(delta / previous * 100);
  const good = invert ? change < 0 : change > 0;
  element.textContent = `${change > 0 ? '+' : ''}${change}% к прошлому периоду`;
  element.className = `metric-change ${change === 0 ? '' : good ? 'positive' : 'negative'}`;
}

function syncAnalyticsSettings() {
  setText('queue-sla-label', String(ANALYTICS_SLA));
}

function renderAnalytics() {
  const stats = analytics.summary, previous = analytics.previous, pct = value => stats.total ? `${Math.round(value / stats.total * 100)}%` : '0%';
  if (analytics.period) syncAnalyticsSettings();
  $('metric-total').textContent = stats.total;
  $('metric-answered').textContent = stats.answered; $('metric-missed').textContent = stats.missed;
  $('metric-duration').textContent = duration(stats.average);
  $('metric-duration').title = stats.unknownTalk ? `Длительность неизвестна у ${stats.unknownTalk} отвеченных звонков, они исключены из среднего` : 'Средняя длительность разговора без IVR и ожидания';
  $('answered-percent').textContent = pct(stats.answered); $('missed-percent').textContent = pct(stats.missed);
  setChange('total-change', stats.total, previous?.summary.total);
  setChange('answered-change', stats.answered, previous?.summary.answered);
  setChange('missed-change', stats.missed, previous?.summary.missed, true);
  setChange('duration-change', stats.average, previous?.summary.average);
  renderChart(analytics); renderDirections(analytics.directions, stats.total);
  renderQueueAnalytics(analytics.queue, previous?.queue);
  renderMissed(analytics.missedCallbacks, previous?.missedCallbacks, analytics.today);
  if (state.view === 'analytics') $('export').disabled = !stats.total;
}

function renderQueueAnalytics(queue, previous) {
  setText('queue-average', duration(queue.avgWait));
  setText('queue-max', duration(queue.maxWait));
  setText('queue-sla', `${queue.withinPercent}%`);
  setText('queue-sla-detail', `${queue.within} из ${queue.answered} отвеченных`);
  setText('queue-abandoned', queue.abandoned);
  setText('queue-abandoned-detail', `клиент положил трубку · среднее ожидание ${duration(queue.abandonAvgWait)}`);
  setChange('queue-average-change', queue.avgWait, previous?.avgWait, true);
  setChange('queue-sla-change', queue.withinPercent, previous?.withinPercent);
  setChange('queue-abandoned-change', queue.abandoned, previous?.abandoned, true);
}

function plural(count, one, few, many) {
  const value = Math.abs(Number(count) || 0) % 100;
  if (value >= 11 && value <= 14) return many;
  const last = value % 10;
  if (last === 1) return one;
  return last >= 2 && last <= 4 ? few : many;
}

function renderMissed(callbacks, previous, today) {
  const current = today || EMPTY_CALLBACKS;
  setText('missed-without', current.withoutCallback);
  setText('missed-without-detail', `из ${current.missed} пропущенных сегодня · ${current.withoutUniqueCount} ${plural(current.withoutUniqueCount, 'номер', 'номера', 'номеров')}`);
  const missedButton = $('missed-numbers-button');
  if (missedButton) missedButton.hidden = !current.withoutCallback;
  setText('callback-average', callbacks.callbackCount ? `${callbacks.callbackAvgMinutes} мин` : '—');
  setText('callback-detail', callbacks.callbackCount
    ? `перезвонили ${callbacks.callbackCount} · ≤15 мин ${callbacks.buckets[15]} · 16–60 мин ${callbacks.buckets[60]} · >60 мин ${callbacks.buckets.more}`
    : 'перезвонов не было');
  setChange('callback-change', callbacks.callbackAvgMinutes, previous?.callbackAvgMinutes, true);
}

function showMissedNumbers() {
  const numbers = analytics.today?.withoutNumbers || [];
  const target = $('missed-numbers');
  if (!target) return;
  target.innerHTML = numbers.length
    ? `<p class="info-warning">Клиент не дождался ответа, и по этому номеру не было исходящего звонка в течение сегодняшнего дня.</p><ul class="help-list">${numbers.map(item => `<li><strong>${e(item.number)}</strong> · ${e(item.time)}</li>`).join('')}</ul>`
    : '<p class="queue-placeholder">Сегодня пропущенных звонков без перезвона нет.</p>';
  $('missed-numbers-dialog').showModal();
}

function setCabinetStatsPeriod(period) {
  const dates = periodDates(period);
  $('cabinet-stats-from').value = dates.from; $('cabinet-stats-to').value = dates.to;
  document.querySelectorAll('[data-cabinet-period]').forEach(button => {
    const active = button.dataset.cabinetPeriod === period;
    button.classList.toggle('selected', active); button.setAttribute('aria-pressed', String(active));
  });
}

async function loadCabinetStats() {
  if (account.user?.admin) {
    cabinetStatsLoading = false;
    if ($('cabinet-stats')) $('cabinet-stats').hidden = true;
    return;
  }
  cabinetStatsLoading = true;
  const finish = () => { if (typeof cabinetStatsLoading === 'boolean') cabinetStatsLoading = false; };
  if (!account.user?.extension) {
    cabinetStatsToken += 1;
    cabinetStats = EMPTY_CABINET_STATS; cabinetStatsReady = true; renderCabinetStats();
    $('cabinet-stats-error').textContent = 'Внутренний номер не привязан. Его указывает администратор.';
    $('cabinet-stats-error').hidden = false;
    finish(); return;
  }
  const from = $('cabinet-stats-from').value, to = $('cabinet-stats-to').value, token = ++cabinetStatsToken;
  $('cabinet-stats-error').hidden = true;
  if (!from || !to || from > to) {
    cabinetStats = EMPTY_CABINET_STATS; cabinetStatsReady = true; renderCabinetStats();
    $('cabinet-stats-error').textContent = 'Проверьте даты начала и окончания периода.';
    $('cabinet-stats-error').hidden = false;
    finish(); return;
  }
  try {
    const response = await fetch(`cabinet.php?${new URLSearchParams({ stats: '1', from, to })}`, { headers: { Accept: 'application/json' }, cache: 'no-store' });
    const data = await response.json().catch(() => ({}));
    if (token !== cabinetStatsToken) return;
    if (!response.ok || !data.summary) throw new Error(data.error || 'Ошибка загрузки статистики');
    cabinetStats = data; cabinetStatsReady = true; renderCabinetStats();
  } catch (error) {
    if (token !== cabinetStatsToken) return;
    cabinetStats = EMPTY_CABINET_STATS; cabinetStatsReady = false; renderCabinetStats();
    $('cabinet-stats-error').textContent = error instanceof TypeError ? 'Сервер недоступен' : error.message;
    $('cabinet-stats-error').hidden = false;
  } finally {
    if (token === cabinetStatsToken) finish();
  }
}

function renderCabinetStats() {
  const stats = cabinetStats.summary || EMPTY_SUMMARY, pct = value => stats.total ? `${Math.round(value / stats.total * 100)}%` : '0%';
  $('cabinet-metric-total').textContent = stats.total;
  $('cabinet-metric-answered').textContent = stats.answered; $('cabinet-metric-missed').textContent = stats.missed;
  $('cabinet-metric-talk').textContent = duration(stats.talk);
  $('cabinet-metric-average').textContent = duration(stats.average);
  $('cabinet-metric-average').title = stats.unknownTalk ? `Длительность неизвестна у ${stats.unknownTalk} отвеченных звонков, они исключены из среднего` : 'Средняя длительность разговора';
  $('cabinet-answered-percent').textContent = pct(stats.answered); $('cabinet-missed-percent').textContent = pct(stats.missed);
  $('cabinet-stats-period').textContent = cabinetStats.period ? `Период: ${cabinetStats.period.from} — ${cabinetStats.period.to}` : '';
}

/** Listen and whisper icons. They stay visible for every colleague and grey out until the call is joinable. */
function monitorButtons(extension, state) {
  const live = state === 'live';
  const why = state === 'offline' ? 'абонент не в сети' : 'сотрудник не разговаривает';
  // `aria-disabled` keeps the icon hoverable, so the hint explains it; `disabled` would swallow the title.
  const off = live ? '' : ' aria-disabled="true"';
  const listen = live ? 'Позвонить вам и слушать разговор, не выдавая себя' : `Недоступно: ${why}`;
  const whisper = live ? 'Позвонить вам и подсказать сотруднику: клиент вас не слышит' : `Недоступно: ${why}`;
  return `<div class="queue-member-actions"><button type="button" class="monitor-button" data-monitor="listen" data-extension="${e(extension)}"${off} title="${listen}" aria-label="Слушать"><svg aria-hidden="true"><use href="#i-headphones"/></svg></button><button type="button" class="monitor-button" data-monitor="whisper" data-extension="${e(extension)}"${off} title="${whisper}" aria-label="Подсказать"><svg aria-hidden="true"><use href="#i-mic"/></svg></button></div>`;
}

/** A member is joinable while talking, idle when reachable but silent, offline when the phone is not registered. */
function monitorState(status) {
  if (status === 'talking') return 'live';
  return status === 'offline' || status === 'unknown' ? 'offline' : 'idle';
}

function renderQueues(queues, target = 'queue-content', own = '', filtered = false) {
  // An operator's cabinet shows only the queues that contain their own number.
  const mine = own ? queues.filter(queue => queue.members.some(member => member.extension === own)) : [];
  const shown = mine.length ? mine : queues;
  const activeStatusFilter = QUEUE_STATUS_FILTERS.includes(queueStatusFilter) ? queueStatusFilter : '';
  // Compact mode shows the status as a colour dot; the legend explains the colours and filters members by status on click.
  const legend = shown.length || activeStatusFilter ? `<p class="queue-legend">${QUEUE_STATUS_FILTERS.map(key => `<button type="button" class="queue-status queue-${key}${activeStatusFilter === key ? ' active' : ''}" data-status-filter="${key}" title="Показать только «${QUEUE_STATUS[key].label}»"><i></i>${QUEUE_STATUS[key].label}</button>`).join('')}<span>Полное имя и счётчик — в подсказке</span></p>` : '';
  if (!shown.length) {
    $(target).innerHTML = `${legend}<p class="queue-placeholder">${filtered ? 'По фильтру ничего не найдено' : 'Очереди не найдены в Asterisk'}</p>`;
    return;
  }
  $(target).innerHTML = `${legend}<div class="queue-groups${shown.length > 1 ? ' many' : ''}">${shown.map(queue => {
    // Ringing phones are queue members too: a ring-all call must not empty the list.
    const members = queue.members;
    const stats = queueSummary(members);
    const waiting = queue.waiting == null ? null : Number(queue.waiting);
    return `<article class="queue-group${waiting > 0 ? ' has-waiting' : ''}"><div class="queue-summary"><strong title="${e(queue.name)}">${e(queue.name)}</strong><span>Участников <b>${stats.total}</b></span><span>На линии <b>${stats.ready}</b></span>${stats.ringing ? `<span>Звонит <b>${stats.ringing}</b></span>` : ''}<span>Разговаривают <b>${stats.talking}</b></span><span>На паузе <b>${stats.paused}</b></span><span class="queue-waiting">Клиентов в очереди <b>${waiting == null ? '—' : e(waiting)}</b></span></div>
      <ul class="queue-members">${members.map(member => {
        const status = QUEUE_STATUS[member.status] || QUEUE_STATUS.unknown;
        const named = member.extension && member.name !== member.extension;
        const title = named ? member.name : (member.extension ? `Доб. ${member.extension}` : member.name);
        // Reaching a live conversation is a shift-lead action, and never on your own number.
        // `typeof` keeps this function usable without a signed-in account (isolated render tests).
        const signedIn = typeof account !== 'undefined' ? account.user : null;
        const canListen = typeof journalCan === 'function' ? journalCan('canListen') : true;
        const canSpy = canListen && Boolean(signedIn?.canMonitor) && Boolean(signedIn.extension)
          && member.extension && member.extension !== signedIn.extension;
        const spy = canSpy ? monitorButtons(member.extension, monitorState(member.status)) : '';
        return `<li class="queue-member queue-member-${status.className}${member.paused ? ' is-paused' : ''}${own && member.extension === own ? ' own' : ''}" title="${e(`${named ? `${member.name}, доб. ${member.extension}` : title} · ${status.label}${member.paused && member.status !== 'paused' ? ', на паузе' : ''} · принято ${member.callsTaken}`)}"><strong class="queue-member-title">${e(title)}</strong><span class="queue-member-meta">${named ? `<span>Доб. ${e(member.extension)}</span>` : ''}<span title="Принято из очереди">принято <b>${e(member.callsTaken)}</b></span></span><div class="queue-member-state"><span class="queue-status queue-${status.className}"><i></i>${status.label}</span>${member.paused && member.status !== 'paused' ? '<span class="queue-status queue-paused"><i></i>На паузе</span>' : ''}</div>${spy}</li>`;
      }).join('') || '<li class="queue-placeholder">В очереди нет участников</li>'}</ul></article>`;
  }).join('')}</div>`;
}

/** Many queues or numbers do not fit beside each other: both widgets then take the full width. */
function liveWidgetsWide(queues, extensions) {
  const members = (queues || []).reduce((sum, queue) => sum + queue.members.length, 0);
  return (queues || []).length > 1 || members > 12 || (extensions || []).length > 16;
}

/** Each live widget has its own search box, so a queue query never hides subscribers. A legend status keeps only the members in that status. */
function liveFiltered(queues, extensions, query = '', status = '') {
  const needle = query.trim().toLowerCase();
  const activeStatus = QUEUE_STATUS_FILTERS.includes(status) ? status : '';
  if (!needle && !activeStatus) return { queues: (queues || []).map(queue => ({ ...queue, members: queue.members })), extensions };
  const match = (...parts) => parts.some(part => String(part ?? '').toLowerCase().includes(needle));
  // Pause is a flag, so a paused member keeps its device status: match it like the summary does.
  // Ringing is a separate status, so it deliberately matches no legend filter.
  const statusMatch = member => !activeStatus || (activeStatus === 'paused' ? Boolean(member.paused)
    : member.status === activeStatus && (activeStatus !== 'ready' || !member.paused));
  return {
    queues: (queues || []).map(queue => {
      const nameHit = needle && match(queue.name);
      return { ...queue, members: queue.members.filter(member => statusMatch(member) && (!needle || nameHit || match(member.name, member.extension))) };
    }).filter(queue => queue.members.length),
    extensions: needle ? (extensions || []).filter(member => match(member.name, member.extension)) : extensions,
  };
}

function renderInternal(extensions, filtered = false) {
  const stateOf = member => member.online === true ? 'ready' : member.online === false ? 'offline' : 'unknown';
  const counts = { ready: 0, offline: 0, unknown: 0 };
  extensions.forEach(member => counts[stateOf(member)]++);
  // The summary chips filter only this list by online status, independently from the queue legend.
  const chip = (key, label) => `<button type="button" class="queue-status queue-${key}${internalStatusFilter === key ? ' active' : ''}" data-internal-filter="${key}" title="Показать только: ${label}"><i></i>${label} <b>${counts[key]}</b></button>`;
  const summary = extensions.length ? `<p class="internal-summary">${chip('ready', 'В сети')}${chip('offline', 'Не в сети')}${counts.unknown ? chip('unknown', 'Неизвестно') : ''}</p>` : '';
  const shown = internalStatusFilter ? extensions.filter(member => stateOf(member) === internalStatusFilter) : extensions;
  // Reaching a live conversation is a shift-lead action, and never on your own number.
  const signedIn = typeof account !== 'undefined' ? account.user : null;
  const canListen = typeof journalCan === 'function' ? journalCan('canListen') : true;
  const canSpy = canListen && Boolean(signedIn?.canMonitor) && Boolean(signedIn.extension);
  $('internal-content').innerHTML = summary + `<ul class="internal-members">${shown.map(member => {
    const status = stateOf(member);
    const label = status === 'ready' ? 'В сети' : status === 'offline' ? 'Не в сети' : 'Неизвестно';
    // channelStatus comes from the live Asterisk channel; a missing value means the phone is not in a call.
    const spy = canSpy && member.extension !== (signedIn.extension || '')
      ? monitorButtons(member.extension, monitorState(member.channelStatus ?? (member.online === true ? 'ready' : 'offline'))) : '';
    return `<li${status === 'ready' ? ' class="internal-online"' : ''} title="${e(member.name)}, доб. ${e(member.extension)}"><div><strong>${e(member.name)}</strong><span>Доб. ${e(member.extension)}</span></div><span class="queue-status queue-${status}"><i></i>${label}</span>${spy}</li>`;
  }).join('') || `<li class="queue-placeholder">${filtered ? 'По фильтру никого не найдено' : 'Внутренние абоненты не найдены в Asterisk'}</li>`}</ul>`;
}

function queueFailure(message) {
  $('queue-error').textContent = `${message}. ${queueUpdatedAt ? `Последние данные: ${queueUpdatedAt}, состояние могло измениться.` : 'Повторим подключение автоматически.'}`;
  $('queue-error').hidden = false;
  $('queue-updated').textContent = 'Нет связи';
  $('live-queue').classList.add('stale');
  if (!queueUpdatedAt) $('queue-content').innerHTML = '<p class="queue-placeholder">Состояние очереди недоступно</p>';
}

function internalFailure(message) {
  $('internal-error').textContent = `${message}. ${internalUpdatedAt ? `Последние данные: ${internalUpdatedAt}, состояние могло измениться.` : 'Повторим подключение автоматически.'}`;
  $('internal-error').hidden = false;
  $('internal-updated').textContent = 'Нет свежих данных';
  $('internal-widget').classList.add('stale');
  if (!internalUpdatedAt) $('internal-content').innerHTML = '<p class="queue-placeholder">Состояние абонентов недоступно</p>';
}

async function loadQueue() {
  clearTimeout(queueTimer);
  if (state.view !== 'monitoring' || document.hidden || queueController) return;
  const controller = queueController = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 7000);
  $('queue-refresh').disabled = true;
  $('internal-refresh').disabled = true;
  $('live-queue').setAttribute('aria-busy', 'true');
  $('internal-widget').setAttribute('aria-busy', 'true');
  try {
    const requestAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
    const response = await fetch('queue.php?section=monitoring', { signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store' });
    if (await handleUnauthorized(response, requestAccountSeq)) return;
    const data = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(data.error || 'Не удалось загрузить состояние АТС');
    if (controller.signal.aborted) return;
    if (Array.isArray(data.queues)) {
      liveSnapshot.queues = data.queues;
      renderQueues(liveFiltered(data.queues, [], queueFilter, queueStatusFilter).queues, 'queue-content', '', Boolean(queueFilter.trim() || queueStatusFilter));
      queueUpdatedAt = new Date(data.updatedAt).toLocaleTimeString('ru-RU');
      $('queue-updated').textContent = `Обновлено ${queueUpdatedAt}`;
      $('queue-error').hidden = true;
      $('live-queue').classList.remove('stale');
    } else queueFailure(data.error || 'Нет связи с очередью АТС');
    if (Array.isArray(data.extensions)) {
      liveSnapshot.extensions = data.extensions;
      renderInternal(liveFiltered([], data.extensions, internalFilter).extensions, Boolean(internalFilter.trim() || internalStatusFilter));
      internalUpdatedAt = new Date(data.extensionsUpdatedAt).toLocaleTimeString('ru-RU');
      if (data.extensionsStale) internalFailure('Нет свежих данных о внутренних абонентах');
      else {
        $('internal-updated').textContent = `Обновлено ${internalUpdatedAt}`;
        $('internal-error').hidden = true;
        $('internal-widget').classList.remove('stale');
      }
    } else internalFailure(data.extensionsError || 'Нет данных о внутренних абонентах');
    const wide = liveWidgetsWide(data.queues, data.extensions);
    document.querySelector('.live-widgets').classList.toggle('wide', wide);
  } catch (error) {
    if (state.view !== 'monitoring' || document.hidden) return;
    queueFailure(error.name === 'AbortError' || error instanceof TypeError ? 'Нет связи с очередью АТС' : error.message);
    internalFailure('Нет связи с АТС');
  } finally {
    clearTimeout(timeout);
    if (queueController === controller) queueController = null;
    $('queue-refresh').disabled = false;
    $('internal-refresh').disabled = false;
    $('live-queue').removeAttribute('aria-busy');
    $('internal-widget').removeAttribute('aria-busy');
    if (state.view === 'monitoring' && !document.hidden) queueTimer = setTimeout(loadQueue, 5000);
  }
}

function stopQueue() {
  clearTimeout(queueTimer);
  queueController?.abort();
}

/** Address book: one card per extension with the live status; departments narrow the list. */
function renderDirectory(extensions, query = '', filtered = false, departments = [], selected = '') {
  const needle = query.trim().toLowerCase();
  const match = (...parts) => parts.some(part => String(part ?? '').toLowerCase().includes(needle));
  // Departments are a tree of plain-text names; resolve the full path once for search.
  const byId = new Map((departments || []).filter(item => item && item.id).map(item => [item.id, item]));
  const paths = new Map();
  const pathOf = id => {
    if (!id) return '';
    if (paths.has(id)) return paths.get(id);
    const names = [];
    const seen = new Set();
    let current = id;
    while (current && byId.has(current) && !seen.has(current) && names.length < 64) {
      seen.add(current);
      const item = byId.get(current);
      names.push(item.name);
      current = item.parent;
    }
    const path = names.reverse().join(' › ');
    paths.set(id, path);
    return path;
  };
  const departmentOf = member => pathOf(String(member.departmentId ?? '').trim());
  // A parent department also shows the subscribers of its nested sub-departments.
  const unassignedOnly = selected === 'none';
  const subtree = new Set();
  if (selected && !unassignedOnly) {
    const stack = [selected];
    while (stack.length) {
      const id = stack.pop();
      if (!id || subtree.has(id)) continue;
      subtree.add(id);
      (departments || []).forEach(item => { if (item && item.parent === id) stack.push(item.id); });
    }
  }
  const shown = (extensions || []).filter(member => {
    const id = String(member.departmentId ?? '').trim();
    if (unassignedOnly ? Boolean(id) : (selected && !subtree.has(id))) return false;
    return !needle || match(member.name, member.extension, departmentOf(member));
  });
  if (!shown.length) {
    const text = filtered ? 'По фильтру никого не найдено' : (unassignedOnly ? 'Нет абонентов без отдела' : (selected ? 'В отделе нет абонентов' : 'Абоненты не найдены в Asterisk'));
    $('directory-body').innerHTML = `<p class="directory-empty">${text}</p>`;
    return 0;
  }
  // Administrators assign a department right on the card, so the book itself is the workplace.
  const signedIn = typeof account !== 'undefined' ? account.user : null;
  const canAssign = Boolean(signedIn?.admin);
  const ownExtension = signedIn?.extension;
  const validExtension = value => typeof value === 'string' && /^[0-9]{2,5}$/.test(value);
  const ownCard = (extensions || []).find(item => item && item.extension === ownExtension);
  const ownDialable = Boolean(ownCard) && ownCard.dialable !== false;
  const callBusy = typeof directoryCallPending !== 'undefined' && Boolean(directoryCallPending);
  const departmentOptions = canAssign
    ? departmentTree(departments).map(item => ({ id: item.id, label: `${departmentIndent(item.depth)}${item.name}` }))
    : [];
  $('directory-body').innerHTML = shown.map(member => {
    const status = member.online === true ? (member.channelStatus === 'talking' ? 'busy' : 'ready')
      : member.online === false ? 'offline' : 'unknown';
    const label = member.statusVisible === false ? 'Статус недоступен'
      : { ready: 'Свободен', busy: 'Занят', offline: 'Недоступен', unknown: 'Состояние неизвестно' }[status];
    const named = member.name && member.name !== member.extension;
    const current = String(member.departmentId ?? '').trim();
    // Everyone sees the department; only an administrator can change it from the card.
    const assign = canAssign
      ? `<select class="directory-card-department" data-assign-card="${e(member.extension)}" aria-label="Отдел абонента ${e(member.extension)}" title="Отдел абонента"><option value="">Без отдела</option>${departmentOptions.map(option => `<option value="${e(option.id)}"${option.id === current ? ' selected' : ''}>${e(option.label)}</option>`).join('')}</select>`
      : `<span class="directory-card-department-readonly" title="Отдел">${e(departmentOf(member) || 'Без отдела')}</span>`;
    const canCall = ownDialable && validExtension(ownExtension) && validExtension(member.extension)
      && member.extension !== ownExtension && member.dialable !== false;
    const call = canCall
      ? `<div class="queue-member-actions directory-card-actions"><button type="button" class="monitor-button" data-call-extension="${e(member.extension)}" title="Позвонить на номер ${e(member.extension)}" aria-label="Позвонить на номер ${e(member.extension)}"${callBusy ? ' disabled aria-busy="true"' : ''}><svg aria-hidden="true"><use href="#i-phone"/></svg></button></div>`
      : '';
    return `<article class="directory-card directory-card-${status}" title="${e(label)}"><span class="directory-avatar"><svg aria-hidden="true"><use href="#i-user"/></svg></span><div class="directory-card-info"><strong class="directory-card-name">${e(named ? member.name : 'Без подписи')}</strong><span class="directory-card-ext">${e(member.extension)}</span>${assign}${call}</div></article>`;
  }).join('');
  return shown.length;
}

/** Department chips: the root shows every extension, each department shows its own subtree. */
function renderDirectoryDepartments(departments, selected = '', extensions = []) {
  const tree = departmentTree(departments);
  const counts = new Map();
  (extensions || []).forEach(item => {
    const id = String(item.departmentId ?? '').trim();
    if (id) counts.set(id, (counts.get(id) || 0) + 1);
  });
  const chip = (id, label, count, active, depth = 0) => `<button type="button" class="directory-department${depth ? ' nested' : ''}${active ? ' active' : ''}" data-directory-department="${e(id)}" data-depth="${depth}" aria-pressed="${active ? 'true' : 'false'}"><span class="directory-department-name">${label}</span><span class="directory-department-count">${count}</span></button>`;
  const chips = [chip('', 'Все абоненты', (extensions || []).length, !selected)];
  // Unassigned extensions are the inbox for distributing the book, so they get their own row.
  const unassigned = (extensions || []).filter(item => !String(item.departmentId ?? '').trim()).length;
  if (unassigned || selected === 'none') chips.push(chip('none', 'Без отдела', unassigned, selected === 'none'));
  tree.forEach(item => chips.push(chip(item.id, e(item.name), counts.get(item.id) || 0, item.id === selected, item.depth)));
  $('directory-departments').innerHTML = chips.join('');
}

function refreshDirectoryView() {
  renderDirectoryDepartments(directoryDepartments, directoryDepartmentFilter, directoryExtensions);
  renderDirectory(directoryExtensions, directoryFilter, Boolean(directoryFilter.trim()), directoryDepartments, directoryDepartmentFilter);
}

function directoryFailure(message) {
  $('directory-error').textContent = `${message}. ${directoryUpdatedAt ? `Последние данные: ${directoryUpdatedAt}, состояние могло измениться.` : 'Повторим подключение автоматически.'}`;
  $('directory-error').hidden = false;
  $('directory-updated').textContent = 'Нет связи';
  $('directory-view').classList.add('stale');
}

async function loadDirectory() {
  clearTimeout(directoryTimer);
  if (state.view !== 'directory' || document.hidden || directoryController) return;
  const controller = directoryController = new AbortController();
  let timedOut = false;
  const timeout = setTimeout(() => { timedOut = true; controller.abort(); }, 7000);
  const view = $('directory-view');
  $('directory-refresh').disabled = true;
  view.setAttribute('aria-busy', 'true');
  try {
    const requestAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
    const response = await fetch('queue.php?section=directory', { signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store' });
    if (await handleUnauthorized(response, requestAccountSeq)) return;
    let data;
    try {
      data = await response.json();
    } catch (error) {
      if (controller.signal.aborted) throw error;
      throw new Error('Сервер вернул некорректный ответ');
    }
    if (!response.ok) throw new Error(data?.error || 'Не удалось загрузить адресную книгу');
    if (controller.signal.aborted) {
      if (timedOut) throw Object.assign(new Error('timeout'), { name: 'AbortError' });
      return;
    }
    if (!Array.isArray(data.extensions)) throw new Error(data.extensionsError || 'Нет свежих данных об абонентах');
    directoryExtensions = data.extensions;
    directoryDepartments = Array.isArray(data.departments) ? data.departments : [];
    refreshDirectoryView();
    directoryUpdatedAt = new Date(data.extensionsUpdatedAt).toLocaleTimeString('ru-RU');
    $('directory-updated').textContent = data.extensionsStale ? 'Нет свежих данных' : `Обновлено ${directoryUpdatedAt}`;
    $('directory-error').hidden = true;
    view.classList.remove('stale');
  } catch (error) {
    // Abort without timeout means the view changed or polling stopped; a timeout must be reported.
    if (controller.signal.aborted && !timedOut) return;
    directoryFailure(timedOut || error.name === 'AbortError' ? 'Нет ответа от сервера' : error.message);
  } finally {
    clearTimeout(timeout);
    if (directoryController === controller) directoryController = null;
    $('directory-refresh').disabled = false;
    view.removeAttribute('aria-busy');
    if (state.view === 'directory' && !document.hidden) directoryTimer = setTimeout(loadDirectory, 20000);
  }
}

function stopDirectory() {
  clearTimeout(directoryTimer);
  directoryController?.abort();
  directoryController = null;
}

function setView(view) {
  if (!currentViewAllowed(view)) {
    if (view === 'cabinet' && !account.user) openLogin();
    view = fallbackView();
  }
  const previousView = state.view;
  state.view = view;
  document.body.dataset.view = view;
  const titles = { monitoring: 'Мониторинг', analytics: 'Аналитика', cabinet: 'Личный кабинет', directory: 'Адресная книга', locked: 'Требуется вход' };
  const descriptions = {
    monitoring: 'Очереди и внутренние абоненты в реальном времени. Данные обновляются каждые 5 секунд.',
    analytics: 'Каждый разговор — часть общей картины. Все звонки в одном месте.',
    directory: 'Номера и подписи абонентов из Asterisk. Подпись — как сотрудник записан в станции.',
    locked: 'Разделы скрыты администратором и открываются после входа в личный кабинет.',
  };
  const title = titles[view] || 'Журнал звонков';
  $('page-title').textContent = title;
  $('breadcrumb-title').textContent = title; document.title = `CDRViewer · ${title}`;
  $('page-description').textContent = descriptions[view] || 'Каждый разговор — часть общей картины. Все звонки в одном месте.';
  $('monitoring-view').hidden = view !== 'monitoring'; $('analytics-view').hidden = view !== 'analytics'; $('calls-panel').hidden = view !== 'calls';
  $('cabinet-view').hidden = view !== 'cabinet'; $('directory-view').hidden = view !== 'directory'; $('locked-view').hidden = view !== 'locked';
  $('export').hidden = view === 'cabinet' || view === 'directory' || view === 'monitoring' || view === 'locked'
    || (typeof journalCan === 'function' && !journalCan('canExport'));
  $('refresh').hidden = view === 'locked';
  $('date-error').hidden = view !== 'calls' || !$('date-from').value || !$('date-to').value || $('date-from').value <= $('date-to').value;
  document.querySelectorAll('.nav [data-view]').forEach(button => {
    const active = button.dataset.view === view;
    button.classList.toggle('active', active);
    if (active) button.setAttribute('aria-current', 'page'); else button.removeAttribute('aria-current');
  });
  if (view !== 'monitoring') stopQueue();
  if (view !== 'directory') stopDirectory();
  if (view !== 'analytics' && typeof stopAnalytics === 'function') stopAnalytics();
  stopCabinet(); cabinetController = null;
  if (view === 'monitoring') loadQueue();
  else if (view === 'analytics') { renderAnalytics(); loadAnalytics(); }
  else if (view === 'cabinet') {
    if (previousView !== 'cabinet') {
      if (typeof clearCabinetState === 'function') clearCabinetState();
      else { cabinetData = null; cabinetUsersKey = ''; departmentAdminKey = ''; accessAdminKey = ''; accessAdminBase = null; accessDirty = false; }
    }
    loadCabinet();
  }
  else if (view === 'directory') {
    if (typeof refreshDirectoryView === 'function' && typeof directoryExtensions !== 'undefined' && directoryExtensions.length) refreshDirectoryView();
    loadDirectory();
  }
  else if (view === 'locked') { $('calls-panel').hidden = true; }
  else { render(); if (typeof journalLoaded === 'undefined' || !journalLoaded) load(state.searched, true); }
  if (['calls', 'monitoring', 'analytics', 'directory', 'cabinet'].includes(view)
    && typeof history !== 'undefined' && typeof history.replaceState === 'function' && typeof location !== 'undefined') {
    const hash = `#${view}`;
    if (location.hash !== hash) {
      try { history.replaceState(null, '', hash); } catch { /* URL updates are optional */ }
    }
  }
}
function renderChart(data) {
  const from = $('analytics-from').value, to = $('analytics-to').value, daily = from !== to;
  const buckets = new Map();
  let items = data.hours.map(item => ({ ...item, key: item.hour }));
  if (daily) {
    const days = [];
    if (from && to && from <= to) {
      for (const date = new Date(`${from}T00:00`); localDate(date) <= to && days.length < 400; date.setDate(date.getDate() + 1)) days.push(localDate(date));
    }
    const monthly = days.length > 62;
    items = data.days.map(item => ({ ...item, key: monthly ? item.day.slice(0, 7) : item.day }));
    days.forEach(day => {
      const key = monthly ? day.slice(0, 7) : day;
      if (!buckets.has(key)) buckets.set(key, { answered: 0, missed: 0, label: monthly ? `${key.slice(5)}.${key.slice(2, 4)}` : `${day.slice(8)}.${day.slice(5, 7)}` });
    });
    $('chart-subtitle').textContent = monthly ? 'По месяцам' : 'По дням';
  } else {
    const hours = items.map(item => item.hour);
    const min = Math.min(8, ...hours), max = Math.max(19, ...hours);
    for (let hour = min; hour <= max; hour++) buckets.set(hour, { answered: 0, missed: 0, label: `${String(hour).padStart(2, '0')}:00` });
    $('chart-subtitle').textContent = 'Распределение в течение дня';
  }
  items.forEach(item => {
    const bucket = buckets.get(item.key);
    if (bucket) { bucket.answered += item.answered; bucket.missed += item.missed; }
  });
  const values = [...buckets.values()], max = Math.max(4, ...values.map(item => item.answered + item.missed));
  const height = 160;
  const top = 8, bottom = height - 22, left = 32, plotWidth = 690;
  const spacing = plotWidth / Math.max(1, values.length), barWidth = Math.min(22, spacing * 0.6);
  const labelStep = Math.ceil(values.length / 16);
  $('activity-chart').innerHTML = `<svg viewBox="0 0 740 ${height}" aria-hidden="true">
    ${[0, 1, 2].map(i => { const y = top + i * (bottom - top) / 2; return `<path class="chart-grid" d="M${left} ${y}H732"/><text class="chart-label" x="20" y="${y + 4}" text-anchor="end">${Math.round(max * (2 - i) / 2)}</text>`; }).join('')}
    ${values.map((value, i) => {
      const x = left + spacing * (i + 0.5), scale = (bottom - top) / max;
      return `<g><title>${value.label}: отвечено ${value.answered}, без ответа ${value.missed}</title><rect class="bar-answered" x="${x - barWidth / 2}" y="${bottom - value.answered * scale}" width="${barWidth}" height="${value.answered * scale}" rx="3"/><rect class="bar-missed" x="${x - barWidth / 2}" y="${bottom - (value.answered + value.missed) * scale}" width="${barWidth}" height="${value.missed * scale}" rx="3"/>${i % labelStep === 0 ? `<text class="chart-label" x="${x}" y="${height - 6}" text-anchor="middle">${value.label}</text>` : ''}</g>`;
    }).join('')}</svg>`;
  $('activity-chart').setAttribute('aria-label', `Активность звонков. ${values.map(value => `${value.label}: отвечено ${value.answered}, без ответа ${value.missed}`).join('; ') || 'Нет данных'}`);
}

function renderDirections(directions, total) {
  const counts = Object.keys(DIRECTIONS).map(key => directions[key] || 0);
  const circumference = 2 * Math.PI * 46;
  const lengths = counts.map(value => total ? value / total * circumference : 0);
  $('segment-in').setAttribute('stroke-dasharray', `${lengths[0]} ${circumference}`);
  $('segment-out').setAttribute('stroke-dasharray', `${lengths[1]} ${circumference}`);
  $('segment-out').setAttribute('stroke-dashoffset', String(-lengths[0]));
  $('direction-total').textContent = total;
  $('direction-legend').innerHTML = ['Входящие', 'Исходящие', 'Внутренние'].map((label, i) => `<div><span><i class="legend-dot direction-${i}"></i>${label}</span><strong>${counts[i]}</strong></div>`).join('');
}

const player = $('mini-audio');
let playingId = '';
function syncPlayButtons() {
  document.querySelectorAll('[data-play]').forEach(button => {
    const active = button.dataset.play === playingId && !player.paused;
    button.classList.toggle('playing', active);
    button.setAttribute('aria-label', active ? 'Пауза' : 'Прослушать запись');
    button.innerHTML = icon(active ? 'pause' : 'play');
  });
}
function placePlayer(button) {
  const box = $('mini-player'), rect = button.getBoundingClientRect(), width = box.offsetWidth, height = box.offsetHeight;
  const left = Math.max(8, Math.min(rect.left + rect.width / 2 - width / 2, document.documentElement.clientWidth - width - 8));
  const below = rect.bottom + 8 + height <= window.innerHeight;
  box.style.left = `${left + window.scrollX}px`;
  box.style.top = `${(below ? rect.bottom + 8 : rect.top - height - 8) + window.scrollY}px`;
}
function openPlayer(button) {
  const id = button.dataset.play, open = !$('mini-player').hidden;
  if (open && id === playingId) { if (player.paused) player.play().catch(() => {}); else player.pause(); return; }
  const call = calls.find(item => String(item.recordingId) === id);
  if (id !== playingId) { player.src = `recording.php?id=${encodeURIComponent(id)}`; playingId = id; }
  $('mini-player-title').textContent = call ? `${call.calldate} · ${call.src} → ${call.dst}` : 'Запись разговора';
  $('mini-download').href = `recording.php?id=${encodeURIComponent(id)}&download=1`;
  $('mini-download').hidden = !journalCan('canDownload');
  $('mini-player').hidden = false; placePlayer(button);
  pauseCallAudio();
  player.play().catch(() => { toast('Не удалось воспроизвести запись'); syncPlayButtons(); });
}
function closePlayer() { player.pause(); $('mini-player').hidden = true; }
['play', 'pause', 'ended'].forEach(name => player.addEventListener(name, syncPlayButtons));
$('mini-player-close').onclick = closePlayer;
document.addEventListener('keydown', event => { if (event.key === 'Escape' && !$('mini-player').hidden) closePlayer(); });
document.addEventListener('click', event => { if (!$('mini-player').hidden && !event.target.closest('#mini-player, [data-play]')) closePlayer(); });
window.addEventListener('resize', () => { const button = document.querySelector(`[data-play="${CSS.escape(playingId)}"]`); if (button && !$('mini-player').hidden) placePlayer(button); });
let historyController;
function pauseCallAudio() {
  document.querySelectorAll('[data-call-audio]').forEach(audio => audio.pause());
}
function callRecording(id, title = 'Запись разговора') {
  if (!journalCan('canListen')) return '';
  const url = `recording.php?id=${encodeURIComponent(id)}`;
  return `<section class="audio-panel"><div><strong>${icon('headphones')}${e(title)}</strong></div>
    <audio data-call-audio controls preload="metadata" src="${e(url)}" aria-label="${e(title)}"></audio>
    ${journalCan('canDownload') ? `<a class="text-button" href="${e(url)}&amp;download=1">${icon('download')}Скачать запись</a>` : ''}</section>`;
}
function renderCall(call, history = null, message = 'Загрузка этапов звонка…') {
  const status = callResult(call), chain = chainLabel(call);
  const totals = history?.totals || { wait: call.waitsec, talk: call.billsec, total: call.duration ?? call.waitsec + call.billsec };
  const recordings = history ? history.recordings : (call.recording ? [call.recordingId] : []);
  const steps = history?.steps || [];
  const timeline = steps.length ? `<ol class="call-timeline">${steps.map(step => {
    const details = step.kind === 'talk' ? [talkDurationLabel(step.seconds), ...step.details] : step.details;
    return `<li class="call-step step-${e(step.kind)}">
    <div class="step-time"><time>${e(step.time)}</time>${step.seconds > 0 ? `<span>${duration(step.seconds)}</span>` : ''}</div>
    <div class="step-content"><h3>${e(step.title)}</h3>${details.length ? `<ul>${details.map(detail => `<li>${e(detail)}</li>`).join('')}</ul>` : ''}
      ${step.recordingId != null ? callRecording(step.recordingId) : ''}</div></li>`;
  }).join('')}</ol>` : '';
  $('call-details').innerHTML = `<div class="call-title"><h2 id="call-dialog-title">${DIRECTIONS[call.direction]} звонок</h2><span class="status ${status.className}"><i></i>${status.label}</span></div>
    <div class="call-meta"><p class="call-date">${e(new Date(call.timestamp).toLocaleDateString('ru-RU', { day: 'numeric', month: 'long', year: 'numeric' }))} · ${e(call.calldate.slice(11, 19))} · время АТС</p>
      ${chain ? `<p class="call-chain">${e(chain)}</p>` : ''}</div>
    <div class="call-overview"><div class="call-route"><div><small>ОТКУДА</small><strong>${e(call.src)}</strong><span>${e(call.srcName)}</span></div>${icon('arrow')}<div><small>КУДА</small><strong>${e(call.dst)}</strong><span>${e(call.dstName)}</span></div></div>
      <div class="call-statistics"><div><small>Разговор</small><strong>${totals.talkKnown === false || call.talkKnown === false ? '—' : duration(totals.talk)}</strong></div><div><small>${call.status === 'ANSWERED' ? 'До ответа оператора' : 'Без оператора'}</small><strong>${duration(totals.wait)}</strong></div><div><small>Общая длительность</small><strong>${duration(totals.total)}</strong></div></div></div>
    <section class="call-history" aria-label="Этапы звонка"><h3>Этапы звонка</h3>
      ${timeline}${!history?.complete ? `<p class="history-note" role="status">${e(history ? 'Подробная история недоступна для этого звонка. Показаны данные CDR.' : message)}</p>` : '<p class="history-note">Очередь и вызов сотрудникам могут идти одновременно, их время не суммируется</p>'}</section>
    ${recordings.map(id => callRecording(id, history?.complete ? 'Общая запись звонка' : 'Запись разговора')).join('')}
    ${!recordings.length && !steps.some(step => step.recordingId != null) && journalCan('canListen') ? '<div class="no-audio">Аудиозапись для этого звонка отсутствует</div>' : ''}
    ${call.comment && journalCan('canReadComments') ? `<p class="call-date">Комментарий в CDR: ${e(call.comment)}</p>` : ''}
    <details class="technical-details"><summary>Технические данные CDR</summary><dl><dt>id</dt><dd>${call.cdrId}</dd><dt>linkedid</dt><dd>${e(call.linkedid)}</dd><dt>uniqueid</dt><dd>${e(call.uniqueid)}</dd><dt>channel</dt><dd>${e(call.channel)}</dd><dt>dstchannel</dt><dd>${e(call.dstchannel || '—')}</dd><dt>disposition CDR</dt><dd>${e(call.disposition)}</dd><dt>billsec CDR (ответ АТС)</dt><dd>${call.cdrBillsec ?? call.billsec}</dd><dt>Записей CDR</dt><dd>${call.legs}</dd></dl></details>`;
  document.querySelectorAll('[data-call-audio]').forEach(audio => audio.addEventListener('play', () => {
    player.pause();
    document.querySelectorAll('[data-call-audio]').forEach(other => { if (other !== audio) other.pause(); });
  }));
}
async function showCall(id) {
  const call = calls.find(item => item.id === id);
  if (!call) return;
  historyController?.abort();
  const controller = historyController = new AbortController();
  closePlayer(); pauseCallAudio();
  renderCall(call);
  if (!$('call-dialog').open) $('call-dialog').showModal();
  $('call-details').setAttribute('aria-busy', 'true');
  try {
    const response = await fetch(`api.php?${new URLSearchParams({ call: id })}`, { signal: controller.signal, headers: { Accept: 'application/json' } });
    const history = await response.json().catch(() => ({}));
    if ([401, 403, 404, 503].includes(response.status)) {
      if (controller.signal.aborted) return;
      pauseCallAudio();
      if ($('call-dialog').open) $('call-dialog').close();
      const details = $('call-details'); if (details) details.innerHTML = '';
      if ([401, 403].includes(response.status) && typeof loadAccount === 'function') loadAccount();
      toast(history.error || (response.status === 503 ? 'Доступ временно недоступен' : 'Звонок недоступен'));
      return;
    }
    if (!response.ok || !history.call || !Array.isArray(history.steps) || !Array.isArray(history.recordings)) throw new Error(history.error || 'Не удалось загрузить историю звонка');
    if (controller.signal.aborted || !$('call-dialog').open) return;
    pauseCallAudio();
    renderCall(normalize(history.call), history);
  } catch (error) {
    if (controller.signal.aborted || !$('call-dialog').open) return;
    pauseCallAudio();
    renderCall(call, null, `${error instanceof TypeError ? 'Сервер недоступен' : error.message}. Показаны данные CDR, откройте карточку повторно для загрузки этапов.`);
  } finally {
    if (historyController === controller) $('call-details').removeAttribute('aria-busy');
  }
}

function editComment(button) {
  if (!journalCan('canEditComments')) return;
  const call = calls.find(item => item.id === button.dataset.comment);
  if (!call) return;
  const input = document.createElement('input');
  input.className = 'comment-input'; input.maxLength = 255;
  input.value = call.comment; input.setAttribute('aria-label', 'Комментарий: Enter — сохранить, Escape — отменить');
  button.replaceWith(input); input.focus(); input.select();
  const restore = () => { if (input.isConnected) input.replaceWith(button); };
  input.onblur = restore;
  input.onkeydown = async event => {
    if (event.key === 'Escape') { event.preventDefault(); restore(); return; }
    if (event.key !== 'Enter' || event.isComposing) return;
    event.preventDefault();
    if (input.value === call.comment) { restore(); return; }
    input.onblur = null; input.disabled = true;
    const callOwner = account.user?.login || '';
    try {
      const response = await fetch('comment.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CDRViewer': '1', 'X-CSRF-Token': account.csrf || '' },
        body: JSON.stringify({ id: call.cdrId, comment: input.value }),
      });
      const data = await response.json();
      if (!response.ok) throw new Error(data.error || 'Ошибка сохранения');
      if (account.user?.login !== callOwner) return;
      const current = calls.find(item => item.id === call.id);
      if (current) current.comment = data.comment;
      render(); toast('Комментарий сохранён в CDR');
    } catch (error) {
      input.disabled = false; input.onblur = restore; input.focus();
      toast(error instanceof TypeError ? 'Сервер недоступен' : error.message);
    }
  };
}

function info(title, content) {
  $('info-content').innerHTML = `<h2 id="info-title">${title}</h2>${content}`;
  $('info-dialog').showModal();
}


const options = list => list.map(([value, text]) => `<option value="${e(value)}">${e(text)}</option>`).join('');
function filterCell({ kind, field, label }) {
  if (kind === 'period') return `<div class="journal-periods" role="group" aria-label="Быстрый период"><button type="button" data-journal-period="yesterday" aria-pressed="false">Вчера</button><button type="button" data-journal-period="today" aria-pressed="false">Сегодня</button><button type="button" data-journal-period="week" aria-pressed="false">7 дней</button><button type="button" data-journal-period="month" aria-pressed="false">30 дней</button></div><span class="sf-sep">С</span><input type="date" id="date-from" aria-label="Дата начала" required><input type="time" name="from_time" value="00:00" aria-label="Время с"><span class="sf-sep">по</span><input type="date" id="date-to" aria-label="Дата окончания" required><input type="time" name="to_time" value="23:59" aria-label="Время по">`;
  if (kind === 'text') {
    const numberField = field === 'src' || field === 'dst';
    return `<input id="f-${field}" name="${field}" maxlength="${numberField ? 200 : 80}"${numberField ? ' placeholder="1001, 1003, _1XXX" title="Несколько номеров через запятую, пробел или точку с запятой. Маска Asterisk, например _1XXX"' : ''} autocomplete="off" aria-label="${label}"><label><input type="checkbox" name="${field}_neg" value="1">Не</label><span class="sf-modes" role="radiogroup" aria-label="${label}: условие">${MODES.map(([value, text]) => `<label><input type="radio" name="${field}_mod" value="${value}"${value === 'begins' ? ' checked' : ''}>${text}</label>`).join('')}</span>`;
  }
  if (kind === 'range') return `<input type="number" name="${field}_min" min="0" step="1" placeholder="от" aria-label="${label} от, сек."><span class="sf-sep">—</span><input type="number" name="${field}_max" min="0" step="1" placeholder="до" aria-label="${label} до, сек."><span class="sf-sep">сек.</span>`;
  return `<label><input type="checkbox" name="${field}_neg" value="1">Не</label><select id="f-${field}" name="${field}" aria-label="${label}">${options(OPTIONS[field])}</select>`;
}
$('sf-grid').innerHTML = '<div class="sf-head">Сортировка</div><div class="sf-head">Фильтры</div>'
  + FILTER_ROWS.map(row => `<div class="sf-row" data-filter-row="${row.field || row.kind}"${row.extra ? ' data-extra hidden' : ''}><div class="sf-sort">${row.sort ? `<label><input type="radio" name="sort_field" value="${row.sort}"${row.sort === 'date' ? ' checked' : ''}>${row.label}</label>` : `<span>${row.label}</span>`}</div><div class="sf-filter">${filterCell(row)}</div></div>`).join('')
  + `<div class="sf-row" data-filter-row="recorded"><div class="sf-sort"><select name="sort_order" aria-label="Порядок сортировки"><option value="desc">по убыванию</option><option value="asc">по возрастанию</option></select></div><div class="sf-filter"><label>Строк на странице <select id="page-size" name="size">${PAGE_SIZES.map(size => `<option${size === 100 ? ' selected' : ''}>${size}</option>`).join('')}</select></label><label id="recorded-only-row"><input id="recorded-only" name="recorded" value="1" type="checkbox">Только с записью</label></div></div>`
  + '<div class="sf-row"><div class="sf-sort"></div><div class="sf-filter"><button type="button" class="text-button more-filters" id="more-filters" aria-expanded="false">Дополнительные фильтры</button><span class="filter-count" id="filter-count" title="Заполнено дополнительных фильтров" hidden></span></div></div>';

function toggleExtra(open) {
  document.querySelectorAll('#sf-grid [data-extra]').forEach(row => { row.hidden = !open || row.dataset.rightHidden === '1'; });
  $('more-filters').setAttribute('aria-expanded', String(open));
  $('more-filters').textContent = open ? 'Скрыть дополнительные фильтры' : 'Дополнительные фильтры';
  if ($('extra-filters').querySelector('[name=sort_field]:checked')?.closest('[hidden]')) {
    state.sort = 'date'; syncSort(); reloadPage();
  }
}
$('extra-filters').onsubmit = event => { event.preventDefault(); updateFilterCount(); state.page = 1; load(true); };
$('extra-filters').addEventListener('input', event => {
  const { name = '' } = event.target;
  updateFilterCount();
  if (name.startsWith('sort_')) {
    // Sorting never changes the row set, so it can be applied without a new search.
    state.sort = $('extra-filters').elements.sort_field.value;
    state.ascending = $('extra-filters').elements.sort_order.value === 'asc';
    reloadPage();
    return;
  }
  // Everything that changes the row set, including page size and recordings, waits for «Искать».
  state.searched = false; $('search-summary').hidden = true;
  markFiltersDirty();
});
['date-from', 'date-to'].forEach(id => $(id).addEventListener('change', () => {
  syncJournalPeriod('');
  markFiltersDirty();
}));
document.querySelectorAll('[data-journal-period]').forEach(button => button.onclick = () => {
  setPeriod(button.dataset.journalPeriod);
  state.page = 1;
  load(true);
});
document.querySelectorAll('[data-sort]').forEach(button => button.onclick = () => {
  state.ascending = state.sort === button.dataset.sort ? !state.ascending : false;
  state.sort = button.dataset.sort; syncSort(); reloadPage();
});
$('prev-page').onclick = () => reloadPage(journal.page - 1);
$('next-page').onclick = () => reloadPage(journal.page + 1);
$('more-filters').onclick = () => toggleExtra($('more-filters').getAttribute('aria-expanded') !== 'true');
$('reset-filters').onclick = resetFilters; $('empty-reset').onclick = resetFilters;
$('refresh').onclick = () => { if (state.view === 'monitoring') { loadQueue(); } else if (state.view === 'analytics') { loadAnalytics(); } else if (state.view === 'cabinet') { refreshCabinet(); } else if (state.view === 'directory') { loadDirectory(); } else { load(state.searched, true); if (typeof loadFilterTemplates === 'function') loadFilterTemplates(); } };
$('queue-filter').oninput = () => {
  queueFilter = $('queue-filter').value;
  renderQueues(liveFiltered(liveSnapshot.queues, [], queueFilter, queueStatusFilter).queues, 'queue-content', '', Boolean(queueFilter.trim() || queueStatusFilter));
};
$('internal-filter').oninput = () => {
  internalFilter = $('internal-filter').value;
  renderInternal(liveFiltered([], liveSnapshot.extensions, internalFilter).extensions, Boolean(internalFilter.trim() || internalStatusFilter));
};
// The queue legend and the internal summary chips filter only their own widget by status.
document.addEventListener('click', event => {
  const chip = event.target.closest('[data-status-filter]');
  if (chip) {
    queueStatusFilter = queueStatusFilter === chip.dataset.statusFilter ? '' : chip.dataset.statusFilter;
    renderQueues(liveFiltered(liveSnapshot.queues, [], queueFilter, queueStatusFilter).queues, 'queue-content', '', Boolean(queueFilter.trim() || queueStatusFilter));
    if (cabinetData) renderCabinet();
    return;
  }
  const internalChip = event.target.closest('[data-internal-filter]');
  if (!internalChip) return;
  internalStatusFilter = internalStatusFilter === internalChip.dataset.internalFilter ? '' : internalChip.dataset.internalFilter;
  renderInternal(liveFiltered([], liveSnapshot.extensions, internalFilter).extensions, Boolean(internalFilter.trim() || internalStatusFilter));
});
$('queue-refresh').onclick = loadQueue;
$('internal-refresh').onclick = loadQueue;
$('directory-refresh').onclick = loadDirectory;
$('directory-filter').oninput = () => {
  directoryFilter = $('directory-filter').value;
  refreshDirectoryView();
};
$('directory-departments').onclick = event => {
  const chip = event.target.closest('[data-directory-department]');
  if (!chip) return;
  directoryDepartmentFilter = chip.dataset.directoryDepartment || '';
  refreshDirectoryView();
};
$('directory-body').addEventListener('click', event => {
  const button = event.target.closest('button[data-call-extension]');
  if (!button || button.disabled) return;
  startDirectoryCall(button);
});
$('directory-body').addEventListener('change', async event => {
  const select = event.target.closest('[data-assign-card]');
  if (!select) return;
  select.disabled = true;
  const extension = select.dataset.assignCard;
  try {
    await cabinetPost('assignDepartment', { extension, departmentId: select.value });
    // Patch the cached snapshots so the card, the counts and the cabinet stay in sync without a reload.
    const patch = item => { if (String(item.extension) === extension) item.departmentId = select.value; };
    directoryExtensions.forEach(patch);
    (cabinetData?.extensions || []).forEach(patch);
    toast(select.value ? 'Отдел абонента обновлён' : 'Абонент снят с отдела');
  } catch (error) {
    toast(error instanceof TypeError ? 'Сервер недоступен' : error.message);
  }
  refreshDirectoryView();
});
document.addEventListener('visibilitychange', () => {
  if (document.hidden) { stopQueue(); stopCabinet(); stopDirectory(); stopAnalytics(); }
  else {
    if (typeof loadAccount === 'function') loadAccount();
    if (state.view === 'monitoring') loadQueue();
    else if (state.view === 'cabinet') loadCabinet();
    else if (state.view === 'directory') loadDirectory();
    else if (state.view === 'analytics') loadAnalytics();
    else if (state.view === 'calls' && typeof loadFilterTemplates === 'function') loadFilterTemplates();
  }
});
window.addEventListener('pagehide', () => { stopQueue(); stopCabinet(); stopDirectory(); stopAnalytics(); });
$('calls-body').onclick = event => {
  const play = event.target.closest('[data-play]');
  if (play) { openPlayer(play); return; }
  const comment = event.target.closest('[data-comment]');
  if (comment) { editComment(comment); return; }
  const button = event.target.closest('[data-call]'); if (button) showCall(button.dataset.call);
};
$('close-call').onclick = () => $('call-dialog').close();
$('call-dialog').addEventListener('close', () => {
  // The close event can arrive after another call has already opened.
  if ($('call-dialog').open) return;
  historyController?.abort(); pauseCallAudio();
});
$('close-info').onclick = () => $('info-dialog').close();
$('close-missed-numbers').onclick = () => $('missed-numbers-dialog').close();
$('missed-numbers-button').onclick = showMissedNumbers;
document.querySelectorAll('dialog').forEach(dialog => dialog.addEventListener('click', event => {
  const rect = dialog.getBoundingClientRect();
  if (event.target === dialog && (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom)) dialog.close();
}));
$('export').onclick = async () => {
  const fromAnalytics = state.view === 'analytics';
  const params = fromAnalytics ? new URLSearchParams({ from: $('analytics-from').value, to: $('analytics-to').value, view: 'analytics' }) : journalParams();
  params.delete('page'); params.delete('size'); params.set('format', 'csv');
  $('export').disabled = true;
  const ownerKey = typeof accessOwnerKey === 'function' ? accessOwnerKey() : '';
  try {
    const requestAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
    const response = await fetch(`api.php?${params}`);
    if (await handleUnauthorized(response, requestAccountSeq)) { $('export').disabled = false; return; }
    if (!response.ok) throw new Error((await response.json().catch(() => ({}))).error || 'Не удалось выгрузить CSV');
    const blob = await response.blob();
    if (ownerKey && typeof accessOwnerKey === 'function' && ownerKey !== accessOwnerKey()) return;
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a'); link.href = url; link.download = `cdr-${params.get('from')}-${params.get('to')}.csv`;
    document.body.append(link); link.click(); link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000); toast(`Экспортировано звонков: ${response.headers.get('X-CDR-Count') ?? '—'}`);
  } catch (error) {
    toast(error instanceof TypeError ? 'Сервер недоступен' : error.message);
  } finally {
    $('export').disabled = fromAnalytics ? !analytics.summary.total : !journal.total;
  }
};
$('help').onclick = () => info('Быстрый старт', '<ul class="help-list"><li>Выберите день или период. Кнопка обновления перезагружает данные с АТС.</li><li>«Фильтры» ищут ровно то, что видно в строке журнала: кто звонил, куда звонили, каналы, комментарий, длительность и статус звонка. В полях «Кто звонил» и «Куда звонили» можно указать несколько номеров через запятую, пробел или точку с запятой, либо маску Asterisk, например _1XXX. Отметка «Не» исключает звонок целиком, поэтому найденное и исключённое всегда дают весь период.</li><li>Все фильтры, число строк на странице и «Только с записью» применяются по кнопке «Искать». Сортировка по заголовку столбца применяется сразу и число найденных звонков не меняет.</li><li>Статус звонка показывает, чем звонок закончился для клиента: «Ответил сотрудник», «Ответ без сотрудника» (ответила АТС), «Не дождался ответа» (клиент положил трубку до очереди), «Без ответа оператора» (клиент положил трубку в очереди), «Никто не ответил», «Занято», «Ошибка».</li><li>Вошедшие пользователи могут сохранять личные шаблоны фильтров, применять их из списка и при необходимости открывать к ним доступ другим пользователям.</li><li>Кнопка ▶ в колонке «Запись» открывает небольшой плеер: перемотка, громкость и скачивание записи. Иконка в колонке «Детали звонка» открывает подробности звонка.</li><li>CSV содержит все найденные звонки, а не только текущую страницу.</li></ul><p>«Без ответа» в сводке включает все статусы, кроме ответа сотрудника. Время указано по часам АТС. Все данные берутся из базы CDR.</p>');
document.querySelectorAll('.nav [data-view]').forEach(button => button.onclick = () => setView(button.dataset.view));
document.querySelectorAll('[data-period]').forEach(button => button.onclick = () => { setAnalyticsPeriod(button.dataset.period); loadAnalytics(); });
$('analytics-dates').onsubmit = event => { event.preventDefault(); loadAnalytics(); };
['analytics-from', 'analytics-to'].forEach(id => $(id).onchange = () => {
  document.querySelectorAll('[data-period]').forEach(button => { button.classList.remove('selected'); button.setAttribute('aria-pressed', 'false'); });
  loadAnalytics();
});
let account = { user: null, csrf: '', setupRequired: false, access: {} };
let filterTemplates = [], templatePublicPending = '';
let cabinetTimer, cabinetController, cabinetData = null, cabinetUsersKey = '', departmentAdminKey = '', accessAdminKey = '', accessAdminBase = null, cabinetSeq = 0, accessSaveSeq = 0, accountSeq = 0, loginMode = 'login';
let accessDirty = false, accessSaving = false;
let booted = false;
let journalPolicyDirty = false, journalPolicySaving = false, journalEditorDirty = false, journalEditorBaseRevision = 0, journalEditorAccountId = '', journalPolicyBaseRevision = 0, journalPreviewSeq = 0;
const ACCESS_VIEWS = ['calls', 'monitoring', 'analytics', 'directory'];

function normalizeAccount(data = {}) {
  return { setupRequired: Boolean(data?.setupRequired), user: data?.user || null,
    csrf: data?.csrf || '', access: data?.access && typeof data.access === 'object' ? data.access : {} };
}
function validAccessMap(access) {
  return access !== null && typeof access === 'object' && !Array.isArray(access)
    && ACCESS_VIEWS.every(section => typeof access[section] === 'boolean');
}
function validJournalProfile(journal) {
  return journal !== undefined && (journal === null || (typeof journal === 'object' && !Array.isArray(journal)
    && typeof journal.policyMode === 'string'
    && typeof journal.mode === 'string'
    && typeof journal.label === 'string'
    && typeof journal.revision === 'string'));
}
function validUserPayload(user) {
  return user !== null && typeof user === 'object' && !Array.isArray(user)
    && typeof user.login === 'string' && user.login !== ''
    && typeof user.name === 'string' && user.name !== ''
    && typeof user.extension === 'string'
    && typeof user.admin === 'boolean'
    && (user.role === undefined || typeof user.role === 'string')
    && validJournalProfile(user.journal);
}
function validAccountPayload(data) {
  return data !== null && typeof data === 'object' && !Array.isArray(data)
    && typeof data.csrf === 'string' && data.csrf !== '' && validAccessMap(data.access)
    && (data.user === null || validUserPayload(data.user));
}
function sectionProtected(section) {
  return Boolean(account.access?.[section]);
}
function journalProfile() {
  const journal = account.user?.journal;
  return journal && journal.policyMode === 'personal' ? journal : null;
}
function journalCan(action) {
  const journal = journalProfile();
  return !journal || Boolean(journal[action]);
}
function sectionAllowed(section) {
  if (section === 'cabinet') return Boolean(account.user);
  const journal = journalProfile();
  if (journal) {
    if (section === 'calls') return Boolean(journal.canView) && journal.mode !== 'none';
    if (section === 'analytics') return Boolean(journal.canViewAnalytics);
    if (section === 'monitoring') return Boolean(journal.canViewMonitoring);
  }
  return !sectionProtected(section) || Boolean(account.user);
}
function accessibleViews() {
  return ACCESS_VIEWS.filter(sectionAllowed);
}
function fallbackView() {
  return accessibleViews()[0] || (account.user ? 'cabinet' : 'locked');
}
function currentViewAllowed(view) {
  if (view === 'locked') return accessibleViews().length === 0;
  return sectionAllowed(view);
}
async function handleUnauthorized(response, requestAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0) {
  if (response.status !== 401) return false;
  const currentAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
  if (requestAccountSeq !== currentAccountSeq) return true; // response from a previous session
  if (typeof invalidateAccessData === 'function' && typeof document !== 'undefined') invalidateAccessData();
  else if (typeof invalidateJournal === 'function') invalidateJournal();
  account.user = null;
  account.csrf = '';
  if (typeof resetCabinetView === 'function') resetCabinetView();
  // Re-read cabinet.php: an administrator may have restricted this section while the tab stayed open.
  const refreshed = await loadAccount();
  if (refreshed === 'stale') return true;
  if (refreshed !== true) {
    // The access map could not be refreshed: fail closed instead of keeping a section that answered 401.
    account.access = Object.fromEntries(ACCESS_VIEWS.map(section => [section, true]));
    renderAccount();
    if (state.view !== 'locked') setView('locked');
  } else if (!currentViewAllowed(state.view)) {
    setView(fallbackView());
  }
  toast('Раздел доступен после входа');
  return true;
}
async function refreshTemplatesForAccess() {
  if (!sectionAllowed('calls')) { filterTemplates = []; renderFilterTemplates(); return; }
  await loadFilterTemplates();
}

async function cabinetPost(action, body = {}) {
  const requestAccountSeq = accountSeq;
  const response = await fetch('cabinet.php', { method: 'POST', cache: 'no-store',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CDRViewer': '1', 'X-CSRF-Token': account.csrf },
    body: JSON.stringify({ action, ...body }) });
  const data = await response.json().catch(() => null);
  if (response.status === 401 && action !== 'login') {
    // A response from a previous session/account must not reset the current user.
    if (requestAccountSeq !== accountSeq) throw new Error('Сеанс изменён — обновите страницу');
    if (typeof invalidateAccessData === 'function' && typeof document !== 'undefined') invalidateAccessData();
    else if (typeof invalidateJournal === 'function') invalidateJournal();
    account.user = null;
    account.csrf = '';
    accountSeq += 1;
    if (typeof resetCabinetView === 'function') resetCabinetView();
    const refreshed = await loadAccount();
    if (refreshed === 'stale') throw new Error(data?.error || 'Сеанс завершён');
    if (refreshed !== true) {
      account.access = Object.fromEntries(ACCESS_VIEWS.map(section => [section, true]));
      renderAccount();
      if (state.view !== 'locked') setView('locked');
    } else if (!currentViewAllowed(state.view)) {
      setView(fallbackView());
    }
  }
  if (!response.ok) throw new Error((data && typeof data === 'object' && typeof data.error === 'string' && data.error) || 'Не удалось выполнить действие');
  if (data === null || typeof data !== 'object' || Array.isArray(data)) throw new Error('Сервер вернул некорректный ответ');
  return data;
}

function invalidateJournal() {
  journalLoaded = false;
  loadToken += 1;
  calls = []; journal = EMPTY_JOURNAL;
}

function accessOwnerKey() {
  const journal = journalProfile();
  return [account.user?.login || '', account.csrf || '', account.user?.extension || '',
    account.user?.role || '', journal?.revision || ''].join('|');
}

/** Drops all journal, card, audio and analytics data after a rights or account change. */
function invalidateAccessData() {
  if (typeof invalidateJournal === 'function') invalidateJournal();
  lastQuery = '';
  if (typeof state !== 'undefined') { state.page = 1; state.searched = false; }
  if (typeof EMPTY_ANALYTICS !== 'undefined') analytics = EMPTY_ANALYTICS;
  if (typeof analyticsToken === 'number') analyticsToken += 1;
  filterTemplates = [];
  if (typeof templatePublicPending !== 'undefined') templatePublicPending = '';
  if (typeof historyController !== 'undefined') historyController?.abort();
  if (typeof stopQueue === 'function') stopQueue();
  if (typeof stopDirectory === 'function') stopDirectory();
  if (typeof clearTimeout === 'function') {
    if (typeof queueTimer !== 'undefined') clearTimeout(queueTimer);
    if (typeof directoryTimer !== 'undefined') clearTimeout(directoryTimer);
  }
  if (typeof liveSnapshot !== 'undefined') { liveSnapshot.queues = []; liveSnapshot.extensions = []; }
  if (typeof directoryExtensions !== 'undefined') directoryExtensions = [];
  if (typeof directoryDepartments !== 'undefined') directoryDepartments = [];
  if (typeof queueUpdatedAt !== 'undefined') queueUpdatedAt = '';
  if (typeof internalUpdatedAt !== 'undefined') internalUpdatedAt = '';
  const audio = typeof player !== 'undefined' ? player : null;
  if (audio) { audio.pause(); audio.removeAttribute('src'); audio.load?.(); }
  if (typeof playingId !== 'undefined') playingId = '';
  if (typeof document !== 'undefined' && typeof $ === 'function') {
    const mini = $('mini-player'); if (mini) mini.hidden = true;
    const download = $('mini-download'); if (download) download.href = '#';
    document.querySelectorAll?.('[data-call-audio]').forEach(item => { item.pause(); item.removeAttribute('src'); item.load?.(); });
    const dialog = $('call-dialog'); if (dialog && dialog.open) dialog.close();
    const details = $('call-details'); if (details) details.innerHTML = '';
    if ($('queue-content')) $('queue-content').innerHTML = '';
    if ($('internal-content')) $('internal-content').innerHTML = '';
    if ($('directory-body')) $('directory-body').innerHTML = '';
  }
  if (typeof renderFilterTemplates === 'function') renderFilterTemplates();
  if (typeof applyJournalRightsUI === 'function') applyJournalRightsUI();
  if (typeof render === 'function') render();
}

function clearCabinetState() {
  cabinetData = null;
  cabinetUsersKey = ''; departmentAdminKey = ''; accessAdminKey = ''; accessAdminBase = null;
  accessDirty = false; accessSaving = false;
  cabinetStatsKey = ''; cabinetStatsReady = false; cabinetStatsLoading = false;
  accessSaveSeq = (typeof accessSaveSeq === 'number' ? accessSaveSeq : 0) + 1;
  if (typeof document !== 'undefined' && typeof document.querySelectorAll === 'function') {
    document.querySelectorAll('[data-access-section]').forEach(input => { input.disabled = false; });
  }
  const accessSubmit = $('access-submit'); if (accessSubmit) accessSubmit.disabled = false;
  const accessStatus = $('access-status'); if (accessStatus) accessStatus.textContent = '';
  const accessError = $('access-error'); if (accessError) { accessError.hidden = true; accessError.textContent = ''; }
  if (typeof cabinetStats !== 'undefined') {
    cabinetStats = EMPTY_CABINET_STATS;
    cabinetStatsToken = (typeof cabinetStatsToken === 'number' ? cabinetStatsToken : 0) + 1;
  }
  for (const id of ['cabinet-admin', 'access-admin', 'department-admin', 'maintenance-admin']) {
    const panel = $(id); if (panel) panel.hidden = true;
  }
  if (typeof resetMaintenance === 'function') resetMaintenance();
  const users = $('admin-users'); if (users) users.innerHTML = '';
  const departments = $('department-list'); if (departments) departments.innerHTML = '';
  const profile = $('profile-content'); if (profile) profile.innerHTML = '<p class="queue-placeholder">Загрузка…</p>';
  const queue = $('cabinet-queue'); if (queue) queue.innerHTML = '<p class="queue-placeholder">Загрузка состояния очереди…</p>';
  const stats = $('cabinet-stats'); if (stats) stats.hidden = true;
  const error = $('cabinet-error'); if (error) { error.hidden = true; error.textContent = ''; }
  const statsError = $('cabinet-stats-error'); if (statsError) { statsError.hidden = true; statsError.textContent = ''; }
  const from = $('cabinet-stats-from'); if (from) from.value = '';
  const to = $('cabinet-stats-to'); if (to) to.value = '';
  if (typeof renderCabinetStats === 'function') renderCabinetStats();
  if (typeof resetUserForm === 'function') resetUserForm();
  if (typeof resetDepartmentForm === 'function') resetDepartmentForm();
}

function resetCabinetView() {
  stopCabinet();
  cabinetController = null;
  clearCabinetState();
}

async function loadAccount() {
  const attempt = ++accountSeq;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 7000);
  try {
    const response = await fetch('cabinet.php', { signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store' });
    const data = await response.json().catch(() => null);
    if (!response.ok || !validAccountPayload(data)) throw new Error(data?.error || 'Личный кабинет недоступен');
    // A later login/logout/cabinet update already changed the account: ignore this stale response.
    if (attempt !== accountSeq) return 'stale';
    const previousLogin = account.user?.login || null;
    const previousAccess = JSON.stringify(account.access || {});
    const previousJournal = JSON.stringify(account.user?.journal || null);
    account = normalizeAccount(data);
    const changedUser = (account.user?.login || null) !== previousLogin;
    const changedJournal = previousJournal !== JSON.stringify(account.user?.journal || null);
    if (typeof invalidateAccessData === 'function' && (changedUser || changedJournal)) invalidateAccessData();
    if (typeof invalidateJournal === 'function'
      && (changedUser || previousAccess !== JSON.stringify(account.access || {}))) invalidateJournal();
    if (changedUser && typeof resetCabinetView === 'function') resetCabinetView();
    renderAccount();
    // A different user found during a re-check (e.g. a failed logout) needs a fresh cabinet poll.
    if (changedUser && state.view === 'cabinet' && account.user && typeof loadCabinet === 'function') loadCabinet();
    // The access profile is enough to open the UI; templates load in the background.
    if (typeof refreshTemplatesForAccess === 'function') refreshTemplatesForAccess().catch?.(() => {});
    return true;
  } catch {
    // Keep the current account state: a failed re-check must not look like a logout.
    return attempt === accountSeq ? false : 'stale';
  } finally {
    clearTimeout(timeout);
  }
}

function renderAccount() {
  const callOwner = `${account.user?.login || ''}|${account.csrf || ''}`;
  if (typeof directoryCallPending !== 'undefined' && directoryCallPending
    && (directoryCallPending.owner !== callOwner || directoryCallPending.own !== (account.user?.extension || ''))) {
    directoryCallPending = null;
  }
  $('nav-cabinet').hidden = !account.user;
  $('save-filter-template').hidden = !account.user || !sectionAllowed('calls');
  $('account-label').textContent = account.user ? `Выйти · ${account.user.name}` : 'Войти';
  $('account-button').title = account.user ? `Вы вошли как ${account.user.login}` : 'Вход в личный кабинет';
  document.querySelectorAll('.nav [data-view]').forEach(button => {
    button.hidden = !sectionAllowed(button.dataset.view);
  });
  if ((typeof booted === 'undefined' || booted) && !currentViewAllowed(state.view)
    && !(state.view === 'locked' && account.user)) setView(fallbackView());
  const journal = typeof journalProfile === 'function' ? journalProfile() : null;
  const note = $('calls-access-note');
  if (note) {
    if (journal && !account.user?.admin && journal.mode !== 'all' && journal.mode !== 'none') {
      note.hidden = false;
      if (journal.mode === 'own') {
        note.textContent = `Доступны только ваши звонки${account.user?.extension ? ` · внутренний номер ${account.user.extension}` : ''}`;
      } else if (journal.mode === 'masks') {
        note.textContent = `Доступный журнал: ${journal.label}`;
      } else {
        note.textContent = `Доступный журнал: ${journal.label}`;
      }
    } else { note.hidden = true; note.textContent = ''; }
  }
  if (typeof applyJournalRightsUI === 'function') applyJournalRightsUI();
  // Signing in as an administrator adds department selects to the already loaded book.
  if (state.view === 'directory' && directoryExtensions.length) refreshDirectoryView();
}

function applyJournalRightsUI() {
  const can = action => typeof journalCan === 'function' ? journalCan(action) : true;
  const canReadComments = can('canReadComments');
  const canListen = can('canListen');
  const setRow = (selector, allowed) => {
    const row = document.querySelector?.(selector);
    if (!row) return;
    row.dataset.rightHidden = allowed ? '' : '1';
    if (!allowed) row.hidden = true; else if (!row.hasAttribute?.('data-extra')) row.hidden = false;
    row.querySelectorAll?.('input,select,button').forEach(control => { control.disabled = !allowed; if (!allowed && (control.type === 'checkbox' || control.type === 'radio')) control.checked = false; });
  };
  setRow('[data-filter-row="userfield"]', canReadComments);
  setRow('#recorded-only-row', canListen);
  document.querySelectorAll?.('[data-col="recording"]').forEach(cell => { cell.hidden = !canListen; });
  document.querySelectorAll?.('[data-col="comment"]').forEach(cell => { cell.hidden = !canReadComments; });
  const exportButton = $('export');
  if (exportButton && typeof state !== 'undefined' && state.view === 'calls') {
    exportButton.disabled = !can('canExport') || !journal.total;
    exportButton.hidden = !can('canExport');
  }
}

function renderFilterTemplates(preferred = '') {
  const select = $('filter-template');
  const selected = preferred || select.value;
  const owners = [...new Set(filterTemplates.map(item => item.createdBy))];
  select.innerHTML = '<option value="">Без шаблона</option>' + owners.map(owner => `<optgroup label="${e(owner)}">${filterTemplates
    .filter(item => item.createdBy === owner).map(item => `<option value="${e(item.id)}">${e(item.name)}</option>`).join('')}</optgroup>`).join('');
  if (filterTemplates.some(item => item.id === selected)) select.value = selected;
  updateFilterTemplateActions();
}

function updateFilterTemplateActions() {
  const item = filterTemplates.find(template => template.id === $('filter-template').value);
  const status = $('filter-template-status'), toggle = $('toggle-filter-template-public'), remove = $('delete-filter-template');
  if (remove) remove.hidden = !item?.canDelete;
  if (status) {
    if (item) {
      status.hidden = false;
      status.textContent = `${item.isPublic ? 'Публичный' : 'Личный'} · ${item.createdBy || ''}`;
    } else {
      status.hidden = true; status.textContent = '';
    }
  }
  if (toggle) {
    toggle.hidden = !item?.isOwner;
    toggle.textContent = item?.isPublic ? 'Сделать личным' : 'Сделать публичным';
    toggle.disabled = Boolean(templatePublicPending && templatePublicPending === item?.id);
  }
}

async function loadFilterTemplates(preferred = '') {
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 7000);
  const ownerKey = typeof accessOwnerKey === 'function' ? accessOwnerKey() : '';
  try {
    const response = await fetch('cabinet.php?templates=1', { signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store' });
    const data = await response.json().catch(() => null);
    if (ownerKey && typeof accessOwnerKey === 'function' && ownerKey !== accessOwnerKey()) return;
    if (!response.ok || !data || !Array.isArray(data.templates)) throw new Error(data?.error || 'Не удалось загрузить шаблоны');
    filterTemplates = data.templates;
    renderFilterTemplates(preferred);
  } catch (error) {
    if (ownerKey && typeof accessOwnerKey === 'function' && ownerKey !== accessOwnerKey()) return;
    filterTemplates = []; renderFilterTemplates();
    toast(error.name === 'AbortError' ? 'Нет ответа от сервера' : error instanceof TypeError ? 'Сервер недоступен' : error.message);
  } finally {
    clearTimeout(timeout);
  }
}

function templateFiltersAllowed(filters) {
  const canRead = typeof journalCan === 'function' ? journalCan('canReadComments') : true;
  const canListen = typeof journalCan === 'function' ? journalCan('canListen') : true;
  if (!canRead && (Object.keys(filters).some(key => key === 'userfield' || key.startsWith('userfield_')) || filters.sort_field === 'comment')) return false;
  if (!canListen && filters.recorded === '1') return false;
  return true;
}

function applyFilterTemplate() {
  const template = filterTemplates.find(item => item.id === $('filter-template').value);
  if (!template) return;
  if (!templateFiltersAllowed(template.filters || {})) {
    toast('Шаблон содержит недоступные для вашего доступа фильтры');
    return;
  }
  const form = $('extra-filters');
  const selected = $('filter-template').value, pageSize = $('page-size').value;
  const sort = state.sort, ascending = state.ascending;
  const from = $('date-from').value, to = $('date-to').value, period = activeJournalPeriod();
  form.reset();
  $('date-from').value = from; $('date-to').value = to; syncJournalPeriod(period);
  $('filter-template').value = selected; $('page-size').value = pageSize;
  $('recorded-only').checked = template.filters.recorded === '1';
  state.sort = sort; state.ascending = ascending;
  form.elements.sort_field.value = sort; form.elements.sort_order.value = ascending ? 'asc' : 'desc';
  for (const [name, value] of Object.entries(template.filters)) {
    for (const control of form.elements) {
      if (control.name !== name) continue;
      if (control.type === 'checkbox' || control.type === 'radio') control.checked = control.value === value;
      else control.value = value;
    }
  }
  state.sort = form.elements.sort_field.value || 'date';
  state.ascending = form.elements.sort_order.value === 'asc';
  syncSort(); state.page = 1; updateFilterCount();
  const extraNames = FILTER_ROWS.filter(row => row.extra).flatMap(row => {
    if (row.kind === 'text') return [row.field, `${row.field}_neg`, `${row.field}_mod`];
    if (row.kind === 'range') return [`${row.field}_min`, `${row.field}_max`];
    return [row.field, `${row.field}_neg`];
  });
  if (extraNames.some(name => Object.hasOwn(template.filters, name))
    || form.querySelector('[name=sort_field]:checked')?.closest('[data-extra]')) toggleExtra(true);
  load(true);
}

$('filter-template').onchange = () => {
  updateFilterTemplateActions();
  if ($('filter-template').value) applyFilterTemplate();
  else resetFilters();
};
$('toggle-filter-template-public').onclick = async () => {
  const template = filterTemplates.find(item => item.id === $('filter-template').value);
  if (!template?.isOwner || templatePublicPending) return;
  const toggle = $('toggle-filter-template-public');
  const ownerKey = typeof accessOwnerKey === 'function' ? accessOwnerKey() : '';
  const id = template.id;
  templatePublicPending = id;
  if (toggle) toggle.disabled = true;
  try {
    await cabinetPost('setFilterTemplatePublic', { id, isPublic: !template.isPublic });
    if (ownerKey && typeof accessOwnerKey === 'function' && ownerKey !== accessOwnerKey()) return;
    if (templatePublicPending !== id) return;
    await loadFilterTemplates(id);
  } catch (failure) {
    if (ownerKey && typeof accessOwnerKey === 'function' && ownerKey !== accessOwnerKey()) return;
    if (templatePublicPending !== id) return;
    toast(failure instanceof TypeError ? 'Сервер недоступен' : failure.message);
    updateFilterTemplateActions();
  } finally {
    if (templatePublicPending === id) {
      templatePublicPending = '';
      if (toggle) toggle.disabled = false;
      updateFilterTemplateActions();
    }
  }
};
$('delete-filter-template').onclick = async () => {
  const template = filterTemplates.find(item => item.id === $('filter-template').value);
  if (!template?.canDelete || !confirm(`Удалить шаблон «${template.name}»?`)) return;
  const ownerKey = typeof accessOwnerKey === 'function' ? accessOwnerKey() : '';
  try {
    await cabinetPost('deleteFilterTemplate', { id: template.id });
    if (ownerKey && typeof accessOwnerKey === 'function' && ownerKey !== accessOwnerKey()) return;
    await loadFilterTemplates(); toast('Шаблон удалён');
  } catch (error) { toast(error instanceof TypeError ? 'Сервер недоступен' : error.message); }
};
$('save-filter-template').onclick = () => {
  $('filter-template-form').reset(); $('filter-template-error').hidden = true;
  $('filter-template-dialog').showModal(); $('filter-template-form').elements.name.focus();
};
$('close-filter-template').onclick = () => $('filter-template-dialog').close();
$('cancel-filter-template').onclick = () => $('filter-template-dialog').close();
$('filter-template-form').onsubmit = async event => {
  event.preventDefault();
  const submit = $('filter-template-submit'), error = $('filter-template-error');
  error.hidden = true; submit.disabled = true;
  const filters = Object.fromEntries([...new FormData($('extra-filters'))]
    // Page size is a view setting, not a filter, so templates keep the default.
    .filter(([name, value]) => name !== 'size' && String(value).trim() !== ''));
  try {
    const result = await cabinetPost('saveFilterTemplate', {
      name: $('filter-template-form').elements.name.value,
      filters,
    });
    $('filter-template-dialog').close();
    await loadFilterTemplates(result.template?.id);
    toast('Шаблон сохранён');
  } catch (failure) {
    error.textContent = failure instanceof TypeError ? 'Сервер недоступен' : failure.message;
    error.hidden = false;
  } finally { submit.disabled = false; }
};

function openLogin() {
  loginMode = account.setupRequired ? 'setup' : 'login';
  const setup = loginMode === 'setup';
  $('login-form').reset();
  $('login-title').textContent = setup ? 'Создание администратора' : 'Вход';
  $('login-hint').hidden = !setup;
  $('login-name').value = setup ? 'admin' : ''; $('login-name').readOnly = setup;
  $('login-password').autocomplete = setup ? 'new-password' : 'current-password';
  $('login-password').minLength = setup ? 4 : 0;
  $('login-confirm-row').hidden = !setup; $('login-confirm').required = setup;
  $('login-submit').textContent = setup ? 'Создать и войти' : 'Войти';
  $('login-error').hidden = true;
  $('login-dialog').showModal();
  (setup ? $('login-password') : $('login-name')).focus();
}

$('login-form').onsubmit = async event => {
  event.preventDefault();
  const form = new FormData($('login-form'));
  $('login-error').hidden = true;
  if (loginMode === 'setup' && form.get('password') !== form.get('confirm')) {
    $('login-error').textContent = 'Пароли не совпадают'; $('login-error').hidden = false; return;
  }
  $('login-submit').disabled = true;
  try {
    if (!account.csrf) {
      const loaded = await loadAccount();
      if (loaded !== true || !account.csrf) throw new Error('Не удалось получить данные сеанса');
    }
    const payload = loginMode === 'setup' ? await cabinetPost('setup', { password: form.get('password') })
      : await cabinetPost('login', { login: form.get('login'), password: form.get('password') });
    if (!validAccountPayload(payload) || !payload.user) throw new Error('Сервер вернул некорректный ответ');
    accountSeq += 1;
    if (typeof invalidateAccessData === 'function') invalidateAccessData();
    else if (typeof invalidateJournal === 'function') invalidateJournal();
    resetCabinetView();
    account = normalizeAccount(payload);
    renderAccount(); $('login-dialog').close(); await refreshTemplatesForAccess(); setView('cabinet');
  } catch (error) {
    $('login-error').textContent = error instanceof TypeError ? 'Сервер недоступен' : error.message;
    $('login-error').hidden = false;
  } finally { $('login-submit').disabled = false; }
};

$('account-button').onclick = async () => {
  if (!account.user) { openLogin(); return; }
  try {
    const data = await cabinetPost('logout');
    if (!validAccountPayload(data) || data.user !== null) throw new Error('Сервер не завершил сеанс');
    accountSeq += 1;
    if (typeof invalidateAccessData === 'function') invalidateAccessData();
    else if (typeof invalidateJournal === 'function') invalidateJournal();
    resetCabinetView();
    account = normalizeAccount(data);
    renderAccount(); await refreshTemplatesForAccess();
    toast('Вы вышли из личного кабинета');
  } catch (error) {
    const loaded = await loadAccount();
    if (loaded === true && !account.user) {
      resetCabinetView();
      renderAccount();
      toast('Сеанс уже завершён');
      return;
    }
    toast(error instanceof TypeError ? 'Сервер недоступен — выйти не удалось' : (error.message || 'Не удалось выйти из личного кабинета'));
  }
};
$('close-login').onclick = () => $('login-dialog').close();

function renderProfile(data) {
  const { user, member } = data;
  const head = `<div class="profile-head"><div><strong>${e(user.name)}</strong><span>Логин ${e(user.login)}${user.admin ? ' · администратор' : ''}</span></div>${user.extension ? `<span class="profile-extension">Доб. ${e(user.extension)}</span>` : ''}</div>`;
  if (!user.extension) return `${head}<p class="queue-placeholder">Внутренний номер не привязан. Его указывает администратор.</p>`;
  if (!member) return `${head}<p class="queue-placeholder">${data.queues ? `Номер ${e(user.extension)} не входит в очередь` : 'Состояние номера недоступно'}</p>`;
  const status = QUEUE_STATUS[member.status] || QUEUE_STATUS.unknown;
  const statusBadge = status ? `<span class="queue-status queue-${status.className}"><i></i>${status.label}</span>` : '';
  return `${head}<div class="profile-state">${statusBadge}${member.paused && member.status !== 'paused' ? '<span class="queue-status queue-paused"><i></i>На паузе</span>' : ''}<span class="queue-member-count"><b>${e(member.callsTaken)}</b> принято из очереди</span></div>
    <button type="button" class="button pause-toggle ${member.paused ? 'is-paused' : member.status === 'offline' || member.status === 'unknown' || member.status === 'ringing' ? '' : 'is-ready'}" id="pause-toggle" data-paused="${member.paused ? '0' : '1'}">${member.paused ? 'Снять паузу и вернуться на линию' : 'Поставить на паузу'}</button>`;
}

/** Departments of the address book: a flat list ordered depth-first so nesting reads naturally. */
function departmentTree(departments = []) {
  const children = new Map();
  (departments || []).forEach(item => {
    if (!item || !item.id) return;
    const parent = item.parent || '';
    if (!children.has(parent)) children.set(parent, []);
    children.get(parent).push(item);
  });
  const ordered = [];
  const walk = (parentId, depth) => {
    (children.get(parentId) || []).slice().sort((a, b) => a.name.localeCompare(b.name, 'ru')).forEach(item => {
      ordered.push({ ...item, depth });
      walk(item.id, depth + 1);
    });
  };
  walk('', 0);
  return ordered;
}

const departmentIndent = depth => '\u00A0\u00A0'.repeat(depth);

function renderDepartmentParentOptions() {
  const departments = Array.isArray(cabinetData?.departments) ? cabinetData.departments : [];
  const id = $('department-form').dataset.id || '';
  const parent = $('department-form').dataset.parent || '';
  const options = departmentTree(departments).filter(item => item.id !== id)
    .map(item => `<option value="${e(item.id)}"${item.id === parent ? ' selected' : ''}>${departmentIndent(item.depth)}${e(item.name)}</option>`).join('');
  $('department-parent').innerHTML = '<option value="">Корневой</option>' + options;
  $('department-parent').value = departments.some(item => item.id === parent) ? parent : '';
}

function resetDepartmentForm(department = null) {
  $('department-form').reset(); $('department-error').hidden = true;
  $('department-form').dataset.id = department?.id || '';
  $('department-form').dataset.parent = department?.parent || '';
  $('department-form-title').textContent = department ? `Изменить отдел «${department.name}»` : 'Новый отдел';
  $('department-form').elements.name.value = department?.name || '';
  $('department-cancel').hidden = !department;
  renderDepartmentParentOptions();
}

function renderDepartmentAdmin(data) {
  const panel = $('department-admin');
  panel.hidden = !data?.user?.admin;
  if (!data?.user?.admin) return;
  const departments = Array.isArray(data.departments) ? data.departments : [];
  const extensions = Array.isArray(data.extensions) ? data.extensions : [];
  const key = JSON.stringify([departments, extensions]);
  if (key === departmentAdminKey) return;
  departmentAdminKey = key;
  const tree = departmentTree(departments);
  const counts = new Map();
  extensions.forEach(item => {
    const id = String(item.departmentId ?? '').trim();
    if (id) counts.set(id, (counts.get(id) || 0) + 1);
  });
  $('department-list').innerHTML = tree.length
    ? tree.map(item => {
        const nameCell = `<td class="department-name-cell" data-depth="${item.depth}">${departmentIndent(item.depth)}${e(item.name)}</td>`;
        return `<tr>${nameCell}<td>${counts.get(item.id) || 0}</td><td class="admin-actions"><button type="button" class="text-button" data-edit-department="${e(item.id)}">Изменить</button><button type="button" class="text-button danger" data-delete-department="${e(item.id)}" data-delete-department-name="${e(item.name)}">Удалить</button></td></tr>`;
      }).join('')
    : `<tr><td colspan="3" class="directory-empty">Отделов пока нет. Добавьте первый отдел ниже</td></tr>`;
  if ($('department-parent') !== document.activeElement) renderDepartmentParentOptions();
}

function renderAdmin(data) {
  $('cabinet-admin').hidden = !data.user.admin;
  if (!data.user.admin) return;
  const key = JSON.stringify([data.users, data.extensions]);
  if (key === cabinetUsersKey) return;
  cabinetUsersKey = key;
  const names = Object.fromEntries((data.extensions || []).map(item => [item.extension, item.name]));
  const roleLabel = user => user.role === 'admin' ? 'Администратор' : (user.role === 'supervisor' ? 'Руководитель смены' : 'Оператор');
  const journalLabel = user => user.journalLabel || (user.admin ? 'Все звонки' : 'Нет доступа');
  $('admin-users').innerHTML = data.users.map(user => `<tr><td>${e(user.login)}</td><td>${e(user.name)}</td><td>${e(roleLabel(user))}</td><td>${user.extension ? `${e(user.extension)}${names[user.extension] ? ` · ${e(names[user.extension])}` : ''}` : '—'}</td><td>${e(journalLabel(user))}${user.journalError ? ' · ошибка' : ''}</td><td class="admin-actions"><button type="button" class="text-button" data-edit-user="${e(user.login)}">Изменить</button>${user.login === 'admin' ? '' : `<button type="button" class="text-button danger" data-delete-user="${e(user.login)}">Удалить</button>`}</td></tr>`).join('');
  if (!$('user-form').contains(document.activeElement)) fillExtensions($('user-extension').value);
  const journalBox = $('user-journal-access');
  if (journalBox && !$('user-form').dataset.login && !journalEditorDirty) {
    const personal = typeof cabinetData !== 'undefined' && cabinetData?.journalPolicy?.mode === 'personal';
    journalBox.hidden = !personal;
    if (personal && typeof resetJournalAccessForm === 'function') resetJournalAccessForm(null);
  }
}

function fillExtensions(selected = '') {
  const data = cabinetData, editing = $('user-form').dataset.login || '';
  const owners = Object.fromEntries((data?.users || []).filter(user => user.extension && user.login !== editing).map(user => [user.extension, user.login]));
  $('user-extension').innerHTML = '<option value="">Не привязан</option>' + (data?.extensions || []).map(item =>
    `<option value="${e(item.extension)}"${owners[item.extension] ? ' disabled' : ''}>${e(item.extension)} · ${e(item.name)}${owners[item.extension] ? ` (занят: ${e(owners[item.extension])})` : ''}</option>`).join('');
  if (selected && ![...$('user-extension').options].some(option => option.value === selected)) {
    const option = document.createElement('option');
    option.value = selected; option.textContent = selected; option.selected = true;
    $('user-extension').append(option);
  }
  $('user-extension').value = selected;
}

function resetUserForm(user = null) {
  $('user-form').reset(); $('user-error').hidden = true;
  $('user-form').dataset.login = user?.login || '';
  $('user-form-title').textContent = user ? `Изменить учётную запись ${user.login}` : 'Новая учётная запись';
  $('user-form').elements.login.readOnly = Boolean(user);
  $('user-form').elements.password.required = !user;
  $('user-password-label').textContent = user ? 'Новый пароль (необязательно)' : 'Пароль';
  $('user-cancel').hidden = !user;
  if (user) { $('user-form').elements.login.value = user.login; $('user-form').elements.name.value = user.name; }
  const role = $('user-form').elements.role;
  role.value = user?.role === 'admin' || user?.role === 'supervisor' ? user.role : 'operator';
  // The built-in admin account is always an administrator; the server enforces this too.
  role.disabled = user?.login === 'admin';
  role.title = role.disabled ? 'У администратора роль всегда администратора' : '';
  role.onchange = syncRoleHint;
  fillExtensions(user?.extension || '');
  syncRoleHint();
  if (typeof resetJournalAccessForm === 'function') resetJournalAccessForm(user);
}

var ROLE_HINTS = {
  operator: 'Оператор: разделы по выданным правам; звонки из адресной книги доступны при привязанном номере. Прослушивание и подсказки (ChanSpy) недоступны.',
  supervisor: 'Руководитель смены: как оператор, плюс прослушивание (ChanSpy) и подсказки сотруднику (whisper) в разрешённой области; полный журнал автоматически не выдаётся. Звонки из адресной книги доступны.',
  admin: 'Администратор: полный доступ к журналу, ChanSpy и подсказкам, управление учётными записями, правами журнала, отделами и обслуживанием. Звонки из адресной книги доступны.',
};

function syncRoleHint() {
  const hint = $('user-role-hint');
  const form = $('user-form');
  if (!hint || !form?.elements?.role) return;
  hint.textContent = ROLE_HINTS[form.elements.role.value] || ROLE_HINTS.operator;
}

function journalAccessEmpty(mode = 'none') {
  return { mode, departmentIds: [], includeChildren: true, masks: [],
    canListen: false, canDownload: false, canReadComments: false, canEditComments: false, canExport: false };
}

function resetJournalAccessForm(user = null) {
  const box = $('user-journal-access');
  if (!box) return;
  const personal = typeof cabinetData !== 'undefined' && cabinetData?.journalPolicy?.mode === 'personal';
  box.hidden = !personal;
  journalEditorDirty = false;
  journalEditorBaseRevision = Number(user?.journalRevision || 0);
  journalEditorAccountId = String(user?.accountId || '');
  if (!personal) return;
  const access = user?.journalAccess || journalAccessEmpty('none');
  const mode = $('user-journal-mode');
  if (mode) mode.value = access.mode || 'none';
  const children = $('user-journal-children');
  if (children) children.checked = access.includeChildren !== false;
  const masks = $('user-journal-masks');
  if (masks) masks.value = Array.isArray(access.masks) ? access.masks.join(', ') : '';
  const flags = { 'user-journal-listen': 'canListen', 'user-journal-download': 'canDownload',
    'user-journal-read-comments': 'canReadComments', 'user-journal-edit-comments': 'canEditComments',
    'user-journal-export': 'canExport' };
  for (const [id, key] of Object.entries(flags)) {
    const input = $(id); if (input) input.checked = Boolean(access[key]);
  }
  const selected = new Set(Array.isArray(access.departmentIds) ? access.departmentIds.map(String) : []);
  box.dataset.departmentIds = JSON.stringify([...selected]);
  renderJournalAccessFields();
  clearJournalPreview();
}

function renderJournalDepartmentOptions() {
  const container = $('user-journal-department-list');
  if (!container) return;
  const selected = new Set();
  try { JSON.parse($('user-journal-access')?.dataset?.departmentIds || '[]').forEach(id => selected.add(String(id))); } catch { /* ignore */ }
  const departments = Array.isArray(cabinetData?.departments) ? cabinetData.departments : [];
  const tree = typeof departmentTree === 'function' ? departmentTree(departments) : departments;
  container.innerHTML = tree.length
    ? tree.map(item => `<label><input type="checkbox" data-journal-department value="${e(item.id)}"${selected.has(String(item.id)) ? ' checked' : ''}>${departmentIndent(item.depth)}${e(item.name)}</label>`).join('')
    : '<span class="access-note">Отделов пока нет</span>';
}

function renderJournalAccessFields() {
  const box = $('user-journal-access');
  if (!box) return;
  const modeSelect = $('user-journal-mode');
  const mode = modeSelect ? modeSelect.value : 'none';
  const usesDepartments = mode === 'departments' || mode === 'combined';
  const usesMasks = mode === 'masks' || mode === 'combined';
  const departments = $('user-journal-departments');
  const childrenRow = $('user-journal-children-row');
  const masksRow = $('user-journal-masks-row');
  if (departments) { departments.hidden = !usesDepartments; if (usesDepartments) renderJournalDepartmentOptions(); }
  if (childrenRow) childrenRow.hidden = !usesDepartments;
  if (masksRow) masksRow.hidden = !usesMasks;
  const flagsWrap = $('user-journal-flags-wrap'); if (flagsWrap) flagsWrap.hidden = mode === 'none';
  const previewActions = $('user-journal-preview-actions'); if (previewActions) previewActions.hidden = mode === 'none';
  const listen = $('user-journal-listen'), download = $('user-journal-download');
  const read = $('user-journal-read-comments'), edit = $('user-journal-edit-comments');
  if (listen && download) {
    download.disabled = !listen.checked;
    if (!listen.checked) download.checked = false;
  }
  if (read && edit) {
    edit.disabled = !read.checked;
    if (!read.checked) edit.checked = false;
  }
  const preview = $('user-journal-preview');
  if (preview) preview.disabled = mode === 'none';
}

function readJournalAccessForm() {
  const box = $('user-journal-access');
  const mode = $('user-journal-mode')?.value || 'none';
  const departmentIds = box
    ? [...box.querySelectorAll('[data-journal-department]:checked')].map(input => input.value)
    : [];
  const masks = String($('user-journal-masks')?.value || '').split(/[\s,;]+/).map(item => item.trim()).filter(Boolean);
  const flag = id => Boolean($(id)?.checked);
  return { mode, departmentIds, includeChildren: Boolean($('user-journal-children')?.checked), masks,
    canListen: flag('user-journal-listen'), canDownload: flag('user-journal-download'),
    canReadComments: flag('user-journal-read-comments'), canEditComments: flag('user-journal-edit-comments'),
    canExport: flag('user-journal-export') };
}

function clearJournalPreview() {
  const result = $('user-journal-preview-result'); if (result) result.textContent = '';
  const warning = $('user-journal-warning'); if (warning) { warning.hidden = true; warning.textContent = ''; }
  journalPreviewSeq = (typeof journalPreviewSeq === 'number' ? journalPreviewSeq : 0) + 1;
}

async function previewJournalAccess() {
  const result = $('user-journal-preview-result'), warning = $('user-journal-warning');
  const sequence = (typeof journalPreviewSeq === 'number' ? journalPreviewSeq : 0) + 1;
  journalPreviewSeq = sequence;
  if (result) result.textContent = 'Проверяем…';
  if (warning) { warning.hidden = true; warning.textContent = ''; }
  try {
    const data = await cabinetPost('previewJournalAccess', {
      extension: $('user-extension')?.value || '',
      journalAccess: readJournalAccessForm(),
    });
    if (sequence !== journalPreviewSeq) return;
    const list = Array.isArray(data.extensions) ? data.extensions.slice(0, 12).map(item => item.extension).join(', ') : '';
    if (result) result.textContent = `Подходит абонентов: ${data.matchedCount || 0}${list ? ` (${list}${(data.matchedCount || 0) > 12 ? '…' : ''})` : ''}`;
    if (warning && Array.isArray(data.warnings) && data.warnings.length) {
      warning.textContent = data.warnings.join(' ');
      warning.hidden = false;
    }
  } catch (error) {
    if (sequence !== journalPreviewSeq) return;
    if (result) result.textContent = '';
    if (warning) { warning.textContent = error instanceof TypeError ? 'Сервер недоступен' : error.message; warning.hidden = false; }
  }
}

function syncAccessRow(input) {
  const on = Boolean(input.checked);
  const row = input.closest?.('.access-row');
  if (row) row.classList.toggle('is-protected', on);
  const state = document.querySelector(`[data-access-state="${input.dataset.accessSection}"]`);
  if (state) state.textContent = on ? 'Только после входа' : 'Открыт всем';
}

function renderJournalPolicy(data) {
  const form = $('journal-policy-form');
  if (!form) return;
  const policy = data?.journalPolicy;
  if (!policy) { form.hidden = true; return; }
  form.hidden = false;
  if (journalPolicyDirty || journalPolicySaving) return;
  const mode = policy.mode === 'personal' ? 'personal' : 'standard';
  journalPolicyBaseRevision = Number(policy.revision || 0);
  const standard = $('journal-policy-standard'), personal = $('journal-policy-personal');
  if (standard) standard.checked = mode === 'standard';
  if (personal) personal.checked = mode === 'personal';
  const note = $('journal-policy-note');
  if (note) note.textContent = mode === 'personal'
    ? 'Журнал, общая аналитика и мониторинг требуют входа. Управление отдельными областями — в таблице учётных записей.'
    : 'Действуют переключатели разделов ниже; персональные правила сохраняются, но не применяются.';
  const status = $('journal-policy-status'); if (status) status.textContent = '';
  const error = $('journal-policy-error'); if (error) error.hidden = true;
}

function renderAccessAdmin(data) {
  const panel = $('access-admin');
  if (!panel) return;
  panel.hidden = !data?.user?.admin;
  if (!data?.user?.admin) return;
  if (typeof renderJournalPolicy === 'function') renderJournalPolicy(data);
  // Background cabinet polls must not overwrite switches the administrator is editing or saving.
  if ((typeof accessDirty !== 'undefined' && accessDirty) || (typeof accessSaving !== 'undefined' && accessSaving)) return;
  const access = data.configuredAccess || data.access || account.access || {};
  const key = JSON.stringify(access);
  if (key === accessAdminKey) return;
  accessAdminKey = key;
  accessAdminBase = {};
  document.querySelectorAll('[data-access-section]').forEach(input => {
    const on = Boolean(access[input.dataset.accessSection]);
    input.checked = on;
    accessAdminBase[input.dataset.accessSection] = on;
    syncAccessRow(input);
  });
  const status = $('access-status');
  if (status) status.textContent = '';
  const error = $('access-error');
  if (error) error.hidden = true;
}

function renderCabinet() {
  const data = cabinetData, isAdmin = Boolean(data.user.admin);
  const grid = $('cabinet-grid');
  if (grid) grid.hidden = isAdmin;
  if (isAdmin) {
    $('profile-content').innerHTML = '';
    $('cabinet-queue').innerHTML = '';
  } else {
    $('profile-content').innerHTML = renderProfile(data);
    const cabinetQueues = liveFiltered(data.queues || [], [], '', queueStatusFilter).queues;
    if (Array.isArray(data.queues) && (cabinetQueues.length || queueStatusFilter)) renderQueues(cabinetQueues, 'cabinet-queue', data.user.extension, Boolean(queueStatusFilter));
    else if (data.user.extension && !data.queueError) $('cabinet-queue').innerHTML = '<p class="queue-placeholder">Вы не входите ни в одну очередь</p>';
    else $('cabinet-queue').innerHTML = `<p class="queue-placeholder">${e(data.queueError || 'Состояние очереди недоступно')}</p>`;
  }
  renderAdmin(data);
  renderAccessAdmin(data);
  renderDepartmentAdmin(data);
  if (typeof renderMaintenanceAdmin === 'function') renderMaintenanceAdmin(data);
  $('cabinet-stats').hidden = isAdmin;
  if (!isAdmin) renderCabinetStats();
}

async function loadCabinet() {
  clearTimeout(cabinetTimer);
  const view = state.view, error = $('cabinet-error');
  if (view !== 'cabinet' || document.hidden || cabinetController || !account.user) return;
  const controller = cabinetController = new AbortController();
  const requestId = ++cabinetSeq;
  const timeout = setTimeout(() => controller.abort(), 7000);
  let responded = false;
  try {
    const response = await fetch('cabinet.php?data=1', { signal: controller.signal, headers: { Accept: 'application/json' }, cache: 'no-store' });
    responded = true;
    if (controller.signal.aborted || requestId !== cabinetSeq) return;
    const data = await response.json().catch(() => null);
    if (controller.signal.aborted || requestId !== cabinetSeq) return;
    if (response.status === 401) {
      if (typeof invalidateAccessData === 'function') invalidateAccessData();
      else if (typeof invalidateJournal === 'function') invalidateJournal();
      account.user = null;
      account.csrf = '';
      accountSeq += 1;
      if (typeof resetCabinetView === 'function') resetCabinetView();
      const refreshed = await loadAccount();
      if (refreshed === 'stale') return;
      if (refreshed !== true) {
        account.access = Object.fromEntries(ACCESS_VIEWS.map(section => [section, true]));
        renderAccount();
        if (state.view !== 'locked') setView('locked');
      } else if (!currentViewAllowed(state.view)) {
        setView(fallbackView());
      }
      toast('Сеанс завершён, войдите снова');
      return;
    }
    if (!response.ok || !data || typeof data !== 'object' || !validUserPayload(data.user)
      || typeof data.csrf !== 'string' || data.csrf === '') {
      throw new Error(data?.error || 'Не удалось загрузить личный кабинет');
    }
    if (data.access === undefined ? data.user.admin === true : !validAccessMap(data.access)) {
      throw new Error('Сервер вернул некорректные настройки доступа');
    }
    const previousLogin = account.user?.login || null;
    const previousJournal = JSON.stringify(account.user?.journal || null);
    const changedUser = (data.user.login || null) !== previousLogin;
    const changedJournal = previousJournal !== JSON.stringify(data.user.journal || null);
    const accessChanged = data.access !== undefined && JSON.stringify(data.access) !== JSON.stringify(account.access || {});
    if (changedUser || accessChanged) {
      if (typeof invalidateJournal === 'function') invalidateJournal();
    }
    if ((changedUser || changedJournal) && typeof invalidateAccessData === 'function') invalidateAccessData();
    if (changedUser) {
      accountSeq += 1;
      if (typeof clearCabinetState === 'function') clearCabinetState();
    }
    if (data.csrf !== account.csrf) accountSeq += 1;
    cabinetData = data;
    account.user = data.user;
    account.csrf = data.csrf;
    if (data.access !== undefined) account.access = data.access;
    renderAccount();
    renderCabinet();
    if (view === 'cabinet' && !data.user.admin) {
      const statsKey = `${data.user.login || ''}|${data.user.extension || ''}`;
      if (typeof cabinetStatsKey !== 'string') cabinetStatsKey = '';
      if (statsKey !== cabinetStatsKey) {
        cabinetStatsKey = statsKey;
        cabinetStatsReady = false;
        cabinetStatsLoading = false;
        if (typeof cabinetStatsToken === 'number') cabinetStatsToken += 1;
        if (typeof cabinetStats !== 'undefined' && typeof EMPTY_CABINET_STATS !== 'undefined') cabinetStats = EMPTY_CABINET_STATS;
        if (typeof renderCabinetStats === 'function') renderCabinetStats();
        const statsError = $('cabinet-stats-error'); if (statsError) { statsError.hidden = true; statsError.textContent = ''; }
      }
      if (!$('cabinet-stats-from').value) setCabinetStatsPeriod('today');
      if (!cabinetStatsReady && !cabinetStatsLoading) loadCabinetStats();
    }
    const queueError = data.queueError;
    error.hidden = !queueError;
    error.textContent = queueError ? `${data.queueError}. Повторим подключение автоматически.` : '';
    $('cabinet-updated').textContent = data.updatedAt ? `Обновлено ${new Date(data.updatedAt).toLocaleTimeString('ru-RU')}` : 'Нет связи';
  } catch (failure) {
    if (requestId !== cabinetSeq || cabinetController !== controller || state.view !== view || document.hidden) return;
    const connectionFailure = failure.name === 'AbortError' || (failure instanceof TypeError && !responded);
    if (!connectionFailure) console.error('cdrviewer cabinet render', failure);
    error.textContent = connectionFailure
      ? 'Нет связи с сервером. Повторим подключение автоматически.'
      : 'Не удалось отобразить личный кабинет. Обновите страницу.';
    error.hidden = false; $('cabinet-updated').textContent = connectionFailure ? 'Нет связи' : 'Ошибка отображения';
  } finally {
    clearTimeout(timeout);
    // Only the newest request keeps the polling chain, so a forced refresh never doubles it.
    if (cabinetController === controller) {
      cabinetController = null;
      // Only the cabinet polls; user management changes only on explicit actions.
      if (state.view === 'cabinet' && !document.hidden && account.user) cabinetTimer = setTimeout(loadCabinet, 5000);
    }
  }
}

function stopCabinet() {
  clearTimeout(cabinetTimer);
  cabinetController?.abort();
}

function refreshCabinet() {
  stopCabinet(); cabinetController = null; loadCabinet();
  if (!account.user?.admin) loadCabinetStats();
}

document.querySelectorAll('[data-cabinet-period]').forEach(button => button.onclick = () => { setCabinetStatsPeriod(button.dataset.cabinetPeriod); loadCabinetStats(); });
$('cabinet-stats-dates').onsubmit = event => { event.preventDefault(); loadCabinetStats(); };
['cabinet-stats-from', 'cabinet-stats-to'].forEach(id => $(id).onchange = () => {
  document.querySelectorAll('[data-cabinet-period]').forEach(button => { button.classList.remove('selected'); button.setAttribute('aria-pressed', 'false'); });
  loadCabinetStats();
});

$('profile-content').onclick = async event => {
  const button = event.target.closest('#pause-toggle');
  if (!button) return;
  const paused = button.dataset.paused === '1';
  button.disabled = true;
  try {
    await cabinetPost('pause', { paused });
    toast(paused ? 'Номер поставлен на паузу' : 'Пауза снята, номер на линии');
    refreshCabinet();
  } catch (error) {
    button.disabled = false; toast(error instanceof TypeError ? 'Сервер недоступен' : error.message);
  }
};

async function startDirectoryCall(button) {
  const extension = button?.dataset?.callExtension;
  const own = account.user?.extension;
  const validExtension = value => typeof value === 'string' && /^[0-9]{2,5}$/.test(value);
  if (!validExtension(own)) { toast('К кабинету не привязан внутренний номер'); return; }
  if (!validExtension(extension) || extension === own) return;
  if (typeof directoryCallPending !== 'undefined' && directoryCallPending) return;
  if (!confirm(`Позвонить абоненту ${extension}?\n\nСначала АТС позвонит на ваш номер ${own}. Ответьте на звонок, и станция наберёт ${extension}.`)) return;
  const owner = `${account.user?.login || ''}|${account.csrf || ''}`;
  const pending = { extension, owner, own };
  directoryCallPending = pending;
  if (typeof refreshDirectoryView === 'function') refreshDirectoryView();
  try {
    const result = await cabinetPost('callExtension', { extension });
    if (directoryCallPending !== pending || account.user?.extension !== own) return;
    if (result?.accepted !== true) throw new Error('Сервер не подтвердил запуск вызова');
    toast(`АТС приняла запрос. Ответьте на вызов на номере ${own}.`);
  } catch (error) {
    if (directoryCallPending !== pending) return;
    toast(error instanceof TypeError
      ? 'Не удалось подтвердить запуск вызова. Дождитесь звонка перед повторной попыткой.'
      : (error.message || 'Не удалось запустить вызов'));
  } finally {
    if (directoryCallPending === pending) {
      directoryCallPending = null;
      if (typeof refreshDirectoryView === 'function') refreshDirectoryView();
    }
  }
}

async function startMonitor(button) {
  const mode = button.dataset.monitor, extension = button.dataset.extension;
  const action = mode === 'whisper' ? 'подсказать' : 'слушать';
  if (!account.user?.extension) { toast('К кабинету не привязан внутренний номер'); return; }
  if (!confirm(`Позвонить на ваш номер ${account.user.extension}? Ответьте на звонок, чтобы ${action} разговор сотрудника ${extension}.`)) return;
  button.disabled = true;
  try {
    await cabinetPost('monitor', { mode, extension });
    toast(`Звоним вам: ответьте, чтобы ${action}`);
  } catch (error) {
    toast(error instanceof TypeError ? 'Сервер недоступен' : error.message);
  } finally { button.disabled = false; }
}
['queue-content', 'cabinet-queue', 'internal-content'].forEach(id => $(id).addEventListener('click', event => {
  const button = event.target.closest('[data-monitor]');
  if (!button) return;
  // A grey icon explains itself instead of looking broken.
  if (button.getAttribute('aria-disabled') === 'true') { toast(button.title); return; }
  startMonitor(button);
}));

$('access-list').addEventListener('change', event => {
  const input = event.target.closest('[data-access-section]');
  if (!input) return;
  accessDirty = true;
  syncAccessRow(input);
  const status = $('access-status'); if (status) status.textContent = 'Есть изменения — нажмите «Сохранить доступ»';
  const error = $('access-error'); if (error) error.hidden = true;
});
$('access-form').onsubmit = async event => {
  event.preventDefault();
  if (accessSaving) return;
  const error = $('access-error'), status = $('access-status'), submit = $('access-submit');
  const inputs = [...document.querySelectorAll('[data-access-section]')];
  error.hidden = true; status.textContent = '';
  if (accessAdminBase === null) {
    error.textContent = 'Настройки доступа ещё загружаются — повторите через секунду';
    error.hidden = false;
    return;
  }
  const sections = {};
  // Send only switches changed by this administrator so another admin's concurrent save is not reverted.
  inputs.forEach(input => {
    const section = input.dataset.accessSection;
    if (Boolean(accessAdminBase[section]) !== input.checked) sections[section] = input.checked;
  });
  if (!Object.keys(sections).length) {
    accessDirty = false;
    status.textContent = 'Изменений нет';
    return;
  }
  accessSaving = true;
  const saveId = ++accessSaveSeq;
  if (typeof cabinetSeq === 'number') cabinetSeq += 1;
  inputs.forEach(input => { input.disabled = true; });
  if (submit) submit.disabled = true;
  try {
    const data = await cabinetPost('saveAccess', { sections });
    if (saveId !== accessSaveSeq) return;
    if (!validAccessMap(data.access)) throw new Error('Сервер вернул некорректные настройки');
    // A poll that started while this POST was in flight must not override the saved result.
    if (typeof cabinetSeq === 'number') cabinetSeq += 1;
    account.access = data.access;
    if (cabinetData) {
      cabinetData.access = account.access;
      if (data.configuredAccess && typeof data.configuredAccess === 'object') cabinetData.configuredAccess = data.configuredAccess;
    }
    accessDirty = false;
    accessSaving = false;
    accessAdminKey = '';
    accessAdminBase = Object.fromEntries(inputs.map(input => [input.dataset.accessSection, Boolean(data.access[input.dataset.accessSection])]));
    renderAccount();
    renderAccessAdmin(cabinetData || { user: account.user, access: account.access });
    status.textContent = 'Сохранено';
    toast('Доступ к разделам сохранён');
  } catch (failure) {
    if (saveId !== accessSaveSeq) return;
    error.textContent = failure instanceof TypeError ? 'Сервер недоступен' : failure.message;
    error.hidden = false;
  } finally {
    if (saveId === accessSaveSeq) {
      accessSaving = false;
      inputs.forEach(input => { input.disabled = false; });
      if (submit) submit.disabled = false;
    }
  }
};
$('locked-login').onclick = openLogin;
$('admin-users').onclick = async event => {
  const edit = event.target.closest('[data-edit-user]'), remove = event.target.closest('[data-delete-user]');
  if (edit) { resetUserForm(cabinetData.users.find(user => user.login === edit.dataset.editUser)); $('user-form').elements.name.focus(); }
  if (remove && confirm(`Удалить учётную запись ${remove.dataset.deleteUser}?`)) {
    try { await cabinetPost('deleteUser', { login: remove.dataset.deleteUser }); toast('Учётная запись удалена'); resetUserForm(); refreshCabinet(); }
    catch (error) { toast(error instanceof TypeError ? 'Сервер недоступен' : error.message); }
  }
};
$('department-list').onclick = event => {
  const edit = event.target.closest('[data-edit-department]'), remove = event.target.closest('[data-delete-department]');
  const departments = Array.isArray(cabinetData?.departments) ? cabinetData.departments : [];
  if (edit) {
    resetDepartmentForm(departments.find(item => item.id === edit.dataset.editDepartment) || null);
    $('department-form').elements.name.focus();
  }
  if (remove && confirm(`Удалить отдел «${remove.dataset.deleteDepartmentName}»? Абоненты, привязанные к нему, попадут в «Без отдела».`)) {
    (async () => {
      try { await cabinetPost('deleteDepartment', { id: remove.dataset.deleteDepartment }); toast('Отдел удалён'); resetDepartmentForm(); refreshCabinet(); }
      catch (error) { toast(error instanceof TypeError ? 'Сервер недоступен' : error.message); }
    })();
  }
};
$('department-cancel').onclick = () => resetDepartmentForm();
$('department-form').onsubmit = async event => {
  event.preventDefault();
  const form = $('department-form');
  const department = { id: form.dataset.id || '', name: form.elements.name.value, parent: form.elements.parent.value };
  const create = !form.dataset.id;
  $('department-error').hidden = true;
  try {
    await cabinetPost('saveDepartment', { department });
    toast(create ? 'Отдел создан' : 'Отдел сохранён'); resetDepartmentForm(); refreshCabinet();
  } catch (error) {
    $('department-error').textContent = error instanceof TypeError ? 'Сервер недоступен' : error.message;
    $('department-error').hidden = false;
  }
};
$('user-cancel').onclick = () => resetUserForm();
$('user-form').onsubmit = async event => {
  event.preventDefault();
  const form = $('user-form').elements, create = !$('user-form').dataset.login;
  $('user-error').hidden = true;
  const payload = { create, login: form.login.value, name: form.name.value, extension: form.extension.value, role: form.role.value, password: form.password.value };
  const journalBox = $('user-journal-access');
  if (journalBox && !journalBox.hidden) {
    payload.journalAccess = readJournalAccessForm();
    if (!create) {
      payload.expectedJournalRevision = journalEditorBaseRevision;
      if (journalEditorAccountId) payload.expectedAccountId = journalEditorAccountId;
    }
  }
  try {
    await cabinetPost('saveUser', payload);
    journalEditorDirty = false;
    toast(create ? 'Учётная запись создана' : 'Учётная запись сохранена'); resetUserForm(); refreshCabinet();
  } catch (error) {
    $('user-error').textContent = error instanceof TypeError ? 'Сервер недоступен' : error.message; $('user-error').hidden = false;
  }
};
$('user-journal-mode')?.addEventListener('change', () => { journalEditorDirty = true; clearJournalPreview(); renderJournalAccessFields(); });
$('user-journal-children')?.addEventListener('change', () => { journalEditorDirty = true; clearJournalPreview(); });
$('user-journal-masks')?.addEventListener('input', () => { journalEditorDirty = true; clearJournalPreview(); });
$('user-journal-departments')?.addEventListener('change', () => {
  journalEditorDirty = true;
  const box = $('user-journal-access');
  if (box) box.dataset.departmentIds = JSON.stringify([...box.querySelectorAll('[data-journal-department]:checked')].map(input => input.value));
  clearJournalPreview();
});
['user-journal-listen', 'user-journal-download', 'user-journal-read-comments', 'user-journal-edit-comments', 'user-journal-export'].forEach(id => {
  $(id)?.addEventListener('change', () => { journalEditorDirty = true; renderJournalAccessFields(); clearJournalPreview(); });
});
$('user-journal-preview')?.addEventListener('click', () => previewJournalAccess());
$('user-extension')?.addEventListener('change', () => { journalEditorDirty = true; clearJournalPreview(); });
$('journal-policy-form')?.addEventListener('change', () => {
  journalPolicyDirty = true;
  const status = $('journal-policy-status'); if (status) status.textContent = 'Есть изменения — нажмите «Сохранить режим»';
});
$('journal-policy-form') && ($('journal-policy-form').onsubmit = async event => {
  event.preventDefault();
  if (journalPolicySaving) return;
  const error = $('journal-policy-error'), status = $('journal-policy-status'), submit = $('journal-policy-submit');
  if (error) error.hidden = true; if (status) status.textContent = '';
  const selected = document.querySelector('input[name="journal_policy_mode"]:checked');
  const mode = selected?.value === 'personal' ? 'personal' : 'standard';
  const current = cabinetData?.journalPolicy?.mode === 'personal' ? 'personal' : 'standard';
  if (mode === current) { journalPolicyDirty = false; if (status) status.textContent = 'Изменений нет'; return; }
  const message = mode === 'personal'
    ? 'Включить персональные права? Журнал, аналитика и мониторинг станут доступны только после входа. При первой активации всем существующим сотрудникам будет назначен полный доступ к журналу; ранее настроенные ограничения сохраняются.'
    : 'Отключить персональные права? Ограничения перестанут применяться, разделы вернутся к обычным переключателям, некоторые данные могут стать доступны гостям.';
  if (!confirm(message)) return;
  journalPolicySaving = true; if (submit) submit.disabled = true;
  try {
    const data = await cabinetPost('saveJournalMode', { mode,
      expectedRevision: Number(journalPolicyBaseRevision || 0) });
    journalPolicyDirty = false;
    journalPolicyBaseRevision = Number(data.journalPolicy?.revision || 0);
    if (cabinetData) cabinetData.journalPolicy = data.journalPolicy;
    if (status) status.textContent = 'Сохранено';
    toast('Режим доступа к журналу сохранён');
    await loadAccount();
    refreshCabinet();
  } catch (failure) {
    if (error) { error.textContent = failure instanceof TypeError ? 'Сервер недоступен' : failure.message; error.hidden = false; }
  } finally { journalPolicySaving = false; if (submit) submit.disabled = false; }
});
let maintenanceState = emptyMaintenanceState();

function emptyMaintenanceState() {
  emptyMaintenanceState.counter = (emptyMaintenanceState.counter || 0) + 1;
  return {
    owner: null, csrf: '', generation: emptyMaintenanceState.counter,
    listLoaded: false, listLoading: false, listController: null, listError: '', listPending: false,
    backups: [], available: false, writable: false, keep: 10, backupDir: '',
    backupBusy: false, backupController: null, backupStatus: '', backupError: '',
    versionBusy: false, versionController: null, versionStatus: '', versionError: '', versionResult: null,
  };
}

function maintenanceOwnerKey() {
  return `${account.user?.login || ''}|${account.user?.admin ? 'admin' : 'user'}|${account.csrf || ''}`;
}

function abortMaintenanceRequests() {
  if (!maintenanceState) return;
  maintenanceState.generation += 1;
  maintenanceState.listController?.abort();
  maintenanceState.backupController?.abort();
  maintenanceState.versionController?.abort();
}

function resetMaintenance() {
  abortMaintenanceRequests();
  maintenanceState = emptyMaintenanceState();
  const panel = $('maintenance-admin'); if (panel) panel.hidden = true;
  for (const id of ['backup-status', 'backup-error', 'backup-retention', 'backup-location', 'version-status', 'version-error', 'version-summary', 'version-meta', 'version-copy-status', 'version-command', 'version-link', 'backup-list']) {
    const element = $(id);
    if (!element) continue;
    if (id === 'backup-list') { element.innerHTML = ''; element.hidden = true; }
    else if (id === 'version-link') { element.textContent = ''; element.href = ''; element.hidden = true; }
    else { element.textContent = ''; if (!['backup-status', 'version-status', 'version-copy-status', 'version-summary', 'version-meta', 'version-command'].includes(id)) element.hidden = true; }
  }
  const empty = $('backup-empty'); if (empty) empty.hidden = true;
  for (const id of ['version-result', 'version-command-wrap', 'version-link-wrap']) {
    const element = $(id); if (element) element.hidden = true;
  }
  const save = $('backup-save'); if (save) save.disabled = false;
  const download = $('backup-download'); if (download) download.disabled = false;
  const refresh = $('backup-refresh'); if (refresh) refresh.disabled = false;
  const check = $('version-check'); if (check) check.disabled = false;
  const copy = $('version-copy'); if (copy) copy.disabled = false;
}

function formatBytes(size) {
  const value = Number(size) || 0;
  if (value < 1024) return `${value} Б`;
  if (value < 1024 * 1024) return `${(value / 1024).toFixed(1)} КБ`;
  return `${(value / (1024 * 1024)).toFixed(1)} МБ`;
}

function setMaintenanceText(element, text) {
  if (element && element.textContent !== text) element.textContent = text;
}

function renderMaintenanceBackupList() {
  if (!maintenanceState) return;
  const save = $('backup-save'), download = $('backup-download'), refresh = $('backup-refresh');
  const status = $('backup-status'), error = $('backup-error'), retention = $('backup-retention');
  const location = $('backup-location');
  const list = $('backup-list'), empty = $('backup-empty');
  setMaintenanceText(status, maintenanceState.backupStatus);
  if (error) { setMaintenanceText(error, maintenanceState.backupError); error.hidden = !maintenanceState.backupError; }
  if (save) save.disabled = maintenanceState.backupBusy || !maintenanceState.available || !maintenanceState.writable;
  if (download) download.disabled = maintenanceState.backupBusy;
  if (refresh) refresh.disabled = maintenanceState.listLoading || maintenanceState.backupBusy;
  if (location) {
    const text = maintenanceState.backupDir ? `Серверные копии хранятся в: ${maintenanceState.backupDir}` : '';
    setMaintenanceText(location, text);
    location.hidden = !text;
  }
  if (retention) {
    const fallback = !maintenanceState.available || !maintenanceState.writable
      ? 'Каталог серверных резервных копий недоступен. Проверьте backup_dir и права PHP-FPM. Можно скачать новую копию на компьютер.'
      : `На сервере хранятся последние ${maintenanceState.keep} копий.`;
    const text = maintenanceState.listError || fallback;
    setMaintenanceText(retention, text);
    retention.hidden = !text;
  }
  const rowDisabled = maintenanceState.backupBusy ? ' disabled' : '';
  const rows = maintenanceState.backups.filter(item => item && /^cdrviewer-backup-\d{8}-\d{6}\.tar\.gz$/.test(item.name || '')).map(item => {
    const date = new Date(item.createdAt);
    const dateText = Number.isNaN(date.getTime()) ? item.createdAt : date.toLocaleString('ru-RU');
    return `<tr><td>${e(dateText)}</td><td>${e(item.version || '—')}</td><td>${e(formatBytes(item.size))}</td><td class="admin-actions"><button type="button" class="text-button" data-backup-download="${e(item.name)}"${rowDisabled}>Скачать</button><button type="button" class="text-button danger" data-backup-delete="${e(item.name)}"${rowDisabled}>Удалить</button></td></tr>`;
  }).join('');
  if (list) {
    const html = rows ? `<table class="admin-table"><thead><tr><th>Дата и время</th><th>Версия</th><th>Размер</th><th><span class="sr-only">Действие</span></th></tr></thead><tbody>${rows}</tbody></table>` : '';
    if (list.innerHTML !== html) list.innerHTML = html;
    list.hidden = !rows;
  }
  if (empty) empty.hidden = !(maintenanceState.listLoaded && !maintenanceState.listError && maintenanceState.available && maintenanceState.writable && !rows);
}

function renderMaintenanceVersion() {
  if (!maintenanceState) return;
  const check = $('version-check'), status = $('version-status'), error = $('version-error');
  const result = $('version-result'), summary = $('version-summary'), meta = $('version-meta');
  const wrap = $('version-command-wrap'), command = $('version-command'), copy = $('version-copy'), copyStatus = $('version-copy-status');
  const linkWrap = $('version-link-wrap'), link = $('version-link');
  const current = $('version-current');
  if (check) check.disabled = maintenanceState.versionBusy;
  setMaintenanceText(status, maintenanceState.versionStatus);
  if (error) { setMaintenanceText(error, maintenanceState.versionError); error.hidden = !maintenanceState.versionError; }
  const data = maintenanceState.versionResult;
  if (result) result.hidden = !data;
  if (!data) {
    setMaintenanceText(summary, '');
    if (meta) meta.hidden = true;
    if (linkWrap) linkWrap.hidden = true;
    if (link) { link.href = ''; link.hidden = true; setMaintenanceText(link, ''); }
    if (wrap) wrap.hidden = true;
    setMaintenanceText(command, '');
    setMaintenanceText(copyStatus, '');
    return;
  }
  if (current && data.current) setMaintenanceText(current, data.current);
  let message = '';
  if (data.status === 'update_available') message = `Доступна версия ${data.latest} (установлена ${data.current}).`;
  else if (data.status === 'current') message = `Установлена последняя версия ${data.current}.`;
  else if (data.status === 'ahead') message = `Установленная версия ${data.current} новее последней опубликованной (${data.latest || '—'}).`;
  else message = 'Стабильные релизы или теги пока не опубликованы.';
  setMaintenanceText(summary, message);
  if (meta) {
    const parts = [];
    if (data.source === 'release') parts.push('Источник: GitHub Release');
    else if (data.source === 'tag') parts.push('Источник: тег GitHub');
    if (data.publishedAt) {
      const published = new Date(data.publishedAt);
      if (!Number.isNaN(published.getTime())) {
        parts.push(`${data.dateSource === 'commit' ? 'Дата коммита' : 'Дата'}: ${published.toLocaleDateString('ru-RU')}`);
      }
    }
    if (data.checkedAt) {
      const checked = new Date(data.checkedAt);
      if (!Number.isNaN(checked.getTime())) parts.push(`Проверено: ${checked.toLocaleString('ru-RU')}`);
    }
    if (data.cached) parts.push('из кэша');
    setMaintenanceText(meta, parts.join(' · '));
    meta.hidden = !parts.length;
  }
  const safeUrl = typeof data.url === 'string'
    && /^https:\/\/github\.com\/lDemonik\/cdrviewer\/(?:releases\/tag|tree)\/[A-Za-z0-9._-]+$/.test(data.url)
    ? data.url : '';
  if (linkWrap) linkWrap.hidden = !safeUrl;
  if (link) {
    if (safeUrl) {
      link.href = safeUrl;
      setMaintenanceText(link, data.source === 'release' ? 'Страница релиза' : 'Тег на GitHub');
      link.hidden = false;
    } else {
      link.href = '';
      setMaintenanceText(link, '');
      link.hidden = true;
    }
  }
  const hasCommand = Boolean(data.updateAvailable && typeof data.command === 'string' && data.command);
  if (wrap) wrap.hidden = !hasCommand;
  setMaintenanceText(command, hasCommand ? data.command : '');
  if (copy) copy.disabled = !hasCommand || maintenanceState.versionBusy;
  if (!hasCommand) setMaintenanceText(copyStatus, '');
}

function renderMaintenanceAdmin(data) {
  const panel = $('maintenance-admin');
  if (!panel) return;
  const user = data?.user;
  if (!user?.admin) {
    if (maintenanceState.owner !== null || !panel.hidden) resetMaintenance();
    panel.hidden = true;
    return;
  }
  const owner = maintenanceOwnerKey();
  if (maintenanceState.owner !== owner) {
    abortMaintenanceRequests();
    maintenanceState = emptyMaintenanceState();
    maintenanceState.owner = owner;
    maintenanceState.csrf = account.csrf || '';
  }
  panel.hidden = false;
  renderMaintenanceBackupList();
  renderMaintenanceVersion();
  if (!maintenanceState.listLoaded && !maintenanceState.listLoading) loadMaintenanceBackups();
}

async function maintenancePost(action, body = {}, signal = null) {
  const sentAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
  const response = await fetch('cabinet.php', {
    method: 'POST', cache: 'no-store', signal,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CDRViewer': '1', 'X-CSRF-Token': account.csrf },
    body: JSON.stringify({ action, ...body }),
  });
  const data = await response.json().catch(() => null);
  if (response.status === 401 && typeof handleUnauthorized === 'function') {
    await handleUnauthorized(response, sentAccountSeq);
  }
  if (!response.ok || !data || typeof data !== 'object' || Array.isArray(data)) {
    throw new Error(data && typeof data === 'object' && typeof data.error === 'string' && data.error ? data.error : 'Не удалось выполнить действие');
  }
  return data;
}

async function maintenanceDownload(action, body, signal, isCurrent = null) {
  const sentAccountSeq = typeof accountSeq === 'number' ? accountSeq : 0;
  const response = await fetch('cabinet.php', {
    method: 'POST', cache: 'no-store', signal,
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CDRViewer': '1', 'X-CSRF-Token': account.csrf },
    body: JSON.stringify({ action, ...body }),
  });
  if (!response.ok) {
    const data = await response.json().catch(() => null);
    if (response.status === 401 && typeof handleUnauthorized === 'function') await handleUnauthorized(response, sentAccountSeq);
    throw new Error(data && typeof data === 'object' && typeof data.error === 'string' && data.error ? data.error : 'Не удалось скачать резервную копию');
  }
  const type = (response.headers.get('Content-Type') || '').toLowerCase();
  if (!(type === 'application/gzip' || type.startsWith('application/gzip;'))) throw new Error('Сервер вернул неожиданный ответ вместо архива');
  const disposition = response.headers.get('Content-Disposition') || '';
  const match = disposition.match(/filename="(cdrviewer-backup-\d{8}-\d{6}\.tar\.gz)"/);
  if (!match) throw new Error('Сервер вернул некорректное имя архива');
  const blob = await response.blob();
  if (isCurrent && !isCurrent()) return null;
  if (!blob.size) throw new Error('Сервер вернул пустой архив');
  if (isCurrent && !isCurrent()) return null;
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url; link.download = match[1];
  document.body.append(link); link.click(); link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
  return match[1];
}

async function loadMaintenanceBackups(force = false) {
  if (!maintenanceState?.owner) return;
  if (maintenanceState.listLoading) {
    if (force) maintenanceState.listPending = true;
    return;
  }
  if (!force && maintenanceState.listLoaded) return;
  const owner = maintenanceState.owner, generation = maintenanceState.generation;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 15000);
  maintenanceState.listLoading = true;
  maintenanceState.listController = controller;
  maintenanceState.listError = '';
  renderMaintenanceBackupList();
  try {
    const data = await maintenancePost('backupList', {}, controller.signal);
    if (maintenanceState.owner !== owner || maintenanceState.generation !== generation) return;
    if (typeof data.available !== 'boolean' || !Array.isArray(data.backups)) throw new Error('Сервер вернул некорректный список резервных копий');
    maintenanceState.available = data.available;
    maintenanceState.writable = Boolean(data.writable);
    maintenanceState.keep = Number(data.keep) || 10;
    maintenanceState.backupDir = typeof data.dir === 'string' ? data.dir : '';
    maintenanceState.backups = data.backups;
    maintenanceState.listError = typeof data.warning === 'string' ? data.warning : '';
    maintenanceState.listLoaded = true;
  } catch (error) {
    if (maintenanceState.owner !== owner || maintenanceState.generation !== generation) return;
    maintenanceState.listLoaded = true;
    if (error?.name === 'AbortError') {
      maintenanceState.available = false;
      maintenanceState.listError = 'Список резервных копий не получен: сервер не ответил вовремя.';
    } else {
      maintenanceState.listError = error instanceof TypeError ? 'Сервер недоступен' : (error.message || 'Не удалось загрузить список резервных копий');
      maintenanceState.available = false;
    }
  } finally {
    clearTimeout(timeout);
    if (maintenanceState?.listController === controller) {
      maintenanceState.listController = null;
      maintenanceState.listLoading = false;
      renderMaintenanceBackupList();
      if (maintenanceState.listPending) {
        maintenanceState.listPending = false;
        loadMaintenanceBackups(true);
      }
    }
  }
}

async function createServerBackup() {
  if (!maintenanceState?.owner || maintenanceState.backupBusy) return;
  const owner = maintenanceState.owner, generation = maintenanceState.generation;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 40000);
  maintenanceState.backupBusy = true;
  maintenanceState.backupController = controller;
  maintenanceState.backupStatus = 'Создаём резервную копию…';
  maintenanceState.backupError = '';
  renderMaintenanceBackupList();
  try {
    const data = await maintenancePost('backupCreate', {}, controller.signal);
    if (maintenanceState.owner !== owner || maintenanceState.generation !== generation) return;
    if (!data.backup || typeof data.backup.name !== 'string') throw new Error('Сервер вернул некорректный результат резервной копии');
    maintenanceState.backupStatus = `Резервная копия сохранена: ${data.backup.name} (${formatBytes(data.backup.size)}).`;
    if (Array.isArray(data.warnings) && data.warnings.length) toast(data.warnings.join(' '));
    await loadMaintenanceBackups(true);
  } catch (error) {
    if (maintenanceState.owner === owner && maintenanceState.generation === generation) {
      maintenanceState.backupStatus = '';
      if (error?.name === 'AbortError') {
        maintenanceState.backupError = 'Не удалось получить результат операции. Обновите список резервных копий перед повторной попыткой.';
      } else {
        maintenanceState.backupError = error instanceof TypeError ? 'Сервер недоступен' : (error.message || 'Не удалось создать резервную копию');
      }
    }
  } finally {
    clearTimeout(timeout);
    if (maintenanceState?.backupController === controller) {
      maintenanceState.backupController = null;
      maintenanceState.backupBusy = false;
      renderMaintenanceBackupList();
    }
  }
}

async function downloadBackup(name = null) {
  if (!maintenanceState?.owner || maintenanceState.backupBusy) return;
  const owner = maintenanceState.owner, generation = maintenanceState.generation;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 90000);
  maintenanceState.backupBusy = true;
  maintenanceState.backupController = controller;
  maintenanceState.backupStatus = name ? 'Скачиваем резервную копию…' : 'Готовим архив для скачивания…';
  maintenanceState.backupError = '';
  renderMaintenanceBackupList();
  try {
    const isCurrent = () => maintenanceState?.owner === owner
      && maintenanceState.generation === generation && !controller.signal.aborted;
    const downloaded = name
      ? await maintenanceDownload('backupDownloadSaved', { name }, controller.signal, isCurrent)
      : await maintenanceDownload('backupDownload', {}, controller.signal, isCurrent);
    if (!downloaded || maintenanceState.owner !== owner || maintenanceState.generation !== generation) return;
    maintenanceState.backupStatus = `Файл скачан: ${downloaded}`;
  } catch (error) {
    if (maintenanceState.owner === owner && maintenanceState.generation === generation) {
      maintenanceState.backupStatus = '';
      if (error?.name === 'AbortError') maintenanceState.backupError = 'Скачивание заняло слишком много времени.';
      else maintenanceState.backupError = error instanceof TypeError ? 'Сервер недоступен' : (error.message || 'Не удалось скачать резервную копию');
    }
  } finally {
    clearTimeout(timeout);
    if (maintenanceState?.backupController === controller) {
      maintenanceState.backupController = null;
      maintenanceState.backupBusy = false;
      renderMaintenanceBackupList();
    }
  }
}

async function deleteBackup(name) {
  if (!maintenanceState?.owner || maintenanceState.backupBusy) return;
  if (!/^cdrviewer-backup-\d{8}-\d{6}\.tar\.gz$/.test(name || '')) return;
  if (!confirm(`Удалить резервную копию ${name}? Восстановить её будет нельзя.`)) return;
  const owner = maintenanceState.owner, generation = maintenanceState.generation;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 15000);
  maintenanceState.backupBusy = true;
  maintenanceState.backupController = controller;
  maintenanceState.backupStatus = 'Удаляем резервную копию…';
  maintenanceState.backupError = '';
  renderMaintenanceBackupList();
  try {
    const data = await maintenancePost('backupDelete', { name }, controller.signal);
    if (maintenanceState.owner !== owner || maintenanceState.generation !== generation) return;
    if (!data.deleted) throw new Error('Сервер не подтвердил удаление резервной копии');
    maintenanceState.backupStatus = `Резервная копия удалена: ${data.name || name}`;
    if (Array.isArray(data.warnings) && data.warnings.length) toast(data.warnings.join(' '));
    await loadMaintenanceBackups(true);
  } catch (error) {
    if (maintenanceState.owner === owner && maintenanceState.generation === generation) {
      maintenanceState.backupStatus = '';
      if (error?.name === 'AbortError') maintenanceState.backupError = 'Удаление заняло слишком много времени.';
      else maintenanceState.backupError = error instanceof TypeError ? 'Сервер недоступен' : (error.message || 'Не удалось удалить резервную копию');
    }
  } finally {
    clearTimeout(timeout);
    if (maintenanceState?.backupController === controller) {
      maintenanceState.backupController = null;
      maintenanceState.backupBusy = false;
      renderMaintenanceBackupList();
    }
  }
}

async function checkApplicationVersion() {
  if (!maintenanceState?.owner || maintenanceState.versionBusy) return;
  const owner = maintenanceState.owner, generation = maintenanceState.generation;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 15000);
  maintenanceState.versionBusy = true;
  maintenanceState.versionController = controller;
  maintenanceState.versionStatus = 'Проверяем последнюю версию…';
  maintenanceState.versionError = '';
  maintenanceState.versionResult = null;
  renderMaintenanceVersion();
  try {
    const data = await maintenancePost('checkVersion', {}, controller.signal);
    if (maintenanceState.owner !== owner || maintenanceState.generation !== generation) return;
    if (typeof data.status !== 'string' || typeof data.current !== 'string') throw new Error('Сервер вернул некорректный результат проверки версии');
    maintenanceState.versionResult = data;
    maintenanceState.versionStatus = '';
  } catch (error) {
    if (error?.name === 'AbortError') {
      if (maintenanceState.owner === owner && maintenanceState.generation === generation) maintenanceState.versionError = 'Проверка версии заняла слишком много времени.';
    } else if (maintenanceState.owner === owner && maintenanceState.generation === generation) {
      maintenanceState.versionError = error instanceof TypeError ? 'Сервер недоступен' : (error.message || 'Не удалось проверить версию');
    }
  } finally {
    clearTimeout(timeout);
    if (maintenanceState?.versionController === controller) {
      maintenanceState.versionController = null;
      maintenanceState.versionBusy = false;
      maintenanceState.versionStatus = maintenanceState.versionError ? '' : maintenanceState.versionStatus;
      renderMaintenanceVersion();
    }
  }
}

async function copyMaintenanceCommand() {
  const command = maintenanceState?.versionResult?.command;
  const status = $('version-copy-status');
  if (typeof command !== 'string' || !command) return;
  if (status) status.textContent = '';
  try {
    if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(command);
      if (status) status.textContent = 'Скопировано';
      return;
    }
  } catch {
    // Clipboard API can be unavailable on plain HTTP; fall back to manual selection.
  }
  const pre = $('version-command');
  try {
    if (pre && typeof window !== 'undefined' && window.getSelection) {
      const range = document.createRange();
      range.selectNodeContents(pre);
      const selection = window.getSelection();
      selection.removeAllRanges(); selection.addRange(range);
    }
    const ok = typeof document.execCommand === 'function' && document.execCommand('copy');
    if (status) status.textContent = ok ? 'Скопировано' : 'Выделите команду и нажмите Ctrl+C';
  } catch {
    if (status) status.textContent = 'Выделите команду и нажмите Ctrl+C';
  }
}

$('backup-save').onclick = createServerBackup;
$('backup-download').onclick = () => downloadBackup();
$('backup-refresh').onclick = () => loadMaintenanceBackups(true);
$('backup-list').addEventListener('click', event => {
  const remove = event.target.closest('[data-backup-delete]');
  if (remove) { deleteBackup(remove.dataset.backupDelete); return; }
  const button = event.target.closest('[data-backup-download]');
  if (button) downloadBackup(button.dataset.backupDownload);
});
$('version-check').onclick = checkApplicationVersion;
$('version-copy').onclick = copyMaintenanceCommand;
setAnalyticsPeriod('today');
setPeriod('today');
let bootAttempt = 0;
function setBootState(state, message = '') {
  if (typeof document === 'undefined' || !document.body) return;
  document.body.dataset.boot = state;
  const box = $('boot-state'), text = $('boot-text'), retry = $('boot-retry');
  if (box) box.hidden = state === 'ready';
  if (text) text.textContent = message || (state === 'error'
    ? 'Не удалось загрузить настройки разделов. Проверьте связь с сервером и попробуйте снова.'
    : 'Загрузка разделов…');
  if (retry) retry.hidden = state !== 'error';
}
async function boot() {
  const attempt = ++bootAttempt;
  setBootState('pending');
  const ok = await loadAccount();
  if (attempt !== bootAttempt) return;
  if (ok !== true) { setBootState('error'); return; }
  booted = true;
  setBootState('ready');
  const savedHash = typeof location !== 'undefined' && typeof location.hash === 'string' ? location.hash.replace(/^#/, '') : '';
  const restored = ['calls', 'monitoring', 'analytics', 'directory', 'cabinet'].includes(savedHash) && currentViewAllowed(savedHash)
    ? savedHash : fallbackView();
  setView(restored);
}
$('boot-retry').onclick = () => { if (document.body.dataset.boot === 'error') boot(); };
boot();
