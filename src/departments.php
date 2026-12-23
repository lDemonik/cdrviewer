<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/**
 * The address book groups numbers by departments. Departments are independent of
 * Asterisk queues: administrators create a tree of named departments and move
 * extensions into them by hand. Both live in data/departments.json, outside git
 * like the other stores.
 *
 * departments  — id => { name, parent } where parent is another department id or ''
 *                 for a root department.
 * assignments  — extension => department id.
 */
function cdr_department_id(mixed $value): string
{
    // PHP turns numeric JSON keys such as "12345678" into integers.
    return is_string($value) || is_int($value) ? trim((string) $value) : '';
}

/** Older stores were a flat map {extension: "Department name"}; returns null for any other shape. */
function cdr_departments_legacy_map(array $data): ?array
{
    if (array_key_exists('departments', $data) || array_key_exists('assignments', $data)) {
        return null;
    }
    $legacy = [];
    foreach ($data as $extension => $label) {
        if (!is_string($label)) {
            return null;
        }
        $extension = trim((string) $extension);
        if (!preg_match('/^\d{2,5}$/D', $extension)) {
            return null;
        }
        $legacy[] = ['extension' => $extension, 'label' => $label];
    }
    return $legacy;
}

/** Converts the legacy flat map into the current tree; strict mode refuses to drop any legacy record. */
function cdr_departments_from_legacy(array $legacy, bool $strict): array
{
    $departments = [];
    $assignments = [];
    $idsByName = [];
    $seenExtensions = [];
    foreach ($legacy as $entry) {
        $extension = $entry['extension'];
        $label = trim($entry['label']);
        if (isset($seenExtensions[$extension]) && $strict) {
            throw new DomainException('Хранилище отделов повреждено; изменения не сохранены');
        }
        if ($label === '' || !preg_match('/^[^\x00-\x1F\x7F]{1,80}$/uD', $label)) {
            if ($strict) {
                throw new DomainException('Хранилище отделов повреждено; изменения не сохранены');
            }
            continue;
        }
        $seenExtensions[$extension] = true;
        if (!isset($idsByName[$label])) {
            $id = 'd' . substr(hash('sha256', $label), 0, 16);
            $idsByName[$label] = $id;
            $departments[$id] = ['name' => $label, 'parent' => ''];
        }
        $assignments[$extension] = $idsByName[$label];
    }
    ksort($departments, SORT_STRING);
    ksort($assignments, SORT_STRING);
    return ['departments' => $departments, 'assignments' => $assignments];
}

/** Rejects a structurally damaged store before a write replaces it with a normalised copy. */
function cdr_departments_validate(array $data): void
{
    $fail = static function (): void {
        throw new DomainException('Хранилище отделов повреждено; изменения не сохранены');
    };
    foreach (array_keys($data) as $key) {
        if ($key !== 'departments' && $key !== 'assignments') {
            $fail();
        }
    }
    if (array_key_exists('departments', $data) && !is_array($data['departments'])) {
        $fail();
    }
    if (array_key_exists('assignments', $data) && !is_array($data['assignments'])) {
        $fail();
    }
    $ids = [];
    foreach (is_array($data['departments'] ?? null) ? $data['departments'] : [] as $id => $item) {
        $id = cdr_department_id($id);
        if (!preg_match('/^[a-z0-9]{8,40}$/D', $id) || !is_array($item)) {
            $fail();
        }
        $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
        if ($name === '' || !preg_match('/^[^\x00-\x1F\x7F]{1,80}$/uD', $name)) {
            $fail();
        }
        $parent = $item['parent'] ?? null;
        if (!is_string($parent) && !is_int($parent)) {
            $fail();
        }
        $parent = trim((string) $parent);
        if ($parent !== '' && !preg_match('/^[a-z0-9]{8,40}$/D', $parent)) {
            $fail();
        }
        if (isset($ids[$id])) {
            $fail();
        }
        $ids[$id] = $parent;
    }
    foreach ($ids as $id => $parent) {
        $id = (string) $id;
        if ($parent !== '' && ($parent === $id || !isset($ids[$parent]))) {
            $fail();
        }
        $seen = [];
        $current = $id;
        while ($current !== '') {
            if (isset($seen[$current])) {
                $fail();
            }
            $seen[$current] = true;
            $current = $ids[$current] ?? '';
        }
    }
    foreach (is_array($data['assignments'] ?? null) ? $data['assignments'] : [] as $extension => $department) {
        $extension = (string) $extension;
        $department = cdr_department_id($department);
        if (!preg_match('/^\d{2,5}$/D', $extension) || $department === '' || !isset($ids[$department])) {
            $fail();
        }
    }
}

