<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';

function throttle_history(array $events): string
{
    return json_encode(['events' => $events], JSON_THROW_ON_ERROR);
}

function throttle_rejected(string $action, string $login, int $now, int $status, string $code, ?int $retry = null): void
{
    $file = cdr_data_dir() . '/maintenance-attempts.json';
    clearstatcache(true, $file);
    $inode = fileinode($file);
    $before = file_get_contents($file);
    maintenance_error(fn() => cdr_maintenance_throttle($action, $login, $now), $status, $code, $retry);
    clearstatcache(true, $file);
    check(fileinode($file) === $inode && file_get_contents($file) === $before,
        "Rejected $action must not replace or change the history");
}

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/maintenance.php";
    check(CDR_BACKUP_DEFAULT_DIR === '/var/backups/cdrviewer' && cdr_backup_dir([]) === CDR_BACKUP_DEFAULT_DIR,
        'Default server backup directory');
    check(CDR_BACKUP_DEFAULT_KEEP === 10 && cdr_backup_keep([]) === 10, 'Default retention');
    check(cdr_backup_dir() === "$root/backups" && cdr_backup_keep() === 1, 'Isolated settings loaded');
    check(cdr_backup_normalize_dir('/srv/cdr-1.test_+@///') === '/srv/cdr-1.test_+@', 'Strip trailing slashes');
    foreach (['', '/', 'relative', '../test', '/srv/../data', '/srv/./a', '/srv/..', '/srv\\test',
        "/srv/\n", "/srv/\0", "/srv/\x7f", '/srv/$var', [], true, 42] as $path) {
        invalid_argument(fn() => cdr_backup_dir(['backup_dir' => $path]), 'Invalid backup_dir accepted');
    }
    foreach ([1, 10, 100] as $keep) {
        check(cdr_backup_keep(['backup_keep' => $keep]) === $keep, "Retention $keep");
    }
    foreach ([0, 101, -1, 2.5, '5', null, [], true] as $keep) {
        invalid_argument(fn() => cdr_backup_keep(['backup_keep' => $keep]), 'Invalid backup_keep accepted');
    }

    check(cdr_maintenance_is_within('/srv/app/', '/srv/app')
        && cdr_maintenance_is_within('/srv/app/public', '/srv/app/')
        && !cdr_maintenance_is_within('/srv/app-old', '/srv/app'), 'Directory boundaries');
    check(cdr_maintenance_validate_backup_dir("$root/backups/") === "$root/backups", 'Writable directory');
    foreach ([0701, 0702, 0704, 0755, 0777] as $mode) {
        chmod("$root/backups", $mode);
        clearstatcache();
        maintenance_error(fn() => cdr_maintenance_validate_backup_dir("$root/backups"), 503, 'backup_config');
    }
    chmod("$root/backups", 0770);
    clearstatcache();
    check(cdr_maintenance_validate_backup_dir("$root/backups") === "$root/backups", 'Group access without world access');
    check(cdr_maintenance_validate_backup_dir("$root/new", false) === "$root/new", 'Preflight a new directory');
    maintenance_error(fn() => cdr_maintenance_validate_backup_dir("$root/new"), 503, 'backup_storage');
    symlink("$root/backups", "$root/link");
    check(cdr_maintenance_has_symlink("$root/link/new") && !cdr_maintenance_has_symlink("$root/backups/new"),
        'Check symlinks in existing parents');
    foreach (['relative', "$root/link", "$root/link/new", "$root/config/config.php", $root, $app,
        "$app/public", "$app/src", "$root/config", "$root/data", "$root/recordings"] as $path) {
        maintenance_error(fn() => cdr_maintenance_validate_backup_dir($path), 503, 'backup_config');
    }
    foreach (['config', 'recordings', 'data'] as $name) {
        mkdir("$root/$name/sub");
        maintenance_error(fn() => cdr_maintenance_validate_backup_dir("$root/$name/sub"), 503, 'backup_config');
    }
    $tree = "$root/data/.cdrviewer-backup-work-test";
    mkdir("$tree/child", 0700, true);
    file_put_contents("$tree/child/file", 'test');
    symlink("$root/config", "$tree/link");
    cdr_maintenance_cleanup_tree("$root/config");
    cdr_maintenance_cleanup_tree($tree);
    check(!file_exists($tree) && is_file("$root/config/config.php"), 'Remove only work trees without following links');

    invalid_argument(fn() => cdr_maintenance_lock('../backup', fn() => true), 'Reject illegal lock names');
    $lock = fopen("$root/data/.backup.lock", 'c');
    check(flock($lock, LOCK_EX), 'Acquire independent exclusive lock');
    try {
        maintenance_error(fn() => cdr_maintenance_lock('backup', fn() => throw new LogicException('entered')), 409, 'maintenance_busy');
        check(cdr_maintenance_lock('other', fn() => 23) === 23, 'Other operations are independent');
    } finally {
        fclose($lock);
    }
    invalid_argument(fn() => cdr_maintenance_lock('backup', fn() => throw new InvalidArgumentException('work')),
        'Work errors propagate');
    check(cdr_maintenance_lock('backup', fn() => true), 'Exception releases lock');

    check(cdr_maintenance_find_tool(['php', null, "$root/new", PHP_BINARY]) === PHP_BINARY,
        'Find only absolute executable paths');
    check(cdr_maintenance_find_tool(["$root/config/config.php", $root, 'sh']) === null, 'Reject non-executables');
    maintenance_error(fn() => cdr_maintenance_run([]), 503, 'proc_open');
    maintenance_error(fn() => cdr_maintenance_run([PHP_BINARY, "bad\0arg"]), 500, 'process_args');
    $literal = 'one two; $HOME * $(echo shell)';
    $run = cdr_maintenance_run([PHP_BINARY, '-r', 'echo getcwd(), $argv[1]; fwrite(STDERR,"stderr"); exit(7);', $literal],
        ['cwd' => "$root/data"]);
    check($run['exit'] === 7 && $run['stdout'] === "$root/data$literal" && $run['stderr'] === 'stderr'
        && !$run['timedOut'] && !$run['truncated'], 'No shell expansion; preserve exit status and streams');
    $run = cdr_maintenance_run([PHP_BINARY, '-r', 'sleep(10);'], ['timeout' => 1]);
    check($run['timedOut'] && $run['exit'] !== 0, 'Terminate a hung child');
    $run = cdr_maintenance_run([PHP_BINARY, '-r', 'echo str_repeat("x", 65536); fwrite(STDERR,str_repeat("y", 16384));'],
        ['max_output' => 1024]);
    check($run['truncated'] && $run['stdout'] === str_repeat('x', 1024) && strlen($run['stderr']) === 8192,
        'Limit multi-chunk stdout and stderr');

    invalid_argument(fn() => cdr_maintenance_throttle('unknown', 'alice'), 'Reject unknown actions');
    foreach (['backup_download' => 20, 'backup_delete' => 20, 'backup_list' => 30, 'version_check' => 10] as $action => $max) {
        for ($i = 0; $i < $max; $i++) cdr_maintenance_throttle($action, 'alice', 1000);
        maintenance_error(fn() => cdr_maintenance_throttle($action, 'alice', 1010), 429, 'rate_limited', 50);
        cdr_maintenance_throttle($action, 'bob', 1010);
        cdr_maintenance_throttle($action, 'alice', 1060);
    }
    // Keep the window checks independent: a failure of the global limit
    // should not prevent exercising the longer per-user window.
    $cases = [
        '30-second global window' => static function (): void {
            cdr_maintenance_throttle('backup_create', 'alice', 2000);
            maintenance_error(fn() => cdr_maintenance_throttle('backup_create', 'bob', 2029), 429, 'rate_limited', 1);
            cdr_maintenance_throttle('backup_create', 'bob', 2030);
            maintenance_error(fn() => cdr_maintenance_throttle('backup_create', 'alice', 2031), 429, 'rate_limited', 29);
        },
        '600-second user window survives a list refresh' => static function () use ($root): void {
            $events = [];
            foreach ([2000, 2030, 2060, 2090, 2120] as $time) {
                $events[] = ['action' => 'backup_create', 'login' => 'alice', 'time' => $time];
            }
            file_put_contents("$root/data/maintenance-attempts.json", json_encode(['events' => $events], JSON_THROW_ON_ERROR));
            maintenance_error(fn() => cdr_maintenance_throttle('backup_create', 'alice', 2150), 429, 'rate_limited', 450);
            cdr_maintenance_throttle('backup_list', 'alice', 2200);
            maintenance_error(fn() => cdr_maintenance_throttle('backup_create', 'alice', 2200), 429, 'rate_limited', 400);
            cdr_maintenance_throttle('backup_create', 'bob', 2200);
            cdr_maintenance_throttle('backup_create', 'alice', 2600);
        },
        'more than 500 short-lived events cannot evict active creation limits' => static function () use ($root): void {
            $file = "$root/data/maintenance-attempts.json";
            $readEvents = static fn() => json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR)['events'];
            foreach ([4000, 4030, 4060, 4090, 4120] as $time) {
                cdr_maintenance_throttle('backup_create', 'alice', $time);
            }
            // Nine distinct users, each at the allowed limit: 720 events in one minute.
            for ($user = 1; $user <= 9; $user++) {
                foreach (['backup_list' => 30, 'backup_download' => 20, 'backup_delete' => 20, 'version_check' => 10] as $action => $max) {
                    for ($i = 0; $i < $max; $i++) cdr_maintenance_throttle($action, "admin$user", 4200);
                }
            }
            $events = $readEvents();
            check(count($events) === 725 && count(array_filter($events, fn($e) => $e['action'] === 'backup_create')) === 5,
                'Keep all five creations and all active short-window events');
            maintenance_error(fn() => cdr_maintenance_throttle('backup_create', 'alice', 4259), 429, 'rate_limited', 341);
            // A create must discard all expired 60-second events, even though its own window is longer.
            cdr_maintenance_throttle('backup_create', 'bob', 4260);
            check(array_column($readEvents(), 'action') === array_fill(0, 6, 'backup_create'),
                'Each action expires at its own boundary');
            maintenance_error(fn() => cdr_maintenance_throttle('backup_create', 'alice', 4599), 429, 'rate_limited', 1);
            cdr_maintenance_throttle('backup_create', 'alice', 4600);
            check(array_column($readEvents(), 'time') === [4030, 4060, 4090, 4120, 4260, 4600],
                'Allow the next creation exactly when the oldest user event expires');
        },
        'oversized history fails closed for every action' => static function () use ($root): void {
            $file = "$root/data/maintenance-attempts.json";
            // JSON whitespace isolates the byte limit from parsing errors and per-user limits.
            $history = throttle_history([['action' => 'backup_list', 'login' => 'alice', 'time' => 999]]);
            file_put_contents($file, str_pad($history, 262145));
            foreach (['backup_create', 'backup_download', 'backup_delete', 'backup_list', 'version_check'] as $action) {
                throttle_rejected($action, 'bob', 1000, 429, 'rate_limited', 60);
            }
            file_put_contents($file, str_pad($history, 262144));
            cdr_maintenance_throttle('version_check', 'bob', 1000);
            $events = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR)['events'];
            check(array_column($events, 'login') === ['alice', 'bob'], 'Exactly 262144 bytes are readable');
        },
        'broken history fails closed' => static function () use ($root): void {
            foreach (['', '{"events":[', 'null', '[]', '{}', '{"events":null}', '{"events":"fixture-secret"}'] as $bad) {
                file_put_contents("$root/data/maintenance-attempts.json", $bad);
                throttle_rejected('backup_create', 'alice', 1000, 503, 'throttle');
            }
        },
        'invalid events fail closed without dropping valid records' => static function () use ($root): void {
            $file = "$root/data/maintenance-attempts.json";
            foreach (['{"events":[null]}', '{"events":[{}]}', '{"events":["fixture-secret"]}'] as $bad) {
                file_put_contents($file, $bad);
                throttle_rejected('backup_create', 'alice', 1000, 503, 'throttle');
            }
            $valid = ['action' => 'backup_list', 'login' => 'bob', 'time' => 999];
            foreach (['action' => 1, 'login' => false, 'time' => '999'] as $field => $wrongType) {
                $missing = $valid;
                unset($missing[$field]);
                foreach ([$missing, array_replace($valid, [$field => $wrongType])] as $invalid) {
                    file_put_contents($file, throttle_history([$valid, $invalid]));
                    throttle_rejected('backup_create', 'alice', 1000, 503, 'throttle');
                }
            }
            file_put_contents($file, throttle_history([$valid, array_replace($valid, ['action' => 'fixture-secret'])]));
            throttle_rejected('backup_create', 'alice', 1000, 503, 'throttle');
        },
        'events must be a JSON array, not an empty object' => static function () use ($root): void {
            $file = "$root/data/maintenance-attempts.json";
            file_put_contents($file, '{"events":[]}');
            cdr_maintenance_throttle('backup_create', 'alice', 1000);
            check(file_get_contents($file) === throttle_history([['action' => 'backup_create', 'login' => 'alice', 'time' => 1000]]),
                'An empty list accepts the first event');
            file_put_contents($file, '{"events":{}}');
            throttle_rejected('backup_create', 'alice', 1000, 503, 'throttle');
        },
        'a write past 256 KiB cannot reset a live creation limit' => static function () use ($root): void {
            $file = "$root/data/maintenance-attempts.json";
            $now = 1700000200;
            $creates = [];
            foreach ([200, 170, 140, 110, 80] as $age) {
                $creates[] = ['action' => 'backup_create', 'login' => 'alice', 'time' => $now - $age];
            }
            // Seed 49 users at their limits and a 50th with room for more downloads.
            // This reproduces the original overflow without thousands of file rewrites.
            $events = $creates;
            for ($user = 1; $user <= 50; $user++) {
                $login = sprintf('admin%027d', $user);
                $counts = ['backup_list' => 30, 'backup_download' => $user === 50 ? 15 : 20,
                    'version_check' => $user === 50 ? 0 : 10];
                foreach ($counts as $action => $count) {
                    for ($i = 0; $i < $count; $i++) {
                        $events[] = ['action' => $action, 'login' => $login, 'time' => $now];
                    }
                }
            }
            file_put_contents($file, throttle_history($events));
            cdr_maintenance_throttle('backup_download', $login, $now);
            $download = ['action' => 'backup_download', 'login' => $login, 'time' => $now];
            $events[] = $download;
            $before = throttle_history($events);
            check(file_get_contents($file) === $before && strlen($before) === 262077,
                'The 16th download fits and preserves all active events');
            throttle_rejected('backup_create', 'alice', $now, 429, 'rate_limited', 400);
            check(strlen(throttle_history([...$events, $download])) === 262167, 'The 17th download would exceed the file limit');
            throttle_rejected('backup_download', $login, $now, 429, 'rate_limited', 60);
            throttle_rejected('backup_create', 'alice', $now + 1, 429, 'rate_limited', 399);
            // A smaller event fills the file exactly. Once the short windows expire it shrinks.
            cdr_maintenance_throttle('version_check', 'admin000001', $now + 1);
            check(strlen(file_get_contents($file)) === 262144, 'A write exactly at the byte limit succeeds');
            throttle_rejected('backup_create', 'alice', $now + 2, 429, 'rate_limited', 398);
            cdr_maintenance_throttle('backup_download', $login, $now + 61);
            check(file_get_contents($file) === throttle_history([...$creates, array_replace($download, ['time' => $now + 61])]),
                'Recovery removes expired events without discarding the five creations');
            throttle_rejected('backup_create', 'alice', $now + 61, 429, 'rate_limited', 339);
        },
        'bound each action and login independently without regrouping events' => static function () use ($root): void {
            $file = "$root/data/maintenance-attempts.json";
            $limits = ['backup_create' => 5, 'backup_download' => 20, 'backup_delete' => 20, 'backup_list' => 30, 'version_check' => 10];
            $events = $expected = [];
            // Legacy history has two excess records per pair. Equal timestamps
            // across users and actions must retain their original relative order.
            for ($i = 0; $i < 32; $i++) {
                foreach (['alice', 'bob'] as $login) {
                    foreach ($limits as $action => $maxKeep) {
                        if ($i >= $maxKeep + 2) continue;
                        $event = ['action' => $action, 'login' => $login, 'time' => 1000 + $i];
                        $events[] = $event;
                        if ($i >= 2) $expected[] = $event;
                    }
                }
            }
            file_put_contents($file, throttle_history($events));
            cdr_maintenance_throttle('backup_list', 'carol', 1032);
            $expected[] = ['action' => 'backup_list', 'login' => 'carol', 'time' => 1032];
            $saved = json_decode(file_get_contents($file), true, 16, JSON_THROW_ON_ERROR)['events'];
            check($saved === $expected, 'Keep exactly the newest 5/20/20/30/10 per login in the original interleaved order');
            foreach ($limits as $action => $maxKeep) {
                foreach (['alice', 'bob'] as $login) {
                    $pair = array_filter($saved, fn($e) => $e['action'] === $action && $e['login'] === $login);
                    check(count($pair) === $maxKeep, "$action retains $maxKeep events for $login");
                    throttle_rejected($action, $login, 1032, 429, 'rate_limited', $action === 'backup_create' ? 570 : 30);
                }
            }
        },
        'single-chunk output limit' => static function (): void {
            $run = cdr_maintenance_run([PHP_BINARY, '-r', 'echo str_repeat("x", 1025);'], ['max_output' => 1024]);
            check($run['truncated'] && strlen($run['stdout']) === 1024, 'Flag truncation within a single chunk');
        },
        'preflight inside public' => static function () use ($app): void {
            maintenance_error(fn() => cdr_maintenance_validate_backup_dir("$app/public/not-created", false), 503, 'backup_config');
        },
        'preflight with repeated separators before a forbidden root' => static function () use ($root): void {
            maintenance_error(fn() => cdr_maintenance_validate_backup_dir("$root//app/public/not-created", false),
                503, 'backup_config');
        },
    ];
    $failures = [];
    foreach ($cases as $name => $case) {
        try {
            $case();
        } catch (Throwable $error) {
            $failures[] = "$name: {$error->getMessage()} (line {$error->getLine()})";
        }
    }
    if ($failures) throw new RuntimeException(check_count() . " checks passed; failures:\n" . implode("\n", $failures));
}, true);
