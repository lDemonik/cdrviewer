<?php
declare(strict_types=1);

putenv('CDRVIEWER_CONFIG=' . __DIR__ . '/fixtures/config.php');
require dirname(__DIR__) . '/src/cdr.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$direct = ['direction' => 'in', 'status' => 'NO ANSWER', 'queue' => null,
    '_participants' => [], '_rung' => ['1101']];
cdr_participants_finalize($direct);
check($direct['participants'] === ['1101'], 'Single direct missed destination owns the call');

$queueMissed = ['direction' => 'in', 'status' => 'NO ANSWER',
    'queue' => ['outcome' => 'abandoned', 'agent' => ''], '_participants' => [], '_rung' => ['1101']];
cdr_participants_finalize($queueMissed);
check($queueMissed['participants'] === [], 'Queue missed call does not belong to a rung agent');

$ringGroup = ['direction' => 'in', 'status' => 'NO ANSWER', 'queue' => null,
    '_participants' => [], '_rung' => ['1101', '1102']];
cdr_participants_finalize($ringGroup);
check($ringGroup['participants'] === [], 'Ambiguous parallel ring group is not assigned');

$answeredQueue = ['direction' => 'in', 'status' => 'ANSWERED',
    'queue' => ['outcome' => 'answered', 'agent' => 'PJSIP/1102-x'],
    '_participants' => ['1102'], '_rung' => ['1101', '1102']];
cdr_participants_finalize($answeredQueue);
check($answeredQueue['participants'] === ['1102'], 'Queue answer confirms the answering agent');

$outgoing = ['direction' => 'out', 'status' => 'NO ANSWER', 'queue' => null,
    '_participants' => ['1101'], '_rung' => []];
cdr_participants_finalize($outgoing);
check(cdr_call_involves($outgoing, '1101') && !cdr_call_involves($outgoing, '1102'), 'Outgoing owner stays confirmed');

$scope = ['isDenied' => false, 'isAll' => false, 'extensionSet' => ['ext:1101' => true], 'masks' => []];
$call = ['participants' => ['1101', '2101'], 'comment' => 'secret', 'recording' => true, 'recordingId' => 5];
check(cdr_call_allowed($scope, $call) && !cdr_call_all_participants_allowed($scope, $call),
    'Partial participant allows row but not shared details');
$limited = ['isDenied' => false, 'isAll' => false, 'extensionSet' => [], 'masks' => ['21XX'],
    'canListen' => false, 'canDownload' => false, 'canReadComments' => false, 'canEditComments' => false, 'canExport' => false];
check(!cdr_call_allowed($limited, ['participants' => ['1101']])
    && cdr_call_allowed($limited, ['participants' => ['2101']]),
    'Mask matches only internal participants');
$projected = cdr_call_project($limited, ['participants' => ['2101'], 'comment' => 'secret',
    'recording' => true, 'recordingId' => 5, '_participants' => ['2101']]);
check($projected['comment'] === '' && $projected['recording'] === false && $projected['recordingId'] === null
    && !isset($projected['participants']) && !isset($projected['_participants']), 'Hidden fields are stripped');
try {
    cdr_call_query_validate(['userfield' => 'secret'], $limited);
    check(false, 'Hidden comment search must be rejected');
} catch (DomainException) {
}
try {
    cdr_call_query_validate(['recorded' => '1'], $limited);
    check(false, 'Hidden recording filter must be rejected');
} catch (DomainException) {
}
cdr_call_query_validate(['src' => '2101'], $limited);

// Integration through cdr_call + CEL/queue evidence: an answered CDR leg must not confirm a missed queue agent.
$leg = ['id' => 1, 'calldate' => '2026-11-03 10:00:00', 'src' => '80000001010', 'dst' => 's',
    'clid' => '', 'dcontext' => 'inbound', 'channel' => 'PJSIP/trunk-a', 'dstchannel' => 'PJSIP/1000-b',
    'duration' => 50, 'billsec' => 0, 'disposition' => 'ANSWERED', 'uniqueid' => 'caller',
    'linkedid' => 'caller', 'lastapp' => 'Queue', 'recordingfile' => '', 'userfield' => ''];