/**
 * Reads and normalises the departments store. For display a broken file logs
 * and yields an empty tree, so the address book never disappears. Writes pass
 * $strict = true: a structurally broken existing store must fail instead of
 * being replaced by an empty tree plus one new department.
 */
function cdr_departments_load(bool $strict = false): array
{
    try {
        $data = cdr_json_read('departments');
    } catch (Throwable $error) {
        error_log('cdrviewer departments: ' . $error->getMessage());
        if ($strict) {
            throw new DomainException('Хранилище отделов повреждено; изменения не сохранены');
        }
        return ['departments' => [], 'assignments' => []];
    }
    $legacy = cdr_departments_legacy_map($data);
    if ($legacy !== null) {
        $data = cdr_departments_from_legacy($legacy, $strict);
    }
    if ($strict) {
        cdr_departments_validate($data);
    }
    $departments = [];
    foreach (is_array($data['departments'] ?? null) ? $data['departments'] : [] as $id => $item) {
        $id = cdr_department_id($id);
        if (!is_array($item) || !preg_match('/^[a-z0-9]{8,40}$/D', $id)) {
            continue;
        }
        $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
        $parent = cdr_department_id($item['parent'] ?? null);
        if ($name === '' || !preg_match('/^[^\x00-\x1F\x7F]{1,80}$/uD', $name)) {
            continue;
        }
        $departments[$id] = ['name' => $name, 'parent' => $parent];
    }
    // A parent must point at a real, different department; broken links become roots.
    $known = array_fill_keys(array_keys($departments), true);
    foreach ($departments as $id => $item) {
        $id = (string) $id;
        if ($item['parent'] === $id || ($item['parent'] !== '' && !isset($known[$item['parent']]))) {
            $departments[$id]['parent'] = '';
        }
    }
    // A cycle from manual edits must not trap the tree walker.
    foreach ($departments as $id => $item) {
        $id = (string) $id;
        $seen = [];
        $current = $item['parent'];
        while ($current !== '') {
            if (isset($seen[$current]) || $current === $id) {
                $departments[$id]['parent'] = '';
                break;
            }
            $seen[$current] = true;
            $current = $departments[$current]['parent'] ?? '';
        }
    }
    $assignments = [];
    foreach (is_array($data['assignments'] ?? null) ? $data['assignments'] : [] as $extension => $department) {
        $extension = (string) $extension;
        $department = cdr_department_id($department);
        if (!preg_match('/^\d{2,5}$/D', $extension) || !isset($departments[$department])) {
            continue;
        }
        $assignments[$extension] = $department;
    }
    ksort($departments, SORT_STRING);
    ksort($assignments, SORT_STRING);
    return ['departments' => $departments, 'assignments' => $assignments];
}

/** Flat list for the client: every department with its name and parent id. */
function cdr_departments(): array
{
    $list = [];
    foreach (cdr_departments_load()['departments'] as $id => $item) {
        $list[] = ['id' => (string) $id, 'name' => $item['name'], 'parent' => $item['parent']];
    }
    return $list;
}

/** Attaches the manually assigned department id to every extension of the snapshot. */
function cdr_extensions_departments(array $extensions): array
{
    $assignments = cdr_departments_load()['assignments'];
    foreach ($extensions as &$item) {
        $extension = (string) ($item['extension'] ?? '');
        $item['departmentId'] = $extension !== '' ? ($assignments[$extension] ?? '') : '';
    }
    unset($item);
    return $extensions;
}

function cdr_departments_write(array $departments, array $assignments): void
{
    cdr_json_write('departments', ['departments' => $departments, 'assignments' => $assignments]);
}

/**
 * Admin-only create or update. A fresh id is generated for new departments; the
 * parent is another department id or '' for the root level.
 */
