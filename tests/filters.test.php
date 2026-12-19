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
function rejects(callable $work, string $message): void
{
    try {
        $work();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

check(cdr_number_mask('_1XXX') === '^1[0-9][0-9][0-9]$', 'Asterisk X digit mask');
check(cdr_number_mask('_N[1-5]Z') === '^[2-9][1-5][1-9]$', 'Asterisk classes and Z/N masks');
check(cdr_number_mask('_+N.') === '^\+[2-9].+$', 'Asterisk plus and one-or-more mask');
check(cdr_number_mask('_100!') === '^100.*$', 'Asterisk zero-or-more mask');
rejects(fn() => cdr_number_mask('1XXX'), 'Masks must start with underscore');
rejects(fn() => cdr_number_mask('_1[abc]'), 'Reject invalid character classes');
rejects(fn() => cdr_number_mask('_1[9-1]'), 'Reject reversed digit ranges');
rejects(fn() => cdr_number_mask('_1' . str_repeat('X', 41)), 'Reject oversized masks');

[$sql, $params] = cdr_filters(['src' => '1001, 1003;1004', 'src_mod' => 'exact']);
check($sql === '((src = ? OR src = ? OR src = ?))' && $params === ['1001', '1003', '1004'], 'Multiple numbers use OR and exact matching');
[$sql, $params] = cdr_filters(['dst' => '_1XXX', 'dst_mod' => 'contains']);
check(str_contains($sql, 'dst REGEXP ?') && $params === ['^1[0-9][0-9][0-9]$'], 'Mask uses an anchored regular expression');
[$sql, $params] = cdr_filters(['src' => '1001,1002', 'src_neg' => '1', 'dst' => '_1XXX', 'mode' => 'any']);
check(str_contains($sql, 'NOT (src LIKE ? OR src LIKE ?)') && str_contains($sql, ' OR ')
    && $params === ['%1001%', '%1002%', '^1[0-9][0-9][0-9]$'], 'Negation and any-mode combine safely');
rejects(fn() => cdr_filters(['src' => '_1[abc]']), 'Reject malformed number mask in filters');
rejects(fn() => cdr_filters(['src' => ', ;']), 'Reject separator-only number filters');
rejects(fn() => cdr_filters(['dst' => implode(',', array_fill(0, 21, '1001'))]), 'Limit number alternatives');

// The status filter names the outcome the journal prints; no CDR column can stand in for it, because a
// caller who leaves the queue still has an ANSWERED leg and an incoming call can be answered from events.
[$sql, $params] = cdr_filters(['result' => 'answered']);
check($sql === '' && $params === [], 'Answered status does not narrow the SQL scan');
[$sql, $params] = cdr_filters(['result' => 'left-in-queue']);
check($sql === '' && $params === [], 'A queue leaver still has an ANSWERED leg, so nothing narrows');
[$sql, $params] = cdr_filters(['result' => 'answered', 'result_neg' => '1']);
check($sql === '' && $params === [], 'Negated status cannot narrow the scan either');
[$sql, $params] = cdr_prefilter(['result' => 'left-before-queue']);
check($sql === '' && $params === [], 'The prefilter leaves the status to the call-level decision');
rejects(fn() => cdr_filters(['result' => 'ANSWERED']), 'Reject raw disposition as an outcome key');
rejects(fn() => cdr_filters(['result' => 'CONGESTION']), 'Reject the retired congestion status');
rejects(fn() => cdr_filters(['disposition' => 'ANSWERED']), 'Reject the removed status filter');
rejects(fn() => cdr_filters(['lastapp' => 'Queue']), 'Reject the removed application filter');

// The SQL prefilter is a superset: it narrows the scan and never decides the result.
[$sql, $params] = cdr_prefilter(['dst' => '1000', 'dst_mod' => 'exact']);
check(str_contains($sql, 'dst = ?') && str_contains($sql, 'dstchannel LIKE ?') && $params === ['1000', '%1000%'],
    'Destination prefilter also looks inside the employee channel');
[$sql, $params] = cdr_prefilter(['src' => '1001', 'src_neg' => '1']);
check($sql === '(NOT (src LIKE ?))' && $params === ['%1001%'], 'Negated caller narrows to calls without the number');
[$sql, $params] = cdr_prefilter(['dst' => '1000', 'dst_neg' => '1']);
check($sql === '' && $params === [], 'Negated destination cannot narrow the scan safely');
[$sql, $params] = cdr_prefilter(['billsec_min' => '10']);
check($sql === '' && $params === [], 'Time ranges are decided per call, not per leg');
[$sql, $params] = cdr_prefilter(['src' => '1001', 'channel' => 'PJSIP', 'mode' => 'all']);
check(substr_count($sql, ' OR ') === 1, 'Prefilter joins fields with OR even in all-mode');
// In any-mode the result is a union, so a condition that cannot narrow the scan keeps the whole scan.
[$sql, $params] = cdr_prefilter(['src' => '1001', 'result' => 'answered', 'mode' => 'any']);
check($sql === '' && $params === [], 'An outcome in any-mode keeps the whole scan');
[$sql, $params] = cdr_prefilter(['src' => '1001', 'billsec_min' => '10', 'mode' => 'any']);
check($sql === '' && $params === [], 'A talk range in any-mode keeps the whole scan');
[$sql, $params] = cdr_prefilter(['channel' => 'PJSIP', 'dst' => '1000', 'dst_neg' => '1', 'mode' => 'any']);
check($sql === '' && $params === [], 'A negated destination in any-mode keeps the whole scan');
[$sql, $params] = cdr_prefilter(['src' => '1001', 'result' => 'answered']);
check(str_contains($sql, 'src LIKE ?') && $params === ['%1001%'], 'All-mode still narrows by the caller');
// «Куда звонили» can print a derived label that no CDR column contains.
[$sql, $params] = cdr_prefilter(['dst' => 'АТС', 'dst_mod' => 'exact']);
check($sql === '' && $params === [], 'A derived destination label cannot narrow the scan');
[$sql, $params] = cdr_prefilter(['dst' => 'АТС', 'src' => '1001']);
check(str_contains($sql, 'src LIKE ?') && !str_contains($sql, 'dst'), 'All-mode still narrows by the caller next to it');
[$sql, $params] = cdr_prefilter(['dst' => '1000,АТС', 'src' => '1001', 'mode' => 'any']);
check($sql === '' && $params === [], 'A derived label in any-mode keeps the whole scan');
echo "Filter checks passed\n";