$attempt = cdr_call('caller', [$leg]);
$abandon = cdr_queue_result([
    ['event' => 'ENTERQUEUE', 'time' => '2026-11-03 10:00:10', 'queuename' => 'q', 'agent' => 'NONE', 'data1' => '', 'data2' => '', 'data3' => ''],
    ['event' => 'ABANDON', 'time' => '2026-11-03 10:00:50', 'queuename' => 'q', 'agent' => 'NONE', 'data1' => '1', 'data2' => '1', 'data3' => '40'],
]);
cdr_apply_incoming_evidence($attempt, [], $abandon);
cdr_participants_finalize($attempt);
check($attempt['status'] === 'NO ANSWER' && $attempt['participants'] === [],
    'Missed queue after PBX answer does not belong to the attempted employee');

$parallel = cdr_call('caller', [$leg, array_replace($leg, ['id' => 2, 'dstchannel' => 'PJSIP/1101-c'])]);
$bridged = [
    ['eventtype' => 'CHAN_START', 'eventtime' => '2026-11-03 10:00:00', 'uniqueid' => 'caller', 'channame' => 'PJSIP/trunk-a', 'extra' => '{}'],
    ['eventtype' => 'BRIDGE_ENTER', 'eventtime' => '2026-11-03 10:00:20', 'uniqueid' => 'caller', 'channame' => 'PJSIP/trunk-a', 'extra' => '{"bridge_id":"b"}'],
    ['eventtype' => 'BRIDGE_ENTER', 'eventtime' => '2026-11-03 10:00:20', 'uniqueid' => 'emp', 'channame' => 'PJSIP/1102-d', 'extra' => '{"bridge_id":"b"}'],
    ['eventtype' => 'BRIDGE_EXIT', 'eventtime' => '2026-11-03 10:00:30', 'uniqueid' => 'caller', 'channame' => 'PJSIP/trunk-a', 'extra' => '{"bridge_id":"b"}'],
    ['eventtype' => 'BRIDGE_EXIT', 'eventtime' => '2026-11-03 10:00:30', 'uniqueid' => 'emp', 'channame' => 'PJSIP/1102-d', 'extra' => '{"bridge_id":"b"}'],
    ['eventtype' => 'HANGUP', 'eventtime' => '2026-11-03 10:00:30', 'uniqueid' => 'caller', 'channame' => 'PJSIP/trunk-a', 'extra' => '{}'],
];
cdr_apply_incoming_evidence($parallel, $bridged, null);
cdr_participants_finalize($parallel);
check($parallel['participants'] === ['1102'], 'Only the actually bridged colleague owns a parallel incoming call');

// Shared comment/recording hidden for mixed calls, preserved for a simple internal conversation.
$mixed = ['direction' => 'in', 'participants' => ['1101', '2101'], 'comment' => 'secret', 'recording' => true, 'recordingId' => 7];
$mixedScope = ['isAll' => false, 'isDenied' => false, 'extensionSet' => ['ext:1101' => true], 'masks' => [],
    'canListen' => true, 'canDownload' => true, 'canReadComments' => true, 'canEditComments' => true, 'canExport' => true];
$hidden = cdr_call_project($mixedScope, $mixed);
check($hidden['comment'] === '' && !$hidden['recording'] && $hidden['recordingId'] === null,
    'Mixed call does not expose shared comment or recording in the journal');
$internal = ['direction' => 'internal', 'participants' => ['1101', '2101'], 'queue' => null, 'transfers' => 0,
    'comment' => 'ok', 'recording' => true, 'recordingId' => 7];
$kept = cdr_call_project($mixedScope, $internal);
check($kept['comment'] === 'ok' && $kept['recording'] === true, 'Simple internal conversation keeps shared data for a participant');
echo "Call participant checks passed\n";
