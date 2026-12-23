<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cdr.php';

class CdrFilterTemplateForbiddenException extends DomainException
{
}

/** Validate the fixed set of controls accepted by the journal filter form. */
function cdr_filter_template_filters(mixed $input): array
{
    if (!is_array($input) || count($input) > 40) {
        throw new DomainException('Некорректные условия шаблона');
    }
    $textFields = ['src', 'clid', 'dst', 'channel', 'dstchannel', 'dcontext', 'accountcode', 'userfield'];
    $allowed = ['mode', 'from_time', 'to_time', 'sort_field', 'sort_order', 'recorded'];
    foreach ($textFields as $field) {
        $allowed[] = $field;
        $allowed[] = $field . '_neg';
        $allowed[] = $field . '_mod';
    }
    foreach (['billsec', 'duration'] as $field) {
        $allowed[] = $field . '_min';
        $allowed[] = $field . '_max';
    }
    foreach (['result'] as $field) {
        $allowed[] = $field;
        $allowed[] = $field . '_neg';
    }

    $result = [];
    foreach ($input as $key => $raw) {
        if (!is_string($key) || !in_array($key, $allowed, true) || !is_string($raw) || strlen($raw) > 400) {
            throw new DomainException('Некорректные условия шаблона');
        }
        $value = trim($raw);
        if ($value === '') {
            continue;
        }
        if (in_array($key, $textFields, true)) {
            $max = in_array($key, ['src', 'dst'], true) ? 200 : 80;
            if (!preg_match('/^[^\x00-\x1F\x7F]{1,' . $max . '}$/uD', $value)) {
                throw new DomainException('Слишком длинное или некорректное значение фильтра');
            }
        } elseif (str_ends_with($key, '_neg') || $key === 'recorded') {
            if ($value !== '1') {
                throw new DomainException('Некорректный переключатель фильтра');
            }
        } elseif (str_ends_with($key, '_mod')) {
            if (!in_array($value, ['begins', 'contains', 'ends', 'exact'], true)) {
                throw new DomainException('Некорректное условие фильтра');
            }
        } elseif ($key === 'mode') {
            if (!in_array($value, ['all', 'any'], true)) {
                throw new DomainException('Некорректный режим поиска');
            }
        } elseif (in_array($key, ['from_time', 'to_time'], true)) {
            if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $value)) {
                throw new DomainException('Некорректное время');
            }
        } elseif (preg_match('/^(billsec|duration)_(min|max)$/D', $key)) {
            if (!ctype_digit($value) || strlen($value) > 7) {
                throw new DomainException('Некорректная длительность');
            }
        } elseif ($key === 'result') {
            if (!in_array($value, CDR_RESULTS, true)) {
                throw new DomainException('Некорректный статус');
            }
        } elseif ($key === 'sort_field') {
            if (!in_array($value, ['date', 'channel', 'src', 'clid', 'dst', 'dstchannel', 'comment', 'duration', 'total', 'status'], true)) {
                throw new DomainException('Некорректная сортировка');
            }
        } elseif ($key === 'sort_order') {
            if (!in_array($value, ['asc', 'desc'], true)) {
                throw new DomainException('Некорректный порядок сортировки');
            }
        }
        $result[$key] = $value;
    }
    foreach ($textFields as $field) {
        if (!isset($result[$field])) {
            unset($result[$field . '_neg'], $result[$field . '_mod']);
        }
    }
    foreach (['result'] as $field) {
        if (!isset($result[$field])) {
            unset($result[$field . '_neg']);
        }
    }
    $query = $result;
    unset($query['from_time'], $query['to_time'], $query['sort_field'], $query['sort_order']);
    try {
        cdr_filters($query);
    } catch (InvalidArgumentException $error) {
        throw new DomainException($error->getMessage());
    }
    return $result;
}

