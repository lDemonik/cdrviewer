<?php
declare(strict_types=1);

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
echo "Call participant checks passed\n";
