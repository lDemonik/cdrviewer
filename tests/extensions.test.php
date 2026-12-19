<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/extensions.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

check(cdr_callerid_name('"Оператор 1" <1001>') === 'Оператор 1', 'Quoted callerid name');
check(cdr_callerid_name('1000 Test <1000>') === '1000 Test', 'Unquoted callerid name');
check(cdr_callerid_name('1000 Test <1000>', '1000') === 'Test', 'Callerid drops a leading extension');
check(cdr_callerid_name('"Test"') === 'Test', 'Callerid without a number');
check(cdr_callerid_name('') === '', 'Empty callerid');

$merged = cdr_extensions_merge([
    '1001' => ['extension' => '1001', 'name' => '1001', 'device' => 'PJSIP/1001'],
], [
    '1001' => ['extension' => '1001', 'name' => 'Иван · демо', 'device' => 'PJSIP/1001'],
    '1009' => ['extension' => '1009', 'name' => '', 'device' => 'SIP/1009'],
]);
check($merged['1001']['name'] === 'Иван · демо', 'Queue membername fills an endpoint name');
check($merged['1009']['name'] === '1009' && $merged['1009']['device'] === 'SIP/1009',
    'Queue-only member is added with its device');
check(array_column($merged, 'extension') === ['1001', '1009'], 'Merged extensions stay sorted');

$extensions = [
    '1001' => ['extension' => '1001', 'name' => '1001', 'device' => 'PJSIP/1001'],
    '1002' => ['extension' => '1002', 'name' => '1002', 'device' => 'SIP/1002'],
    '1003' => ['extension' => '1003', 'name' => '1003', 'device' => 'PJSIP/1003'],
];
$devices = [
    ['event' => 'DeviceStateChange', 'device' => 'PJSIP/1001', 'state' => 'NOT_INUSE'],
    ['event' => 'DeviceStateChange', 'device' => 'SIP/1002', 'state' => 'UNAVAILABLE'],
    ['event' => 'DeviceStateChange', 'device' => 'PJSIP/demo-trunk', 'state' => 'NOT_INUSE'],
];
$channels = [
    ['event' => 'CoreShowChannel', 'channel' => 'PJSIP/1001-00000026', 'channelstate' => '5', 'calleridnum' => 'private'],
    ['event' => 'CoreShowChannel', 'channel' => 'PJSIP/10011-00000027', 'channelstate' => '6'],
];
$states = cdr_extension_states($extensions, $devices, $channels, ['1001' => 'Оператор 1']);
check(array_column($states, 'extension') === ['1001', '1002', '1003'], 'Only discovered endpoints');
check($states[0]['name'] === 'Оператор 1' && $states[1]['name'] === '1002', 'Callerid name with fallback');
check($states[0]['online'] === true && $states[1]['online'] === false && $states[2]['online'] === null, 'Online from device state');
check($states[0]['channelStatus'] === 'ringing' && $states[1]['channelStatus'] === null, 'Ringing channel, prefix-safe');
check(!str_contains(json_encode($states), 'private') && !str_contains(json_encode($states), 'demo-trunk'), 'No callers or trunks');
$channels[] = ['event' => 'CoreShowChannel', 'channel' => 'PJSIP/1001-00000028', 'channelstate' => '6'];
check(cdr_extension_states($extensions, $devices, $channels)[0]['channelStatus'] === 'talking', 'Answered wins');

$queues = cdr_queue_names([['name' => 'demo_queue', 'members' => [
    ['extension' => '1001', 'name' => '1001'],
    ['extension' => '1001', 'name' => 'Иван · демо'],
    ['extension' => '1009', 'name' => '1009'],
]]], $states);
check($queues[0]['members'][0]['name'] === 'Оператор 1', 'Endpoint callerid fills a numeric member name');
check($queues[0]['members'][1]['name'] === 'Иван · демо', 'Queue membername wins over callerid');
check($queues[0]['members'][2]['name'] === '1009', 'Unknown member keeps its number');
$busy = [['name' => 'demo_queue', 'members' => [
    ['extension' => '1001', 'name' => 'Оператор 1', 'status' => 'talking', 'inCall' => true, 'paused' => true],
]]];
foreach (['ringing', 'talking'] as $state) {
    $member = cdr_queue_names($busy, [['extension' => '1001', 'name' => 'Оператор 1', 'online' => true, 'channelStatus' => $state]])[0]['members'][0];
    check($member['status'] === $state && $member['inCall'] === ($state === 'talking') && $member['paused'],
        'Actual channel state overrides device BUSY without changing pause');
}
check(cdr_queue_names($busy, [['extension' => '1001', 'name' => 'x', 'online' => true, 'channelStatus' => null]])[0]['members'][0]['status'] === 'talking',
    'No channel state keeps the AMI status');
$ownQueues = cdr_queues_for_extension([
    ['name' => 'sales', 'members' => [['extension' => '1001'], ['extension' => '1002']]],
    ['name' => 'support', 'members' => [['extension' => '1003']]],
], '1001');
check(array_column($ownQueues, 'name') === ['sales'], 'Cabinet keeps only queues with the signed-in extension');
check(cdr_queues_for_extension($ownQueues, '') === [], 'Empty extension cannot see queues');
echo "Extension checks passed\n";
