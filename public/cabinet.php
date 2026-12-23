<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/cdr.php';
require_once dirname(__DIR__) . '/src/ami.php';
require_once dirname(__DIR__) . '/src/extensions.php';
require_once dirname(__DIR__) . '/src/auth.php';
require_once dirname(__DIR__) . '/src/access.php';
require_once dirname(__DIR__) . '/src/departments.php';
require_once dirname(__DIR__) . '/src/monitor.php';
require_once dirname(__DIR__) . '/src/callback.php';
require_once dirname(__DIR__) . '/src/filter_templates.php';
require_once dirname(__DIR__) . '/src/maintenance.php';
require_once dirname(__DIR__) . '/src/backup.php';
require_once dirname(__DIR__) . '/src/release.php';

function cabinet_user_profile(array $context): ?array
{
    $user = $context['user'];
    if (!is_array($user)) return null;
    $scope = $context['scope'];
    $personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
    $label = CDR_JOURNAL_MODES['all'];
    if ($personal && empty($user['admin'])) {
        $parsed = cdr_journal_access_parse($context['storedUser']['journalAccess'] ?? null,
            (string) ($user['extension'] ?? ''));
        $label = $parsed['ok'] ? cdr_journal_access_label($parsed['access'], cdr_departments()) : 'Ошибка настройки';
    }
    $user['journal'] = [
        'policyMode' => $personal ? 'personal' : 'standard',
        'mode' => (string) ($scope['mode'] ?? 'all'),
        'label' => $label,
        'revision' => (string) ($scope['revision'] ?? ''),
        'canView' => !empty($context['views']['calls']),
        'canViewAnalytics' => !empty($context['views']['analytics']),
        'canViewMonitoring' => !empty($context['views']['monitoring']),
        'canListen' => !empty($scope['canListen']),
        'canDownload' => !empty($scope['canDownload']),
        'canReadComments' => !empty($scope['canReadComments']),
        'canEditComments' => !empty($scope['canEditComments']),
        'canExport' => !empty($scope['canExport']),
    ];
    return $user;
}

function cabinet_access_map(array $context): array
{
    $map = [];
    foreach (array_keys(CDR_ACCESS_SECTIONS) as $section) {
        $map[$section] = (bool) ($context['sections'][$section] ?? false);
    }
    return $map;
}

