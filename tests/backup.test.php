<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';

function verify_archive(string $root, string $archive, array $expected): void
{
    $tar = cdr_maintenance_find_tool(['/usr/bin/tar', '/bin/tar']);
    $listing = cdr_maintenance_run([$tar, '-tzf', $archive]);
    check($listing['exit'] === 0 && !$listing['truncated'], 'Readable tar.gz');
    $paths = explode("\n", rtrim($listing['stdout'], "\n"));
    $all = [...$expected, 'manifest.json'];
    sort($paths);
    sort($all);
    check($paths === $all, 'Exact archive membership without duplicate, unexpected or missing entries');

    $out = "$root/unpacked";
    mkdir($out, 0700);
    $extract = cdr_maintenance_run([$tar, '-xzf', $archive, '-C', $out, '--no-same-owner']);
    check($extract['exit'] === 0, 'Extract snapshot for independent verification');
    $manifest = json_decode(file_get_contents("$out/manifest.json"), true, 16, JSON_THROW_ON_ERROR);
    check($manifest['format'] === 'cdrviewer-backup' && $manifest['formatVersion'] === 1
        && $manifest['application'] === 'CDRViewer'
        && $manifest['version'] === trim(file_get_contents("$root/app/VERSION")), 'Format and application version');
    check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\+00:00|Z)$/D', $manifest['createdAt']) === 1,
        'UTC creation time');
    check(!array_diff(['database', 'recordings', 'asterisk-config', 'backups', 'runtime-files'], $manifest['excluded']),
        'Manifest explains omissions');
    $listed = array_column($manifest['files'], 'path');
    sort($listed);
    sort($expected);
    check($listed === $expected && $manifest['fileCount'] === count($expected), 'Exact manifest membership');
    $total = 0;
    foreach ($manifest['files'] as $entry) {
        $path = $entry['path'];
        $file = "$out/$path";
        $size = filesize($file);
        $hash = hash_file('sha256', $file);
        check(is_file($file) && !is_link($file) && $entry['size'] === $size
            && $entry['sha256'] === $hash && $hash === hash_file('sha256', "$root/$path"),
            "Archived bytes and SHA-256 for $path");
        $total += $size;
    }
    check($manifest['totalBytes'] === $total, 'Manifest uncompressed byte count');
    remove_fixture($out);
}

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/backup.php";
    $dir = "$root/backups";
    $indexPath = "$dir/.cdrviewer-backups.json";
    $foreign = 'cdrviewer-backup-20000101-000000.tar.gz';
    check(cdr_backup_valid_filename($foreign), 'Accept canonical filename');
    foreach ([null, false, 1, [], '', "../$foreign", "/$foreign", "sub/$foreign", "..\\$foreign",
        "$foreign\n", "$foreign\0", "$foreign.tmp", 'cdrviewer-backup-20260101-12345.tar.gz', 'other.tar.gz'] as $bad) {
        check(!cdr_backup_valid_filename($bad), 'Reject malformed filename');
        maintenance_error(fn() => cdr_backup_open_saved($bad), 422, 'backup_name');
        maintenance_error(fn() => cdr_backup_delete($bad), 422, 'backup_name');
    }
    $allowFile = "$app/resources/backup-files.txt";
    $original = file_get_contents($allowFile);
    foreach (['', '../config/config.php', '/config/config.php', 'data/./operators.json', 'vendor/*'] as $bad) {
        file_put_contents($allowFile, $bad);
        maintenance_error(fn() => cdr_backup_allowed_files(), 503, 'backup_config');
    }
    // The broken allowlist stops the build before tar. The caller-owned file
    // must already be private even if the worker has a permissive umask.
    $probe = "$dir/.preflight.tmp";
    $previous = umask(0000);
    try {
        maintenance_error(fn() => cdr_backup_build($probe, $foreign), 503, 'backup_config');
        check(umask() === 0000 && filesize($probe) === 0 && (fileperms($probe) & 0777) === 0600,
            'Pre-create a private archive before taking the snapshot and restore umask');
    } finally {
        umask($previous);
    }
    unlink($probe);
    foreach (['symlink', 'link'] as $makeLink) {
        $makeLink("$root/data/operators.json", $probe);
        maintenance_error(fn() => cdr_backup_build($probe, $foreign), 503, 'backup_temp');
        unlink($probe);
    }
    file_put_contents($allowFile, $original);
    $files = cdr_backup_allowed_files();
    $distribution = array_values(array_filter(array_map('trim', explode("\n", $original)),
        fn($line) => $line !== '' && !str_starts_with($line, '#')));
    check($files === array_values(array_unique($distribution)), 'Load the distribution allowlist');
    check(!array_diff(['VERSION', 'public/index.php', 'src/cdr.php', 'src/settings.php', 'src/auth.php',
        'src/backup.php', 'src/maintenance.php', 'src/release.php', 'resources/dashboard.html'], $files),
        'Essential application files included');
    check(!preg_grep('~(^|/)(\.git|node_modules|vendor|backups|recordings)(/|$)|\.tmp$~', $files),
        'No dependencies, runtime or repository metadata in distribution');
    foreach (['app/.git/config', 'app/vendor/autoload.php', 'app/node_modules/test.js', 'app/foreign.php',
        'app/public/index.php.tmp', 'config/private.key', 'config/monitoring.php', 'data/.operators.lock.bak',
        'data/other.json', 'data/maintenance-attempts.json', 'data/release-cache.json', 'data/calls.sql',
        'recordings/secret.wav', 'etc/asterisk/manager.conf', "backups/$foreign"] as $path) {
        if (!is_dir(dirname("$root/$path"))) mkdir(dirname("$root/$path"), 0700, true);
        file_put_contents("$root/$path", 'unrelated');
    }
    check(cdr_backup_read_index($dir) === ['formatVersion' => 1, 'backups' => []], 'Missing index starts empty');
    $empty = cdr_backup_list();
    check($empty['available'] && $empty['writable'] && $empty['keep'] === 1 && !$empty['backups'] && $empty['dir'] === realpath($dir),
        'Ignore unregistered archives');
    maintenance_error(fn() => cdr_backup_open_saved($foreign), 404, 'backup_not_found');
    maintenance_error(fn() => cdr_backup_delete($foreign), 404, 'backup_not_found');
    check(file_get_contents("$dir/$foreign") === 'unrelated' && !file_exists($indexPath), 'Do not delete an unregistered archive');
    rename($dir, "$dir.off");
    $offline = cdr_backup_list();
    check(!$offline['available'] && !$offline['writable'] && !$offline['backups'] && $offline['warning'] !== '' && $offline['dir'] === $dir,
        'Missing server storage produces a warning');
    maintenance_error(fn() => cdr_backup_create(), 503, 'backup_storage');
    maintenance_error(fn() => cdr_backup_delete($foreign), 503, 'backup_storage');
    rename("$dir.off", $dir);

    // All rejected sources must fail before invoking tar or publishing an index.
    check(sys_get_temp_dir() === "$root/tmp", 'Temporary archives isolated in the fixture');
    foreach (['config/config.php', 'data/operators.json', 'app/public/index.php'] as $path) {
        $source = "$root/$path";
        rename($source, "$source.saved");
        maintenance_error(fn() => cdr_backup_temporary(), $path === 'config/config.php' ? 500 : 503, 'backup_source');
        symlink("$source.saved", $source);
        maintenance_error(fn() => cdr_backup_create(), 500, 'backup_source');
        unlink($source);
        rename("$source.saved", $source);
    }
    link("$root/data/operators.json", "$root/data/second-link");
    maintenance_error(fn() => cdr_backup_create(), 500, 'backup_source');
    unlink("$root/data/second-link");
    check(!file_exists($indexPath) && !glob("$root/tmp/cdrviewer-backup-*") && !glob("$dir/.cdrviewer-backup-*.tmp")
        && !glob("$root/data/.cdrviewer-backup-work-*"), 'No partial archive, index or staging tree after source errors');

    $required = [...array_map(fn($path) => "app/$path", $files), 'config/config.php', 'data/operators.json'];
    $previous = umask(0022);
    try {
        $first = cdr_backup_create();
        check(umask() === 0022, 'The tar invocation restores the caller umask');
    } finally {
        umask($previous);
    }
    $saved = $first['backup'];
    $name = $saved['name'];
    $path = "$dir/$name";
    check(cdr_backup_valid_filename($name) && $saved['version'] === cdr_version() && $saved['size'] === filesize($path)
        && $first['keep'] === 1 && $first['warnings'] === [], 'Created backup metadata');
    check((fileperms($path) & 0777) === 0600 && (fileperms($indexPath) & 0777) === 0600, 'Private archive and index');
    $index = cdr_backup_read_index($dir);
    $meta = $index['backups'][$name];
    check($meta['size'] === filesize($path) && $meta['createdAt'] === $saved['createdAt']
        && $meta['sha256'] === hash_file('sha256', $path), 'Persisted metadata and archive SHA-256');
    check(cdr_backup_list()['backups'] === [$saved] && !array_diff(array_keys($saved), ['name', 'createdAt', 'size', 'version']),
        'Only public metadata');
    verify_archive($root, $path, $required);
    $opened = cdr_backup_open_saved($name);
    try {
        check(ftell($opened['handle']) === 0 && fstat($opened['handle'])['ino'] === lstat($path)['ino'],
            'Return the verified handle rewound to the beginning');
        check($opened['name'] === $name && $opened['size'] === $saved['size']
            && hash('sha256', stream_get_contents($opened['handle'])) === $meta['sha256'], 'Open verified bytes');
    } finally {
        fclose($opened['handle']);
    }
    cdr_maintenance_lock('backup', function () use ($name): void {
        maintenance_error(fn() => cdr_backup_delete($name), 409, 'maintenance_busy');
    });
    chmod($dir, 0755);
    clearstatcache();
    maintenance_error(fn() => cdr_backup_delete($name), 503, 'backup_config');
    chmod($dir, 0700);
    clearstatcache();
    check(is_file($path) && cdr_backup_read_index($dir) === $index, 'Busy or unsafe storage blocks deletion');
    link($path, "$root/tmp/extra-link");
    clearstatcache();
    maintenance_error(fn() => cdr_backup_open_saved($name), 409, 'backup_changed');
    maintenance_error(fn() => cdr_backup_delete($name), 409, 'backup_changed');
    check(lstat($path)['nlink'] === 2 && cdr_backup_read_index($dir) === $index, 'Delete preserves hardlinked backups');
    unlink("$root/tmp/extra-link");
    rename($path, "$path.saved");
    maintenance_error(fn() => cdr_backup_open_saved($name), 404, 'backup_not_found');
    maintenance_error(fn() => cdr_backup_delete($name), 404, 'backup_not_found');
    check(cdr_backup_read_index($dir) === $index, 'Missing file does not erase its registration');
    symlink("$path.saved", $path);
    maintenance_error(fn() => cdr_backup_open_saved($name), 404, 'backup_not_found');
    check(cdr_backup_list()['backups'] === [], 'Hide symlink');
    unlink($path);
    file_put_contents($path, 'changed');
    maintenance_error(fn() => cdr_backup_open_saved($name), 409, 'backup_changed');
    maintenance_error(fn() => cdr_backup_delete($name), 409, 'backup_changed');
    check(file_get_contents($path) === 'changed' && cdr_backup_read_index($dir) === $index, 'Delete preserves a resized file');
    check(cdr_backup_list()['backups'] === [], 'Hide wrong size');
    file_put_contents($path, str_repeat('x', $saved['size']));
    clearstatcache();
    maintenance_error(fn() => cdr_backup_open_saved($name), 409, 'backup_changed');
    maintenance_error(fn() => cdr_backup_delete($name), 409, 'backup_changed');
    check(file_get_contents($path) === str_repeat('x', $saved['size']) && cdr_backup_read_index($dir) === $index,
        'Delete preserves a same-size file with a different SHA-256');
    rename("$path.saved", $path);

    $extra = ['config/db-grants.sql', 'config/manager_cdrviewer.conf', 'config/asterisk-recording.conf',
        'data/access.json', 'data/departments.json', 'data/filter-templates.json'];
    foreach ($extra as $file) file_put_contents("$root/$file", str_ends_with($file, '.json') ? '{}' : 'fixture-secret');
    $temporary = cdr_backup_temporary();
    $temp = $temporary['path'];
    check(dirname($temp) === sys_get_temp_dir() && cdr_backup_valid_filename($temporary['name'])
        && $temporary['sha256'] === hash_file('sha256', $temp) && $temporary['size'] === filesize($temp)
        && (fileperms($temp) & 0777) === 0600, 'Private temporary download');
    verify_archive($root, $temp, [...$required, ...$extra]);
    // A child can exercise the real stream and its exit without terminating the suite.
    $stream = cdr_maintenance_run([PHP_BINARY, '-r', <<<'PHP'
        putenv("CDRVIEWER_CONFIG=$argv[1]/config/config.php");
        putenv("CDRVIEWER_DATA_DIR=$argv[1]/data");
        require "$argv[1]/app/src/backup.php";
        $archive = json_decode($argv[2], true);
        ob_start(static function ($chunk, $phase) use ($archive) {
            if ($phase & PHP_OUTPUT_HANDLER_START) {
                clearstatcache();
                fwrite(STDERR, file_exists($archive['path']) ? 'still present' : 'unlinked');
            }
            return $chunk;
        }, 1);
        cdr_backup_stream_temporary($archive);
        PHP,
        $root, json_encode($temporary, JSON_THROW_ON_ERROR)], ['max_output' => $temporary['size'] + 1]);
    clearstatcache();
    check($stream['exit'] === 0 && !$stream['truncated'] && hash('sha256', $stream['stdout']) === $temporary['sha256']
        && !file_exists($temp) && cdr_backup_read_index($dir) === $index, 'Stream all bytes, unlink temp, preserve index');
    if (DIRECTORY_SEPARATOR === '/') {
        check($stream['stderr'] === 'unlinked', 'POSIX unlinks the temporary path before the first byte is emitted');
    }

    // Mix a genuine older backup with registered but replaced files.
    $changed = 'cdrviewer-backup-20010101-000000.tar.gz';
    $short = 'cdrviewer-backup-20020101-000000.tar.gz';
    $linked = 'cdrviewer-backup-20030101-000000.tar.gz';
    $hardlinked = 'cdrviewer-backup-20040101-000000.tar.gz';
    $future = 'cdrviewer-backup-20990101-000000.tar.gz';
    $missing = 'cdrviewer-backup-20991231-235959.tar.gz';
    file_put_contents("$dir/$changed", str_repeat('x', $saved['size']));
    file_put_contents("$dir/$short", 'changed');
    symlink("$dir/$foreign", "$dir/$linked");
    copy($path, "$dir/$hardlinked");
    link("$dir/$hardlinked", "$root/tmp/alias");
    copy($path, "$dir/$future");
    $index['backups'][$future] = array_replace($meta, ['createdAt' => '2099-01-01T00:00:00Z']);
    $skipped = [$changed, $short, $linked, $hardlinked, $missing];
    foreach ($skipped as $entry) $index['backups'][$entry] = $meta;
    cdr_backup_write_index($dir, $index);
    check(cdr_backup_read_index($dir) === $index, 'Index round trip');
    // Both genuine archives would be eligible for deletion at keep=1 if an
    // unverified protect name were allowed to occupy the only retention slot.
    $warning = ['Новая резервная копия не прошла проверку — автоматическое удаление старых копий отменено.'];
    foreach ([$missing, $changed, $short, $linked, $hardlinked, $foreign] as $protect) {
        $candidate = $index;
        check(cdr_backup_prune($dir, 1, $candidate, $protect) === $warning, "Cancel retention for $protect");
        check($candidate === $index && cdr_backup_read_index($dir) === $index, 'Preserve both copies of the index');
        check(hash_file('sha256', $path) === $meta['sha256'] && hash_file('sha256', "$dir/$future") === $meta['sha256'],
            'No verified archive is removed or changed when the new copy cannot be verified');
    }
    $second = cdr_backup_create();
    $new = $second['backup']['name'];
    $updated = cdr_backup_read_index($dir)['backups'];
    check($new !== $name && is_file("$dir/$new") && isset($updated[$new]) && !file_exists($path) && !isset($updated[$name])
        && !file_exists("$dir/$future") && !isset($updated[$future]) && $second['keep'] === 1,
        'Protect the newly created archive despite clock skew and missing newer index entries');
    check($second['warnings'] === [] && count($updated) === 1 + count($skipped)
        && is_link("$dir/$linked") && is_file("$dir/$changed") && file_get_contents("$dir/$short") === 'changed'
        && file_get_contents("$dir/$foreign") === 'unrelated' && lstat("$dir/$hardlinked")['nlink'] === 2,
        'Retention ignores unregistered, altered and linked files without attempting deletion');
    foreach ($skipped as $entry) check($updated[$entry] === $meta, "Preserve unverified index entry $entry");
    unlink("$dir/$hardlinked");
    check(array_column(cdr_backup_list()['backups'], 'name') === [$new, $changed], 'Newest first; skip links and size mismatches');
    $another = 'cdrviewer-backup-20050101-000000.tar.gz';
    copy("$dir/$new", "$dir/$another");
    $before = ['formatVersion' => 1, 'backups' => $updated + [$another => $updated[$new]]];
    cdr_backup_write_index($dir, $before);
    $after = $before;
    check(cdr_backup_prune($dir, 2, $after) === [] && $after === $before && is_file("$dir/$another")
        && cdr_backup_read_index($dir) === $before, 'Unverified entries never consume a retention slot');
    check(!glob("$dir/.cdrviewer-backup-*.tmp") && !glob("$dir/.cdrviewer-index-*")
        && !glob("$root/data/.cdrviewer-backup-work-*"), 'No temporary files left after publication');

    $deleted = cdr_backup_delete($another);
    check($deleted === ['deleted' => true, 'name' => $another, 'warnings' => []] && !file_exists("$dir/$another"),
        'Delete a verified archive');
    check(cdr_backup_read_index($dir)['backups'] === $updated && (fileperms($indexPath) & 0777) === 0600
        && hash_file('sha256', "$dir/$new") === $updated[$new]['sha256'] && file_get_contents("$dir/$foreign") === 'unrelated',
        'Only the requested registration and file are removed, and the index stays private');
    maintenance_error(fn() => cdr_backup_delete($another), 404, 'backup_not_found');

    // Simulate an atomic index replacement failure in a child, even when running as root.
    copy("$dir/$new", "$dir/$another");
    cdr_backup_write_index($dir, $before);
    $failedWrite = cdr_maintenance_run([PHP_BINARY, '-d', 'disable_functions=rename', '-r', <<<'PHP'
        function rename($from, $to) { return false; }
        putenv("CDRVIEWER_CONFIG=$argv[1]/config/config.php");
        putenv("CDRVIEWER_DATA_DIR=$argv[1]/data");
        require "$argv[1]/app/src/backup.php";
        echo json_encode(cdr_backup_delete($argv[2]), JSON_THROW_ON_ERROR);
        PHP,
        $root, $another]);
    clearstatcache();
    check($failedWrite['exit'] === 0 && $failedWrite['stderr'] === '', 'Simulate index write failure: ' . $failedWrite['stderr']);
    $partial = json_decode($failedWrite['stdout'], true, 16, JSON_THROW_ON_ERROR);
    check($partial['deleted'] === true && $partial['name'] === $another && count($partial['warnings']) === 1
        && str_contains($partial['warnings'][0], 'индекс') && !str_contains($partial['warnings'][0], $root)
        && !file_exists("$dir/$another") && cdr_backup_read_index($dir) === $before && !glob("$dir/.cdrviewer-index-*"),
        'Report index failure after unlink, preserving the old index without temporary files');

    $badHash = array_replace($meta, ['sha256' => 'fixture-secret']);
    foreach (['{broken', '{"formatVersion":2,"backups":[]}', json_encode(['formatVersion' => 1, 'backups' => [$new => $badHash]]),
        json_encode(['formatVersion' => 1, 'backups' => ["../$new" => $meta]])] as $broken) {
        file_put_contents($indexPath, $broken);
        maintenance_error(fn() => cdr_backup_read_index($dir), 503, 'backup_index');
        maintenance_error(fn() => cdr_backup_create(), 503, 'backup_index');
        maintenance_error(fn() => cdr_backup_open_saved($new), 503, 'backup_index');
        maintenance_error(fn() => cdr_backup_delete($new), 503, 'backup_index');
        $list = cdr_backup_list();
        check($list['available'] && !$list['writable'] && !$list['backups'] && !empty($list['warning']) && $list['dir'] === $dir
            && !str_contains($list['warning'], 'fixture-secret') && file_get_contents($indexPath) === $broken
            && is_file("$dir/$new"), 'Damaged index stops automatic management');
    }
    unlink($indexPath);
    symlink("$root/data/operators.json", $indexPath);
    maintenance_error(fn() => cdr_backup_read_index($dir), 503, 'backup_index');
    maintenance_error(fn() => cdr_backup_delete($new), 503, 'backup_index');
    unlink($indexPath);
    cdr_backup_write_index($dir, $before);

    // Both replacements are conflicts; check their effects before comparing the error codes.
    mkdir("$dir/$another");
    $errors = [];
    foreach (['symlink' => $linked, 'directory' => $another] as $kind => $entry) {
        try {
            cdr_backup_delete($entry);
            throw new RuntimeException("Unexpected deletion of $kind");
        } catch (CdrMaintenanceException $error) {
            $errors[$kind] = [$error->status(), $error->errorCode()];
        }
        check(is_link("$dir/$linked") && readlink("$dir/$linked") === "$dir/$foreign"
            && file_get_contents("$dir/$foreign") === 'unrelated' && is_dir("$dir/$another")
            && cdr_backup_read_index($dir) === $before, "Reject $kind without changing the path, target or index");
    }
    check($errors === ['symlink' => [409, 'backup_changed'], 'directory' => [409, 'backup_changed']],
        check_count() . ' checks passed; expected 409/backup_changed for replaced files, got ' . json_encode($errors));
}, true);
