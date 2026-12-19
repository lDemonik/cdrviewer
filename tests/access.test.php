<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/access.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function fails(callable $work, string $message): void
{
    try { $work(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
}
$dir = sys_get_temp_dir() . '/cdr-access-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
putenv("CDRVIEWER_DATA_DIR=$dir");
try {
    $defaults = ['calls' => false, 'monitoring' => false, 'analytics' => false, 'directory' => false];
    check(cdr_access_settings() === $defaults, 'All sections are public by default');
    check(!cdr_access_requires('calls') && !cdr_access_requires('directory'), 'Default profile needs no login');
    check(cdr_access_can_view('calls', null) === true, 'Public section is visible to guests');
    check(cdr_access_can_view('calls', ['login' => 'op1']) === true, 'Public section is visible after login');
    check(cdr_access_can_view('unknown', null) === false, 'Unknown section is never public');

    $saved = cdr_access_save(['calls' => true, 'analytics' => true]);
    check($saved === ['calls' => true, 'monitoring' => false, 'analytics' => true, 'directory' => false], 'Saved map is normalised');
    check(cdr_access_requires('calls') && !cdr_access_requires('monitoring') && cdr_access_requires('analytics'), 'Protection flags persist');
    check(!cdr_access_can_view('calls', null), 'Protected section is hidden from guests');
    check(cdr_access_can_view('calls', ['login' => 'op1', 'admin' => false]), 'Any signed-in user can open a protected section');
    check(cdr_access_can_view('monitoring', null), 'Public section remains open');

    // Partial updates keep the other switches.
    $partial = cdr_access_save(['directory' => true]);
    check($partial === ['calls' => true, 'monitoring' => false, 'analytics' => true, 'directory' => true], 'Partial save keeps existing flags');
    check(is_file("$dir/access.json") && is_array(json_decode(file_get_contents("$dir/access.json"), true)['sections'] ?? null), 'Access store is written as JSON');

    fails(fn() => cdr_access_save('bad'), 'Non-array input is rejected');
    fails(fn() => cdr_access_save(['unknown' => true]), 'Unknown section is rejected');
    fails(fn() => cdr_access_save(['calls' => 1]), 'Non-boolean value is rejected');
    check(cdr_access_requires('calls') === true && cdr_access_requires('directory') === true, 'Failed saves keep settings');

    // Two saves started at the same time must merge: the second reads the file inside the lock.
    $lock = fopen("$dir/.access.lock", 'c');
    check($lock !== false && flock($lock, LOCK_EX), 'Test can hold the access lock');
    cdr_json_write('access', ['sections' => $defaults]);
    $ready = "$dir/child-ready";
    $child = 'require ' . var_export(dirname(__DIR__) . '/src/access.php', true)
        . '; file_put_contents(' . var_export($ready, true) . ', "1"); cdr_access_save(["calls" => true]);';
    $env = ['CDRVIEWER_DATA_DIR' => $dir, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];
    $process = proc_open([PHP_BINARY, '-r', $child], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    check(is_resource($process), 'Concurrent save process starts');
    $deadline = microtime(true) + 5;
    while (!is_file($ready) && microtime(true) < $deadline) {
        usleep(10000);
    }
    check(is_file($ready), 'Concurrent save process reached cdr_access_save()');
    usleep(100000);
    // Another writer commits analytics while the child waits for the lock.
    cdr_json_write('access', ['sections' => ['calls' => false, 'monitoring' => false, 'analytics' => true, 'directory' => false]]);
    flock($lock, LOCK_UN);
    fclose($lock);
    $childError = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0, 'Concurrent save succeeds: ' . $childError);
    $merged = cdr_access_settings();
    check($merged['calls'] === true && $merged['analytics'] === true, 'Concurrent saves merge instead of overwriting');

    // A corrupted store must not lock everyone out or break bootstrap.
    file_put_contents("$dir/access.json", '{broken');
    $log = ini_set('error_log', '/dev/null');
    check(cdr_access_settings() === $defaults, 'Broken store falls back to public defaults');
    if ($log !== false) ini_set('error_log', $log);
    echo "Access checks passed\n";
} finally {
    array_map('unlink', glob("$dir/{,.}*", GLOB_BRACE) ? array_filter(glob("$dir/{,.}*", GLOB_BRACE), 'is_file') : []);
    rmdir($dir);
}
