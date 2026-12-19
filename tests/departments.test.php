<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/departments.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$dir = sys_get_temp_dir() . '/cdr-departments-' . bin2hex(random_bytes(6));
mkdir($dir);
putenv("CDRVIEWER_DATA_DIR=$dir");
ini_set('error_log', "$dir/php-errors.log");

// A missing store means no departments and every number unassigned.
$attached = cdr_extensions_departments([
    ['extension' => '1001', 'name' => 'Анна · демо'],
    ['extension' => '2000', 'name' => 'Пётр · демо'],
]);
check(array_column($attached, 'departmentId', 'extension') === ['1001' => '', '2000' => ''],
    'A missing store leaves every number without a department');

// Create a root department, then a child and a sibling.
$root = cdr_department_save(['name' => '  Продажи  ']);
check(is_string($root['id']) && preg_match('/^[a-z0-9]{8,40}$/', $root['id'])
    && $root['name'] === 'Продажи' && $root['parent'] === '', 'A root department is created with a clean name');
$child = cdr_department_save(['name' => 'Розница', 'parent' => $root['id']]);
check($child['parent'] === $root['id'], 'A child department keeps its parent id');
$sibling = cdr_department_save(['name' => 'Опт', 'parent' => $root['id']]);
check($sibling['parent'] === $root['id'], 'A second child goes under the same parent');

$departments = cdr_departments();
$byId = array_column($departments, null, 'id');
check(count($departments) === 3 && $byId[$root['id']]['parent'] === '' && $byId[$child['id']]['parent'] === $root['id'],
    'The store lists every department with name and parent');

// Manual assignment, then clearing it.
cdr_department_assign('1001', $child['id'], ['1001', '2000']);
$attached = cdr_extensions_departments([['extension' => '1001', 'name' => 'Анна · демо'], ['extension' => '2000', 'name' => 'Пётр · демо']]);
check(array_column($attached, 'departmentId', 'extension') === ['1001' => $child['id'], '2000' => ''],
    'A number is attached to the manually chosen department');

cdr_department_assign('1001', '', ['1001', '2000']);
check(cdr_extensions_departments([['extension' => '1001', 'name' => 'Анна · демо']])[0]['departmentId'] === '',
    'An empty department clears the assignment');

// Assignments to an unknown department or non-PJSIP number are rejected.
$bad = false;
try {
    cdr_department_assign('1001', 'missing-id', ['1001']);
} catch (DomainException) {
    $bad = true;
}
check($bad, 'Assigning an unknown department is rejected');
$bad = false;
try {
    cdr_department_assign('trunk', $child['id'], ['1001']);
} catch (DomainException) {
    $bad = true;
}
check($bad, 'Assigning a number absent from the PJSIP snapshot is rejected');

// Renaming keeps the department where it is; reparenting moves a node to the root.
$renamed = cdr_department_save(['id' => $child['id'], 'name' => 'Розничные продажи', 'parent' => $root['id']]);
check($renamed['name'] === 'Розничные продажи' && $renamed['parent'] === $root['id'],
    'Renaming keeps the parent');
$moved = cdr_department_save(['id' => $sibling['id'], 'name' => 'Опт', 'parent' => '']);
check($moved['parent'] === '', 'Reparenting to the root clears the parent');

// Moving a node inside its own child must fail (cycle).
$bad = false;
try {
    cdr_department_save(['id' => $root['id'], 'name' => 'Продажи', 'parent' => $child['id']]);
} catch (DomainException) {
    $bad = true;
}
check($bad, 'Moving a node inside its own child is rejected');

// Deleting a department with children is rejected.
$bad = false;
try {
    cdr_department_delete($root['id']);
} catch (DomainException) {
    $bad = true;
}
check($bad, 'A department with children cannot be deleted');

// Deleting a leaf clears the assignments pointing at it.
cdr_department_assign('1001', $child['id'], ['1001', '2000']);
cdr_department_delete($child['id']);
check(!in_array($child['id'], array_column(cdr_departments(), 'id'), true),
    'A leaf department is removed');
check(cdr_extensions_departments([['extension' => '1001', 'name' => 'Анна · демо']])[0]['departmentId'] === '',
    'Deleting a department unassigns its members');

// Numeric JSON keys become integers in PHP; they must survive normalisation as strings.
file_put_contents("$dir/departments.json", json_encode([
    'departments' => ['12345678' => ['name' => 'Числовой', 'parent' => '']],
    'assignments' => ['1001' => '12345678'],
], JSON_FORCE_OBJECT));
$numeric = cdr_departments();
check(count($numeric) === 1 && $numeric[0]['id'] === '12345678', 'A numeric department id stays a string');
check(cdr_extensions_departments([['extension' => '1001', 'name' => 'Анна · демо']])[0]['departmentId'] === '12345678',
    'Assignments to a numeric-id department still resolve');

// A numeric parent id in JSON becomes an integer too; it must not silently turn into a root.
file_put_contents("$dir/departments.json", json_encode([
    'departments' => ['12345678' => ['name' => 'Родитель', 'parent' => ''],
        'd1234567890abcdef' => ['name' => 'Потомок', 'parent' => 12345678]],
    'assignments' => [],
], JSON_FORCE_OBJECT));
$byId = array_column(cdr_departments(), null, 'id');
check($byId['d1234567890abcdef']['parent'] === '12345678', 'A numeric parent id keeps its link');

