<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';

// CLI has no request body. Supply just php://input to the unmodified endpoint
// in a fresh process, with a real PHP session in the private fixture directory.
final class CabinetInput
{
    public $context;
    public static string $body;
    private int $offset = 0;

    public function stream_open(string $path, string $mode, int $options, &$opened): bool
    {
        return $path === 'php://input';
    }

    public function stream_read(int $length): string
    {
        $chunk = substr(self::$body, $this->offset, $length);
        $this->offset += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->offset >= strlen(self::$body);
    }

    public function stream_stat(): array
    {
        return [];
    }
}

if (($argv[1] ?? '') === 'request') {
    [$login, $body, $headers] = json_decode($argv[2], true, 16, JSON_THROW_ON_ERROR);
    session_name('cdrviewer_session');
    session_start();
    $_SESSION = ['login' => $login, 'token' => 'fixture-secret', 'csrf' => 'test-csrf', 'seen' => time()];
    $_COOKIE[session_name()] = session_id();
    session_write_close();
    $_SERVER = $headers + [
        'REQUEST_METHOD' => $body === null ? 'GET' : 'POST',
        'HTTP_HOST' => 'cabinet.invalid', 'HTTP_ORIGIN' => 'https://cabinet.invalid', 'HTTPS' => 'on',
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_CDRVIEWER' => '1', 'HTTP_X_CSRF_TOKEN' => 'test-csrf',
    ];
    CabinetInput::$body = json_encode($body, JSON_THROW_ON_ERROR);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', CabinetInput::class);
    register_shutdown_function(static function (): void {
        echo "\n", http_response_code();
    });
    require getcwd() . '/public/cabinet.php';
}

function request(int $expected, ?string $login, ?array $body, array $headers = []): array
{
    $args = [PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'allow_url_fopen=0',
        '-d', 'disable_functions=proc_open,stream_socket_client,fsockopen,pfsockopen,exec,shell_exec,curl_exec',
        __FILE__, 'request', json_encode([$login, $body, $headers], JSON_THROW_ON_ERROR)];
    $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(cdr_data_dir()) . '/app');
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0 && $errors === '', "Cabinet PHP error: $errors");
    [$json, $status] = explode("\n", $output, 2);
    check($status === (string) $expected, ($body['action'] ?? 'GET') . " expected $expected, got $status: $json");
    check(!str_contains($json, 'fixture-secret') && !str_contains($json, dirname(cdr_data_dir())), 'No private credentials or paths');
    return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
}

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/release.php";
    check(sys_get_temp_dir() === "$root/tmp", 'Use only isolated session files');
    $user = ['token' => 'fixture-secret', 'hash' => 'fixture-secret', 'name' => 'Test', 'extension' => ''];
    cdr_json_write('operators', ['users' => ['admin' => $user, 'operator' => $user]]);
    $source = file_get_contents("$app/public/cabinet.php");
    $get = strstr($source, "if (\$method !== 'POST')", true);
    check($get !== false && !preg_match('/cdr_(?:backup|release|maintenance)_\w+\(|[\'"](?:backups?|updateAvailable|command|checkVersion)[\'"]/', $get),
        'All GET branches, including queue polling, exclude maintenance data and actions');
    foreach ([null, 'operator', 'admin'] as $login) {
        $account = request(200, $login, null);
        check(($account['user']['login'] ?? null) === $login && !array_diff(array_keys($account), ['setupRequired', 'user', 'csrf', 'access']),
            'GET returns account information only');
    }
    foreach (['backupList', 'backupCreate', 'backupDownload', 'backupDownloadSaved', 'checkVersion'] as $action) {
        $body = ['action' => $action];
        request(403, 'admin', $body, ['HTTP_X_CSRF_TOKEN' => 'wrong']);
        request(403, 'admin', $body, ['HTTP_ORIGIN' => 'https://other.invalid']);
        request(403, 'admin', $body, ['HTTP_X_CDRVIEWER' => '']);
        request(403, 'admin', $body, ['CONTENT_TYPE' => 'text/plain']);
        request(401, null, $body);
        request(403, 'operator', $body);
        check(!file_exists("$root/data/maintenance-attempts.json"), "$action guards precede throttling");
    }
    $list = request(200, 'admin', ['action' => 'backupList']);
    check($list['backups'] === [] && $list['keep'] === 1 && $list['available'] && $list['writable'], 'Admin backup list');
    $bad = request(422, 'admin', ['action' => 'backupDownloadSaved', 'name' => '../fixture-secret']);
    check($bad['code'] === 'backup_name' && is_string($bad['error']), 'Structured maintenance error');

    // Seed cache with a fake release, and exhaust creation/download limits so
    // positive dispatch never needs network access or an extra archive.
    $cached = cdr_release_check(fn(string $url) => ['status' => 200, 'body' => str_ends_with($url, '/releases/latest')
        ? '{"tag_name":"v1.0.0","published_at":"2026-01-01T00:00:00Z"}' : '[]']);
    $result = request(200, 'admin', ['action' => 'checkVersion']);
    check($result === array_replace($cached, ['cached' => true]) && $result['dateSource'] === 'release',
        'Version action reads local cache and preserves date provenance');
    cdr_maintenance_throttle('backup_create', 'operator');
    for ($i = 1; $i < 20; $i++) cdr_maintenance_throttle('backup_download', 'admin');
    foreach (['backupCreate', 'backupDownload', 'backupDownloadSaved'] as $action) {
        $error = request(429, 'admin', ['action' => $action]);
        check($error['code'] === 'rate_limited' && $error['error'] !== '', "$action rate limited before archive access");
    }
    check(str_contains($source, "header('Retry-After: ' . \$error->retryAfter())"), 'Retry-After uses the exception delay');

    $settings = array_replace(cdr_settings(), ['backup_keep' => 101]);
    file_put_contents("$root/config/config.php", '<?php return ' . var_export($settings, true) . ';');
    $invalidKeep = request(200, 'admin', ['action' => 'backupList']);
    check($invalidKeep['keep'] === 10 && str_contains($invalidKeep['warning'], 'backup_keep'),
        'An invalid retention setting is reported on the next request');

    unlink("$root/data/maintenance-attempts.json");
    $settings = array_replace(cdr_settings(), ['backup_dir' => '../fixture-secret']);
    file_put_contents("$root/config/config.php", '<?php return ' . var_export($settings, true) . ';');
    $invalidDir = request(200, 'admin', ['action' => 'backupList']);
    check(!$invalidDir['available'] && !$invalidDir['writable'] && $invalidDir['backups'] === []
        && str_contains($invalidDir['warning'], 'backup_dir'), 'Invalid directory disables server storage with a safe warning');
    foreach (['backupCreate', 'backupDownloadSaved'] as $action) {
        $error = request(503, 'admin', ['action' => $action, 'name' => 'cdrviewer-backup-20261221-010203.tar.gz']);
        check($error['code'] === 'backup_config' && str_contains($error['error'], 'backup_dir'),
            "Invalid backup directory yields a structured error for $action");
    }
}, true);
