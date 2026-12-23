<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';
require __DIR__ . '/fixtures/cabinet.php';

function template_list(?string $login): array
{
    $result = cabinet_request(200, $login, null, query: ['templates' => '1']);
    check(is_array($result['templates'] ?? null) && array_is_list($result['templates']), 'GET returns a list of templates');
    foreach ($result['templates'] as $item) {
        check(is_bool($item['isOwner'] ?? null) && is_bool($item['isPublic'] ?? null)
            && $item['canDelete'] === $item['isOwner'] && !array_key_exists('ownerId', $item)
            && !array_key_exists('accountId', $item), 'Viewer permissions are explicit; internal account ids stay private');
    }
    return array_column($result['templates'], null, 'id');
}

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/auth.php";
    $all = cdr_journal_access_all();
    $limited = ['mode' => 'own'] + cdr_journal_access_none();
    $users = [];
    foreach (['admin' => $all, 'author' => $all, 'reader' => $limited, 'full' => $all,
        'noextras' => ['mode' => 'all'] + cdr_journal_access_none(), 'denied' => cdr_journal_access_none()] as $login => $access) {
        $users[$login] = ['name' => $login, 'extension' => $login === 'reader' ? '1101' : '',
            'role' => $login === 'admin' ? 'admin' : 'operator', 'hash' => 'fixture-secret', 'token' => 'fixture-secret',
            'accountId' => cdr_account_id_new(), 'journalRevision' => 1, 'journalAccess' => $access];
    }
    $store = ['journalPolicy' => ['version' => 1, 'mode' => 'personal', 'revision' => 1], 'users' => $users];
    cdr_json_write('operators', $store);
    cabinet_request(401, null, null, query: ['templates' => '1']);
    cabinet_request(403, 'denied', null, query: ['templates' => '1']);
    $save = ['action' => 'saveFilterTemplate', 'name' => 'Входящие', 'filters' => ['dst' => '1101']];
    cabinet_request(403, 'denied', $save);
    $mine = cabinet_request(200, 'author', $save)['template'];
    $id = $mine['id'];
    check(($mine['isPublic'] ?? null) === false && ($mine['isOwner'] ?? null) === true && $mine['canDelete'] === true
        && $mine['createdBy'] === 'author' && $mine['filters'] === $save['filters']
        && !array_key_exists('ownerId', $mine) && !array_key_exists('accountId', $mine),
        'Old save clients get a private template without internal identifiers');
    check(template_list('author')[$id] === $mine, 'The same owner projection is returned by save and list');
    foreach (['admin', 'reader', 'full'] as $login) {
        check(template_list($login) === [], 'Neither administrative nor journal-wide access reveals private templates');
    }

    $set = ['action' => 'setFilterTemplatePublic', 'id' => $id];
    $publish = $set + ['isPublic' => true];
    $revoke = $set + ['isPublic' => false];
    $delete = ['action' => 'deleteFilterTemplate', 'id' => $id];
    $initial = cdr_json_read('filter-templates');
    cabinet_request(401, null, $publish);
    cabinet_request(403, 'denied', $publish);
    cabinet_request(403, 'denied', $delete);
    foreach (['HTTP_X_CSRF_TOKEN' => 'wrong', 'HTTP_ORIGIN' => 'https://other.invalid',
        'HTTP_X_CDRVIEWER' => '', 'CONTENT_TYPE' => 'text/plain'] as $header => $value) {
        cabinet_request(403, 'author', $publish, [$header => $value]);
    }
    cabinet_request(400, 'author', $set);
    foreach ([null, 1, 'false', []] as $bad) {
        cabinet_request(400, 'author', $set + ['isPublic' => $bad]);
        cabinet_request(400, 'author', $save + ['isPublic' => $bad]);
    }
    cabinet_request(400, 'reader', $publish + ['ownerId' => $users['author']['accountId']]);
    cabinet_request(422, 'author', ['id' => 'bad-id'] + $publish);
    cabinet_request(422, 'author', ['id' => str_repeat('0', 32)] + $publish);
    cabinet_request(422, 'reader', $publish);
    check(cdr_json_read('filter-templates') === $initial, 'Invalid requests cannot change visibility or create another template');

    foreach ([true, false, true] as $isPublic) {
        $result = cabinet_request(200, 'author', $isPublic ? $publish : $revoke);
        check($result['id'] === $id && $result['isPublic'] === $isPublic && !array_diff(array_keys($result), ['id', 'isPublic']),
            'Setting visibility acknowledges the id and requested state');
        check(template_list('author')[$id]['isPublic'] === $isPublic, 'The author can observe every state');
        foreach (['reader', 'full', 'admin'] as $login) {
            $templates = template_list($login);
            check($isPublic ? isset($templates[$id]) && $templates[$id]['isPublic'] && !$templates[$id]['isOwner']
                && $templates[$id]['filters'] === $mine['filters'] : $templates === [],
                'Grant, revoke and regrant take effect on the next GET for all eligible readers');
        }
    }
    foreach (['reader', 'admin'] as $login) {
        cabinet_request(422, $login, $revoke);
        cabinet_request(422, $login, $delete);
    }
    check(template_list('author')[$id]['isPublic'], 'Unauthorized actions leave the grant in place');
    $readerId = cabinet_request(200, 'reader', $save + ['isPublic' => false])['template']['id'];
    check(!isset(template_list('author')[$readerId]), 'A restricted operator also starts with a private template');
    cabinet_request(200, 'reader', ['id' => $readerId] + $publish);
    check(template_list('author')[$readerId]['isPublic'], 'A restricted operator can publish permitted conditions');
    cabinet_request(200, 'reader', ['id' => $readerId] + $revoke);
    cabinet_request(200, 'reader', ['id' => $readerId] + $delete);

    $sensitive = [];
    foreach ([['userfield' => 'Только для читателей комментариев'], ['sort_field' => 'comment'], ['recorded' => '1']] as $filters) {
        $input = ['filters' => $filters, 'isPublic' => true] + $save;
        $published = cabinet_request(200, 'author', $input)['template'];
        check($published['isPublic'] && $published['isOwner'], 'The owner may explicitly publish when saving');
        $sensitive[] = $published['id'];
        foreach (['reader', 'noextras'] as $login) {
            cabinet_request(403, $login, $input);
        }
    }
    foreach (['reader', 'noextras'] as $login) {
        cabinet_request(403, $login, ['filters' => ['recorded' => ' 1 ']] + $save);
        check(array_keys(template_list($login)) === [$id],
            'Comment text, comment sorting and recordings are hidden according to flags even with all calls');
    }
    check(count(template_list('full')) === 4, 'Eligible viewers still receive the three restricted and one simple template');
    $store['users']['author']['journalAccess'] = $users['noextras']['journalAccess'];
    cdr_json_write('operators', $store);
    check(array_keys(template_list('author')) === [$id], 'Changed rights also filter the author’s own templates');
    $hiddenId = $sensitive[0];
    $revoked = cabinet_request(200, 'author', ['id' => $hiddenId] + $revoke);
    check($revoked['isPublic'] === false && !array_diff(array_keys($revoked), ['id', 'isPublic']),
        'An author with reduced permissions can revoke by id without receiving protected conditions');
    cabinet_request(403, 'author', ['id' => $hiddenId] + $publish);
    check(!isset(template_list('full')[$hiddenId]), 'A restricted author cannot republish forbidden conditions');

    $store['users']['author'] = $users['author'];
    $store['journalPolicy'] = ['version' => 1, 'mode' => 'standard', 'revision' => 2];
    cdr_json_write('operators', $store);
    $guest = template_list(null);
    check(isset($guest[$id]) && !$guest[$id]['isOwner'] && !isset($guest[$hiddenId]),
        'Guests of an open journal can read public templates only');
    cabinet_request(200, 'author', $revoke);
    check(!isset(template_list(null)[$id]), 'Revoking after a policy switch also removes guest access');
    $standard = cabinet_request(200, 'author', $save)['template'];
    check(!$standard['isPublic'] && !isset(template_list('full')[$standard['id']])
        && cdr_json_read('filter-templates')['templates'][$standard['id']]['ownerId'] === $users['author']['accountId'],
        'Standard-mode saves also use the authenticated account id and start private');
    cabinet_request(200, 'author', $delete);
    check(!isset(template_list('author')[$id]), 'The original account can delete a template across policies');
    $store['users']['author']['accountId'] = cdr_account_id_new();
    cdr_json_write('operators', $store);
    check(!isset(template_list('author')[$standard['id']]), 'Recreating an account never transfers its private templates');
    cabinet_request(422, 'author', ['id' => $standard['id']] + $publish);
    cabinet_request(422, 'author', ['id' => $standard['id']] + $delete);
    unset($store['users']['reader']['accountId']);
    cdr_json_write('operators', $store);
    $oldAccountTemplate = cabinet_request(200, 'reader', $save)['template'];
    $assigned = cdr_users()['reader']['accountId'] ?? '';
    check($assigned !== '' && cdr_json_read('filter-templates')['templates'][$oldAccountTemplate['id']]['ownerId'] === $assigned
        && template_list('reader')[$oldAccountTemplate['id']]['isOwner'], 'Older accounts get a stable id before saving a private template');
    cdr_json_write('access', ['sections' => ['calls' => true]]);
    cabinet_request(401, null, null, query: ['templates' => '1']);
}, true);
