<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/access.php';

$user = cdr_access_guard('calls');
$id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(400);
    exit;
}
try {
    $context = cdr_access_context_for_user(is_array($user) ? $user : null);
    $scope = $context['scope'];
    $personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
    if (($scope['isDenied'] ?? false) || ($personal && ($scope['mode'] ?? 'none') === 'none')) {
        http_response_code(403);
        exit;
    }
    if (empty($scope['canListen'])) {
        http_response_code(403);
        exit;
    }
    $pdo = cdr_pdo();
    $group = cdr_call_group_by_row($pdo, (int) $id);
    if ($group === null || !cdr_call_allowed($scope, $group['call'])
        || !cdr_call_all_participants_allowed($scope, $group['call'])) {
        http_response_code(404);
        exit;
    }
    if (isset($_GET['download']) && empty($scope['canDownload'])) {
        http_response_code(403);
        exit;
    }
    $path = null;
    foreach ($group['legs'] as $leg) {
        if ((int) $leg['id'] === (int) $id) {
            $path = cdr_recording_path($leg['recordingfile'], $leg['calldate']);
            break;
        }
    }
    if ($path === null) {
        // The requested row may not hold the file; allow only files belonging to this confirmed group.
        foreach ($group['legs'] as $leg) {
            $candidate = cdr_recording_path($leg['recordingfile'], $leg['calldate']);
            if ($candidate !== null && (int) $leg['id'] === (int) $id) {
                $path = $candidate;
                break;
            }
        }
    }
} catch (Throwable $error) {
    error_log('cdrviewer: ' . $error->getMessage());
    http_response_code(500);
    exit;
}
if ($path === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Запись не найдена');
}
cdr_send_file($path, isset($_GET['download']), $personal);
