<?php
declare(strict_types=1);

/**
 * Personal access rules for the calls journal. These helpers are deliberately
 * pure: they validate stored/admin input and evaluate a computed scope, but do
 * not read sessions, AMI or the database.
 */
const CDR_JOURNAL_MODES = [
    'none' => 'Нет доступа',
    'own' => 'Только свои звонки',
    'all' => 'Все звонки',
    'departments' => 'Выбранные отделы',
    'masks' => 'По маске номеров',
    'combined' => 'Отделы и маски',
];

const CDR_JOURNAL_FLAGS = ['canListen', 'canDownload', 'canReadComments', 'canEditComments', 'canExport'];

function cdr_journal_access_none(): array
{
    return ['mode' => 'none', 'departmentIds' => [], 'includeChildren' => true, 'masks' => [],
        'canListen' => false, 'canDownload' => false, 'canReadComments' => false,
        'canEditComments' => false, 'canExport' => false];
}

function cdr_journal_access_all(): array
{
    return ['mode' => 'all', 'departmentIds' => [], 'includeChildren' => true, 'masks' => [],
        'canListen' => true, 'canDownload' => true, 'canReadComments' => true,
        'canEditComments' => true, 'canExport' => true];
}

/** Reads a list written either as a JSON array or as a JSON_FORCE_OBJECT numeric map. */
function cdr_journal_list(mixed $value): ?array
{
    if (!is_array($value)) {
        return null;
    }
    $result = [];
    $expected = 0;
    foreach ($value as $key => $item) {
        if ($key !== $expected) {
            return null;
        }
        $result[] = $item;
        $expected++;
    }
    return $result;
}

