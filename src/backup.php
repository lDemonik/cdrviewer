<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/maintenance.php';
require_once __DIR__ . '/version.php';

const CDR_BACKUP_FORMAT_VERSION = 1;
const CDR_BACKUP_MAX_FILE_BYTES = 16777216;
const CDR_BACKUP_MAX_TOTAL_BYTES = 67108864;
const CDR_BACKUP_MAX_FILES = 500;
const CDR_BACKUP_INDEX_FILE = '.cdrviewer-backups.json';
const CDR_BACKUP_REQUIRED_APP = [
    'VERSION', 'public/index.php', 'src/cdr.php', 'src/settings.php', 'src/auth.php',
    'src/access.php', 'src/departments.php', 'src/journal_access.php', 'src/call_participants.php',
    'src/call_access.php', 'src/backup.php', 'src/maintenance.php', 'src/release.php',
    'resources/dashboard.html',
];

function cdr_backup_valid_filename(mixed $name): bool
{
    return is_string($name) && preg_match('/\Acdrviewer-backup-[0-9]{8}-[0-9]{6}\.tar\.gz\z/D', $name) === 1;
}

/** Positive list of distribution files kept in resources/backup-files.txt. */
function cdr_backup_allowed_files(): array
{
    $file = dirname(__DIR__) . '/resources/backup-files.txt';
    $raw = @file_get_contents($file, false, null, 0, 1048577);
    if (!is_string($raw) || strlen($raw) > 1048576) {
        throw new CdrMaintenanceException('Список файлов резервной копии недоступен.', 503, 'backup_config');
    }
    $files = [];
    foreach (preg_split('/\R/', $raw) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        if (!preg_match('~^[A-Za-z0-9._@+/-]+$~D', $line) || str_starts_with($line, '/')
            || preg_match('~(^|/)\.\.?(/|$)~', $line)) {
            throw new CdrMaintenanceException('Некорректный список файлов резервной копии.', 503, 'backup_config');
        }
        $files[$line] = true;
    }
    if (!$files) {
        throw new CdrMaintenanceException('Список файлов резервной копии пуст.', 503, 'backup_config');
    }
    return array_keys($files);
}

function cdr_backup_read_index(string $dir): array
{
    $path = $dir . '/' . CDR_BACKUP_INDEX_FILE;
    if (!file_exists($path) && !is_link($path)) {
        return ['formatVersion' => CDR_BACKUP_FORMAT_VERSION, 'backups' => []];
    }
    if (is_link($path) || !is_file($path)) {
        throw new CdrMaintenanceException('Индекс резервных копий повреждён или является ссылкой.', 503, 'backup_index');
    }
    $raw = @file_get_contents($path, false, null, 0, 1048577);
    $data = is_string($raw) && strlen($raw) <= 1048576 ? json_decode($raw, true, 16) : null;
    if (!is_array($data) || ($data['formatVersion'] ?? null) !== CDR_BACKUP_FORMAT_VERSION
        || !is_array($data['backups'] ?? null)) {
        throw new CdrMaintenanceException('Индекс резервных копий повреждён. Автоматическое управление копиями отключено.', 503, 'backup_index');
    }
    foreach ($data['backups'] as $name => $meta) {
        if (!cdr_backup_valid_filename($name) || !is_array($meta)
            || !is_string($meta['createdAt'] ?? null) || !is_string($meta['version'] ?? null)
            || !is_int($meta['size'] ?? null) || !is_string($meta['sha256'] ?? null)
            || !preg_match('/\A[0-9a-f]{64}\z/D', $meta['sha256'])) {
            throw new CdrMaintenanceException('Индекс резервных копий содержит некорректную запись.', 503, 'backup_index');
        }
    }
    return $data;
}

