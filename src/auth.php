<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';

/** Roles are additive: everyone is an operator unless an administrator grants more. */
const CDR_ROLES = ['operator' => 'Оператор', 'supervisor' => 'Руководитель смены', 'admin' => 'Администратор'];

/** Accounts live in data/, the only project directory writable by the web server. */
function cdr_data_dir(): string
{
    return getenv('CDRVIEWER_DATA_DIR') ?: cdr_setting_path('data_dir', dirname(__DIR__) . '/data');
}

/** The same byte limit is enforced for reading and writing JSON stores. */
const CDR_JSON_MAX_BYTES = 1048576;

/** Stored roles may be missing in older files; an unknown value never grants anything. */
function cdr_user_role(array $user): string
{
    $role = $user['role'] ?? 'operator';
    return is_string($role) && isset(CDR_ROLES[$role]) ? $role : 'operator';
}

/** Listening and whispering reach a live conversation, so they are limited to administrators and shift leads. */
function cdr_user_can_monitor(?array $user): bool
{
    if (!is_array($user)) {
        return false;
    }
    $role = cdr_user_role($user);
    return !empty($user['admin']) || $role === 'supervisor' || $role === 'admin';
}

function cdr_locked(string $name, callable $work): mixed
{
    $lock = @fopen(cdr_data_dir() . "/.$name.lock", 'c');
    if ($lock === false || !@flock($lock, LOCK_EX)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        throw new RuntimeException('Data store is unavailable');
    }
    try {
        return $work();
    } finally {
        @flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function cdr_json_read(string $name): array
{
    $file = cdr_data_dir() . "/$name.json";
    if (!is_file($file)) {
        return [];
    }
    $body = file_get_contents($file, false, null, 0, CDR_JSON_MAX_BYTES + 1);
    if ($body === false || strlen($body) > CDR_JSON_MAX_BYTES) {
        throw new RuntimeException("Unreadable $name store");
    }
    $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException("Invalid $name store");
    }
    return $data;
}

function cdr_json_write(string $name, array $data): void
{
    $dir = cdr_data_dir();
    $temporary = tempnam($dir, ".$name-");
    if ($temporary === false) {
        throw new RuntimeException("Cannot write $name store");
    }
    try {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR) . "\n";
        if (strlen($body) > CDR_JSON_MAX_BYTES) {
            throw new RuntimeException("Cannot write $name store: too large");
        }
        if (file_put_contents($temporary, $body) === false || !chmod($temporary, 0660)
            || !rename($temporary, "$dir/$name.json")) {
            throw new RuntimeException("Cannot write $name store");
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function cdr_users(): array
{
    $users = cdr_json_read('operators')['users'] ?? [];
    // PHP turns numeric logins such as "1001" into integer keys; compare them as strings.
    foreach ($users as $login => $user) {
        if (!preg_match('/^[a-z0-9._-]{3,32}$/D', (string) $login) || !is_array($user) || !is_string($user['hash'] ?? null)
            || !is_string($user['token'] ?? null) || !is_string($user['name'] ?? null)
            || !is_string($user['extension'] ?? null)
            || (isset($user['role']) && (!is_string($user['role']) || !isset(CDR_ROLES[$user['role']])))) {
            throw new RuntimeException('Invalid operator record');
        }
    }
    return $users;
}

function cdr_users_update(callable $change): mixed
{
    return cdr_locked('operators', function () use ($change) {
        $users = cdr_users();
        $result = $change($users);
        cdr_json_write('operators', ['users' => $users]);
        return $result;
    });
}

function cdr_public_user(string $login, array $user): array
{
    // The built-in "admin" account stays an administrator even in older stores without a role field.
    $role = $login === 'admin' ? 'admin' : cdr_user_role($user);
    return ['login' => $login, 'name' => $user['name'], 'extension' => $user['extension'],
        'admin' => $role === 'admin', 'role' => $role,
        'canMonitor' => $role === 'admin' || $role === 'supervisor'];
}

function cdr_password_hash(mixed $password): string
{
    if (!is_string($password) || !preg_match('/^.{4,}$/suD', $password) || strlen($password) > 200) {
        throw new DomainException('Пароль: от 4 до 200 символов');
    }
    return password_hash($password, PASSWORD_DEFAULT);
}

/** Local recovery only; no HTTP action exposes this operation. */
function cdr_admin_password_reset(string $password): void
{
    $hash = cdr_password_hash($password);
    cdr_users_update(function (array &$users) use ($hash) {
        if (!isset($users['admin'])) {
            throw new DomainException('Администратор ещё не создан');
        }
        $users['admin']['hash'] = $hash;
        $users['admin']['token'] = bin2hex(random_bytes(16));
    });
}

function cdr_setup_admin(mixed $password): void
{
    $hash = cdr_password_hash($password);
    cdr_users_update(function (array &$users) use ($hash) {
        if ($users) {
            throw new DomainException('Администратор уже создан');
        }
        $users['admin'] = ['name' => 'Администратор', 'extension' => '', 'role' => 'admin',
            'hash' => $hash, 'token' => bin2hex(random_bytes(16))];
    });
}

/** Admin-only create or update. One extension may belong to one account. */
function cdr_user_save(array $input, ?array $extensions): array
{
    $login = strtolower(is_string($input['login'] ?? null) ? trim($input['login']) : '');
    $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
    $extension = is_string($input['extension'] ?? null) ? $input['extension'] : '';
    $create = ($input['create'] ?? false) === true;
    if (!preg_match('/^[a-z0-9._-]{3,32}$/D', $login)) {
        throw new DomainException('Логин: от 3 до 32 латинских букв, цифр и знаков . _ -');
    }
    if (!preg_match('/^[^\x00-\x1F\x7F]{1,80}$/uD', $name)) {
        throw new DomainException('Название: от 1 до 80 символов');
    }
    if ($extension !== '' && (!preg_match('/^\d{2,5}$/D', $extension)
        || ($extensions !== null && !in_array($extension, $extensions, true)))) {
        throw new DomainException('Номер не найден среди PJSIP-абонентов Asterisk');
    }
    $password = $input['password'] ?? '';
    $hash = $create || $password !== '' ? cdr_password_hash($password) : null;
    // An omitted role keeps the stored one, so older forms cannot silently demote a shift lead.
    $role = is_string($input['role'] ?? null) ? $input['role'] : null;
    if ($role !== null && !isset(CDR_ROLES[$role])) {
        throw new DomainException('Неизвестная роль');
    }
    // The built-in administrator cannot be demoted through the cabinets table.
    if ($login === 'admin') {
        $role = 'admin';
    }
    return cdr_users_update(function (array &$users) use ($login, $name, $extension, $create, $hash, $role) {
        if ($create === isset($users[$login])) {
            throw new DomainException($create ? 'Такой логин уже есть' : 'Кабинет не найден');
        }
        foreach ($users as $other => $user) {
            $other = (string) $other;
            if ($other !== $login && $extension !== '' && $user['extension'] === $extension) {
                throw new DomainException("Номер $extension уже привязан к кабинету $other");
            }
        }
        $user = $users[$login] ?? ['token' => bin2hex(random_bytes(16))];
        $user['name'] = $name;
        $user['extension'] = $extension;
        $user['role'] = $role ?? cdr_user_role($user);
        if ($hash !== null) {
            $user['hash'] = $hash;
            // A new password ends existing sessions of that account.
            $user['token'] = bin2hex(random_bytes(16));
        }
        $users[$login] = $user;
        ksort($users, SORT_STRING);
        return cdr_public_user($login, $user);
    });
}

function cdr_user_delete(mixed $login): void
{
    if (!is_string($login) || $login === 'admin') {
        throw new DomainException('Кабинет администратора удалить нельзя');
    }
    cdr_users_update(function (array &$users) use ($login) {
        if (!isset($users[$login])) {
            throw new DomainException('Кабинет не найден');
        }
        unset($users[$login]);
    });
}

function cdr_authenticate(mixed $login, mixed $password): ?string
{
    if (!is_string($login) || !is_string($password) || strlen($password) > 200) {
        return null;
    }
    $login = strtolower(trim($login));
    $user = cdr_users()[$login] ?? null;
    // Unknown logins still pay for a hash check so timing does not reveal them.
    $valid = password_verify($password, $user['hash'] ?? '$2y$10$1iBF1MX/ZcG.FKZ/.8N4t.x0SlUFvrJY4A54xkPwlh5LdGY3F2SXq');
    return $user && $valid ? $login : null;
}

/** At most 10 failed logins per client address within 15 minutes. */
function cdr_login_throttle(string $address, ?bool $success = null): bool
{
    return cdr_locked('throttle', function () use ($address, $success) {
        $key = hash('sha256', $address);
        $now = time();
        $attempts = array_filter(cdr_json_read('login-attempts'),
            fn($item) => is_array($item) && ($item['since'] ?? 0) > $now - 900);
        if ($success === null) {
            return ($attempts[$key]['count'] ?? 0) < 10;
        }
        if ($success) {
            unset($attempts[$key]);
        } else {
            $attempts[$key] = ['count' => ($attempts[$key]['count'] ?? 0) + 1, 'since' => $attempts[$key]['since'] ?? $now];
        }
        cdr_json_write('login-attempts', $attempts);
        return true;
    });
}

function cdr_session_start(): void
{
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', '43200');
    session_name('cdrviewer_session');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true,
        'samesite' => 'Strict']);
    session_start();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

/** Releases the session file lock after the user is read, so slow read-only requests do not block other tabs. */
function cdr_session_release(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function cdr_session_user(): ?array
{
    $login = $_SESSION['login'] ?? null;
    if (!is_string($login)) {
        return null;
    }
    $user = cdr_users()[$login] ?? null;
    if (!$user || !hash_equals($user['token'], (string) ($_SESSION['token'] ?? ''))
        || time() - (int) ($_SESSION['seen'] ?? 0) > 43200) {
        unset($_SESSION['login'], $_SESSION['token'], $_SESSION['seen']);
        return null;
    }
    $_SESSION['seen'] = time();
    return cdr_public_user($login, $user);
}

function cdr_session_login(string $login): void
{
    session_regenerate_id(true);
    $_SESSION['login'] = $login;
    $_SESSION['token'] = cdr_users()[$login]['token'];
    $_SESSION['seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
