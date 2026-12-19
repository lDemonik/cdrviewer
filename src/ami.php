<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';

/** Reads one AMI frame with a shared deadline and bounded input. */
function cdr_ami_frame($socket, float $deadline): array
{
    $frame = [];
    $bytes = 0;
    while (true) {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('AMI response timed out');
        }
        stream_set_timeout($socket, (int) $remaining, (int) (($remaining - (int) $remaining) * 1000000));
        $line = fgets($socket, 4096);
        if ($line === false) {
            throw new RuntimeException('AMI connection ended or timed out');
        }
        $bytes += strlen($line);
        if ($bytes > 65536 || !str_ends_with($line, "\n")) {
            throw new RuntimeException('AMI frame too large');
        }
        $line = rtrim($line, "\r\n");
        if ($line === '') {
            if ($frame) {
                return $frame;
            }
            continue;
        }
        if (str_starts_with($line, 'Asterisk Call Manager/')) {
            continue;
        }
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $frame[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
    }
}

function cdr_ami_write($socket, array $headers): void
{
    $message = '';
    foreach ($headers as $name => $value) {
        if (preg_match('/[\r\n]/', $name . $value)) {
            throw new InvalidArgumentException('Invalid AMI header');
        }
        $message .= "$name: $value\r\n";
    }
    $message .= "\r\n";
    while ($message !== '') {
        $sent = fwrite($socket, $message);
        if (!$sent) {
            throw new RuntimeException('AMI write failed');
        }
        $message = substr($message, $sent);
    }
}

function cdr_queue_member(array $event, array $extensions = []): array
{
    $interface = $event['stateinterface'] ?? $event['location'] ?? '';
    $extension = preg_match('~^(?:PJSIP|SIP|IAX2)/(\d{2,5})(?:$|[-@/])~', $interface, $match)
        ? $match[1] : '';
    foreach ($extensions as $item) {
        if ($item['device'] === $interface) {
            $extension = $item['extension'];
            break;
        }
    }
    $paused = ($event['paused'] ?? '0') === '1';
    $device = (int) ($event['status'] ?? 0);
    // Queue InCall can already be set while the member's phone is ringing.
    $ringing = in_array($device, [6, 7], true); // RINGING / RINGINUSE
    $inCall = !$ringing && (($event['incall'] ?? '0') === '1' || in_array($device, [2, 3, 8], true));
    $status = match (true) {
        $ringing => 'ringing',
        $inCall => 'talking',
        $paused => 'paused',
        $device === 1 => 'ready',
        in_array($device, [4, 5], true) => 'offline',
        default => 'unknown',
    };
    return [
        'name' => substr(($event['name'] ?? '') ?: ($extension ?: 'Участник'), 0, 200),
        'extension' => $extension,
        'status' => $status,
        'paused' => $paused,
        'inCall' => $inCall,
        'callsTaken' => max(0, (int) ($event['callstaken'] ?? 0)),
        // QueuePause needs the member's own interface, which may differ from PJSIP/<extension>.
        'interface' => preg_match('~^[\w/@.;-]{1,120}$~D', $event['location'] ?? '') ? $event['location'] : '',
        // Internal state interface, used to merge queue-only members into endpoint discovery.
        'device' => preg_match('~^(?:PJSIP|SIP|IAX2)/\d{2,5}$~D', $interface) ? $interface : '',
    ];
}

/** Only explicitly selected QueueStatus fields reach the browser, never caller events or credentials. */
function cdr_queue_event(array &$queue, array $event, array $extensions = []): void
{
    if (($event['queue'] ?? '') !== $queue['name']) {
        return;
    }
    if (($event['event'] ?? '') === 'QueueParams') {
        $queue['strategy'] = $event['strategy'] ?? '';
        $queue['waiting'] = max(0, (int) ($event['calls'] ?? 0));
        $queue['completed'] = max(0, (int) ($event['completed'] ?? 0));
        $queue['abandoned'] = max(0, (int) ($event['abandoned'] ?? 0));
        $queue['found'] = true;
    } elseif (($event['event'] ?? '') === 'QueueMember') {
        $queue['members'][] = cdr_queue_member($event, $extensions);
    }
}