function cdr_backup_write_index(string $dir, array $index): void
{
    $tmp = tempnam($dir, '.cdrviewer-index-');
    if ($tmp === false) {
        throw new CdrMaintenanceException('Не удалось сохранить индекс резервных копий.', 503, 'backup_storage');
    }
    $body = json_encode($index, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($body === false || file_put_contents($tmp, $body . "\n") === false || !chmod($tmp, 0600)
        || !rename($tmp, $dir . '/' . CDR_BACKUP_INDEX_FILE)) {
        @unlink($tmp);
        throw new CdrMaintenanceException('Не удалось сохранить индекс резервных копий.', 503, 'backup_storage');
    }
}

function cdr_backup_list(): array
{
    $result = ['available' => false, 'writable' => false, 'keep' => CDR_BACKUP_DEFAULT_KEEP, 'backups' => [], 'dir' => null];
    try {
        $result['keep'] = cdr_backup_keep();
    } catch (Throwable $error) {
        $result['warning'] = $error->getMessage();
    }
    try {
        $configured = cdr_backup_dir();
        $result['dir'] = $configured;
    } catch (Throwable $error) {
        $result['warning'] = $error->getMessage();
        return $result;
    }
    try {
        $dir = cdr_maintenance_validate_backup_dir($configured);
        $result['available'] = true;
        $result['writable'] = true;
        $result['dir'] = $dir;
    } catch (CdrMaintenanceException $error) {
        $result['warning'] = $error->getMessage();
        return $result;
    } catch (Throwable $error) {
        $result['warning'] = $error instanceof InvalidArgumentException
            ? $error->getMessage()
            : 'Некорректная настройка каталога резервных копий.';
        return $result;
    }
    try {
        $index = cdr_backup_read_index($dir);
    } catch (CdrMaintenanceException $error) {
        $result['writable'] = false;
        $result['warning'] = $error->getMessage();
        return $result;
    }
    $backups = [];
    foreach ($index['backups'] as $name => $meta) {
        $path = $dir . '/' . $name;
        if (!cdr_backup_valid_filename($name) || is_link($path)) {
            continue;
        }
        $stat = @lstat($path);
        if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || (int) $stat['size'] !== $meta['size']) {
            continue;
        }
        $backups[] = ['name' => $name, 'createdAt' => $meta['createdAt'], 'size' => $meta['size'], 'version' => $meta['version']];
    }
    usort($backups, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));
    $result['backups'] = array_slice($backups, 0, 100);
    return $result;
}

/** Copy one regular file into the private snapshot while hashing it. */
function cdr_backup_copy_file(string $source, string $target, string $relative): array
{
    if (cdr_maintenance_has_symlink($source)) {
        throw new CdrMaintenanceException('Файл резервной копии является символической ссылкой: ' . $relative, 500, 'backup_source');
    }
    $stat = @lstat($source);
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || (int) $stat['nlink'] > 1) {
        throw new CdrMaintenanceException('Файл резервной копии должен быть обычным файлом без жёстких ссылок: ' . $relative, 500, 'backup_source');
    }
    if ((int) $stat['size'] > CDR_BACKUP_MAX_FILE_BYTES) {
        throw new CdrMaintenanceException('Файл слишком велик для резервной копии: ' . $relative, 413, 'backup_too_large');
    }
    $in = @fopen($source, 'rb');
    if ($in === false) {
        throw new CdrMaintenanceException('Не удалось прочитать файл резервной копии: ' . $relative, 503, 'backup_source');
    }
    $before = fstat($in);
    if (!is_array($before) || (($before['mode'] & 0170000) !== 0100000)
        || $before['dev'] !== $stat['dev'] || $before['ino'] !== $stat['ino']
        || $before['size'] !== $stat['size'] || $before['nlink'] > 1) {
        fclose($in);
        throw new CdrMaintenanceException('Файл изменился перед чтением: ' . $relative, 409, 'backup_source_changed');
    }
    $out = @fopen($target, 'xb');
    if ($out === false) {
        fclose($in);
        throw new CdrMaintenanceException('Не удалось подготовить файл резервной копии.', 503, 'backup_temp');
    }
    $hash = hash_init('sha256');
    $size = 0;
    try {
        while (!feof($in)) {
            $chunk = fread($in, 65536);
            if ($chunk === false) {
                throw new CdrMaintenanceException('Ошибка чтения файла резервной копии: ' . $relative, 503, 'backup_source');
            }
            if ($chunk === '') {
                continue;
            }
            $size += strlen($chunk);
            if ($size > CDR_BACKUP_MAX_FILE_BYTES) {
                throw new CdrMaintenanceException('Файл слишком велик для резервной копии: ' . $relative, 413, 'backup_too_large');
            }
            hash_update($hash, $chunk);
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw new CdrMaintenanceException('Не удалось записать файл резервной копии.', 503, 'backup_temp');
            }
        }
        $after = fstat($in);
        if (!is_array($after) || $after['dev'] !== $stat['dev'] || $after['ino'] !== $stat['ino']
            || $after['size'] !== $stat['size'] || $after['nlink'] > 1
            || $after['size'] !== $before['size'] || $size !== (int) $stat['size']) {
            throw new CdrMaintenanceException('Файл изменился во время резервного копирования: ' . $relative, 409, 'backup_source_changed');
        }
        if (!fflush($out) || !chmod($target, 0600)) {
            throw new CdrMaintenanceException('Не удалось завершить файл резервной копии.', 503, 'backup_temp');
        }
    } finally {
        fclose($in);
        fclose($out);
    }
    return ['size' => $size, 'sha256' => hash_final($hash)];
}

