import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../public/assets/app.js', import.meta.url), 'utf8');
const reset = source.match(/function resetFilters\(\) \{[\s\S]*?\n\}/)[0];
const change = source.match(/\$\('filter-template'\)\.onchange = \(\) => \{[\s\S]*?\n\};/)[0];

test('selecting no template uses the full reset and reloads the journal', () => {
  const state = { sort: 'duration', ascending: true, page: 4 };
  const select = { value: '' };
  const events = [];
  const context = {
    state,
    $: id => id === 'filter-template' ? select : {
      reset: () => events.push('form reset'),
    },
    updateFilterTemplateActions: () => events.push('actions'),
    syncSort: () => events.push('sort'),
    updateFilterCount: () => events.push('count'),
    setPeriod: period => events.push(period),
    load: summary => events.push(['load', summary]),
    applyFilterTemplate: () => events.push('apply'),
  };
  runInNewContext(`${reset}\n${change}`, context);
  select.onchange();
  assert.deepEqual(state, { sort: 'date', ascending: false, page: 1 });
  assert.deepEqual(events, ['actions', 'form reset', 'actions', 'sort', 'count', 'today', ['load', false]]);

  events.length = 0;
  select.value = 'saved-template';
  select.onchange();
  assert.deepEqual(events, ['actions', 'apply']);
});
