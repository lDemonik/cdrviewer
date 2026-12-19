export const STATUS = {
  ANSWERED: { label: 'Отвечен', className: 'answered' },
  'NO ANSWER': { label: 'Нет ответа', className: 'missed' },
  BUSY: { label: 'Занято', className: 'busy' },
  FAILED: { label: 'Ошибка', className: 'failed' },
};
export const DIRECTIONS = { in: 'Входящий', out: 'Исходящий', internal: 'Внутренний' };
export const QUEUE_STATUS = {
  ready: { label: 'На линии', className: 'ready' },
  ringing: { label: 'Звонит', className: 'ringing' },
  talking: { label: 'Разговаривает', className: 'talking' },
  paused: { label: 'На паузе', className: 'paused' },
  offline: { label: 'Не в сети', className: 'offline' },
  unknown: { label: 'Неизвестно', className: 'unknown' },
};

export function queueSummary(members) {
  // A queue call rings every free member at once. Their phones report RINGING/RINGINUSE,
  // but they are still members: dropping them empties the widget while the client waits.
  return {
    total: members.length,
    ready: members.filter(member => member.status === 'ready' && !member.paused).length,
    ringing: members.filter(member => member.status === 'ringing').length,
    talking: members.filter(member => member.status === 'talking').length,
    paused: members.filter(member => member.paused).length,
    calls: members.reduce((sum, member) => sum + (Number(member.callsTaken) || 0), 0),
  };
}

export function localDate(date) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

export function duration(seconds) {
  const value = Math.max(0, Math.floor(Number(seconds) || 0));
  return `${String(Math.floor(value / 60)).padStart(2, '0')}:${String(value % 60).padStart(2, '0')}`;
}

export function talkDurationLabel(seconds) {
  const value = Math.max(0, Math.floor(Number(seconds) || 0));
  const last = value % 10, lastTwo = value % 100;
  const unit = lastTwo >= 11 && lastTwo <= 14 ? 'секунд' : last === 1 ? 'секунда' : last >= 2 && last <= 4 ? 'секунды' : 'секунд';
  return `Время разговора: ${value} ${unit}`;
}

export function periodDates(period, today = new Date()) {
  const from = new Date(today), to = new Date(today);
  if (period === 'yesterday') { from.setDate(from.getDate() - 1); to.setDate(to.getDate() - 1); }
  const days = { 'three-days': 3, week: 7, 'three-weeks': 21, month: 30 }[period];
  if (days) from.setDate(from.getDate() - days + 1);
  if (period === 'this-week' || period === 'last-week') {
    from.setDate(from.getDate() - (from.getDay() + 6) % 7);
    if (period === 'last-week') { to.setTime(from.getTime()); to.setDate(to.getDate() - 1); from.setDate(from.getDate() - 7); }
  }
  if (period === 'this-month') from.setDate(1);
  if (period === 'last-month') { from.setDate(1); to.setTime(from.getTime()); to.setDate(0); from.setMonth(from.getMonth() - 1); }
  if (period === 'three-months') { from.setDate(1); from.setMonth(from.getMonth() - 2); }
  return { from: localDate(from), to: localDate(to) };
}

export function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
}

/** One label per outcome key; the server decides the key, the browser only prints it. */
const RESULT_LABELS = {
  answered: { label: 'Отвечен', className: 'answered' },
  'answered-nobody': { label: 'Ответ без сотрудника', className: 'busy' },
  'left-before-queue': { label: 'Не дождался ответа', className: 'missed' },
  'left-in-queue': { label: 'Без ответа оператора', className: 'missed' },
  'queue-no-answer': { label: 'Никто не ответил', className: 'missed' },
  'no-answer': { label: 'Нет ответа', className: 'missed' },
  busy: { label: 'Занято', className: 'busy' },
  failed: { label: 'Ошибка', className: 'failed' },
};

/** Operator-facing outcome: who actually took the call, not just the Asterisk disposition. */
export function callResult(call) {
  if (call.result === 'answered' && call.answeredBy) return { label: `Ответил ${call.answeredBy}`, className: 'answered' };
  return RESULT_LABELS[call.result] || STATUS[call.status] || { label: call.status || '—', className: 'unknown' };
}

/** Short mark for calls that went through more than one step. */
export function chainLabel(call) {
  const parts = [];
  if (call.queue) parts.push('Очередь');
  if (call.rung > 1) parts.push(`${call.rung} сотр.`);
  if (call.transfers) parts.push(call.transfers > 1 ? `${call.transfers} перевода` : 'Перевод');
  return parts.join(' · ');
}