/**
 * Build a verified tar.gz archive with a private snapshot. The archive path
 * must be outside the snapshot; caller owns publishing or streaming it.
 */
function cdr_backup_build(string $archivePath, string $archiveName): array
{
    $appRoot = realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    $dataDir = cdr_data_dir();
    if (!is_dir($dataDir) || !is_writable($dataDir)) {
        throw new CdrMaintenanceException('Каталог данных приложения недоступен.', 503, 'data_dir');
    }
    $archiveDir = dirname($archivePath);
    if (!is_dir($archiveDir) || !is_writable($archiveDir)) {
        throw new CdrMaintenanceException('Каталог для архива недоступен для записи.', 503, 'backup_storage');
    }
    if (is_link($archivePath) || (file_exists($archivePath) && !is_file($archivePath))) {
        throw new CdrMaintenanceException('Путь архива занят или является ссылкой.', 503, 'backup_temp');
    }
    if (!file_exists($archivePath)) {
        $oldUmask = umask(0077);
        try {
            $created = @fopen($archivePath, 'xb');
        } finally {
            umask($oldUmask);
        }
        if ($created === false) {
            throw new CdrMaintenanceException('Не удалось создать файл архива резервной копии.', 503, 'backup_temp');
        }
        fclose($created);
    }
    $archiveStat = @lstat($archivePath);
    if (!is_array($archiveStat) || (($archiveStat['mode'] & 0170000) !== 0100000) || $archiveStat['nlink'] > 1
        || !@chmod($archivePath, 0600)) {
        throw new CdrMaintenanceException('Не удалось подготовить файл архива резервной копии.', 503, 'backup_temp');
    }
    $work = $dataDir . '/.cdrviewer-backup-work-' . bin2hex(random_bytes(8));
    if (!@mkdir($work, 0700, true) || !@mkdir($work . '/app', 0700, true)
        || !@mkdir($work . '/config', 0700, true) || !@mkdir($work . '/data', 0700, true)) {
        cdr_maintenance_cleanup_tree($work);
        throw new CdrMaintenanceException('Не удалось создать временный каталог резервной копии.', 503, 'backup_temp');
    }
    $createdAt = gmdate('c');
    $files = [];
    $paths = [];
    $totalBytes = 0;
    $add = static function (string $source, string $relative) use ($work, &$files, &$paths, &$totalBytes): void {
        $target = $work . '/' . $relative;
        $dir = dirname($target);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new CdrMaintenanceException('Не удалось подготовить структуру резервной копии.', 503, 'backup_temp');
        }
        $info = cdr_backup_copy_file($source, $target, $relative);
        $totalBytes += $info['size'];
        if (count($files) + 1 > CDR_BACKUP_MAX_FILES || $totalBytes > CDR_BACKUP_MAX_TOTAL_BYTES) {
            throw new CdrMaintenanceException('Файлы проекта превышают лимит резервной копии.', 413, 'backup_too_large');
        }
        $files[] = ['path' => $relative, 'size' => $info['size'], 'sha256' => $info['sha256']];
        $paths[] = $relative;
    };
    try {
        foreach (cdr_backup_allowed_files() as $relative) {
            $source = $appRoot . '/' . $relative;
            if (!file_exists($source) && !is_link($source)) {
                continue;
            }
            $add($source, 'app/' . $relative);
        }
        foreach (CDR_BACKUP_REQUIRED_APP as $required) {
            if (!in_array('app/' . $required, $paths, true)) {
                throw new CdrMaintenanceException('Отсутствует обязательный файл приложения: ' . $required, 503, 'backup_source');
            }
        }
        $configPath = cdr_config_path();
        $add($configPath, 'config/config.php');
        foreach (['db-grants.sql', 'manager_cdrviewer.conf', 'asterisk-recording.conf'] as $name) {
            $source = dirname($configPath) . '/' . $name;
            if (file_exists($source) || is_link($source)) {
                $add($source, 'config/' . $name);
            }
        }
        foreach (['operators.json' => true, 'access.json' => false, 'departments.json' => false, 'filter-templates.json' => false] as $name => $required) {
            $source = $dataDir . '/' . $name;
            if (!file_exists($source) && !is_link($source)) {
                if ($required) {
                    throw new CdrMaintenanceException('Отсутствует обязательный файл данных: ' . $name, 503, 'backup_source');
                }
                continue;
            }
            // Existing store lock serializes the copy with atomic writes in auth/departments/templates.
            cdr_locked(pathinfo($name, PATHINFO_FILENAME), function () use ($add, $source, $name): void {
                if (file_exists($source) || is_link($source)) {
                    $add($source, 'data/' . $name);
                }
            });
        }
        $version = cdr_version();
        if (!preg_match('/^\d+\.\d+\.\d+$/D', $version) || $version === '0.0.0') {
            throw new CdrMaintenanceException('Не удалось определить версию приложения для резервной копии.', 503, 'backup_config');
        }
        $manifest = [
            'format' => 'cdrviewer-backup',
            'formatVersion' => CDR_BACKUP_FORMAT_VERSION,
            'application' => 'CDRViewer',
            'version' => $version,
            'createdAt' => $createdAt,
            'fileCount' => count($files),
            'totalBytes' => $totalBytes,
            'files' => $files,
            'excluded' => ['database', 'recordings', 'asterisk-config', 'backups', 'runtime-files'],
        ];
        $manifestBody = json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($manifestBody === false || file_put_contents($work . '/manifest.json', $manifestBody . "\n") === false
            || !chmod($work . '/manifest.json', 0600)) {
            throw new CdrMaintenanceException('Не удалось записать manifest резервной копии.', 503, 'backup_temp');
        }
        $expected = array_merge(['manifest.json'], $paths);
        sort($expected);
        $free = @disk_free_space($archiveDir);
        if (is_float($free) || is_int($free)) {
            $need = min(CDR_BACKUP_MAX_TOTAL_BYTES, max(1048576, (int) ceil($totalBytes * 1.15) + 16777216));
            if ($free < $need) {
                throw new CdrMaintenanceException('Недостаточно свободного места для резервной копии.', 507, 'backup_space');
            }
        }
        $tar = cdr_maintenance_find_tool(['/usr/bin/tar', '/bin/tar']);
        $gzip = cdr_maintenance_find_tool(['/usr/bin/gzip', '/bin/gzip']);
        if ($tar === null || $gzip === null) {
            throw new CdrMaintenanceException('На сервере не найдены tar/gzip для создания резервной копии.', 503, 'backup_tools');
        }
        $oldUmask = umask(0077);
        try {
            $create = cdr_maintenance_run(
                array_merge([$tar, '--create', '--gzip', '--file=' . $archivePath, '--no-recursion', '--'], $expected),
                ['timeout' => 20, 'max_output' => 65536, 'cwd' => $work]
            );
        } finally {
            umask($oldUmask);
        }
        if ($create['timedOut'] || $create['exit'] !== 0 || !is_file($archivePath)) {
            error_log('cdrviewer backup: tar failed code=' . $create['exit'] . ' timeout=' . ($create['timedOut'] ? '1' : '0'));
            throw new CdrMaintenanceException('Не удалось создать архив резервной копии.', 503, 'backup_tar');
        }
        clearstatcache(true, $archivePath);
        $archiveSize = filesize($archivePath);
        if (!is_int($archiveSize) || $archiveSize <= 0 || $archiveSize > CDR_BACKUP_MAX_TOTAL_BYTES + 33554432) {
            throw new CdrMaintenanceException('Созданный архив резервной копии пуст или слишком велик.', 503, 'backup_tar');
        }
        if (!chmod($archivePath, 0600)) {
            throw new CdrMaintenanceException('Не удалось выставить права на архив резервной копии.', 503, 'backup_temp');
        }
        $gzipCheck = cdr_maintenance_run([$gzip, '-t', $archivePath], ['timeout' => 10, 'max_output' => 8192]);
        if ($gzipCheck['timedOut'] || $gzipCheck['exit'] !== 0) {
            throw new CdrMaintenanceException('Архив резервной копии не прошёл проверку gzip.', 503, 'backup_verify');
        }
        $list = cdr_maintenance_run([$tar, '-tzf', $archivePath], ['timeout' => 10, 'max_output' => 1048576]);
        if ($list['timedOut'] || $list['exit'] !== 0 || $list['truncated']) {
            throw new CdrMaintenanceException('Не удалось проверить содержимое архива резервной копии.', 503, 'backup_verify');
        }
        $actual = array_values(array_filter(array_map('trim', preg_split('/\R/', $list['stdout']) ?: []), static fn(string $v): bool => $v !== ''));
        sort($actual);
        if ($actual !== $expected) {
            throw new CdrMaintenanceException('Состав архива резервной копии не совпал с ожидаемым.', 503, 'backup_verify');
        }
        $sha = hash_file('sha256', $archivePath);
        if (!is_string($sha)) {
            throw new CdrMaintenanceException('Не удалось вычислить контрольную сумму архива.', 503, 'backup_verify');
        }
        return ['path' => $archivePath, 'name' => $archiveName, 'createdAt' => $createdAt,
            'version' => $version, 'size' => $archiveSize, 'sha256' => $sha];
    } finally {
        cdr_maintenance_cleanup_tree($work);
    }
}

