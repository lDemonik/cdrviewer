<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/access.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    cdr_json(405, ['error' => 'Метод не поддерживается']);
}
cdr_access_guard('calls');
// JSON plus a custom header prevents cross-site form submissions; no CORS is enabled.
$scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http';
$origin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? '');
if (($_SERVER['HTTP_ORIGIN'] ?? '') !== $origin
    || ($_SERVER['HTTP_X_CDRVIEWER'] ?? '') !== '1'
    || !preg_match('~^application/json(?:\s*;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
    cdr_json(403, ['error' => 'Недопустимый источник запроса']);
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
    $find = $pdo->prepare('SELECT id, linkedid, uniqueid FROM cdr WHERE id = ? FOR UPDATE');
    $find->execute([$data['id']]);
    $row = $find->fetch();
    if (!$row) {
        $pdo->rollBack();
        cdr_json(404, ['error' => 'Звонок не найден']);
    }
    // The journal groups legs by linkedid, then by uniqueid when linkedid is empty.
    if ($row['linkedid'] !== '') {
        $where = 'linkedid = ?';
        $key = $row['linkedid'];
    } elseif ($row['uniqueid'] !== '') {
        $where = "linkedid = '' AND uniqueid = ?";
        $key = $row['uniqueid'];
    } else {
        $where = 'id = ?';
        $key = $row['id'];
    }
    $update = $pdo->prepare("UPDATE cdr SET userfield = ? WHERE $where");
    $update->execute([$data['comment'], $key]);
    $pdo->commit();
    cdr_json(200, ['comment' => $data['comment']]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('cdrviewer comment: ' . $error->getMessage());
    cdr_json(500, ['error' => 'Не удалось сохранить комментарий']);
}