/** Parses, validates and normalises a comma/space separated list of extension masks. */
function cdr_journal_masks_normalize(mixed $input): array
{
    if ($input === null || $input === '') {
        return [];
    }
    if (is_string($input)) {
        $parts = preg_split('/[\s,;]+/u', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    } elseif (is_array($input)) {
        $list = cdr_journal_list($input);
        if ($list === null) {
            throw new DomainException('Некорректный список масок');
        }
        $parts = [];
        foreach ($list as $item) {
            if (!is_string($item)) {
                throw new DomainException('Маска номера должна быть строкой');
            }
            $parts[] = $item;
        }
    } else {
        throw new DomainException('Некорректный список масок');
    }
    if (count($parts) > 20) {
        throw new DomainException('Не больше 20 масок номеров');
    }
    $masks = [];
    foreach ($parts as $part) {
        $mask = strtoupper(trim((string) $part));
        if ($mask === '') {
            continue;
        }
        if (str_starts_with($mask, '_')) {
            $mask = substr($mask, 1);
        }
        if ($mask === '*' || $mask === '') {
            throw new DomainException('Маска не может состоять только из «*»');
        }
        $valid = str_ends_with($mask, '*')
            ? (bool) preg_match('/^\d{1,4}\*$/D', $mask)
            : (bool) preg_match('/^[0-9X]{2,5}$/D', $mask);
        if (!$valid) {
            throw new DomainException('Маска «' . $part . '»: укажите номер, шаблон вида 11XX или префикс 11*');
        }
        if (!in_array($mask, $masks, true)) {
            $masks[] = $mask;
        }
    }
    return $masks;
}

function cdr_journal_mask_matches(string $mask, string $extension): bool
{
    if (!preg_match('/^\d{2,5}$/D', $extension)) {
        return false;
    }
    if (str_ends_with($mask, '*')) {
        $prefix = substr($mask, 0, -1);
        return $prefix !== '' && str_starts_with($extension, $prefix);
    }
    if (strlen($mask) !== strlen($extension)) {
        return false;
    }
    for ($i = 0, $length = strlen($mask); $i < $length; $i++) {
        if ($mask[$i] !== 'X' && $mask[$i] !== $extension[$i]) {
            return false;
        }
    }
    return true;
}

function cdr_journal_access_flags(array $input): array
{
    $flags = [];
    foreach (CDR_JOURNAL_FLAGS as $flag) {
        $value = $input[$flag] ?? false;
        if (!is_bool($value)) {
            throw new DomainException('Некорректное разрешение действия');
        }
        $flags[$flag] = $value;
    }
    return $flags;
}

function cdr_journal_access_validate_flags(array $access): void
{
    if (!empty($access['canDownload']) && empty($access['canListen'])) {
        throw new DomainException('Скачивание записей требует разрешения на прослушивание');
    }
    if (!empty($access['canEditComments']) && empty($access['canReadComments'])) {
        throw new DomainException('Изменение комментариев требует разрешения на чтение');
    }
}

/** Strict normalisation for administrator input and stored records. */
function cdr_journal_access_normalize(mixed $input, string $extension, array $departmentIds = [],
    bool $fromStore = false): array
{
    if (!is_array($input)) {
        throw new DomainException('Некорректные настройки доступа к журналу');
    }
    $allowed = ['mode', 'departmentIds', 'includeChildren', 'masks', ...CDR_JOURNAL_FLAGS];
    foreach (array_keys($input) as $key) {
        if (!is_string($key) || !in_array($key, $allowed, true)) {
            throw new DomainException('Неизвестное поле доступа к журналу');
        }
    }
    $mode = $input['mode'] ?? 'none';
    if (!is_string($mode) || !isset(CDR_JOURNAL_MODES[$mode])) {
        throw new DomainException('Неизвестный режим доступа к журналу');
    }
    $includeChildren = array_key_exists('includeChildren', $input) ? $input['includeChildren'] : true;
    if (!is_bool($includeChildren)) {
        throw new DomainException('Некорректное значение вложенных отделов');
    }
    $departments = [];
    $rawDepartments = $input['departmentIds'] ?? [];
    if ($rawDepartments === null) {
        $rawDepartments = [];
    }
    $list = cdr_journal_list($rawDepartments);
    if ($list === null) {
        throw new DomainException('Некорректный список отделов');
    }
    if (count($list) > 100) {
        throw new DomainException('Слишком много отделов');
    }
    foreach ($list as $id) {
        $id = is_string($id) || is_int($id) ? trim((string) $id) : '';
        if (!preg_match('/^[a-z0-9]{8,40}$/D', $id)) {
            throw new DomainException('Некорректный отдел');
        }
        if (!$fromStore && !in_array($id, $departmentIds, true)) {
            throw new DomainException('Отдел не найден');
        }
        if (!in_array($id, $departments, true)) {
            $departments[] = $id;
        }
    }
    $masks = cdr_journal_masks_normalize($input['masks'] ?? []);
    $flags = cdr_journal_access_flags($input);
    $access = ['mode' => $mode, 'departmentIds' => [], 'includeChildren' => $includeChildren,
        'masks' => [], ...$flags];
    if ($mode === 'own') {
        if (!preg_match('/^\d{2,5}$/D', $extension)) {
            throw new DomainException('Для доступа «Только свои» привяжите внутренний номер');
        }
    } elseif ($mode === 'departments') {
        if (!$departments) {
            throw new DomainException('Выберите хотя бы один отдел');
        }
        $access['departmentIds'] = $departments;
    } elseif ($mode === 'masks') {
        if (!$masks) {
            throw new DomainException('Укажите хотя бы одну маску номера');
        }
        $access['masks'] = $masks;
    } elseif ($mode === 'combined') {
        if (!$departments || !$masks) {
            throw new DomainException('Для режима «Отделы и маски» выберите отдел и укажите маску');
        }
        $access['departmentIds'] = $departments;
        $access['masks'] = $masks;
    }
    if ($mode === 'none') {
        foreach (CDR_JOURNAL_FLAGS as $flag) {
            $access[$flag] = false;
        }
    }
    cdr_journal_access_validate_flags($access);
    return $access;
}

/** Parses a stored rule; corrupt records fail closed to "none". */
function cdr_journal_access_parse(mixed $stored, string $extension): array
{
    if ($stored === null) {
        return ['ok' => true, 'access' => cdr_journal_access_none(), 'error' => ''];
    }
    try {
        $access = cdr_journal_access_normalize($stored, $extension, [], true);
        return ['ok' => true, 'access' => $access, 'error' => ''];
    } catch (DomainException $error) {
        return ['ok' => false, 'access' => cdr_journal_access_none(), 'error' => $error->getMessage()];
    }
}

function cdr_journal_access_label(array $access, array $departments = []): string
{
    $mode = (string) ($access['mode'] ?? 'none');
    if ($mode === 'own') {
        return CDR_JOURNAL_MODES['own'];
    }
    if ($mode === 'departments' || $mode === 'combined') {
        $names = [];
        $byId = [];
        foreach ($departments as $item) {
            $byId[(string) ($item['id'] ?? '')] = (string) ($item['name'] ?? '');
        }
        foreach ($access['departmentIds'] ?? [] as $id) {
            $id = (string) $id;
            $names[] = $byId[$id] ?? 'удалённый отдел';
        }
        $text = 'Отделы: ' . implode(', ', $names);
        if ($mode === 'combined') {
            $text .= '; маски: ' . implode(', ', $access['masks'] ?? []);
        }
        return $text;
    }
    if ($mode === 'masks') {
        return 'Маски: ' . implode(', ', $access['masks'] ?? []);
    }
    return CDR_JOURNAL_MODES[$mode] ?? 'Ошибка настройки';
}

function cdr_journal_scope_all(): array
{
    return ['policyMode' => 'standard', 'mode' => 'all', 'isAdmin' => false, 'isAll' => true, 'isDenied' => false,
        'extensionSet' => [], 'masks' => [], 'ownExtension' => '', 'canListen' => true, 'canDownload' => true,
        'canReadComments' => true, 'canEditComments' => true, 'canExport' => true, 'revision' => 'all', 'error' => ''];
}

function cdr_journal_scope_none(string $policyMode = 'personal', string $error = ''): array
{
    return ['policyMode' => $policyMode, 'mode' => 'none', 'isAdmin' => false, 'isAll' => false, 'isDenied' => true,
        'extensionSet' => [], 'masks' => [], 'ownExtension' => '', 'canListen' => false, 'canDownload' => false,
        'canReadComments' => false, 'canEditComments' => false, 'canExport' => false, 'revision' => 'none', 'error' => $error];
}

function cdr_scope_allows_extension(array $scope, string $extension): bool
{
    if (!empty($scope['isAll'])) {
        return true;
    }
    if (!empty($scope['isDenied']) || !preg_match('/^\d{2,5}$/D', $extension)) {
        return false;
    }
    if (isset($scope['extensionSet']['ext:' . $extension])) {
        return true;
    }
    foreach ($scope['masks'] ?? [] as $mask) {
        if (cdr_journal_mask_matches((string) $mask, $extension)) {
            return true;
        }
    }
    return false;
}

function cdr_scope_allows_participants(array $scope, array $participants): bool
{
    if (!empty($scope['isAll'])) {
        return true;
    }
    if (!empty($scope['isDenied'])) {
        return false;
    }
    foreach ($participants as $extension) {
        if (cdr_scope_allows_extension($scope, (string) $extension)) {
            return true;
        }
    }
    return false;
}

function cdr_scope_allows_action(array $scope, string $action): bool
{
    $key = match ($action) {
        'listen' => 'canListen', 'download' => 'canDownload', 'readComments' => 'canReadComments',
        'editComments' => 'canEditComments', 'export' => 'canExport', default => '',
    };
    return $key !== '' && !empty($scope[$key]);
}

function cdr_scope_public(array $scope): array
{
    return ['policyMode' => (string) ($scope['policyMode'] ?? 'standard'),
        'mode' => (string) ($scope['mode'] ?? 'none'),
        'isAdmin' => !empty($scope['isAdmin']), 'canView' => !in_array(($scope['mode'] ?? 'none'), ['none'], true),
        'canListen' => !empty($scope['canListen']), 'canDownload' => !empty($scope['canDownload']),
        'canReadComments' => !empty($scope['canReadComments']), 'canEditComments' => !empty($scope['canEditComments']),
        'canExport' => !empty($scope['canExport']), 'revision' => (string) ($scope['revision'] ?? '')];
}