function cdr_backup_prune(string $dir, int $keep, array &$index, ?string $protect = null): array
{
    $warnings = [];
    $keep = max(1, $keep);
    $verified = [];
    foreach ($index['backups'] as $name => $meta) {
        if (!cdr_backup_valid_filename($name) || !is_array($meta)) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_link($path) || !is_file($path)) {
            continue;
        }
        $stat = @lstat($path);
        if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || $stat['nlink'] > 1
            || (int) $stat['size'] !== $meta['size']) {
            continue;
        }
        $hash = @hash_file('sha256', $path);
        if (!is_string($hash) || !hash_equals($meta['sha256'], $hash)) {
            continue;
        }
        $verified[$name] = $meta;
    }
    if ($protect !== null && !isset($verified[$protect])) {
        return ['Новая резервная копия не прошла проверку — автоматическое удаление старых копий отменено.'];
    }
    $sorted = array_keys($verified);
    rsort($sorted);
    $keepNames = [];
    if ($protect !== null) {
        $keepNames[$protect] = true;
    }
    foreach ($sorted as $name) {
        if (count($keepNames) >= $keep) {
            break;
        }
        $keepNames[$name] = true;
    }
    $changed = false;
    foreach ($sorted as $name) {
        if (isset($keepNames[$name])) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (!@unlink($path)) {
            $warnings[] = 'Не удалось удалить старую копию ' . $name . '.';
            continue;
        }
        unset($index['backups'][$name]);
        $changed = true;
    }
    if ($changed) {
        try {
            cdr_backup_write_index($dir, $index);
        } catch (Throwable $error) {
            $warnings[] = 'Старые копии удалены, но индекс не обновлён.';
        }
    }
    return $warnings;
}

