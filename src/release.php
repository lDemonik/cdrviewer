<?php
declare(strict_types=1);

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/maintenance.php';

const CDR_RELEASE_REPO = 'lDemonik/cdrviewer';
const CDR_RELEASE_CACHE_SECONDS = 600;
const CDR_RELEASE_MAX_BODY = 524288;

/** Parse a stable MAJOR.MINOR.PATCH tag (optional leading v). */
function cdr_release_valid_tag(mixed $tag): ?array
{
    if (!is_string($tag) || !preg_match('/\Av?(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\z/D', $tag)) {
        return null;
    }
    return ['tag' => $tag, 'version' => preg_replace('/^v/', '', $tag)];
}

function cdr_release_parse_tag(mixed $tag): ?string
{
    $valid = cdr_release_valid_tag($tag);
    return $valid['version'] ?? null;
}

/** Pick the highest stable semantic version from a list of tag names. */
function cdr_release_select_tag(array $names): ?array
{
    $best = null;
    foreach ($names as $name) {
        $valid = cdr_release_valid_tag($name);
        if ($valid === null) {
            continue;
        }
        if ($best === null || version_compare($valid['version'], $best['version'], '>')) {
            $best = $valid;
        }
        if (version_compare($valid['version'], $best['version'], '=') && preg_match('/^v/', $valid['tag'])) {
            $best = $valid;
        }
    }
    return $best;
}

function cdr_release_http_error(int $status): CdrMaintenanceException
{
    if ($status === 403 || $status === 429) {
        return new CdrMaintenanceException('GitHub ограничил частоту запросов или отклонил проверку. Повторите позже.', 429, 'release_rate_limit', 60);
    }
    if ($status >= 500) {
        return new CdrMaintenanceException('GitHub временно недоступен. Повторите позже.', 503, 'release_unavailable');
    }
    return new CdrMaintenanceException('Не удалось проверить обновления на GitHub.', 502, 'release_http');
}

/** Request a fixed GitHub API URL using PHP HTTPS streams or a fixed curl binary. */
function cdr_release_github_request(string $url, int $timeout = 5): array
{
    if (!str_starts_with($url, 'https://api.github.com/repos/' . CDR_RELEASE_REPO . '/')) {
        throw new CdrMaintenanceException('Некорректный адрес проверки обновлений.', 500, 'release_url');
    }
    $userAgent = 'CDRViewer/' . cdr_version();
    $headers = [
        'Accept: application/vnd.github+json',
        'User-Agent: ' . $userAgent,
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    if (filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)
        && in_array('https', stream_get_wrappers(), true)) {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET', 'timeout' => $timeout, 'ignore_errors' => true,
                'follow_location' => 0, 'max_redirects' => 0, 'header' => implode("\r\n", $headers),
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ]);
        $body = @file_get_contents($url, false, $context, 0, CDR_RELEASE_MAX_BODY + 1);
        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        if ($body === false) {
            $err = error_get_last();
            throw new CdrMaintenanceException(
                str_contains((string) ($err['message'] ?? ''), 'timed out')
                    ? 'Проверка версии заняла слишком много времени.'
                    : 'Не удалось подключиться к GitHub.',
                str_contains((string) ($err['message'] ?? ''), 'timed out') ? 504 : 503,
                'release_network'
            );
        }
        if (strlen($body) > CDR_RELEASE_MAX_BODY) {
            throw new CdrMaintenanceException('GitHub вернул слишком большой ответ.', 502, 'release_format');
        }
        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})\b/', (string) $header, $match)) {
                $status = (int) $match[1];
                break;
            }
        }
        if ($status === 0) {
            throw new CdrMaintenanceException('GitHub вернул некорректный ответ.', 502, 'release_network');
        }
        return ['status' => $status, 'body' => $body];
    }
    $curl = cdr_maintenance_find_tool(['/usr/bin/curl', '/bin/curl']);
    if ($curl === null) {
        throw new CdrMaintenanceException('На сервере недоступен HTTPS-транспорт для проверки обновлений.', 503, 'release_transport');
    }
    $args = [
        $curl, '-q', '-sS', '--proto', '=https', '--proto-redir', '=https',
        '--connect-timeout', '3', '--max-time', (string) $timeout,
        '--max-filesize', (string) CDR_RELEASE_MAX_BODY,
    ];
    foreach ($headers as $header) {
        $args[] = '-H';
        $args[] = $header;
    }
    $args[] = '-w';
    $args[] = "\n%{http_code}";
    $args[] = $url;
    $run = cdr_maintenance_run($args, ['timeout' => $timeout + 2, 'max_output' => CDR_RELEASE_MAX_BODY + 1024]);
    if ($run['timedOut'] || $run['exit'] === 28) {
        throw new CdrMaintenanceException('Проверка версии заняла слишком много времени.', 504, 'release_timeout');
    }
    if ($run['exit'] !== 0 || $run['truncated']) {
        throw new CdrMaintenanceException('Не удалось подключиться к GitHub.', 503, 'release_network');
    }
    $pos = strrpos($run['stdout'], "\n");
    if ($pos === false) {
        throw new CdrMaintenanceException('GitHub вернул некорректный ответ.', 502, 'release_network');
    }
    $status = (int) trim(substr($run['stdout'], $pos + 1));
    $body = substr($run['stdout'], 0, $pos);
    if (strlen($body) > CDR_RELEASE_MAX_BODY) {
        throw new CdrMaintenanceException('GitHub вернул слишком большой ответ.', 502, 'release_format');
    }
    return ['status' => $status, 'body' => $body];
}

