import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

// Inspect the deployment scripts without running privileged installation steps.
const read = file => readFileSync(new URL(`../${file}`, import.meta.url), 'utf8');
const install = read('install.sh');
const update = read('deploy/update.sh');

test('installer preserves existing backup settings unless --backup-dir overrides the directory', () => {
  assert.match(install, /^BACKUP_DIR=\/var\/backups\/cdrviewer$/m);
  assert.match(install, /^BACKUP_KEEP=10$/m);
  assert.match(install, /--backup-dir=\*\)\s+BACKUP_DIR=\$\{arg#\*=\};\s*BACKUP_DIR_SET=1/);
  assert.match(install, /\$BACKUP_DIR_SET == 0 && -n \$\{EX_BACKUP_DIR:-\}.*&& BACKUP_DIR=\$EX_BACKUP_DIR/);
  assert.match(install, /EX_BACKUP_DIR=\$\(normalize_path "\$EX_BACKUP_DIR"\)/);
  assert.match(install, /\$EX_BACKUP_KEEP -ge 1 && \$EX_BACKUP_KEEP -le 100.*\n\s*BACKUP_KEEP=\$EX_BACKUP_KEEP/);
  assert.match(install, /'backup_keep'\s*=>\s*\$BACKUP_KEEP,/);
  assert.match(install, /'backup_dir'\s*=>\s*'\$e_backup_dir',/);
  assert.match(install, /install -d -m 770 -o root -g "\$WEB_GROUP" "\$BACKUP_DIR"/);
  for (const root of ['/etc/asterisk', '$RECORDINGS_NORM']) {
    assert.ok(install.includes(`paths_overlap "$BACKUP_DIR" "${root}"`));
  }
});

test('installer checks physical backup overlap even through a symlinked application parent', () => {
  const helper = install.match(/^path_real\(\) \{[\s\S]*?^\}/m)?.[0];
  assert.ok(helper?.includes('realpath -m -- "$1"'));
  const guard = install.match(/^if paths_overlap "\$BACKUP_DIR"[\s\S]*?; then\s+die [^\n]+/m);
  assert.ok(guard, 'Overlaps must stop installation');
  const before = install.slice(0, guard.index);
  assert.ok(before.includes('BACKUP_DIR_REAL=$(path_real "$BACKUP_DIR")'));
  for (const [name, path] of Object.entries({
    APP_DIR: '$APP_DIR', DATA_DIR: '$DATA_DIR', CONFIG_DIR: '$CONFIG_DIR',
    RECORDINGS: '$RECORDINGS_NORM', ASTERISK: '/etc/asterisk',
  })) {
    assert.ok(before.includes(`${name}_REAL=$(path_real "${path}")`), `Resolve ${name} before the guard`);
    assert.ok(guard[0].includes(`paths_overlap "$BACKUP_DIR_REAL" "$${name}_REAL"`), `Compare physical ${name}`);
    assert.ok(guard[0].includes(`paths_overlap "$BACKUP_DIR" "${path}"`), `Compare configured ${name}`);
  }
});

for (const [file, source] of [['install.sh', install], ['deploy/update.sh', update]]) {
  test(`${file} checks both directions of overlap and prunes data and backups before permission changes`, () => {
    const guard = source.match(/^paths_overlap\(\) \{[\s\S]*?^\}/m)?.[0];
    assert.ok(guard?.includes('$a == "$b"') && guard.includes('$a == "$b/"*') && guard.includes('$b == "$a/"*'));
    for (const root of ['APP_DIR', 'DATA_DIR', 'CONFIG_DIR']) {
      assert.ok(source.includes(`paths_overlap "$BACKUP_DIR" "$${root}"`), root);
    }
    assert.match(source, /has_symlink_component\(\) \{[\s\S]*?\[\[ -L \$current \]\]/);
    assert.match(source, /if has_symlink_component "\$BACKUP_DIR"; then/);
    const walks = source.split('\n').filter(line => /^\s*find "\$APP_DIR".*-exec (?:chmod|chown)/.test(line));
    assert.ok(walks.some(line => line.includes('-type d -exec chmod ')));
    assert.ok(walks.some(line => line.includes('-type f -exec chmod ')));
    assert.ok(walks.some(line => line.includes('-exec chown ')));
    for (const line of walks) {
      assert.match(line, /-prune -o .*?-exec/);
      const prune = line.split('-prune')[0];
      for (const path of ['$APP_DIR/data', '$DATA_DIR', '$BACKUP_DIR']) assert.ok(prune.includes(`-path "${path}"`), line);
      if (source === update) assert.ok(prune.includes('-path "$DATA_DIR_ORIG"'), line);
      if (line.includes('-exec chown ')) assert.match(line, /-exec chown -h root:root \{\} \+/);
    }
  });
}

test('updater saves the configured data directory before resolving a symlink target', () => {
  const configured = update.indexOf('DATA_DIR=${DATA_DIR:-$APP_DIR/data}');
  const original = update.search(/^DATA_DIR_ORIG=(?:"\$DATA_DIR"|\$DATA_DIR)$/m);
  const resolved = update.indexOf('DATA_DIR=$(realpath -m -- "$DATA_DIR"');
  assert.ok(configured >= 0 && configured < original && original < resolved);
  assert.equal(update.match(/^DATA_DIR_ORIG=/gm)?.length, 1, 'Keep the original path throughout the permission walks');
});

test('updater rejects a web backup manifest before probing nested application roots', () => {
  const rejection = update.match(/if \[\[ -f "\$STAGE\/manifest\.json" \]\].*"format".*"cdrviewer-backup".*\n[^\n]*\n\s*exit 2/);
  assert.ok(rejection && rejection.index < update.indexOf('roots=("$SRC"'));
  for (const name of ['APP_DIR', 'DATA_DIR', 'CONFIG_DIR', 'BACKUP_DIR']) {
    assert.ok(update.includes(`${name}=$(realpath -m -- "$${name}"`), name);
  }
});

test('updater checks configured backup path components before realpath resolves links', () => {
  const check = update.indexOf('if has_symlink_component "$BACKUP_DIR"');
  const canonicalize = update.indexOf('BACKUP_DIR=$(realpath -m -- "$BACKUP_DIR"');
  assert.ok(check >= 0 && check < canonicalize, 'realpath -m erases symlink components in the configured path');
});

test('release transport and deployment diagnostics require HTTPS support or a usable curl process', () => {
  const release = read('src/release.php');
  const diagnostics = read('deploy/check.php');
  for (const source of [release, diagnostics]) {
    assert.match(source, /filter_var\(ini_get\('allow_url_fopen'\), FILTER_VALIDATE_BOOLEAN\)\s*&& in_array\('https', stream_get_wrappers\(\), true\)/);
  }
  assert.match(diagnostics, /\$curlFallback = function_exists\('proc_open'\)\s*&& cdr_maintenance_find_tool\(\[.*curl.*\]\) !== null/);
  assert.match(diagnostics, /\$phpHttps \|\| \$curlFallback \?/);
  assert.match(release, /'--proto', '=https', '--proto-redir', '=https'/);
  assert.match(release, /\$run\['timedOut'\] \|\| \$run\['exit'\] === 28\) \{\s*throw new CdrMaintenanceException\([^\n]*504, 'release_timeout'/);
});
