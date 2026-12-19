<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/**
 * Access switches for the main sections. A `false` value keeps the section
 * public as before; `true` hides it from visitors and opens it only after login.
 * Stored in data/access.json outside git, like the other application stores.
 */
const CDR_ACCESS_SECTIONS = [
    'calls' => 'Журнал звонков',
    'monitoring' => 'Мониторинг',
    'analytics' => 'Аналитика',
    'directory' => 'Адресная книга',
];

function cdr_access_defaults(): array
{
    return array_fill_keys(array_keys(CDR_ACCESS_SECTIONS), false);
}

/** Normalised settings. A broken or missing store falls back to the public default. */
function cdr_access_settings(): array
{
    $settings = cdr_access_defaults();
    try {
        $stored = cdr_json_read('access')['sections'] ?? [];
        if (!is_array($stored)) {
            throw new RuntimeException('Invalid access store');
        }
        foreach (array_keys(CDR_ACCESS_SECTIONS) as $section) {
            if (array_key_exists($section, $stored) && is_bool($stored[$section])) {
                $settings[$section] = $stored[$section];
            }
        }
    } catch (Throwable $error) {
        error_log('cdrviewer access: ' . $error->getMessage());
    }
    return $settings;
}

function cdr_access_requires(string $section): bool
{
    $settings = cdr_access_settings();
    if (!array_key_exists($section, $settings)) {
        return true;
    }
    return $settings[$section];
}

function cdr_access_can_view(string $section, ?array $user): bool
{
    $settings = cdr_access_settings();
    if (!array_key_exists($section, $settings)) {
        return false;
    }
    return !$settings[$section] || is_array($user);
}

/** Admin-only update; returns the normalised map. Only known section ids and booleans are accepted. */
function cdr_access_save(mixed $input): array
{
    if (!is_array($input)) {
        throw new DomainException('Некорректные настройки доступа');
    }
    foreach ($input as $section => $value) {
        if (!is_string($section) || !array_key_exists($section, CDR_ACCESS_SECTIONS)) {
            throw new DomainException('Неизвестный раздел');
        }
        if (!is_bool($value)) {
            throw new DomainException('Некорректное значение доступа');
        }
    }
    // Read, merge and write under one lock, otherwise a concurrent save would overwrite the other change.
    return cdr_locked('access', static function () use ($input): array {
        $settings = cdr_access_settings();
        foreach ($input as $section => $value) {
            $settings[$section] = $value;
        }
        cdr_json_write('access', ['sections' => $settings]);
        return $settings;
    });
}

/** Session user when a section needs a login; public sections avoid starting a session. */
function cdr_access_session_user(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        cdr_session_start();
    }
    $user = cdr_session_user();
    // Authorization is read-only: do not hold the session lock for the whole API request.
    cdr_session_release();
    return $user;
}

/** Guard for endpoint entry points: returns the signed-in user or sends 401 and exits. */
function cdr_access_guard(string $section): ?array
{
    if (!array_key_exists($section, CDR_ACCESS_SECTIONS)) {
        cdr_json(403, ['error' => 'Доступ к разделу запрещён']);
    }
    if (!cdr_access_requires($section)) {
        return null;
    }
    $user = cdr_access_session_user();
    if ($user === null) {
        cdr_json(401, ['error' => 'Раздел доступен после входа']);
    }
    return $user;
}
