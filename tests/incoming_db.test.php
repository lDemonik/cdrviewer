<?php
declare(strict_types=1);
// Explicit opt-in. Temporary tables shadow real tables only inside this connection.
if (getenv('CDRVIEWER_TEST_TEMP_TABLES') !== '1') {
    fwrite(STDERR, "Set CDRVIEWER_TEST_TEMP_TABLES=1 and an isolated test config with CREATE TEMPORARY TABLES\n");
    exit(1);
}
require dirname(__DIR__) . '/src/cdr.php';
function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
$db = cdr_pdo();
$db->exec("CREATE TEMPORARY TABLE cdr (
    id INT PRIMARY KEY, calldate DATETIME, clid VARCHAR(80) DEFAULT '', src VARCHAR(80), dst VARCHAR(80),
    dcontext VARCHAR(80), channel VARCHAR(80), dstchannel VARCHAR(80), duration INT, billsec INT,
    disposition VARCHAR(20), uniqueid VARCHAR(80), linkedid VARCHAR(80), userfield VARCHAR(80) DEFAULT '',
    recordingfile VARCHAR(80) DEFAULT '', lastapp VARCHAR(80), accountcode VARCHAR(80) DEFAULT '')");
$db->exec("CREATE TEMPORARY TABLE cel (
    id INT AUTO_INCREMENT PRIMARY KEY, linkedid VARCHAR(80), uniqueid VARCHAR(80), eventtype VARCHAR(40),
    eventtime DATETIME(6), channame VARCHAR(80), extra TEXT, cid_num VARCHAR(80) DEFAULT '',
    exten VARCHAR(80) DEFAULT '', appname VARCHAR(80) DEFAULT '', appdata VARCHAR(80) DEFAULT '')");
$db->exec("CREATE TEMPORARY TABLE queue_log (
    id INT AUTO_INCREMENT PRIMARY KEY, time DATETIME, callid VARCHAR(80), queuename VARCHAR(80),
    agent VARCHAR(80), event VARCHAR(80), data1 VARCHAR(80), data2 VARCHAR(80), data3 VARCHAR(80))");
