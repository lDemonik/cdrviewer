<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/ami.php';
require_once __DIR__ . '/extensions.php';
require_once __DIR__ . '/access.php';

/** Two ways to join a live conversation: listen silently or whisper to the employee only. */
const CDR_MONITOR_MODES = ['listen', 'whisper'];

/** Channel names this module is willing to hand to Asterisk; anything else never leaves the server. */
function cdr_monitor_channel_name(string $channel): bool
{
    return (bool) preg_match('~^PJSIP/\d{2,5}-[0-9A-Za-z.]+$~D', $channel);
}

/**
 * ChanSpy options. Whisper reaches the spied channel only, so the client never hears the supervisor.
 * `b` keeps ChanSpy on channels that are really in a conversation, `q` silences the beep, `E` ends the
 * session with the call, and `u` treats the argument as one exact channel instead of a prefix.
 */
function cdr_monitor_options(string $mode): string
{
    return $mode === 'whisper' ? 'quEbw' : 'quEb';
}

function cdr_monitor_spy_data(string $channel, string $mode): string
{
    if (!cdr_monitor_channel_name($channel) || !in_array($mode, CDR_MONITOR_MODES, true)) {
        throw new InvalidArgumentException('Некорректная цель прослушивания');
    }
    return $channel . ',' . cdr_monitor_options($mode);
}

/**
 * Live channel of one employee, taken from CoreShowChannels. Only a bridged channel is useful: an idle
 * or ringing endpoint has nothing to listen to. Asterisk 22 reports the bridge as BridgeId, so an empty
 * BridgeId means the endpoint is not in a conversation. Returns '' when the employee is not talking.
 */
function cdr_monitor_channel(array $events, string $extension): string
{
    if (!preg_match('/^\d{2,5}$/D', $extension)) {
        return '';
    }
    foreach ($events as $event) {
        $channel = (string) ($event['channel'] ?? '');
        if (!cdr_monitor_channel_name($channel) || !str_starts_with($channel, "PJSIP/$extension-")) {
            continue;
        }
        // BridgeId is empty for a channel that is up but not bridged to anyone.
        if ((string) ($event['bridgeid'] ?? '') === '') {
            continue;
        }
        return $channel;
    }
    return '';
}

/** The target must be someone in a conversation: a queue member, or any known internal subscriber. */
function cdr_monitor_talking(array $queues, string $extension): bool
{
    foreach ($queues as $queue) {
        foreach ($queue['members'] ?? [] as $member) {
            if ((string) ($member['extension'] ?? '') === $extension && ($member['status'] ?? '') === 'talking') {
                return true;
            }
        }
    }
    return false;
}

/** Same rule for the subscriber list: only a number Asterisk knows and reports as talking. */
function cdr_monitor_subscriber(array $extensions, string $extension): bool
{
    foreach ($extensions as $item) {
        if ((string) ($item['extension'] ?? '') === $extension && ($item['channelStatus'] ?? null) === 'talking') {
            return true;
        }
    }
    return false;
}

/** A target is allowed when it is in a live conversation as a queue member or as a known subscriber. */
function cdr_monitor_allowed(array $queues, array $extensions, string $extension): bool
{
    return cdr_monitor_talking($queues, $extension) || cdr_monitor_subscriber($extensions, $extension);
}

/** One start per two seconds and ten per five minutes per account: a stuck button must not dial in a loop. */
function cdr_monitor_throttle(string $login): bool
{
    return cdr_locked('monitor-attempts', function () use ($login) {
        $now = time();
        $attempts = array_filter(cdr_json_read('monitor-attempts'),
            fn($item) => is_array($item) && is_array($item['times'] ?? null));
        $times = array_values(array_filter(array_map('intval', $attempts[$login]['times'] ?? []),
            fn(int $time): bool => $time > $now - 300));
        if ($times && end($times) > $now - 2) {
            return false;
        }
        if (count($times) >= 10) {
            return false;
        }
        $times[] = $now;
        $attempts[$login] = ['times' => $times];
        cdr_json_write('monitor-attempts', $attempts);
        return true;
    });
}

/**
 * Dials the supervisor's own extension and starts ChanSpy on the employee channel the server resolved.
 * The browser never names a channel, so it cannot aim the spy at anything else.
 */
function cdr_monitor_start(array $user, string $extension, string $mode, ?array $scope = null): array
{
    if (!cdr_user_can_monitor($user)) {
        throw new DomainException('Прослушивание доступно только руководителю смены');
    }
    try {
        $store = cdr_operators_store();
        $policy = cdr_access_policy_state($store);
        if (($policy['mode'] ?? 'standard') === 'personal' && $scope === null) {
            $stored = $store['users'][(string) ($user['login'] ?? '')] ?? null;
            $scope = cdr_journal_scope_for_user($user, is_array($stored) ? $stored : null, $store);
        }
    } catch (Throwable) {
        throw new DomainException('Настройки доступа временно недоступны');
    }
    if (!in_array($mode, CDR_MONITOR_MODES, true)) {
        throw new DomainException('Некорректный режим прослушивания');
    }
    $own = (string) ($user['extension'] ?? '');
    if (!preg_match('/^\d{2,5}$/D', $own)) {
        throw new DomainException('К кабинету не привязан внутренний номер');
    }
    if (!preg_match('/^\d{2,5}$/D', $extension)) {
        throw new DomainException('Некорректный внутренний номер');
    }
    if ($extension === $own) {
        throw new DomainException('Нельзя прослушивать собственный номер');
    }
    if ($scope !== null) {
        if (!empty($scope['isDenied']) || !cdr_scope_allows_extension($scope, $extension)) {
            throw new DomainException('Сотрудник недоступен для вашего доступа');
        }
        if (empty($scope['canListen'])) {
            throw new DomainException('Прослушивание недоступно');
        }
    }
    // A queue member in a conversation is the common case; the subscriber list covers everyone else.
    // A broken subscriber list never widens the rule, it only leaves the queue answer in force.
    if (!cdr_monitor_allowed(cdr_queue_snapshot()['queues'], [], $extension)) {
        try {
            $extensions = cdr_extensions_snapshot()['extensions'];
        } catch (Throwable) {
            $extensions = [];
        }
        if (!cdr_monitor_subscriber($extensions, $extension)) {
            throw new DomainException('Сотрудник сейчас не разговаривает');
        }
    }
    $config = cdr_ami_config();
    $credentials = cdr_ami_role_credentials($config, 'monitor');
    if ($credentials === null) {
        throw new RuntimeException('Call monitoring is not configured');
    }
    [$monitorUser, $monitorSecret] = $credentials;
    $deadline = microtime(true) + 5;
    $socket = cdr_ami_login($config, $monitorUser, $monitorSecret, $deadline);
    try {
        $channel = cdr_monitor_channel(cdr_ami_list($socket, ['Action' => 'CoreShowChannels'], $deadline), $extension);
        if ($channel === '') {
            throw new DomainException('Не удалось найти активный разговор сотрудника');
        }
        $response = cdr_ami_action($socket, ['Action' => 'Originate', 'Channel' => "PJSIP/$own",
            'Application' => 'ChanSpy', 'Data' => cdr_monitor_spy_data($channel, $mode), 'Async' => 'true',
            'Timeout' => '20000'], $deadline);
        if (($response['response'] ?? '') !== 'Success') {
            throw new RuntimeException('AMI originate failed: ' . ($response['message'] ?? ''));
        }
        cdr_ami_write($socket, ['Action' => 'Logoff']);
        return ['channel' => $channel, 'mode' => $mode, 'message' => (string) ($response['message'] ?? '')];
    } finally {
        fclose($socket);
    }
}
