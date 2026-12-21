<?php
declare(strict_types=1);

function cdr_config_path(): string
{
    return getenv('CDRVIEWER_CONFIG') ?: '/etc/cdrviewer/config.php';
}

/** Path settings are optional: tests and local tools may run without the server config. */
function cdr_settings(): array
{
    static $settings;
    if ($settings === null) {
        $path = cdr_config_path();
        $settings = is_file($path) && is_readable($path) ? require $path : [];
        if (!is_array($settings)) {
            throw new RuntimeException("Invalid config: $path");
        }
    }
    return $settings;
}

function cdr_setting_path(string $name, string $default): string
{
    $value = cdr_settings()[$name] ?? null;
    return is_string($value) && $value !== '' ? $value : $default;
}

function cdr_monitoring_path(): string
{
    return cdr_setting_path('monitoring', dirname(cdr_config_path()) . '/monitoring.php');
}

const CDR_BACKUP_DEFAULT_DIR = '/var/backups/cdrviewer';
const CDR_BACKUP_DEFAULT_KEEP = 10;

/** Validate a backup directory setting: absolute local path without traversal or control characters. */
function cdr_backup_normalize_dir(mixed $value): string
{
    $dir = $value === null ? CDR_BACKUP_DEFAULT_DIR : $value;
    if (!is_string($dir) || $dir === '' || !str_starts_with($dir, '/') || $dir === '/'
        || preg_match('/[\x00-\x1F\x7F]/', $dir) || str_contains($dir, '\\')
        || preg_match('~(^|/)\.\.?(/|$)~', $dir) || !preg_match('~^/[A-Za-z0-9._@+/-]+$~D', $dir)) {
        throw new InvalidArgumentException('Некорректный каталог резервных копий backup_dir');
    }
    $dir = preg_replace('~/{2,}~', '/', $dir);
    $dir = rtrim($dir, '/');
    return $dir === '' ? CDR_BACKUP_DEFAULT_DIR : $dir;
}

function cdr_backup_dir(?array $settings = null): string
{
    $settings ??= cdr_settings();
    return cdr_backup_normalize_dir(array_key_exists('backup_dir', $settings) ? $settings['backup_dir'] : null);
}

function cdr_backup_keep(?array $settings = null): int
{
    $settings ??= cdr_settings();
    if (!array_key_exists('backup_keep', $settings)) {
        return CDR_BACKUP_DEFAULT_KEEP;
    }
    $keep = $settings['backup_keep'];
    if (!is_int($keep) || $keep < 1 || $keep > 100) {
        throw new InvalidArgumentException('backup_keep должен быть целым числом от 1 до 100');
    }
    return $keep;
}

/**
 * Extensions and queues shown in CDRViewer. The file is read on every request,
 * so edits apply without restarting anything; a missing file means nothing is monitored.
 */
function cdr_monitoring(?string $path = null): array
{
    $path ??= cdr_monitoring_path();
    if (!is_file($path)) {
        return ['queues' => [], 'extensions' => []];
    }
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
    $data = is_readable($path) ? require $path : null;
    if (!is_array($data)) {
        throw new RuntimeException("Invalid monitoring file: $path");
    }
    $queues = $data['queues'] ?? [];
    if (!is_array($queues) || count($queues) > 20) {
        throw new RuntimeException('Monitoring: queues must be a list of at most 20 names');
    }
    foreach ($queues as $queue) {
        if (!is_string($queue) || !preg_match('/^[\w.-]{1,80}$/D', $queue)) {
            throw new RuntimeException('Monitoring: invalid queue name');
        }
    }
    $extensions = [];
    $items = $data['extensions'] ?? [];
    if (!is_array($items) || count($items) > 500) {
        throw new RuntimeException('Monitoring: extensions must be a list of at most 500 numbers');
    }
    foreach ($items as $extension => $item) {
        // PHP turns numeric keys such as '1001' into integers.
        $extension = (string) $extension;
        $item = is_string($item) ? ['name' => $item] : $item;
        $name = is_array($item) ? trim((string) ($item['name'] ?? '')) : '';
        $device = is_array($item) ? (string) ($item['device'] ?? "PJSIP/$extension") : '';
        if (!preg_match('/^\d{2,5}$/D', $extension) || !preg_match('/^[^\x00-\x1F\x7F]{0,80}$/uD', $name)
            || !preg_match('~^(?:PJSIP|SIP|IAX2)/[\w.@-]{1,80}$~D', $device)) {
            throw new RuntimeException("Monitoring: invalid extension $extension");
        }
        $extensions[$extension] = ['extension' => $extension, 'name' => $name !== '' ? $name : $extension,
            'device' => $device];
    }
    return ['queues' => array_values(array_unique($queues)), 'extensions' => $extensions];
}
