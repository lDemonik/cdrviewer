<?php
declare(strict_types=1);

/** Union of conversation intervals: conferences and duplicate bridge events must not double-count. */
function cdr_interval_seconds(array $intervals): int
{
    usort($intervals, fn($a, $b) => $a[0] <=> $b[0]);
    $seconds = 0.0;
    $current = null;
    foreach ($intervals as [$start, $end]) {
        if ($current !== null && $start <= $current[1]) {
            $current[1] = max($current[1], $end);
        } else {
            if ($current !== null) $seconds += $current[1] - $current[0];
            $current = [$start, $end];
        }
    }
    if ($current !== null) $seconds += $current[1] - $current[0];
    return (int) round($seconds);
}

/** Only a bridge between the original caller and an internal employee proves a conversation. */
function cdr_incoming_bridges(array $call, array $events): array
{
    $primary = $call['primaryUniqueid'];
    $bridges = [];
    $channels = [];
    $ends = [];
    $last = 0.0;
    $started = $ended = false;
    foreach ($events as $event) {
        $uid = $event['uniqueid'];
        $time = cdr_ts($event['eventtime']);
        $last = max($last, $time);
        $channels[$uid] = cdr_channel_extension($event['channame']);
        if (in_array($event['eventtype'], ['HANGUP', 'CHAN_END'], true)) $ends[$uid] ??= $time;
        if ($uid === $primary) {
            $started = $started || $event['eventtype'] === 'CHAN_START';
            $ended = $ended || in_array($event['eventtype'], ['HANGUP', 'CHAN_END'], true);
        }
        $extra = json_decode($event['extra'] ?: '{}', true) ?: [];
        $bridge = $extra['bridge_id'] ?? '';
        if ($bridge === '') continue;
        if ($event['eventtype'] === 'BRIDGE_ENTER') {
            $bridges[$bridge][] = ['uid' => $uid, 'start' => $time, 'end' => null];
        } elseif ($event['eventtype'] === 'BRIDGE_EXIT') {
            foreach ($bridges[$bridge] ?? [] as $i => $member) {
                if ($member['uid'] === $uid && $member['end'] === null) $bridges[$bridge][$i]['end'] = $time;
            }
        }
    }
    $intervals = [];
    $employee = '';
    $employees = [];
    $first = null;
    $talkKnown = true;
    foreach ($bridges as $members) {
        foreach ($members as $caller) {
            if ($caller['uid'] !== $primary) continue;
            foreach ($members as $other) {
                if ($other['uid'] === $primary || ($channels[$other['uid']] ?? '') === '') continue;
                $start = max($caller['start'], $other['start']);
                $callerEnd = $caller['end'] ?? $ends[$primary] ?? null;
                $otherEnd = $other['end'] ?? $ends[$other['uid']] ?? null;
                $end = min($callerEnd ?? $last, $otherEnd ?? $last);
                if ($end < $start) continue;
                $talkKnown = $talkKnown && ($callerEnd !== null || $otherEnd !== null);
                $intervals[] = [$start, $end];
                $employees[$channels[$other['uid']]] = $channels[$other['uid']];
                if ($first === null || $start < $first) {
                    $first = $start;
                    $employee = $channels[$other['uid']];
                }
            }
        }
    }
    return ['complete' => $started && $ended, 'answered' => $first !== null, 'first' => $first,
        'employee' => $employee, 'employees' => array_values($employees),
        'talk' => cdr_interval_seconds($intervals), 'talkKnown' => $talkKnown];
}

/** Queue hold time excludes IVR; use CONNECT's timestamp for time from call start. */
function cdr_queue_result(array $rows): ?array
{
    if (!$rows) return null;
    $result = ['name' => $rows[0]['queuename'], 'outcome' => '', 'wait' => 0, 'agent' => '',
        'agents' => [], 'connectedAt' => null, 'talk' => 0, 'talkKnown' => false];
    $intervals = [];
    $open = null;
    $incomplete = false;
    foreach ($rows as $row) {
        $time = cdr_ts($row['time']);
        if ($row['event'] === 'CONNECT') {
            $incomplete = $incomplete || $open !== null;
            if ($result['connectedAt'] === null) {
                $result['connectedAt'] = $time;
                $result['agent'] = $row['agent'];
                $result['wait'] = (int) $row['data1'];
            }
            if ((string) $row['agent'] !== '' && !in_array($row['agent'], $result['agents'], true)) {
                $result['agents'][] = (string) $row['agent'];
            }
            $result['outcome'] = 'answered';
            $open = $time;
            $result['talkKnown'] = false;
        } elseif (in_array($row['event'], ['COMPLETECALLER', 'COMPLETEAGENT'], true) && $open !== null) {
            // COMPLETE data2 is conversation time, not the trunk's billsec.
            $intervals[] = [$open, $open + max(0, (int) $row['data2'])];
            $open = null;
            $result['talkKnown'] = !$incomplete;
        } elseif ($result['outcome'] !== 'answered') {
            $result['outcome'] = match ($row['event']) {
                'ABANDON' => 'abandoned', 'EXITWITHTIMEOUT' => 'timeout',
                'EXITEMPTY' => 'empty', 'EXITWITHKEY' => 'key', default => $result['outcome'],
            };
            if ($row['event'] !== 'ENTERQUEUE') $result['wait'] = (int) $row['data3'];
        }
    }
    $result['talk'] = cdr_interval_seconds($intervals);
    return $result;
}

