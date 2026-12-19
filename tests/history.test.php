<?php
declare(strict_types=1);

putenv('CDRVIEWER_CONFIG=' . __DIR__ . '/fixtures/config.php');
require dirname(__DIR__) . '/src/cdr.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$leg = [
    'id' => 1, 'calldate' => '2026-11-03 10:00:00', 'src' => '80000001010', 'dst' => '80000001011',
    'clid' => '', 'dcontext' => 'inbound', 'channel' => 'PJSIP/trunk-00000001',
    'dstchannel' => 'PJSIP/1000-00000002', 'duration' => 20, 'billsec' => 0,
    'disposition' => 'NO ANSWER', 'uniqueid' => 'test.1', 'linkedid' => 'test.1',
    'userfield' => '', 'recordingfile' => '', 'lastapp' => 'Queue',
];
$second = array_replace($leg, ['id' => 2, 'dstchannel' => 'PJSIP/1001-00000003']);
$missed = cdr_call('test.1', [$leg, $second]);
check($missed['extension'] === '' && $missed['answeredBy'] === '', 'Unanswered employee must not own the call');
check($missed['dst'] === $leg['dst'] && $missed['dstName'] === 'Не дозвонился', 'Missed call must keep dialed number');
check($missed['rung'] === 2 && $missed['billsec'] === 0 && $missed['waitsec'] === 20, 'Missed ring group totals');

$answered = array_replace($leg, ['disposition' => 'ANSWERED', 'duration' => 11, 'billsec' => 9]);
$call = cdr_call('test.1', [$answered, $second]);
check($call['answeredBy'] === '1000' && $call['dst'] === '1000', 'Answer must override canceled parallel leg');
check($call['extension'] === '1000' && $call['waitsec'] === 2 && $call['billsec'] === 9, 'Answered call totals');
check($call['rung'] === 2 && $call['legs'] === 2 && !$call['recording'], 'Answered group metadata');
$noEmployee = cdr_call('test.1', [array_replace($answered, ['dstchannel' => ''])]);
check($noEmployee['answeredBy'] === '' && $noEmployee['status'] === 'NO ANSWER' && $noEmployee['billsec'] === 0
    && $noEmployee['disposition'] === 'ANSWERED', 'PBX answer is not an employee answer; raw disposition preserved');

$internal = cdr_call('test.2', [array_replace($answered, [
    'src' => '1000', 'dst' => '1001', 'dcontext' => 'internal', 'channel' => 'PJSIP/1000-00000001',
    'dstchannel' => 'PJSIP/1001-00000002',
])]);
check($internal['direction'] === 'internal' && $internal['answeredBy'] === '1001', 'Internal answering party');
$outgoing = cdr_call('test.3', [array_replace($answered, [
    'src' => '1000', 'dcontext' => 'outbound', 'channel' => 'PJSIP/1000-00000001',
    'dstchannel' => 'PJSIP/trunk-00000002',
])]);
check($outgoing['direction'] === 'out' && $outgoing['extension'] === '1000' && $outgoing['answeredBy'] === '', 'Outgoing owner');

$primary = ['name' => 'PJSIP/trunk-00000001', 'ext' => '', 'num' => '80000001010'];
check(cdr_client_label(['direction' => 'in', 'src' => '80000001010'], array_replace($primary, ['num' => '70000001010'])) === '80000001010', 'History must use normalized CDR caller instead of early CEL caller');
check(cdr_client_label(['direction' => 'in', 'src' => '+442079460123'], $primary) === '+442079460123', 'Do not rewrite foreign caller numbers');
check(cdr_client_label(['direction' => 'in', 'src' => ''], $primary) === $primary['num'], 'Missing CDR caller falls back to CEL');
check(cdr_client_label(['direction' => 'in', 'src' => ''], array_replace($primary, ['num' => ''])) === 'Клиент', 'Missing caller label');
check(cdr_client_label(['direction' => 'internal', 'src' => '1000'], array_replace($primary, ['ext' => '1000'])) === '1000', 'Internal party remains an extension');
check(cdr_hangup_text(['source' => $primary['name'], 'dialstatus' => ''], $primary, true) === 'Клиент положил трубку', 'Client hangup');
check(cdr_hangup_text(['source' => 'PJSIP/1001-00000002', 'dialstatus' => ''], $primary, true) === 'Трубку положил 1001', 'Employee hangup');
check(cdr_hangup_text(['source' => '', 'dialstatus' => 'BUSY'], $primary, true) === 'Абонент занят', 'Busy hangup');
check(cdr_ts('invalid') === 0.0, 'Invalid timestamp');
check(abs(cdr_ts('2026-11-03 10:00:01.500000') - cdr_ts('2026-11-03 10:00:00') - 1.5) < 0.001, 'Microsecond timestamps');
echo "History unit checks passed\n";