function cdr_backup_create(): array
{
    return cdr_maintenance_lock('backup', function (): array {
        try {
            $configured = cdr_backup_dir();
        } catch (Throwable $error) {
            throw new CdrMaintenanceException($error->getMessage(), 503, 'backup_config');
        }
        $dir = cdr_maintenance_validate_backup_dir($configured);
        $index = cdr_backup_read_index($dir);
        $keep = null;
        $warnings = [];
        try {
            $keep = cdr_backup_keep();
        } catch (Throwable $error) {
            $warnings[] = $error->getMessage() . '. Автоматическое удаление старых копий отключено.';
        }
        $baseTs = time();
        $name = '';
        for ($i = 0; $i < 60; $i++) {
            $candidate = 'cdrviewer-backup-' . gmdate('Ymd-His', $baseTs + $i) . '.tar.gz';
            if (!file_exists($dir . '/' . $candidate) && !is_link($dir . '/' . $candidate) && !isset($index['backups'][$candidate])) {
                $name = $candidate;
                break;
            }
        }
        if ($name === '') {
            throw new CdrMaintenanceException('Не удалось подобрать свободное имя для резервной копии.', 409, 'backup_conflict');
        }
        $tmp = $dir . '/.cdrviewer-backup-' . bin2hex(random_bytes(8)) . '.tmp';
        try {
            $meta = cdr_backup_build($tmp, $name);
            if (file_exists($dir . '/' . $name) || is_link($dir . '/' . $name) || !@rename($tmp, $dir . '/' . $name)) {
                throw new CdrMaintenanceException('Не удалось сохранить резервную копию на сервере.', 503, 'backup_storage');
            }
            $index['backups'][$name] = ['createdAt' => $meta['createdAt'], 'version' => $meta['version'],
                'size' => $meta['size'], 'sha256' => $meta['sha256']];
            try {
                cdr_backup_write_index($dir, $index);
            } catch (Throwable $error) {
                @unlink($dir . '/' . $name);
                throw $error;
            }
            if ($keep !== null) {
                $warnings = array_merge($warnings, cdr_backup_prune($dir, $keep, $index, $name));
            }
            return ['backup' => ['name' => $name, 'createdAt' => $meta['createdAt'],
                'size' => $meta['size'], 'version' => $meta['version']],
                'keep' => $keep ?? CDR_BACKUP_DEFAULT_KEEP, 'warnings' => $warnings];
        } catch (Throwable $error) {
            if (is_file($tmp) || is_link($tmp)) {
                @unlink($tmp);
            }
            throw $error;
        }
    });
}

