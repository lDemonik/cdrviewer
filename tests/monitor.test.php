<?php
declare(strict_types=1);

putenv('CDRVIEWER_CONFIG=' . __DIR__ . '/fixtures/config.php');
require dirname(__DIR__) . '/src/monitor.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
function rejects(callable $work, string $message): void
{
    try {
        $work();
    } catch (DomainException | InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

// Only a live employee channel is ever named to Asterisk.
check(cdr_monitor_channel_name('PJSIP/1000-0000001a'), 'PJSIP channel with unique suffix');
check(!cdr_monitor_channel_name('PJSIP/1000'), 'An endpoint is not a channel');
check(!cdr_monitor_channel_name('Local/s@inbound-00000000;1'), 'Local channels are not spy targets');
check(!cdr_monitor_channel_name('PJSIP/1000-0000001a,i'), 'AMI separators never enter a channel name');
check(!cdr_monitor_channel_name('PJSIP/1000-'), 'A channel needs a unique suffix');

// Listen is silent, whisper reaches the employee only.
check(cdr_monitor_options('listen') === 'quEb', 'Listen options');
check(cdr_monitor_options('whisper') === 'quEbw', 'Whisper adds w and nothing else');
check(cdr_monitor_spy_data('PJSIP/1000-0000001a', 'listen') === 'PJSIP/1000-0000001a,quEb', 'Listen data string');
check(cdr_monitor_spy_data('PJSIP/1000-0000001a', 'whisper') === 'PJSIP/1000-0000001a,quEbw', 'Whisper data string');
rejects(fn() => cdr_monitor_spy_data('SIP/1000-1', 'listen'), 'Reject a foreign channel technology');
rejects(fn() => cdr_monitor_spy_data('PJSIP/1000-1', 'barge'), 'Reject an unknown mode');

// Only a bridged conversation can be spied on: Asterisk 22 reports the bridge as BridgeId.
$events = [
    ['channel' => 'PJSIP/1002-0000004d', 'bridgeid' => 'b0a1c2d3e4f5'],
    ['channel' => 'PJSIP/1000-0000001a', 'bridgeid' => 'b0a1c2d3e4f5'],
    ['channel' => 'PJSIP/1001-0000003c', 'bridgeid' => ''],
    ['channel' => 'PJSIP/1000-0000005e', 'bridgeid' => 'b0a1c2d3e4f6'],
];
check(cdr_monitor_channel($events, '1000') === 'PJSIP/1000-0000001a', 'First bridged channel wins');
check(cdr_monitor_channel($events, '1001') === '', 'A ringing channel has nothing to listen to');
check(cdr_monitor_channel($events, '1002') === 'PJSIP/1002-0000004d', 'A channel bridged over Local is usable');
check(cdr_monitor_channel($events, '9999') === '', 'Unknown extension');
check(cdr_monitor_channel($events, '100') === '', 'Malformed extension');
check(cdr_monitor_channel([['channel' => 'Local/s@inbound-00000000;2', 'bridgeid' => 'b01']], '1000') === '',
    'A Local channel is never spied on');

// The target must be in a conversation: a queue member, or any known internal subscriber.
$queues = [['members' => [
    ['extension' => '1000', 'status' => 'talking'],
    ['extension' => '1001', 'status' => 'ready'],
    ['extension' => '1002', 'status' => 'paused'],
]]];
check(cdr_monitor_talking($queues, '1000'), 'Talking member');
check(!cdr_monitor_talking($queues, '1001'), 'Idle member is not a target');
check(!cdr_monitor_talking($queues, '1003'), 'A number outside the queues is not a target');

// A subscriber outside the queues is reachable while Asterisk reports a live channel.
$subscribers = [
    ['extension' => '1000', 'online' => true, 'channelStatus' => 'talking'],
    ['extension' => '1001', 'online' => true, 'channelStatus' => null],
    ['extension' => '1002', 'online' => true, 'channelStatus' => 'ringing'],
    ['extension' => '1003', 'online' => false, 'channelStatus' => null],
];
check(cdr_monitor_subscriber($subscribers, '1000'), 'Subscriber in a call');
check(!cdr_monitor_subscriber($subscribers, '1001'), 'Idle subscriber is not a target');
check(!cdr_monitor_subscriber($subscribers, '1002'), 'A ringing subscriber is not a target');
check(!cdr_monitor_subscriber($subscribers, '1003'), 'An offline subscriber is not a target');
check(!cdr_monitor_subscriber($subscribers, '1999'), 'An unknown number is not a target');
check(cdr_monitor_allowed($queues, [], '1000'), 'Queue member alone is enough');
check(cdr_monitor_allowed([], $subscribers, '1000'), 'Subscriber alone is enough');
check(!cdr_monitor_allowed($queues, $subscribers, '1003'), 'Neither list makes an offline number a target');

// Permissions: administrators and shift leads only.
check(cdr_user_can_monitor(['admin' => true, 'role' => 'operator']), 'Administrator may monitor');
check(cdr_user_can_monitor(['admin' => false, 'role' => 'supervisor']), 'Shift lead may monitor');
check(cdr_user_can_monitor(['admin' => false, 'role' => 'admin']), 'Administrator role may monitor');
check(!cdr_user_can_monitor(['admin' => false, 'role' => 'operator']), 'Operator may not monitor');
check(!cdr_user_can_monitor(['admin' => false]), 'A record without a role is an operator');
check(!cdr_user_can_monitor(['admin' => false, 'role' => 'root']), 'An unknown role grants nothing');
check(!cdr_user_can_monitor(null), 'Anonymous visitors never monitor');
check(cdr_user_role(['role' => 'supervisor']) === 'supervisor', 'Known role is kept');
check(cdr_user_role(['role' => 'root']) === 'operator', 'Unknown stored role falls back to operator');

// The start routine refuses before it ever reaches Asterisk.
rejects(fn() => cdr_monitor_start(['admin' => false, 'role' => 'operator', 'extension' => '1001'], '1000', 'listen'),
    'An operator cannot start monitoring');
rejects(fn() => cdr_monitor_start(['admin' => false, 'role' => 'supervisor', 'extension' => '1001'], '1000', 'barge'),
    'An unknown mode is refused');
rejects(fn() => cdr_monitor_start(['admin' => false, 'role' => 'supervisor', 'extension' => ''], '1000', 'listen'),
    'The supervisor needs an extension');
rejects(fn() => cdr_monitor_start(['admin' => false, 'role' => 'supervisor', 'extension' => '1000'], '1000', 'listen'),
    'Spying on your own number is refused');
rejects(fn() => cdr_monitor_start(['admin' => false, 'role' => 'supervisor', 'extension' => '1000'], '1', 'listen'),
    'A too short target is refused');
rejects(fn() => cdr_monitor_start(['admin' => false, 'role' => 'supervisor', 'extension' => '1000'], '1000-1a,i', 'listen'),
    'A channel-looking target is refused');
echo "Monitor checks passed\n";
