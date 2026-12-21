<?php
declare(strict_types=1);

// Each CLI test owns its config, stores, temporary files and (when needed)
// an installation separate from the backup directory. Never follow links on cleanup.
function remove_fixture(string $path): void
{
    if (is_link($path) || !is_dir($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        remove_fixture($entry->getPathname());
    }
    rmdir($path);
}

function maintenance_fixture(callable $test, bool $copyApp = false): void
{
    $root = dirname(__DIR__) . '/.maintenance-' . bin2hex(random_bytes(8));
    if (!mkdir($root, 0700)) {
        throw new RuntimeException('Cannot create maintenance fixture');
    }
    $env = ['CDRVIEWER_CONFIG' => "$root/config/config.php", 'CDRVIEWER_DATA_DIR' => "$root/data",
        'TMPDIR' => "$root/tmp"];
    $old = [];
    try {
        foreach (['config', 'data', 'backups', 'recordings', 'tmp'] as $name) {
            mkdir("$root/$name", 0700);
        }
        foreach ($env as $key => $value) {
            $old[$key] = getenv($key);
            putenv("$key=$value");
        }
        $settings = ['backup_dir' => "$root/backups", 'backup_keep' => 1,
            'recordings' => "$root/recordings", 'password' => 'fixture-secret'];
        file_put_contents("$root/config/config.php", "<?php return " . var_export($settings, true) . ";\n");
        file_put_contents("$root/data/operators.json", '{"users":{}}');
        $app = dirname(__DIR__, 2);
        if ($copyApp) {
            // Only stage the distribution, never this test's mutable working directory.
            $files = file("$app/resources/backup-files.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($files as $line) {
                $file = trim($line);
                if ($file === '' || str_starts_with($file, '#')) continue;
                if (!preg_match('~^[A-Za-z0-9._@+-]+(?:/[A-Za-z0-9._@+-]+)*$~D', $file)
                    || preg_match('~(^|/)\.\.?(/|$)~', $file)
                    || realpath("$app/$file") !== "$app/$file" || !is_file("$app/$file")) {
                    throw new RuntimeException("Unexpected distribution path: $file");
                }
                $target = "$root/app/$file";
                if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
                if (!copy("$app/$file", $target)) throw new RuntimeException("Cannot stage $file");
            }
            $app = "$root/app";
        }
        $test($root, $app);
    } finally {
        foreach ($old as $key => $value) {
            putenv($value === false ? $key : "$key=$value");
        }
        remove_fixture($root);
    }
    echo basename($_SERVER['SCRIPT_FILENAME']) . ': ' . check_count() . " checks passed\n";
}

function check_count(bool $increment = false): int
{
    static $count = 0;
    return $increment ? ++$count : $count;
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
    check_count(true);
}

function invalid_argument(callable $work, string $message): void
{
    try {
        $work();
    } catch (InvalidArgumentException $error) {
        check(!str_contains($error->getMessage(), 'fixture-secret'), $message);
        return;
    }
    throw new RuntimeException($message);
}

function maintenance_error(callable $work, int $status, string $code, ?int $retry = null): void
{
    try {
        $work();
    } catch (CdrMaintenanceException $error) {
        check([$error->status(), $error->errorCode(), $error->retryAfter()] === [$status, $code, $retry],
            "Expected $status/$code retry=$retry; got {$error->status()}/{$error->errorCode()} retry={$error->retryAfter()}");
        check($error->getMessage() !== '' && !str_contains($error->getMessage(), 'fixture-secret')
            && !str_contains($error->getMessage(), dirname(cdr_data_dir())), "Unsafe public error for $code");
        return;
    }
    throw new RuntimeException("Expected $status/$code");
}
