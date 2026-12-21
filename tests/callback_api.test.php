<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';
require __DIR__ . '/fixtures/cabinet.php';

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/auth.php";
    check(sys_get_temp_dir() === "$root/tmp" && is_file("$app/src/callback.php"), 'Isolated sessions and staged callback');
    $users = [];
    foreach (['operator' => '010', 'supervisor' => '010', 'admin' => '010', 'unassigned' => '',
        'invalid' => '10x', 'missing' => '011', 'ordinary' => '1001', 'capped' => '01000'] as $login => $extension) {
        $users[$login] = ['name' => 'Test', 'login' => $login, 'extension' => $extension, 'token' => 'fixture-secret',
            'hash' => 'fixture-secret', 'role' => isset(CDR_ROLES[$login]) ? $login : 'operator'];
    }
    cdr_json_write('operators', ['users' => $users]);
    $call = ['action' => 'callExtension', 'extension' => '020'];
    $attempts = "$root/data/callback-attempts.json";
    $trace = "$root/data/ami.jsonl";
    $assertError = static function (array $result, string $code): void {
        check(count($result) === 2 && ($result['code'] ?? null) === $code && is_string($result['error'] ?? null)
            && $result['error'] !== '' && !preg_match('~PJSIP/|\.php|AMI|\.json~', $result['error']),
            "Expected safe $code, got " . json_encode($result));
    };
    cabinet_request(401, null, $call);
    foreach (['HTTP_ORIGIN' => 'https://other.invalid', 'HTTP_X_CSRF_TOKEN' => 'wrong',
        'HTTP_X_CDRVIEWER' => '', 'CONTENT_TYPE' => 'text/plain'] as $header => $value) {
        cabinet_request(403, 'operator', $call, [$header => $value]);
    }
    foreach (['caller', 'own', 'mode', 'channel', 'login', 'timeout'] as $key) {
        cabinet_request(400, 'operator', $call + [$key => 'fixture-secret']);
    }
    $assertError(cabinet_request(409, 'unassigned', $call), 'callback_no_extension');
    $assertError(cabinet_request(409, 'invalid', $call), 'callback_own_invalid');
    $assertError(cabinet_request(422, 'operator', ['action' => 'callExtension']), 'callback_target_invalid');
    foreach ([null, 1001, ['020'], false, "020\r\nfixture-secret", '020,25,i'] as $bad) {
        $assertError(cabinet_request(422, 'operator', ['extension' => $bad] + $call), 'callback_target_invalid');
    }
    $assertError(cabinet_request(422, 'operator', ['extension' => '010'] + $call), 'callback_self');
    check(!file_exists($attempts), 'Authorization and validation precede the throttle');
    // A directory in place of the lock reliably fails fopen('c') even when running as root.
    $lock = "$root/data/.callback-attempts.lock";
    mkdir($lock, 0700);
    try {
        $assertError(cabinet_request(503, 'operator', $call, log: $log), 'callback_throttle');
        check(trim($log) === 'cdrviewer callback: throttle unavailable' && !file_exists($attempts),
            'An inaccessible lock emits only a safe diagnostic and records no attempt');
    } finally {
        rmdir($lock);
    }
    $assertError(cabinet_request(503, 'operator', $call, [], 'flock-failure', $log), 'callback_throttle');
    check(is_file($lock) && !file_exists($attempts) && trim($log) === 'cdrviewer callback: throttle unavailable',
        'Failed flock after opening the lock file must not disclose a warning or write attempts');
    // With no AMI section even discovery is unavailable. Test missing monitor credentials separately below.
    $assertError(cabinet_request(503, 'operator', $call), 'callback_directory');
    $now = time();
    cdr_json_write('callback-attempts', ['operator' => ['times' => range($now - 18, $now, 2)]]);
    $limited = cabinet_request(429, 'operator', $call);
    $assertError($limited, 'callback_rate_limit');
    check(preg_match('/\b(\d+) сек\./u', $limited['error'], $seconds)
        && (int) $seconds[1] <= 282 && (int) $seconds[1] >= 282 - (time() - $now),
        'The API reports the longer wait, allowing for elapsed time in the CLI child');

    $ami = ['username' => 'read', 'secret' => 'fixture-secret-read', 'monitor_username' => 'monitor'];
    $configure = static function (array $ami) use ($root): void {
        file_put_contents("$root/config/config.php", '<?php return ' . var_export(['ami' => $ami] + cdr_settings(), true) . ';');
    };
    $configure($ami);
    // Every request runs in a fresh CLI process. Only stream_socket_client is faked for AMI.
    $invoke = static function (int $status, string $login, string $extension, string $scenario = 'success',
        ?string &$log = null) use ($attempts, $trace, $call): array {
        foreach ([$attempts, $trace] as $path) {
            if (is_file($path)) unlink($path);
        }
        return cabinet_request($status, $login, ['extension' => $extension] + $call, [], $scenario, $log);
    };
    $actions = static function () use ($trace): array {
        return array_map(fn($line) => json_decode($line, true, 16, JSON_THROW_ON_ERROR), file($trace, FILE_IGNORE_NEW_LINES));
    };
    $read = [['read', 'Login'], ['read', 'Logoff']];
    $misconfigured = $invoke(503, 'operator', '020', 'success', $log);
    check($log === '', "Unexpected discovery error: $log");
    $assertError($misconfigured, 'callback_ami_config');
    check($actions() === $read, 'Incomplete monitor credentials do not fall back to the read account');
    $configure($ami + ['monitor_secret' => 'fixture-secret-monitor']);
    $failedDirectory = cabinet_request(503, 'operator', null, [], 'directory-failure', $log);
    check(trim($log) === 'cdrviewer directory: extensions snapshot unavailable'
        && $failedDirectory === ['extensionsError' => 'Нет свежих данных о внутренних абонентах'],
        'Directory discovery errors expose no AMI message in logs or JSON');
    $failedQueue = cabinet_request(503, 'operator', null, [], 'queue-failure', $log);
    check(trim($log) === 'cdrviewer queue: AMI snapshot unavailable'
        && $failedQueue === ['queues' => null, 'error' => 'Нет связи с очередью АТС'] + $failedDirectory,
        'QueueStatus errors expose no AMI message in logs or JSON');
    $directory = cabinet_request(200, 'operator', null, [], 'success');
    $members = array_column($directory['extensions'], null, 'extension');
    check(count($members) === 7 && $members['020']['online'] === false, 'Offline endpoint and queue-only members included');
    foreach (['010', '020', '1001', '1002', '011', '012', '013'] as $number) {
        check($members[$number]['dialable'] === !in_array($number, ['011', '012', '013'], true),
            "Only discovered PJSIP endpoints are dialable: $number");
    }
    check(!preg_match('~callbackExtensions|device|interface|PJSIP|IAX2|trunk~', json_encode($directory)),
        'Directory does not expose internal devices or the callback allowlist');
    check(cabinet_request(200, 'operator', null, [], 'empty')['extensions'] === [], 'Empty snapshot');
    $capped = cabinet_request(200, 'operator', null, [], 'cap')['extensions'];
    check(count($capped) === 500 && count(array_filter(array_column($capped, 'dialable'))) === 497
        && !in_array('01499', array_column($capped, 'extension'), true), 'Cap is applied after merging queues');
    $assertError($invoke(422, 'capped', '01499', 'cap'), 'callback_target_missing');
    $assertError($invoke(409, 'missing', '020'), 'callback_own_missing');
    foreach (['011', '012', '013', '088'] as $target) {
        $assertError($invoke(422, 'operator', $target), 'callback_target_missing');
        check($actions() === $read, 'No Originate for queue-only or missing targets');
    }
    $originate = ['Action' => 'Originate', 'Channel' => 'PJSIP/010', 'Application' => 'Dial', 'Data' => 'PJSIP/020,25,i',
        'CallerID' => '"CDRViewer" <010>', 'Timeout' => '20000', 'Async' => 'true'];
    foreach (['operator', 'supervisor', 'admin'] as $login) {
        $result = $invoke(202, $login, '020');
        check($result === ['accepted' => true, 'extension' => '020'], "Callback accepted for $login");
        check($actions() === [...$read, ['monitor', 'Login'], ['monitor', $originate], ['monitor', 'Logoff']],
            'Discover, use the account extension and monitor credentials, originate once, log off');
    }
    check($invoke(202, 'operator', '020', 'logoff') === ['accepted' => true, 'extension' => '020'],
        'Logoff failure cannot reverse an accepted Originate');
    foreach (['login' => 'callback_ami', 'rejected' => 'callback_rejected', 'uncertain' => 'callback_uncertain'] as $mode => $code) {
        $result = $invoke(503, 'operator', '020', $mode, $log);
        $assertError($result, $code);
        check(!str_contains($log, 'fixture-secret'), "Do not log private AMI details: $mode");
        check(count(array_filter($actions(), fn($entry) => is_array($entry[1]))) === ($mode === 'login' ? 0 : 1),
            "No automatic Originate retry on $mode");
        if ($mode === 'uncertain') check(str_contains($result['error'], 'Дождитесь звонка'), 'Warn about possible acceptance');
    }

    // Exercise both positions independently: numeric PHP array keys can lose their string type.
    foreach ([['ordinary', '1002'], ['operator', '1002']] as [$login, $target]) {
        check($invoke(202, $login, $target) === ['accepted' => true, 'extension' => $target], 'Numeric endpoint accepted');
    }
    $assertError($invoke(503, 'operator', '020', 'directory-failure', $log), 'callback_directory');
    check(trim($log) === 'cdrviewer callback: extensions unavailable', 'Callback discovery logs only a safe diagnostic');
}, true);
