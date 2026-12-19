import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';
import { periodDates } from '../public/assets/domain.js';

const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../public/assets/styles.css', import.meta.url), 'utf8');
const cell = source.slice(source.indexOf('function filterCell('), source.indexOf("\n$('sf-grid')"));
const periodHelpers = source.slice(source.indexOf('function activeJournalPeriod()'), source.indexOf('\nfunction serverParams'));
const dirtyHelpers = source.slice(source.indexOf('function filtersDirty()'), source.indexOf('\nfunction journalParams'));

test('journal period filter offers four compact presets', () => {
  const html = runInNewContext(`${cell}\nfilterCell({ kind: 'period' })`, {});
  assert.deepEqual([...html.matchAll(/data-journal-period="([^"]+)"/g)].map(match => match[1]),
    ['yesterday', 'today', 'week', 'month']);
  for (const label of ['Вчера', 'Сегодня', '7 дней', '30 дней']) {
    assert.ok(html.includes(`>${label}</button>`), `missing period ${label}`);
  }
  assert.doesNotMatch(html, /period-preset|<select/);
});

test('journal preset fills dates and highlights only the chosen period', () => {
  const from = {}, to = {}, summary = { hidden: false };
  const buttons = ['yesterday', 'today', 'week', 'month'].map(period => {
    const classes = new Set();
    return {
      dataset: { journalPeriod: period },
      classes,
      attrs: {},
      classList: {
        toggle: (name, active) => { if (active) classes.add(name); else classes.delete(name); },
      },
      setAttribute: (name, value) => { buttons.find(button => button.dataset.journalPeriod === period).attrs[name] = value; },
    };
  });
  const state = { searched: true };
  const dirty = { hidden: true };
  const context = {
    periodDates,
    state,
    document: {
      querySelectorAll: selector => selector === '[data-journal-period]' ? buttons : [],
      querySelector: () => buttons.find(button => button.classes.has('selected')) || null,
    },
    $: id => ({ 'date-from': from, 'date-to': to, 'search-summary': summary, 'filters-dirty': dirty }[id]),
  };
  runInNewContext(`${periodHelpers}\n${dirtyHelpers}\nsetPeriod('week');`, context);
  const week = periodDates('week');
  assert.equal(from.value, week.from);
  assert.equal(to.value, week.to);
  assert.deepEqual(buttons.map(button => button.classes.has('selected')), [false, false, true, false]);
  assert.deepEqual(buttons.map(button => button.attrs['aria-pressed']), ['false', 'false', 'true', 'false']);
  assert.equal(state.searched, false);
  assert.equal(summary.hidden, true);

  runInNewContext('syncJournalPeriod("");', context);
  assert.deepEqual(buttons.map(button => button.classes.has('selected')), [false, false, false, false]);
  assert.deepEqual(buttons.map(button => button.attrs['aria-pressed']), ['false', 'false', 'false', 'false']);
});

test('journal reset sits next to search as a secondary button', () => {
  const search = dashboard.indexOf('<button type="submit" class="button primary">Искать</button>');
  const reset = dashboard.indexOf('<button type="button" id="reset-filters" class="button">Сбросить фильтр</button>');
  const modes = dashboard.indexOf('name="mode" value="all"');
  assert.ok(search >= 0 && reset > search && reset < modes, 'reset must follow search before filter modes');
  assert.doesNotMatch(dashboard, /id="reset-filters"[^>]*class="text-button"/);
  assert.doesNotMatch(styles, /\.sf-actions #reset-filters\{margin-left:auto\}/);
  assert.match(styles, /\.sf-actions \.sf-template-controls\{margin-left:auto\}/);
});

test('journal period preset applies the search immediately', () => {
  const bindStart = source.indexOf("document.querySelectorAll('[data-journal-period]').forEach(button => button.onclick");
  const binding = source.slice(bindStart, source.indexOf('\n});', bindStart) + 4);
  const buttons = [{ dataset: { journalPeriod: 'month' } }];
  const events = [];
  const state = { page: 5 };
  runInNewContext(binding, {
    document: { querySelectorAll: () => buttons },
    setPeriod: period => events.push(['period', period]),
    state,
    load: submit => events.push(['load', submit]),
  });
  buttons[0].onclick();
  assert.deepEqual(events, [['period', 'month'], ['load', true]]);
  assert.equal(state.page, 1);
});

test('paging and export reuse the submitted search instead of the draft form', () => {
  const journalParams = source.slice(source.indexOf('function journalParams()'), source.indexOf('\nfunction reloadPage'));
  const context = {
    URLSearchParams,
    lastQuery: 'from=2026-11-01&to=2026-11-02&size=50&src=1001',
    state: { sort: 'duration', ascending: true, page: 3 },
  };
  runInNewContext(`${journalParams}\nresult = journalParams().toString();`, context);
  assert.equal(context.result, 'from=2026-11-01&to=2026-11-02&size=50&src=1001&sort=duration&order=asc&page=3');
});

test('draft filter changes are marked as unapplied', () => {
  const helpers = source.slice(source.indexOf('function filtersDirty()'), source.indexOf('\nfunction journalParams'));
  const hint = { hidden: true };
  const context = {
    $: id => ({ 'filters-dirty': hint }[id]),
    serverParams: () => ({ toString: () => 'from=2026-11-01&to=2026-11-02' }),
    lastQuery: 'from=2026-11-01&to=2026-11-02',
  };
  runInNewContext(`${helpers}\nmarkFiltersDirty(filtersDirty());`, context);
  assert.equal(hint.hidden, true, 'matching form and submitted search stay clean');
  context.lastQuery = 'from=2026-11-01&to=2026-11-02&src=1001';
  runInNewContext(`${helpers}\nmarkFiltersDirty(filtersDirty());`, context);
  assert.equal(hint.hidden, false, 'a changed form is reported as unapplied');
});
