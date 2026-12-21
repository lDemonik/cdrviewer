<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/ami.php';

/** Extracts the display name from an Asterisk CallerID value and drops a leading number. */
function cdr_callerid_name(string $value, string $extension = ''): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/^"(.*)"\s*<[^>]*>$/u', $value, $match)
        || preg_match('/^(.*?)\s*<[^>]*>$/u', $value, $match)) {
        $value = $match[1];
    }
    $value = trim($value, " \t\n\r\0\x0B\"");
    if ($extension !== '' && preg_match('/^' . preg_quote($extension, '/') . '\s+(.+)$/u', $value, $match)) {
        $value = trim($match[1]);
    }
    return $value;
}

/** PJSIP endpoints loaded in Asterisk, limited to numeric internal numbers. */
function cdr_ami_pjsip_endpoints($socket, float $deadline): array
{
    $events = cdr_ami_list($socket, ['Action' => 'PJSIPShowEndpoints'], $deadline);
    $extensions = [];
    foreach ($events as $event) {
        if (($event['event'] ?? '') !== 'EndpointList'
            || strtolower((string) ($event['objecttype'] ?? '')) !== 'endpoint') {
            continue;
        }
        $extension = (string) ($event['objectname'] ?? '');
        if (!preg_match('/^\d{2,5}$/D', $extension)) {
            continue;
        }
        $extensions[$extension] = [
            'extension' => $extension,
            'name' => $extension,
            'device' => "PJSIP/$extension",
        ];
    }
    if (count($extensions) > 500) {
        $extensions = array_slice($extensions, 0, 500, true);
    }
    ksort($extensions, SORT_NATURAL);
    return $extensions;
}

/** Reads names from the endpoint callerid without exposing any other PJSIP setting. */
function cdr_ami_endpoint_names($socket, array $extensions, float $deadline): array
{
    $names = [];
    foreach ($extensions as $extension => $item) {
        $extension = (string) $extension;
        $response = cdr_ami_action($socket, [
            'Action' => 'Getvar',
            'Variable' => "PJSIP_ENDPOINT($extension,callerid)",
        ], $deadline);
        if (($response['response'] ?? '') !== 'Success') {
            continue;
        }
        $name = cdr_callerid_name((string) ($response['value'] ?? ''), $extension);
        if ($name !== '') {
            $names[$extension] = $name;
        }
    }
    return $names;
}

/** Merges discovered endpoints and queue members without losing a real name. */
function cdr_extensions_merge(array $base, array $incoming): array
{
    foreach ($incoming as $extension => $item) {
        $extension = (string) $extension;
        if (!preg_match('/^\d{2,5}$/D', $extension)) {
            continue;
        }
        $name = trim((string) ($item['name'] ?? ''));
        $device = trim((string) ($item['device'] ?? ''));
        if (!preg_match('~^(?:PJSIP|SIP|IAX2)/[\w@.-]{1,80}$~D', $device)) {
            $device = "PJSIP/$extension";
        }
        if (!isset($base[$extension])) {
            $base[$extension] = [
                'extension' => $extension,
                'name' => $name !== '' ? $name : $extension,
                'device' => $device,
            ];
            continue;
        }
        if ($name !== '' && $name !== $extension) {
            $base[$extension]['name'] = $name;
        }
    }
    ksort($base, SORT_NATURAL);
    return $base;
}

