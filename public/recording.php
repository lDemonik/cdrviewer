<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/access.php';

cdr_access_guard('calls');
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$id || !in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(400);
    exit;
}
try {
    $statement = cdr_pdo()->prepare('SELECT calldate, recordingfile FROM cdr WHERE id = ?');
    $statement->execute([$id]);
    $row = $statement->fetch();
    $path = $row ? cdr_recording_path($row['recordingfile'], $row['calldate']) : null;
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
cdr_send_file($path, isset($_GET['download']));
