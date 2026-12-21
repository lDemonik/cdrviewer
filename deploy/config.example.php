<?php
declare(strict_types=1);

// /etc/cdrviewer/config.php, root:www-data 640. Never commit real credentials.
return [
    'db' => [
        'host' => '127.0.0.1', // May be a remote MariaDB/MySQL host.
        'port' => 3306,
        'socket' => '', // e.g. /run/mysqld/mysqld.sock; overrides host/port.
        'name' => 'asteriskcdrdb',
        'user' => 'cdrviewer',
        'password' => 'CHANGE_ME',
    ],
    // Local directory or a mounted remote recording directory; '' disables playback.
    'recordings' => '/rec',
    'data_dir' => '/var/lib/cdrviewer',
    // Private server-side backups. Must be outside public/ and the application tree.
    'backup_dir' => '/var/backups/cdrviewer',
    // Keep the newest application-managed backups, from 1 to 100.
    'backup_keep' => 10,
    // One local AMI user handles queues, pause and listening/whispering.
    // Remove the whole ami section if live widgets and pause are not needed.
    'ami' => [
        'host' => '127.0.0.1', // Remote hosts work over a trusted network/VPN.
        'port' => 5038,
        'username' => 'cdrviewer',
        'secret' => 'CHANGE_ME',
        // Optional split roles (backward compatible); normally omit both:
        // if control_* or monitor_* are absent, the user above is used for them.
        // 'control_username' => 'cdrviewer_control',
        // 'control_secret' => 'CHANGE_ME_DIFFERENT_SECRET',
        // 'monitor_username' => 'cdrviewer_monitor',
        // 'monitor_secret' => 'CHANGE_ME_THIRD_SECRET',
    ],
];
