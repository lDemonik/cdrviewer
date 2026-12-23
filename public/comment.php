<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/access.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    cdr_json(405, ['error' => 'Метод не поддерживается']);
}
$user = cdr_access_guard('calls');
$scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
$origin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '');
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin
    || ($_SERVER['HTTP_X_CDRVIEWER'] ?? '') !== '1'
    || !preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
    cdr_json(403, ['error' => 'Недопустимый источник запроса']);
}
try {
    $context = cdr_access_context_for_user(is_array($user) ? $user : null);
} catch (Throwable $error) {
    error_log('cdrviewer access: ' . $error->getMessage());
    cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
}
$scope = $context['scope'];
$personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
if ($personal) {
    $csrf = $_SESSION['csrf'] ?? '';
    if ($csrf === '' || !hash_equals($csrf, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
        cdr_json(403, ['error' => 'Обновите страницу и повторите сохранение']);
    }
}
if (($scope['isDenied'] ?? false) || ($personal && ($scope['mode'] ?? 'none') === 'none')) {
    cdr_json(403, ['error' => 'Журнал звонков недоступен']);
}
if (empty($scope['canEditComments'])) {
    cdr_json(403, ['error' => 'Изменение комментариев недоступно']);
}
$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || strlen($raw) > 4096) {
    cdr_json(413, ['error' => 'Слишком большой запрос']);
}
$data = json_decode($raw, true);
if (!is_array($data) || !is_int($data['id'] ?? null) || $data['id'] < 1
    || !is_string($data['comment'] ?? null)
    || !preg_match('/^[^\x00-\x1F\x7F]{0,255}$/uD', $data['comment'])) {
    cdr_json(400, ['error' => 'Комментарий: не более 255 символов, без переносов строк']);
}
try {
    $pdo = cdr_pdo();
    $pdo->beginTransaction();
    $group = cdr_call_group_by_row($pdo, (int) $data['id'], true);
    if ($group === null) {
        $pdo->rollBack();
        cdr_json(404, ['error' => 'Звонок не найден']);
    }
    if (!cdr_call_allowed($scope, $group['call']) || !cdr_call_all_participants_allowed($scope, $group['call'])) {
        $pdo->rollBack();
        cdr_json(404, ['error' => 'Звонок не найден']);
    }
    $update = $pdo->prepare("UPDATE cdr SET userfield = ? WHERE {$group['where']}");
    $update->execute([$data['comment'], ...$group['params']]);
    $pdo->commit();
    cdr_json(200, ['comment' => $data['comment']]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('cdrviewer comment: ' . $error->getMessage());
    cdr_json(500, ['error' => 'Не удалось сохранить комментарий']);
}
