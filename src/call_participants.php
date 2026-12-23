<?php
declare(strict_types=1);

/** Normalises an internal extension value. */
function cdr_participant_extension(mixed $value): string
{
    $value = is_string($value) || is_int($value) ? trim((string) $value) : '';
    return preg_match('/^\d{2,5}$/D', $value) ? $value : '';
}

function cdr_participant_channel(string $channel): string
{
    return cdr_channel_extension($channel);
}

function cdr_participant_agent(string $agent): string
{
    $agent = trim($agent);
    if ($agent === '') {
        return '';
    }
    if (cdr_is_extension($agent)) {
        return $agent;
    }
    return cdr_channel_extension($agent);
}

/** Adds a participant to an internal temporary list. */
function cdr_participant_add(array &$list, string $extension): void
{
    $extension = cdr_participant_extension($extension);
    if ($extension !== '') {
        $list[$extension] = $extension;
    }
}

/** Finalises the confirmed participant list after CDR, CEL and queue evidence is applied. */
function cdr_participants_finalize(array &$call): void
{
    $participants = [];
    foreach ($call['_participants'] ?? [] as $extension) {
        cdr_participant_add($participants, (string) $extension);
    }
    $queue = is_array($call['queue'] ?? null) ? $call['queue'] : null;
    if ($queue !== null && ($queue['outcome'] ?? '') === 'answered') {
        cdr_participant_add($participants, cdr_participant_agent((string) ($queue['agent'] ?? '')));
    }
    if (($call['direction'] ?? '') === 'in' && ($call['status'] ?? '') !== 'ANSWERED' && $queue === null) {
        $rung = array_values(array_unique(array_filter($call['_rung'] ?? [], fn($ext) => $ext !== '')));
        // Only a single unambiguous direct destination can own a missed incoming call.
        if (count($rung) === 1) {
            cdr_participant_add($participants, (string) $rung[0]);
        }
    }
    $list = array_values($participants);
    sort($list, SORT_STRING);
    $call['participants'] = $list;
    unset($call['_participants'], $call['_rung']);
}

/** Confirms participation of one internal extension in a call. */
function cdr_call_involves(array $call, string $extension): bool
{
    return in_array($extension, $call['participants'] ?? [], true);
}
