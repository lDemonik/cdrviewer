<?php
declare(strict_types=1);

putenv('CDRVIEWER_CONFIG=' . __DIR__ . '/fixtures/config.php');
require dirname(__DIR__) . '/src/cdr.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function rejects(callable $work, string $message): void
{
    try { $work(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($message);
}
function call(array $fields): array
{
    return $fields + ['id' => 'x', 'calldate' => '2026-11-03 10:00:00', 'direction' => 'in', 'src' => '80000001013',
        'dst' => '1000', 'operator' => 'Доб. 1000', 'extension' => '1000', 'status' => 'ANSWERED', 'answeredBy' => '1000',
        'billsec' => 30, 'duration' => 40, 'waitsec' => 10, 'talkKnown' => true, 'pbxAnswered' => true, 'comment' => '',
        'queue' => null, 'lastapp' => 'Queue', 'channel' => '', 'dstchannel' => ''];
}
function summary(array $calls): array
{
    $summary = cdr_summary_new();
    foreach ($calls as $item) cdr_summary_add($summary, $item);
    return cdr_summary_finish($summary);
}
function order(array $calls, string $sort, bool $ascending): array
{
    $index = array_map(fn($item) => [cdr_sort_value($item, $sort), $item['id'], CDR_KEY_LINKED], $calls);
    cdr_sort_index($index, $sort, $ascending);
    return array_column($index, 1);
}

check(summary([call(['billsec' => 60]), call(['billsec' => 120]), call(['status' => 'BUSY', 'billsec' => 0])])
    === ['total' => 3, 'answered' => 2, 'missed' => 1, 'talk' => 180, 'average' => 90, 'unknownTalk' => 0],
    'Summary counts every unanswered status and averages answered calls');
check(summary([]) === ['total' => 0, 'answered' => 0, 'missed' => 0, 'talk' => 0, 'average' => 0, 'unknownTalk' => 0], 'Empty summary');
$menu = call(['id' => 'menu', 'status' => 'NO ANSWER', 'answeredBy' => '', 'billsec' => 0, 'duration' => 90, 'operator' => '—']);
$unknown = call(['id' => 'unknown', 'billsec' => 0, 'talkKnown' => false, 'duration' => 60]);
check(summary([$menu, call(['id' => 'talk']), $unknown])['average'] === 30
    && summary([$menu, call(['id' => 'talk']), $unknown])['unknownTalk'] === 1, 'IVR and unknown talk do not inflate the average');

$rows = [
    call(['id' => 'a', 'calldate' => '2026-11-03 09:00:00', 'billsec' => 5, 'duration' => 50, 'waitsec' => 30, 'src' => '1002',
        'lastapp' => 'Queue', 'channel' => 'SIP/20', 'dstchannel' => 'SIP/40', 'comment' => 'Б']),
    call(['id' => 'b', 'calldate' => '2026-11-03 11:00:00', 'billsec' => 60, 'duration' => 10, 'waitsec' => 5, 'src' => '1010',
        'lastapp' => 'Dial', 'channel' => 'SIP/10', 'dstchannel' => 'SIP/30', 'comment' => 'А']),
];
check(order($rows, 'date', false) === ['b', 'a'] && order($rows, 'date', true) === ['a', 'b'], 'Date sort');
check(order($rows, 'duration', false) === ['b', 'a'] && order($rows, 'total', false) === ['a', 'b'], 'Talk and total sorts differ');
check(order($rows, 'src', true) === ['a', 'b'], 'Numbers sort naturally');
foreach (['wait', 'channel', 'dstchannel', 'comment'] as $key) {
    check(order($rows, $key, true) === ['b', 'a'] && order($rows, $key, false) === ['a', 'b'], "Sort by $key");
}
// The status column prints the outcome wording, so its sort uses that wording, not the raw CDR status.
check(order([call(['id' => 'miss', 'status' => 'NO ANSWER']), call(['id' => 'ok'])], 'status', true) === ['miss', 'ok'],
    'Status sort follows the printed outcome');
$ties = [call(['id' => 'b']), call(['id' => 'a']), call(['id' => 'c'])];
check(order($ties, 'date', false) === ['a', 'b', 'c'] && order($ties, 'date', true) === ['a', 'b', 'c'], 'Stable id tie-break');
check(cdr_sort_options(['sort' => 'clid', 'order' => 'x']) === ['date', false], 'Unknown sort falls back to newest first');
check(cdr_page_options(['size' => '50', 'page' => '3']) === [50, 3] && cdr_page_options([]) === [100, 1], 'Page options');
rejects(fn() => cdr_page_options(['size' => '20000']), 'Reject arbitrary page sizes');
rejects(fn() => cdr_page_options(['page' => '0']), 'Reject page zero');
rejects(fn() => cdr_page_options(['page' => '1e3']), 'Reject non-integer pages');

check(cdr_result_label(call([])) === 'Ответил 1000', 'Employee answered');
check(cdr_result_label(call(['answeredBy' => ''])) === 'Ответ без сотрудника', 'Answer without employee');
check(cdr_result_label(call(['answeredBy' => '', 'direction' => 'out'])) === 'Отвечен', 'Outgoing answered');
check(cdr_result_label($menu) === 'Не дождался ответа', 'IVR answer is not an operator answer');
check(cdr_result_label(call(['status' => 'NO ANSWER', 'queue' => ['outcome' => 'abandoned']])) === 'Без ответа оператора', 'Left in queue');
check(cdr_result_label(call(['status' => 'NO ANSWER', 'queue' => ['outcome' => 'timeout']])) === 'Никто не ответил', 'Timeout');
check(cdr_result_label(call(['status' => 'BUSY', 'direction' => 'out'])) === 'Занято', 'Busy');
check(cdr_result_label(call(['status' => 'FAILED'])) === 'Ошибка', 'Congestion and unknown failures are one status');
check(cdr_result_label(call(['status' => 'NO ANSWER', 'direction' => 'out'])) === 'Нет ответа', 'Outgoing no answer');

// Every filter is decided on the whole call and compares the value the journal prints.
$leg = call([]);
check(cdr_matches_call($leg, ['src' => '80000001013']), 'Caller filter matches the printed number');
check(!cdr_matches_call($leg, ['src' => '80000001013', 'src_neg' => '1']), 'Negation removes the whole call');
check(cdr_matches_call($leg, ['src' => '8000', 'src_mod' => 'begins']), 'Begins mode uses the printed prefix');
check(!cdr_matches_call($leg, ['src' => '010', 'src_mod' => 'ends']), 'Ends mode does not match mid-string');
check(cdr_matches_call($leg, ['src' => '_8000XXXXXXX']), 'Mask matches the printed number');
check(cdr_matches_call($leg, ['dst' => '1000', 'src' => '8000', 'mode' => 'all']), 'All mode needs every condition');
check(!cdr_matches_call($leg, ['dst' => '1000', 'src' => '1111', 'mode' => 'all']), 'All mode with a failing condition');
check(cdr_matches_call($leg, ['dst' => '1000', 'channel' => 'нет', 'mode' => 'any']), 'Any mode needs one condition');
check(cdr_matches_call($leg, ['result' => 'answered']), 'Status filter matches the printed label');
check(cdr_matches_call(call(['billsec' => 30, 'recording' => false]), ['result' => 'answered'], true) === false,
    'Recorded-only excludes calls without a recording');
check(cdr_matches_call(call(['billsec' => 30, 'recording' => true]), ['result' => 'answered'], true), 'Recorded-only keeps calls with a recording');

check(str_contains(cdr_csv_row($menu), '"Не дождался ответа";"0"'), 'CSV keeps zero talk for IVR');
check(str_contains(cdr_csv_row($unknown), '"Ответил 1000";""'), 'CSV leaves unknown talk empty');
foreach (['=1+1', ' +SUM(A1)', '@formula', "\t=1+1", '-1+2', "\u{00A0}=1", "\u{FEFF}=1"] as $comment) {
    check(str_contains(cdr_csv_row(call(['comment' => $comment])), "\"'$comment\""), 'Formula neutralized: ' . json_encode($comment));
}
check(str_contains(cdr_csv_row(call(['comment' => "Один; \"два\"\nтри"])), "\"Один; \"\"два\"\"\nтри\""), 'CSV quoting');
check(str_starts_with(cdr_csv_row(call([])), '"x";"2026-11-03";"10:00";"Входящий";'), 'CSV columns');
echo "Journal checks passed\n";