function cdr_backup_temporary(): array
{
    return cdr_maintenance_lock('backup', function (): array {
        $tmpDir = sys_get_temp_dir();
        if (!is_dir($tmpDir) || !is_writable($tmpDir)) {
            throw new CdrMaintenanceException('Временный каталог сервера недоступен для записи.', 503, 'backup_temp');
        }
        $tmp = tempnam($tmpDir, 'cdrviewer-backup-');
        if ($tmp === false) {
            throw new CdrMaintenanceException('Не удалось создать временный архив резервной копии.', 503, 'backup_temp');
        }
        $name = 'cdrviewer-backup-' . gmdate('Ymd-His') . '.tar.gz';
        try {
            $meta = cdr_backup_build($tmp, $name);
            return ['path' => $tmp, 'name' => $name, 'size' => $meta['size'], 'sha256' => $meta['sha256']];
        } catch (Throwable $error) {
            if (is_file($tmp) || is_link($tmp)) {
                @unlink($tmp);
            }
            throw $error;
        }
    });
}

/** Delete one registered server-side backup after verifying its path, type and hash. */
function cdr_backup_delete(mixed $name): array
{
    if (!cdr_backup_valid_filename($name)) {
        throw new CdrMaintenanceException('Некорректное имя файла резервной копии.', 422, 'backup_name');
    }
    return cdr_maintenance_lock('backup', function () use ($name): array {
        try {
            $configured = cdr_backup_dir();
        } catch (Throwable $error) {
            throw new CdrMaintenanceException($error->getMessage(), 503, 'backup_config');
        }
        $dir = cdr_maintenance_validate_backup_dir($configured);
        $index = cdr_backup_read_index($dir);
        $meta = $index['backups'][$name] ?? null;
        if (!is_array($meta)) {
            throw new CdrMaintenanceException('Резервная копия не найдена.', 404, 'backup_not_found');
        }
        $path = $dir . '/' . $name;
        if (!file_exists($path) && !is_link($path)) {
            throw new CdrMaintenanceException('Резервная копия не найдена.', 404, 'backup_not_found');
        }
        if (is_link($path) || !is_file($path)) {
            throw new CdrMaintenanceException('Файл резервной копии изменился — удаление отменено.', 409, 'backup_changed');
        }
        $stat = @lstat($path);
        if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || $stat['nlink'] > 1
            || (int) $stat['size'] !== $meta['size']) {
            throw new CdrMaintenanceException('Файл резервной копии изменился — удаление отменено.', 409, 'backup_changed');
        }
        $hash = @hash_file('sha256', $path);
        if (!is_string($hash) || !hash_equals($meta['sha256'], $hash)) {
            throw new CdrMaintenanceException('Контрольная сумма резервной копии не совпадает — удаление отменено.', 409, 'backup_changed');
        }
        if (!@unlink($path)) {
            throw new CdrMaintenanceException('Не удалось удалить резервную копию.', 503, 'backup_storage');
        }
        unset($index['backups'][$name]);
        $warnings = [];
        try {
            cdr_backup_write_index($dir, $index);
        } catch (Throwable $error) {
            $warnings[] = 'Файл удалён, но индекс резервных копий не обновлён.';
        }
        return ['deleted' => true, 'name' => $name, 'warnings' => $warnings];
    });
}

