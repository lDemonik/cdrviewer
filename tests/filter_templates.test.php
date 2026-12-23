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
    $saved = cdr_filter_template_save('op1', 'Внутренние номера', $filters, null, true);
    check($saved['name'] === 'Внутренние номера' && $saved['filters'] === $filters && $saved['canDelete'], 'Save template');
    check(is_file("$dir/filter-templates.json"), 'Templates live in the data file');
    check(($saved['isPublic'] ?? null) === true && ($saved['isOwner'] ?? null) === true, 'An explicitly public template belongs to its creator');
    $operatorList = cdr_filter_templates('op2');
    check(count($operatorList) === 1 && $operatorList[0]['id'] === $saved['id'], 'Templates are shared with signed-in operators');
    check(!$operatorList[0]['canDelete'], 'Other operators cannot delete shared templates');
    check(!cdr_filter_templates(null)[0]['canDelete'], 'Anonymous visitors see templates read-only');
    check(!cdr_filter_templates('admin')[0]['canDelete'], 'Administrator cannot delete foreign templates');
    rejects(fn() => cdr_filter_template_delete('op2', $saved['id']), 'Reject deletion by another operator');
    rejects(fn() => cdr_filter_template_delete('admin', $saved['id']), 'Reject deletion by administrator');
    cdr_filter_template_save('admin', 'Б', [], null, true);
    cdr_filter_template_save('admin', 'А', [], null, true);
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
    rejects(fn() => cdr_filter_template_save('op1', 'x', ['isPublic' => '1']), 'Visibility is not a filter');
    rejects(fn() => cdr_filter_template_save('op1', "bad\nname", []), 'Reject control characters in names');
    cdr_filter_template_delete('op1', $saved['id']);
    check(cdr_filter_templates('op2') === [], 'Template disappears for everyone after deletion');

    $owner = cdr_users()['op1']['accountId'];
    $other = cdr_users()['op2']['accountId'];
    $owned = cdr_filter_template_save('op1', 'Личный', ['src' => '1001'], $owner);
    $id = $owned['id'];
    check($owned['isPublic'] === false && $owned['isOwner'] === true && $owned['canDelete'] === true,
        'New templates are private by default');
    check(cdr_filter_templates('op1', $owner, true) === [$owned], 'Owner receives the same template on reload');
    check(cdr_filter_templates('op2', $other, true) === [] && cdr_filter_templates('op2', $other) === []
        && cdr_filter_templates(null) === [], 'A personal template is private across policies');
    $stored = cdr_json_read('filter-templates')['templates'][$id];
    check($stored['ownerId'] === $owner && $stored['isPublic'] === false
        && !array_key_exists('isOwner', $stored) && !array_key_exists('canDelete', $stored),
        'Store the owner and visibility, never the current viewer permissions');
    foreach ([true, true, false, false, true] as $isPublic) {
        cdr_filter_template_set_public('op1', $id, $isPublic, $owner);
        $stored['isPublic'] = $isPublic;
        check(cdr_json_read('filter-templates')['templates'] === [$id => $stored],
            'Setting visibility is idempotent and preserves the original id, conditions, author and creation time');
        $mine = cdr_filter_templates('op1', $owner, true);
        check(count($mine) === 1 && $mine[0]['isPublic'] === $isPublic && $mine[0]['isOwner'] && $mine[0]['canDelete'],
            'The owner retains control after each change');
        foreach ([['op2', $other], ['op1', $other], ['op1', null]] as [$login, $accountId]) {
            $visible = cdr_filter_templates($login, $accountId, true);
            check($isPublic ? count($visible) === 1 && $visible[0]['id'] === $id && $visible[0]['isPublic']
                && !$visible[0]['isOwner'] && !$visible[0]['canDelete'] : $visible === [],
                'Only published templates reach another account, even when a login is reused');
            rejects(fn() => cdr_filter_template_set_public($login, $id, !$isPublic, $accountId),
                'Neither a matching login nor a public link grants control of an account-bound template');
            rejects(fn() => cdr_filter_template_delete($login, $id, $accountId), 'Foreign account cannot delete template');
        }
    }
    foreach ([null, [], 'invalid', str_repeat('A', 32), $id . "\n", str_repeat('0', 32)] as $invalidId) {
        rejects(fn() => cdr_filter_template_set_public('op1', $invalidId, false, $owner), 'Reject invalid or missing template');
    }
    cdr_filter_template_delete('op1', $id, $owner);
    rejects(fn() => cdr_filter_template_set_public('op1', $id, true, $owner), 'Publishing cannot resurrect a deleted template');

    // Historical records must be tested without using the current writer.
    $legacyId = str_repeat('a', 32);
    $oldPrivateId = str_repeat('b', 32);
    $legacy = ['name' => 'Старый', 'filters' => ['src' => '1001', 'limit' => '500'],
        'createdBy' => 'op1', 'createdAt' => '2025-01-01T00:00:00+00:00'];
    cdr_json_write('filter-templates', ['templates' => [
        $legacyId => $legacy, $oldPrivateId => $legacy + ['ownerId' => $owner],
        str_repeat('c', 32) => $legacy + ['ownerId' => $owner, 'isPublic' => 'false'],
        str_repeat('d', 32) => $legacy + ['isPublic' => 1],
    ]]);
    $listed = cdr_filter_templates(null);
    check(count($listed) === 1 && $listed[0]['id'] === $legacyId && $listed[0]['isPublic']
        && !$listed[0]['isOwner'] && !$listed[0]['canDelete'], 'Only the legacy shared record is public in standard mode');
    check($listed[0]['filters'] === ['src' => '1001'], 'Legacy templates drop the row limit');
    check(cdr_filter_templates('op2', $other, true) === [], 'No implicit grant of old shared templates to restricted viewers');
    $mine = array_column(cdr_filter_templates('op1', $owner), null, 'id');
    check($mine[$legacyId]['isOwner'] && $mine[$legacyId]['canDelete'] && !$mine[$oldPrivateId]['isPublic'],
        'The legacy author retains control and old account-bound templates stay private');
    rejects(fn() => cdr_filter_template_set_public('op2', $legacyId, false, $other), 'Cannot change a foreign legacy template');
    rejects(fn() => cdr_filter_template_delete('op2', $legacyId, $other), 'Cannot delete a foreign legacy template');
    cdr_filter_template_set_public('op1', $legacyId, false, $owner);
    check(cdr_filter_templates(null) === [] && !in_array($legacyId, array_column(cdr_filter_templates('op1', $other), 'id'), true),
        'Revoking legacy sharing binds the template to the current account');
    cdr_filter_template_set_public('op1', $legacyId, true, $owner);
    check(array_column(cdr_filter_templates('op2', $other, true), 'id') === [$legacyId],
        'An explicit grant makes the legacy template usable by restricted viewers');
    cdr_filter_template_delete('op1', $legacyId, $owner);

    // Both visibilities use the same per-account and global limits.
    cdr_json_write('filter-templates', ['templates' => [$legacyId => $legacy]]);
    for ($i = 1; $i < 20; $i++) {
        cdr_filter_template_save('op1', "Шаблон $i", [], $owner, $i % 2 === 0);
    }
    rejects(fn() => cdr_filter_template_save('op1', 'Лишний', [], $owner, true), 'Legacy and new templates share the limit of 20');
    for ($i = 0; $i < 80; $i++) {
        $group = intdiv($i, 20) + 2;
        cdr_filter_template_save("user$group", "Шаблон $i", [], str_repeat((string) $group, 16), $i % 2 === 0);
    }
    rejects(fn() => cdr_filter_template_save('op2', 'Лишний', [], $other), 'The store cannot exceed 100 templates');
    cdr_filter_template_set_public('op1', $legacyId, false, $owner);
    cdr_filter_template_set_public('op1', $legacyId, true, $owner);
    check(count(cdr_json_read('filter-templates')['templates']) === 100, 'Changing access is allowed even at both limits');
    cdr_filter_template_delete('op1', $legacyId, $owner);
    cdr_filter_template_save('op1', 'Замена', [], $owner);
    echo "Filter template checks passed\n";
} finally {
    $files = glob("$dir/{,.}*", GLOB_BRACE) ?: [];
    foreach ($files as $file) {
        if (is_file($file)) unlink($file);
    }
    rmdir($dir);
}