/** Checks that template conditions stay inside the viewer journal permissions. */
function cdr_filter_template_scope_allowed(array $filters, ?array $scope): bool
{
    if ($scope === null) return true;
    $query = $filters;
    if (array_key_exists('sort_field', $query)) {
        $query['sort'] = $query['sort_field'];
        unset($query['sort_field']);
    }
    unset($query['sort_order']);
    try {
        cdr_call_query_validate($query, $scope);
        return true;
    } catch (DomainException) {
        return false;
    }
}

/** Returns null for malformed stored records. */
function cdr_filter_template_parse(string $id, mixed $template): ?array
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $id) || !is_array($template)
        || !is_string($template['name'] ?? null) || !is_string($template['createdBy'] ?? null)
        || !is_string($template['createdAt'] ?? null) || !is_array($template['filters'] ?? null)) {
        return null;
    }
    try {
        $filters = cdr_filter_template_filters(array_diff_key($template['filters'], ['limit' => true]));
    } catch (DomainException) {
        return null;
    }
    return ['id' => $id, 'name' => $template['name'], 'filters' => $filters,
        'createdBy' => $template['createdBy'], 'createdAt' => $template['createdAt'],
        'template' => $template];
}

function cdr_filter_template_project(array $parsed, ?string $login, ?string $ownerId): array
{
    $template = $parsed['template'];
    $templateOwner = is_string($template['ownerId'] ?? null) ? $template['ownerId'] : '';
    $explicit = array_key_exists('isPublic', $template);
    $isPublic = $explicit ? (($template['isPublic'] ?? null) === true) : ($templateOwner === '');
    $isOwner = $templateOwner !== ''
        ? ($ownerId !== null && $ownerId !== '' && hash_equals($templateOwner, $ownerId))
        : ($login !== null && $parsed['createdBy'] === $login);
    return ['id' => $parsed['id'], 'name' => $parsed['name'], 'filters' => $parsed['filters'],
        'createdBy' => $parsed['createdBy'], 'createdAt' => $parsed['createdAt'],
        'isPublic' => $isPublic, 'isOwner' => $isOwner, 'canDelete' => $isOwner,
        '_templateOwner' => $templateOwner, '_explicit' => $explicit];
}

function cdr_filter_template_public(array $projected): array
{
    unset($projected['_templateOwner'], $projected['_explicit']);
    return $projected;
}

/** Templates are visible to their account owner or when explicitly public. */
function cdr_filter_templates(?string $login, ?string $ownerId = null, bool $personalLimited = false): array
{
    $stored = cdr_json_read('filter-templates')['templates'] ?? [];
    if (!is_array($stored)) {
        throw new RuntimeException('Invalid filter templates store');
    }
    $items = [];
    foreach ($stored as $id => $template) {
        $parsed = cdr_filter_template_parse((string) $id, $template);
        if ($parsed === null) continue;
        $projected = cdr_filter_template_project($parsed, $login, $ownerId);
        $isOwner = $projected['isOwner'];
        $isPublic = $projected['isPublic'];
        $templateOwner = $projected['_templateOwner'];
        $explicit = $projected['_explicit'];
        if ($templateOwner !== '') {
            if (!$isOwner && !$isPublic) continue;
        } elseif (!$isOwner) {
            if (!$isPublic || ($personalLimited && !$explicit)) continue;
        }
        $items[] = cdr_filter_template_public($projected);
    }
    usort($items, static fn($a, $b) => [$a['createdBy'], $a['name']] <=> [$b['createdBy'], $b['name']]);
    return $items;
}

