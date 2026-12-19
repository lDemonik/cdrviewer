<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/version.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; media-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'none'");
$html = file_get_contents(dirname(__DIR__) . '/resources/dashboard.html');
if (!is_string($html)) {
    http_response_code(500);
    exit('Dashboard template is unavailable');
}
$version = htmlspecialchars(cdr_version(), ENT_QUOTES, 'UTF-8');
echo str_replace('{{APP_VERSION}}', $version, $html);