$insert = $db->prepare("INSERT INTO cdr
    (id,calldate,src,dst,dcontext,channel,dstchannel,duration,billsec,disposition,uniqueid,linkedid,lastapp)
    VALUES (?, '2026-11-03 10:00:00', '80000001010', 's', 'ivr-main', 'PJSIP/trunk-a', ?, ?, ?, 'ANSWERED', ?, ?, ?)");
foreach ([
    [1, '', 38, 38, 'menu', 'menu', 'BackGround'],
    [2, 'PJSIP/1000-b', 50, 50, 'abandon', 'abandon', 'Queue'],
    [3, 'PJSIP/1000-c', 60, 60, 'connected', 'connected', 'Queue'],
    [4, 'PJSIP/1004-d', 40, 40, 'direct-miss', 'direct-miss', 'Dial'],
    [5, '', 40, 40, 'queue-child', 'fallback', 'Queue'],
    [6, '', 40, 40, 'unknown', 'unknown', 'Queue'],
] as $row) $insert->execute($row);
$cel = $db->prepare("INSERT INTO cel (linkedid, uniqueid, eventtype, eventtime, channame, extra) VALUES (?,?,?,?,?,?)");
foreach (['menu' => 38, 'abandon' => 50, 'connected' => 60, 'direct-miss' => 40] as $id => $length) {
    foreach ([['CHAN_START', 0], ['ANSWER', 0], ['HANGUP', $length]] as [$type, $offset]) {
        $extra = $type === 'HANGUP' ? '{"hangupsource":"PJSIP/trunk-a"}' : '{}';
        $cel->execute([$id, $id, $type, date('Y-m-d H:i:s', strtotime('2026-11-03 10:00:00') + $offset), 'PJSIP/trunk-a', $extra]);
    }
}
foreach ([['BRIDGE_ENTER', 20], ['BRIDGE_EXIT', 50]] as [$type, $offset]) {
    foreach (['connected' => 'PJSIP/trunk-a', 'employee' => 'PJSIP/1000-c'] as $uid => $name) {
        $cel->execute(['connected', $uid, $type, date('Y-m-d H:i:s', strtotime('2026-11-03 10:00:00') + $offset), $name, '{"bridge_id":"conversation"}']);
    }
}
$queue = $db->prepare("INSERT INTO queue_log (time,callid,queuename,agent,event,data1,data2,data3) VALUES (? ,?,'demo_queue',?,?,?,?,?)");
foreach ([
    ['abandon', 'ENTERQUEUE', 10, 'NONE', '', '', ''],
    ['abandon', 'ABANDON', 50, 'NONE', '1', '1', '40'],
    ['connected', 'CONNECT', 20, '1000', '10', '', ''],
    ['connected', 'COMPLETECALLER', 50, '1000', '10', '30', ''],
    ['queue-child', 'CONNECT', 10, '1001', '5', '', ''],
    ['queue-child', 'COMPLETECALLER', 35, '1001', '5', '25', ''],
    ['unknown', 'CONNECT', 10, '1001', '5', '', ''],
] as [$id, $type, $offset, $agent, $one, $two, $three]) {
    $queue->execute([date('Y-m-d H:i:s', strtotime('2026-11-03 10:00:00') + $offset), $id, $agent, $type, $one, $two, $three]);
}
$start = new DateTimeImmutable('2026-11-03 00:00:00');
$end = new DateTimeImmutable('2026-11-04 00:00:00');
$search = fn($query) => cdr_calls($start, $end, $query)['calls'];
$all = $search([]);
check(count($all) === 6, 'All fixture calls returned');
$byId = array_column($all, null, 'id');
foreach (['menu', 'abandon', 'direct-miss'] as $id) {
    check($byId[$id]['status'] === 'NO ANSWER' && $byId[$id]['billsec'] === 0, 'IVR-only/missed are not answered');
}
check($byId['connected']['billsec'] === 30 && $byId['connected']['waitsec'] === 20, 'Bridge timing');
check($byId['fallback']['billsec'] === 25 && $byId['fallback']['waitsec'] === 10, 'Queue child uniqueid maps to call');
check(!$byId['unknown']['talkKnown'] && $byId['unknown']['billsec'] === 0, 'Missing completion does not bill IVR as talk');
$analytics = cdr_analytics($start, $end);
check($analytics['summary'] === ['total' => 6, 'answered' => 3, 'missed' => 3, 'talk' => 55,
    'average' => 28, 'unknownTalk' => 1], 'Analytics summary matches the call model');
check($analytics['queue']['answered'] === 3 && $analytics['queue']['abandoned'] === 1
    && $analytics['queue']['avgWait'] === 7 && $analytics['queue']['maxWait'] === 10
    && $analytics['queue']['within'] === 3 && $analytics['queue']['withinPercent'] === 100
    && $analytics['queue']['abandonAvgWait'] === 40, 'Queue service level and abandon wait');
check($analytics['missedCallbacks']['missed'] === 3 && $analytics['missedCallbacks']['withoutCallback'] === 3
    && $analytics['missedCallbacks']['uniqueCount'] === 1, 'No callbacks inside the period');
check(array_key_exists('today', $analytics) && isset($analytics['today']['withoutNumbers'])
    && is_array($analytics['today']['withoutNumbers']), 'Today callback numbers are present');
check($analytics['endedBy'] === ['client' => 4, 'employee' => 0, 'ivr' => 0, 'unknown' => 2, 'ivrHangup' => 1],
    'Hangup owner and IVR hangups');
check($analytics['durations'] === ['lt30' => 1, '30to119' => 1, '120to299' => 0, 'gte300' => 0],
    'Answered talk duration buckets');
check(count($analytics['heatmap']) === 168, 'Heatmap covers seven weekdays and 24 hours');
$peak = $analytics['peak'][0] ?? [];
check(($peak['max'] ?? 0) === 1 && ($peak['at'] ?? '') === '10:00', 'Peak simultaneous conversations');
check($analytics['afterHours'] === ['total' => 0, 'missed' => 0, 'weekend' => 0, 'afterHours' => 0],
    'All fixture calls are inside working hours');
check($analytics['numbers'][0]['number'] === '80000001010' && $analytics['numbers'][0]['total'] === 6
    && $analytics['numbers'][0]['answered'] === 3 && $analytics['numbers'][0]['talk'] === 55,
    'Client numbers are grouped by caller');
check($analytics['previous']['summary']['total'] === 0 && $analytics['threshold'] === 30
    && $analytics['workingHours']['days'] === [1, 2, 3, 4, 5], 'Previous period and report settings');
check(count($search(['result' => 'answered'])) === 3, 'Answered status filter');
check(count($search(['result' => 'left-before-queue'])) === 2, 'Callers who left before the queue');
check(count($search(['result' => 'left-in-queue'])) === 1, 'Callers who left inside the queue');
check(count($search(['result' => 'answered', 'result_neg' => '1'])) === 3, 'Negated status keeps the missed calls');
check(count($search(['billsec_min' => '20', 'billsec_max' => '30'])) === 2, 'Business talk ranges');
check(count($search(['billsec_min' => '35'])) === 0, 'Billed menu time excluded from ranges');
check(count($search(['duration_min' => '45'])) === 2, 'Total duration ranges');
check(count($search(['src' => '80000001010'])) === 6, 'Caller filter counts every call once');
check(count($search(['src' => '80000001010', 'result' => 'answered', 'mode' => 'any'])) === 6,
    'Any-mode still counts one row per call');
check(count($search(['src' => '80000001010', 'result' => 'answered'])) === 3, 'Caller and status combined with AND');
check(count($search(['dst' => '1000'])) === 1, 'Destination filter matches the answering extension');
$page = cdr_journal($start, $end, ['size' => '10', 'sort' => 'duration', 'order' => 'desc']);
check($page['total'] === 6 && $page['pages'] === 1 && $page['calls'][0]['id'] === 'connected', 'Server page sorted by talk time');
check(cdr_journal($start, $end, ['size' => '10', 'result' => 'answered'])['summary']['answered'] === 3, 'Server summary uses business status');
$second = cdr_journal($start, $end, ['size' => '10', 'page' => '9']);
check($second['page'] === 1 && count($second['calls']) === 6, 'Stale page numbers clamp to the last page');
$history = cdr_history('connected');
check($history['totals']['talk'] === 30 && $history['totals']['wait'] === 20, 'Card agrees with journal');
$history = cdr_history('menu');
check($history['totals']['talk'] === 0 && $history['call']['status'] === 'NO ANSWER', 'Menu card agrees with journal');
// Employee statistics use the same call model, but only the signed-in extension is counted.
$outgoingMiss = $db->prepare("INSERT INTO cdr
    (id,calldate,src,dst,dcontext,channel,dstchannel,duration,billsec,disposition,uniqueid,linkedid,lastapp)
    VALUES (?, '2026-11-03 10:05:00', '1001', '80000001011', 'outbound', 'PJSIP/1001-00000007', '', 20, 0, 'NO ANSWER', 'out-miss', 'out-miss', 'Dial')");
$outgoingMiss->execute([7]);
check(cdr_employee_analytics($start, $end, '1001') === ['total' => 3, 'answered' => 2, 'missed' => 1, 'talk' => 25, 'average' => 25, 'unknownTalk' => 1],
    'Employee statistics count own calls, misses and unknown talk');
check(cdr_employee_analytics($start, $end, '1000') === ['total' => 1, 'answered' => 1, 'missed' => 0, 'talk' => 30, 'average' => 30, 'unknownTalk' => 0],
    'Employee statistics ignore other extensions');
check(cdr_employee_analytics($start, $end, '1002') === ['total' => 0, 'answered' => 0, 'missed' => 0, 'talk' => 0, 'average' => 0, 'unknownTalk' => 0],
    'Employee statistics return an empty summary for no calls');
// Optional sources must degrade independently.
$db->exec('DROP TEMPORARY TABLE cel');
// Never fall through to a production table: shadow with an incompatible temporary schema.
$db->exec('CREATE TEMPORARY TABLE cel (unavailable INT)');
$fallback = array_column($search([]), null, 'id')['fallback'];
check($fallback['billsec'] === 25, 'CEL failure must not hide queue completion');
// One call made of two legs: the printed caller and the printed destination are call-level values,
// so the filter must find the row that shows them and «Не» must remove the whole call.
$db->exec("INSERT INTO cdr (id,calldate,src,dst,dcontext,channel,dstchannel,duration,billsec,disposition,uniqueid,linkedid,lastapp)
    VALUES (8,'2026-11-03 10:06:00','','s','inbound-trunk','Local/s@inbound-00000000;1','',40,0,'NO ANSWER','leg-1','two-legs','Wait')");
$db->exec("INSERT INTO cdr (id,calldate,src,dst,dcontext,channel,dstchannel,duration,billsec,disposition,uniqueid,linkedid,lastapp)
    VALUES (9,'2026-11-03 10:06:00','70000001012','s','inbound-trunk','Local/s@inbound-00000000;2','PJSIP/1002-x',40,20,'ANSWERED','leg-2','two-legs','Queue')");
$total = count($search([]));
check($total === 8, 'Two legs add exactly one journal row');
$two = $search(['src' => '70000001012']);
check(count($two) === 1 && $two[0]['src'] === '70000001012' && $two[0]['dst'] === '1002',
    'The journal prints the caller number and the answering extension of the same call');
check(count($search(['src' => '70000001012', 'src_neg' => '1'])) === $total - 1,
    'Negation removes the whole call, so kept plus excluded equals the period');
check(count($search(['dst' => '1002'])) === 1, 'Destination search finds the printed extension');
check(count($search(['src' => '70000001012', 'dst' => '1002', 'mode' => 'all'])) === 1,
    'Two conditions match one call when each field is printed on it');
$page = cdr_journal($start, $end, ['size' => '10', 'src' => '70000001012']);
check($page['total'] === 1 && $page['summary']['total'] === 1 && count($page['calls']) === 1,
    'List, summary and page counts agree for one filter');
echo "Incoming SQL/card checks passed (connection-local temporary tables)\n";
