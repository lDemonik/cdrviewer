<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/departments.php';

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

class CdrAccessConflictException extends DomainException
{
}

/** Independent marker that personal rights were activated at least once. */
function cdr_access_policy_marker(): bool
{
    $file = cdr_data_dir() . '/access.json';
    if (!is_file($file)) return false;
    try {
        $data = cdr_json_read('access');
        return ($data['journalPolicyVersion'] ?? 0) === 1;
    } catch (Throwable) {
        return false;
    }
}

function cdr_access_mark_policy(): void
{
    cdr_locked('access', static function (): void {
        $sections = cdr_access_settings();
        cdr_json_write('access', ['journalPolicyVersion' => 1, 'sections' => $sections]);
    });
}

/** Policy reader that treats a missing policy after activation as a closed recovery state. */
function cdr_access_policy_state(?array $store = null): array
{
    $store ??= cdr_operators_store();
    $policy = cdr_operators_policy($store);
    if ($policy['version'] === 0 && cdr_access_policy_marker()) {
        return ['version' => 1, 'mode' => 'personal', 'revision' => 0, 'initialized' => true, 'recovery' => true];
    }
    return $policy;
}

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

/** Strict read used when personal rules are active: a damaged store must not open sections. */
function cdr_access_settings_strict(): array
{
    if (!is_file(cdr_data_dir() . '/access.json')) {
        return cdr_access_defaults();
    }
    try {
        $stored = cdr_json_read('access')['sections'] ?? null;
        if (!is_array($stored)) {
            throw new RuntimeException('Invalid access store');
        }
        $settings = cdr_access_defaults();
        foreach (array_keys(CDR_ACCESS_SECTIONS) as $section) {
            if (!array_key_exists($section, $stored)) continue;
            if (!is_bool($stored[$section])) throw new RuntimeException('Invalid access section value');
            $settings[$section] = $stored[$section];
        }
        return $settings;
    } catch (Throwable $error) {
        error_log('cdrviewer access: ' . $error->getMessage());
        return array_fill_keys(array_keys(CDR_ACCESS_SECTIONS), true);
    }
}

function cdr_access_effective_sections(array $sections, array $policy): array
{
    if (($policy['mode'] ?? 'standard') === 'personal') {
        foreach (['calls', 'monitoring', 'analytics'] as $section) {
            $sections[$section] = true;
        }
    }
    return $sections;
}

function cdr_access_requires(string $section): bool
{
    try {
        $policy = cdr_access_policy_state();
    } catch (Throwable) {
        $policy = ['mode' => 'personal'];
    }
    $settings = ($policy['mode'] ?? 'standard') === 'personal'
        ? cdr_access_settings_strict() : cdr_access_settings();
    $settings = cdr_access_effective_sections($settings, $policy);
    if (!array_key_exists($section, $settings)) {
        return true;
    }
    return $settings[$section];
}

function cdr_access_can_view(string $section, ?array $user): bool
{
    try {
        $store = cdr_operators_store();
        $policy = cdr_access_policy_state($store);
    } catch (Throwable) {
        return false;
    }
    if (($policy['mode'] ?? 'standard') === 'personal') {
        $context = cdr_access_context_for_user($user);
        return !empty($context['views'][$section]);
    }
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
        $payload = ['sections' => $settings];
        if (cdr_access_policy_marker()) $payload['journalPolicyVersion'] = 1;
        cdr_json_write('access', $payload);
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
    try {
        $store = cdr_operators_store();
        $policy = cdr_access_policy_state($store);
        $personal = ($policy['mode'] ?? 'standard') === 'personal';
        $sections = $personal ? cdr_access_settings_strict() : cdr_access_settings();
    } catch (Throwable $error) {
        error_log('cdrviewer access: ' . $error->getMessage());
        cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
    }
    if (!in_array($section, ['calls', 'monitoring', 'analytics'], true) || !$personal) {
        if (!$sections[$section]) {
            return null;
        }
    }
    $user = cdr_access_session_user();
    if ($user === null) {
        cdr_json(401, ['error' => 'Раздел доступен после входа']);
    }
    return $user;
}