/** Validate and open a saved server-side backup after checking index and hash. */
function cdr_backup_open_saved(mixed $name): array
{
    if (!cdr_backup_valid_filename($name)) {
        throw new CdrMaintenanceException('Некорректное имя файла резервной копии.', 422, 'backup_name');
    }
    try {
        $configured = cdr_backup_dir();
    } catch (Throwable $error) {
        throw new CdrMaintenanceException($error->getMessage(), 503, 'backup_config');
    }
    $dir = cdr_maintenance_validate_backup_dir($configured);
    $index = cdr_backup_read_index($dir);
    $meta = $index['backups'][$name] ?? null;
    if (!is_array($meta)) {
        throw new CdrMaintenanceException('Резервная копия не найдена.', 404, 'backup_not_found');
    }
    $path = $dir . '/' . $name;
    if (is_link($path) || !is_file($path)) {
        throw new CdrMaintenanceException('Резервная копия не найдена.', 404, 'backup_not_found');
    }
    $stat = @lstat($path);
    if (!is_array($stat) || (($stat['mode'] & 0170000) !== 0100000) || $stat['nlink'] > 1
        || (int) $stat['size'] !== $meta['size']) {
        throw new CdrMaintenanceException('Файл резервной копии изменился.', 409, 'backup_changed');
    }
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        throw new CdrMaintenanceException('Не удалось открыть резервную копию.', 503, 'backup_storage');
    }
    try {
        $openStat = fstat($handle);
        if (!is_array($openStat) || (($openStat['mode'] & 0170000) !== 0100000)
            || (int) $openStat['size'] !== $meta['size'] || $openStat['nlink'] > 1
            || $openStat['ino'] !== $stat['ino'] || $openStat['dev'] !== $stat['dev']) {
            throw new CdrMaintenanceException('Файл резервной копии изменился во время открытия.', 409, 'backup_changed');
        }
        $hash = hash_init('sha256');
        $read = 0;
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                throw new CdrMaintenanceException('Не удалось проверить резервную копию.', 503, 'backup_storage');
            }
            $read += strlen($chunk);
            if ($read > (int) $meta['size']) {
                throw new CdrMaintenanceException('Файл резервной копии изменился.', 409, 'backup_changed');
            }
            hash_update($hash, $chunk);
        }
        $after = fstat($handle);
        if (!is_array($after) || $after['ino'] !== $stat['ino'] || $after['dev'] !== $stat['dev']
            || (int) $after['size'] !== (int) $meta['size'] || $after['nlink'] > 1 || $read !== (int) $meta['size']
            || !hash_equals($meta['sha256'], hash_final($hash))) {
            throw new CdrMaintenanceException('Контрольная сумма резервной копии не совпадает.', 409, 'backup_changed');
        }
        if (!rewind($handle)) {
            throw new CdrMaintenanceException('Не удалось открыть резервную копию.', 503, 'backup_storage');
        }
    } catch (Throwable $error) {
        fclose($handle);
        throw $error;
    }
    return ['handle' => $handle, 'name' => $name, 'size' => $meta['size']];
}

function cdr_backup_headers(string $name, int $size): void
{
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . $size);
    header('Cache-Control: private, no-store, max-age=0');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
}

function cdr_backup_stream_handle($handle, string $name, int $size): never
{
    cdr_backup_headers($name, $size);
    while (!feof($handle)) {
        $chunk = fread($handle, 65536);
        if ($chunk === false) {
            break;
        }
        echo $chunk;
        if (function_exists('flush')) {
            flush();
        }
    }
    fclose($handle);
    exit;
}

/** Stream a newly built temporary archive and always remove it. */
function cdr_backup_stream_temporary(array $archive): never
{
    $path = $archive['path'];
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        @unlink($path);
        throw new CdrMaintenanceException('Не удалось открыть временный архив резервной копии.', 503, 'backup_temp');
    }
    // Remove the name immediately where POSIX allows it: an interrupted download
    // must not leave a secrets archive behind, while the open handle stays readable.
    if (DIRECTORY_SEPARATOR === '/') {
        @unlink($path);
        $path = null;
    } else {
        register_shutdown_function(static function () use ($path): void {
            @unlink($path);
        });
    }
    try {
        cdr_backup_headers($archive['name'], $archive['size']);
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false) {
                break;
            }
            echo $chunk;
            flush();
        }
    } finally {
        fclose($handle);
        if ($path !== null) {
            @unlink($path);
        }
    }
    exit;
}
