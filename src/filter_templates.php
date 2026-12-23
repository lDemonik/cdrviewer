<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/cdr.php';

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

/** Templates with an ownerId belong to that account; legacy templates stay shared. */
function cdr_filter_templates(?string $login, ?string $ownerId = null, bool $personalLimited = false): array
{
    $stored = cdr_json_read('filter-templates')['templates'] ?? [];
    if (!is_array($stored)) {
        throw new RuntimeException('Invalid filter templates store');
    }
    $items = [];
    foreach ($stored as $id => $template) {
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id) || !is_array($template)
            || !is_string($template['name'] ?? null) || !is_string($template['createdBy'] ?? null)
            || !is_string($template['createdAt'] ?? null) || !is_array($template['filters'] ?? null)) {
            continue;
        }
        $templateOwner = is_string($template['ownerId'] ?? null) ? $template['ownerId'] : '';
        if ($templateOwner !== '') {
            if ($ownerId === null || $ownerId === '' || $templateOwner !== $ownerId) continue;
        } elseif ($personalLimited) {
            continue;
        }
        try {
            // The CDR row limit no longer exists; older templates stay usable without it.
            $filters = cdr_filter_template_filters(array_diff_key($template['filters'], ['limit' => true]));
        } catch (DomainException) {
            continue;
        }
        $canDelete = $login !== null && ($templateOwner !== '' ? $templateOwner === $ownerId : $template['createdBy'] === $login);
        $items[] = ['id' => $id, 'name' => $template['name'], 'filters' => $filters,
            'createdBy' => $template['createdBy'], 'createdAt' => $template['createdAt'],
            'canDelete' => $canDelete];
    }
    usort($items, static fn($a, $b) => [$a['createdBy'], $a['name']] <=> [$b['createdBy'], $b['name']]);
    return $items;
}

function cdr_filter_template_save(string $login, mixed $name, mixed $filters, ?string $ownerId = null): array
{
    if (!is_string($name) || !preg_match('/^[^\x00-\x1F\x7F]{1,60}$/uD', trim($name)) || strlen($name) > 180) {
        throw new DomainException('Название шаблона должно содержать от 1 до 60 символов');
    }
    $name = trim($name);
    $filters = cdr_filter_template_filters($filters);
    $id = bin2hex(random_bytes(16));
    $template = ['name' => $name, 'filters' => $filters, 'createdBy' => $login, 'createdAt' => gmdate('c')];
    if ($ownerId !== null && $ownerId !== '') $template['ownerId'] = $ownerId;
    cdr_locked('filter-templates', function () use ($login, $id, $template, $ownerId) {
        $stored = cdr_json_read('filter-templates');
        $templates = $stored['templates'] ?? [];
        if (!is_array($templates)) {
            throw new RuntimeException('Invalid filter templates store');
        }
        $owned = count(array_filter($templates, static function ($item) use ($login, $ownerId) {
            if (!is_array($item)) return false;
            $owner = is_string($item['ownerId'] ?? null) ? $item['ownerId'] : '';
            return $owner !== '' && $ownerId !== null ? $owner === $ownerId : ($item['createdBy'] ?? null) === $login;
        }));
        if (count($templates) >= 100 || $owned >= 20) {
            throw new DomainException('Достигнут лимит сохранённых шаблонов');
        }
        $templates[$id] = $template;
        cdr_json_write('filter-templates', ['templates' => $templates]);
    });
    return ['id' => $id, ...$template, 'canDelete' => true];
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
        $owner = is_string($templates[$id]['ownerId'] ?? null) ? $templates[$id]['ownerId'] : '';
        $allowed = $owner !== '' ? ($ownerId !== null && $ownerId !== '' && $owner === $ownerId)
            : (($templates[$id]['createdBy'] ?? null) === $login);
        if (!$allowed) {
            throw new DomainException('Удалить шаблон может только его автор');
        }
        unset($templates[$id]);
        cdr_json_write('filter-templates', ['templates' => $templates]);
    });
}
