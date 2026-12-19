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
