<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/access.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function fails(callable $work, string $message): void
{
    try { $work(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
}

check(cdr_journal_masks_normalize('11xx, _21XX; 3001') === ['11XX', '21XX', '3001'], 'Masks are normalised');
check(cdr_journal_masks_normalize('010, 01XX, 0*') === ['010', '01XX', '0*'], 'Leading zeroes stay intact');
check(cdr_journal_mask_matches('11XX', '1101') && !cdr_journal_mask_matches('11XX', '2101'), 'XX matches one digit');
check(cdr_journal_mask_matches('11*', '1101') && cdr_journal_mask_matches('11*', '11'), 'Prefix mask matches any continuation');
check(cdr_journal_mask_matches('010', '010') && !cdr_journal_mask_matches('010', '10'), 'Exact mask keeps length');
check(!cdr_journal_mask_matches('11XX', '11011') && !cdr_journal_mask_matches('11*', '2101'), 'No accidental matches');
fails(fn() => cdr_journal_masks_normalize('*'), 'Single star is rejected');
fails(fn() => cdr_journal_masks_normalize('1*1'), 'Star in the middle is rejected');
fails(fn() => cdr_journal_masks_normalize('1[1-3]XX'), 'Regex-like range is rejected');
fails(fn() => cdr_journal_masks_normalize('1'), 'One digit mask is rejected');
fails(fn() => cdr_journal_masks_normalize(implode(',', array_fill(0, 21, '10XX'))), 'Too many masks are rejected');

$none = cdr_journal_access_none();
check($none['mode'] === 'none' && !$none['canListen'], 'Canonical none');
$all = cdr_journal_access_all();
check($all['mode'] === 'all' && $all['canExport'], 'Canonical all');
fails(fn() => cdr_journal_access_normalize(['mode' => 'own'], ''), 'Own needs an extension');
fails(fn() => cdr_journal_access_normalize(['mode' => 'departments', 'departmentIds' => []], '1101'), 'Departments need a selection');
fails(fn() => cdr_journal_access_normalize(['mode' => 'masks', 'masks' => []], '1101'), 'Masks need a value');
fails(fn() => cdr_journal_access_normalize(['mode' => 'combined', 'departmentIds' => ['d12345678']], '1101'), 'Combined needs masks');
fails(fn() => cdr_journal_access_normalize(['mode' => 'all', 'canDownload' => true, 'canListen' => false], '1101'), 'Download depends on listen');
fails(fn() => cdr_journal_access_normalize(['mode' => 'all', 'canEditComments' => true, 'canReadComments' => false], '1101'), 'Edit depends on read');
$normalized = cdr_journal_access_normalize(['mode' => 'combined', 'departmentIds' => ['d12345678'],
    'includeChildren' => false, 'masks' => '11XX, 21XX', 'canListen' => true, 'canDownload' => true,
    'canReadComments' => true, 'canEditComments' => true, 'canExport' => true], '1101', ['d12345678']);
check($normalized['masks'] === ['11XX', '21XX'] && $normalized['departmentIds'] === ['d12345678'], 'Combined normalises lists');
check(cdr_journal_access_parse($normalized, '1101')['ok'], 'Normalised rule is readable from store');
check(!cdr_journal_access_parse(['mode' => 'unknown'], '1101')['ok'], 'Unknown stored mode fails closed');
check(cdr_journal_access_parse(null, '1101')['access']['mode'] === 'none', 'Missing stored rule means none');

$dir = sys_get_temp_dir() . '/cdr-journal-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
putenv("CDRVIEWER_DATA_DIR=$dir");
try {
    cdr_setup_admin('admin-password');
    $known = ['1101', '2101'];
    cdr_user_save(['create' => true, 'login' => 'op1', 'name' => 'Оператор', 'extension' => '1101',
        'password' => 'op-password'], $known);
    cdr_user_save(['create' => true, 'login' => 'sup1', 'name' => 'Руководитель', 'extension' => '2101',
        'password' => 'sup-password'], $known);
    cdr_user_save(['create' => true, 'login' => 'noext', 'name' => 'Без номера', 'extension' => '',
        'password' => 'noext-password'], $known);

    $sales = cdr_department_save(['name' => 'Продажи', 'parent' => '']);
    $retail = cdr_department_save(['name' => 'Розница', 'parent' => $sales['id']]);
    $support = cdr_department_save(['name' => 'Поддержка', 'parent' => '']);
    cdr_department_assign('1101', $sales['id'], $known);
    cdr_department_assign('2101', $support['id'], $known);
    $store = cdr_departments_load(true);
    check(cdr_department_extensions($store, [$sales['id']], true) === ['1101'], 'Department members and descendants');
    check(cdr_department_extensions($store, [$sales['id']], false) === ['1101'], 'Leaf department');
    check(cdr_department_access_dependencies($sales['id'], cdr_users()) === [], 'Dependency lookup');

    $noop = cdr_access_change_mode('standard', 0);
    check($noop['policy']['mode'] === 'standard' && !$noop['policy']['initialized'], 'Default mode is a no-op');
    $activated = cdr_access_change_mode('personal', 0);
    check($activated['policy']['mode'] === 'personal' && $activated['migratedUsers'] === 4, 'First activation migrates users');
    $users = cdr_users();
    check($users['op1']['journalAccess']['mode'] === 'all' && $users['op1']['journalAccess']['canExport']
        && $users['noext']['journalAccess']['mode'] === 'all', 'Existing users receive full access');

    $saved = cdr_user_save(['login' => 'op1', 'name' => 'Оператор', 'extension' => '1101', 'role' => 'operator',
        'password' => '', 'journalAccess' => ['mode' => 'masks', 'masks' => ['11XX'],
            'canListen' => true, 'canDownload' => false, 'canReadComments' => true,
            'canEditComments' => false, 'canExport' => false]], $known,
        [$sales['id'], $retail['id'], $support['id']]);
    check($saved['login'] === 'op1' && cdr_users()['op1']['journalAccess']['masks'] === ['11XX'], 'Access is saved on user');
    $revision = cdr_users()['op1']['journalRevision'];
    cdr_access_change_mode('standard', $activated['policy']['revision']);
    cdr_access_change_mode('personal', $activated['policy']['revision'] + 1);
    check(cdr_users()['op1']['journalAccess']['masks'] === ['11XX']
        && cdr_users()['op1']['journalRevision'] === $revision, 'Repeated activation preserves configured rules');

    $store = cdr_operators_store();
    $scope = cdr_journal_scope_for_user(cdr_public_user('op1', $store['users']['op1']), $store['users']['op1'], $store);
    check($scope['mode'] === 'masks' && cdr_scope_allows_extension($scope, '1101')
        && !cdr_scope_allows_extension($scope, '2101'), 'Mask scope checks internal extensions');
    check(cdr_scope_allows_participants($scope, ['1101', '2101']) && !cdr_scope_allows_participants($scope, ['2101']),
        'Participants match any allowed member');
    check(cdr_scope_allows_action($scope, 'listen') && !cdr_scope_allows_action($scope, 'export'), 'Flags are enforced');

    cdr_user_save(['login' => 'sup1', 'name' => 'Руководитель', 'extension' => '2101', 'role' => 'supervisor',
        'password' => '', 'journalAccess' => ['mode' => 'departments', 'departmentIds' => [$sales['id']],
            'includeChildren' => true, 'masks' => [], 'canListen' => false, 'canDownload' => false,
            'canReadComments' => false, 'canEditComments' => false, 'canExport' => false]], $known,
        [$sales['id'], $retail['id'], $support['id']]);
    $store = cdr_operators_store();
    $scope = cdr_journal_scope_for_user(cdr_public_user('sup1', $store['users']['sup1']), $store['users']['sup1'], $store);
    check(cdr_scope_allows_extension($scope, '1101') && !cdr_scope_allows_extension($scope, '2101'), 'Department scope includes members');
    cdr_user_save(['login' => 'noext', 'name' => 'Без номера', 'extension' => '', 'role' => 'operator',
        'password' => '', 'journalAccess' => $none], $known);
    $store = cdr_operators_store();
    $scope = cdr_journal_scope_for_user(cdr_public_user('noext', $store['users']['noext']), $store['users']['noext'], $store);
    check($scope['isDenied'] && !cdr_scope_allows_extension($scope, '1101'), 'None denies everything');
    $admin = cdr_public_user('admin', $store['users']['admin']);
    $scope = cdr_journal_scope_for_user($admin, $store['users']['admin'], $store);
    check($scope['isAll'] && $scope['isAdmin'], 'Administrator always has full access');

    $owner = cdr_user_save(['create' => true, 'login' => 'owner', 'name' => 'Владелец', 'extension' => '',
        'role' => 'admin', 'password' => 'owner-password'], $known);
    check($owner['admin'], 'Additional administrator created');
    cdr_user_save(['login' => 'owner', 'name' => 'Владелец', 'extension' => '', 'role' => 'operator',
        'password' => '', 'journalAccess' => $all], $known);
    check(cdr_users()['owner']['journalAccess']['mode'] === 'none',
        'Demoted administrator does not keep full journal access');

    // A broken access store must close sections while personal rules are active.
    file_put_contents("$dir/access.json", '{broken');
    $previousLog = ini_set('error_log', '/dev/null');
    $strict = cdr_access_settings_strict();
    if ($previousLog !== false) ini_set('error_log', $previousLog);
    check($strict === array_fill_keys(['calls', 'monitoring', 'analytics', 'directory'], true),
        'Broken access store fails closed in personal mode');
    check(!cdr_journal_access_parse(['mode' => 'departments', 'departmentIds' => [$sales['id']],
        'includeChildren' => null], '1101')['ok'], 'Broken includeChildren fails closed instead of expanding');
    // The independent activation marker keeps personal mode closed even if operators.json is lost.
    file_put_contents("$dir/access.json", json_encode(['journalPolicyVersion' => 1,
        'sections' => cdr_access_defaults()]));
    @unlink("$dir/operators.json");
    $recovery = cdr_access_policy_state();
    check($recovery['mode'] === 'personal' && !empty($recovery['recovery']), 'Lost policy enters closed recovery mode');
    check(cdr_access_requires('calls'), 'Recovery mode never reopens calls');
    echo "Journal access checks passed\n";
} finally {
    array_map('unlink', glob("$dir/{,.}*", GLOB_BRACE) ? array_filter(glob("$dir/{,.}*", GLOB_BRACE), 'is_file') : []);
    rmdir($dir);
}
