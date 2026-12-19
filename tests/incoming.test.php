<?php
declare(strict_types=1);
putenv('CDRVIEWER_CONFIG=' . __DIR__ . '/fixtures/config.php');
require dirname(__DIR__) . '/src/cdr.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function event(string $type, int $offset, string $uid = 'caller', string $name = 'PJSIP/trunk-a', string $bridge = ''): array
{
    return ['eventtype' => $type, 'eventtime' => '2026-11-03 10:00:' . sprintf('%02d', $offset),
        'uniqueid' => $uid, 'channame' => $name, 'extra' => json_encode(['bridge_id' => $bridge])];
}
function queueRow(string $event, int $offset, string $agent = 'NONE', string $one = '', string $two = '', string $three = ''): array
{
    return ['event' => $event, 'time' => '2026-11-03 10:00:' . sprintf('%02d', $offset),
        'queuename' => 'demo_queue', 'agent' => $agent, 'data1' => $one, 'data2' => $two, 'data3' => $three];
}
$leg = ['id' => 1, 'calldate' => '2026-11-03 10:00:00', 'src' => '80000001010', 'dst' => 's',
    'clid' => '', 'dcontext' => 'ivr-main', 'channel' => 'PJSIP/trunk-a', 'dstchannel' => '',
    'duration' => 50, 'billsec' => 50, 'disposition' => 'ANSWERED', 'uniqueid' => 'caller',
    'linkedid' => 'caller', 'lastapp' => 'BackGround', 'recordingfile' => '', 'userfield' => ''];
$menu = cdr_call('caller', [$leg]);
$root = [event('CHAN_START', 0), event('ANSWER', 0), event('HANGUP', 50)];
cdr_apply_incoming_evidence($menu, $root, null);
check($menu['status'] === 'NO ANSWER' && $menu['billsec'] === 0 && $menu['waitsec'] === 50, 'Menu-only metrics');
check($menu['pbxAnswered'] && $menu['disposition'] === 'ANSWERED' && $menu['cdrBillsec'] === 50, 'Billing facts remain separate');

$attempt = cdr_call('caller', [array_replace($leg, ['dstchannel' => 'PJSIP/1000-b', 'lastapp' => 'Queue'])]);
$abandon = cdr_queue_result([queueRow('ENTERQUEUE', 10), queueRow('ABANDON', 50, 'NONE', '1', '1', '40')]);
cdr_apply_incoming_evidence($attempt, [], $abandon);
check($attempt['status'] === 'NO ANSWER' && $attempt['extension'] === '' && $attempt['billsec'] === 0, 'Attempted dstchannel after Answer is not a connected operator');
check($attempt['waitsec'] === 50, 'Abandoned wait includes IVR, not just queue');

$bridged = [...$root, event('BRIDGE_ENTER', 20, 'caller', 'PJSIP/trunk-a', 'bridge'),
    event('BRIDGE_ENTER', 20, 'employee', 'PJSIP/1000-b', 'bridge'),
    event('BRIDGE_EXIT', 35, 'caller', 'PJSIP/trunk-a', 'bridge'),
    event('BRIDGE_EXIT', 35, 'employee', 'PJSIP/1000-b', 'bridge')];
$answered = cdr_call('caller', [$leg]);
cdr_apply_incoming_evidence($answered, $bridged, $abandon);
check($answered['status'] === 'ANSWERED' && $answered['answeredBy'] === '1000', 'Real bridge wins over IVR and earlier queue abandonment');
check($answered['billsec'] === 15 && $answered['waitsec'] === 20 && $answered['duration'] === 50, 'Exclude IVR, ringing and post-conversation time');
$conference = [...$bridged, event('BRIDGE_ENTER', 25, 'employee2', 'PJSIP/1001-c', 'bridge'),
    event('BRIDGE_EXIT', 35, 'employee2', 'PJSIP/1001-c', 'bridge')];
check(cdr_incoming_bridges($answered, $conference)['talk'] === 15, 'Conference time is not counted twice');
$consult = [...$root, event('BRIDGE_ENTER', 10, 'one', 'PJSIP/1000-b', 'consult'),
    event('BRIDGE_ENTER', 10, 'two', 'PJSIP/1001-c', 'consult'),
    event('BRIDGE_EXIT', 20, 'one', 'PJSIP/1000-b', 'consult'),
    event('BRIDGE_EXIT', 20, 'two', 'PJSIP/1001-c', 'consult')];
check(!cdr_incoming_bridges($answered, $consult)['answered'], 'Consultation without caller is not customer talk');
check(!cdr_incoming_bridges($answered, [
    event('CHAN_START', 0),
    event('BRIDGE_ENTER', 20, 'caller', 'PJSIP/trunk-a', 'partial'),
    event('BRIDGE_ENTER', 20, 'employee', 'PJSIP/1000-b', 'partial'),
])['talkKnown'], 'Truncated CEL does not invent a conversation duration');
check(cdr_interval_seconds([[0, 10], [5, 15], [20, 25]]) === 20, 'Union disjoint/overlapping intervals');

$completed = cdr_queue_result([queueRow('ENTERQUEUE', 10), queueRow('CONNECT', 20, '1001', '10'),
    queueRow('COMPLETECALLER', 35, '1001', '10', '15')]);