function cdr_filter_template_save(string $login, mixed $name, mixed $filters, ?string $ownerId = null, bool $isPublic = false): array
{
    if (!is_string($name) || !preg_match('/^[^\x00-\x1F\x7F]{1,60}$/uD', trim($name)) || strlen($name) > 180) {
        throw new DomainException('Название шаблона должно содержать от 1 до 60 символов');
    }
    $name = trim($name);
    $filters = cdr_filter_template_filters($filters);
    $id = bin2hex(random_bytes(16));
    $template = ['name' => $name, 'filters' => $filters, 'createdBy' => $login, 'createdAt' => gmdate('c'),
        'isPublic' => $isPublic];
    if ($ownerId !== null && $ownerId !== '') $template['ownerId'] = $ownerId;
    cdr_locked('filter-templates', function () use ($login, $id, $template, $ownerId) {
        $stored = cdr_json_read('filter-templates');
        $templates = $stored['templates'] ?? [];
        if (!is_array($templates)) {
            throw new RuntimeException('Invalid filter templates store');
        }
        $owned = 0;
        foreach ($templates as $item) {
            if (!is_array($item)) continue;
            $owner = is_string($item['ownerId'] ?? null) ? $item['ownerId'] : '';
            if ($owner !== '' && $ownerId !== null && $ownerId !== '') {
                if ($owner === $ownerId) $owned++;
            } elseif ($owner === '' && ($item['createdBy'] ?? null) === $login) {
                $owned++;
            }
        }
        if (count($templates) >= 100 || $owned >= 20) {
            throw new DomainException('Достигнут лимит сохранённых шаблонов');
        }
        $templates[$id] = $template;
        cdr_json_write('filter-templates', ['templates' => $templates]);
    });
    $parsed = cdr_filter_template_parse($id, $template);
    if ($parsed === null) throw new RuntimeException('Invalid filter template');
    return cdr_filter_template_public(cdr_filter_template_project($parsed, $login, $ownerId));
}

function cdr_filter_template_owner_check(array $template, string $login, ?string $ownerId): string
{
    $templateOwner = is_string($template['ownerId'] ?? null) ? $template['ownerId'] : '';
    if ($templateOwner !== '') {
        if ($ownerId === null || $ownerId === '' || !hash_equals($templateOwner, $ownerId)) {
            throw new DomainException('Шаблон не найден');
        }
        return $templateOwner;
    }
    if (($template['createdBy'] ?? null) !== $login) {
        throw new DomainException('Шаблон не найден');
    }
    return $ownerId !== null ? $ownerId : '';
}

function cdr_filter_template_set_public(string $login, mixed $id, bool $isPublic, ?string $ownerId = null, ?array $scope = null): void
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new DomainException('Шаблон не найден');
    }
    cdr_locked('filter-templates', function () use ($login, $id, $isPublic, $ownerId, $scope) {
        $stored = cdr_json_read('filter-templates');
        $templates = $stored['templates'] ?? [];
        if (!is_array($templates) || !isset($templates[$id]) || !is_array($templates[$id])) {
            throw new DomainException('Шаблон не найден');
        }
        $template = $templates[$id];
        $boundOwner = cdr_filter_template_owner_check($template, $login, $ownerId);
        $parsed = cdr_filter_template_parse($id, $template);
        if ($parsed === null) throw new DomainException('Шаблон не найден');
        if ($isPublic && !cdr_filter_template_scope_allowed($parsed['filters'], $scope)) {
            throw new CdrFilterTemplateForbiddenException('Условия шаблона недоступны для вашего доступа');
        }
        if ($boundOwner !== '') $template['ownerId'] = $boundOwner;
        $template['isPublic'] = $isPublic;
        $templates[$id] = $template;
        cdr_json_write('filter-templates', ['templates' => $templates]);
    });
}

function cdr_filter_template_delete(string $login, mixed $id, ?string $ownerId = null): void
{
    if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
        throw new DomainException('Шаблон не найден');
    }
    cdr_locked('filter-templates', function () use ($login, $id, $ownerId) {
        $stored = cdr_json_read('filter-templates');
        $templates = $stored['templates'] ?? [];
        if (!is_array($templates) || !isset($templates[$id]) || !is_array($templates[$id])) {
            throw new DomainException('Шаблон не найден');
        }
        cdr_filter_template_owner_check($templates[$id], $login, $ownerId);
        unset($templates[$id]);
        cdr_json_write('filter-templates', ['templates' => $templates]);
    });
}
