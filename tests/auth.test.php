<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/auth.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function fails(callable $work, string $message): void
{
    try { $work(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
}
$dir = sys_get_temp_dir() . '/cdr-auth-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
putenv("CDRVIEWER_DATA_DIR=$dir");
try {
    check(cdr_users() === [], 'Empty store');
    fails(fn() => cdr_admin_password_reset('new-password'), 'Reset must not create admin');
    check(cdr_users() === [], 'Reset leaves empty store unchanged');
    fails(fn() => cdr_setup_admin('abc'), 'Admin password shorter than 4');
    fails(fn() => cdr_setup_admin('ab' . "\u{0001}"), 'Control-only short password');
    cdr_setup_admin('admin-password');
    fails(fn() => cdr_setup_admin('another-password'), 'Admin can be created only once');
    check(cdr_authenticate('admin', 'admin-password') === 'admin', 'Admin login');
    check(cdr_authenticate('ADMIN ', 'admin-password') === 'admin', 'Login is case-insensitive');
    check(cdr_authenticate('admin', 'wrong-password') === null, 'Wrong password');
    check(cdr_authenticate('nobody', 'admin-password') === null, 'Unknown login');
    $known = ['1001', '1002', '1004'];
    check(cdr_public_user('admin', cdr_users()['admin'])['role'] === 'admin', 'Built-in admin is an administrator');
    cdr_user_save(['login' => 'admin', 'name' => 'Администратор', 'extension' => '', 'role' => 'operator', 'password' => ''], $known);
    check(cdr_users()['admin']['role'] === 'admin', 'Built-in administrator cannot be demoted');
    $user = cdr_user_save(['create' => true, 'login' => 'Op1', 'name' => 'Оператор 1', 'extension' => '1001', 'password' => 'operator-1'], $known);
    check($user === ['login' => 'op1', 'name' => 'Оператор 1', 'extension' => '1001', 'admin' => false,
        'role' => 'operator', 'canMonitor' => false], 'Public fields only');
    check(!cdr_user_can_monitor($user), 'A new cabinet is an operator, not a shift lead');
    $lead = cdr_user_save(['create' => true, 'login' => 'lead', 'name' => 'Смена', 'extension' => '',
        'role' => 'supervisor', 'password' => 'lead-password'], $known);
    check($lead['role'] === 'supervisor' && $lead['canMonitor'], 'Admin can promote an account to shift lead');
    $owner = cdr_user_save(['create' => true, 'login' => 'owner', 'name' => 'Владелец', 'extension' => '',
        'role' => 'admin', 'password' => 'owner-password'], $known);
    check($owner['admin'] && $owner['role'] === 'admin' && $owner['canMonitor'],
        'Admin can grant the administrator role');
    check(cdr_user_can_monitor($owner), 'A second administrator may monitor');
    cdr_user_save(['login' => 'owner', 'name' => 'Владелец', 'extension' => '', 'role' => 'operator', 'password' => ''], $known);
    check(!cdr_public_user('owner', cdr_users()['owner'])['admin'], 'A demoted administrator loses the cabinets panel');
    cdr_user_delete('owner');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'op3', 'name' => 'x', 'role' => 'root',
        'password' => 'operator-3'], $known), 'Unknown role is refused');
    cdr_user_save(['login' => 'lead', 'name' => 'Смена', 'extension' => '', 'password' => ''], $known);
    check(cdr_users()['lead']['role'] === 'supervisor', 'Editing without a role keeps the shift lead');
    cdr_user_save(['login' => 'lead', 'name' => 'Смена', 'extension' => '', 'role' => 'operator', 'password' => ''], $known);
    check(!cdr_user_can_monitor(cdr_public_user('lead', cdr_users()['lead'])), 'A demoted account loses monitoring');
    cdr_user_delete('lead');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'op1', 'name' => 'x', 'password' => 'operator-1'], $known), 'Duplicate login');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'op2', 'name' => 'x', 'extension' => '1001', 'password' => 'operator-2'], $known), 'One extension per account');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'op2', 'name' => 'x', 'extension' => '1999', 'password' => 'operator-2'], $known), 'Unknown extension');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'a b', 'name' => 'x', 'password' => 'operator-2'], $known), 'Invalid login');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'op2', 'name' => "x\ny", 'password' => 'operator-2'], $known), 'Control characters in name');
    fails(fn() => cdr_user_save(['create' => true, 'login' => 'op2', 'name' => 'x'], $known), 'Password required on create');
    fails(fn() => cdr_user_save(['login' => 'ghost', 'name' => 'x'], $known), 'Update of missing account');
    $token = cdr_users()['op1']['token'];
    cdr_user_save(['login' => 'op1', 'name' => 'Оператор зала', 'extension' => '1004', 'password' => ''], $known);
    check(cdr_users()['op1']['token'] === $token && cdr_authenticate('op1', 'operator-1') === 'op1', 'Edit without password keeps sessions');
    cdr_user_save(['login' => 'op1', 'name' => 'Оператор зала', 'extension' => '1004', 'password' => 'new-password'], $known);
    check(cdr_users()['op1']['token'] !== $token && cdr_authenticate('op1', 'new-password') === 'op1', 'Password change ends sessions');
    cdr_user_save(['create' => true, 'login' => 'op2', 'name' => 'Оператор 1', 'extension' => '1001', 'password' => 'operator-2'], $known);
    $numeric = cdr_user_save(['create' => true, 'login' => '1002', 'name' => 'Оператор 2', 'extension' => '1002', 'password' => '1234'], $known);
    check($numeric['login'] === '1002' && cdr_authenticate('1002', '1234') === '1002', 'Numeric login');
    cdr_user_save(['login' => '1002', 'name' => 'Оператор 2', 'extension' => '1002', 'password' => ''], $known);
    check(isset(cdr_users()['1002']), 'Numeric login keeps its own extension on edit');
    cdr_user_delete('1002');
    fails(fn() => cdr_user_delete('admin'), 'Admin cannot be deleted');
    cdr_user_delete('op2');
    check(array_keys(cdr_users()) === ['admin', 'op1'], 'Delete account');
    $before = cdr_users();
    fails(fn() => cdr_admin_password_reset('abc'), 'Reset rejects short password');
    check(cdr_users() === $before, 'Invalid reset leaves all accounts unchanged');
    $_SESSION = ['login' => 'admin', 'token' => $before['admin']['token'], 'seen' => time()];
    check(cdr_session_user() !== null, 'Old admin session initially valid');
    cdr_admin_password_reset('recovered-password');
    $after = cdr_users();
    check(cdr_authenticate('admin', 'admin-password') === null, 'Old admin password rejected');
    check(cdr_authenticate('admin', 'recovered-password') === 'admin', 'Recovered admin login');
    check(cdr_session_user() === null, 'Recovery invalidates old admin session');
    check($after['admin']['token'] !== $before['admin']['token'], 'Recovery rotates admin token');
    unset($before['admin']['hash'], $before['admin']['token'], $after['admin']['hash'], $after['admin']['token']);
    check($after === $before, 'Recovery preserves names, extensions and every other account');
    check(!str_contains(json_encode(cdr_public_user('op1', cdr_users()['op1'])), 'hash'), 'No hashes in API');
    for ($i = 0; $i < 10; $i++) cdr_login_throttle('192.0.2.1', false);
    check(!cdr_login_throttle('192.0.2.1') && cdr_login_throttle('192.0.2.2'), 'Throttle per address');
    cdr_login_throttle('192.0.2.1', true);
    check(cdr_login_throttle('192.0.2.1'), 'Successful login resets throttle');
    check(!str_contains(file_get_contents("$dir/login-attempts.json"), '192.0.2'), 'Addresses stored hashed');
    $tooLarge = false;
    try { cdr_json_write('oversized', ['payload' => str_repeat('x', CDR_JSON_MAX_BYTES)]); }
    catch (RuntimeException) { $tooLarge = true; }
    check($tooLarge, 'JSON larger than the read limit is rejected on write');
    check(!is_file("$dir/oversized.json"), 'Oversized store is not created');
    echo "Auth checks passed\n";
} finally {
    array_map('unlink', glob("$dir/{,.}*", GLOB_BRACE) ? array_filter(glob("$dir/{,.}*", GLOB_BRACE), 'is_file') : []);
    rmdir($dir);
}
