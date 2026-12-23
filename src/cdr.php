<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/history.php';
require_once __DIR__ . '/call_access.php';

function cdr_config(): array
{
    $path = cdr_config_path();
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException("Config not found: $path");
    }
    return cdr_settings();
}

/** Builds the MySQL/MariaDB DSN from the 'db' section: a local socket or host and port. */
function cdr_db_dsn(array $db): string
{
    $name = $db['name'] ?? '';
    if (!is_string($name) || !preg_match('/^[\w$]{1,64}$/D', $name)) {
        throw new RuntimeException('Config: invalid db.name');
    }
    $socket = (string) ($db['socket'] ?? '');
    if ($socket !== '' && (!str_starts_with($socket, '/') || preg_match('/[;\x00-\x1F]/', $socket))) {
        throw new RuntimeException('Config: invalid db.socket');
    }
    $host = (string) ($db['host'] ?? '127.0.0.1');
    $port = (int) ($db['port'] ?? 3306);
    if ($socket === '' && (!preg_match('/^[\w.:-]{1,253}$/D', $host) || $port < 1 || $port > 65535)) {
        throw new RuntimeException('Config: invalid db.host or db.port');
    }
    $target = $socket !== '' ? "unix_socket=$socket" : "host=$host;port=$port";
    return "mysql:$target;dbname=$name;charset=utf8mb4";
}

