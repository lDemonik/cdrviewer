<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';
require __DIR__ . '/fixtures/cabinet.php';

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/auth.php";
    $all = cdr_journal_access_all();
    $users = [
        'admin' => ['name' => 'Администратор', 'extension' => '', 'role' => 'admin', 'token' => 'fixture-secret',
            'hash' => 'fixture-secret', 'accountId' => 'aaaaaaaaaaaaaaaa', 'journalRevision' => 0,
            'journalAccess' => $all],
        'op1' => ['name' => 'Оператор', 'extension' => '1101', 'role' => 'operator', 'token' => 'fixture-secret',
            'hash' => 'fixture-secret', 'accountId' => 'bbbbbbbbbbbbbbbb', 'journalRevision' => 2,
            'journalAccess' => ['mode' => 'masks', 'departmentIds' => [], 'includeChildren' => true,
                'masks' => ['11XX'], 'canListen' => true, 'canDownload' => false, 'canReadComments' => true,
                'canEditComments' => false, 'canExport' => false]],
        'none' => ['name' => 'Без доступа', 'extension' => '', 'role' => 'operator', 'token' => 'fixture-secret',
            'hash' => 'fixture-secret', 'accountId' => 'cccccccccccccccc', 'journalRevision' => 1,
            'journalAccess' => cdr_journal_access_none()],
    ];
    cdr_json_write('departments', ['departments' => ['d12345678' => ['name' => 'Продажи', 'parent' => '']],
        'assignments' => ['1101' => 'd12345678']]);
    cdr_json_write('operators', ['journalPolicy' => ['version' => 1, 'mode' => 'personal', 'revision' => 5],
        'users' => $users]);

    $account = cabinet_request(200, 'op1', null);
    check(!array_diff(array_keys($account), ['setupRequired', 'user', 'csrf', 'access']), 'Account keys stay compatible');
    check($account['user']['journal']['policyMode'] === 'personal' && $account['user']['journal']['mode'] === 'masks'
        && $account['user']['journal']['canView'] && $account['user']['journal']['canListen']
        && !$account['user']['journal']['canExport'], 'Personal journal profile is returned to the user');
    check($account['access'] === ['calls' => true, 'monitoring' => true, 'analytics' => true, 'directory' => false],
        'Personal mode protects journal, monitoring and analytics');
    check(!str_contains(json_encode($account), 'fixture-secret'), 'No credentials leaked');

    $noneAccount = cabinet_request(200, 'none', null);
    check($noneAccount['user']['journal']['mode'] === 'none' && !$noneAccount['user']['journal']['canView']
        && $noneAccount['access']['calls'] === true, 'None hides journal while section stays login-only');

    $adminData = cabinet_request(200, 'admin', null); // GET without query returns account only
    check(!isset($adminData['users']), 'Plain account GET does not include user list');

    // Admin data=1 uses the isolated queue fixture path only with a scenario; check the admin API via POST actions.
    $forbidden = cabinet_request(403, 'op1', ['action' => 'saveJournalMode', 'mode' => 'standard', 'expectedRevision' => 5]);
    check($forbidden['error'] !== '', 'Only administrators switch the mode');

    $conflict = cabinet_request(409, 'admin', ['action' => 'saveJournalMode', 'mode' => 'standard', 'expectedRevision' => 0]);
    check(str_contains($conflict['error'], 'изменены'), 'Stale mode revision is a conflict');

    $saved = cabinet_request(200, 'admin', ['action' => 'saveUser', 'create' => false, 'login' => 'op1',
        'name' => 'Оператор', 'extension' => '1101', 'role' => 'operator', 'password' => '',
        'expectedJournalRevision' => 2, 'journalAccess' => ['mode' => 'departments',
            'departmentIds' => ['d12345678'], 'includeChildren' => true, 'masks' => [],
            'canListen' => false, 'canDownload' => false, 'canReadComments' => true,
            'canEditComments' => true, 'canExport' => true]]);
    check($saved['user']['login'] === 'op1', 'Access can be saved without a new AMI lookup for the same extension');
    $updated = cabinet_request(200, 'op1', null);
    check($updated['user']['journal']['mode'] === 'departments' && $updated['user']['journal']['canExport']
        && $updated['user']['journal']['canEditComments'], 'Updated rights apply on the next request');

    $staleUser = cabinet_request(409, 'admin', ['action' => 'saveUser', 'create' => false, 'login' => 'op1',
        'name' => 'Оператор', 'extension' => '1101', 'role' => 'operator', 'password' => '',
        'expectedJournalRevision' => 2, 'journalAccess' => cdr_journal_access_none()]);
    check($staleUser['error'] !== '', 'Stale user rule revision is rejected');

    $preview = cabinet_request(200, 'admin', ['action' => 'previewJournalAccess', 'extension' => '1101',
        'journalAccess' => ['mode' => 'masks', 'masks' => ['11XX'], 'canListen' => false,
            'canDownload' => false, 'canReadComments' => false, 'canEditComments' => false, 'canExport' => false]]);
    check($preview['mode'] === 'masks' && $preview['snapshotAvailable'] === false
        && $preview['matchedCount'] === 0 && is_array($preview['warnings']) && count($preview['warnings']) > 0,
        'Preview reports unavailable AMI without failing');

    $badPreview = cabinet_request(422, 'admin', ['action' => 'previewJournalAccess', 'extension' => '',
        'journalAccess' => ['mode' => 'own']]);
    check($badPreview['error'] !== '', 'Preview validates rules');

    $switched = cabinet_request(200, 'admin', ['action' => 'saveJournalMode', 'mode' => 'standard', 'expectedRevision' => 5]);
    check($switched['journalPolicy']['mode'] === 'standard' && $switched['journalPolicy']['revision'] === 6,
        'Administrator switches to standard mode');
    $standard = cabinet_request(200, 'op1', null);
    check($standard['user']['journal']['policyMode'] === 'standard' && $standard['access']['calls'] === false,
        'Standard mode restores public calls switch');
    $stored = cdr_json_read('operators');
    check($stored['users']['op1']['journalAccess']['mode'] === 'departments', 'Personal rules are kept while disabled');
    $back = cabinet_request(200, 'admin', ['action' => 'saveJournalMode', 'mode' => 'personal', 'expectedRevision' => 6]);
    check($back['journalPolicy']['mode'] === 'personal' && $back['migratedUsers'] === 0,
        'Re-enabling personal mode does not overwrite configured rules');

    unlink("$root/data/operators.json");
    $recovery = cabinet_request(200, null, null);
    check($recovery['setupRequired'] === false && $recovery['user'] === null && $recovery['access']['calls'] === true,
        'Lost operators.json keeps personal mode closed and blocks first-run setup');
    $blocked = cabinet_request(503, null, ['action' => 'setup', 'password' => 'new-password']);
    check(str_contains($blocked['error'], 'operators.json'), 'Recovery refuses to recreate administrator');
}, true);
