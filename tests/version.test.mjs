import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const version = readFileSync(new URL('../VERSION', import.meta.url), 'utf8').trim();
const pkg = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8'));
const dashboard = readFileSync(new URL('../resources/dashboard.html', import.meta.url), 'utf8');
const index = readFileSync(new URL('../public/index.php', import.meta.url), 'utf8');

test('application version is stored in VERSION and kept in sync', () => {
  assert.match(version, /^0\.4\.\d+$/);
  assert.equal(pkg.version, version, 'package.json version matches VERSION');
});

test('the dashboard shows the injected version instead of a hard-coded one', () => {
  assert.match(dashboard, /<meta name="app-version" content="\{\{APP_VERSION\}\}">/);
  assert.match(dashboard, />Версия <span id="app-version">\{\{APP_VERSION\}\}<\/span>/);
  assert.doesNotMatch(dashboard, />Версия 0\.4\b/);
  assert.match(index, /require_once dirname\(__DIR__\) \. '\/src\/version\.php'/);
  assert.match(index, /str_replace\('\{\{APP_VERSION\}\}', \$version, \$html\)/);
});