/** Who ended the call, from CEL HANGUP evidence: client, employee, IVR or unknown. */
function cdr_ended_by(array $call, array $events): string
{
    $primary = (string) ($call['primaryUniqueid'] ?? '');
    $names = [];
    foreach ($events as $event) {
        $names[(string) ($event['uniqueid'] ?? '')] = (string) ($event['channame'] ?? '');
    }
    $primaryName = $names[$primary] ?? (string) ($call['channel'] ?? '');
    for ($index = count($events) - 1; $index >= 0; $index--) {
        $event = $events[$index];
        if (($event['eventtype'] ?? '') !== 'HANGUP') continue;
        $extra = json_decode((string) ($event['extra'] ?? '') ?: '{}', true) ?: [];
        $source = (string) ($extra['hangupsource'] ?? '');
        if ($source === '') continue;
        if ($source === $primaryName) {
            return ($call['direction'] ?? '') === 'in' ? 'client' : 'employee';
        }
        if ($source === 'dialplan' || str_starts_with($source, 'app-')) return 'ivr';
        if (cdr_channel_extension($source) !== '') return 'employee';
        return ($call['direction'] ?? '') === 'internal' ? 'unknown' : 'client';
    }
    return 'unknown';
}

function cdr_apply_incoming_evidence(array &$call, array $events, ?array $queue): void
{
    if ($call['direction'] !== 'in') return;
    $bridge = cdr_incoming_bridges($call, $events);
    $answered = $bridge['answered'] || ($queue['outcome'] ?? '') === 'answered';
    if ($answered) {
        $call['status'] = 'ANSWERED';
        $employee = $bridge['employee'];
        if ($employee === '') {
            $agent = $queue['agent'];
            $employee = cdr_is_extension($agent) ? $agent : cdr_channel_extension($agent);
        }
        $call['answeredBy'] = $call['extension'] = $employee;
        $call['operator'] = $employee !== '' ? "Доб. $employee" : '—';
        if ($employee !== '') {
            $call['dst'] = $employee;
            $call['dstName'] = "Доб. $employee";
        }
        $participants = [];
        foreach ([$employee, ...($bridge['employees'] ?? []), ...($queue['agents'] ?? []), $queue['agent'] ?? ''] as $possible) {
            $possible = cdr_participant_agent((string) $possible);
            if ($possible !== '') $participants[] = $possible;
        }
        $call['_participants'] = array_values(array_unique($participants));
        $first = $bridge['first'] ?? $queue['connectedAt'];
        $call['waitsec'] = max(0, (int) round($first - cdr_ts($call['calldate'])));
        $bridgeKnown = $bridge['answered'] && $bridge['talkKnown'];
        $call['talkKnown'] = $bridgeKnown || ($queue['talkKnown'] ?? false);
        $call['billsec'] = $bridgeKnown ? $bridge['talk'] : (($queue['talkKnown'] ?? false) ? $queue['talk'] : 0);
    } elseif ($bridge['complete'] || $queue !== null || $call['answeredBy'] === '') {
        // ANSWER on the trunk and an attempted dstchannel alone are not an employee answer.
        $call['_participants'] = [];
        if ($call['status'] === 'ANSWERED' || $call['pbxAnswered']) $call['status'] = 'NO ANSWER';
        $call['answeredBy'] = $call['extension'] = '';
        $call['operator'] = '—';
        $call['dst'] = $call['dialedNumber'];
        $call['dstName'] = 'Нет ответа';
        $call['billsec'] = 0;
        $call['waitsec'] = $call['duration'];
        $call['talkKnown'] = true;
    }
}