function cdr_release_update_command(string $tag, ?string $appDir = null): string
{
    $valid = cdr_release_valid_tag($tag);
    if ($valid === null) {
        throw new InvalidArgumentException('Некорректный тег версии');
    }
    $appDir ??= realpath(dirname(__DIR__)) ?: dirname(__DIR__);
    if (!is_string($appDir) || !str_starts_with($appDir, '/') || preg_match('/[\x00-\x1F\x7F]/', $appDir)) {
        throw new InvalidArgumentException('Некорректный путь приложения');
    }
    $appDir = rtrim($appDir, '/');
    $archiveUrl = 'https://github.com/' . CDR_RELEASE_REPO . '/archive/refs/tags/' . rawurlencode($valid['tag']) . '.tar.gz';
    return "(\n"
        . "  set -eu\n"
        . "  umask 077\n"
        . "  dir=\$(mktemp -d /tmp/cdrviewer-update.XXXXXXXX)\n"
        . "  trap 'rm -f -- \"\$dir/cdrviewer-update.tar.gz\"; rmdir -- \"\$dir\"' EXIT\n"
        . "  curl -q -fsSL --proto '=https' --proto-redir '=https' \\\n"
        . "    --connect-timeout 10 --max-time 120 \\\n"
        . "    " . escapeshellarg($archiveUrl) . " \\\n"
        . "    -o \"\$dir/cdrviewer-update.tar.gz\"\n"
        . "  sudo bash " . escapeshellarg($appDir . '/deploy/update.sh') . " \\\n"
        . "    \"\$dir/cdrviewer-update.tar.gz\" " . escapeshellarg($appDir) . "\n"
        . ")";
}

function cdr_release_cache_path(): string
{
    return cdr_data_dir() . '/release-cache.json';
}

function cdr_release_cache_read(int $now, string $current): ?array
{
    $file = cdr_release_cache_path();
    if (!is_file($file) || is_link($file)) {
        return null;
    }
    $raw = @file_get_contents($file, false, null, 0, 262145);
    $data = is_string($raw) && strlen($raw) <= 262144 ? json_decode($raw, true, 12) : null;
    if (!is_array($data) || !is_int($data['checkedAt'] ?? null) || !is_array($data['result'] ?? null)) {
        return null;
    }
    if ($now - $data['checkedAt'] < 0 || $now - $data['checkedAt'] >= CDR_RELEASE_CACHE_SECONDS) {
        return null;
    }
    $stored = $data['result'];
    if (($stored['current'] ?? null) !== $current) {
        return null;
    }
    $checked = is_string($stored['checkedAt'] ?? null) && strtotime($stored['checkedAt']) !== false
        ? $stored['checkedAt'] : gmdate('c', $data['checkedAt']);
    if (($stored['status'] ?? '') === 'no_releases') {
        if (($stored['tag'] ?? null) !== null || ($stored['latest'] ?? null) !== null) {
            return null;
        }
        return ['current' => $current, 'latest' => null, 'tag' => null, 'source' => 'tag',
            'status' => 'no_releases', 'updateAvailable' => false, 'publishedAt' => null,
            'dateSource' => null, 'url' => null, 'command' => null, 'checkedAt' => $checked, 'cached' => true];
    }
    $valid = cdr_release_valid_tag($stored['tag'] ?? null);
    $source = $stored['source'] ?? null;
    if ($valid === null || !in_array($source, ['release', 'tag'], true)
        || ($stored['latest'] ?? null) !== $valid['version']) {
        return null;
    }
    $publishedAt = $stored['publishedAt'] ?? null;
    if ($publishedAt !== null && (!is_string($publishedAt) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $publishedAt))) {
        $publishedAt = null;
    }
    $dateSource = $publishedAt !== null ? ($stored['dateSource'] ?? ($source === 'release' ? 'release' : 'commit')) : null;
    if (!in_array($dateSource, [null, 'release', 'commit'], true)) {
        $dateSource = null;
        $publishedAt = null;
    }
    $comparison = version_compare($valid['version'], $current);
    $status = $comparison > 0 ? 'update_available' : ($comparison === 0 ? 'current' : 'ahead');
    $updateAvailable = $status === 'update_available';
    $url = $source === 'release'
        ? 'https://github.com/' . CDR_RELEASE_REPO . '/releases/tag/' . rawurlencode($valid['tag'])
        : 'https://github.com/' . CDR_RELEASE_REPO . '/tree/' . rawurlencode($valid['tag']);
    try {
        $command = $updateAvailable ? cdr_release_update_command($valid['tag']) : null;
    } catch (Throwable) {
        return null;
    }
    return ['current' => $current, 'latest' => $valid['version'], 'tag' => $valid['tag'], 'source' => $source,
        'status' => $status, 'updateAvailable' => $updateAvailable, 'publishedAt' => $publishedAt,
        'dateSource' => $dateSource, 'url' => $url, 'command' => $command,
        'checkedAt' => $checked, 'cached' => true];
}

