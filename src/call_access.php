<?php
declare(strict_types=1);

require_once __DIR__ . '/journal_access.php';
require_once __DIR__ . '/call_participants.php';

/** Full access bypasses call filtering; all other scopes require a confirmed participant. */
function cdr_call_allowed(array $scope, array $call): bool
{
    if (!empty($scope['isAll'])) {
        return true;
    }
    return cdr_scope_allows_participants($scope, $call['participants'] ?? []);
}

/** A simple direct internal conversation has no hidden third parties or transfer chain. */
function cdr_call_simple_internal(array $call): bool
{
    return ($call['direction'] ?? '') === 'internal'
        && empty($call['queue']) && (int) ($call['transfers'] ?? 0) === 0
        && count($call['participants'] ?? []) <= 2;
}

/** True when every internal participant of a complex call is inside the allowed scope. */
function cdr_call_all_participants_allowed(array $scope, array $call): bool
{
    if (!empty($scope['isAll'])) {
        return true;
    }
    $participants = $call['participants'] ?? [];
    if (!$participants) {
        return false;
    }
    if (cdr_call_simple_internal($call)) {
        return cdr_call_allowed($scope, $call);
    }
    foreach ($participants as $extension) {
        if (!cdr_scope_allows_extension($scope, (string) $extension)) {
            return false;
        }
    }
    return true;
}

/** Removes internal data and fields the scope is not allowed to read. */
function cdr_call_project(array $scope, array $call): array
{
    $shared = !cdr_call_all_participants_allowed($scope, $call);
    unset($call['_participants'], $call['_rung'], $call['participants']);
    if (empty($scope['canReadComments']) || $shared) {
        $call['comment'] = '';
    }
    if (empty($scope['canListen']) || $shared) {
        $call['recording'] = false;
        $call['recordingId'] = null;
    }
    return $call;
}

/** Rejects searches that could reveal hidden comments or recordings. */
function cdr_call_query_validate(array $query, array $scope): void
{
    if (empty($scope['canReadComments'])) {
        foreach (['userfield', 'userfield_neg', 'userfield_mod'] as $key) {
            if (trim((string) ($query[$key] ?? '')) !== '') {
                throw new DomainException('Поиск по комментариям недоступен');
            }
        }
        if (($query['sort'] ?? '') === 'comment') {
            throw new DomainException('Сортировка по комментариям недоступна');
        }
    }
    if (empty($scope['canListen']) && ($query['recorded'] ?? '') === '1') {
        throw new DomainException('Фильтр по записям недоступен');
    }
}

/** Loads the full CDR group that contains one row id and enriches it for access checks. */
function cdr_call_group_by_row(PDO $pdo, int $rowId, bool $forUpdate = false): ?array
{
    $find = $pdo->prepare('SELECT * FROM cdr WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''));
    $find->execute([$rowId]);
    $row = $find->fetch();
    if (!$row) {
        return null;
    }
    if ($row['linkedid'] !== '') {
        $where = 'linkedid = ?';
        $params = [(string) $row['linkedid']];
        $key = (string) $row['linkedid'];
    } elseif ($row['uniqueid'] !== '') {
        $where = "linkedid = '' AND uniqueid = ?";
        $params = [(string) $row['uniqueid']];
        $key = (string) $row['uniqueid'];
    } else {
        $where = 'id = ?';
        $params = [(int) $row['id']];
        $key = 'cdr-' . (int) $row['id'];
    }
    $statement = $pdo->prepare("SELECT * FROM cdr WHERE $where ORDER BY calldate, id" . ($forUpdate ? ' FOR UPDATE' : ''));
    $statement->execute($params);
    $legs = $statement->fetchAll();
    if (!$legs) {
        return null;
    }
    $calls = [cdr_call($key, $legs)];
    cdr_enrich_calls($calls);
    return ['call' => $calls[0], 'legs' => $legs, 'key' => $key, 'where' => $where, 'params' => $params];
}

/** Keeps only queue members allowed by the scope; partial queue totals are not disclosed. */
function cdr_scope_filter_queues(array $queues, array $scope, array $always = []): array
{
    if (!empty($scope['isAll']) || !empty($scope['isAdmin'])) return $queues;
    $result = [];
    foreach ($queues as $queue) {
        $partial = false;
        $members = [];
        foreach ($queue['members'] ?? [] as $member) {
            $extension = (string) ($member['extension'] ?? '');
            $allowed = in_array($extension, $always, true) || cdr_scope_allows_extension($scope, $extension);
            if ($allowed) {
                $members[] = $member;
            } else {
                $partial = true;
            }
        }
        if (!$members) continue;
        $queue['members'] = $members;
        if ($partial) {
            foreach (['waiting', 'completed', 'abandoned'] as $key) {
                if (array_key_exists($key, $queue)) $queue[$key] = null;
            }
        }
        $result[] = $queue;
    }
    return $result;
}
