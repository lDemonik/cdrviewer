<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/filter_templates.php';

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
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($message);
}

$dir = sys_get_temp_dir() . '/cdr-templates-' . bin2hex(random_bytes(4));
mkdir($dir, 0700);
putenv("CDRVIEWER_DATA_DIR=$dir");
try {
    cdr_setup_admin('admin-password');
    cdr_user_save(['create' => true, 'login' => 'op1', 'name' => 'Оператор 1', 'password' => 'operator-password'], null);
    cdr_user_save(['create' => true, 'login' => 'op2', 'name' => 'Оператор 2', 'password' => 'operator-password'], null);

    $filters = ['src' => '1001, 1003', 'src_mod' => 'exact', 'src_neg' => '1', 'mode' => 'any', 'from_time' => '08:00',
        'recorded' => '1', 'sort_field' => 'duration', 'sort_order' => 'asc'];
    $saved = cdr_filter_template_save('op1', 'Внутренние номера', $filters);
    check($saved['name'] === 'Внутренние номера' && $saved['filters'] === $filters && $saved['canDelete'], 'Save template');
    check(is_file("$dir/filter-templates.json"), 'Templates live in the data file');
    $operatorList = cdr_filter_templates('op2');
    check(count($operatorList) === 1 && $operatorList[0]['id'] === $saved['id'], 'Templates are shared with signed-in operators');
    check(!$operatorList[0]['canDelete'], 'Other operators cannot delete shared templates');
    check(!cdr_filter_templates(null)[0]['canDelete'], 'Anonymous visitors see templates read-only');
    check(!cdr_filter_templates('admin')[0]['canDelete'], 'Administrator cannot delete foreign templates');
    rejects(fn() => cdr_filter_template_delete('op2', $saved['id']), 'Reject deletion by another operator');
    rejects(fn() => cdr_filter_template_delete('admin', $saved['id']), 'Reject deletion by administrator');
    cdr_filter_template_save('admin', 'Б', []);
    cdr_filter_template_save('admin', 'А', []);
    check(array_map(fn($t) => $t['createdBy'] . '/' . $t['name'], cdr_filter_templates(null))
        === ['admin/А', 'admin/Б', 'op1/Внутренние номера'], 'Templates sorted by owner, then name');
    foreach (cdr_filter_templates('admin') as $t) {
        if ($t['createdBy'] === 'admin') cdr_filter_template_delete('admin', $t['id']);
    }
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['unexpected' => 'value']), 'Reject unsupported filter names');
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['src_mod' => 'regex']), 'Reject unsupported match modes');
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['src' => '_1[abc]']), 'Reject invalid Asterisk masks');
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['from_time' => '24:00']), 'Reject invalid time');
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['recorded' => 'yes']), 'Reject invalid recorded flag');
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['limit' => '100']), 'The removed row limit is not saved');
    $legacy = cdr_filter_template_save('op1', 'Старый', ['src' => '1001']);
    $store = json_decode(file_get_contents("$dir/filter-templates.json"), true);
    $store['templates'][$legacy['id']]['filters']['limit'] = '500';
    file_put_contents("$dir/filter-templates.json", json_encode($store, JSON_UNESCAPED_UNICODE));
    $listed = array_values(array_filter(cdr_filter_templates('op1'), fn($item) => $item['id'] === $legacy['id']));
    check(count($listed) === 1 && $listed[0]['filters'] === ['src' => '1001'], 'Legacy templates drop the row limit');
    cdr_filter_template_delete('op1', $legacy['id']);
    rejects(fn() => cdr_filter_template_save('op1', "bad\nname", []), 'Reject control characters in names');

    $owned = cdr_filter_template_save('op1', 'Личный', ['src' => '1001'], 'aaaaaaaaaaaaaaaa');
    check(count(array_filter(cdr_filter_templates('op1', 'aaaaaaaaaaaaaaaa'), fn($t) => $t['id'] === $owned['id'])) === 1,
        'Template owner sees a personal template');
    check(!array_filter(cdr_filter_templates('op2', 'bbbbbbbbbbbbbbbb', true), fn($t) => $t['id'] === $owned['id']),
        'Another account with the same role cannot see a foreign personal template');
    rejects(fn() => cdr_filter_template_delete('op2', $owned['id'], 'bbbbbbbbbbbbbbbb'), 'Foreign account cannot delete personal template');
    cdr_filter_template_delete('op1', $owned['id'], 'aaaaaaaaaaaaaaaa');

    cdr_filter_template_delete('op1', $saved['id']);
    check(cdr_filter_templates('op2') === [], 'Template disappears for everyone after deletion');
    echo "Filter template checks passed\n";
} finally {
    $files = glob("$dir/{,.}*", GLOB_BRACE) ?: [];
    foreach ($files as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($dir);
}