function cdr_release_cache_write(int $now, array $result): void
{
    $dir = cdr_data_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return;
    }
    $tmp = tempnam($dir, '.release-cache-');
    if ($tmp === false) {
        return;
    }
    $body = json_encode(['checkedAt' => $now, 'result' => $result], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false || file_put_contents($tmp, $body) === false || !chmod($tmp, 0660) || !rename($tmp, $dir . '/release-cache.json')) {
        @unlink($tmp);
    }
}

function cdr_release_decode(mixed $body): mixed
{
    if (!is_string($body) || strlen($body) > CDR_RELEASE_MAX_BODY) {
        throw new CdrMaintenanceException('GitHub вернул слишком большой ответ.', 502, 'release_format');
    }
    try {
        return json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        throw new CdrMaintenanceException('GitHub вернул некорректный ответ.', 502, 'release_format');
    }
}

/**
 * Check GitHub Releases (preferred) or tags (fallback). The fetch callable
 * exists for deterministic tests and must return ['status' => int, 'body' => string].
 */
function cdr_release_check(?callable $fetch = null, ?string $current = null, ?int $now = null, bool $useCache = true): array
{
    $current ??= cdr_version();
    if (!preg_match('/^\d+\.\d+\.\d+$/D', $current) || $current === '0.0.0') {
        throw new CdrMaintenanceException('Не удалось определить установленную версию приложения.', 503, 'release_version');
    }
    $now ??= time();
    if ($useCache) {
        $cached = cdr_release_cache_read($now, $current);
        if ($cached !== null) {
            return $cached;
        }
    }
    $fetch ??= static fn(string $url): array => cdr_release_github_request($url);
    $request = static function (string $url) use ($fetch): array {
        try {
            $response = $fetch($url);
        } catch (CdrMaintenanceException $error) {
            throw $error;
        } catch (Throwable) {
            throw new CdrMaintenanceException('Не удалось подключиться к GitHub.', 503, 'release_network');
        }
        if (!is_array($response) || !is_int($response['status'] ?? null) || !is_string($response['body'] ?? null)) {
            throw new CdrMaintenanceException('GitHub вернул некорректный ответ.', 502, 'release_network');
        }
        return $response;
    };

    $releaseCandidate = null;
    $releaseResponse = $request('https://api.github.com/repos/' . CDR_RELEASE_REPO . '/releases/latest');
    if ($releaseResponse['status'] === 200) {
        $release = cdr_release_decode($releaseResponse['body']);
        if (!is_array($release) || ($release['draft'] ?? false) === true || ($release['prerelease'] ?? false) === true) {
            throw new CdrMaintenanceException('GitHub вернул некорректные данные релиза.', 502, 'release_format');
        }
        $valid = cdr_release_valid_tag($release['tag_name'] ?? null);
        if ($valid === null) {
            throw new CdrMaintenanceException('Тег последнего релиза имеет неожиданный формат.', 502, 'release_format');
        }
        $published = $release['published_at'] ?? null;
        $publishedAt = is_string($published) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $published) ? $published : null;
        $releaseCandidate = [
            'tag' => $valid['tag'], 'version' => $valid['version'], 'source' => 'release',
            'publishedAt' => $publishedAt, 'dateSource' => $publishedAt !== null ? 'release' : null,
            'url' => 'https://github.com/' . CDR_RELEASE_REPO . '/releases/tag/' . rawurlencode($valid['tag']),
        ];
    } elseif ($releaseResponse['status'] !== 404) {
        throw cdr_release_http_error($releaseResponse['status']);
    }

    $tagCandidate = null;
    $tagShas = [];
    try {
        for ($page = 1; $page <= 3; $page++) {
            $tagsResponse = $request('https://api.github.com/repos/' . CDR_RELEASE_REPO . '/tags?per_page=100&page=' . $page);
            if ($tagsResponse['status'] !== 200) {
                throw cdr_release_http_error($tagsResponse['status']);
            }
            $items = cdr_release_decode($tagsResponse['body']);
            if (!is_array($items) || !array_is_list($items)) {
                throw new CdrMaintenanceException('GitHub вернул некорректный список тегов.', 502, 'release_format');
            }
            $names = [];
            foreach ($items as $item) {
                if (is_array($item) && is_string($item['name'] ?? null)) {
                    $names[] = $item['name'];
                    $sha = $item['commit']['sha'] ?? null;
                    if (is_string($sha) && preg_match('/\A[0-9a-f]{40}\z/', $sha)) {
                        $tagShas[$item['name']] = $sha;
                    }
                }
            }
            $selected = cdr_release_select_tag($names);
            if ($selected !== null && ($tagCandidate === null || version_compare($selected['version'], $tagCandidate['version'], '>'))) {
                $tagCandidate = ['tag' => $selected['tag'], 'version' => $selected['version'], 'source' => 'tag',
                    'publishedAt' => null, 'dateSource' => null,
                    'url' => 'https://github.com/' . CDR_RELEASE_REPO . '/tree/' . rawurlencode($selected['tag'])];
            }
            if (count($items) < 100) {
                break;
            }
        }
    } catch (CdrMaintenanceException $error) {
        if ($releaseCandidate === null) {
            throw $error;
        }
    }

    $latest = $releaseCandidate;
    if ($tagCandidate !== null && ($latest === null || version_compare($tagCandidate['version'], $latest['version'], '>'))) {
        $latest = $tagCandidate;
    }
    if ($latest !== null && $latest['source'] === 'tag' && $latest['publishedAt'] === null) {
        $sha = $tagShas[$latest['tag']] ?? null;
        if ($sha !== null) {
            try {
                $commitResponse = $request('https://api.github.com/repos/' . CDR_RELEASE_REPO . '/git/commits/' . rawurlencode($sha));
                if ($commitResponse['status'] === 200) {
                    $commit = cdr_release_decode($commitResponse['body']);
                    $date = is_array($commit) ? ($commit['committer']['date'] ?? null) : null;
                    if (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}/', $date)) {
                        $latest['publishedAt'] = $date;
                        $latest['dateSource'] = 'commit';
                    }
                }
            } catch (Throwable) {
                // Commit date is supplementary; version information remains valid without it.
            }
        }
    }

    if ($latest === null) {
        $result = [
            'current' => $current, 'latest' => null, 'tag' => null, 'source' => 'tag',
            'status' => 'no_releases', 'updateAvailable' => false, 'publishedAt' => null,
            'dateSource' => null, 'url' => null, 'command' => null,
            'checkedAt' => gmdate('c', $now), 'cached' => false,
        ];
    } else {
        $comparison = version_compare($latest['version'], $current);
        $status = $comparison > 0 ? 'update_available' : ($comparison === 0 ? 'current' : 'ahead');
        $updateAvailable = $status === 'update_available';
        $result = [
            'current' => $current, 'latest' => $latest['version'], 'tag' => $latest['tag'], 'source' => $latest['source'],
            'status' => $status, 'updateAvailable' => $updateAvailable, 'publishedAt' => $latest['publishedAt'],
            'dateSource' => $latest['dateSource'], 'url' => $latest['url'],
            'command' => $updateAvailable ? cdr_release_update_command($latest['tag']) : null,
            'checkedAt' => gmdate('c', $now), 'cached' => false,
        ];
    }
    if ($useCache) {
        cdr_release_cache_write($now, $result);
    }
    return $result;
}
