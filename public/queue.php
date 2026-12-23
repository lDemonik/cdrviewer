<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/cdr.php';
require_once dirname(__DIR__) . '/src/ami.php';
require_once dirname(__DIR__) . '/src/extensions.php';
require_once dirname(__DIR__) . '/src/departments.php';
require_once dirname(__DIR__) . '/src/access.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    cdr_json(405, ['error' => 'Метод не поддерживается']);
}
$section = '';
if ($_GET) {
    if (array_keys($_GET) !== ['section'] || !in_array($_GET['section'] ?? '', ['monitoring', 'directory'], true)) {
        cdr_json(400, ['error' => 'Параметры не поддерживаются']);
    }
    $section = (string) $_GET['section'];
}
try {
    $store = cdr_operators_store();
    $policy = cdr_access_policy_state($store);
} catch (Throwable $error) {
    error_log('cdrviewer access: ' . $error->getMessage());
    cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
}
$personal = ($policy['mode'] ?? 'standard') === 'personal';
$scope = cdr_journal_scope_all();
if ($personal) {
    $user = cdr_access_session_user();
    try {
        $context = cdr_access_context_for_user($user);
    } catch (Throwable $error) {
        error_log('cdrviewer access: ' . $error->getMessage());
        cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
    }
    $scope = $context['scope'];
    $canMonitoring = $user !== null && ($scope['mode'] ?? 'none') !== 'none' && !empty($context['views']['monitoring']);
    $canDirectory = !empty($context['views']['directory']);
} else {
    $user = null;
    $needsMonitoring = cdr_access_requires('monitoring');
    $needsDirectory = cdr_access_requires('directory');
    $user = ($needsMonitoring || $needsDirectory) ? cdr_access_session_user() : null;
    $canMonitoring = !$needsMonitoring || $user !== null;
    $canDirectory = !$needsDirectory || $user !== null;
    if ($user !== null) {
        try {
            $context = cdr_access_context_for_user($user);
            $scope = $context['scope'];
        } catch (Throwable) {
            $scope = cdr_journal_scope_all();
        }
    }
}
if ($section === 'monitoring') {
    if (!$canMonitoring) {
        cdr_json($personal ? ($user === null ? 401 : 403) : 401, ['error' => 'Раздел доступен после входа']);
    }
    $mode = 'monitoring';
} elseif ($section === 'directory') {
    if (!$canDirectory) {
        cdr_json(401, ['error' => 'Раздел доступен после входа']);
    }
    $mode = 'directory';
} else {
    if (!$canMonitoring && !$canDirectory) {
        cdr_json($personal ? ($user === null ? 401 : 403) : 401, ['error' => 'Раздел доступен после входа']);
    }
    $mode = $canMonitoring && $canDirectory ? 'both' : ($canMonitoring ? 'monitoring' : 'directory');
}

if ($mode === 'directory') {
    try {
        $internal = cdr_extensions_snapshot();
        $extensions = cdr_extensions_departments($internal['extensions']);
        $callable = array_fill_keys(is_array($internal['callbackExtensions'] ?? null) ? $internal['callbackExtensions'] : [], true);
        foreach ($extensions as &$item) {
            $item['dialable'] = isset($callable[(string) ($item['extension'] ?? '')]);
            if ($personal) {
                $allowed = $user !== null && cdr_scope_allows_extension($scope, (string) ($item['extension'] ?? ''));
                if (!$allowed) {
                    $item['online'] = null;
                    $item['channelStatus'] = null;
                    $item['statusVisible'] = false;
                } else {
                    $item['statusVisible'] = true;
                }
            }
        }
        unset($item);
        $result = [
            'extensions' => $extensions,
            'extensionsUpdatedAt' => $internal['updatedAt'],
            'extensionsStale' => $internal['stale'],
            'departments' => cdr_departments(),
        ];
        cdr_json(200, $result);
    } catch (Throwable $error) {
        error_log('cdrviewer directory: extensions snapshot unavailable');
        cdr_json(503, ['extensionsError' => 'Нет свежих данных о внутренних абонентах']);
    }
}

try {
    $queue = cdr_queue_snapshot();
} catch (Throwable $error) {
    error_log('cdrviewer queue: AMI snapshot unavailable');
    $queue = ['queues' => null, 'error' => 'Нет связи с очередью АТС'];
}
try {
    $internal = cdr_extensions_snapshot();
    $queue['extensions'] = $internal['extensions'];
    $queue['extensionsUpdatedAt'] = $internal['updatedAt'];
    $queue['extensionsStale'] = $internal['stale'];
    if (is_array($queue['queues'])) {
        $queue['queues'] = cdr_queue_names($queue['queues'], $internal['extensions']);
    }
    if ($mode === 'both') {
        // Departments are structured by administrators, never derived from queue membership.
        $queue['extensions'] = cdr_extensions_departments($internal['extensions']);
        $queue['departments'] = cdr_departments();
    }
} catch (Throwable $error) {
    $queue['extensionsError'] = 'Нет свежих данных о внутренних абонентах';
}
if ($personal) {
    if (is_array($queue['queues'])) {
        $queue['queues'] = cdr_scope_filter_queues($queue['queues'], $scope);
    }
    if (is_array($queue['extensions'] ?? null)) {
        if (!empty($scope['isAll']) || !empty($scope['isAdmin'])) {
            // Full scope keeps the snapshot intact.
        } else {
            $filteredExtensions = [];
            foreach ($queue['extensions'] as $item) {
                $allowed = cdr_scope_allows_extension($scope, (string) ($item['extension'] ?? ''));
                if (!$allowed && $mode === 'monitoring') continue;
                if (!$allowed) {
                    $item['online'] = null;
                    $item['channelStatus'] = null;
                    $item['statusVisible'] = false;
                } else {
                    $item['statusVisible'] = true;
                }
                $filteredExtensions[] = $item;
            }
            $queue['extensions'] = $filteredExtensions;
        }
    }
}
if (is_array($queue['queues'])) {
    $queue['queues'] = cdr_queues_public($queue['queues']);
}
cdr_json(is_array($queue['queues']) || isset($queue['extensions']) ? 200 : 503, $queue);
