<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/ami.php';
require dirname(__DIR__) . '/src/extensions.php';
require dirname(__DIR__) . '/src/auth.php';
require dirname(__DIR__) . '/src/access.php';
require dirname(__DIR__) . '/src/departments.php';
require dirname(__DIR__) . '/src/monitor.php';
require_once dirname(__DIR__) . '/src/callback.php';
require dirname(__DIR__) . '/src/filter_templates.php';
require_once dirname(__DIR__) . '/src/maintenance.php';
require_once dirname(__DIR__) . '/src/backup.php';
require_once dirname(__DIR__) . '/src/release.php';

function cabinet_account(?array $user): array
{
    return ['setupRequired' => !cdr_users(), 'user' => $user, 'csrf' => $_SESSION['csrf'],
        'access' => cdr_access_settings()];
}

/** Live states and names discovered from Asterisk; null when AMI is unavailable. */
function cabinet_extensions(): ?array
{
    try {
        return cdr_extensions_snapshot()['extensions'];
    } catch (Throwable) {
        return null;
    }
}

try {
    cdr_session_start();
    $user = cdr_session_user();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'GET') {
        if (!$_GET) {
            $account = cabinet_account($user);
            cdr_session_release();
            cdr_json(200, $account);
        }
        if ($_GET === ['templates' => '1']) {
            cdr_access_guard('calls');
            cdr_session_release();
            cdr_json(200, ['templates' => cdr_filter_templates($user['login'] ?? null)]);
        }
        if (($_GET['stats'] ?? null) === '1') {
            if (!$user) {
                cdr_json(401, ['error' => 'Войдите в личный кабинет']);
            }
            if ($user['extension'] === '') {
                cdr_json(409, ['error' => 'К кабинету не привязан внутренний номер']);
            }
            cdr_session_release();
            $from = cdr_date($_GET['from'] ?? null);
            $to = cdr_date($_GET['to'] ?? null);
            if (!$from || !$to || $from > $to || $from->diff($to)->days > 366) {
                cdr_json(400, ['error' => 'Некорректный период']);
            }
            $end = $to->modify('+1 day');
            cdr_json(200, [
                'user' => $user,
                'extension' => $user['extension'],
                'period' => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
                'summary' => cdr_employee_analytics($from, $end, $user['extension']),
            ]);
        }
        if ($_GET !== ['data' => '1']) {
            cdr_json(400, ['error' => 'Параметры не поддерживаются']);
        }
        if (!$user) {
            cdr_json(401, ['error' => 'Войдите в личный кабинет']);
        }
        $csrf = $_SESSION['csrf'] ?? '';
        cdr_session_release();
        $extensions = cabinet_extensions();
        $result = ['user' => $user, 'csrf' => $csrf, 'member' => null, 'queues' => null];
        try {
            $snapshot = cdr_queue_snapshot();
            $result['queues'] = $extensions ? cdr_queue_names($snapshot['queues'], $extensions) : $snapshot['queues'];
            $result['updatedAt'] = $snapshot['updatedAt'];
            foreach ($result['queues'] as $queue) {
                foreach ($queue['members'] as $member) {
                    if ($user['extension'] !== '' && $member['extension'] === $user['extension']) {
                        $result['member'] = $member;
                    }
                }
            }
        } catch (Throwable $error) {
            error_log('cdrviewer cabinet queue: ' . $error->getMessage());
            $result['queueError'] = 'Нет связи с очередью АТС';
        }
        if ($result['queues'] !== null) {
            // The cabinet must never disclose queues or members that do not contain the signed-in extension.
            $result['queues'] = cdr_queues_for_extension($result['queues'], $user['extension'] ?? '');
            $result['queues'] = cdr_queues_public($result['queues']);
            $result['member'] = $result['member'] ? cdr_queues_public([['members' => [$result['member']]]])[0]['members'][0] : null;
        }
        if ($user['admin']) {
            $result['users'] = array_map(fn($login, $item) => cdr_public_user((string) $login, $item),
                array_keys(cdr_users()), cdr_users());
            $result['extensions'] = cdr_extensions_departments($extensions ?? []);
            $result['departments'] = cdr_departments();
            $result['access'] = cdr_access_settings();
        }
        cdr_json(200, $result);
    }
    if ($method !== 'POST') {
        header('Allow: GET, POST');
        cdr_json(405, ['error' => 'Метод не поддерживается']);
    }
    // Same-origin JSON, a custom header and a session token: forms from other sites cannot post here.
    $scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
    if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '')
        || ($_SERVER['HTTP_X_CDRVIEWER'] ?? '') !== '1'
        || !hash_equals($_SESSION['csrf'], (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))
        || !preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
        cdr_json(403, ['error' => 'Недопустимый источник запроса. Обновите страницу']);
    }
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    $data = $raw !== false && strlen($raw) <= 4096 ? json_decode($raw, true) : null;
    if (!is_array($data) || !is_string($data['action'] ?? null)) {
        cdr_json(400, ['error' => 'Некорректный запрос']);
    }
    $action = $data['action'];
    if ($action === 'setup') {
        cdr_setup_admin($data['password'] ?? null);
        cdr_session_login('admin');
        cdr_json(200, cabinet_account(cdr_session_user()));
    }
    if ($action === 'login') {
        $address = $_SERVER['REMOTE_ADDR'] ?? '';
        if (!cdr_login_throttle($address)) {
            cdr_json(429, ['error' => 'Слишком много попыток входа. Повторите через 15 минут']);
        }
        $login = cdr_authenticate($data['login'] ?? null, $data['password'] ?? null);
        cdr_login_throttle($address, $login !== null);
        if ($login === null) {
            cdr_json(401, ['error' => 'Неверный логин или пароль']);
        }
        cdr_session_login($login);
        cdr_json(200, cabinet_account(cdr_session_user()));
    }
    if ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        cdr_json(200, cabinet_account(null));
    }
    if (!$user) {
        cdr_json(401, ['error' => 'Войдите в личный кабинет']);
    }
    // CSRF and the user are already checked; do not keep the session locked during AMI/database work.
    cdr_session_release();
    if ($action === 'pause') {
        if (!is_bool($data['paused'] ?? null)) {
            cdr_json(400, ['error' => 'Некорректный запрос']);
        }
        if ($user['extension'] === '') {
            cdr_json(409, ['error' => 'К кабинету не привязан внутренний номер']);
        }
        // Only the extension stored for this account is ever sent to Asterisk.
        cdr_queue_pause($user['extension'], $data['paused']);
        cdr_json(200, ['paused' => $data['paused']]);
    }
    if ($action === 'saveFilterTemplate') {
        $template = cdr_filter_template_save($user['login'], $data['name'] ?? null, $data['filters'] ?? null);
        cdr_json(200, ['template' => $template]);
    }
    if ($action === 'monitor') {
        // Shift leads only; the target must be a queue member who is talking right now.
        if (!cdr_user_can_monitor($user)) {
            cdr_json(403, ['error' => 'Прослушивание доступно только руководителю смены']);
        }
        if (!cdr_monitor_throttle($user['login'])) {
            cdr_json(429, ['error' => 'Слишком часто. Подождите пару секунд']);
        }
        $started = cdr_monitor_start($user, (string) ($data['extension'] ?? ''), (string) ($data['mode'] ?? ''));
        cdr_json(200, $started);
    }
    if ($action === 'callExtension') {
        if (array_diff(array_keys($data), ['action', 'extension'])) {
            cdr_json(400, ['error' => 'Некорректные параметры вызова']);
        }
        cdr_json(202, cdr_callback_start($user, $data['extension'] ?? null));
    }
    if ($action === 'deleteFilterTemplate') {
        cdr_filter_template_delete($user['login'], $data['id'] ?? null);
        cdr_json(200, ['deleted' => true]);
    }
    if (!$user['admin']) {
        cdr_json(403, ['error' => 'Доступно только администратору']);
    }
    if ($action === 'backupList') {
        cdr_maintenance_throttle('backup_list', $user['login']);
        cdr_json(200, cdr_backup_list());
    }
    if ($action === 'backupCreate') {
        cdr_maintenance_throttle('backup_create', $user['login']);
        cdr_json(200, cdr_backup_create());
    }
    if ($action === 'backupDownload') {
        cdr_maintenance_throttle('backup_download', $user['login']);
        $archive = cdr_backup_temporary();
        cdr_backup_stream_temporary($archive);
    }
    if ($action === 'backupDownloadSaved') {
        cdr_maintenance_throttle('backup_download', $user['login']);
        $opened = cdr_backup_open_saved($data['name'] ?? null);
        cdr_backup_stream_handle($opened['handle'], $opened['name'], $opened['size']);
    }
    if ($action === 'backupDelete') {
        cdr_maintenance_throttle('backup_delete', $user['login']);
        cdr_json(200, cdr_backup_delete($data['name'] ?? null));
    }
    if ($action === 'checkVersion') {
        cdr_maintenance_throttle('version_check', $user['login']);
        cdr_json(200, cdr_release_check());
    }
    if ($action === 'saveUser') {
        $extensions = cabinet_extensions();
        if ($extensions === null) {
            cdr_json(503, ['error' => 'Список абонентов Asterisk временно недоступен']);
        }
        $saved = cdr_user_save($data, array_column($extensions, 'extension'));
        cdr_json(200, ['user' => $saved]);
    }
    if ($action === 'deleteUser') {
        cdr_user_delete($data['login'] ?? null);
        cdr_json(200, ['deleted' => true]);
    }
    if ($action === 'saveDepartment') {
        $department = cdr_department_save(is_array($data['department'] ?? null) ? $data['department'] : []);
        cdr_json(200, ['department' => $department, 'departments' => cdr_departments()]);
    }
    if ($action === 'deleteDepartment') {
        cdr_department_delete(is_string($data['id'] ?? null) ? trim($data['id']) : '');
        cdr_json(200, ['deleted' => true, 'departments' => cdr_departments()]);
    }
    if ($action === 'saveAccess') {
        $access = cdr_access_save($data['sections'] ?? null);
        cdr_json(200, ['access' => $access]);
    }
    if ($action === 'assignDepartment') {
        $extensions = cabinet_extensions();
        if ($extensions === null) {
            cdr_json(503, ['error' => 'Список абонентов Asterisk временно недоступен']);
        }
        cdr_department_assign(
            (string) ($data['extension'] ?? ''),
            $data['departmentId'] ?? '',
            array_column($extensions, 'extension')
        );
        cdr_json(200, ['assigned' => true, 'departments' => cdr_departments()]);
    }
    cdr_json(400, ['error' => 'Неизвестное действие']);
} catch (CdrMaintenanceException $error) {
    if ($error->retryAfter() !== null) {
        header('Retry-After: ' . $error->retryAfter());
    }
    cdr_json($error->status(), ['error' => $error->getMessage(), 'code' => $error->errorCode()]);
} catch (CdrCallbackException $error) {
    if ($error->retryAfter() !== null) {
        header('Retry-After: ' . $error->retryAfter());
    }
    cdr_json($error->status(), ['error' => $error->getMessage(), 'code' => $error->errorCode()]);
} catch (DomainException $error) {
    cdr_json(422, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('cdrviewer cabinet: ' . $error->getMessage());
    cdr_json(503, ['error' => 'Личный кабинет временно недоступен']);
}
