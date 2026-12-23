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
    $extension = cdr_channel_extension($agent);
    if ($extension !== '') return $extension;
    if (preg_match('~^(?:PJSIP|SIP|IAX2|Local)/(\d{2,5})(?:[-@/]|$)~i', $agent, $match)) {
        return $match[1];
    }
    return '';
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
        foreach (($queue['agents'] ?? []) as $agent) {
            cdr_participant_add($participants, cdr_participant_agent((string) $agent));
        }
        cdr_participant_add($participants, cdr_participant_agent((string) ($queue['agent'] ?? '')));
    }
    if (($call['direction'] ?? '') === 'in' && ($call['status'] ?? '') !== 'ANSWERED' && $queue === null) {
        $rung = array_values(array_unique(array_filter($call['_rung'] ?? [], fn($ext) => $ext !== '')));
        $automation = (string) ($call['lastapp'] ?? '');
        // Only a single unambiguous direct destination of a real Dial can own a missed incoming call.
        if (count($rung) === 1 && !preg_match('/queue|ring|ivr|background|playback|voicemail|confirm/i', $automation)) {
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