/**
 * Computes the effective journal scope for one public user profile.
 * Standard policy or an administrator receives full access.
 */
function cdr_journal_scope_for_user(?array $user, ?array $storedUser, array $store): array
{
    $policy = cdr_access_policy_state($store);
    if (($policy['mode'] ?? 'standard') !== 'personal') {
        return cdr_journal_scope_all();
    }
    if (is_array($user) && (!empty($user['admin']) || ($user['login'] ?? '') === 'admin'
        || (($user['role'] ?? '') === 'admin'))) {
        $scope = cdr_journal_scope_all();
        $scope['policyMode'] = 'personal';
        $scope['isAdmin'] = true;
        $scope['revision'] = 'admin:' . $policy['revision'];
        return $scope;
    }
    if (!is_array($user) || !is_array($storedUser)) {
        return cdr_journal_scope_none('personal');
    }
    $extension = (string) ($storedUser['extension'] ?? '');
    $parsed = cdr_journal_access_parse($storedUser['journalAccess'] ?? null, $extension);
    if (!$parsed['ok']) {
        return cdr_journal_scope_none('personal', $parsed['error']);
    }
    $access = $parsed['access'];
    $mode = $access['mode'];
    if ($mode === 'none') {
        return cdr_journal_scope_none('personal');
    }
    $extensionSet = [];
    $masks = [];
    $error = '';
    if ($mode === 'own') {
        if (!preg_match('/^\d{2,5}$/D', $extension)) {
            return cdr_journal_scope_none('personal', 'К кабинету не привязан внутренний номер');
        }
        $extensionSet['ext:' . $extension] = true;
    }
    if (in_array($mode, ['departments', 'combined'], true)) {
        try {
            $departmentStore = cdr_departments_load(true);
            foreach (cdr_department_extensions($departmentStore, $access['departmentIds'] ?? [],
                (bool) ($access['includeChildren'] ?? true)) as $ext) {
                $extensionSet['ext:' . $ext] = true;
            }
        } catch (Throwable) {
            if ($mode === 'combined' && !empty($access['masks'])) {
                $error = 'Хранилище отделов повреждено';
            } else {
                return cdr_journal_scope_none('personal', 'Хранилище отделов повреждено');
            }
        }
    }
    if (in_array($mode, ['masks', 'combined'], true)) {
        $masks = $access['masks'] ?? [];
    }
    $revisionData = [$policy['version'], $policy['mode'], $policy['revision'], ($user['role'] ?? 'operator'),
        $extension, $access, array_keys($extensionSet), $masks];
    $scope = [
        'policyMode' => 'personal', 'mode' => $mode, 'isAdmin' => false, 'isAll' => $mode === 'all',
        'isDenied' => false, 'extensionSet' => $extensionSet, 'masks' => $masks,
        'ownExtension' => $extension,
        'canListen' => !empty($access['canListen']), 'canDownload' => !empty($access['canDownload']),
        'canReadComments' => !empty($access['canReadComments']),
        'canEditComments' => !empty($access['canEditComments']), 'canExport' => !empty($access['canExport']),
        'revision' => hash('sha256', json_encode($revisionData, JSON_UNESCAPED_UNICODE)), 'error' => $error,
    ];
    return $scope;
}