function cdr_department_save(array $input): array
{
    $id = cdr_department_id($input['id'] ?? null);
    $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
    $parent = cdr_department_id($input['parent'] ?? null);
    if ($name === '' || !preg_match('/^[^\x00-\x1F\x7F]{1,80}$/uD', $name)) {
        throw new DomainException('Название отдела: от 1 до 80 символов');
    }
    if ($id !== '' && !preg_match('/^[a-z0-9]{8,40}$/D', $id)) {
        throw new DomainException('Неверный отдел');
    }
    return cdr_locked('departments', function () use ($id, $name, $parent) {
        $store = cdr_departments_load(true);
        $departments = $store['departments'];
        $assignments = $store['assignments'];
        if ($id === '') {
            // A letter prefix keeps the id a string key even when the random part contains only digits.
            $id = 'd' . bin2hex(random_bytes(8));
        } elseif (!isset($departments[$id])) {
            throw new DomainException('Отдел не найден');
        }
        if ($parent !== '') {
            if (!isset($departments[$parent])) {
                throw new DomainException('Родительский отдел не найден');
            }
            if ($parent === $id) {
                throw new DomainException('Отдел нельзя вложить сам в себя');
            }
            // Reparenting must never make the new parent a descendant of the moved node.
            $seen = [];
            $current = $parent;
            while ($current !== '') {
                if (isset($seen[$current]) || $current === $id) {
                    throw new DomainException('Отдел нельзя перенести внутрь собственного подотдела');
                }
                $seen[$current] = true;
                $current = $departments[$current]['parent'] ?? '';
            }
        }
        $departments[$id] = ['name' => $name, 'parent' => $parent];
        ksort($departments, SORT_STRING);
        cdr_departments_write($departments, $assignments);
        return ['id' => $id, 'name' => $name, 'parent' => $parent];
    });
}

/** Admin-only delete. A department with children must be emptied first; its members become unassigned. */
function cdr_department_delete(string $id): void
{
    if (!preg_match('/^[a-z0-9]{8,40}$/D', $id)) {
        throw new DomainException('Неверный отдел');
    }
    cdr_locked('departments', function () use ($id) {
        $store = cdr_departments_load(true);
        $departments = $store['departments'];
        $assignments = $store['assignments'];
        if (!isset($departments[$id])) {
            throw new DomainException('Отдел не найден');
        }
        foreach ($departments as $item) {
            if ($item['parent'] === $id) {
                throw new DomainException('Сначала удалите или перенесите вложенные отделы');
            }
        }
        unset($departments[$id]);
        foreach ($assignments as $extension => $department) {
            if ($department === $id) {
                unset($assignments[$extension]);
            }
        }
        cdr_departments_write($departments, $assignments);
    });
}

/** Admin-only manual assignment; an empty department clears the extension. */
function cdr_department_assign(string $extension, mixed $department, array $validExtensions): void
{
    if (!preg_match('/^\d{2,5}$/D', $extension) || !in_array($extension, $validExtensions, true)) {
        throw new DomainException('Номер не найден среди PJSIP-абонентов Asterisk');
    }
    $target = cdr_department_id($department);
    cdr_locked('departments', function () use ($extension, $target) {
        $store = cdr_departments_load(true);
        $departments = $store['departments'];
        $assignments = $store['assignments'];
        if ($target !== '' && !isset($departments[$target])) {
            throw new DomainException('Отдел не найден');
        }
        if ($target === '') {
            unset($assignments[$extension]);
        } else {
            $assignments[$extension] = $target;
        }
        ksort($assignments, SORT_STRING);
        cdr_departments_write($departments, $assignments);
    });
}

/** Expands selected department ids with their descendants when requested. */
function cdr_department_descendants(array $store, array $ids, bool $includeChildren): array
{
    $departments = $store['departments'] ?? [];
    $result = [];
    foreach ($ids as $id) {
        $id = cdr_department_id($id);
        if ($id === '' || !isset($departments[$id])) {
            continue;
        }
        $result[$id] = true;
        if (!$includeChildren) {
            continue;
        }
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($departments as $childId => $item) {
                $childId = (string) $childId;
                $parent = (string) ($item['parent'] ?? '');
                if (isset($result[$parent]) && !isset($result[$childId])) {
                    $result[$childId] = true;
                    $changed = true;
                }
            }
        }
    }
    return array_keys($result);
}

/** All assigned internal extensions of the selected departments. */
function cdr_department_extensions(array $store, array $ids, bool $includeChildren): array
{
    $allowed = array_fill_keys(cdr_department_descendants($store, $ids, $includeChildren), true);
    if (!$allowed) {
        return [];
    }
    $extensions = [];
    foreach ($store['assignments'] ?? [] as $extension => $department) {
        $extension = (string) $extension;
        $department = cdr_department_id($department);
        if (isset($allowed[$department]) && preg_match('/^\d{2,5}$/D', $extension)) {
            $extensions["ext:$extension"] = $extension;
        }
    }
    return array_values($extensions);
}

/** Accounts whose journal rule references the department (for deletion warnings). */
function cdr_department_access_dependencies(string $departmentId, array $users): array
{
    $logins = [];
    foreach ($users as $login => $user) {
        $access = is_array($user) && is_array($user['journalAccess'] ?? null) ? $user['journalAccess'] : null;
        if ($access !== null && in_array($departmentId, array_map('strval', (array) ($access['departmentIds'] ?? [])), true)) {
            $logins[] = (string) $login;
        }
    }
    return $logins;
}