function cabinet_account(?array $user): array
{
    $context = cdr_access_context_for_user($user);
    $effective = ($context['policy']['mode'] ?? 'standard') === 'personal';
    return ['setupRequired' => !cdr_users() && !cdr_access_policy_marker(), 'user' => cabinet_user_profile($context), 'csrf' => $_SESSION['csrf'],
        'access' => $context['sections']];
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

/** Returns the stable account id, assigning one to older accounts before the first template save. */
function cabinet_template_owner(array $user): string
{
    $login = (string) ($user['login'] ?? '');
    if ($login === '') return '';
    $store = cdr_operators_store();
    $current = $store['users'][$login] ?? null;
    if (is_array($current) && is_string($current['accountId'] ?? null) && $current['accountId'] !== '') {
        return $current['accountId'];
    }
    return cdr_operators_store_update(function (array &$store) use ($login): string {
        if (!isset($store['users'][$login]) || !is_array($store['users'][$login])) {
            throw new DomainException('Кабинет не найден');
        }
        $id = $store['users'][$login]['accountId'] ?? '';
        if (!is_string($id) || $id === '') {
            $id = cdr_account_id_new();
            $store['users'][$login]['accountId'] = $id;
        }
        return $id;
    });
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
            try {
                $context = cdr_access_context_for_user($user);
            } catch (Throwable $error) {
                error_log('cdrviewer access: ' . $error->getMessage());
                cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
            }
            $personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
            $scope = $context['scope'];
            if ($personal && (($scope['isDenied'] ?? false) || ($scope['mode'] ?? 'none') === 'none')) {
                cdr_json(403, ['error' => 'Журнал звонков недоступен']);
            }
            $ownerId = (string) ($context['storedUser']['accountId'] ?? '');
            $limited = $personal && empty($scope['isAll']) && empty($scope['isAdmin']);
            $templates = cdr_filter_templates($user['login'] ?? null, $ownerId !== '' ? $ownerId : null, $limited);
            $templates = array_values(array_filter($templates,
                static fn($item) => cdr_filter_template_scope_allowed($item['filters'] ?? [], $scope)));
            cdr_json(200, ['templates' => $templates]);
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
        try {
            $context = cdr_access_context_for_user($user);
        } catch (Throwable $error) {
            error_log('cdrviewer access: ' . $error->getMessage());
            cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
        }
        $personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
        $scope = $context['scope'];
        $extensions = cabinet_extensions();
        $result = ['user' => cabinet_user_profile($context), 'csrf' => $csrf, 'member' => null, 'queues' => null];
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
            if ($personal) {
                $result['queues'] = cdr_scope_filter_queues($result['queues'], $scope, [$user['extension'] ?? '']);
            }
            $result['queues'] = cdr_queues_public($result['queues']);
            $result['member'] = $result['member'] ? cdr_queues_public([['members' => [$result['member']]]])[0]['members'][0] : null;
        }
        if ($user['admin']) {
            $allUsers = cdr_users();
            $departments = cdr_departments();
            $result['users'] = array_map(fn($login, $item) => cdr_admin_user((string) $login, $item, $departments),
                array_keys($allUsers), $allUsers);
            $extensionList = cdr_extensions_departments($extensions ?? []);
            $knownExtensions = array_fill_keys(array_column($extensionList, 'extension'), true);
            foreach ($allUsers as $item) {
                $bound = (string) ($item['extension'] ?? '');
                if ($bound !== '' && !isset($knownExtensions[$bound])) {
                    $extensionList[] = ['extension' => $bound, 'name' => 'номер сохранён', 'departmentId' => ''];
                    $knownExtensions[$bound] = true;
                }
            }
            $result['extensions'] = $extensionList;
            $result['departments'] = $departments;
            $result['access'] = $context['sections'];
            $result['configuredAccess'] = cdr_access_settings();
            $result['journalPolicy'] = $context['policy'];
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
        if (cdr_access_policy_marker() && !cdr_users()) {
            cdr_json(503, ['error' => 'Хранилище пользователей отсутствует после активации персональных прав. Восстановите operators.json из резервной копии']);
        }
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
    try {
        $context = cdr_access_context_for_user($user);
    } catch (Throwable $error) {
        error_log('cdrviewer access: ' . $error->getMessage());
        cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
    }
    $personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
    $scope = $context['scope'];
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
        if ($personal && (($scope['isDenied'] ?? false) || ($scope['mode'] ?? 'none') === 'none')) {
            cdr_json(403, ['error' => 'Журнал звонков недоступен']);
        }
        $isPublic = false;
        if (array_key_exists('isPublic', $data)) {
            if (!is_bool($data['isPublic'])) cdr_json(400, ['error' => 'Некорректный флаг публикации']);
            $isPublic = $data['isPublic'];
        }
        $normalizedFilters = cdr_filter_template_filters($data['filters'] ?? null);
        if (!cdr_filter_template_scope_allowed($normalizedFilters, $scope)) {
            cdr_json(403, ['error' => 'Условия шаблона недоступны для вашего доступа']);
        }
        $ownerId = cabinet_template_owner($user);
        $template = cdr_filter_template_save($user['login'], $data['name'] ?? null, $normalizedFilters,
            $ownerId !== '' ? $ownerId : null, $isPublic);
        cdr_json(200, ['template' => $template]);
    }
    if ($action === 'monitor') {
        // Shift leads only; the target must be a queue member who is talking right now.
        if (!cdr_user_can_monitor($user)) {
            cdr_json(403, ['error' => 'Прослушивание доступно только руководителю смены']);
        }
        if ($personal && (($scope['isDenied'] ?? false) || ($scope['mode'] ?? 'none') === 'none' || empty($scope['canListen']))) {
            cdr_json(403, ['error' => 'Прослушивание недоступно']);
        }
        $monitorTarget = (string) ($data['extension'] ?? '');
        if ($personal && $monitorTarget !== '' && !cdr_scope_allows_extension($scope, $monitorTarget)) {
            cdr_json(404, ['error' => 'Сотрудник недоступен']);
        }
        if (!cdr_monitor_throttle($user['login'])) {
            cdr_json(429, ['error' => 'Слишком часто. Подождите пару секунд']);
        }
        $started = cdr_monitor_start($user, (string) ($data['extension'] ?? ''), (string) ($data['mode'] ?? ''), $scope);
        cdr_json(200, $started);
    }
    if ($action === 'callExtension') {
        if (array_diff(array_keys($data), ['action', 'extension'])) {
            cdr_json(400, ['error' => 'Некорректные параметры вызова']);
        }
        cdr_json(202, cdr_callback_start($user, $data['extension'] ?? null));
    }
    if ($action === 'setFilterTemplatePublic') {
        if ($personal && (($scope['isDenied'] ?? false) || ($scope['mode'] ?? 'none') === 'none')) {
            cdr_json(403, ['error' => 'Журнал звонков недоступен']);
        }
        if (array_diff(array_keys($data), ['action', 'id', 'isPublic'])
            || !array_key_exists('isPublic', $data) || !is_bool($data['isPublic']) || !is_string($data['id'] ?? null)) {
            cdr_json(400, ['error' => 'Некорректные параметры публикации шаблона']);
        }
        $ownerId = cabinet_template_owner($user);
        try {
            cdr_filter_template_set_public($user['login'], $data['id'], $data['isPublic'],
                $ownerId !== '' ? $ownerId : null, $scope);
        } catch (CdrFilterTemplateForbiddenException $error) {
            cdr_json(403, ['error' => $error->getMessage()]);
        }
        cdr_json(200, ['id' => $data['id'], 'isPublic' => $data['isPublic']]);
    }
    if ($action === 'deleteFilterTemplate') {
        if ($personal && (($scope['isDenied'] ?? false) || ($scope['mode'] ?? 'none') === 'none')) {
            cdr_json(403, ['error' => 'Журнал звонков недоступен']);
        }
        $ownerId = cabinet_template_owner($user);
        cdr_filter_template_delete($user['login'], $data['id'] ?? null, $ownerId !== '' ? $ownerId : null);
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
        $refresh = $data['refresh'] ?? false;
        if (!is_bool($refresh)) cdr_json(400, ['error' => 'Некорректный параметр проверки версии']);
        cdr_maintenance_throttle('version_check', $user['login']);
        cdr_json(200, cdr_release_check(null, null, null, !$refresh));
    }
    if ($action === 'saveUser') {
        $login = strtolower(is_string($data['login'] ?? null) ? trim($data['login']) : '');
        $newExtension = is_string($data['extension'] ?? null) ? $data['extension'] : '';
        $existingUser = cdr_users()[$login] ?? null;
        $needsAmi = $newExtension !== '' && (!$existingUser || $existingUser['extension'] !== $newExtension);
        $extensionList = null;
        if ($needsAmi) {
            $extensions = cabinet_extensions();
            if ($extensions === null) {
                cdr_json(503, ['error' => 'Список абонентов Asterisk временно недоступен']);
            }
            $extensionList = array_column($extensions, 'extension');
        }
        if (array_key_exists('journalAccess', $data) && ($data['create'] ?? false) !== true
            && !is_int($data['expectedJournalRevision'] ?? null)) {
            cdr_json(400, ['error' => 'Не передана версия настроек доступа']);
        }
        $departmentIds = array_column(cdr_departments(), 'id');
        $saved = cdr_user_save($data, $extensionList, $departmentIds);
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
        $saved = cdr_access_save($data['sections'] ?? null);
        try {
            $fresh = cdr_access_context_for_user($user);
            $effective = $fresh['sections'];
        } catch (Throwable) {
            $effective = $saved;
        }
        cdr_json(200, ['access' => $effective, 'configuredAccess' => $saved]);
    }
    if ($action === 'saveJournalMode') {
        $mode = is_string($data['mode'] ?? null) ? $data['mode'] : '';
        $expected = $data['expectedRevision'] ?? null;
        if (!is_int($expected) || $expected < 0) {
            cdr_json(400, ['error' => 'Некорректная версия настроек режима']);
        }
        try {
            $changed = cdr_access_change_mode($mode, $expected);
        } catch (CdrAccessConflictException $error) {
            cdr_json(409, ['error' => $error->getMessage()]);
        }
        cdr_json(200, ['journalPolicy' => $changed['policy'], 'migratedUsers' => $changed['migratedUsers']]);
    }
    if ($action === 'previewJournalAccess') {
        $extension = is_string($data['extension'] ?? null) ? trim($data['extension']) : '';
        $departments = cdr_departments();
        $departmentIds = array_column($departments, 'id');
        try {
            $access = cdr_journal_access_normalize($data['journalAccess'] ?? null, $extension, $departmentIds);
        } catch (DomainException $error) {
            cdr_json(422, ['error' => $error->getMessage()]);
        }
        $snapshot = cabinet_extensions();
        $snapshotAvailable = $snapshot !== null;
        $extensions = $snapshot ? cdr_extensions_departments($snapshot) : [];
        $store = ['journalPolicy' => ['version' => 1, 'mode' => 'personal', 'revision' => 1], 'users' => []];
        $fakeUser = ['login' => 'preview', 'admin' => false, 'role' => 'operator', 'extension' => $extension];
        $fakeStored = ['extension' => $extension, 'journalAccess' => $access];
        $scope = cdr_journal_scope_for_user($fakeUser, $fakeStored, $store);
        $matched = [];
        foreach ($extensions as $item) {
            $ext = (string) ($item['extension'] ?? '');
            if (cdr_scope_allows_extension($scope, $ext)) {
                $matched[] = ['extension' => $ext, 'name' => (string) ($item['name'] ?? ''),
                    'departmentId' => (string) ($item['departmentId'] ?? '')];
            }
        }
        $warnings = [];
        if (!$matched) $warnings[] = 'Под правило не попадает ни один абонент из текущего списка.';
        if (!$snapshotAvailable) $warnings[] = 'Список абонентов Asterisk временно недоступен; предпросмотр неполный.';
        if (in_array($access['mode'], ['departments', 'combined'], true)) {
            foreach ($access['departmentIds'] as $id) {
                if (!in_array($id, $departmentIds, true)) $warnings[] = 'Выбранный отдел не найден (возможно, удалён).';
                else {
                    $hasMembers = false;
                    foreach ($extensions as $item) {
                        if ((string) ($item['departmentId'] ?? '') === $id) { $hasMembers = true; break; }
                    }
                    if (!$hasMembers) $warnings[] = 'Один из выбранных отделов пуст.';
                }
            }
        }
        $masks = $access['masks'];
        for ($i = 0; $i < count($masks); $i++) {
            for ($j = 0; $j < count($masks); $j++) {
                if ($i === $j) continue;
                $a = $masks[$i]; $b = $masks[$j];
                if (str_ends_with($b, '*') && !str_ends_with($a, '*') && str_starts_with($a, substr($b, 0, -1))) {
                    $warnings[] = "Маска {$a} входит в {$b}.";
                }
            }
        }
        cdr_json(200, ['mode' => $access['mode'], 'label' => cdr_journal_access_label($access, $departments),
            'matchedCount' => count($matched), 'extensions' => $matched,
            'warnings' => array_values(array_unique($warnings)), 'snapshotAvailable' => $snapshotAvailable]);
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
    $status = preg_match('/уже изменен|пересоздан/ui', $error->getMessage()) ? 409 : 422;
    cdr_json($status, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('cdrviewer cabinet: ' . $error->getMessage());
    cdr_json(503, ['error' => 'Личный кабинет временно недоступен']);
}