/** The 'ami' section of config.php: one local user by default, optional split roles. */
function cdr_ami_config(): array
{
    $config = cdr_settings()['ami'] ?? null;
    if (!is_array($config)) {
        throw new RuntimeException('AMI is not configured');
    }
    $host = $config['host'] ?? '127.0.0.1';
    $port = $config['port'] ?? 5038;
    if (!is_string($host) || !preg_match('/^(?:[\w.-]{1,253}|\[[0-9a-fA-F:]{2,45}\])$/D', $host)
        || !is_int($port) || $port < 1 || $port > 65535) {
        throw new RuntimeException('Config: invalid ami.host or ami.port');
    }
    if (!cdr_ami_credentials($config['username'] ?? null, $config['secret'] ?? null)) {
        throw new RuntimeException('Config: invalid ami.username or ami.secret');
    }
    return ['host' => $host, 'port' => $port] + $config;
}

function cdr_ami_credentials(mixed $username, mixed $secret): bool
{
    return is_string($username) && preg_match('/^[\w.@-]{1,80}$/D', $username)
        && is_string($secret) && $secret !== '' && strlen($secret) <= 200 && !preg_match('/[\r\n]/', $secret);
}

/**
 * Optional control_* / monitor_* credentials; when both keys are absent,
 * the single local ami.username / ami.secret is used for every AMI action.
 */
function cdr_ami_role_credentials(array $config, string $role): ?array
{
    $username = $config[$role . '_username'] ?? null;
    $secret = $config[$role . '_secret'] ?? null;
    if ($username === null && $secret === null) {
        $username = $config['username'] ?? null;
        $secret = $config['secret'] ?? null;
    }
    return cdr_ami_credentials($username, $secret) ? [$username, $secret] : null;
}

/** Opens an AMI session; the caller must fclose() the socket. */
function cdr_ami_login(array $config, string $username, string $secret, float $deadline)
{
    $socket = @stream_socket_client("tcp://{$config['host']}:{$config['port']}", $errno, $error, 2);
    if ($socket === false) {
        throw new RuntimeException('AMI connection unavailable');
    }
    try {
        stream_set_timeout($socket, 3);
        $response = cdr_ami_action($socket, ['Action' => 'Login', 'Username' => $username, 'Secret' => $secret,
            'Events' => 'off'], $deadline);
        if (($response['response'] ?? '') !== 'Success') {
            throw new RuntimeException('AMI authentication failed');
        }
        return $socket;
    } catch (Throwable $error) {
        fclose($socket);
        throw $error;
    }
}

/** Runs a list action and returns its events, up to the matching *Complete event. */
function cdr_ami_list($socket, array $headers, float $deadline, int $limit = 10000): array
{
    $id = bin2hex(random_bytes(8));
    cdr_ami_write($socket, ['Action' => $headers['Action'], 'ActionID' => $id] + $headers);
    $events = [];
    $frames = 0;
    while (true) {
        $frame = cdr_ami_frame($socket, $deadline);
        if (++$frames > $limit) {
            throw new RuntimeException('AMI event limit exceeded');
        }
        if (($frame['actionid'] ?? '') !== $id) {
            continue;
        }
        if (($frame['response'] ?? '') === 'Error') {
            throw new RuntimeException("AMI {$headers['Action']} failed: " . ($frame['message'] ?? ''));
        }
        if (($frame['eventlist'] ?? '') === 'Complete' || str_ends_with($frame['event'] ?? '', 'Complete')) {
            return $events;
        }
        if (isset($frame['event'])) {
            $events[] = $frame;
        }
    }
}

function cdr_ami_action($socket, array $headers, float $deadline): array
{
    $id = bin2hex(random_bytes(8));
    cdr_ami_write($socket, ['Action' => $headers['Action'], 'ActionID' => $id] + $headers);
    do {
        $response = cdr_ami_frame($socket, $deadline);
    } while (($response['actionid'] ?? '') !== $id || !isset($response['response']));
    return $response;
}

