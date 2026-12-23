<?php
declare(strict_types=1);

// CLI has no request body. Supply just php://input to the unmodified endpoint
// in a fresh process, with a real PHP session in the private fixture directory.
final class CabinetInput
{
    public $context;
    public static string $body;
    public static array $headers = [];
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

if (($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ && ($argv[1] ?? '') === 'request') {
    [$login, $body, $headers, $scenario, $query] = json_decode($argv[2], true, 16, JSON_THROW_ON_ERROR);
    if (function_exists('stream_socket_client') || function_exists('header')) {
        throw new RuntimeException('Request must run with network and native headers disabled');
    }
    // CLI does not retain headers_list(). Keep the headers for the parent process.
    function header(string $header): void
    {
        CabinetInput::$headers[] = $header;
    }
    if ($scenario === 'flock-failure') {
        // Keep a reference past stack unwinding so that implicit resource cleanup
        // cannot hide a missing fclose() on the failed lock acquisition.
        function flock($handle, int $operation): bool
        {
            register_shutdown_function(static function () use ($handle): void {
                if (is_resource($handle)) throw new RuntimeException('Failed lock handle left open');
            });
            trigger_error('Cannot lock ' . stream_get_meta_data($handle)['uri'], E_USER_WARNING);
            return false;
        }
    } elseif ($scenario !== null) {
        require __DIR__ . '/callback_ami.php';
        CallbackAmi::$scenario = $scenario;
    }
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
        echo "\n", json_encode([http_response_code(), CabinetInput::$headers], JSON_THROW_ON_ERROR);
    });
    $_GET = $query;
    if ($body === null && $scenario !== null) {
        $_GET = ['section' => $scenario === 'queue-failure' ? 'monitoring' : 'directory'];
        require getcwd() . '/public/queue.php';
    }
    require getcwd() . '/public/cabinet.php';
}

function cabinet_request(int $expected, ?string $login, ?array $body, array $headers = [],
    ?string $scenario = null, ?string &$log = null, array $query = []): array
{
    $disabled = 'header,proc_open,stream_socket_client,fsockopen,pfsockopen,exec,shell_exec,curl_exec';
    if ($scenario === 'flock-failure') $disabled .= ',flock';
    $args = [PHP_BINARY, '-d', 'session.save_path=' . sys_get_temp_dir(), '-d', 'allow_url_fopen=0',
        '-d', 'error_reporting=-1', '-d', 'log_errors=1', '-d', 'error_log=', '-d', 'display_errors=stderr',
        '-d', "disable_functions=$disabled",
        __FILE__, 'request', json_encode([$login, $body, $headers, $scenario, $query], JSON_THROW_ON_ERROR)];
    $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(cdr_data_dir()) . '/app');
    $output = stream_get_contents($pipes[1]);
    $log = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $callback = ($body['action'] ?? '') === 'callExtension';
    $allowLog = $expected === 503 && ($callback || ($body === null && $scenario !== null));
    check(proc_close($process) === 0 && ($log === '' || ($allowLog
        && preg_match('/\Acdrviewer (?:callback|directory|queue): [^\r\n]+\n?\z/', $log))), "Unexpected PHP error: $log");
    check(!str_contains($log, 'fixture-secret') && !str_contains($log, dirname(cdr_data_dir())),
        'No credentials or private paths in PHP diagnostics');
    [$json, $meta] = explode("\n", $output, 2);
    [$status, $responseHeaders] = json_decode($meta, true, 16, JSON_THROW_ON_ERROR);
    check($status === $expected, ($body['action'] ?? 'GET') . " expected $expected, got $status: $json");
    check(!str_contains($output, 'fixture-secret'), 'No private credentials in API response');
    $result = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    $retry = preg_grep('/^Retry-After:/i', $responseHeaders);
    if ($status === 429) {
        check(count($retry) === 1 && preg_match('/^Retry-After: ([1-9]\d*)$/iD', reset($retry), $match),
            'Rate-limited actions emit exactly one positive Retry-After header');
        if ($callback) {
            check(preg_match('/\b(\d+) сек\./u', $result['error'], $seconds) && $seconds[1] === $match[1],
                'Callback message and Retry-After header must agree on the full delay');
        }
    } else {
        check(!$retry, 'Only rate-limited actions return Retry-After');
    }
    if ($callback || $scenario !== null) {
        check(!str_contains(json_encode([$result, $responseHeaders], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            dirname(cdr_data_dir())), 'No private paths');
    }
    return $result;
}