function cdr_pdo(): PDO
{
    static $pdo;
    if ($pdo === null) {
        $db = cdr_config()['db'] ?? null;
        if (!is_array($db) || !is_string($db['user'] ?? null) || !is_string($db['password'] ?? null)) {
            throw new RuntimeException('Config: db section with user and password is required');
        }
        $pdo = new PDO(cdr_db_dsn($db), $db['user'], $db['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    }
    return $pdo;
}

function cdr_json(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function cdr_date(mixed $value): ?DateTimeImmutable
{
    if (!is_string($value)) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return $date && $date->format('Y-m-d') === $value ? $date : null;
}

function cdr_is_extension(string $number): bool
{
    return (bool) preg_match('/^\d{2,5}$/', $number);
}

function cdr_channel_extension(string $channel): string
{
    return preg_match('~^(?:PJSIP|SIP|IAX2)/(\d{2,5})-~', $channel, $match) ? $match[1] : '';
}

function cdr_clid_name(string $clid, string $number): string
{
    if (preg_match('/^"?([^"<]*?)"?\s*<[^>]*>$/u', trim($clid), $match)) {
        $name = trim($match[1]);
        return $name !== '' && $name !== $number ? $name : '';
    }
    return '';
}

function cdr_recording_path(string $file, string $calldate): ?string
{
    // realpath('') would resolve to the working directory, so an empty setting disables recordings.
    $directory = (string) (cdr_config()['recordings'] ?? '');
    $root = $directory !== '' ? realpath($directory) : false;
    $file = str_replace('\\', '/', trim($file));
    if ($root === false || $file === '' || str_contains($file, "\0")) {
        return null;
    }
    // Older rows store only a file name; current dialplan stores Y/Y-m/Y-m-d/name.mp3,
    // and rec2mp3.sh replaces .wav with .mp3 after the call ends.
    $day = substr($calldate, 0, 10);
    $candidates = [ltrim($file, '/'), substr($day, 0, 4) . '/' . substr($day, 0, 7) . "/$day/" . basename($file)];
    foreach ($candidates as $candidate) {
        foreach (array_unique([$candidate, preg_replace('/\.wav$/i', '.mp3', $candidate)]) as $relative) {
            $full = realpath("$root/$relative");
            if ($full !== false && str_starts_with($full, "$root/") && is_file($full) && is_readable($full)) {
                return $full;
            }
        }
    }
    return null;
}

/** Collapses CDR legs of one call (same linkedid) into one journal row. */
function cdr_call(string $key, array $legs, bool $light = false): array
{
    $first = $legs[0];
    $primary = null;
    foreach ($legs as $leg) {
        if ($leg['disposition'] === 'ANSWERED' && ($primary === null || (int) $leg['billsec'] > (int) $primary['billsec'])) {
            $primary = $leg;
        }
    }
    $answered = $primary !== null;
    $primary ??= $legs[count($legs) - 1];
    $dispositions = array_column($legs, 'disposition');
    $status = $answered ? 'ANSWERED' : (in_array('BUSY', $dispositions, true) ? 'BUSY'
        : (in_array('NO ANSWER', $dispositions, true) ? 'NO ANSWER' : 'FAILED'));

    $context = strtolower($first['dcontext']);
    // A confirmed PJSIP/SIP/IAX channel wins over a short numeric CallerID that may be external.
    $srcExtension = cdr_channel_extension($first['channel']);
    if ($srcExtension === '' && cdr_is_extension($first['src'])) $srcExtension = $first['src'];
    $dstExtension = cdr_channel_extension($primary['dstchannel']);
    if (preg_match('/inbound|from-trunk|from-pstn|from-external/', $context)) {
        $direction = 'in';
    } elseif (str_contains($context, 'outbound')) {
        $direction = 'out';
    } elseif ($srcExtension !== '') {
        $direction = cdr_is_extension($first['dst']) ? 'internal' : 'out';
    } else {
        $direction = 'in';
    }
    $pbxAnswered = $answered;
    $cdrBillsec = (int) $primary['billsec'];
    $caller = null;
    if ($direction === 'in') {
        // Prefer an actual employee leg over a longer IVR-only answered leg.
        $employeeLegs = array_filter($legs, fn($leg) => $leg['disposition'] === 'ANSWERED'
            && cdr_channel_extension($leg['dstchannel']) !== '');
        if ($employeeLegs) {
            usort($employeeLegs, fn($a, $b) => (int) $b['billsec'] <=> (int) $a['billsec']);
            $primary = $employeeLegs[0];
            $dstExtension = cdr_channel_extension($primary['dstchannel']);
        } else {
            $answered = false;
            if ($pbxAnswered) $status = 'NO ANSWER';
        }
    }

    if ($direction === 'in') {
        // Only the employee who answered owns an incoming call; the last one rung did not take it.
        $extension = $answered ? $dstExtension : '';
        // The caller is the first leg with an external number, otherwise the first leg with any number:
        // queue and employee legs repeat the caller or carry their own queue extension.
        $caller = null;
        foreach ($legs as $leg) {
            if ((string) $leg['src'] !== '' && !cdr_is_extension((string) $leg['src'])) {
                $caller = $leg;
                break;
            }
        }
        foreach ($legs as $leg) {
            if ($caller === null && (string) $leg['src'] !== '') {
                $caller = $leg;
                break;
            }
        }
        $src = (string) ($caller['src'] ?? '');
        $dst = $extension !== '' ? $extension : (preg_match('/^\+?\d+$/', $first['dst']) ? $first['dst'] : 'АТС');
        $srcName = cdr_clid_name((string) ($caller['clid'] ?? ''), $src) ?: 'Внешний абонент';
        $dstName = $extension !== '' ? "Доб. $extension" : ($answered ? 'Ответ без сотрудника' : 'Не дозвонился');
    } else {
        $extension = $srcExtension;
        $src = $srcExtension !== '' ? $srcExtension : $first['src'];
        $dst = $first['dst'];
        $srcName = $srcExtension !== '' ? "Доб. $srcExtension" : (cdr_clid_name($first['clid'], $src) ?: 'Неизвестно');
        $dstName = $direction === 'internal' ? "Доб. {$first['dst']}" : 'Внешний абонент';
    }

    $recordingId = null;
    $comment = '';
    if (!$light) {
        // Analytics does not use recordings or comments; skip filesystem checks per leg.
        foreach (array_merge([$primary], $legs) as $leg) {
            if (cdr_recording_path($leg['recordingfile'], $leg['calldate']) !== null) {
                $recordingId = (int) $leg['id'];
                break;
            }
        }
        foreach ($legs as $leg) {
            if ($leg['userfield'] !== '') {
                $comment = $leg['userfield'];
                break;
            }
        }
    }
    $duration = max(array_map('intval', array_column($legs, 'duration')));
    $start = cdr_ts($first['calldate']);
    if ($start > 0) {
        $duration = max($duration, (int) round(max(array_map(fn($leg) => cdr_ts($leg['calldate']) + (int) $leg['duration'], $legs)) - $start));
    }
    $billsec = $answered ? (int) $primary['billsec'] : 0;

    $seed = [];
    $rungList = [];
    foreach ($legs as $leg) {
        $rungExt = cdr_channel_extension((string) ($leg['dstchannel'] ?? ''));
        if ($rungExt !== '') $rungList[$rungExt] = $rungExt;
    }
    // Incoming participation is confirmed only after CEL/queue evidence is applied, because
    // an ANSWERED CDR leg may still be IVR or a parallel attempt answered by another employee.
    if ($direction === 'out') {
        cdr_participant_add($seed, $srcExtension);
    } elseif ($direction === 'internal') {
        cdr_participant_add($seed, $srcExtension);
        cdr_participant_add($seed, cdr_is_extension((string) $first['dst']) ? (string) $first['dst'] : '');
    }
    if ($direction !== 'in') {
        foreach ($legs as $leg) {
            if (($leg['disposition'] ?? '') !== 'ANSWERED') continue;
            cdr_participant_add($seed, cdr_channel_extension((string) ($leg['channel'] ?? '')));
            cdr_participant_add($seed, cdr_channel_extension((string) ($leg['dstchannel'] ?? '')));
        }
    }
    $call = [
        'id' => $key,
        '_participants' => array_values($seed),
        '_rung' => array_values($rungList),
        'cdrId' => (int) $primary['id'],
        'calldate' => $first['calldate'],
        'direction' => $direction,
        'src' => $src,
        'dst' => $dst,
        // Not printed in the journal, but the filters compare these call-level values.
        'clid' => (string) ($caller['clid'] ?? $first['clid']),
        'dcontext' => (string) ($first['dcontext'] ?? ''),
        'accountcode' => (string) ($first['accountcode'] ?? ''),
        'srcName' => $srcName,
        'dstName' => $dstName,
        'extension' => $extension,
        'operator' => $extension !== '' ? "Доб. $extension" : '—',
        'status' => $status,
        'disposition' => $primary['disposition'],
        'lastapp' => $primary['lastapp'],
        'answeredBy' => $answered && $direction !== 'out' ? ($direction === 'in' ? $dstExtension : $first['dst']) : '',
        'rung' => count(array_unique(array_filter(array_map(fn ($leg) => cdr_channel_extension($leg['dstchannel']), $legs)))),
        'billsec' => $billsec,
        'duration' => $duration,
        'cdrBillsec' => $cdrBillsec,
        'pbxAnswered' => $pbxAnswered,
        'talkKnown' => !($direction === 'in' && $answered && preg_match('/ivr/i', $first['dcontext'])),
        'primaryUniqueid' => $first['uniqueid'],
        'historyIds' => array_values(array_unique([$key, ...array_column($legs, 'uniqueid')])),
        'dialedNumber' => preg_match('/^\+?\d+$/', $first['dst']) ? $first['dst'] : 'АТС',
        'waitsec' => max(0, ($answered ? (int) $primary['duration'] : $duration) - $billsec),
        'recording' => $recordingId !== null,
        'recordingId' => $recordingId,
        'comment' => $comment,
        'linkedid' => $first['linkedid'],
        'uniqueid' => $primary['uniqueid'],
        'channel' => $primary['channel'],
        'dstchannel' => $primary['dstchannel'],
        'legs' => count($legs),
        'endedBy' => 'unknown',
        'ivrHangup' => false,
    ];
    $call['result'] = cdr_result_key($call);
    return $call;
}

const CDR_TEXT_FILTERS = ['src', 'clid', 'dst', 'channel', 'dstchannel', 'dcontext', 'accountcode', 'userfield'];
const CDR_NUMBER_FILTERS = ['src', 'dst'];
/** Journal column that shows each text filter: the filter compares exactly what the row prints. */
const CDR_FILTER_KEYS = ['src' => 'src', 'clid' => 'clid', 'dst' => 'dst', 'channel' => 'channel',
    'dstchannel' => 'dstchannel', 'dcontext' => 'dcontext', 'accountcode' => 'accountcode', 'userfield' => 'comment'];
/** One visible outcome per call; the table, CSV, summary and status filter share these keys. */
const CDR_RESULTS = ['answered', 'answered-nobody', 'left-before-queue', 'left-in-queue', 'queue-no-answer',
    'no-answer', 'busy', 'failed'];
const CDR_RESULT_LABELS = ['answered' => 'Отвечен', 'answered-nobody' => 'Ответ без сотрудника',
    'left-before-queue' => 'Не дождался ответа', 'left-in-queue' => 'Без ответа оператора',
    'queue-no-answer' => 'Никто не ответил', 'no-answer' => 'Нет ответа', 'busy' => 'Занято', 'failed' => 'Ошибка'];

/**
 * Asterisk dialplan pattern to an anchored regular expression:
 * X = 0-9, Z = 1-9, N = 2-9, [1-5] = class, "." = one or more, "!" = zero or more characters.
 */
function cdr_number_mask(string $mask): string
{
    if (!preg_match('/^_(?:[0-9XZN*#+.!-]|\[[0-9-]{1,20}\]){1,40}$/iD', $mask)) {
        throw new InvalidArgumentException('Маска номера: после «_» только цифры, X, Z, N, [1-5], «.» и «!»');
    }
    $regex = '';
    preg_match_all('/\[[0-9-]+\]|./', substr($mask, 1), $tokens);
    foreach ($tokens[0] as $token) {
        if ($token[0] === '[' && @preg_match('~' . $token . '~D', '') === false) {
            throw new InvalidArgumentException('Некорректный диапазон цифр в маске номера');
        }
        $regex .= match (strtoupper($token)) {
            'X' => '[0-9]',
            'Z' => '[1-9]',
            'N' => '[2-9]',
            '.' => '.+',
            '!' => '.*',
            default => $token[0] === '[' ? $token : preg_quote($token),
        };
    }
    return "^$regex$";
}

/** Splits one text filter into values; number fields also accept Asterisk masks. */
function cdr_filter_values(string $field, array $query): array
{
    $value = trim((string) ($query[$field] ?? ''));
    if ($value === '') {
        return [];
    }
    $number = in_array($field, CDR_NUMBER_FILTERS, true);
    $max = $number ? 200 : 80;
    if (!preg_match("/^.{1,$max}$/su", $value)) {
        throw new InvalidArgumentException("Значение фильтра должно быть не длиннее $max символов");
    }
    $values = $number ? preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : [$value];
    if (!$values) {
        throw new InvalidArgumentException('Укажите хотя бы один номер или маску');
    }
    if (count($values) > 20) {
        throw new InvalidArgumentException('Не больше 20 номеров в одном поле');
    }
    return $values;
}

/** SQL conditions for one filter over one column, without outer brackets, plus their parameters. */
function cdr_filter_terms(string $field, array $query, ?string $column = null, ?string $mode = null,
    bool $unanchored = false): array
{
    $column ??= $field;
    $mode ??= (string) ($query[$field . '_mod'] ?? 'contains');
    $sql = [];
    $params = [];
    foreach (cdr_filter_values($field, $query) as $item) {
        if (in_array($field, CDR_NUMBER_FILTERS, true) && str_starts_with($item, '_')) {
            $mask = cdr_number_mask($item);
            // A column that keeps the number inside a channel name cannot match an anchored mask.
            $sql[] = "$column REGEXP ?";
            $params[] = $unanchored ? substr($mask, 1, -1) : $mask;
            continue;
        }
        $like = addcslashes($item, '%_\\');
        [$operator, $param] = match ($mode) {
            'begins' => ['LIKE', "$like%"],
            'ends' => ['LIKE', "%$like"],
            'exact' => ['=', $item],
            default => ['LIKE', "%$like%"],
        };
        $sql[] = "$column $operator ?";
        $params[] = $param;
    }
    return [implode(' OR ', $sql), $params];
}

/**
 * The status filter cannot narrow the SQL scan: the outcome is computed from the whole call, and the
 * legs contradict it in both directions. A caller who hangs up in the queue still has an ANSWERED leg,
 * while an incoming call whose only legs say NO ANSWER becomes answered from the channel events.
 * So this control is validated here and decided per call by cdr_matches_call().
 */
function cdr_validate_result(array $query): void
{
    $value = (string) ($query['result'] ?? '');
    if ($value !== '' && !in_array($value, CDR_RESULTS, true)) {
        throw new InvalidArgumentException('Недопустимый статус звонка');
    }
}

/** Removed controls must fail loudly instead of silently returning a wider list. */
function cdr_reject_removed(array $query): void
{
    $removed = ['lastapp' => 'Фильтр «Приложение» удалён', 'disposition' => 'Фильтр статуса замените на «Результат»'];
    foreach ($removed as $name => $message) {
        if (trim((string) ($query[$name] ?? '')) !== '' || !empty($query[$name . '_neg'])) {
            throw new InvalidArgumentException($message);
        }
    }
}

/** WHERE fragment for the advanced filters; the journal does not use it, but tests and templates validate against it. */
function cdr_filters(array $query): array
{
    cdr_reject_removed($query);
    $parts = [];
    $params = [];
    foreach (CDR_TEXT_FILTERS as $field) {
        if (!cdr_filter_values($field, $query)) {
            continue;
        }
        [$sql, $values] = cdr_filter_terms($field, $query);
        $parts[] = !empty($query[$field . '_neg']) ? "NOT ($sql)" : "($sql)";
        array_push($params, ...$values);
    }
    foreach (['billsec', 'duration'] as $field) {
        foreach (['min' => '>=', 'max' => '<='] as $suffix => $operator) {
            $raw = trim((string) ($query["{$field}_$suffix"] ?? ''));
            if ($raw === '') {
                continue;
            }
            if (!ctype_digit($raw) || strlen($raw) > 7) {
                throw new InvalidArgumentException('Длительность должна быть целым числом секунд');
            }
            $parts[] = "($field $operator ?)";
            $params[] = (int) $raw;
        }
    }
    cdr_validate_result($query);
    $glue = ($query['mode'] ?? 'all') === 'any' ? ' OR ' : ' AND ';
    return $parts ? ['(' . implode($glue, $parts) . ')', $params] : ['', []];
}

/** A number or an Asterisk mask exists in the call legs; a derived label such as «АТС» does not. */
function cdr_dst_narrowable(string $value): bool
{
    return (bool) preg_match('/^(?:[+]?\d|_[+]?\d)/', $value);
}

/**
 * SQL superset of the exact call-level filter. A matching call may carry the value in any of its legs,
 * so the conditions are always OR-joined; cdr_matches_call() makes the final decision.
 */
function cdr_prefilter(array $query): array
{
    $any = ($query['mode'] ?? 'all') === 'any';
    $parts = [];
    $params = [];
    $uncovered = false;
    foreach (CDR_TEXT_FILTERS as $field) {
        $values = cdr_filter_values($field, $query);
        if (!$values) {
            continue;
        }
        $negated = !empty($query[$field . '_neg']);
        // «Куда звонили» prints a derived value that may never appear in the legs, so it only narrows
        // the scan for numbers, and a negated search cannot narrow it at all.
        if ($field === 'dst' && ($negated || array_filter($values, fn($item) => !cdr_dst_narrowable($item)))) {
            $uncovered = true;
            continue;
        }
        $terms = [cdr_filter_terms($field, $query)];
        if ($field === 'dst') {
            // The printed destination is the answering extension, which only lives in dstchannel.
            $terms[] = cdr_filter_terms($field, $query, 'dstchannel', 'contains', true);
        }
        foreach ($terms as [$sql, $values]) {
            $parts[] = $negated ? "NOT ($sql)" : "($sql)";
            array_push($params, ...$values);
        }
    }
    cdr_validate_result($query);
    foreach (['result', 'billsec_min', 'billsec_max', 'duration_min', 'duration_max'] as $name) {
        if (trim((string) ($query[$name] ?? '')) !== '') {
            $uncovered = true; // Compared on the whole call, never on one leg.
        }
    }
    // «По любому из фильтров» is a union: a condition that cannot narrow only widens the result set,
    // so narrowing by the others would drop the rows it was supposed to add.
    if ($any && $uncovered) {
        return ['', []];
    }
    return $parts ? ['(' . implode(' OR ', $parts) . ')', $params] : ['', []];
}

// Must match the PHP grouping in cdr_load_calls(): one journal row per linkedid, else uniqueid, else CDR id.
const CDR_GROUP_KEY = "CASE WHEN linkedid <> '' THEN linkedid WHEN uniqueid <> '' THEN uniqueid ELSE CONCAT('cdr-', id) END";
const CDR_KEY_LINKED = 1;
const CDR_KEY_UNIQUE = 2;
const CDR_KEY_ROW = 4;
const CDR_PAGE_SIZES = [10, 50, 100, 300, 500, 1000];
const CDR_SORTS = ['date', 'duration', 'total', 'src', 'dst', 'extension', 'status', 'wait', 'channel',
    'dstchannel', 'comment'];
const CDR_DIRECTION_LABELS = ['in' => 'Входящий', 'out' => 'Исходящий', 'internal' => 'Внутренний'];
const CDR_CSV_HEADER = ['ID', 'Дата', 'Время', 'Направление', 'Откуда', 'Куда', 'Сотрудник', 'Статус', 'Разговор, сек.', 'Комментарий'];

/** Validated SQL plan for one journal search; shared by listing, analytics and CSV. */
function cdr_plan(DateTimeImmutable $start, DateTimeImmutable $end, array $query = [], ?array $scope = null): array
{
    $scope ??= cdr_journal_scope_all();
    cdr_filters($query); // Validate every control, including the computed ones.
    cdr_call_query_validate($query, $scope);
    [$filter, $filterParams] = cdr_prefilter($query);
    // CLIEval channels come from CLI commands on the PBX, not from calls.
    $period = "calldate >= ? AND calldate < ? AND channel NOT LIKE 'CLIEval/%'";
    $periodParams = [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    if ($filter === '') {
        [$where, $params] = [$period, $periodParams];
    } else {
        // A filter may match only one leg; load every leg of the narrowed calls so the call stays whole.
        $where = "$period AND (
            (linkedid <> '' AND linkedid IN (SELECT linkedid FROM cdr WHERE $period AND linkedid <> '' AND $filter))
            OR (linkedid = '' AND $filter))";
        $params = [...$periodParams, ...$periodParams, ...$filterParams, ...$filterParams];
    }
    return ['where' => $where, 'params' => $params, 'query' => $query,
        'recorded' => ($query['recorded'] ?? '') === '1', 'scope' => $scope];
}

/** Distinct call keys of the plan and the columns that identify their legs; the legs stay in the database. */
function cdr_plan_keys(array $plan): array
{
    $statement = cdr_pdo()->prepare('SELECT DISTINCT ' . CDR_GROUP_KEY . " AS call_key, CASE WHEN linkedid <> '' THEN "
        . CDR_KEY_LINKED . " WHEN uniqueid <> '' THEN " . CDR_KEY_UNIQUE . ' ELSE ' . CDR_KEY_ROW
        . " END AS key_kind FROM cdr WHERE {$plan['where']}");
    $statement->execute($plan['params']);
    $keys = [];
    foreach ($statement as $row) {
        $key = (string) $row['call_key'];
        $keys[$key] = ($keys[$key] ?? 0) | (int) $row['key_kind'];
    }
    return $keys;
}

/** Builds enriched calls for the given keys; the exact filter decision stays in cdr_matching_calls(). */
function cdr_load_calls(array $plan, array $keys, bool $light = false): array
{
    $groups = [CDR_KEY_LINKED => [], CDR_KEY_UNIQUE => [], CDR_KEY_ROW => []];
    foreach ($keys as $key => $kinds) {
        foreach (array_keys($groups) as $kind) {
            if ($kinds & $kind) $groups[$kind][] = (string) $key;
        }
    }
    $parts = [];
    $keyParams = [];
    if ($groups[CDR_KEY_LINKED]) {
        $parts[] = 'linkedid IN (' . cdr_in($groups[CDR_KEY_LINKED]) . ')';
        array_push($keyParams, ...$groups[CDR_KEY_LINKED]);
    }
    if ($groups[CDR_KEY_UNIQUE]) {
        $parts[] = "(linkedid = '' AND uniqueid IN (" . cdr_in($groups[CDR_KEY_UNIQUE]) . '))';
        array_push($keyParams, ...$groups[CDR_KEY_UNIQUE]);
    }
    if ($groups[CDR_KEY_ROW]) {
        $parts[] = "(linkedid = '' AND uniqueid = '' AND id IN (" . cdr_in($groups[CDR_KEY_ROW]) . '))';
        array_push($keyParams, ...array_map(fn($key) => (int) substr($key, 4), $groups[CDR_KEY_ROW]));
    }
    if (!$parts) {
        return [];
    }
    $columns = $light
        ? 'id, calldate, clid, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition,
            uniqueid, linkedid, lastapp, accountcode'
        : 'id, calldate, clid, src, dst, dcontext, channel, dstchannel, duration, billsec, disposition,
            uniqueid, linkedid, userfield, recordingfile, lastapp, accountcode';
    // Load the complete group regardless of the selected period/filter, otherwise a call crossing
    // midnight or a transfer leg could be authorised from only part of its CDR rows.
    $statement = cdr_pdo()->prepare("SELECT $columns FROM cdr WHERE channel NOT LIKE 'CLIEval/%' AND ("
        . implode(' OR ', $parts) . ') ORDER BY calldate, id');
    $statement->execute($keyParams);
    $legs = [];
    foreach ($statement as $row) {
        $key = $row['linkedid'] !== '' ? $row['linkedid'] : ($row['uniqueid'] !== '' ? $row['uniqueid'] : 'cdr-' . $row['id']);
        $legs[$key][] = $row;
    }
    $calls = [];
    foreach ($legs as $key => $rows) {
        $calls[] = cdr_call((string) $key, $rows, $light);
    }
    cdr_enrich_calls($calls, $light);
    return $calls;
}

/** Yields matching calls as [call, key kinds] in bounded chunks, so memory does not grow with the period. */
function cdr_matching_calls(array $plan, int $chunk = 500, bool $light = false): Generator
{
    $scope = $plan['scope'] ?? cdr_journal_scope_all();
    foreach (array_chunk(cdr_plan_keys($plan), $chunk, true) as $keys) {
        foreach (cdr_load_calls($plan, $keys, $light) as $call) {
            if (!cdr_call_allowed($scope, $call)) continue;
            $call = cdr_call_project($scope, $call);
            if (!cdr_matches_call($call, $plan['query'], $plan['recorded'])) continue;
            yield [$call, $keys[$call['id']] ?? CDR_KEY_LINKED];
        }
    }
}

/** All matching calls in date order; meant for tests and small periods. */
function cdr_calls(DateTimeImmutable $start, DateTimeImmutable $end, array $query = [], ?array $scope = null): array
{
    $calls = [];
    foreach (cdr_matching_calls(cdr_plan($start, $end, $query, $scope)) as [$call]) {
        $calls[] = $call;
    }
    usort($calls, fn($a, $b) => [$a['calldate'], $a['cdrId']] <=> [$b['calldate'], $b['cdrId']]);
    return ['calls' => $calls];
}

function cdr_sort_options(array $query): array
{
    $sort = in_array($query['sort'] ?? '', CDR_SORTS, true) ? $query['sort'] : 'date';
    return [$sort, ($query['order'] ?? 'desc') === 'asc'];
}

function cdr_sort_value(array $call, string $sort): int|string
{
    return match ($sort) {
        'duration' => (int) $call['billsec'],
        'total' => (int) $call['duration'],
        'wait' => (int) $call['waitsec'],
        'date' => $call['calldate'],
        // The column prints the outcome wording, so the sort orders rows by that wording as well.
        'status' => CDR_RESULT_LABELS[cdr_result_key($call)],
        default => (string) ($call[$sort] ?? ''),
    };
}

/** Sorts [value, id, kinds] entries; equal values keep ascending id order in both directions. */
function cdr_sort_index(array &$index, string $sort, bool $ascending): void
{
    $text = !in_array($sort, ['date', 'duration', 'total', 'wait'], true);
    usort($index, function ($a, $b) use ($text, $ascending) {
        $comparison = $text ? strnatcasecmp($a[0], $b[0]) : $a[0] <=> $b[0];
        return ($ascending ? $comparison : -$comparison) ?: strcmp($a[1], $b[1]);
    });
}

function cdr_summary_new(): array
{
    return ['total' => 0, 'answered' => 0, 'missed' => 0, 'talk' => 0, 'average' => 0, 'unknownTalk' => 0, 'known' => 0];
}

/** «Без ответа» includes every non-answered status; unknown talk time stays out of the average. */
function cdr_summary_add(array &$summary, array $call): void
{
    $summary['total']++;
    if ($call['status'] !== 'ANSWERED') {
        $summary['missed']++;
    } else {
        $summary['answered']++;
        if (($call['talkKnown'] ?? true) === false) {
            $summary['unknownTalk']++;
        } else {
            $summary['known']++;
            $summary['talk'] += (int) $call['billsec'];
        }
    }
}

function cdr_summary_finish(array $summary): array
{
    $summary['average'] = $summary['known'] ? (int) round($summary['talk'] / $summary['known']) : 0;
    unset($summary['known']);
    return $summary;
}

/** Sorted lightweight index of every matching call plus totals; full calls are not kept. */
function cdr_index(array $plan, string $sort, bool $ascending): array
{
    $index = [];
    $summary = cdr_summary_new();
    foreach (cdr_matching_calls($plan) as [$call, $kinds]) {
        cdr_summary_add($summary, $call);
        $index[] = [cdr_sort_value($call, $sort), $call['id'], $kinds];
    }
    cdr_sort_index($index, $sort, $ascending);
    return [$index, cdr_summary_finish($summary)];
}

/** Reloads full calls for index entries in the index order. */
function cdr_calls_for(array $plan, array $entries): array
{
    $keys = [];
    foreach ($entries as [, $id, $kinds]) $keys[$id] = $kinds;
    $scope = $plan['scope'] ?? cdr_journal_scope_all();
    $byId = [];
    foreach (cdr_load_calls($plan, $keys) as $call) {
        if (cdr_call_allowed($scope, $call)) {
            $byId[$call['id']] = cdr_call_project($scope, $call);
        }
    }
    return array_values(array_filter(array_map(fn($entry) => $byId[$entry[1]] ?? null, $entries)));
}

function cdr_page_options(array $query): array
{
    $size = filter_var($query['size'] ?? 100, FILTER_VALIDATE_INT);
    if (!in_array($size, CDR_PAGE_SIZES, true)) {
        throw new InvalidArgumentException('Недопустимое число строк на странице');
    }
    $page = filter_var($query['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($page === false) {
        throw new InvalidArgumentException('Некорректный номер страницы');
    }
    return [$size, $page];
}

function cdr_journal(DateTimeImmutable $start, DateTimeImmutable $end, array $query, ?array $scope = null): array
{
    [$size, $page] = cdr_page_options($query);
    $plan = cdr_plan($start, $end, $query, $scope);
    [$index, $summary] = cdr_index($plan, ...cdr_sort_options($query));
    $pages = max(1, (int) ceil(count($index) / $size));
    $page = min($page, $pages);
    return ['calls' => cdr_calls_for($plan, array_slice($index, ($page - 1) * $size, $size)), 'total' => count($index),
        'page' => $page, 'pages' => $pages, 'size' => $size, 'summary' => $summary];
}

/** Period totals for the analytics view; individual calls are never returned. */
function cdr_analytics(DateTimeImmutable $start, DateTimeImmutable $end, array $query = []): array
{
    $options = cdr_analytics_options($query);
    if (($query['profile'] ?? '') === 'dashboard') {
        return cdr_analytics_dashboard($start, $end, $options);
    }
    $facts = cdr_analytics_facts($start, $end, $options, true);
    $seconds = max(1, $end->getTimestamp() - $start->getTimestamp());
    $previousStart = $start->modify('-' . $seconds . ' seconds');
    $facts['previous'] = cdr_analytics_facts($previousStart, $start, $options, false);
    $today = new DateTimeImmutable('today');
    $facts['today'] = cdr_analytics_today_callbacks($today, $today->modify('+1 day'));
    $facts['threshold'] = $options['sla'];
    $facts['workingHours'] = ['days' => $options['workDays'], 'start' => $options['workStart'], 'end' => $options['workEnd']];
    $facts['period'] = ['from' => $start->format('Y-m-d H:i:s'), 'to' => $end->format('Y-m-d H:i:s'),
        'previousFrom' => $previousStart->format('Y-m-d H:i:s'), 'previousTo' => $start->format('Y-m-d H:i:s')];
    return $facts;
}

/**
 * Lightweight report for the dashboard: only metrics the current UI renders.
 * Keeps the same call semantics but skips peaks, operators, heatmap, pauses, durations,
 * after-hours, operator/endedBy stats, recording filesystem checks and duplicate today work.
 */
function cdr_analytics_dashboard(DateTimeImmutable $start, DateTimeImmutable $end, array $options): array
{
    $today = new DateTimeImmutable('today');
    $todayEnd = $today->modify('+1 day');
    $isToday = $start->getTimestamp() === $today->getTimestamp() && $end->getTimestamp() === $todayEnd->getTimestamp();
    $current = cdr_analytics_facts_dashboard($start, $end, $options, true, $isToday);
    $seconds = max(1, $end->getTimestamp() - $start->getTimestamp());
    $previousStart = $start->modify('-' . $seconds . ' seconds');
    $previous = cdr_analytics_facts_dashboard($previousStart, $start, $options, false, false);
    $todayFacts = $isToday ? $current['missedCallbacks'] : cdr_analytics_today_callbacks($today, $todayEnd, true);
    return [
        'summary' => $current['summary'],
        'hours' => $current['hours'],
        'days' => $current['days'],
        'directions' => $current['directions'],
        'operators' => [],
        'queue' => $current['queue'],
        'missedCallbacks' => $current['missedCallbacks'],
        'pauses' => [],
        'heatmap' => [],
        'peak' => [],
        'afterHours' => ['total' => 0, 'missed' => 0, 'weekend' => 0, 'afterHours' => 0],
        'numbers' => [],
        'durations' => ['lt30' => 0, '30to119' => 0, '120to299' => 0, 'gte300' => 0],
        'endedBy' => ['client' => 0, 'employee' => 0, 'ivr' => 0, 'unknown' => 0, 'ivrHangup' => 0],
        'previous' => ['summary' => $previous['summary'], 'queue' => $previous['queue'], 'missedCallbacks' => $previous['missedCallbacks']],
        'today' => $todayFacts,
        'threshold' => $options['sla'],
        'workingHours' => ['days' => $options['workDays'], 'start' => $options['workStart'], 'end' => $options['workEnd']],
        'period' => ['from' => $start->format('Y-m-d H:i:s'), 'to' => $end->format('Y-m-d H:i:s'),
            'previousFrom' => $previousStart->format('Y-m-d H:i:s'), 'previousTo' => $start->format('Y-m-d H:i:s')],
    ];
}

function cdr_analytics_facts_dashboard(DateTimeImmutable $start, DateTimeImmutable $end, array $options,
    bool $current, bool $keepNumbers): array
{
    $summary = cdr_summary_new();
    $hours = $days = [];
    $directions = ['in' => 0, 'out' => 0, 'internal' => 0];
    $missed = $outgoing = [];
    foreach (cdr_matching_calls(cdr_plan($start, $end), 500, true) as [$call]) {
        cdr_summary_add($summary, $call);
        if ($current) {
            $result = $call['status'] === 'ANSWERED' ? 'answered' : 'missed';
            $hour = (int) substr($call['calldate'], 11, 2);
            $day = substr($call['calldate'], 0, 10);
            $hours[$hour] ??= ['hour' => $hour, 'answered' => 0, 'missed' => 0];
            $hours[$hour][$result]++;
            $days[$day] ??= ['day' => $day, 'answered' => 0, 'missed' => 0];
            $days[$day][$result]++;
            $directions[$call['direction']] = ($directions[$call['direction']] ?? 0) + 1;
        }
        if ($call['direction'] === 'in' && $call['status'] !== 'ANSWERED' && !cdr_is_extension((string) $call['src'])) {
            $missed[] = ['time' => (int) strtotime($call['calldate']), 'number' => (string) $call['src']];
        }
        if ($call['direction'] === 'out' && !cdr_is_extension((string) $call['dst'])) {
            $outgoing[(string) $call['dst']][] = (int) strtotime($call['calldate']);
        }
    }
    $queue = cdr_analytics_queue($start, $end, $options['sla'], false);
    unset($queue['agents'], $queue['pauses']);
    ksort($hours);
    ksort($days);
    return [
        'summary' => cdr_summary_finish($summary),
        'hours' => array_values($hours),
        'days' => array_values($days),
        'directions' => $directions,
        'queue' => $queue,
        'missedCallbacks' => cdr_analytics_callbacks($missed, $outgoing, $keepNumbers),
    ];
}

function cdr_analytics_options(array $query): array
{
    $sla = filter_var($query['sla'] ?? 30, FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 300]]);
    if ($sla === false) throw new InvalidArgumentException('Порог ответа должен быть от 5 до 300 секунд');
    $rawDays = preg_split('/[\s,]+/', (string) ($query['work_days'] ?? '1,2,3,4,5'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $days = [];
    foreach ($rawDays as $day) {
        $day = (int) $day;
        if ($day >= 1 && $day <= 7) $days[$day] = $day;
    }
    if (!$days) throw new InvalidArgumentException('Выберите хотя бы один рабочий день');
    ksort($days);
    $time = static function (string $name, string $default) use ($query): string {
        $value = (string) ($query[$name] ?? $default);
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $value)) {
            throw new InvalidArgumentException('Некорректное рабочее время');
        }
        return $value;
    };
    $workStart = $time('work_start', '09:00');
    $workEnd = $time('work_end', '18:00');
    if ($workStart >= $workEnd) throw new InvalidArgumentException('Начало рабочего времени должно быть раньше окончания');
    return ['sla' => $sla, 'workDays' => array_values($days), 'workStart' => $workStart, 'workEnd' => $workEnd];
}

function cdr_analytics_facts(DateTimeImmutable $start, DateTimeImmutable $end, array $options, bool $details): array
{
    $summary = cdr_summary_new();
    $hours = $days = $operators = [];
    $directions = ['in' => 0, 'out' => 0, 'internal' => 0];
    $heatmap = $numbers = [];
    $durations = ['lt30' => 0, '30to119' => 0, '120to299' => 0, 'gte300' => 0];
    $endedBy = ['client' => 0, 'employee' => 0, 'ivr' => 0, 'unknown' => 0, 'ivrHangup' => 0];
    $missed = $outgoing = [];
    $afterHours = ['total' => 0, 'missed' => 0, 'weekend' => 0, 'afterHours' => 0];
    $workDays = array_fill_keys($options['workDays'], true);
    [$workStartHour, $workStartMinute] = array_map('intval', explode(':', $options['workStart']));
    [$workEndHour, $workEndMinute] = array_map('intval', explode(':', $options['workEnd']));
    $workStartSeconds = $workStartHour * 3600 + $workStartMinute * 60;
    $workEndSeconds = $workEndHour * 3600 + $workEndMinute * 60;

    foreach (cdr_matching_calls(cdr_plan($start, $end)) as [$call]) {
        cdr_summary_add($summary, $call);
        $result = $call['status'] === 'ANSWERED' ? 'answered' : 'missed';
        $hour = (int) substr($call['calldate'], 11, 2);
        $day = substr($call['calldate'], 0, 10);
        $hours[$hour] ??= ['hour' => $hour, 'answered' => 0, 'missed' => 0];
        $hours[$hour][$result]++;
        $days[$day] ??= ['day' => $day, 'answered' => 0, 'missed' => 0];
        $days[$day][$result]++;
        $directions[$call['direction']] = ($directions[$call['direction']] ?? 0) + 1;
        $extension = (string) $call['extension'];
        $weekday = (int) date('N', strtotime($call['calldate']));
        $second = $hour * 3600 + (int) substr($call['calldate'], 14, 2) * 60 + (int) substr($call['calldate'], 17, 2);
        if ($details) {
            $operators[$extension] ??= cdr_summary_new();
            cdr_summary_add($operators[$extension], $call);
            $heatmap[$weekday][$hour] ??= ['weekday' => $weekday, 'hour' => $hour, 'total' => 0, 'answered' => 0, 'missed' => 0];
            $heatmap[$weekday][$hour]['total']++;
            $heatmap[$weekday][$hour][$result]++;
            if ($call['direction'] === 'in' && !cdr_is_extension((string) $call['src'])) {
                $number = (string) $call['src'];
                $numbers[$number] ??= ['number' => $number, 'total' => 0, 'answered' => 0, 'missed' => 0, 'talk' => 0];
                $numbers[$number]['total']++;
                $numbers[$number][$result]++;
                $numbers[$number]['talk'] += $call['status'] === 'ANSWERED' && ($call['talkKnown'] ?? true) ? (int) $call['billsec'] : 0;
            }
            if ($call['status'] === 'ANSWERED' && ($call['talkKnown'] ?? true)) {
                $talk = (int) $call['billsec'];
                if ($talk < 30) $durations['lt30']++;
                elseif ($talk < 120) $durations['30to119']++;
                elseif ($talk < 300) $durations['120to299']++;
                else $durations['gte300']++;
            }
            $ended = (string) ($call['endedBy'] ?? 'unknown');
            $endedBy[$ended] = ($endedBy[$ended] ?? 0) + 1;
            if ($call['ivrHangup'] ?? false) $endedBy['ivrHangup']++;
        }
        $weekend = !isset($workDays[$weekday]);
        if ($weekend || $second < $workStartSeconds || $second >= $workEndSeconds) {
            $afterHours['total']++;
            if ($weekend) $afterHours['weekend']++; else $afterHours['afterHours']++;
            if ($call['status'] !== 'ANSWERED') $afterHours['missed']++;
        }
        if ($call['direction'] === 'in' && $call['status'] !== 'ANSWERED' && !cdr_is_extension((string) $call['src'])) {
            $missed[] = ['time' => (int) strtotime($call['calldate']), 'number' => (string) $call['src']];
        }
        if ($call['direction'] === 'out' && !cdr_is_extension((string) $call['dst'])) {
            $outgoing[(string) $call['dst']][] = (int) strtotime($call['calldate']);
        }
    }
    $summary = cdr_summary_finish($summary);
    $queue = cdr_analytics_queue($start, $end, $options['sla']);
    $agents = $queue['agents'];
    $pauses = $queue['pauses'];
    unset($queue['agents'], $queue['pauses']);
    if ($details) {
        foreach ($agents as $extension => $agent) $operators[$extension] ??= cdr_summary_new();
        $rows = [];
        foreach ($operators as $extension => $stats) {
            $stats = cdr_summary_finish($stats);
            $agent = $agents[$extension] ?? [];
            $stats['queueAnswered'] = (int) ($agent['answered'] ?? 0);
            $stats['avgAnswer'] = $stats['queueAnswered'] > 0 ? (int) round(($agent['waitSum'] ?? 0) / $stats['queueAnswered']) : null;
            $stats['queueMissed'] = (int) ($agent['queueMissed'] ?? 0);
            $stats['pause'] = (int) ($agent['pause'] ?? 0);
            $stats['pauseCount'] = (int) ($agent['pauseCount'] ?? 0);
            $rows[] = ['extension' => (string) $extension, ...$stats];
        }
        // Calls without an employee go last.
        usort($rows, fn($a, $b) => ($a['extension'] === '') <=> ($b['extension'] === '')
            ?: strnatcmp($a['extension'], $b['extension']));
        $operators = $rows;
    } else {
        $operators = [];
    }
    if ($details) {
        for ($weekday = 1; $weekday <= 7; $weekday++) {
            for ($hour = 0; $hour < 24; $hour++) {
                $heatmap[$weekday][$hour] ??= ['weekday' => $weekday, 'hour' => $hour, 'total' => 0, 'answered' => 0, 'missed' => 0];
            }
            ksort($heatmap[$weekday]);
        }
        ksort($heatmap);
        $heat = [];
        foreach ($heatmap as $week) foreach ($week as $cell) $heat[] = $cell;
        $heatmap = $heat;
        uasort($numbers, fn($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['number'], $b['number']));
        $numbers = array_slice(array_values($numbers), 0, 10);
    }
    ksort($hours);
    ksort($days);
    return [
        'summary' => $summary,
        'hours' => array_values($hours),
        'days' => array_values($days),
        'directions' => $directions,
        'operators' => $operators,
        'queue' => $queue,
        'missedCallbacks' => cdr_analytics_callbacks($missed, $outgoing),
        'pauses' => $details ? $pauses : [],
        'heatmap' => $details ? $heatmap : [],
        'peak' => cdr_analytics_peak($start, $end),
        'afterHours' => $afterHours,
        'numbers' => $details ? $numbers : [],
        'durations' => $durations,
        'endedBy' => $endedBy,
    ];
}

/** Queue service level, exit reasons, agent waits and pause intervals from queue_log. */
function cdr_analytics_queue(DateTimeImmutable $start, DateTimeImmutable $end, int $sla, bool $full = true): array
{
    $result = ['answered' => 0, 'avgWait' => 0, 'maxWait' => 0, 'within' => 0, 'withinPercent' => 0,
        'abandoned' => 0, 'abandonAvgWait' => 0, 'timeout' => 0, 'timeoutAvgWait' => 0,
        'empty' => 0, 'emptyAvgWait' => 0, 'key' => 0, 'keyAvgWait' => 0, 'total' => 0,
        'available' => true, 'pauses' => [], 'agents' => []];
    $agents = $pauses = $open = $pauseOpen = [];
    $sum = ['answered' => 0, 'abandoned' => 0, 'timeout' => 0, 'empty' => 0, 'key' => 0];
    $waitSum = ['answered' => 0, 'abandoned' => 0, 'timeout' => 0, 'empty' => 0, 'key' => 0];
    try {
        if ($full) {
            $statement = cdr_pdo()->prepare("SELECT time, callid, queuename, agent, event, data1, data3 FROM queue_log
                WHERE time >= ? AND time < ? AND event IN
                ('ENTERQUEUE','CONNECT','ABANDON','EXITWITHTIMEOUT','EXITEMPTY','EXITWITHKEY','RINGNOANSWER','PAUSE','UNPAUSE')
                ORDER BY time, id");
        } else {
            $statement = cdr_pdo()->prepare("SELECT time, callid, event, data1, data3 FROM queue_log
                WHERE time >= ? AND time < ? AND event IN
                ('ENTERQUEUE','CONNECT','ABANDON','EXITWITHTIMEOUT','EXITEMPTY','EXITWITHKEY')
                ORDER BY time, id");
        }
        $statement->execute([$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
        foreach ($statement as $row) {
            $event = (string) $row['event'];
            $time = cdr_ts((string) $row['time']);
            $agent = $full ? cdr_analytics_agent((string) ($row['agent'] ?? '')) : '';
            if ($event === 'ENTERQUEUE') {
                $callid = (string) $row['callid'];
                if ($callid !== '') $open[$callid] = ['time' => $time];
                continue;
            }
            if ($full && $event === 'RINGNOANSWER') {
                if ($agent !== '') {
                    $agents[$agent] ??= ['answered' => 0, 'waitSum' => 0, 'queueMissed' => 0, 'pause' => 0, 'pauseCount' => 0];
                    $agents[$agent]['queueMissed']++;
                }
                continue;
            }
            if ($full && $event === 'PAUSE') {
                if ($agent !== '') $pauseOpen[$agent] = ['start' => $time, 'reason' => trim((string) $row['data1'])];
                continue;
            }
            if ($full && $event === 'UNPAUSE') {
                if ($agent !== '' && isset($pauseOpen[$agent])) {
                    $pauses[] = ['extension' => $agent, 'start' => $pauseOpen[$agent]['start'],
                        'end' => $time, 'reason' => $pauseOpen[$agent]['reason']];
                    unset($pauseOpen[$agent]);
                }
                continue;
            }
            $kind = match ($event) {
                'CONNECT' => 'answered', 'ABANDON' => 'abandoned', 'EXITWITHTIMEOUT' => 'timeout',
                'EXITEMPTY' => 'empty', 'EXITWITHKEY' => 'key', default => '',
            };
            if ($kind === '') continue;
            $callid = (string) $row['callid'];
            $entry = $open[$callid] ?? null;
            $wait = (int) ($kind === 'answered' ? $row['data1'] : $row['data3']);
            if ($wait <= 0 && $entry !== null) $wait = max(0, (int) round($time - $entry['time']));
            unset($open[$callid]);
            $sum[$kind]++;
            $waitSum[$kind] += $wait;
            if ($kind === 'answered') {
                $result['maxWait'] = max($result['maxWait'], $wait);
                if ($wait <= $sla) $result['within']++;
                if ($full && $agent !== '') {
                    $agents[$agent] ??= ['answered' => 0, 'waitSum' => 0, 'queueMissed' => 0, 'pause' => 0, 'pauseCount' => 0];
                    $agents[$agent]['answered']++;
                    $agents[$agent]['waitSum'] += $wait;
                }
            }
        }
    } catch (PDOException $error) {
        $result['available'] = false;
        error_log('cdrviewer: queue analytics unavailable: ' . $error->getMessage());
    }
    if ($full) {
        $pauseEnd = min($end->getTimestamp(), time());
        foreach ($pauseOpen as $agent => $pause) {
            if ($pauseEnd > $pause['start']) {
                $pauses[] = ['extension' => $agent, 'start' => $pause['start'], 'end' => $pauseEnd, 'reason' => $pause['reason']];
            }
        }
        $byAgent = [];
        foreach ($pauses as $pause) $byAgent[$pause['extension']][] = $pause;
        $rows = [];
        foreach ($byAgent as $agent => $items) {
            usort($items, fn($a, $b) => $a['start'] <=> $b['start']);
            $merged = [];
            foreach ($items as $item) {
                $last = array_key_last($merged);
                if ($last !== null && $item['start'] <= $merged[$last]['end']) {
                    $merged[$last]['end'] = max($merged[$last]['end'], $item['end']);
                    if ($merged[$last]['reason'] === '') $merged[$last]['reason'] = $item['reason'];
                } else {
                    $merged[] = $item;
                }
            }
            $seconds = 0;
            foreach ($merged as $item) {
                $duration = max(0, (int) round($item['end'] - $item['start']));
                if ($duration <= 0) continue;
                $seconds += $duration;
                $rows[] = ['extension' => $agent, 'start' => date('Y-m-d H:i:s', (int) $item['start']),
                    'end' => date('Y-m-d H:i:s', (int) $item['end']), 'seconds' => $duration, 'reason' => $item['reason']];
            }
            $agents[$agent] ??= ['answered' => 0, 'waitSum' => 0, 'queueMissed' => 0, 'pause' => 0, 'pauseCount' => 0];
            $agents[$agent]['pause'] = $seconds;
            $agents[$agent]['pauseCount'] = count($merged);
        }
        usort($rows, fn($a, $b) => $b['start'] <=> $a['start']);
        $result['pauses'] = array_slice($rows, 0, 200);
    }
    $result['agents'] = $full ? $agents : [];
    $result['total'] = array_sum($sum);
    $result['avgWait'] = $sum['answered'] ? (int) round($waitSum['answered'] / $sum['answered']) : 0;
    $result['withinPercent'] = $sum['answered'] ? (int) round($result['within'] / $sum['answered'] * 100) : 0;
    foreach (['abandoned' => 'abandonAvgWait', 'timeout' => 'timeoutAvgWait', 'empty' => 'emptyAvgWait', 'key' => 'keyAvgWait'] as $kind => $target) {
        $result[$kind] = $sum[$kind];
        $result[$target] = $sum[$kind] ? (int) round($waitSum[$kind] / $sum[$kind]) : 0;
    }
    $result['answered'] = $sum['answered'];
    return $result;
}

function cdr_analytics_agent(string $agent): string
{
    return cdr_is_extension($agent) ? $agent : cdr_channel_extension($agent);
}

/** Missed calls of the current day and later outgoing calls to the same number. */
function cdr_analytics_today_callbacks(DateTimeImmutable $start, DateTimeImmutable $end, bool $light = false): array
{
    $missed = $outgoing = [];
    foreach (cdr_matching_calls(cdr_plan($start, $end), 500, $light) as [$call]) {
        if ($call['direction'] === 'in' && $call['status'] !== 'ANSWERED' && !cdr_is_extension((string) $call['src'])) {
            $missed[] = ['time' => (int) strtotime($call['calldate']), 'number' => (string) $call['src']];
        }
        if ($call['direction'] === 'out' && !cdr_is_extension((string) $call['dst'])) {
            $outgoing[(string) $call['dst']][] = (int) strtotime($call['calldate']);
        }
    }
    return cdr_analytics_callbacks($missed, $outgoing);
}

/** Missed incoming calls and the first later outgoing call to the same number inside the period. */
function cdr_analytics_callbacks(array $missed, array $outgoing, bool $keepNumbers = true): array
{
    $result = ['missed' => count($missed), 'withoutCallback' => 0, 'uniqueCount' => 0,
        'withoutUniqueCount' => 0, 'callbackCount' => 0, 'callbackAvgMinutes' => 0,
        'withoutNumbers' => [], 'buckets' => ['15' => 0, '60' => 0, 'more' => 0]];
    $unique = $withoutUnique = [];
    foreach ($outgoing as &$times) sort($times);
    unset($times);
    $sum = 0;
    foreach ($missed as $item) {
        $number = (string) $item['number'];
        if ($number === '') continue;
        $unique[$number] = true;
        $times = $outgoing[$number] ?? [];
        $lo = 0;
        $hi = count($times);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($times[$mid] < $item['time']) $lo = $mid + 1; else $hi = $mid;
        }
        $found = $lo < count($times) ? $times[$lo] : null;
        if ($found === null) {
            $result['withoutCallback']++;
            $withoutUnique[$number] = true;
            if ($keepNumbers) $result['withoutNumbers'][] = ['number' => $number, 'time' => date('Y-m-d H:i:s', $item['time'])];
            continue;
        }
        $minutes = max(0, (int) round(($found - $item['time']) / 60));
        $sum += $minutes;
        $result['callbackCount']++;
        if ($minutes <= 15) $result['buckets']['15']++;
        elseif ($minutes <= 60) $result['buckets']['60']++;
        else $result['buckets']['more']++;
    }
    $result['uniqueCount'] = count($unique);
    $result['withoutUniqueCount'] = count($withoutUnique);
    $result['callbackAvgMinutes'] = $result['callbackCount'] ? (int) round($sum / $result['callbackCount']) : 0;
    return $result;
}

/** Maximum simultaneous bridged conversations per day from CEL BRIDGE_ENTER/BRIDGE_EXIT. */
function cdr_analytics_peak(DateTimeImmutable $start, DateTimeImmutable $end): array
{
    try {
        $statement = cdr_pdo()->prepare("SELECT eventtime, eventtype, extra FROM cel
            WHERE eventtime >= ? AND eventtime < ? AND eventtype IN ('BRIDGE_ENTER','BRIDGE_EXIT')
            ORDER BY eventtime, id");
        $statement->execute([$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')]);
    } catch (PDOException $error) {
        error_log('cdrviewer: peak analytics unavailable: ' . $error->getMessage());
        return [];
    }
    $counts = $max = [];
    $active = 0;
    $day = '';
    foreach ($statement as $row) {
        $date = substr((string) $row['eventtime'], 0, 10);
        if ($date !== $day) {
            $day = $date;
            $max[$day] ??= ['day' => $day, 'max' => $active, 'at' => '00:00'];
        }
        $extra = json_decode((string) ($row['extra'] ?? '') ?: '{}', true) ?: [];
        $bridge = (string) ($extra['bridge_id'] ?? '');
        if ($bridge === '') continue;
        if ($row['eventtype'] === 'BRIDGE_ENTER') {
            $counts[$bridge] = ($counts[$bridge] ?? 0) + 1;
            if ($counts[$bridge] === 1) $active++;
        } elseif (($counts[$bridge] ?? 0) > 0) {
            $counts[$bridge]--;
            if ($counts[$bridge] === 0) $active--;
        }
        if ($active > $max[$day]['max']) {
            $max[$day] = ['day' => $day, 'max' => $active, 'at' => substr((string) $row['eventtime'], 11, 5)];
        }
    }
    ksort($max);
    return array_values($max);
}

/** Lightweight totals for one employee; individual calls are never returned. */
function cdr_employee_analytics(DateTimeImmutable $start, DateTimeImmutable $end, string $extension): array
{
    $summary = cdr_summary_new();
    foreach (cdr_matching_calls(cdr_plan($start, $end)) as [$call]) {
        if ((string) $call['extension'] !== $extension) continue;
        cdr_summary_add($summary, $call);
    }
    return cdr_summary_finish($summary);
}

/** One visible outcome per call; the table label, the CSV and the status filter read the same key. */
function cdr_result_key(array $call): string
{
    $status = (string) ($call['status'] ?? '');
    if ($status === 'ANSWERED') {
        if ((string) ($call['answeredBy'] ?? '') !== '') return 'answered';
        return ($call['direction'] ?? '') === 'in' ? 'answered-nobody' : 'answered';
    }
    $outcome = is_array($call['queue'] ?? null) ? (string) ($call['queue']['outcome'] ?? '') : '';
    // The caller hung up inside the queue, or nobody ever picked up the queue call.
    if ($outcome === 'abandoned') return 'left-in-queue';
    if ($outcome === 'timeout' || $outcome === 'empty') return 'queue-no-answer';
    if ($status === 'BUSY') return 'busy';
    if ($status === 'FAILED') return 'failed';
    // No queue events: the caller left before reaching the queue, or an outgoing call was not answered.
    return ($call['direction'] ?? '') === 'in' ? 'left-before-queue' : 'no-answer';
}

/** Operator-facing outcome: who actually took the call, not just the Asterisk disposition. */
function cdr_result_label(array $call): string
{
    $key = cdr_result_key($call);
    if ($key === 'answered') {
        return (string) ($call['answeredBy'] ?? '') !== '' ? "Ответил {$call['answeredBy']}" : 'Отвечен';
    }
    return CDR_RESULT_LABELS[$key];
}

function cdr_csv_cell(mixed $value): string
{
    $text = (string) ($value ?? '');
    // Quoting alone does not protect spreadsheets from formula injection; byte patterns also cover NBSP and BOM.
    if (preg_match('/^(?:\s|\xC2\xA0|\xEF\xBB\xBF)*[=+\-@]/', $text) || preg_match('/^[\t\r\n]/', $text)) {
        $text = "'$text";
    }
    return '"' . str_replace('"', '""', $text) . '"';
}

function cdr_csv_header(?array $scope = null): array
{
    $scope ??= cdr_journal_scope_all();
    $header = CDR_CSV_HEADER;
    if (empty($scope['canReadComments'])) array_pop($header);
    return $header;
}

function cdr_csv_row(array $call, ?array $scope = null): string
{
    $scope ??= cdr_journal_scope_all();
    $cells = [$call['id'], substr($call['calldate'], 0, 10),
        substr($call['calldate'], 11, 5), CDR_DIRECTION_LABELS[$call['direction']] ?? '', $call['src'], $call['dst'],
        $call['operator'], cdr_result_label($call), ($call['talkKnown'] ?? true) === false ? '' : $call['billsec']];
    if (!empty($scope['canReadComments'])) $cells[] = $call['comment'];
    return implode(';', array_map('cdr_csv_cell', $cells));
}

/** Sends every matching call as CSV in chunks; headers go out only after the search has succeeded. */
function cdr_export_csv(DateTimeImmutable $start, DateTimeImmutable $end, array $query, string $name,
    ?array $scope = null): never
{
    $scope ??= cdr_journal_scope_all();
    $plan = cdr_plan($start, $end, $query, $scope);
    [$index] = cdr_index($plan, ...cdr_sort_options($query));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-CDR-Count: ' . count($index));
    echo "\u{FEFF}" . implode(';', array_map('cdr_csv_cell', cdr_csv_header($scope)));
    foreach (array_chunk($index, 500) as $entries) {
        foreach (cdr_calls_for($plan, $entries) as $call) {
            echo "\r\n" . cdr_csv_row($call, $scope);
        }
        flush();
    }
    exit;
}

/**
 * Case-insensitive comparison that mirrors the SQL LIKE operators the same filter names use.
 * PCRE case folding is used because the servers run PHP without the mbstring extension.
 */
function cdr_text_matches(string $value, string $needle, string $mode): bool
{
    $quoted = preg_quote($needle, '~');
    $pattern = match ($mode) {
        'begins' => '~\A' . $quoted . '~iu',
        'ends' => '~' . $quoted . '\z~iu',
        'exact' => '~\A' . $quoted . '\z~iu',
        default => '~' . $quoted . '~iu',
    };
    $matched = preg_match($pattern, $value);
    if ($matched !== false) {
        return $matched === 1;
    }
    // A stored row with broken UTF-8 must still be reachable, so fall back to a byte comparison.
    $value = strtolower($value);
    $needle = strtolower($needle);
    return match ($mode) {
        'begins' => str_starts_with($value, $needle),
        'ends' => str_ends_with($value, $needle),
        'exact' => $value === $needle,
        default => str_contains($value, $needle),
    };
}

/**
 * Final filter decision for one whole call: every control is compared with the value the journal prints
 * in its column, so one row always answers one query and negation removes the whole call.
 */
function cdr_matches_call(array $call, array $query, bool $recorded = false): bool
{
    if ($recorded && empty($call['recording'])) {
        return false;
    }
    $conditions = [];
    foreach (CDR_TEXT_FILTERS as $field) {
        $values = cdr_filter_values($field, $query);
        if (!$values) {
            continue;
        }
        $value = (string) ($call[CDR_FILTER_KEYS[$field]] ?? '');
        $mode = (string) ($query[$field . '_mod'] ?? 'contains');
        $matched = false;
        foreach ($values as $item) {
            $mask = in_array($field, CDR_NUMBER_FILTERS, true) && str_starts_with($item, '_');
            $matched = $matched || ($mask
                ? (bool) preg_match('~' . cdr_number_mask($item) . '~uD', $value)
                : cdr_text_matches($value, $item, $mode));
        }
        $conditions[] = !empty($query[$field . '_neg']) ? !$matched : $matched;
    }
    foreach (['billsec', 'duration'] as $field) {
        foreach (['min', 'max'] as $suffix) {
            $raw = trim((string) ($query["{$field}_$suffix"] ?? ''));
            if ($raw === '') continue;
            $known = $field !== 'billsec' || ($call['talkKnown'] ?? true);
            $conditions[] = $known && ($suffix === 'min' ? (int) $call[$field] >= (int) $raw
                : (int) $call[$field] <= (int) $raw);
        }
    }
    if (trim((string) ($query['result'] ?? '')) !== '') {
        // The status column prints a derived outcome, so the filter compares that same derivation.
        $equal = cdr_result_key($call) === $query['result'];
        $conditions[] = !empty($query['result_neg']) ? !$equal : $equal;
    }
    return !$conditions || (($query['mode'] ?? 'all') === 'any'
        ? in_array(true, $conditions, true) : !in_array(false, $conditions, true));
}
function cdr_send_file(string $path, bool $download, bool $noStore = false): never
{
    $size = (int) filesize($path);
    $start = 0;
    $end = $size - 1;
    $types = ['mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'gsm' => 'audio/x-gsm'];
    $name = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path));
    header('Content-Type: ' . ($types[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . "; filename=\"$name\"");
    header('Accept-Ranges: bytes');
    header('Cache-Control: ' . ($noStore ? 'no-store' : 'private, max-age=3600'));
    header('X-Content-Type-Options: nosniff');
    if (isset($_SERVER['HTTP_RANGE'])) {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', $_SERVER['HTTP_RANGE'], $match) || $match[1] . $match[2] === '') {
            $start = $size;
        } elseif ($match[1] === '') {
            $start = max(0, $size - (int) $match[2]);
        } else {
            $start = (int) $match[1];
            if ($match[2] !== '') {
                $end = min((int) $match[2], $size - 1);
            }
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    header('Content-Length: ' . ($end - $start + 1));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
        exit;
    }
    set_time_limit(0);
    $handle = fopen($path, 'rb');
    fseek($handle, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($handle) && !connection_aborted()) {
        $chunk = fread($handle, min(65536, $left));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
        flush();
    }
    fclose($handle);
    exit;
}
