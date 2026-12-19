<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/cdr.php';
require dirname(__DIR__) . '/src/ami.php';
require dirname(__DIR__) . '/src/version.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
check(cdr_version() === trim(file_get_contents(dirname(__DIR__) . '/VERSION')), 'Version helper reads VERSION');
check(preg_match('/^\d+\.\d+\.\d+$/D', cdr_version()) === 1, 'Version has MAJOR.MINOR.PATCH format');
check(cdr_db_dsn(['name' => 'calls', 'host' => 'db.example', 'port' => 3307])
    === 'mysql:host=db.example;port=3307;dbname=calls;charset=utf8mb4', 'Remote database DSN');
check(cdr_db_dsn(['name' => 'calls', 'socket' => '/run/mysqld/mysqld.sock'])
    === 'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=calls;charset=utf8mb4', 'Socket database DSN');
foreach ([
    ['name' => 'calls;other=x'], ['name' => 'calls', 'host' => 'db;other=x'],
    ['name' => 'calls', 'port' => 0], ['name' => 'calls', 'port' => 65536],
    ['name' => 'calls', 'socket' => '/tmp/mysql;dbname=other'],
] as $invalid) {
    $failed = false;
    try { cdr_db_dsn($invalid); } catch (RuntimeException) { $failed = true; }
    check($failed, 'Invalid DSN rejected');
}
check(cdr_ami_credentials('monitor', 'a secret with spaces!'), 'AMI accepts arbitrary safe secrets');
check(!cdr_ami_credentials('bad login', 'secret') && !cdr_ami_credentials('monitor', "secret\r\nAction: Command"),
    'AMI rejects unsafe credentials');
check(!cdr_ami_credentials('monitor', '') && !cdr_ami_credentials('monitor', str_repeat('x', 201)), 'AMI secret bounds');
check(cdr_ami_role_credentials(['username' => 'local', 'secret' => 'single'], 'control') === ['local', 'single'],
    'Missing control credentials fall back to the single local AMI user');
check(cdr_ami_role_credentials(['username' => 'local', 'secret' => 'single'], 'monitor') === ['local', 'single'],
    'Missing monitor credentials fall back to the single local AMI user');
check(cdr_ami_role_credentials(['username' => 'local', 'secret' => 'single',
    'monitor_username' => 'spy', 'monitor_secret' => 'other'], 'monitor') === ['spy', 'other'],
    'Explicit monitor credentials still override the main user');
check(cdr_ami_role_credentials(['username' => 'local', 'secret' => 'single',
    'control_username' => 'bad login', 'control_secret' => 'other'], 'control') === null,
    'Invalid explicit control credentials do not silently fall back');

$dir = sys_get_temp_dir() . '/cdr-config-' . bin2hex(random_bytes(6));
mkdir($dir);
$config = "$dir/config.php";
$monitoring = "$dir/monitoring.php";
file_put_contents($config, "<?php return ['data_dir' => '$dir/data', 'ami' => [
    'host' => 'ami.example', 'port' => 5039, 'username' => 'monitor', 'secret' => 'secret']];");
putenv("CDRVIEWER_CONFIG=$config");
try {
    check(cdr_config_path() === $config && cdr_monitoring_path() === $monitoring, 'Config path and adjacent monitoring');
    check(cdr_ami_config()['host'] === 'ami.example' && cdr_ami_config()['port'] === 5039, 'Remote AMI config');
    file_put_contents($monitoring, "<?php return ['queues' => ['one']];");
    check(cdr_monitoring()['queues'] === ['one'], 'Initial monitoring');
    file_put_contents($monitoring, "<?php return ['queues' => ['two']];");
    check(cdr_monitoring()['queues'] === ['two'], 'Monitoring edits apply immediately');
} finally {
    unlink($monitoring);
    unlink($config);
    rmdir($dir);
    putenv('CDRVIEWER_CONFIG');
}
echo "Settings checks passed\n";
