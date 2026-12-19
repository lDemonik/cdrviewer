<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/ami.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function frame(string $text): array
{
    $socket = fopen('php://temp', 'w+');
    fwrite($socket, $text);
    rewind($socket);
    try { return cdr_ami_frame($socket, microtime(true) + 1); }
    finally { fclose($socket); }
}
check(frame("Asterisk Call Manager/11.0.0\r\nResponse: Success\r\nActionID: test\r\n\r\n") === ['response' => 'Success', 'actionid' => 'test'], 'Banner and case normalization');
check(frame("Event: QueueMember\r\nName: Test: operator\r\n\r\n")['name'] === 'Test: operator', 'Colon in value');
foreach (["Response: Success\r\n", 'Name: ' . str_repeat('x', 5000) . "\r\n\r\n"] as $invalid) {
    try { frame($invalid); throw new LogicException('Accepted invalid frame'); }
    catch (RuntimeException $error) { check(!$error instanceof LogicException, 'Malformed frame must fail'); }
}
$socket = fopen('php://temp', 'w+');
try {
    try { cdr_ami_write($socket, ['Action' => "QueueStatus\r\nAction: Command"]); throw new LogicException('Accepted injected header'); }
    catch (InvalidArgumentException $error) {}
    cdr_ami_write($socket, ['Action' => 'QueueStatus', 'Queue' => 'demo_queue']);
    rewind($socket);
    check(stream_get_contents($socket) === "Action: QueueStatus\r\nQueue: demo_queue\r\n\r\n", 'AMI serialization');
} finally { fclose($socket); }
$base = ['stateinterface' => 'PJSIP/1000', 'name' => '1000', 'status' => '1', 'paused' => '0', 'incall' => '0', 'callstaken' => '3'];
foreach ([1 => 'ready', 2 => 'talking', 3 => 'talking', 4 => 'offline', 5 => 'offline', 6 => 'ringing', 7 => 'ringing', 8 => 'talking', 0 => 'unknown'] as $device => $status) {
    check(cdr_queue_member(array_replace($base, ['status' => (string) $device]))['status'] === $status, "Device status $device");
}
check(cdr_queue_member(array_replace($base, ['paused' => '1']))['status'] === 'paused', 'Paused member');
$activePaused = cdr_queue_member(array_replace($base, ['paused' => '1', 'incall' => '1']));
check($activePaused['status'] === 'talking' && $activePaused['paused'], 'Pause must not hide an active conversation');
foreach (['6', '7'] as $device) {
    foreach (['0', '1'] as $incall) {
        $ringing = cdr_queue_member(array_replace($base, ['status' => $device, 'incall' => $incall]));
        check($ringing['status'] === 'ringing' && !$ringing['inCall'], 'Device ringing must override queue InCall');
    }
    $pausedRinging = cdr_queue_member(array_replace($base, ['status' => $device, 'incall' => '1', 'paused' => '1']));
    check($pausedRinging['status'] === 'ringing' && $pausedRinging['paused'], 'Pause flag remains separate from a ringing phone');
}
$pickedUp = cdr_queue_member(array_replace($base, ['status' => '2', 'incall' => '1']));
check($pickedUp['status'] === 'talking' && $pickedUp['inCall'], 'Answered device is talking');
check(cdr_queue_member($base)['callsTaken'] === 3 && cdr_queue_member($base)['extension'] === '1000', 'Member counter and extension');
check(cdr_queue_member($base)['device'] === 'PJSIP/1000', 'Member keeps its state interface');
check(cdr_queue_member([])['status'] === 'unknown', 'Missing status');
check(cdr_queue_member(['stateinterface' => 'PJSIP/desk', 'location' => 'Local/1001@agents/n'],
    [['extension' => '1001', 'device' => 'PJSIP/desk']])['extension'] === '1001', 'Custom device maps to configured extension');
check(cdr_queue_member(['location' => 'Local/1001@agents/n'])['interface'] === 'Local/1001@agents/n',
    'Pause uses actual member interface');
$queue = ['name' => 'demo_queue', 'members' => []];
cdr_queue_event($queue, ['queue' => 'other', 'event' => 'QueueMember'] + $base);
check($queue['members'] === [], 'Ignore other queues');
cdr_queue_event($queue, ['queue' => 'demo_queue', 'event' => 'QueueEntry', 'calleridnum' => 'private']);
check($queue['members'] === [] && !isset($queue['calleridnum']), 'Never expose waiting callers');
cdr_queue_event($queue, ['queue' => 'demo_queue', 'event' => 'QueueParams', 'calls' => '2', 'completed' => '3', 'abandoned' => '1', 'strategy' => 'ringall']);
check($queue['waiting'] === 2 && $queue['completed'] === 3 && $queue['abandoned'] === 1, 'Queue counters');
cdr_queue_event($queue, ['queue' => 'demo_queue', 'event' => 'QueueMember', 'secret' => 'private', 'calleridnum' => 'private'] + $base);
check(count($queue['members']) === 1 && !str_contains(json_encode($queue), 'private'), 'Whitelist public member fields');
$publicMember = cdr_queues_public([['members' => [['interface' => 'PJSIP/1000', 'device' => 'PJSIP/1000']]]])[0]['members'][0];
check(!isset($publicMember['interface']) && !isset($publicMember['device']),
    'Member interface and device stay on the server');
echo "AMI unit checks passed\n";