// The legacy flat format {extension: "Department"} is migrated on the next save instead of being lost.
file_put_contents("$dir/departments.json", json_encode(['1001' => 'Продажи', ' 1002 ' => 'Продажи', '2000' => 'Опт'], JSON_FORCE_OBJECT));
$legacy = cdr_departments();
check(count($legacy) === 2, 'Legacy departments are shown in the new tree');
$legacyByName = array_column($legacy, null, 'name');
$legacyAttached = array_column(cdr_extensions_departments([
    ['extension' => '1001', 'name' => 'Анна · демо'], ['extension' => '1002', 'name' => 'Игорь · демо'], ['extension' => '2000', 'name' => 'Пётр · демо'],
]), 'departmentId', 'extension');
check($legacyAttached['1001'] === $legacyByName['Продажи']['id']
    && $legacyAttached['1002'] === $legacyByName['Продажи']['id']
    && $legacyAttached['2000'] === $legacyByName['Опт']['id'], 'Legacy assignments are preserved');
cdr_department_save(['name' => 'Новый']);
$migrated = json_decode(file_get_contents("$dir/departments.json"), true);
check(is_array($migrated['departments'] ?? null) && is_array($migrated['assignments'] ?? null)
    && count($migrated['departments']) === 3 && $migrated['assignments']['1001'] === $legacyByName['Продажи']['id']
    && $migrated['assignments']['1002'] === $legacyByName['Продажи']['id']
    && $migrated['assignments']['2000'] === $legacyByName['Опт']['id'], 'First save migrates the legacy store without losing assignments');

// An invalid legacy record must block the migration instead of being silently dropped.
file_put_contents("$dir/departments.json", json_encode(['1001' => 'Продажи', '1002' => str_repeat('Д', 81)], JSON_FORCE_OBJECT));
$before = file_get_contents("$dir/departments.json");
$rejected = false;
try {
    cdr_department_save(['name' => 'Новый отдел']);
} catch (DomainException) {
    $rejected = true;
}
check($rejected, 'Legacy migration with an invalid record is rejected');
check(file_get_contents("$dir/departments.json") === $before, 'Invalid legacy store is left intact');

// Duplicate legacy keys after trim() are also rejected by a write.
file_put_contents("$dir/departments.json", '{"1001":"Продажи"," 1001 ":"Опт"}');
$before = file_get_contents("$dir/departments.json");
$rejected = false;
try {
    cdr_department_save(['name' => 'Новый отдел']);
} catch (DomainException) {
    $rejected = true;
}
check($rejected, 'Duplicate legacy keys after trim are rejected');
check(file_get_contents("$dir/departments.json") === $before, 'Duplicate legacy store is left intact');

// A cycle must be rejected before normalisation could drop one of its links.
file_put_contents("$dir/departments.json", json_encode([
    'departments' => [
        'daaaaaaaa' => ['name' => 'A', 'parent' => 'dbbbbbbbb'],
        'dbbbbbbbb' => ['name' => 'B', 'parent' => 'daaaaaaaa'],
    ],
    'assignments' => [],
], JSON_FORCE_OBJECT));
$before = file_get_contents("$dir/departments.json");
$rejected = false;
try {
    cdr_department_save(['name' => 'Новый отдел']);
} catch (DomainException) {
    $rejected = true;
}
check($rejected, 'A parent cycle is rejected on write');
check(file_get_contents("$dir/departments.json") === $before, 'A cyclic store is left intact');

// Two keys that become the same id after trim() must not merge silently.
file_put_contents("$dir/departments.json", '{"departments":{" 12345678 ":{"name":"A","parent":""},"12345678":{"name":"B","parent":""}},"assignments":{}}');
$before = file_get_contents("$dir/departments.json");
$rejected = false;
try {
    cdr_department_save(['name' => 'Новый отдел']);
} catch (DomainException) {
    $rejected = true;
}
check($rejected, 'Duplicate department ids after trimming are rejected');
check(file_get_contents("$dir/departments.json") === $before, 'A store with duplicate ids is left intact');

// A broken file logs and yields an empty tree instead of hiding the book.
file_put_contents("$dir/departments.json", '{broken');
check(cdr_departments() === [], 'A broken store yields no departments');
$log = @file_get_contents("$dir/php-errors.log");
check(strpos($log, 'cdrviewer departments') !== false, 'The broken store is logged');

// Writes must refuse to replace a broken store with an empty tree plus one new department.
$before = file_get_contents("$dir/departments.json");
$rejected = false;
try {
    cdr_department_save(['name' => 'Новый отдел']);
} catch (DomainException) {
    $rejected = true;
}
check($rejected, 'A write to a broken departments store is rejected');
check(file_get_contents("$dir/departments.json") === $before, 'A broken departments store is left intact');

// Valid JSON with the wrong structure is also refused instead of being overwritten.
file_put_contents("$dir/departments.json", json_encode([
    'departments' => 'bad',
    'assignments' => ['1001' => '12345678'],
], JSON_FORCE_OBJECT));
$before = file_get_contents("$dir/departments.json");
$rejected = false;
try {
    cdr_department_save(['name' => 'Новый отдел']);
} catch (DomainException) {
    $rejected = true;
}
check($rejected, 'A structurally invalid departments store is rejected on write');
check(file_get_contents("$dir/departments.json") === $before, 'A structurally invalid store is left intact');

foreach (glob("$dir/{,.}*", GLOB_BRACE) ?: [] as $file) {
    if (is_file($file)) unlink($file);
}
rmdir($dir);
echo "Department checks passed\n";
