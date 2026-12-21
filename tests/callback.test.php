<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';

function callback_error(callable $work, int $status, string $code): CdrCallbackException
{
    try {
        $work();
    } catch (CdrCallbackException $error) {
        check([$error->status(), $error->errorCode()] === [$status, $code],
            "Expected $status/$code, got {$error->status()}/{$error->errorCode()}");
        check($status === 429 ? $error->retryAfter() > 0 : $error->retryAfter() === null, "Retry-After for $code");
        $message = $error->getMessage();
        check($message !== '' && !str_contains($message, dirname(cdr_data_dir()))
            && !preg_match('~fixture-secret|PJSIP/|AMI|\.json|[\r\n\x00]~', $message), "Unsafe error for $code");
        return $error;
    }
    throw new RuntimeException("Expected $status/$code");
}

maintenance_fixture(function (string $root, string $app): void {
    ini_set('error_log', "$root/tmp/callback.log");
    require "$app/src/callback.php";
    check(cdr_data_dir() === "$root/data" && !isset(cdr_settings()['ami']), 'Private stores and no AMI connection');
    $store = "$root/data/callback-attempts.json";
    $user = ['login' => 'operator', 'role' => 'operator', 'extension' => '100'];
    foreach (['00', '10', '001', '1000', '00001', '99999'] as $value) {
        check(cdr_callback_extension($value), "Accept $value as a string");
    }
    foreach ([null, [], ['1001'], 1001, 1001.0, true, false, new stdClass(), '', '0', '123456',
        '１２', '١٢', ' 12', '12 ', "12\t", "12\n", "12\r", "12\0", "12\r\nAction: fixture-secret",
        '+12', '-12', '1e2', '1.2', '*12#', 'PJSIP/12', '12@local', '12,25,i', '12&PJSIP/13', '12)'] as $bad) {
        check(!cdr_callback_extension($bad), 'Reject non-strings and malformed numbers');
        callback_error(fn() => cdr_callback_start($user, $bad), 422, 'callback_target_invalid');
        if (!is_string($bad)) continue;
        check(!cdr_callback_allowed(['100', $bad], '100', $bad)
            && !cdr_callback_allowed(['100', $bad], $bad, '100'), 'Validate both entries even when listed');
        invalid_argument(fn() => cdr_callback_originate($bad, '100'), 'Reject invalid channel');
        invalid_argument(fn() => cdr_callback_originate('100', $bad), 'Reject invalid Dial argument');
        callback_error(fn() => cdr_callback_start(['extension' => $bad] + $user, '101'), 409,
            $bad === '' ? 'callback_no_extension' : 'callback_own_invalid');
    }
    foreach (['operator', 'supervisor', 'admin'] as $role) {
        $account = ['login' => $role, 'role' => $role, 'admin' => $role === 'admin', 'caller' => '100'];
        callback_error(fn() => cdr_callback_start($account, '101'), 409, 'callback_no_extension');
        callback_error(fn() => cdr_callback_start($account + ['extension' => '101'], '101'), 422, 'callback_self');
    }
    check(!file_exists($store), 'Invalid requests do not consume attempts');

    check(cdr_callback_allowed(['100', '1000'], '100', '1000'), 'Distinct prefix and full number');
    check(cdr_callback_allowed(['0100', '100'], '0100', '100'), 'Keep leading zeros');
    foreach ([[], ['100'], ['1000'], ['100', '10000'], [100, '1000'], ['100', 1000],
        [['extension' => '100'], ['extension' => '1000']]] as $list) {
        check(!cdr_callback_allowed($list, '100', '1000'), 'Require both exact string values from discovery');
    }
    check(!cdr_callback_allowed(['100'], '100', '100'), 'No self calls');
    invalid_argument(fn() => cdr_callback_originate('100', '100'), 'No self Originate');
    check(cdr_callback_originate('01', '00123') === [
        'Action' => 'Originate', 'Channel' => 'PJSIP/01', 'Application' => 'Dial', 'Data' => 'PJSIP/00123,25,i',
        'CallerID' => '"CDRViewer" <01>', 'Timeout' => '20000', 'Async' => 'true',
    ], 'Exact Originate fields, types and Dial options, without additional AMI variables');

    $monitor = "$root/data/monitor-attempts.json";
    $original = '{"operator":{"times":[0,1]}}';
    file_put_contents($monitor, $original);
    check(cdr_callback_throttle('operator', 0) === 0, 'First attempt');
    check(cdr_callback_throttle('operator', 0) === 2, 'Same second');
    check(cdr_callback_throttle('operator', 1) === 1, 'One second later');
    check(cdr_callback_throttle('another', 1) === 0, 'Independent login');
    for ($i = 1; $i < 10; ++$i) {
        check(cdr_callback_throttle('operator', $i * 2) === 0, 'Two-second boundary');
    }
    check(cdr_callback_throttle('operator', 18) === 282, 'Five-minute window outweighs the two-second wait');
    check(cdr_callback_throttle('operator', 19) === 281, 'Both limits decrease without recording a rejected attempt');
    check(cdr_callback_throttle('operator', 20) === 280, 'Eleventh attempt waits for the oldest timestamp');
    check(cdr_callback_throttle('operator', 299) === 1, 'Last second of the five-minute window');
    check(cdr_json_read('callback-attempts')['operator']['times'] === range(0, 18, 2), 'No rejected attempt recorded');
    check(cdr_callback_throttle('operator', 300) === 0, 'Window expires inclusively');
    check(cdr_json_read('callback-attempts')['operator']['times'] === [...range(2, 18, 2), 300], 'Drop only expired entries');
    check(cdr_callback_throttle('operator', 600) === 0
        && cdr_json_read('callback-attempts') === ['operator' => ['times' => [600]]], 'Prune expired logins');

    cdr_json_write('callback-attempts', ['operator' => ['times' => [...range(0, 16, 2), 299]]]);
    check(cdr_callback_throttle('operator', 299) === 2, 'Short interval outweighs the last second of the window');
    check(cdr_callback_throttle('operator', 300) === 1, 'Interval still applies after the oldest attempt expires');
    check(cdr_callback_throttle('operator', 301) === 0, 'Both waits have expired');

    $now = time();
    cdr_json_write('callback-attempts', ['operator' => ['times' => range($now - 30, $now - 12, 2)]]);
    $limited = callback_error(fn() => cdr_callback_start($user, '101'), 429, 'callback_rate_limit');
    check($limited->retryAfter() >= 300 - (time() - $now + 30) && $limited->retryAfter() <= 270
        && str_contains($limited->getMessage(), (string) $limited->retryAfter()), 'Expose the actual wait to the caller');
    foreach ([
        '{', 'null', '[{"times":[1]}]', '{"operator":null}', '{"operator":{}}',
        '{"operator":{"times":null}}', '{"operator":{"times":"0"}}', '{"operator":{"times":1}}',
        '{"operator":{"times":["1"]}}', '{"operator":{"times":[false]}}', '{"operator":{"times":[1.5]}}',
        '{"operator":{"times":[1,-1]}}', '{"ab":{"times":[1]}}', '{"bad login":{"times":[1]}}',
        '{"A":{"times":[1]}}', '{"ABC":{"times":[1]}}', '{"abc\n":{"times":[1]}}',
        json_encode([str_repeat('a', 33) => ['times' => [1]]], JSON_THROW_ON_ERROR),
    ] as $invalid) {
        file_put_contents($store, $invalid);
        callback_error(fn() => cdr_callback_throttle('another', 100), 503, 'callback_throttle');
        check(file_get_contents($store) === $invalid, 'Corruption fails closed without replacing the store');
    }
    callback_error(fn() => cdr_callback_start($user, '101'), 503, 'callback_throttle');
    check(file_get_contents($monitor) === $original && !file_exists("$root/data/.monitor-attempts.lock"),
        'Callback attempts leave monitoring untouched');

    // Numeric logins are valid operator names and must survive the JSON round trip.
    unlink($store);
    check(cdr_callback_throttle('1001', 100) === 0, 'Numeric login allowed');
    check(cdr_callback_throttle('operator', 100) === 0, 'Numeric login does not block other users');
    check(cdr_callback_throttle('1001', 101) === 1, 'Numeric login keeps its own limit');
    check(cdr_callback_throttle('operator', 401) === 0, 'Numeric login expires normally');
    foreach (['123', 'abc', 'a-b.c_d', str_repeat('a', 32)] as $login) {
        check(cdr_callback_throttle($login, 402) === 0 && cdr_callback_throttle($login, 402) === 2,
            "Valid stored login: $login");
    }
});