/** Uses the agent-capable AMI user (or the single local user); the extension comes from the account. */
function cdr_queue_pause(string $extension, bool $paused): void
{
    if (!preg_match('/^\d{2,5}$/D', $extension)) {
        throw new DomainException('Некорректный внутренний номер');
    }
    $config = cdr_ami_config();
    $credentials = cdr_ami_role_credentials($config, 'control');
    if ($credentials === null) {
        throw new RuntimeException('Queue control is not configured');
    }
    [$controlUser, $controlSecret] = $credentials;
    $targets = [];
    foreach (cdr_queue_snapshot()['queues'] as $queue) {
        foreach ($queue['members'] as $member) {
            if ($member['extension'] === $extension && $member['interface'] !== '') {
                $targets[] = [$queue['name'], $member['interface']];
            }
        }
    }
    if (!$targets) {
        throw new DomainException("Номер $extension не входит в очередь");
    }
    $deadline = microtime(true) + 4;
    $socket = cdr_ami_login($config, $controlUser, $controlSecret, $deadline);
    try {
        foreach ($targets as [$queue, $interface]) {
            $response = cdr_ami_action($socket, ['Action' => 'QueuePause', 'Interface' => $interface,
                'Paused' => $paused ? 'true' : 'false', 'Queue' => $queue, 'Reason' => 'Личный кабинет'], $deadline);
            if (($response['response'] ?? '') !== 'Success') {
                throw new RuntimeException('AMI queue pause failed: ' . ($response['message'] ?? ''));
            }
        }
        cdr_ami_write($socket, ['Action' => 'Logoff']);
    } finally {
        fclose($socket);
    }
}

/** Drops server-only fields such as the member interface before queues reach the browser. */
function cdr_queues_public(array $queues): array
{
    foreach ($queues as &$queue) {
        foreach ($queue['members'] as &$member) {
            unset($member['interface'], $member['device']);
        }
        unset($member);
    }
    unset($queue);
    return $queues;
}

/** QueueStatus for every queue, limited and sorted; members stay server-side until public filtering. */
function cdr_ami_queues($socket, float $deadline, array $extensions = []): array
{
    $queues = [];
    foreach (cdr_ami_list($socket, ['Action' => 'QueueStatus'], $deadline) as $event) {
        $name = (string) ($event['queue'] ?? '');
        if (!preg_match('/^[\w.-]{1,80}$/D', $name)) {
            continue;
        }
        if (!isset($queues[$name]) && count($queues) >= 50) {
            continue;
        }
        if (!isset($queues[$name])) {
            $queues[$name] = ['name' => $name, 'strategy' => '', 'waiting' => 0, 'completed' => 0,
                'abandoned' => 0, 'members' => [], 'found' => false];
        }
        cdr_queue_event($queues[$name], $event, $extensions);
    }
    $queues = array_values(array_filter($queues, fn(array $queue): bool => $queue['found']));
    usort($queues, fn(array $a, array $b): int => strnatcmp($a['name'], $b['name']));
    foreach ($queues as &$queue) {
        unset($queue['found']);
        usort($queue['members'], fn(array $a, array $b): int =>
            strnatcmp($a['extension'] ?: $a['name'], $b['extension'] ?: $b['name']));
    }
    unset($queue);
    return $queues;
}

function cdr_queue_snapshot(): array
{
    $config = cdr_ami_config();
    $deadline = microtime(true) + 4;
    $socket = cdr_ami_login($config, $config['username'], $config['secret'], $deadline);
    try {
        $queues = cdr_ami_queues($socket, $deadline);
        cdr_ami_write($socket, ['Action' => 'Logoff']);
        return ['queues' => $queues, 'updatedAt' => gmdate('Y-m-d\TH:i:s\Z')];
    } finally {
        fclose($socket);
    }
}
