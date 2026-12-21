<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/auth.php';

/** Safe, user-facing error for maintenance endpoints. */
final class CdrMaintenanceException extends RuntimeException
{
    public function __construct(
        string $message,
        private int $status = 400,
        private string $errorCode = 'maintenance_error',
        private ?int $retryAfter = null
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function retryAfter(): ?int
    {
        return $this->retryAfter;
    }
}

/** True when $path equals $root or is inside it; the slash prevents /var/www-old matching /var/www. */
function cdr_maintenance_is_within(string $path, string $root): bool
{
    $path = rtrim($path, '/');
    $root = rtrim($root, '/');
    if ($path === '' || $root === '') {
        return false;
    }
    return $path === $root || str_starts_with($path, $root . '/');
}

/** Reject symlinks in the path itself and in every existing parent component. */
function cdr_maintenance_has_symlink(string $path): bool
{
    if (!str_starts_with($path, '/')) {
        return true;
    }
    $current = '';
    foreach (explode('/', trim($path, '/')) as $part) {
        if ($part === '') {
            continue;
        }
        $current .= '/' . $part;
        if (is_link($current)) {
            return true;
        }
    }
    return false;
}

/**
 * Validate the configured server backup directory. It must be outside the
 * public root, application/config/data and recordings trees, and outside
 * each other's parents to prevent recursive archives and chmod/chown damage.
 */
function cdr_maintenance_validate_backup_dir(string $path, bool $mustExist = true): string
{
    try {
        $dir = cdr_backup_normalize_dir($path);
    } catch (InvalidArgumentException $error) {
        throw new CdrMaintenanceException($error->getMessage(), 503, 'backup_config');
    }
    if (cdr_maintenance_has_symlink($dir)) {
        throw new CdrMaintenanceException('Каталог резервных копий не должен быть символической ссылкой.', 503, 'backup_config');
    }
    if (file_exists($dir) && !is_dir($dir)) {
        throw new CdrMaintenanceException('Путь backup_dir занят файлом, а не каталогом.', 503, 'backup_config');
    }
    $exists = is_dir($dir);
    if ($exists) {
        $real = realpath($dir);
        if ($real === false || !is_dir($real)) {
            throw new CdrMaintenanceException('Не удалось определить каталог резервных копий.', 503, 'backup_storage');
        }
        if (is_link($dir)) {
            throw new CdrMaintenanceException('Каталог резервных копий не должен быть символической ссылкой.', 503, 'backup_config');
        }
    } else {
        $real = $dir;
    }

    $app = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    $configPath = cdr_config_path();
    $configDir = realpath(dirname($configPath)) ?: dirname($configPath);
    $dataDir = realpath(cdr_data_dir()) ?: cdr_data_dir();
    $recordings = cdr_settings()['recordings'] ?? '';
    $roots = array_values(array_filter([
        $app,
        $app . '/public',
        $configDir,
        $dataDir,
        is_string($recordings) && str_starts_with($recordings, '/') ? rtrim($recordings, '/') : '',
        '/etc/asterisk',
    ], static fn(string $root): bool => $root !== ''));

    foreach ($roots as $root) {
        $root = realpath($root) ?: $root;
        if (cdr_maintenance_is_within($real, $root) || cdr_maintenance_is_within($root, $real)) {
            throw new CdrMaintenanceException(
                'backup_dir должен находиться вне каталогов приложения, public, конфигурации, данных и записей.',
                503,
                'backup_config'
            );
        }
    }
    if (!$exists) {
        if ($mustExist) {
            throw new CdrMaintenanceException(
                'Каталог резервных копий отсутствует. Создайте его с правами для PHP-FPM или измените backup_dir.',
                503,
                'backup_storage'
            );
        }
        return $real;
    }
    if (!is_writable($real) || !is_readable($real)) {
        throw new CdrMaintenanceException('Каталог резервных копий недоступен для записи PHP-FPM.', 503, 'backup_storage');
    }
    $perms = @fileperms($real);
    if (!is_int($perms) || ($perms & 0007) !== 0) {
        throw new CdrMaintenanceException(
            'Каталог резервных копий доступен другим пользователям системы. Установите права 770 или 700.',
            503,
            'backup_config'
        );
    }
    return $real;
}

/** Serialize maintenance operations using a non-blocking lock in data_dir. */
function cdr_maintenance_lock(string $operation, callable $work, bool $nonBlocking = true): mixed
{
    if (!preg_match('/^[a-z_]+$/D', $operation)) {
        throw new InvalidArgumentException('Invalid maintenance lock name');
    }
    $dir = cdr_data_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new CdrMaintenanceException('Каталог данных приложения недоступен.', 503, 'data_dir');
    }
    $lock = @fopen($dir . '/.' . $operation . '.lock', 'c');
    if ($lock === false) {
        throw new CdrMaintenanceException('Не удалось открыть блокировку обслуживания.', 503, 'lock');
    }
    $flags = LOCK_EX | ($nonBlocking ? LOCK_NB : 0);
    if (!flock($lock, $flags)) {
        fclose($lock);
        throw new CdrMaintenanceException('Операция обслуживания уже выполняется. Повторите позже.', 409, 'maintenance_busy');
    }
    try {
        return $work();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Server-side per-action rate limiting. Limits are fixed by server code;
 * client input cannot select arbitrary buckets.
 */
function cdr_maintenance_throttle(string $action, string $login, ?int $now = null): void
{
    $limits = [
        'backup_create' => ['window' => 600, 'user' => 5, 'globalWindow' => 30, 'global' => 1],
        'backup_download' => ['window' => 60, 'user' => 20],
        'backup_delete' => ['window' => 60, 'user' => 20],
        'backup_list' => ['window' => 60, 'user' => 30],
        'version_check' => ['window' => 60, 'user' => 10],
    ];
    if (!isset($limits[$action])) {
        throw new InvalidArgumentException('Unknown maintenance action');
    }
    $limit = $limits[$action];
    $now ??= time();
    $dir = cdr_data_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        throw new CdrMaintenanceException('Каталог данных приложения недоступен.', 503, 'data_dir');
    }
    $lock = @fopen($dir . '/.maintenance-throttle.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if ($lock !== false) {
            fclose($lock);
        }
        throw new CdrMaintenanceException('Не удалось проверить частоту операций.', 503, 'throttle');
    }
    try {
        $file = $dir . '/maintenance-attempts.json';
        $data = [];
        if (is_file($file)) {
            $raw = @file_get_contents($file, false, null, 0, 262145);
            if (!is_string($raw) || strlen($raw) > 262144) {
                throw new CdrMaintenanceException('История ограничителя переполнена. Повторите позже.', 429, 'rate_limited', 60);
            }
            $shape = json_decode($raw);
            if (!is_object($shape) || !property_exists($shape, 'events') || !is_array($shape->events)) {
                throw new CdrMaintenanceException('История ограничителя повреждена.', 503, 'throttle');
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || !is_array($decoded['events'] ?? null)) {
                throw new CdrMaintenanceException('История ограничителя повреждена.', 503, 'throttle');
            }
            $data = $decoded['events'];
        }
        // Prune each action by its own longest window, so backup_list/version_check
        // activity cannot erase active backup_create limits.
        $windows = ['backup_create' => 600, 'backup_download' => 60, 'backup_delete' => 60, 'backup_list' => 60, 'version_check' => 60];
        $events = [];
        foreach ($data as $event) {
            if (!is_array($event) || !is_string($event['action'] ?? null) || !is_string($event['login'] ?? null)
                || !is_int($event['time'] ?? null) || !isset($windows[$event['action']])) {
                throw new CdrMaintenanceException('История ограничителя повреждена.', 503, 'throttle');
            }
            if ($now - $event['time'] < $windows[$event['action']]) {
                $events[] = $event;
            }
        }
        $userEvents = array_values(array_filter($events, static fn(array $e): bool =>
            $e['action'] === $action && $e['login'] === $login && $now - $e['time'] < $limit['window']));
        if (count($userEvents) >= $limit['user']) {
            $retry = max(1, $limit['window'] - ($now - min(array_column($userEvents, 'time'))));
            throw new CdrMaintenanceException('Слишком часто. Повторите позже.', 429, 'rate_limited', $retry);
        }
        if (isset($limit['global'])) {
            $globalWindow = (int) $limit['globalWindow'];
            $all = array_values(array_filter($events, static fn(array $e): bool =>
                $e['action'] === $action && $now - $e['time'] < $globalWindow));
            if (count($all) >= $limit['global']) {
                $retry = max(1, $globalWindow - ($now - min(array_column($all, 'time'))));
                throw new CdrMaintenanceException('Операция уже выполнялась недавно. Повторите через несколько секунд.', 429, 'rate_limited', $retry);
            }
        }
        $events[] = ['action' => $action, 'login' => $login, 'time' => $now];
        // Keep only the newest events needed to enforce each per-user limit.
        $maxKeep = ['backup_create' => 5, 'backup_download' => 20, 'backup_delete' => 20, 'backup_list' => 30, 'version_check' => 10];
        $groups = [];
        foreach ($events as $index => $event) {
            $groups[$event['action'] . "\0" . $event['login']][] = $index;
        }
        $keepIndex = [];
        foreach ($groups as $indices) {
            $actionName = $events[$indices[0]]['action'];
            $limitCount = $maxKeep[$actionName] ?? 10;
            usort($indices, static fn(int $a, int $b): int => $events[$a]['time'] <=> $events[$b]['time'] ?: $a <=> $b);
            foreach (array_slice($indices, -$limitCount) as $index) {
                $keepIndex[$index] = true;
            }
        }
        $bounded = [];
        foreach ($events as $index => $event) {
            if (isset($keepIndex[$index])) {
                $bounded[] = $event;
            }
        }
        $body = json_encode(['events' => $bounded], JSON_UNESCAPED_UNICODE);
        if ($body === false || strlen($body) > 262144) {
            throw new CdrMaintenanceException('История ограничителя переполнена. Повторите позже.', 429, 'rate_limited', 60);
        }
        $tmp = tempnam($dir, '.attempts-');
        if ($tmp === false) {
            throw new CdrMaintenanceException('Не удалось сохранить состояние ограничителя.', 503, 'throttle');
        }
        if (file_put_contents($tmp, $body) === false || !chmod($tmp, 0660) || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new CdrMaintenanceException('Не удалось сохранить состояние ограничителя.', 503, 'throttle');
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cdr_maintenance_find_tool(array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (is_string($candidate) && str_starts_with($candidate, '/') && is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/**
 * Run a server-controlled command without a shell. Timeouts and output limits
 * protect PHP-FPM workers from hung or noisy child processes.
 */
function cdr_maintenance_run(array $argv, array $options = []): array
{
    if (!function_exists('proc_open') || !$argv) {
        throw new CdrMaintenanceException('На сервере недоступен запуск служебных программ.', 503, 'proc_open');
    }
    foreach ($argv as $arg) {
        if (!is_string($arg) || str_contains($arg, "\0")) {
            throw new CdrMaintenanceException('Некорректные аргументы служебной программы.', 500, 'process_args');
        }
    }
    $timeout = max(1.0, (float) ($options['timeout'] ?? 20));
    $maxOutput = max(1024, (int) ($options['max_output'] ?? 1048576));
    $cwd = isset($options['cwd']) && is_string($options['cwd']) && is_dir($options['cwd']) ? $options['cwd'] : null;
    $env = ['PATH' => '/usr/bin:/bin', 'LANG' => 'C', 'LC_ALL' => 'C'];
    $descriptors = [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($argv, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($process)) {
        throw new CdrMaintenanceException('Не удалось запустить служебную программу.', 503, 'process_start');
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $stdout = '';
    $stderr = '';
    $truncated = false;
    $deadline = hrtime(true) + (int) ($timeout * 1e9);
    $timedOut = false;
    $exit = -1;
    try {
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            @stream_select($read, $write, $except, 0, 100000);
            foreach ($read as $pipe) {
                $chunk = @fread($pipe, 8192);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($pipe === $pipes[1]) {
                    $room = $maxOutput - strlen($stdout);
                    if ($room > 0) {
                        if (strlen($chunk) > $room) {
                            $truncated = true;
                        }
                        $stdout .= substr($chunk, 0, $room);
                    } else {
                        $truncated = true;
                    }
                } elseif (strlen($stderr) < 8192) {
                    $stderr .= substr($chunk, 0, 8192 - strlen($stderr));
                }
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit = (int) $status['exitcode'];
                break;
            }
            if (hrtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process);
                usleep(100000);
                $status = proc_get_status($process);
                if ($status['running']) {
                    @proc_terminate($process, 9);
                }
                $exit = -1;
                break;
            }
        }
        foreach ([1, 2] as $index) {
            if (is_resource($pipes[$index])) {
                $rest = stream_get_contents($pipes[$index]);
                if (is_string($rest) && $rest !== '') {
                    if ($index === 1) {
                        $room = $maxOutput - strlen($stdout);
                        if ($room > 0) {
                            if (strlen($rest) > $room) {
                                $truncated = true;
                            }
                            $stdout .= substr($rest, 0, $room);
                        } else {
                            $truncated = true;
                        }
                    } elseif ($index === 2 && strlen($stderr) < 8192) {
                        $stderr .= substr($rest, 0, 8192 - strlen($stderr));
                    }
                }
                fclose($pipes[$index]);
            }
        }
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
    }
    $closeExit = proc_close($process);
    if ($exit < 0 && $closeExit >= 0) {
        $exit = $closeExit;
    }
    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'timedOut' => $timedOut, 'truncated' => $truncated];
}

function cdr_maintenance_remove_tree(string $path): void
{
    if (!file_exists($path) && !is_link($path)) {
        return;
    }
    if (is_link($path) || !is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        cdr_maintenance_remove_tree($path . '/' . $entry);
    }
    @rmdir($path);
}

/** Remove an own temporary directory without following symlinks. */
function cdr_maintenance_cleanup_tree(string $path): void
{
    if ($path === '' || $path === '/' || !str_starts_with(basename($path), '.cdrviewer-backup-work-')) {
        return;
    }
    cdr_maintenance_remove_tree($path);
}
