<?php
declare(strict_types=1);

require_once __DIR__ . '/incoming.php';

/** Unix time with microseconds for a CEL/queue_log "Y-m-d H:i:s[.u]" value. */
function cdr_ts(string $time): float
{
    $date = DateTimeImmutable::createFromFormat('Y-m-d H:i:s.u', str_contains($time, '.') ? $time : "$time.000000");
    return $date ? (float) $date->format('U.u') : 0.0;
}

function cdr_in(array $values): string
{
    return implode(',', array_fill(0, count($values), '?'));
}

/** Adds queue outcome and transfer count to journal rows; history tables are optional. */
function cdr_enrich_calls(array &$calls, bool $light = false): void
{
    if ($light) {
        cdr_enrich_calls_light($calls);
        return;
    }
    foreach (array_chunk(array_keys($calls), 200) as $indexes) {
        $owners = [];
        $ids = [];
        foreach ($indexes as $index) {
            $ids[] = $calls[$index]['id'];
            foreach ($calls[$index]['historyIds'] as $id) if ((string) $id !== '') $owners[$id] = $calls[$index]['id'];
        }
        $queue = $events = $transfers = [];
        // CEL and queue_log fail independently: one missing table must not hide the other.
        try {
            $statement = cdr_pdo()->prepare('SELECT callid, time, queuename, agent, event, data1, data2, data3 FROM queue_log
                WHERE callid IN (' . cdr_in(array_keys($owners)) . ") AND event IN
                ('ENTERQUEUE','CONNECT','COMPLETECALLER','COMPLETEAGENT','ABANDON','EXITWITHTIMEOUT','EXITEMPTY','EXITWITHKEY')
                ORDER BY time, id");
            $statement->execute(array_keys($owners));
            foreach ($statement as $row) $queue[$owners[$row['callid']]][] = $row;
        } catch (PDOException $error) {
            error_log('cdrviewer: queue history unavailable: ' . $error->getMessage());
        }
        try {
            $statement = cdr_pdo()->prepare('SELECT linkedid, eventtype, eventtime, channame, uniqueid, extra FROM cel
                WHERE linkedid IN (' . cdr_in($ids) . ") AND eventtype IN
                ('CHAN_START','ANSWER','BRIDGE_ENTER','BRIDGE_EXIT','HANGUP','CHAN_END','BLINDTRANSFER','ATTENDEDTRANSFER')
                ORDER BY eventtime, id");
            $statement->execute($ids);
            foreach ($statement as $row) {
                $events[$row['linkedid']][] = $row;
                if (in_array($row['eventtype'], ['BLINDTRANSFER','ATTENDEDTRANSFER'], true)) {
                    $transfers[$row['linkedid']] = ($transfers[$row['linkedid']] ?? 0) + 1;
                }
            }
        } catch (PDOException $error) {
            error_log('cdrviewer: CEL history unavailable: ' . $error->getMessage());
        }
        foreach ($indexes as $index) {
            $call = &$calls[$index];
            $call['queue'] = cdr_queue_result($queue[$call['id']] ?? []);
            $call['transfers'] = $transfers[$call['id']] ?? 0;
            cdr_apply_incoming_evidence($call, $events[$call['id']] ?? [], $call['queue']);
            $call['endedBy'] = cdr_ended_by($call, $events[$call['id']] ?? []);
            $call['ivrHangup'] = $call['direction'] === 'in' && $call['status'] !== 'ANSWERED'
                && $call['queue'] === null && $call['endedBy'] === 'client'
                && in_array($call['lastapp'], ['Playback', 'BackGround', 'VoiceMail'], true);
            if (!$call['talkKnown']) $call['billsec'] = 0;
            // The queue outcome only arrives here, so the visible result is settled once and for all.
            $call['result'] = cdr_result_key($call);
            cdr_participants_finalize($call);
            unset($call['historyIds'], $call['primaryUniqueid'], $call['dialedNumber']);
            unset($call);
        }
    }
}

/**
 * Analytics only needs queue/CEL evidence for incoming calls: that is what decides whether an
 * employee answered. Outgoing/internal calls keep their CDR status and never query history tables.
 */
function cdr_enrich_calls_light(array &$calls): void
{
    foreach (array_chunk(array_keys($calls), 200) as $indexes) {
        $owners = [];
        $ids = [];
        $incoming = [];
        foreach ($indexes as $index) {
            $call = &$calls[$index];
            if (($call['direction'] ?? '') === 'in') {
                $incoming[$index] = true;
                $ids[] = $call['id'];
                foreach ($call['historyIds'] as $id) if ((string) $id !== '') $owners[$id] = $call['id'];
            }
            unset($call);
        }
        $queue = $events = [];
        if ($owners) {
            try {
                $statement = cdr_pdo()->prepare('SELECT callid, time, queuename, agent, event, data1, data2, data3 FROM queue_log
                    WHERE callid IN (' . cdr_in(array_keys($owners)) . ") AND event IN
                    ('ENTERQUEUE','CONNECT','COMPLETECALLER','COMPLETEAGENT','ABANDON','EXITWITHTIMEOUT','EXITEMPTY','EXITWITHKEY')
                    ORDER BY time, id");
                $statement->execute(array_keys($owners));
                foreach ($statement as $row) $queue[$owners[$row['callid']]][] = $row;
            } catch (PDOException $error) {
                error_log('cdrviewer: queue history unavailable: ' . $error->getMessage());
            }
        }
        if ($ids) {
            try {
                $statement = cdr_pdo()->prepare('SELECT linkedid, eventtype, eventtime, channame, uniqueid, extra FROM cel
                    WHERE linkedid IN (' . cdr_in($ids) . ") AND eventtype IN
                    ('CHAN_START','BRIDGE_ENTER','BRIDGE_EXIT','HANGUP','CHAN_END')
                    ORDER BY eventtime, id");
                $statement->execute($ids);
                foreach ($statement as $row) $events[$row['linkedid']][] = $row;
            } catch (PDOException $error) {
                error_log('cdrviewer: CEL history unavailable: ' . $error->getMessage());
            }
        }
        foreach ($indexes as $index) {
            $call = &$calls[$index];
            if (isset($incoming[$index])) {
                $call['queue'] = cdr_queue_result($queue[$call['id']] ?? []);
                $call['transfers'] = 0;
                cdr_apply_incoming_evidence($call, $events[$call['id']] ?? [], $call['queue']);
                $call['endedBy'] = 'unknown';
                $call['ivrHangup'] = false;
            } else {
                $call['queue'] = null;
                $call['transfers'] = 0;
                $call['endedBy'] = 'unknown';
                $call['ivrHangup'] = false;
            }
            if (!$call['talkKnown']) $call['billsec'] = 0;
            $call['result'] = cdr_result_key($call);
            cdr_participants_finalize($call);
            unset($call['historyIds'], $call['primaryUniqueid'], $call['dialedNumber']);
            unset($call);
        }
    }
}

function cdr_party(array $channel): string
{
    return $channel['ext'] !== '' ? $channel['ext'] : ($channel['num'] !== '' ? $channel['num'] : $channel['name']);
}

function cdr_client_label(array $call, array $primary): string
{
    // The first CEL event can precede caller-ID normalization in the dialplan.
    return $call['direction'] === 'in'
        ? ($call['src'] ?: ($primary['num'] ?: 'Клиент'))
        : cdr_party($primary);
}

function cdr_hangup_text(array $channel, array $primary, bool $incoming): string
{
    return match (true) {
        $channel['source'] === $primary['name'] => $incoming ? 'Клиент положил трубку' : cdr_party($primary) . ' положил трубку',
        $channel['source'] !== '' && !str_starts_with($channel['source'], 'dialplan') => 'Трубку положил ' . cdr_party(['ext' => cdr_channel_extension($channel['source']), 'num' => '', 'name' => $channel['source']]),
        $channel['dialstatus'] === 'NOANSWER' => 'Абонент не ответил',
        $channel['dialstatus'] === 'BUSY' => 'Абонент занят',
        in_array($channel['dialstatus'], ['CONGESTION', 'CHANUNAVAIL'], true) => 'Абонент недоступен',
        default => 'Звонок завершён',
    };
}

/** Builds the step-by-step story of one call from CDR, CEL and queue_log. */
function cdr_history(string $id, ?array $scope = null): ?array
{
    $scope ??= cdr_journal_scope_all();
    $pdo = cdr_pdo();
    if (preg_match('/^cdr-(\d+)$/', $id, $match)) {
        $find = $pdo->prepare('SELECT * FROM cdr WHERE id = ?');
        $find->execute([(int) $match[1]]);
        $row = $find->fetch();
        if (!$row) return null;
        if ($row['linkedid'] !== '') {
            $statement = $pdo->prepare('SELECT * FROM cdr WHERE linkedid = ? ORDER BY calldate, id');
            $statement->execute([$row['linkedid']]);
        } elseif ($row['uniqueid'] !== '') {
            $statement = $pdo->prepare("SELECT * FROM cdr WHERE linkedid = '' AND uniqueid = ? ORDER BY calldate, id");
            $statement->execute([$row['uniqueid']]);
        } else {
            $statement = $pdo->prepare('SELECT * FROM cdr WHERE id = ?');
            $statement->execute([(int) $row['id']]);
        }
        $legs = $statement->fetchAll();
    } else {
        $statement = $pdo->prepare('SELECT * FROM cdr WHERE linkedid = ? ORDER BY calldate, id');
        $statement->execute([$id]);
        $legs = $statement->fetchAll();
        if (!$legs) {
            $statement = $pdo->prepare("SELECT * FROM cdr WHERE linkedid = '' AND uniqueid = ? ORDER BY calldate, id");
            $statement->execute([$id]);
            $legs = $statement->fetchAll();
        }
    }
    if (!$legs) {
        return null;
    }
    $firstLeg = $legs[0];
    $groupKey = $firstLeg['linkedid'] !== '' ? (string) $firstLeg['linkedid']
        : ($firstLeg['uniqueid'] !== '' ? (string) $firstLeg['uniqueid'] : $id);
    $calls = [cdr_call($groupKey, $legs)];
    cdr_enrich_calls($calls);
    $call = $calls[0];
    if (!cdr_call_allowed($scope, $call)) {
        return null;
    }
    if (!cdr_call_all_participants_allowed($scope, $call)) {
        // A transfer across departments: do not expose the other participants' detailed history or shared comment.
        $projected = cdr_call_project($scope, $call);
        $projected['comment'] = '';
        $projected['channel'] = '';
        $projected['dstchannel'] = '';
        return ['call' => $projected, 'steps' => [], 'recordings' => [],
            'complete' => false, 'restricted' => true];
    }
    $incoming = $call['direction'] === 'in';

    $recordings = [];
    if (!empty($scope['canListen'])) {
        foreach ($legs as $leg) {
            $path = cdr_recording_path($leg['recordingfile'], $leg['calldate']);
            if ($path !== null && !isset($recordings[$path])) {
                $recordings[$path] = ['id' => (int) $leg['id'], 'dstchannel' => $leg['dstchannel']];
            }
        }
    }
    $recordings = array_values($recordings);

    $events = [];
    $queueRows = [];
    try {
        $statement = $pdo->prepare("SELECT eventtype, eventtime, cid_num, exten, channame, appname, appdata, uniqueid, extra
            FROM cel WHERE linkedid = ? AND appname <> 'MixMonitor' ORDER BY eventtime, id");
        $statement->execute([$legs[0]['linkedid'] !== '' ? $legs[0]['linkedid'] : $id]);
        $events = $statement->fetchAll();
        $callids = array_values(array_unique(array_column($events, 'uniqueid')));
        if ($callids) {
            $statement = $pdo->prepare('SELECT time, callid, queuename, agent, event, data1, data2, data3 FROM queue_log
                WHERE callid IN (' . cdr_in($callids) . ') ORDER BY time, id');
            $statement->execute($callids);
            $queueRows = $statement->fetchAll();
        }
    } catch (PDOException $error) {
        error_log('cdrviewer: call history unavailable: ' . $error->getMessage());
    }
    if (!$events) {
        return ['call' => cdr_call_project($scope, $call), 'steps' => [],
            'recordings' => array_column($recordings, 'id'), 'complete' => false];
    }

    $channels = [];
    $bridges = [];
    $steps = [];
    $last = 0.0;
    foreach ($events as $event) {
        $time = cdr_ts($event['eventtime']);
        $last = max($last, $time);
        $channel = &$channels[$event['uniqueid']];
        $channel ??= ['uid' => $event['uniqueid'], 'name' => $event['channame'], 'ext' => cdr_channel_extension($event['channame']), 'num' => '',
            'start' => $time, 'answer' => null, 'end' => null, 'source' => '', 'dialstatus' => '', 'cause' => 0];
        if ($channel['num'] === '' && $event['cid_num'] !== '') {
            $channel['num'] = $event['cid_num'];
        }
        $extra = json_decode($event['extra'] ?: '{}', true) ?: [];
        switch ($event['eventtype']) {
            case 'ANSWER':
                $channel['answer'] ??= $time;
                break;
            case 'HANGUP':
                $channel['end'] = $time;
                $channel['cause'] = (int) ($extra['hangupcause'] ?? 0);
                $channel['source'] = (string) ($extra['hangupsource'] ?? '');
                $channel['dialstatus'] = (string) ($extra['dialstatus'] ?? '');
                break;
            case 'CHAN_END':
                $channel['end'] ??= $time;
                break;
            case 'BRIDGE_ENTER':
            case 'BRIDGE_EXIT':
                $bridge = (string) ($extra['bridge_id'] ?? '');
                if ($event['eventtype'] === 'BRIDGE_ENTER') {
                    $bridges[$bridge][] = ['uniqueid' => $event['uniqueid'], 'enter' => $time, 'exit' => null];
                } else {
                    foreach ($bridges[$bridge] ?? [] as $i => $member) {
                        if ($member['uniqueid'] === $event['uniqueid'] && $member['exit'] === null) {
                            $bridges[$bridge][$i]['exit'] = $time;
                        }
                    }
                }
                break;
            case 'BLINDTRANSFER':
            case 'ATTENDEDTRANSFER':
                $target = (string) ($extra['extension'] ?? cdr_channel_extension((string) ($extra['transfer_target_channel_name'] ?? '')));
                $steps[] = ['kind' => 'transfer', 'start' => $time, 'end' => $time,
                    'title' => ($channel['ext'] ?: 'Сотрудник') . ' переводит звонок' . ($target !== '' ? " на $target" : ''),
                    'details' => [$event['eventtype'] === 'BLINDTRANSFER' ? 'Прямой перевод' : 'Перевод с предварительным разговором']];
                break;
        }
        unset($channel);
    }
    $primaryId = isset($channels[$legs[0]['linkedid']]) ? $legs[0]['linkedid'] : array_key_first($channels);
    $primary = $channels[$primaryId];
    $primary['end'] ??= $last;
    $clientLabel = cdr_client_label($call, $primary);

    $steps[] = ['kind' => 'start', 'start' => $primary['start'], 'end' => $primary['start'],
        'title' => $incoming ? "Входящий звонок с {$clientLabel}" : cdr_party($primary) . " звонит на {$call['dst']}",
        'details' => $incoming && $legs[0]['dst'] !== '' ? ["Звонок на номер {$legs[0]['dst']}"] : []];

    $callerHungUp = $primary['source'] === $primary['name'];
    $ringResult = [];
    $enter = null;
    foreach ($queueRows as $row) {
        $time = cdr_ts($row['time']);
        if ($row['event'] === 'ENTERQUEUE') {
            $enter = ['time' => $time, 'queue' => $row['queuename']];
        } elseif ($row['event'] === 'RINGNOANSWER') {
            $ringResult[$row['agent']] = 'не ответил';
        } elseif ($enter !== null && in_array($row['event'], ['CONNECT', 'ABANDON', 'EXITWITHTIMEOUT', 'EXITEMPTY', 'EXITWITHKEY'], true)) {
            $text = match ($row['event']) {
                'CONNECT' => "Ответил {$row['agent']} через {$row['data1']} с",
                'ABANDON' => "Клиент положил трубку, прождав {$row['data3']} с",
                'EXITWITHTIMEOUT' => "Время ожидания истекло ({$row['data3']} с), никто не ответил",
                'EXITEMPTY' => 'В очереди нет доступных сотрудников',
                default => 'Клиент вышел из очереди нажатием клавиши',
            };
            $steps[] = ['kind' => 'queue', 'start' => $enter['time'], 'end' => $time,
                'title' => "Очередь «{$enter['queue']}»", 'details' => [$text], 'outcome' => strtolower($row['event'])];
            $enter = null;
        }
    }

    // Parties rung at the same moment (ring group, queue ringall) form one step.
    $rung = array_filter($channels, fn ($channel, $uid) => $uid !== $primaryId, ARRAY_FILTER_USE_BOTH);
    uasort($rung, fn ($a, $b) => $a['start'] <=> $b['start']);
    $groups = [];
    foreach ($rung as $channel) {
        $group = array_key_last($groups);
        if ($group !== null && $channel['start'] - $groups[$group][0]['start'] < 1.5) {
            $groups[$group][] = $channel;
        } else {
            $groups[] = [$channel];
        }
    }
    foreach ($groups as $group) {
        $someoneAnswered = array_filter($group, fn ($channel) => $channel['answer'] !== null) !== [];
        $details = [];
        $end = $group[0]['start'];
        foreach ($group as $channel) {
            $stop = $channel['answer'] ?? $channel['end'] ?? $last;
            $end = max($end, $stop);
            $seconds = (int) round($stop - $channel['start']);
            $details[] = cdr_party($channel) . ' — ' . match (true) {
                $channel['answer'] !== null => "ответил через $seconds с",
                $someoneAnswered || $channel['cause'] === 26 => "звонил $seconds с, ответил другой сотрудник",
                isset($ringResult[$channel['ext']]) => "не ответил за $seconds с",
                $channel['cause'] === 17 || $channel['dialstatus'] === 'BUSY' => 'занято',
                $channel['cause'] === 21 => "вызов отклонён через $seconds с",
                $callerHungUp && abs(($channel['end'] ?? $last) - $primary['end']) < 1 => "звонил $seconds с, " . ($incoming ? 'клиент положил трубку' : 'звонивший сбросил вызов'),
                default => "не ответил ($seconds с)",
            };
        }
        $names = array_map('cdr_party', $group);
        $steps[] = ['kind' => 'ring', 'start' => $group[0]['start'], 'end' => $end,
            'title' => count($group) > 1 ? 'Вызов сотрудникам: ' . implode(', ', $names) : "Вызов {$names[0]}", 'details' => $details];
    }

    foreach ($bridges as $members) {
        for ($i = 0; $i < count($members); $i++) {
            for ($j = $i + 1; $j < count($members); $j++) {
                $start = max($members[$i]['enter'], $members[$j]['enter']);
                $end = min($members[$i]['exit'] ?? $last, $members[$j]['exit'] ?? $last);
                if ($end <= $start) {
                    continue;
                }
                $a = $channels[$members[$i]['uniqueid']];
                $b = $channels[$members[$j]['uniqueid']];
                if ($members[$j]['uniqueid'] === $primaryId) {
                    [$a, $b] = [$b, $a];
                }
                if ($incoming && ($a['uid'] !== $primaryId || $b['ext'] === '')) continue;
                $label = fn ($channel) => $channel['uid'] === $primaryId ? $clientLabel : cdr_party($channel);
                $step = ['kind' => 'talk', 'start' => $start, 'end' => $end, 'title' => 'Разговор: ' . $label($a) . ' — ' . $label($b), 'details' => []];
                foreach ($recordings as $recording) {
                    if (count($recordings) > 1 && in_array($recording['dstchannel'], [$a['name'], $b['name']], true)) {
                        $step['recordingId'] = $recording['id'];
                    }
                }
                $steps[] = $step;
            }
        }
    }

    // A single recording belongs to the sole conversation; after transfers it may span several steps.
    $talkIndexes = array_keys(array_filter($steps, fn ($step) => $step['kind'] === 'talk'));
    if (count($recordings) === 1 && count($talkIndexes) === 1) {
        $steps[$talkIndexes[0]]['recordingId'] = $recordings[0]['id'];
    }
    $steps[] = ['kind' => 'end', 'start' => $primary['end'], 'end' => $primary['end'], 'title' => 'Звонок завершён',
        'details' => [cdr_hangup_text($primary, $primary, $incoming)]];
    if (empty($scope['canListen'])) {
        foreach ($steps as &$step) unset($step['recordingId']);
        unset($step);
    }

    $order = ['start' => 0, 'queue' => 1, 'ring' => 2, 'talk' => 3, 'transfer' => 4, 'end' => 5];
    // Start and end are pinned: queue_log stores whole seconds and may sort before the first CEL event.
    usort($steps, fn ($a, $b) => [$a['kind'] === 'start' ? 0 : ($a['kind'] === 'end' ? 2 : 1), $a['start'], $order[$a['kind']]]
        <=> [$b['kind'] === 'start' ? 0 : ($b['kind'] === 'end' ? 2 : 1), $b['start'], $order[$b['kind']]]);
    $talk = array_sum(array_map(fn ($step) => $step['kind'] === 'talk' ? $step['end'] - $step['start'] : 0, $steps));
    $firstTalk = array_values(array_filter($steps, fn ($step) => $step['kind'] === 'talk'))[0]['start'] ?? $primary['end'];
    foreach ($steps as &$step) {
        $step['time'] = date('H:i:s', (int) floor($step['start']));
        $step['seconds'] = (int) round($step['end'] - $step['start']);
        unset($step['start'], $step['end']);
    }
    unset($step);
    return [
        'call' => cdr_call_project($scope, $call),
        'steps' => $steps,
        'recordings' => array_values(array_map(fn ($r) => $r['id'], array_filter($recordings, fn ($r) => !in_array($r['id'], array_column($steps, 'recordingId'), true)))),
        'totals' => $incoming
            ? ['wait' => $call['waitsec'], 'talk' => $call['billsec'], 'total' => $call['duration'], 'talkKnown' => $call['talkKnown']]
            : ['wait' => (int) round($firstTalk - $primary['start']), 'talk' => (int) round($talk), 'total' => (int) round($primary['end'] - $primary['start'])],
        'complete' => true,
    ];
}