/** All PJSIP endpoints and queue members discovered through AMI. */
function cdr_ami_discover($socket, float $deadline): array
{
    $pjsipExtensions = cdr_ami_pjsip_endpoints($socket, $deadline);
    $extensions = $pjsipExtensions;
    if ($extensions) {
        foreach (cdr_ami_endpoint_names($socket, $extensions, $deadline) as $extension => $name) {
            if (isset($extensions[$extension])) {
                $extensions[$extension]['name'] = $name;
            }
        }
    }
    $queues = cdr_ami_queues($socket, $deadline, $extensions);
    foreach ($queues as &$queue) {
        foreach ($queue['members'] as &$member) {
            $extension = (string) ($member['extension'] ?? '');
            if (!preg_match('/^\d{2,5}$/D', $extension)) {
                continue;
            }
            $member['name'] = cdr_callerid_name((string) ($member['name'] ?? ''), $extension);
            $device = preg_match('~^(?:PJSIP|SIP|IAX2)/\d{2,5}$~D', (string) ($member['device'] ?? ''))
                ? (string) $member['device'] : "PJSIP/$extension";
            $extensions = cdr_extensions_merge($extensions, [$extension => [
                'extension' => $extension,
                'name' => $member['name'],
                'device' => $device,
            ]]);
        }
        unset($member);
    }
    unset($queue);
    if (count($extensions) > 500) {
        $extensions = array_slice($extensions, 0, 500, true);
    }
    ksort($extensions, SORT_NATURAL);
    // Only real PJSIP endpoints are safe click-to-call targets; queue-only SIP/IAX2
    // members are still visible in the address book but cannot be originated directly.
    $callbackExtensions = [];
    foreach ($pjsipExtensions as $extension => $item) {
        $extension = (string) $extension;
        if (isset($extensions[$extension])) {
            $callbackExtensions[] = $extension;
        }
    }
    usort($callbackExtensions, 'strnatcmp');
    return [
        'queues' => $queues,
        'extensions' => $extensions,
        'callbackExtensions' => $callbackExtensions,
        'updatedAt' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
}

/**
 * Combines discovered PJSIP endpoints with AMI device and channel states.
 * Only names from endpoint callerid and derived states leave this function, never callers.
 */
function cdr_extension_states(array $extensions, array $devices, array $channels, array $names = []): array
{
    $states = [];
    foreach ($devices as $event) {
        if (($event['event'] ?? '') === 'DeviceStateChange' && isset($event['device'], $event['state'])) {
            $states[$event['device']] = strtoupper($event['state']);
        }
    }
    $calls = [];
    foreach ($channels as $event) {
        $channel = $event['channel'] ?? '';
        $dash = strrpos($channel, '-');
        if (($event['event'] ?? '') === 'CoreShowChannel' && $dash !== false) {
            $calls[substr($channel, 0, $dash)][] = (int) ($event['channelstate'] ?? 0);
        }
    }
    $result = [];
    foreach ($extensions as $extension => $item) {
        $extension = (string) $extension;
        $state = $states[$item['device']] ?? 'UNKNOWN';
        $channelStates = $calls[$item['device']] ?? [];
        $result[] = [
            'extension' => $extension,
            'name' => $names[$extension] ?? $item['name'],
            'online' => in_array($state, ['UNAVAILABLE', 'INVALID'], true) ? false : ($state === 'UNKNOWN' ? null : true),
            // An answered channel wins if call waiting rings on the same phone. 6 = Up, 4/5 = Ring/Ringing.
            'channelStatus' => in_array(6, $channelStates, true) ? 'talking'
                : (array_intersect([4, 5], $channelStates) ? 'ringing' : null),
        ];
    }
    usort($result, fn($a, $b) => strnatcmp($a['extension'], $b['extension']));
    return $result;
}

/**
 * DeviceStateList only reports devices Asterisk has cached (e.g. queue members), so the rest
 * are asked one by one through the DEVICE_STATE function.
 */
function cdr_ami_device_states($socket, array $extensions, float $deadline): array
{
    $events = cdr_ami_list($socket, ['Action' => 'DeviceStateList'], $deadline);
    $known = array_column($events, 'device');
    foreach ($extensions as $item) {
        if (!in_array($item['device'], $known, true)) {
            $response = cdr_ami_action($socket, ['Action' => 'Getvar', 'Variable' => "DEVICE_STATE({$item['device']})"], $deadline);
            if (($response['response'] ?? '') === 'Success' && ($response['value'] ?? '') !== '') {
                $events[] = ['event' => 'DeviceStateChange', 'device' => $item['device'], 'state' => $response['value']];
                $known[] = $item['device'];
            }
        }
    }
    return $events;
}

/** Needs an AMI user with write = reporting,system for endpoint discovery and states. */
function cdr_extensions_snapshot(): array
{
    $config = cdr_ami_config();
    $deadline = microtime(true) + 4;
    $socket = cdr_ami_login($config, $config['username'], $config['secret'], $deadline);
    try {
        $discovery = cdr_ami_discover($socket, $deadline);
        $extensions = $discovery['extensions'];
        if (!$extensions) {
            cdr_ami_write($socket, ['Action' => 'Logoff']);
            return ['extensions' => [], 'callbackExtensions' => [], 'updatedAt' => $discovery['updatedAt'], 'stale' => false];
        }
        $devices = cdr_ami_device_states($socket, $extensions, $deadline);
        $channels = cdr_ami_list($socket, ['Action' => 'CoreShowChannels'], $deadline);
        cdr_ami_write($socket, ['Action' => 'Logoff']);
        return ['extensions' => cdr_extension_states($extensions, $devices, $channels),
            'callbackExtensions' => $discovery['callbackExtensions'] ?? [],
            'updatedAt' => $discovery['updatedAt'], 'stale' => false];
    } finally {
        fclose($socket);
    }
}

function cdr_queue_names(array $queues, array $extensions): array
{
    $names = array_column($extensions, 'name', 'extension');
    $states = array_column($extensions, 'channelStatus', 'extension');
    foreach ($queues as &$queue) {
        foreach ($queue['members'] as &$member) {
            $extension = (string) ($member['extension'] ?? '');
            $memberName = cdr_callerid_name((string) ($member['name'] ?? ''), $extension);
            // Prefer the queue member name from queues.conf, then the endpoint callerid.
            if ($memberName === '' || $memberName === $extension) {
                $memberName = (string) ($names[$extension] ?? '');
            }
            $member['name'] = $memberName !== '' ? $memberName : ($extension !== '' ? $extension : 'Участник');
            // PJSIP device_state_busy_at can report BUSY even before the phone answers.
            $state = $states[$extension] ?? null;
            if (in_array($state, ['ringing', 'talking'], true)) {
                $member['status'] = $state;
                $member['inCall'] = $state === 'talking';
            }
        }
        unset($member);
    }
    unset($queue);
    return $queues;
}

/** Keeps only queues that contain the requested extension. */
function cdr_queues_for_extension(array $queues, string $extension): array
{
    if ($extension === '') return [];
    return array_values(array_filter($queues, function (array $queue) use ($extension): bool {
        foreach ($queue['members'] as $member) {
            if ((string) ($member['extension'] ?? '') === $extension) return true;
        }
        return false;
    }));
}