/** Builds the authorization context; throws when the stores cannot be trusted. */
function cdr_access_context_for_user(?array $user): array
{
    $store = cdr_operators_store();
    $policy = cdr_access_policy_state($store);
    $personal = ($policy['mode'] ?? 'standard') === 'personal';
    $sections = $personal ? cdr_access_settings_strict() : cdr_access_settings();
    $sections = cdr_access_effective_sections($sections, $policy);
    $storedUser = null;
    if (is_array($user) && isset($user['login'])) {
        $storedUser = $store['users'][(string) $user['login']] ?? null;
    }
    $scope = cdr_journal_scope_for_user($user, is_array($storedUser) ? $storedUser : null, $store);
    if ($personal) {
        if ($user === null) {
            $scope = cdr_journal_scope_none('personal');
        }
        $views = [
            'calls' => $user !== null && !in_array($scope['mode'], ['none'], true),
            'monitoring' => $user !== null && !in_array($scope['mode'], ['none'], true),
            'analytics' => $user !== null && (!empty($scope['isAll']) || !empty($scope['isAdmin'])),
            'directory' => !$sections['directory'] || $user !== null,
        ];
    } else {
        $views = [];
        foreach (array_keys(CDR_ACCESS_SECTIONS) as $section) {
            $views[$section] = !$sections[$section] || $user !== null;
        }
    }
    return ['user' => $user, 'policy' => $policy, 'sections' => $sections, 'views' => $views,
        'scope' => $scope, 'storedUser' => is_array($storedUser) ? $storedUser : null];
}

function cdr_access_context(): array
{
    $user = cdr_access_session_user();
    return cdr_access_context_for_user($user);
}

function cdr_access_require(array $context, string $section): void
{
    if (!empty($context['views'][$section])) {
        return;
    }
    if (empty($context['user'])) {
        cdr_json(401, ['error' => 'Раздел доступен после входа']);
    }
    cdr_json(403, ['error' => 'Доступ к разделу запрещён']);
}

/** Switches between standard and personal journal policy; first activation grants all current users full access. */
function cdr_access_change_mode(string $mode, int $expectedRevision): array
{
    if (!in_array($mode, ['standard', 'personal'], true)) {
        throw new DomainException('Неизвестный режим доступа');
    }
    return cdr_operators_store_update(function (array &$store) use ($mode, $expectedRevision): array {
        $policy = cdr_access_policy_state($store);
        if ($policy['revision'] !== $expectedRevision) {
            throw new CdrAccessConflictException('Настройки режима уже изменены — обновите кабинет');
        }
        // Saving the already active default mode before personal access was ever enabled is a no-op.
        if ($mode === 'standard' && !$policy['initialized']) {
            return ['policy' => $policy, 'migratedUsers' => 0];
        }
        if ($mode === 'personal' || !empty($policy['recovery'])) {
            // The marker is written before operators.json so losing it later fails closed.
            cdr_access_mark_policy();
        }
        $migrated = 0;
        if (!empty($policy['recovery'])) {
            $store['journalPolicy'] = ['version' => 1, 'mode' => $mode,
                'revision' => max(1, $policy['revision'] + 1)];
        } elseif ($mode === 'personal' && !$policy['initialized']) {
            foreach ($store['users'] as $login => &$user) {
                if (!isset($user['accountId']) || !is_string($user['accountId'])) {
                    $user['accountId'] = cdr_account_id_new();
                }
                $all = cdr_journal_access_all();
                if (($store['users'][$login]['role'] ?? '') !== 'admin' && $login !== 'admin') {
                    // First activation preserves every existing capability, including flags.
                    $user['journalAccess'] = $all;
                    $user['journalRevision'] = (int) ($user['journalRevision'] ?? 0) + 1;
                } else {
                    $user['journalAccess'] = $all;
                    $user['journalRevision'] = (int) ($user['journalRevision'] ?? 0);
                }
                $migrated++;
            }
            unset($user);
            $store['journalPolicy'] = ['version' => 1, 'mode' => 'personal',
                'revision' => $policy['revision'] + 1];
        } elseif ($policy['mode'] !== $mode || !$policy['initialized']) {
            $store['journalPolicy'] = ['version' => 1, 'mode' => $mode,
                'revision' => $policy['revision'] + 1];
        }
        return ['policy' => cdr_access_policy_state($store), 'migratedUsers' => $migrated];
    });
}
