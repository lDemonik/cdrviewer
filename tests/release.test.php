<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/maintenance.php';

const REPO_URL = 'https://api.github.com/repos/lDemonik/cdrviewer/';

function response(int $status, mixed $payload): array
{
    return ['status' => $status, 'body' => json_encode($payload, JSON_THROW_ON_ERROR)];
}

// No default transport: even cache-hit tests supply a callable and count requests.
function releases(array $responses, ?string $commit = null): array
{
    $urls = [];
    $fetch = static function (string $url) use (&$urls, &$responses): array {
        $urls[] = $url;
        $next = array_shift($responses);
        if ($next instanceof Throwable) throw $next;
        return $next;
    };
    $expected = [REPO_URL . 'releases/latest'];
    $pages = count($responses) - 1 - (int) ($commit !== null);
    for ($i = 1; $i <= $pages; $i++) $expected[] = REPO_URL . "tags?per_page=100&page=$i";
    if ($commit !== null) $expected[] = REPO_URL . "git/commits/$commit";
    try {
        return cdr_release_check($fetch, '1.9.9', 1700000000, false);
    } finally {
        check($urls === $expected, 'Only the expected GitHub API URLs were requested');
    }
}

maintenance_fixture(function (string $root, string $app): void {
    require "$app/src/release.php";
    foreach (['0.0.0', '1.2.3', 'v1.2.3', 'v999999999.0.1'] as $tag) {
        $version = ltrim($tag, 'v');
        check(cdr_release_valid_tag($tag) === ['tag' => $tag, 'version' => $version]
            && cdr_release_parse_tag($tag) === $version, "Parse $tag");
    }
    foreach ([null, [], 123, '', 'main', 'v', 'V1.2.3', 'v01.2.3', '1.2.03', '1.2', '1.2.3.4', ' 1.2.3',
        '1.2.3-rc.2', 'v1.2.3+build', '1.2.3;echo fixture-secret', "1.2.3\n", '1.2.3/../main', '1000000000.2.3'] as $tag) {
        check(cdr_release_valid_tag($tag) === null && cdr_release_parse_tag($tag) === null, 'Reject invalid tag');
        if (is_string($tag)) invalid_argument(fn() => cdr_release_update_command($tag), 'Reject unsafe command tag');
    }
    check(cdr_release_select_tag(['2.9.2', '9.0.0-rc', '2.10.0', 'v2.10.0', '2.10.0', null])
        === ['tag' => 'v2.10.0', 'version' => '2.10.0'], 'Numeric precedence, prefer v on ties');
    check(cdr_release_select_tag(['main', false, 'v2.0.0-beta']) === null, 'No stable tag');

    foreach (['/opt/cdrviewer', "/opt/O'Brien project; \$HOME"] as $path) {
        $command = cdr_release_update_command('v2.10.0', $path . '/');
        check(str_contains($command, 'set -eu') && str_contains($command, 'umask 077')
            && str_contains($command, '$(mktemp -d ') && str_contains($command, 'trap ') && str_contains($command, ' EXIT'),
            'Private temporary directory and cleanup');
        check(!str_contains($command, 'main') && str_contains($command, 'curl -q -fsSL')
            && str_contains($command, "'https://github.com/lDemonik/cdrviewer/archive/refs/tags/v2.10.0.tar.gz'"),
            'Pinned release archive, never a branch');
        $flat = preg_replace('/ *\\\\\n\s*/', ' ', $command);
        check(str_contains($flat, 'sudo bash ' . escapeshellarg("$path/deploy/update.sh")
            . ' "$dir/cdrviewer-update.tar.gz" ' . escapeshellarg($path) . "\n)"), 'Quoted script and exactly two arguments');
    }
    foreach (['relative', "/opt/\nunsafe", "/opt/\0bad"] as $path) {
        invalid_argument(fn() => cdr_release_update_command('1.2.3', $path), 'Reject invalid application path');
    }
    foreach (['v1.10.0' => 'update_available', '1.9.9' => 'current', 'v1.9.8' => 'ahead'] as $tag => $status) {
        $published = '2026-12-20T01:02:03Z';
        $result = releases([
            response(200, ['tag_name' => $tag, 'published_at' => $published, 'html_url' => 'untrusted']),
            response(200, [['name' => '1.0.0'], ['name' => $tag, 'commit' => ['sha' => str_repeat('a', 40)]]]),
        ]);
        $update = $status === 'update_available';
        check($result['status'] === $status && $result['updateAvailable'] === $update
            && $result['latest'] === ltrim($tag, 'v') && $result['current'] === '1.9.9' && $result['tag'] === $tag, $status);
        check($result['source'] === 'release' && $result['dateSource'] === 'release'
            && $result['publishedAt'] === $published && !$result['cached']
            && $result['checkedAt'] === gmdate('c', 1700000000)
            && $result['url'] === "https://github.com/lDemonik/cdrviewer/releases/tag/$tag", 'Release metadata');
        check($result['command'] === ($update ? cdr_release_update_command($tag, $app) : null), "Command for $status");
    }

    $missing = response(404, []);
    $release = response(200, ['tag_name' => 'v1.9.9', 'published_at' => $published]);
    $sha = str_repeat('a0b1', 10);
    $tagPage = response(200, [
        ['name' => 'v9.0.0-beta', 'commit' => ['sha' => str_repeat('b', 40)]],
        ['name' => 'v1.10.0', 'commit' => ['sha' => $sha, 'url' => 'https://other.invalid']],
        ['name' => '1.9.8', 'commit' => ['sha' => str_repeat('c', 40)]],
    ]);
    $date = '2026-12-21T02:03:04Z';
    $commit = response(200, ['committer' => ['date' => $date], 'author' => ['date' => $published]]);
    $winner = releases([$release, $tagPage, $commit], $sha);
    check($winner['tag'] === 'v1.10.0' && $winner['latest'] === '1.10.0' && $winner['source'] === 'tag'
        && $winner['status'] === 'update_available' && $winner['updateAvailable']
        && $winner['url'] === 'https://github.com/lDemonik/cdrviewer/tree/v1.10.0'
        && $winner['command'] === cdr_release_update_command('v1.10.0'), 'Newer stable tag wins over release');
    check($winner['dateSource'] === 'commit' && $winner['publishedAt'] === $date, 'Use the winning tag committer date');
    foreach ([response(429, []), response(503, []), ['status' => 200, 'body' => '{broken'],
        response(200, ['committer' => ['date' => 'invalid']]), new RuntimeException('fixture-secret')] as $failure) {
        $undated = releases([$release, $tagPage, $failure], $sha);
        check($undated === array_replace($winner, ['dateSource' => null, 'publishedAt' => null]),
            'Supplementary failure must not discard the tag or borrow the release date');
    }
    $unsafe = releases([$missing, response(200, [['name' => 'v1.10.0', 'commit' => ['sha' => '../fixture-secret']]])]);
    check($unsafe['tag'] === 'v1.10.0' && $unsafe['dateSource'] === null && $unsafe['publishedAt'] === null,
        'Malformed commit SHA is never requested');
    foreach ([response(429, []), response(500, []), new RuntimeException('fixture-secret'), response(200, ['error' => 'bad'])] as $failure) {
        $fallback = releases([$release, $failure]);
        check($fallback['source'] === 'release' && $fallback['tag'] === 'v1.9.9' && $fallback['status'] === 'current'
            && $fallback['dateSource'] === 'release' && $fallback['publishedAt'] === $published && $fallback['command'] === null,
            'Keep the release if the tags endpoint fails');
    }
    $fullPage = array_fill(0, 100, ['name' => 'v1.2.3']);
    $tags = releases([$missing, response(200, $fullPage), response(200, [['name' => 'v3.0.0'], ...array_slice($fullPage, 1)]),
        response(200, [['name' => 'v8.0.0-beta'], ['name' => '3.10.1'], ['name' => 'v3.9.9'], ...array_slice($fullPage, 3)])]);
    check($tags['source'] === 'tag' && $tags['latest'] === '3.10.1' && $tags['status'] === 'update_available'
        && $tags['url'] === 'https://github.com/lDemonik/cdrviewer/tree/3.10.1'
        && $tags['command'] === cdr_release_update_command('3.10.1'), 'Maximum stable tag across at most three pages');
    foreach ([[], [['name' => 'v1.2.3-rc'], ['name' => 'main'], ['name' => 1]]] as $items) {
        $none = releases([$missing, response(200, $items)]);
        check($none['status'] === 'no_releases' && !$none['updateAvailable'] && $none['latest'] === null
            && $none['tag'] === null && $none['url'] === null && $none['command'] === null
            && $none['dateSource'] === null && $none['publishedAt'] === null, 'No stable releases');
    }
    foreach ([403, 429] as $status) {
        maintenance_error(fn() => releases([response($status, 'fixture-secret')]), 429, 'release_rate_limit', 60);
    }
    maintenance_error(fn() => releases([$missing, response(429, [])]), 429, 'release_rate_limit', 60);
    maintenance_error(fn() => releases([response(500, [])]), 503, 'release_unavailable');
    maintenance_error(fn() => releases([$missing, response(502, [])]), 503, 'release_unavailable');
    maintenance_error(fn() => releases([response(301, [])]), 502, 'release_http');
    foreach (['{fixture-secret', 'null', '{"tag_name":"unstable"}', '{"tag_name":"v1.0.0","draft":true}',
        '{"tag_name":"1.0.0","prerelease":true}', '{"tag_name":"1.0.0"}' . str_repeat(' ', 524288)] as $body) {
        maintenance_error(fn() => releases([['status' => 200, 'body' => $body]]), 502, 'release_format');
    }
    maintenance_error(fn() => releases([$missing, response(200, ['error' => 'fixture-secret'])]), 502, 'release_format');
    maintenance_error(fn() => releases([['status' => '200', 'body' => '']]), 502, 'release_network');
    maintenance_error(fn() => cdr_release_check(fn() => throw new RuntimeException('fixture-secret'), '1.0.0'),
        503, 'release_network');
    maintenance_error(fn() => cdr_release_check(fn() => throw new CdrMaintenanceException('Timeout', 504, 'release_timeout'), '1.0.0'),
        504, 'release_timeout');
    foreach (['0.0.0', 'v1.2.3', 'bad'] as $current) {
        maintenance_error(fn() => cdr_release_check(fn() => throw new LogicException('unexpected fetch'), $current), 503, 'release_version');
    }

    $file = "$root/data/release-cache.json";
    check(!file_exists($file), 'Failures and explicitly uncached responses are not stored');
    $calls = 0;
    $urls = [];
    $fetch = static function (string $url) use (&$calls, &$urls): array {
        $urls[] = $url;
        if ($url === REPO_URL . 'tags?per_page=100&page=1') return response(200, []);
        return response(200, ['tag_name' => 'v2.0.' . ++$calls]);
    };
    $first = cdr_release_check($fetch, '1.0.0', 1000);
    check(is_file($file) && !$first['cached'] && $calls === 1, 'Create cache on success');
    $hit = cdr_release_check($fetch, '1.0.0', 1599);
    check($hit === array_replace($first, ['cached' => true]), 'Return original check time');
    check($calls === 1 && !cdr_release_check($fetch, '1.0.0', 1600)['cached'] && $calls === 2, 'Expires at 600 seconds');
    check(!cdr_release_check($fetch, '1.0.1', 1601)['cached'] && $calls === 3, 'Cache tied to installed version');
    check(!cdr_release_check($fetch, '1.0.1', 1600)['cached'] && $calls === 4, 'Reject future cache timestamps');
    file_put_contents($file, '{broken');
    check(!cdr_release_check($fetch, '1.0.1', 1602)['cached'] && $calls === 5, 'Recover from malformed cache');
    rename($file, "$file.saved");
    symlink("$file.saved", $file);
    check(!cdr_release_check($fetch, '1.0.1', 1603)['cached'] && $calls === 6 && !is_link($file), 'Ignore symlinked cache');
    check(cdr_release_check($fetch, '1.0.1', 1604, false)['latest'] === '2.0.7'
        && cdr_release_check($fetch, '1.0.1', 1604)['latest'] === '2.0.6', 'Bypass does not overwrite the cache');

    // Derived fields are untrusted, even in a structurally valid cache.
    $poison = ['command' => 'fixture-secret', 'url' => 'https://other.invalid', 'status' => 'ahead', 'updateAvailable' => false];
    cdr_release_cache_write(1700000000, array_replace($winner, $poison));
    $clean = cdr_release_check($fetch, '1.9.9', 1700000001);
    check($clean === array_replace($winner, ['cached' => true]) && $calls === 7,
        'Regenerate URL, command and status from validated tag metadata; retain commit date');
    cdr_release_cache_write(1700000000, array_replace($fallback, $poison, ['status' => 'update_available', 'updateAvailable' => true]));
    check(cdr_release_check($fetch, '1.9.9', 1700000001) === array_replace($fallback, ['cached' => true]),
        'Tampered cache cannot offer a command for the installed version');
    cdr_release_cache_write(1700000000, array_replace($none, ['command' => 'fixture-secret', 'url' => 'https://other.invalid']));
    check(cdr_release_check($fetch, '1.9.9', 1700000001) === array_replace($none, ['cached' => true]),
        'No-release cache cannot inject a command or URL');
    foreach ([['tag' => 'v1.10.0;fixture-secret'], ['latest' => '2.0.0'], ['source' => 'other'], ['current' => '1.0.0'],
        ['status' => 'no_releases']] as $invalid) {
        cdr_release_cache_write(1700000000, array_replace($winner, $poison, $invalid));
        $before = $calls;
        $fresh = cdr_release_check($fetch, '1.9.9', 1700000001);
        check(!$fresh['cached'] && $calls === $before + 1 && $fresh['tag'] === "v2.0.$calls"
            && $fresh['command'] === cdr_release_update_command($fresh['tag']), 'Reject invalid cached metadata and refetch');
    }
    check($urls === array_merge(...array_fill(0, 12, [REPO_URL . 'releases/latest', REPO_URL . 'tags?per_page=100&page=1'])),
        'Every cache miss, and only a miss, requests both endpoints');
});