$fallback = cdr_call('caller', [$leg]);
cdr_apply_incoming_evidence($fallback, [], $completed);
check($fallback['answeredBy'] === '1001' && $fallback['billsec'] === 15 && $fallback['waitsec'] === 20, 'queue_log fallback without CEL');
check($fallback['talkKnown'], 'Completed queue conversation has known duration');
$incomplete = cdr_queue_result([queueRow('CONNECT', 20, 'PJSIP/1001-c', '10')]);
cdr_apply_incoming_evidence($fallback, [], $incomplete);
check($fallback['status'] === 'ANSWERED' && !$fallback['talkKnown'] && $fallback['billsec'] === 0, 'Do not substitute billed IVR time for unknown talk');

$employeeLeg = array_replace($leg, ['id' => 2, 'dstchannel' => 'PJSIP/1000-b', 'billsec' => 15, 'duration' => 30]);
$selected = cdr_call('caller', [$leg, $employeeLeg]);
check($selected['answeredBy'] === '1000' && $selected['cdrBillsec'] === 50, 'Longer menu leg must not hide employee leg');
check(cdr_matches_call($menu, ['result' => 'left-before-queue']), 'A caller who left before the queue is a missed call');
check(!cdr_matches_call($menu, ['result' => 'answered']), 'An IVR answer is not an operator answer');
check(cdr_matches_call($menu, ['result' => 'answered', 'result_neg' => '1']), 'Negated status keeps the missed call');
check(cdr_matches_call($answered, ['result' => 'answered']), 'Employee answer is the answered status');
check(cdr_matches_call($answered, ['billsec_min' => '10', 'billsec_max' => '20']), 'Talk filter uses operator seconds');
check(!cdr_matches_call($answered, ['billsec_min' => '40']), 'Talk filter excludes billed IVR seconds');
check(cdr_matches_call($menu, ['mode' => 'any', 'billsec_max' => '10', 'result' => 'answered']),
    'Any-mode keeps a call that matches one condition');
check(!cdr_matches_call($menu, ['mode' => 'all', 'billsec_max' => '10', 'result' => 'answered']),
    'All-mode drops a call that misses one condition');
check(!cdr_matches_call($fallback, ['billsec_max' => '10']), 'Unknown duration does not pass numeric ranges');

$hangup = static fn(string $uid, string $name, string $source): array => [
    'eventtype' => 'HANGUP', 'eventtime' => '2026-11-03 10:00:50', 'uniqueid' => $uid,
    'channame' => $name, 'extra' => json_encode(['hangupsource' => $source]),
];
check(cdr_ended_by($answered, [...$bridged, $hangup('caller', 'PJSIP/trunk-a', 'PJSIP/trunk-a')]) === 'client',
    'Client hangupsource is the customer');
check(cdr_ended_by($answered, [...$bridged, $hangup('employee', 'PJSIP/1000-b', 'PJSIP/1000-b')]) === 'employee',
    'Employee channel hangupsource is the employee');
check(cdr_ended_by($answered, [...$root, $hangup('caller', 'PJSIP/trunk-a', 'dialplan')]) === 'ivr',
    'Dialplan hangupsource is the IVR');
check(cdr_ended_by($answered, []) === 'unknown', 'Missing HANGUP source stays unknown');

$options = cdr_analytics_options([]);
check($options === ['sla' => 30, 'workDays' => [1, 2, 3, 4, 5], 'workStart' => '09:00', 'workEnd' => '18:00'],
    'Analytics defaults: 30 seconds and weekdays 09:00-18:00');
$options = cdr_analytics_options(['sla' => '5', 'work_days' => '6,7', 'work_start' => '10:00', 'work_end' => '11:00']);
check($options === ['sla' => 5, 'workDays' => [6, 7], 'workStart' => '10:00', 'workEnd' => '11:00'],
    'Analytics settings accept the documented range');
foreach ([['sla' => '4'], ['sla' => '301'], ['work_days' => ''], ['work_days' => '0'],
    ['work_start' => '9:00'], ['work_start' => '18:00', 'work_end' => '09:00']] as $bad) {
    try {
        cdr_analytics_options($bad);
        check(false, 'Invalid analytics option was accepted: ' . json_encode($bad));
    } catch (InvalidArgumentException $error) {
    }
}

$callbacks = cdr_analytics_callbacks(
    [['time' => 1000, 'number' => '101'], ['time' => 2000, 'number' => '102'],
        ['time' => 3000, 'number' => '103'], ['time' => 4000, 'number' => '101'],
        ['time' => 5000, 'number' => '104']],
    ['101' => [999, 1900, 4600], '102' => [5601], '103' => [], '104' => [12200]]
);
check($callbacks['missed'] === 5 && $callbacks['withoutCallback'] === 1, 'Missed calls without a callback');
check($callbacks['uniqueCount'] === 4 && $callbacks['withoutUniqueCount'] === 1, 'Unique callback numbers');
check($callbacks['callbackCount'] === 4 && $callbacks['callbackAvgMinutes'] === 51, 'Average callback time');
check($callbacks['buckets'] === ['15' => 2, '60' => 1, 'more' => 1], 'Callback time buckets');
check(count($callbacks['withoutNumbers']) === 1 && $callbacks['withoutNumbers'][0]['number'] === '103',
    'Missed call numbers without a callback');
echo "Incoming IVR unit checks passed\n";
