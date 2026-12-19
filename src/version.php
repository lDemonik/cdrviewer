<?php
declare(strict_types=1);

/** Single source of truth for the application version (MAJOR.MINOR.PATCH). */
function cdr_version(): string
{
    static $version;
    if ($version === null) {
        $raw = @file_get_contents(dirname(__DIR__) . '/VERSION');
        $candidate = is_string($raw) ? trim($raw) : '';
        $version = preg_match('/^\d+\.\d+\.\d+$/D', $candidate) ? $candidate : '0.0.0';
    }
    return $version;
}
