<?php
declare(strict_types=1);

/*
 * CDRViewer checklist. Read-only: changes nothing in the database, Asterisk or files.
 * Run as the PHP-FPM user so file and database rights match the website:
 *   sudo -u www-data php deploy/check.php [--url=http://cdrviewer.example/]
 * Another config file: sudo -u www-data env CDRVIEWER_CONFIG=/path/config.php php deploy/check.php
 * Real phone numbers, call rows and secrets are never printed.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__);
$options = getopt('', ['url:']);
$failures = 0;
$warnings = 0;

function section(string $title): void { echo "\n== $title\n"; }
function ok(string $text): void { echo "  OK    $text\n"; }
function info(string $text): void { echo "  INFO  $text\n"; }
function warn(string $text, string $hint = ''): void
{
    global $warnings;
    $warnings++;
    echo "  WARN  $text\n" . ($hint !== '' ? "        → $hint\n" : '');
}
function fail(string $text, string $hint = ''): void
{
    global $failures;
    $failures++;
    echo "  FAIL  $text\n" . ($hint !== '' ? "        → $hint\n" : '');
}
function short(Throwable $error): string
{
    return preg_replace('/\s+/', ' ', substr($error->getMessage(), 0, 300));
}

$osRelease = @file_get_contents('/etc/os-release') ?: '';
$rhelLike = (bool) preg_match('/ID_LIKE=.*(rhel|fedora|centos)|ID="?(rocky|almalinux|centos|rhel|oracle)/i', $osRelease);
$pkgPhp = $rhelLike ? 'dnf install php-fpm php-cli' : 'apt install php-fpm php-cli';
$pkgMysql = $rhelLike ? 'dnf install php-mysqlnd' : 'apt install php-mysql';
$pkgCommon = $rhelLike ? 'dnf install php-common' : 'apt install php-common';
$webUser = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data') : 'www-data';
$webGroup = function_exists('posix_getgrgid') ? (posix_getgrgid(posix_getegid())['name'] ?? $webUser) : $webUser;

section('PHP');
$user = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user();
info("проверка выполняется от пользователя $user");
if ($user === 'root') {
    warn('проверка запущена от root: права файлов и каталогов не совпадут с сайтом',
        "запустите от пользователя PHP-FPM: sudo -u $webUser php deploy/check.php");
}
version_compare(PHP_VERSION, '8.1.0', '>=') ? ok('PHP ' . PHP_VERSION)
    : fail('PHP ' . PHP_VERSION . ': нужен PHP 8.1 или новее', $pkgPhp);
$missing = array_filter(['pdo', 'pdo_mysql', 'session', 'json', 'ctype', 'pcre'], fn($name) => !extension_loaded($name));
$missing ? fail('нет модулей PHP: ' . implode(', ', $missing), "$pkgMysql (PDO MySQL); перезапустите PHP-FPM")
    : ok('модули PHP: pdo_mysql, session, json, ctype, pcre');
extension_loaded('posix') ? ok('модуль posix (сброс пароля admin)')
    : warn('нет модуля posix: не будет работать deploy/reset-admin.sh', $pkgCommon);

section('Файлы и настройки');
require $root . '/src/cdr.php';
require $root . '/src/extensions.php';
require $root . '/src/auth.php';
require_once $root . '/src/access.php';
require_once $root . '/src/maintenance.php';
$isRoot = $user === 'root';
foreach (['src', 'public', 'deploy'] as $dir) {
    $dirWritable = $isRoot ? ((fileperms("$root/$dir") & 0002) !== 0) : is_writable("$root/$dir");
    if ($dirWritable) {
        warn("$root/$dir доступен на запись пользователю $user", "chown -R root:root $root; chmod -R go-w $root");
    }
}
$configPath = cdr_config_path();
$config = null;
if (!is_file($configPath)) {
    fail("нет файла настроек $configPath", "cp $root/deploy/config.example.php $configPath и заполните его");
} elseif (!is_readable($configPath)) {
    fail("$configPath недоступен на чтение", "chown root:$webGroup $configPath; chmod 640 $configPath");
} else {
    try {
        $config = cdr_settings();
        ok("настройки $configPath");
    } catch (Throwable $error) {
        fail("$configPath: " . short($error));
    }
    $configWritable = $isRoot ? ((fileperms($configPath) & 0002) !== 0) : is_writable($configPath);
    if ($configWritable) {
        fail("$configPath доступен веб-серверу на запись", "chown root:$webGroup $configPath; chmod 640 $configPath");
    }
    if (fileperms($configPath) & 0004) {
        warn("$configPath читают все пользователи сервера, а в нём пароли", "chmod 640 $configPath");
    }
}
if ($config === null) {
    echo "\nИсправьте файл config.php и повторите проверку. Остальные проверки пропущены\n";
    exit(1);
}
$data = cdr_data_dir();
$public = realpath("$root/public");
if ($public !== false && str_starts_with((realpath($data) ?: $data) . '/', "$public/")) {
    fail("каталог данных $data находится внутри public/ и может отдаваться веб-сервером");
} elseif (is_dir($data) && ($isRoot ? ((fileperms($data) & 0020) !== 0) : is_writable($data))) {
    ok("каталог данных $data доступен на запись");
} else {
    fail("каталог данных $data отсутствует или недоступен на запись",
        "install -d -o root -g $webGroup -m 770 $data");
}

section('Персональный доступ к журналу');
try {
    $operators = cdr_operators_store();
    $policy = cdr_access_policy_state($operators);
    if (!$policy['initialized']) {
        info('обычный режим доступа (персональные права не активировались)');
    } else {
        info('режим: ' . ($policy['mode'] === 'personal' ? 'персональные права' : 'обычный') . ', ревизия ' . $policy['revision']);
        $counts = array_fill_keys(['none', 'own', 'all', 'departments', 'masks', 'combined', 'error'], 0);
        $invalid = 0;
        foreach ($operators['users'] as $login => $item) {
            $role = (string) $login === 'admin' ? 'admin' : cdr_user_role($item);
            if ($role === 'admin') continue;
            $parsed = cdr_journal_access_parse($item['journalAccess'] ?? null, (string) $item['extension']);
            if (!$parsed['ok']) { $invalid++; $counts['error']++; continue; }
            $access = $parsed['access'];
            if ($access['mode'] === 'own' && $item['extension'] === '') $invalid++;
            $counts[$access['mode']] = ($counts[$access['mode']] ?? 0) + 1;
        }
        info('кабинеты по областям: нет доступа ' . $counts['none'] . ', свои ' . $counts['own']
            . ', все ' . $counts['all'] . ', отделы ' . $counts['departments']
            . ', маски ' . $counts['masks'] . ', отделы и маски ' . $counts['combined']);
        if ($policy['mode'] === 'personal') {
            if ($invalid > 0) fail("некорректные персональные правила: $invalid", 'исправьте настройки в личном кабинете администратора');
            else ok('персональные правила корректны');
            $sections = cdr_access_effective_sections(cdr_access_settings_strict(), $policy);
            if (!$sections['calls']) fail('в персональном режиме журнал не защищён от гостей', 'проверьте access.json');
            else ok('журнал требует входа');
            if (!empty($policy['recovery'])) fail('journalPolicy отсутствует в operators.json после активации персональных прав', 'восстановите operators.json из резервной копии');
        }
    }
} catch (Throwable $error) {
    fail('хранилище операторов или политики повреждено: ' . short($error), 'восстановите operators.json из резервной копии');
}

section('Резервные копии и обслуживание');
try {
    $backupSetting = cdr_backup_dir();
    try {
        $keep = cdr_backup_keep();
        ok("политика хранения резервных копий: последние $keep");
    } catch (Throwable $error) {
        warn('некорректная настройка backup_keep: ' . $error->getMessage(),
            'укажите целое число от 1 до 100; автоматическое удаление старых копий отключено');
    }
    try {
        $backupReal = cdr_maintenance_validate_backup_dir($backupSetting);
        ok("каталог резервных копий доступен: $backupReal");
    } catch (Throwable $error) {
        warn('серверные резервные копии недоступны: ' . $error->getMessage(),
            "создайте каталог backup_dir с владельцем root:$webGroup и правами 770 или измените backup_dir в config.php");
    }
} catch (Throwable $error) {
    warn('некорректная настройка backup_dir: ' . $error->getMessage(),
        'укажите абсолютный путь вне public/, приложения, данных и записей');
}
if (cdr_maintenance_find_tool(['/usr/bin/tar', '/bin/tar']) === null) {
    warn('tar не найден: резервные копии и обновление недоступны', 'установите пакет tar');
} else {
    ok('tar доступен');
}
if (cdr_maintenance_find_tool(['/usr/bin/gzip', '/bin/gzip']) === null) {
    warn('gzip не найден: резервные копии недоступны', 'установите пакет gzip');
} else {
    ok('gzip доступен');
}
if (!function_exists('proc_open')) {
    warn('proc_open недоступен: резервные копии недоступны', 'разрешите proc_open в php.ini для PHP-FPM');
}
$phpHttps = filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)
    && in_array('https', stream_get_wrappers(), true);
$curlFallback = function_exists('proc_open')
    && cdr_maintenance_find_tool(['/usr/bin/curl', '/bin/curl']) !== null;
$phpHttps || $curlFallback ? ok('HTTPS-транспорт для проверки версии доступен')
    : warn('проверка версии недоступна: нужен allow_url_fopen с обёрткой https или curl при доступном proc_open',
        'включите allow_url_fopen и openssl в php.ini или установите curl и разрешите proc_open');

section('База данных');
$pdo = null;
if ($config !== null) {
    try {
        $pdo = cdr_pdo();
        ok('подключение: ' . $pdo->query('SELECT VERSION()')->fetchColumn() . ', база ' . $pdo->query('SELECT DATABASE()')->fetchColumn());
    } catch (Throwable $error) {
        fail('нет подключения к БД: ' . short($error),
            'проверьте раздел db в config.php, доступ по сети и права пользователя (README: «Пользователь БД»)');
    }
}
if ($pdo) {
    $columns = [];
    foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('cdr', 'cel', 'queue_log')") as $row) {
        $columns[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
    }
    $required = [
        'cdr' => ['id', 'calldate', 'clid', 'src', 'dst', 'dcontext', 'channel', 'dstchannel', 'lastapp', 'duration',
            'billsec', 'disposition', 'uniqueid', 'linkedid', 'accountcode', 'userfield', 'recordingfile'],
        'cel' => ['id', 'eventtype', 'eventtime', 'cid_num', 'exten', 'channame', 'appname', 'appdata', 'uniqueid', 'linkedid', 'extra'],
        'queue_log' => ['id', 'time', 'callid', 'queuename', 'agent', 'event', 'data1', 'data2', 'data3'],
    ];
    $hints = [
        'cdr' => 'создайте таблицу по deploy/sql/cdr.sql и настройте cdr_adaptive_odbc (README: «Asterisk: запись в БД»)',
        'cel' => 'deploy/sql/cel.sql и cel_odbc; без CEL карточка звонка будет без этапов',
        'queue_log' => 'deploy/sql/queue_log.sql и extconfig/logger; без него нет итогов очереди',
    ];
    $timeColumns = ['cdr' => 'calldate', 'cel' => 'eventtime', 'queue_log' => 'time'];
    foreach ($required as $table => $names) {
        $absent = array_diff($names, $columns[$table] ?? []);
        $report = $table === 'cdr' ? 'fail' : 'warn';
        if (!isset($columns[$table])) {
            $report("нет таблицы $table", $hints[$table]);
            continue;
        }
        if ($absent) {
            $report("в $table нет полей: " . implode(', ', $absent), $hints[$table]);
            continue;
        }
        try {
            $latest = $pdo->query("SELECT MAX(`{$timeColumns[$table]}`) FROM `$table`")->fetchColumn();
            if ($latest === null) {
                warn("таблица $table пуста: Asterisk ещё не записал в неё данные", $hints[$table]);
            } else {
                $age = (int) round((time() - strtotime((string) $latest)) / 60);
                ok("таблица $table, последняя запись " . ($age < 1 ? 'меньше минуты' : "$age мин") . ' назад');
            }
        } catch (PDOException $error) {
            $report("нет права SELECT на $table", "GRANT SELECT ON <база>.$table TO <пользователь>");
        }
    }
    $indexes = $pdo->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cdr' AND SEQ_IN_INDEX = 1")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['calldate', 'linkedid'] as $column) {
        if (!in_array($column, $indexes, true)) {
            warn("нет индекса cdr.$column: поиск за большой период будет медленным", "CREATE INDEX idx_$column ON cdr ($column)");
        }
    }
    $grants = implode("\n", $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN));
    $database = preg_quote((string) $pdo->query('SELECT DATABASE()')->fetchColumn(), '/');
    $update = preg_match("/GRANT[^\\n]*(ALL PRIVILEGES|UPDATE)[^\\n]* ON (`?$database`?\\.(`?cdr`?|\\*)|\\*\\.\\*) TO/i", $grants);
    $update ? ok('право UPDATE (userfield) на cdr: комментарии сохраняются')
        : warn('нет права UPDATE (userfield) на cdr: комментарии не сохранятся', 'GRANT UPDATE (userfield) ON <база>.cdr TO <пользователь>');
    preg_match_all('/GRANT (.+?) ON /', $grants, $matches);
    $extra = [];
    foreach ($matches[1] as $list) {
        foreach (preg_split('/,\s*(?![^(]*\))/', $list) as $privilege) {
            $name = strtoupper(trim(preg_replace('/\s*\(.*\)/', '', $privilege)));
            if (!in_array($name, ['SELECT', 'UPDATE', 'USAGE'], true)) {
                $extra[$name] = true;
            }
        }
    }
    if ($extra) {
        warn('у пользователя БД лишние права: ' . implode(', ', array_keys($extra)),
            'CDRViewer нужны только SELECT на cdr, cel, queue_log и UPDATE (userfield) на cdr');
    }
    $shift = abs(strtotime((string) $pdo->query('SELECT NOW()')->fetchColumn()) - time());
    if ($shift > 120) {
        warn('время СУБД отличается от времени PHP на ' . round($shift / 60) . ' мин',
            'выровняйте часовые пояса ОС, MariaDB (перезапуск после смены пояса) и date.timezone в PHP');
    }
}

section('Записи разговоров');
$recordings = (string) ($config['recordings'] ?? '');
if ($recordings === '') {
    info('recordings не задан: прослушивание записей отключено');
} elseif (!is_dir($recordings)) {
    warn("каталог записей $recordings не найден — прослушивание недоступно",
        'укажите существующий каталог в recordings или оставьте recordings пустым, если аудио не нужно');
} elseif ($pdo) {
    try {
        $files = $pdo->query("SELECT recordingfile, calldate FROM cdr WHERE recordingfile <> '' ORDER BY calldate DESC LIMIT 50")->fetchAll();
        $found = count(array_filter($files, fn($row) => cdr_recording_path($row['recordingfile'], $row['calldate']) !== null));
        if (!$files) {
            info('в CDR пока нет звонков с записью (cdr.recordingfile пуст)');
        } elseif ($found) {
            ok("доступны записи $found из " . count($files) . ' последних звонков с записью');
        } else {
            fail('файлы последних записей не найдены или недоступны на чтение',
                "дайте $user право чтения файлов и прохода (x) по каталогам $recordings, проверьте путь в recordingfile");
        }
    } catch (Throwable $error) {
        fail('не удалось проверить записи: ' . short($error));
    }
}

section('AMI: очереди и внутренние абоненты');
$ami = null;
if (!is_array($config['ami'] ?? null)) {
    info('AMI не настроен: живая очередь, абоненты и пауза отключены');
} else {
    try {
        $ami = cdr_ami_config();
        if (!in_array($ami['host'], ['127.0.0.1', 'localhost', '[::1]'], true)) {
            info('AMI по сети: трафик не шифруется, ограничьте permit/deny и доступ к порту межсетевым экраном');
        }
        $socket = cdr_ami_login($ami, $ami['username'], $ami['secret'], microtime(true) + 5);
        ok("вход AMI-пользователя {$ami['username']}@{$ami['host']}:{$ami['port']}");
        try {
            $discovery = cdr_ami_discover($socket, microtime(true) + 8);
            $extensions = $discovery['extensions'];
            $queueNames = array_column($discovery['queues'], 'name');
            if ($queueNames) {
                ok('очереди в Asterisk: ' . count($queueNames) . ' (' . implode(', ', array_slice($queueNames, 0, 8))
                    . (count($queueNames) > 8 ? ', …' : '') . ')');
            } else {
                warn('в Asterisk не найдено очередей', 'проверьте queues.conf');
            }
            if ($extensions) {
                ok('PJSIP-эндпоинты и участники очередей: ' . count($extensions));
                $devices = array_column(cdr_ami_device_states($socket, $extensions, microtime(true) + 8), 'state', 'device');
                cdr_ami_list($socket, ['Action' => 'CoreShowChannels'], microtime(true) + 8);
                $unknown = array_keys(array_filter($extensions,
                    fn(array $item): bool => in_array(strtoupper($devices[$item['device']] ?? 'UNKNOWN'), ['UNKNOWN', 'INVALID'], true)));
                $unknown ? warn('Asterisk не знает устройства абонентов: ' . implode(', ', array_slice($unknown, 0, 12)),
                    'проверьте PJSIP-эндпоинты и их регистрацию') : ok('устройства всех ' . count($extensions) . ' абонентов найдены');
            } else {
                warn('PJSIP-эндпоинты не найдены', 'проверьте pjsip.conf и его includes');
            }
        } catch (RuntimeException $error) {
            fail('AMI: ' . short($error), str_contains($error->getMessage(), 'Permission denied')
                ? "проверьте права пользователя {$ami['username']} в manager.conf: read = call,system,reporting, write = agent,originate,call,system,reporting" : '');
        } finally {
            fclose($socket);
        }
    } catch (Throwable $error) {
        fail('AMI: ' . short($error), 'проверьте раздел ami в config.php, пользователя в manager.conf, permit и доступ к порту');
    }
    if ($ami) {
        $control = cdr_ami_role_credentials($ami, 'control');
        if ($control === null) {
            info('пауза из личного кабинета отключена: не заданы control_username/control_secret');
        } elseif ($control[0] === $ami['username']) {
            ok("пауза: общий AMI-пользователь {$control[0]}");
            info('право QueuePause не проверяется командой управления; нужен write = agent в manager.conf');
        } else {
            try {
                $socket = cdr_ami_login($ami, $control[0], $control[1], microtime(true) + 5);
                try {
                    ok("вход пользователя паузы {$control[0]}");
                    info('право QueuePause не проверяется командой управления; проверьте вручную read = none, write = agent в manager.conf');
                } finally {
                    fclose($socket);
                }
            } catch (Throwable $error) {
                warn('AMI пауза: ' . short($error), 'проверьте control_username и control_secret в config.php');
            }
        }
        $monitor = cdr_ami_role_credentials($ami, 'monitor');
        if ($monitor === null) {
            info('прослушивание и подсказка отключены: не заданы monitor_username/monitor_secret');
        } elseif ($monitor[0] === $ami['username']) {
            ok("прослушивание и подсказка: общий AMI-пользователь {$monitor[0]}");
            info('прослушиванию нужны read = call,system,reporting и write = originate,call,system,reporting');
        } else {
            try {
                $socket = cdr_ami_login($ami, $monitor[0], $monitor[1], microtime(true) + 5);
                try {
                    ok("вход пользователя прослушивания {$monitor[0]}");
                    info('прослушиванию нужны read = call,system,reporting и write = originate,call,system,reporting');
                } finally {
                    fclose($socket);
                }
            } catch (Throwable $error) {
                warn('AMI прослушивание: ' . short($error), 'проверьте monitor_username, monitor_secret и права в manager.conf');
            }
        }
    }
}

section('Веб-сервер');
$url = rtrim((string) ($options['url'] ?? ''), '/');
if ($url === '') {
    info('адрес сайта не задан: добавьте --url=http://адрес/ для проверки страниц и закрытых путей');
} else {
    $get = function (string $path) use ($url): array {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30, 'follow_location' => 0]]);
        $body = @file_get_contents($url . $path, false, $context, 0, 2000000);
        $status = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m) ? (int) $m[1] : 0;
        $type = '';
        foreach ($http_response_header ?? [] as $header) {
            if (stripos($header, 'Content-Type:') === 0) $type = trim(substr($header, 13));
        }
        return [$status, $type, (string) $body];
    };
    $today = date('Y-m-d');
    foreach (['/' => 'text/html', '/assets/app.js' => 'javascript', "/api.php?from=$today&to=$today" => 'application/json',
        '/queue.php' => 'application/json'] as $path => $type) {
        [$status, $contentType] = $get($path);
        $apiPath = in_array($path, ['/queue.php'], true) || str_starts_with($path, '/api.php');
        $personalWeb = isset($policy) && ($policy['mode'] ?? 'standard') === 'personal';
        $okStatus = $apiPath ? in_array($status, $personalWeb && str_starts_with($path, '/api.php')
            ? [401, 403] : [200, 401, 403, 503], true) : $status === 200;
        $okType = $type === 'javascript'
            ? ($contentType === '' || stripos($contentType, 'javascript') !== false)
            : ($status === 401 || $status === 403 || str_starts_with($contentType, $type));
        $okStatus && $okType ? ok('HTTP ' . strtok($path, '?') . ": $status")
            : fail('HTTP ' . strtok($path, '?') . ": $status $contentType", 'проверьте виртуальный хост, корень public/ и PHP-FPM (README: «Веб-сервер»)');
    }
    $open = array_filter(['/src/cdr.php', '/deploy/check.php', '/README.md', '/.git/config', '/data/operators.json', '/tests/auth.test.php'],
        fn($path) => !in_array($get($path)[0], [403, 404], true));
    $open ? fail('доступны служебные пути: ' . implode(', ', $open), 'корнем сайта должен быть только каталог public/')
        : ok('служебные файлы закрыты');
}

echo "\nИтог: " . ($failures ? "ошибок $failures" : 'ошибок нет') . ", предупреждений $warnings\n";
exit($failures ? 1 : 0);
