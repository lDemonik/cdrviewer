<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/access.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    cdr_json(405, ['error' => 'Метод не поддерживается']);
}
$isCsv = ($_GET['format'] ?? '') === 'csv';
$isAnalytics = ($_GET['view'] ?? '') === 'analytics' && !$isCsv;
if ($isCsv && isset($_GET['call'])) {
    cdr_json(400, ['error' => 'Нельзя одновременно запросить карточку звонка и CSV']);
}
$accessSection = $isCsv ? 'calls' : (isset($_GET['call']) ? 'calls' : ($isAnalytics ? 'analytics' : 'calls'));
$user = cdr_access_guard($accessSection);
try {
    $context = cdr_access_context_for_user(is_array($user) ? $user : null);
} catch (Throwable $error) {
    error_log('cdrviewer access: ' . $error->getMessage());
    cdr_json(503, ['error' => 'Настройки доступа временно недоступны']);
}
$scope = $context['scope'];
$personal = ($context['policy']['mode'] ?? 'standard') === 'personal';
if ($isAnalytics) {
    if ($personal && empty($scope['isAll']) && empty($scope['isAdmin'])) {
        cdr_json(403, ['error' => 'Общая аналитика недоступна для вашей области журнала']);
    }
} elseif (($scope['isDenied'] ?? false) || ($personal && ($scope['mode'] ?? 'none') === 'none')) {
    cdr_json(403, ['error' => 'Журнал звонков недоступен']);
}
if (isset($_GET['call'])) {
    $id = (string) $_GET['call'];
    if (!preg_match('/^[\w.:-]{1,150}$/', $id)) {
        cdr_json(400, ['error' => 'Некорректный идентификатор звонка']);
    }
    try {
        $history = cdr_history($id, $scope);
    } catch (Throwable $error) {
        error_log('cdrviewer: ' . $error->getMessage());
        cdr_json(500, ['error' => 'Не удалось получить историю звонка']);
    }
    $history === null ? cdr_json(404, ['error' => 'Звонок не найден']) : cdr_json(200, $history);
}
$from = cdr_date($_GET['from'] ?? null);
$to = cdr_date($_GET['to'] ?? null);
if (!$from || !$to || $from > $to) {
    cdr_json(400, ['error' => 'Некорректный период']);
}
if ($from->diff($to)->days > 366) {
    cdr_json(400, ['error' => 'Период не может быть больше 366 дней']);
}
$time = static function (string $name): ?array {
    $value = (string) ($_GET[$name] ?? '');
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value, $match)) {
        cdr_json(400, ['error' => 'Некорректное время']);
    }
    return [(int) $match[1], (int) $match[2]];
};
$fromTime = $time('from_time');
$toTime = $time('to_time');
$start = $fromTime ? $from->setTime(...$fromTime) : $from;
$end = $toTime ? $to->setTime(...$toTime)->modify('+1 minute') : $to->modify('+1 day');
if ($start >= $end) {
    cdr_json(400, ['error' => 'Начало периода должно быть раньше окончания']);
}
// A year-long search reads every call twice in chunks; the default 30 s is not enough.
set_time_limit(300);
try {
    if ($isAnalytics) {
        cdr_json(200, cdr_analytics($start, $end, $_GET));
    }
    if ($isCsv) {
        if (empty($scope['canExport'])) {
            cdr_json(403, ['error' => 'Экспорт CSV недоступен']);
        }
        cdr_export_csv($start, $end, $_GET, 'cdr-' . $from->format('Y-m-d') . '-' . $to->format('Y-m-d') . '.csv', $scope);
    }
    cdr_json(200, cdr_journal($start, $end, $_GET, $scope));
} catch (DomainException $error) {
    cdr_json(403, ['error' => $error->getMessage()]);
} catch (InvalidArgumentException $error) {
    cdr_json(400, ['error' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('cdrviewer: ' . $error->getMessage());
    cdr_json(500, ['error' => 'Не удалось получить данные из базы CDR']);
}
