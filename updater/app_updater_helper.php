<?php
/**
 * App updater — apply GitHub updates over htdocs.
 * Prefers downloading only changed files (compare API); falls back to full zip
 * for first install or large updates. Local DBs, products/, and uploads/ stay protected.
 */

date_default_timezone_set('Africa/Harare');

define('APP_UPDATER_SETTINGS_FILE', 'app_updater_settings.json');
define('APP_UPDATER_TMP_DIR', '.update_tmp');
define('APP_UPDATER_DIR_NAME', 'updater');
define('APP_UPDATER_DEFAULT_OWNER', 'Simsil1575');
define('APP_UPDATER_DEFAULT_REPO', 'Easy-Stock-Point-Of-Sale-Solution');
define('APP_UPDATER_DEFAULT_BRANCH', 'main');
define('APP_UPDATER_INCREMENTAL_MAX_FILES', 250);
define('APP_UPDATER_DOWNLOAD_CONCURRENCY', 24);

/** @var null|callable(string,string,?int):void */
$GLOBALS['app_updater_progress_handler'] = null;

function appUpdaterSetProgressHandler(?callable $handler): void
{
    $GLOBALS['app_updater_progress_handler'] = $handler;
}

function appUpdaterProgress(string $stage, string $message, ?int $percent = null): void
{
    $handler = $GLOBALS['app_updater_progress_handler'] ?? null;
    if (is_callable($handler)) {
        $handler($stage, $message, $percent);
    }
}

/**
 * libcurl on some Windows/PHP builds (e.g. XAMPP 7.4) lacks CURLOPT_XFERINFOFUNCTION; use legacy progress when needed.
 *
 * @param array<int, mixed> $curlOpts
 */
function appUpdaterApplyCurlProgressOptions(array &$curlOpts, callable $progressFn): void
{
    if (defined('CURLOPT_XFERINFOFUNCTION')) {
        $curlOpts[CURLOPT_NOPROGRESS] = false;
        $curlOpts[CURLOPT_XFERINFOFUNCTION] = $progressFn;
        return;
    }
    if (defined('CURLOPT_PROGRESSFUNCTION')) {
        $curlOpts[CURLOPT_NOPROGRESS] = false;
        $curlOpts[CURLOPT_PROGRESSFUNCTION] = $progressFn;
    }
}

/**
 * Absolute path to the updater tools folder (…/updater).
 */
function appUpdaterDir(): string
{
    static $dir = null;
    if ($dir === null) {
        $resolved = realpath(__DIR__);
        $dir = $resolved !== false ? $resolved : __DIR__;
    }
    return $dir;
}

/**
 * Absolute path to the POS install root (htdocs — parent of updater/).
 */
function appUpdaterRoot(): string
{
    static $root = null;
    if ($root === null) {
        $parent = dirname(appUpdaterDir());
        $resolved = realpath($parent);
        $root = $resolved !== false ? $resolved : $parent;
    }
    return $root;
}

/**
 * Protected file basenames (never overwritten).
 */
function appUpdaterProtectedFiles(): array
{
    return ['pos.db', 'active.db', 'user.db', 'info.db', APP_UPDATER_SETTINGS_FILE];
}

/**
 * Protected top-level / nested directory names (never overwritten).
 */
function appUpdaterProtectedDirs(): array
{
    return ['products', 'uploads', 'storage', 'backups', 'migration-backups', APP_UPDATER_TMP_DIR, '.git'];
}

function appUpdaterSettingsPath(): string
{
    return appUpdaterDir() . DIRECTORY_SEPARATOR . APP_UPDATER_SETTINGS_FILE;
}

/**
 * Load or create updater settings.
 */
function appUpdaterLoadSettings(): array
{
    $defaults = [
        'github_owner' => APP_UPDATER_DEFAULT_OWNER,
        'github_repo' => APP_UPDATER_DEFAULT_REPO,
        'github_branch' => APP_UPDATER_DEFAULT_BRANCH,
        'github_token' => '',
        'installed_sha' => '',
        'installed_tag' => '',
        'installed_at' => '',
        'last_check_at' => '',
        'last_remote_sha' => '',
        'last_remote_tag' => '',
        'last_remote_name' => '',
        'release_asset_name' => 'pos-update.zip',
        'github_private' => true,
        'last_remote_has_asset' => false,
        'last_remote_asset_name' => '',
        'last_remote_asset_url' => '',
        'last_remote_asset_size' => 0,
        'last_schema_update_at' => '',
        'last_schema_update_ok' => null,
        'last_schema_update_ran' => 0,
        'last_schema_update_failed' => 0,
    ];

    $path = appUpdaterSettingsPath();
    if (!is_file($path)) {
        appUpdaterSaveSettings($defaults);
        return $defaults;
    }

    $raw = @file_get_contents($path);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return $defaults;
    }

    return array_merge($defaults, $data);
}

function appUpdaterSaveSettings(array $settings): bool
{
    $path = appUpdaterSettingsPath();
    $json = json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    return file_put_contents($path, $json . "\n", LOCK_EX) !== false;
}

/**
 * Whether a relative path inside the install must not be replaced.
 */
function appUpdaterIsProtectedPath(string $relativePath): bool
{
    $normalized = str_replace('\\', '/', $relativePath);
    $normalized = ltrim($normalized, '/');
    if ($normalized === '' || $normalized === '.') {
        return true;
    }

    $parts = explode('/', $normalized);
    $protectedDirs = array_map('strtolower', appUpdaterProtectedDirs());
    $protectedFiles = array_map('strtolower', appUpdaterProtectedFiles());

    foreach ($parts as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if (in_array(strtolower($part), $protectedDirs, true)) {
            return true;
        }
    }

    $base = strtolower(basename($normalized));
    if (in_array($base, $protectedFiles, true)) {
        return true;
    }

    return false;
}

/**
 * Heavy dependency trees — skip during updates (keeps installs fast).
 */
function appUpdaterIsBulkySkipPath(string $relativePath): bool
{
    $normalized = strtolower(str_replace('\\', '/', ltrim($relativePath, '/')));
    $prefixes = [
        'vendor/',
        'node_modules/',
        'receipt-interceptor/node_modules/',
        'escpos-php-development/',
        'fpdf/doc/',
        'fpdf/tutorial/',
    ];
    foreach ($prefixes as $prefix) {
        $trim = rtrim($prefix, '/');
        if ($normalized === $trim || strpos($normalized, $prefix) === 0) {
            return true;
        }
    }
    if (strpos($normalized, '/node_modules/') !== false || strpos($normalized, 'node_modules/') === 0) {
        return true;
    }
    return false;
}

/**
 * HTTP GET via cURL (preferred) or file_get_contents.
 *
 * @return array{ok:bool,status:int,body:string,error:?string}
 */
/**
 * Merge HTTP headers; later entries override earlier ones for the same name.
 *
 * @param string[] ...$headerLists
 * @return string[]
 */
function appUpdaterMergeHeaders(array ...$headerLists): array
{
    $map = [];
    foreach ($headerLists as $list) {
        foreach ($list as $h) {
            if (!is_string($h) || !preg_match('/^([^:]+):\s*(.*)$/s', $h, $m)) {
                continue;
            }
            $map[strtolower(trim($m[1]))] = trim($m[1]) . ': ' . $m[2];
        }
    }
    return array_values($map);
}

function appUpdaterHttpGet(string $url, array $headers = [], int $timeout = 120): array
{
    $allHeaders = appUpdaterMergeHeaders([
        'User-Agent: EasyStock-POS-Updater',
    ], $headers);

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $allHeaders,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => $error ?: 'cURL request failed'];
        }
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'body' => $body,
            'error' => ($status >= 200 && $status < 300) ? null : ('HTTP ' . $status),
        ];
    }

    $headerLines = '';
    foreach ($allHeaders as $h) {
        $headerLines .= $h . "\r\n";
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => $headerLines,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $status = (int) $m[1];
    }
    if ($body === false) {
        return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'HTTP request failed'];
    }
    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'body' => $body,
        'error' => ($status >= 200 && $status < 300) ? null : ('HTTP ' . $status),
    ];
}

function appUpdaterLooksLikeCommitSha(string $value): bool
{
    return (bool) preg_match('/^[0-9a-f]{7,40}$/i', trim($value));
}

/**
 * Resolve a tag / branch / short sha to a full commit SHA.
 */
function appUpdaterResolveCommitSha(string $ref, array $settings): ?string
{
    $ref = trim($ref);
    if ($ref === '') {
        return null;
    }
    if (preg_match('/^[0-9a-f]{40}$/i', $ref)) {
        return strtolower($ref);
    }

    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $headers = appUpdaterAuthHeaders($settings);
    $url = "https://api.github.com/repos/{$owner}/{$repo}/commits/" . rawurlencode($ref);
    $res = appUpdaterHttpGet($url, $headers, 60);
    if (!$res['ok']) {
        return appUpdaterLooksLikeCommitSha($ref) ? strtolower($ref) : null;
    }
    $data = json_decode($res['body'], true);
    if (!is_array($data) || empty($data['sha'])) {
        return null;
    }
    return strtolower((string) $data['sha']);
}

/**
 * URL-encode each path segment for the Contents API / raw URLs.
 */
function appUpdaterEncodeRepoPath(string $path): string
{
    $path = str_replace('\\', '/', $path);
    $path = ltrim($path, '/');
    $parts = array_filter(explode('/', $path), static function ($p) {
        return $p !== '';
    });
    return implode('/', array_map('rawurlencode', $parts));
}

/**
 * Prefer raw.githubusercontent.com (fast CDN); Contents API as fallback.
 */
function appUpdaterRawFileUrl(string $relativePath, string $ref, array $settings): string
{
    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    return 'https://raw.githubusercontent.com/' . $owner . '/' . $repo . '/'
        . rawurlencode($ref) . '/' . appUpdaterEncodeRepoPath($relativePath);
}

function appUpdaterContentsApiUrl(string $relativePath, string $ref, array $settings): string
{
    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    return "https://api.github.com/repos/{$owner}/{$repo}/contents/"
        . appUpdaterEncodeRepoPath($relativePath) . '?ref=' . rawurlencode($ref);
}

/**
 * Parallel HTTP GETs via curl_multi (falls back to sequential without cURL).
 *
 * @param array<string,array{url:string,headers?:string[]}> $requests keyed by id
 * @return array<string,array{ok:bool,status:int,body:string,error:?string}>
 */
function appUpdaterHttpGetMany(array $requests, int $timeout = 90, int $concurrency = APP_UPDATER_DOWNLOAD_CONCURRENCY): array
{
    $results = [];
    if ($requests === []) {
        return $results;
    }

    if (!function_exists('curl_multi_init')) {
        foreach ($requests as $id => $req) {
            $results[$id] = appUpdaterHttpGet(
                (string) $req['url'],
                isset($req['headers']) && is_array($req['headers']) ? $req['headers'] : [],
                $timeout
            );
        }
        return $results;
    }

    $concurrency = max(1, min(32, $concurrency));
    $queue = $requests;
    $mh = curl_multi_init();
    $handles = [];

    $addHandle = static function (string $id, array $req) use ($mh, &$handles, $timeout): void {
        $headers = appUpdaterMergeHeaders([
            'User-Agent: EasyStock-POS-Updater',
            'Accept: */*',
        ], isset($req['headers']) && is_array($req['headers']) ? $req['headers'] : []);
        $ch = curl_init((string) $req['url']);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING => '',
        ]);
        $handles[(int) $ch] = ['id' => $id, 'ch' => $ch];
        curl_multi_add_handle($mh, $ch);
    };

    // Prime the pool
    while (count($handles) < $concurrency && $queue !== []) {
        $id = array_key_first($queue);
        $req = $queue[$id];
        unset($queue[$id]);
        $addHandle((string) $id, $req);
    }

    do {
        do {
            $status = curl_multi_exec($mh, $running);
        } while ($status === CURLM_CALL_MULTI_PERFORM);

        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $key = (int) $ch;
            $meta = $handles[$key] ?? null;
            if ($meta === null) {
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                continue;
            }
            $id = $meta['id'];
            $body = curl_multi_getcontent($ch);
            $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            $ok = $body !== false && $httpStatus >= 200 && $httpStatus < 300;
            $results[$id] = [
                'ok' => $ok,
                'status' => $httpStatus,
                'body' => is_string($body) ? $body : '',
                'error' => $ok ? null : ($err !== '' ? $err : ('HTTP ' . $httpStatus)),
            ];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($handles[$key]);

            if ($queue !== []) {
                $nextId = array_key_first($queue);
                $nextReq = $queue[$nextId];
                unset($queue[$nextId]);
                $addHandle((string) $nextId, $nextReq);
            }
        }

        if ($running > 0 || $handles !== []) {
            curl_multi_select($mh, 1.0);
        }
    } while ($handles !== [] || $queue !== []);

    curl_multi_close($mh);
    return $results;
}

/**
 * Download a single file at a given ref (raw bytes). Prefer CDN raw URL.
 *
 * @return array{ok:bool,body:?string,error:?string}
 */
function appUpdaterFetchFileAtRef(string $relativePath, string $ref, array $settings): array
{
    $auth = appUpdaterAuthHeaders($settings);
    $rawUrl = appUpdaterRawFileUrl($relativePath, $ref, $settings);
    $res = appUpdaterHttpGet($rawUrl, $auth, 90);
    if ($res['ok']) {
        return ['ok' => true, 'body' => $res['body'], 'error' => null];
    }

    $url = appUpdaterContentsApiUrl($relativePath, $ref, $settings);
    $headers = appUpdaterMergeHeaders($auth, ['Accept: application/vnd.github.raw']);
    $rawApi = appUpdaterHttpGet($url, $headers, 90);
    if ($rawApi['ok']) {
        return ['ok' => true, 'body' => $rawApi['body'], 'error' => null];
    }

    $jsonRes = appUpdaterHttpGet($url, $auth, 90);
    if (!$jsonRes['ok']) {
        return ['ok' => false, 'body' => null, 'error' => $res['error'] ?: ('Could not download ' . $relativePath)];
    }
    $data = json_decode($jsonRes['body'], true);
    if (!is_array($data)) {
        return ['ok' => false, 'body' => null, 'error' => 'Invalid contents response for ' . $relativePath];
    }
    if (!empty($data['download_url']) && is_string($data['download_url'])) {
        $dl = appUpdaterHttpGet($data['download_url'], $auth, 120);
        if ($dl['ok']) {
            return ['ok' => true, 'body' => $dl['body'], 'error' => null];
        }
    }
    if (($data['encoding'] ?? '') === 'base64' && isset($data['content']) && is_string($data['content'])) {
        $decoded = base64_decode(preg_replace('/\s+/', '', $data['content']), true);
        if ($decoded !== false) {
            return ['ok' => true, 'body' => $decoded, 'error' => null];
        }
    }
    return ['ok' => false, 'body' => null, 'error' => 'Could not read file content for ' . $relativePath];
}

/**
 * Download many files at a ref in parallel (raw CDN, then Contents API retry for failures).
 *
 * @param string[] $relativePaths
 * @return array<string,array{ok:bool,body:?string,error:?string}> keyed by path
 */
function appUpdaterFetchFilesAtRef(array $relativePaths, string $ref, array $settings): array
{
    $out = [];
    $relativePaths = array_values(array_unique(array_filter(array_map(static function ($p) {
        return str_replace('\\', '/', ltrim((string) $p, '/'));
    }, $relativePaths))));

    if ($relativePaths === []) {
        return $out;
    }

    $auth = appUpdaterAuthHeaders($settings);
    $requests = [];
    foreach ($relativePaths as $path) {
        $requests[$path] = [
            'url' => appUpdaterRawFileUrl($path, $ref, $settings),
            'headers' => $auth,
        ];
    }

    $rawResults = appUpdaterHttpGetMany($requests, 90, APP_UPDATER_DOWNLOAD_CONCURRENCY);
    $retry = [];
    foreach ($relativePaths as $path) {
        $res = $rawResults[$path] ?? null;
        if ($res && !empty($res['ok']) && is_string($res['body'])) {
            $out[$path] = ['ok' => true, 'body' => $res['body'], 'error' => null];
        } else {
            $retry[] = $path;
        }
    }

    if ($retry === []) {
        return $out;
    }

    // Parallel Contents API raw retry for failures (private repos / CDN misses)
    $apiRequests = [];
    foreach ($retry as $path) {
        $apiRequests[$path] = [
            'url' => appUpdaterContentsApiUrl($path, $ref, $settings),
            'headers' => appUpdaterMergeHeaders($auth, ['Accept: application/vnd.github.raw']),
        ];
    }
    $apiResults = appUpdaterHttpGetMany($apiRequests, 90, APP_UPDATER_DOWNLOAD_CONCURRENCY);
    foreach ($retry as $path) {
        $res = $apiResults[$path] ?? null;
        if ($res && !empty($res['ok']) && is_string($res['body'])) {
            $out[$path] = ['ok' => true, 'body' => $res['body'], 'error' => null];
            continue;
        }
        // Last resort: single-file helper (JSON/base64/download_url)
        $out[$path] = appUpdaterFetchFileAtRef($path, $ref, $settings);
    }

    return $out;
}

/**
 * Write file bytes under the install root (creates parent dirs).
 */
function appUpdaterWriteInstallFile(string $relativePath, string $contents): bool
{
    $relativePath = str_replace('\\', '/', $relativePath);
    $relativePath = ltrim($relativePath, '/');
    $dest = appUpdaterRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $destDir = dirname($dest);
    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
        return false;
    }
    return file_put_contents($dest, $contents, LOCK_EX) !== false;
}

/**
 * Delete a file under the install root if it exists and is not protected.
 */
function appUpdaterDeleteInstallFile(string $relativePath): bool
{
    if (appUpdaterIsProtectedPath($relativePath)) {
        return false;
    }
    $relativePath = str_replace('\\', '/', $relativePath);
    $relativePath = ltrim($relativePath, '/');
    $dest = appUpdaterRoot() . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    if (!is_file($dest)) {
        return true;
    }
    return @unlink($dest);
}

/**
 * Apply only files that changed between two commits (parallel downloads).
 *
 * @return array{ok:bool,fallback:bool,error:?string,mode?:string,copied?:int,deleted?:int,skipped?:int,failed?:int,errors?:string[]}
 */
function appUpdaterApplyIncremental(string $baseSha, string $headSha, array $settings): array
{
    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $compareUrl = "https://api.github.com/repos/{$owner}/{$repo}/compare/"
        . rawurlencode($baseSha) . '...' . rawurlencode($headSha);

    $compare = appUpdaterHttpGet($compareUrl, appUpdaterGitHubApiHeaders($settings), 90);
    if (!$compare['ok']) {
        return [
            'ok' => false,
            'fallback' => true,
            'error' => 'Could not compare commits (' . ($compare['error'] ?: 'HTTP ' . $compare['status']) . ').',
        ];
    }

    $data = json_decode($compare['body'], true);
    if (!is_array($data)) {
        return ['ok' => false, 'fallback' => true, 'error' => 'Unexpected compare response from GitHub.'];
    }

    $files = isset($data['files']) && is_array($data['files']) ? $data['files'] : [];
    if (count($files) > APP_UPDATER_INCREMENTAL_MAX_FILES) {
        return [
            'ok' => false,
            'fallback' => true,
            'error' => 'Too many changed files (' . count($files) . '); using full package download.',
        ];
    }

    $copied = 0;
    $deleted = 0;
    $skipped = 0;
    $failed = 0;
    $errors = [];
    $toDownload = [];

    foreach ($files as $file) {
        if (!is_array($file)) {
            continue;
        }
        $filename = str_replace('\\', '/', (string) ($file['filename'] ?? ''));
        $status = (string) ($file['status'] ?? '');
        $previous = str_replace('\\', '/', (string) ($file['previous_filename'] ?? ''));

        if ($filename === '') {
            continue;
        }

        if ($status === 'renamed' && $previous !== '' && !appUpdaterIsProtectedPath($previous)) {
            if (appUpdaterDeleteInstallFile($previous)) {
                $deleted++;
            }
        }

        if ($status === 'removed') {
            if (appUpdaterIsProtectedPath($filename)) {
                $skipped++;
                continue;
            }
            if (appUpdaterDeleteInstallFile($filename)) {
                $deleted++;
            } else {
                $failed++;
                $errors[] = 'Could not delete: ' . $filename;
            }
            continue;
        }

        if (appUpdaterIsProtectedPath($filename) || appUpdaterIsBulkySkipPath($filename)) {
            $skipped++;
            continue;
        }

        $toDownload[] = $filename;
    }

    if ($toDownload !== []) {
        $fetched = appUpdaterFetchFilesAtRef($toDownload, $headSha, $settings);
        foreach ($toDownload as $filename) {
            $fetch = $fetched[$filename] ?? null;
            if (!$fetch || empty($fetch['ok']) || !is_string($fetch['body'])) {
                $failed++;
                $errors[] = ($fetch['error'] ?? null) ?: ('Failed: ' . $filename);
                continue;
            }
            if (!appUpdaterWriteInstallFile($filename, $fetch['body'])) {
                $failed++;
                $errors[] = 'Could not write: ' . $filename;
                continue;
            }
            $copied++;
        }
    }

    if ($failed > 0 && $copied === 0 && $deleted === 0) {
        return [
            'ok' => false,
            'fallback' => count($files) > 0,
            'error' => 'Incremental update failed — no files could be applied.',
            'mode' => 'incremental',
            'copied' => $copied,
            'deleted' => $deleted,
            'skipped' => $skipped,
            'failed' => $failed,
            'errors' => array_slice($errors, 0, 20),
        ];
    }

    return [
        'ok' => true,
        'fallback' => false,
        'error' => null,
        'mode' => 'incremental',
        'copied' => $copied,
        'deleted' => $deleted,
        'skipped' => $skipped,
        'failed' => $failed,
        'errors' => array_slice($errors, 0, 20),
    ];
}

function appUpdaterPrivateRepoEnabled(array $settings): bool
{
    if (array_key_exists('github_private', $settings)) {
        return (bool) $settings['github_private'];
    }
    return true;
}

/**
 * Read GITHUB_TOKEN / APP_UPDATER_GITHUB_TOKEN from project .env (simple KEY=VALUE lines).
 */
function appUpdaterTokenFromEnvFile(): string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $cached = '';
    $path = appUpdaterRoot() . DIRECTORY_SEPARATOR . '.env';
    if (!is_readable($path)) {
        return $cached;
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return $cached;
    }
    foreach (preg_split('/\R/', $raw) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (!preg_match('/^(APP_UPDATER_GITHUB_TOKEN|GITHUB_TOKEN|GH_TOKEN)\s*=\s*(.*)$/', $line, $m)) {
            continue;
        }
        $val = trim($m[2], " \t\"'");
        if ($val !== '') {
            $cached = $val;
            return $cached;
        }
    }
    return $cached;
}

function appUpdaterTokenFromEnvironment(): string
{
    foreach (['APP_UPDATER_GITHUB_TOKEN', 'GITHUB_TOKEN', 'GH_TOKEN'] as $key) {
        $v = getenv($key);
        if (is_string($v) && trim($v) !== '') {
            return trim($v);
        }
    }
    return appUpdaterTokenFromEnvFile();
}

function appUpdaterResolveGitHubToken(array $settings): string
{
    $fromSettings = trim((string) ($settings['github_token'] ?? ''));
    if ($fromSettings !== '') {
        return $fromSettings;
    }
    return appUpdaterTokenFromEnvironment();
}

function appUpdaterResolveGitHubTokenSource(array $settings): string
{
    if (trim((string) ($settings['github_token'] ?? '')) !== '') {
        return 'settings';
    }
    foreach (['APP_UPDATER_GITHUB_TOKEN', 'GITHUB_TOKEN', 'GH_TOKEN'] as $key) {
        $v = getenv($key);
        if (is_string($v) && trim($v) !== '') {
            return 'environment';
        }
    }
    if (appUpdaterTokenFromEnvFile() !== '') {
        return 'dotenv';
    }
    return 'none';
}

function appUpdaterMissingTokenMessage(): string
{
    return 'This GitHub repository is private. Configure a personal access token: '
        . 'set github_token in updater/app_updater_settings.json, or APP_UPDATER_GITHUB_TOKEN / GITHUB_TOKEN in .env, '
        . 'or use updater/updater_dashboard.bat → option 2 (GitHub settings). '
        . 'The token must be allowed to read this repo (Contents: Read) and download release assets.';
}

/**
 * When github_private is true, a token is mandatory before any GitHub API/download call.
 */
function appUpdaterRequireGitHubToken(array $settings): ?string
{
    if (!appUpdaterPrivateRepoEnabled($settings)) {
        return null;
    }
    if (appUpdaterResolveGitHubToken($settings) === '') {
        return appUpdaterMissingTokenMessage();
    }
    return null;
}

function appUpdaterRemoteAccessDeniedMessage(int $status, string $body, array $settings): string
{
    if ($status === 401 || $status === 403) {
        $msg = appUpdaterGitHubErrorMessage($body, 'GitHub authentication failed (HTTP ' . $status . ').');
        if (appUpdaterResolveGitHubToken($settings) === '') {
            return $msg . ' ' . appUpdaterMissingTokenMessage();
        }
        return $msg . ' Verify the token is valid, not expired, and has access to this private repository.';
    }
    if ($status === 404 && appUpdaterPrivateRepoEnabled($settings)) {
        if (appUpdaterResolveGitHubToken($settings) === '') {
            return 'GitHub returned HTTP 404. For private repositories you must configure a token first. '
                . appUpdaterMissingTokenMessage();
        }
        return appUpdaterGitHubErrorMessage(
            $body,
            'Repository or release not found (HTTP 404). Check owner/repo names and token permissions.'
        );
    }
    if ($status === 415) {
        return appUpdaterGitHubErrorMessage(
            $body,
            'GitHub rejected the download request (HTTP 415 Unsupported Media Type). '
            . 'This usually means the wrong Accept header was used for that URL (zipball vs release asset). '
            . 'Update the updater helper, or attach pos-update.zip to the release and try again.'
        );
    }
    if ($body !== '') {
        return appUpdaterGitHubErrorMessage($body, 'GitHub request failed (HTTP ' . $status . ').');
    }
    return 'GitHub request failed (HTTP ' . $status . ').';
}

function appUpdaterAuthHeaders(array $settings): array
{
    $token = appUpdaterResolveGitHubToken($settings);
    if ($token === '') {
        return [];
    }
    return ['Authorization: Bearer ' . $token];
}

/**
 * Standard headers for GitHub REST API (private repos require Authorization).
 *
 * @return string[]
 */
function appUpdaterGitHubApiHeaders(array $settings): array
{
    return appUpdaterMergeHeaders(appUpdaterAuthHeaders($settings), [
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
    ]);
}

/**
 * Resolve latest remote version (release preferred, else branch tip).
 *
 * @return array{ok:bool,error:?string,source:?string,sha:?string,tag:?string,name:?string,zip_url:?string,published_at:?string}
 */
function appUpdaterCheckRemote(?array $settings = null, bool $resolveSha = true): array
{
    $settings = $settings ?? appUpdaterLoadSettings();
    $tokenError = appUpdaterRequireGitHubToken($settings);
    if ($tokenError !== null) {
        return [
            'ok' => false,
            'error' => $tokenError,
            'source' => null,
            'sha' => null,
            'tag' => null,
            'name' => null,
            'zip_url' => null,
            'published_at' => null,
        ];
    }

    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $branch = (string) $settings['github_branch'];
    $headers = appUpdaterGitHubApiHeaders($settings);

    // Prefer latest GitHub release
    $releaseUrl = "https://api.github.com/repos/{$owner}/{$repo}/releases/latest";
    $release = appUpdaterHttpGet($releaseUrl, $headers, 60);

    if ($release['ok']) {
        $data = json_decode($release['body'], true);
        if (is_array($data) && !empty($data['tag_name'])) {
            $remote = appUpdaterRemoteFromReleaseData($data, $settings, $resolveSha);
            $settings['last_check_at'] = date('c');
            $settings['last_remote_sha'] = (string) ($remote['sha'] ?? '');
            $settings['last_remote_tag'] = (string) ($remote['tag'] ?? '');
            $settings['last_remote_name'] = (string) ($remote['name'] ?? '');
            $settings['last_remote_has_asset'] = !empty($remote['release_asset_name']);
            $settings['last_remote_asset_name'] = (string) ($remote['release_asset_name'] ?? '');
            $settings['last_remote_asset_url'] = (string) ($remote['release_asset_url'] ?? '');
            $settings['last_remote_asset_size'] = (int) ($remote['release_asset_size'] ?? 0);
            appUpdaterSaveSettings($settings);

            return $remote;
        }
    }

    // Fall back to branch tip
    $branchEnc = rawurlencode($branch);
    $refUrl = "https://api.github.com/repos/{$owner}/{$repo}/commits/{$branchEnc}";
    $ref = appUpdaterHttpGet($refUrl, $headers, 60);
    if (!$ref['ok']) {
        return [
            'ok' => false,
            'error' => appUpdaterRemoteAccessDeniedMessage(
                (int) $ref['status'],
                (string) $ref['body'],
                $settings
            ),
            'source' => null,
            'sha' => null,
            'tag' => null,
            'name' => null,
            'zip_url' => null,
            'published_at' => null,
        ];
    }

    $data = json_decode($ref['body'], true);
    if (!is_array($data) || empty($data['sha'])) {
        return [
            'ok' => false,
            'error' => 'Unexpected GitHub response for branch tip.',
            'source' => null,
            'sha' => null,
            'tag' => null,
            'name' => null,
            'zip_url' => null,
            'published_at' => null,
        ];
    }

    $sha = (string) $data['sha'];
    $short = substr($sha, 0, 7);
    $zipUrl = "https://api.github.com/repos/{$owner}/{$repo}/zipball/" . rawurlencode($branch);

    $settings['last_check_at'] = date('c');
    $settings['last_remote_sha'] = $sha;
    $settings['last_remote_tag'] = '';
    $settings['last_remote_name'] = $branch . '@' . $short;
    appUpdaterSaveSettings($settings);

    return [
        'ok' => true,
        'error' => null,
        'source' => 'branch',
        'sha' => $sha,
        'tag' => '',
        'name' => $settings['last_remote_name'],
        'zip_url' => $zipUrl,
        'published_at' => (string) ($data['commit']['committer']['date'] ?? ''),
    ];
}

/**
 * Hosts that still need the GitHub token on a download hop.
 * Release-asset CDNs reject the token (HTTP 404). codeload requires it.
 */
function appUpdaterDownloadHostKeepsAuth(string $url): bool
{
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return in_array($host, [
        'api.github.com',
        'github.com',
        'www.github.com',
        'uploads.github.com',
        'codeload.github.com',
    ], true);
}

/**
 * Drop Authorization (and API headers) when the hop is a signed file host.
 *
 * @param string[] $headers
 * @return string[]
 */
function appUpdaterHeadersForDownloadHop(string $url, array $headers): array
{
    if (appUpdaterDownloadHostKeepsAuth($url)) {
        return $headers;
    }
    $safe = [];
    foreach ($headers as $header) {
        if (stripos($header, 'User-Agent:') === 0) {
            $safe[] = $header;
        }
    }
    if ($safe === []) {
        $safe[] = 'User-Agent: EasyStock-POS-Updater';
    }
    return $safe;
}

function appUpdaterResolveRedirectUrl(string $current, string $location): string
{
    $location = trim($location);
    if ($location === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $location)) {
        return $location;
    }
    $parts = parse_url($current);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return $location;
    }
    $origin = $parts['scheme'] . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $origin .= ':' . $parts['port'];
    }
    if (isset($location[0]) && $location[0] === '/') {
        return $origin . $location;
    }
    $path = (string) ($parts['path'] ?? '/');
    $dir = preg_replace('#/[^/]*$#', '/', $path);
    return $origin . $dir . $location;
}

/**
 * @param string[] $headerLines
 */
function appUpdaterHeaderLocation(array $headerLines): string
{
    $location = '';
    foreach ($headerLines as $line) {
        if (preg_match('/^Location:\s*(.+)$/i', trim($line), $m)) {
            $location = trim($m[1]);
        }
    }
    return $location;
}

/**
 * HTTP headers for downloading GitHub zipballs vs release assets vs generic URLs.
 *
 * @return string[]
 */
function appUpdaterDownloadHeaders(string $url, array $extraHeaders = []): array
{
    $settings = appUpdaterLoadSettings();
    $base = ['User-Agent: EasyStock-POS-Updater'];

    if (preg_match('#/releases/assets/\d+#', $url)) {
        return appUpdaterMergeHeaders(
            $base,
            appUpdaterAuthHeaders($settings),
            ['Accept: application/octet-stream'],
            $extraHeaders
        );
    }

    if (preg_match('#api\.github\.com/repos/[^/]+/[^/]+/(zipball|tarball)/#i', $url)) {
        return appUpdaterMergeHeaders($base, appUpdaterGitHubApiHeaders($settings), $extraHeaders);
    }

    if (preg_match('#codeload\.github\.com#i', $url)) {
        return appUpdaterMergeHeaders($base, appUpdaterAuthHeaders($settings), $extraHeaders);
    }

    return appUpdaterMergeHeaders(
        $base,
        appUpdaterAuthHeaders($settings),
        ['Accept: application/octet-stream'],
        $extraHeaders
    );
}

/**
 * Download a binary URL to a local file.
 */
function appUpdaterDownloadFile(string $url, string $destPath, array $headers = [], int $timeout = 600): array
{
    appUpdaterProgress('download', 'Connecting…', null);

    if (function_exists('curl_init')) {
        $current = $url;
        $maxRedirects = 8;
        $settings = appUpdaterLoadSettings();

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $hopHeaders = appUpdaterHeadersForDownloadHop(
                $current,
                appUpdaterDownloadHeaders($current, $headers)
            );
            $fp = fopen($destPath, 'wb');
            if ($fp === false) {
                return ['ok' => false, 'error' => 'Could not open temp file for writing.'];
            }
            $headerLines = [];
            $lastProgressAt = 0.0;
            $progressFn = static function ($resource, $downloadTotal, $downloaded, $uploadTotal, $uploaded) use (&$lastProgressAt) {
                unset($resource, $uploadTotal, $uploaded);
                if ($downloadTotal <= 0) {
                    return 0;
                }
                $now = microtime(true);
                if ($now - $lastProgressAt < 0.25 && $downloaded < $downloadTotal) {
                    return 0;
                }
                $lastProgressAt = $now;
                $pct = (int) floor(($downloaded / $downloadTotal) * 100);
                appUpdaterProgress('download', 'Downloading… ' . round($downloadTotal / 1048576, 1) . ' MB', min(100, max(0, $pct)));
                return 0;
            };
            $ch = curl_init($current);
            $curlOpts = [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => $hopHeaders,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_BUFFERSIZE => 256000,
                CURLOPT_HEADERFUNCTION => static function ($curl, $line) use (&$headerLines) {
                    unset($curl);
                    $headerLines[] = $line;
                    return strlen($line);
                },
            ];
            if (defined('CURLOPT_TCP_KEEPALIVE')) {
                $curlOpts[CURLOPT_TCP_KEEPALIVE] = 1;
            }
            if (defined('CURLOPT_ENCODING')) {
                $curlOpts[CURLOPT_ENCODING] = '';
            }
            appUpdaterApplyCurlProgressOptions($curlOpts, $progressFn);
            curl_setopt_array($ch, $curlOpts);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($ok !== false && $status >= 300 && $status < 400) {
                $location = appUpdaterHeaderLocation($headerLines);
                $next = appUpdaterResolveRedirectUrl($current, $location);
                @unlink($destPath);
                if ($next === '' || $hop === $maxRedirects) {
                    return ['ok' => false, 'error' => 'GitHub download redirect could not be followed.', 'status' => $status];
                }
                $current = $next;
                continue;
            }

            if ($ok === false || $status < 200 || $status >= 300) {
                $snippet = '';
                if (is_file($destPath)) {
                    $size = (int) @filesize($destPath);
                    if ($size > 0 && $size < 65536) {
                        $raw = @file_get_contents($destPath);
                        $snippet = is_string($raw) ? $raw : '';
                    }
                }
                @unlink($destPath);
                $msg = appUpdaterRemoteAccessDeniedMessage($status, $snippet, $settings);
                if ($status === 0 && $error !== '') {
                    $msg = $error;
                }
                return ['ok' => false, 'error' => $msg, 'status' => $status];
            }

            appUpdaterProgress('download', 'Download complete.', 100);
            return ['ok' => true, 'error' => null];
        }

        @unlink($destPath);
        return ['ok' => false, 'error' => 'GitHub download redirect could not be followed.', 'status' => 0];
    }

    $fallbackHeaders = appUpdaterHeadersForDownloadHop($url, appUpdaterDownloadHeaders($url, $headers));
    $res = appUpdaterHttpGet($url, $fallbackHeaders, $timeout);
    if (!$res['ok']) {
        return ['ok' => false, 'error' => $res['error'] ?: 'Download failed'];
    }
    if (file_put_contents($destPath, $res['body']) === false) {
        return ['ok' => false, 'error' => 'Could not save downloaded zip.'];
    }
    return ['ok' => true, 'error' => null];
}

function appUpdaterRemoveTree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path) && !is_link($path)) {
            appUpdaterRemoveTree($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Find the single top-level folder inside a GitHub zip extract.
 */
function appUpdaterFindExtractRoot(string $extractDir): ?string
{
    $items = @scandir($extractDir);
    if ($items === false) {
        return null;
    }
    $dirs = [];
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $extractDir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            $dirs[] = $path;
        }
    }
    if (count($dirs) === 1) {
        return $dirs[0];
    }
    // Flat zip — treat extract dir as root
    return $extractDir;
}

/**
 * Copy files from source tree into htdocs, skipping protected paths.
 *
 * @return array{copied:int,skipped:int,failed:int,errors:string[]}
 */
function appUpdaterCopyTree(string $sourceRoot, string $destRoot): array
{
    $copied = 0;
    $skipped = 0;
    $failed = 0;
    $errors = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceRoot, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    $sourceRootReal = realpath($sourceRoot);
    if ($sourceRootReal === false) {
        return ['copied' => 0, 'skipped' => 0, 'failed' => 1, 'errors' => ['Invalid extract root.']];
    }

    foreach ($iterator as $item) {
        /** @var SplFileInfo $item */
        $full = $item->getPathname();
        $relative = substr($full, strlen($sourceRootReal) + 1);
        $relative = str_replace('\\', '/', $relative);

        if (appUpdaterIsProtectedPath($relative)) {
            $skipped++;
            continue;
        }
        if (appUpdaterIsBulkySkipPath($relative)) {
            $skipped++;
            continue;
        }

        $dest = $destRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);

        if ($item->isDir()) {
            if (!is_dir($dest) && !@mkdir($dest, 0755, true)) {
                $failed++;
                $errors[] = 'Could not create folder: ' . $relative;
            }
            continue;
        }

        if (!$item->isFile()) {
            $skipped++;
            continue;
        }

        $destDir = dirname($dest);
        if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
            $failed++;
            $errors[] = 'Could not create folder for: ' . $relative;
            continue;
        }

        if (!@copy($full, $dest)) {
            $failed++;
            $errors[] = 'Could not copy: ' . $relative;
            continue;
        }
        $copied++;
    }

    return [
        'copied' => $copied,
        'skipped' => $skipped,
        'failed' => $failed,
        'errors' => array_slice($errors, 0, 20),
    ];
}

/**
 * Download remote changes and apply over the install.
 * Uses incremental (changed files only) when a previous install SHA is known;
 * otherwise downloads the full zip package.
 *
 * @return array{ok:bool,error:?string,mode?:string,copied?:int,deleted?:int,skipped?:int,failed?:int,errors?:string[],remote?:array}
 */
function appUpdaterApplyUpdate(?array $remote = null): array
{
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');

    $settings = appUpdaterLoadSettings();
    $tokenError = appUpdaterRequireGitHubToken($settings);
    if ($tokenError !== null) {
        return ['ok' => false, 'error' => $tokenError];
    }

    if ($remote === null) {
        $remote = appUpdaterCheckRemote($settings);
        $settings = appUpdaterLoadSettings();
    }
    if (empty($remote['ok'])) {
        return ['ok' => false, 'error' => $remote['error'] ?? 'Could not resolve remote version.'];
    }

    $headSha = (string) ($remote['sha'] ?? '');
    if (!appUpdaterLooksLikeCommitSha($headSha)) {
        $resolvedHead = appUpdaterResolveCommitSha(
            $headSha !== '' ? $headSha : (string) ($remote['tag'] ?? $settings['github_branch']),
            $settings
        );
        if ($resolvedHead !== null) {
            $headSha = $resolvedHead;
            $remote['sha'] = $headSha;
        }
    } else {
        $headSha = strtolower($headSha);
        $remote['sha'] = $headSha;
    }

    // Once an install uses the protected public-root layout, applying a legacy
    // package would overwrite transition wrappers and strand canonical code.
    // Require the remote revision to carry the same architecture marker.
    if (is_file(appUpdaterRoot() . DIRECTORY_SEPARATOR . 'bootstrap' . DIRECTORY_SEPARATOR . 'paths.php')
        && appUpdaterLooksLikeCommitSha($headSha)) {
        $marker = appUpdaterFetchFilesAtRef(['bootstrap/paths.php'], $headSha, $settings);
        if (empty($marker['bootstrap/paths.php']['ok'])) {
            return [
                'ok' => false,
                'error' => 'This update predates the public-root architecture and was blocked. '
                    . 'Publish an update containing bootstrap/paths.php, app/, lib/, and public/ first.',
                'mode' => 'compatibility-check',
                'remote' => $remote,
            ];
        }
    }

    $baseSha = trim((string) ($settings['installed_sha'] ?? ''));
    // Only compare when we have a real commit SHA (old installs may have stored a branch name)
    if ($baseSha !== '' && !appUpdaterLooksLikeCommitSha($baseSha)) {
        $baseSha = '';
    } elseif ($baseSha !== '') {
        $baseSha = strtolower($baseSha);
    }

    $packageSource = (string) ($remote['package_source'] ?? '');
    $preferReleaseAsset = $packageSource === 'release_asset' && !empty($remote['release_asset_url']);

    // Curated release zip — always apply as a full package (matches build_update_zip.ps1).
    if ($preferReleaseAsset) {
        $full = appUpdaterApplyFullZipPackage(
            (string) $remote['zip_url'],
            $remote,
            $settings,
            'release_asset'
        );
        if (!empty($full['ok'])) {
            return $full;
        }
        return $full;
    }

    // Incremental path: only download files that changed since last install
    if ($baseSha !== '' && appUpdaterLooksLikeCommitSha($baseSha) && appUpdaterLooksLikeCommitSha($headSha)
        && strcasecmp($baseSha, $headSha) !== 0) {
        $incremental = appUpdaterApplyIncremental($baseSha, $headSha, $settings);
        if (!empty($incremental['ok'])) {
            $settings = appUpdaterLoadSettings();
            $settings['installed_sha'] = $headSha;
            $settings['installed_tag'] = (string) ($remote['tag'] ?? '');
            $settings['installed_at'] = date('c');
            appUpdaterSaveSettings($settings);

            return [
                'ok' => true,
                'error' => null,
                'mode' => 'incremental',
                'copied' => $incremental['copied'] ?? 0,
                'deleted' => $incremental['deleted'] ?? 0,
                'skipped' => $incremental['skipped'] ?? 0,
                'failed' => $incremental['failed'] ?? 0,
                'errors' => $incremental['errors'] ?? [],
                'remote' => $remote,
            ];
        }
        // Hard failure without fallback (e.g. every file failed and compare was empty-ish)
        if (empty($incremental['fallback'])) {
            return [
                'ok' => false,
                'error' => $incremental['error'] ?? 'Incremental update failed.',
                'mode' => 'incremental',
                'copied' => $incremental['copied'] ?? 0,
                'deleted' => $incremental['deleted'] ?? 0,
                'skipped' => $incremental['skipped'] ?? 0,
                'failed' => $incremental['failed'] ?? 0,
                'errors' => $incremental['errors'] ?? [],
                'remote' => $remote,
            ];
        }
        // else fall through to full zip
    }

    return appUpdaterApplyFullZipPackage((string) $remote['zip_url'], $remote, $settings, 'full');
}

/**
 * Public status payload for the settings UI.
 */
function appUpdaterStatusPayload(): array
{
    $settings = appUpdaterLoadSettings();
    $installedLabel = 'Not recorded';
    if ($settings['installed_tag'] !== '') {
        $installedLabel = $settings['installed_tag'];
    } elseif ($settings['installed_sha'] !== '') {
        $installedLabel = substr($settings['installed_sha'], 0, 7);
    }

    return [
        'ok' => true,
        'github_owner' => $settings['github_owner'],
        'github_repo' => $settings['github_repo'],
        'github_branch' => $settings['github_branch'],
        'github_private' => appUpdaterPrivateRepoEnabled($settings),
        'has_token' => appUpdaterResolveGitHubToken($settings) !== '',
        'token_source' => appUpdaterResolveGitHubTokenSource($settings),
        'installed_sha' => $settings['installed_sha'],
        'installed_tag' => $settings['installed_tag'],
        'installed_label' => $installedLabel,
        'installed_at' => $settings['installed_at'],
        'last_check_at' => $settings['last_check_at'],
        'last_remote_sha' => $settings['last_remote_sha'],
        'last_remote_tag' => $settings['last_remote_tag'],
        'last_remote_name' => $settings['last_remote_name'],
        'protected_files' => appUpdaterProtectedFiles(),
        'protected_dirs' => array_values(array_filter(appUpdaterProtectedDirs(), static function ($d) {
            return $d !== APP_UPDATER_TMP_DIR && $d !== '.git';
        })),
        'update_available' => appUpdaterIsUpdateAvailable($settings),
        'release_asset_name' => (string) ($settings['release_asset_name'] ?? 'pos-update.zip'),
        'last_remote_has_asset' => !empty($settings['last_remote_has_asset']),
        'last_remote_asset_name' => (string) ($settings['last_remote_asset_name'] ?? ''),
        'last_remote_asset_size' => (int) ($settings['last_remote_asset_size'] ?? 0),
        'local_package' => appUpdaterLocalPackageInfo(),
        'last_schema_update_at' => (string) ($settings['last_schema_update_at'] ?? ''),
        'last_schema_update_ok' => $settings['last_schema_update_ok'] ?? null,
        'last_schema_update_ran' => (int) ($settings['last_schema_update_ran'] ?? 0),
        'last_schema_update_failed' => (int) ($settings['last_schema_update_failed'] ?? 0),
        'github_repo_url' => 'https://github.com/' . rawurlencode((string) $settings['github_owner'])
            . '/' . rawurlencode((string) $settings['github_repo']),
    ];
}

function appUpdaterIsUpdateAvailable(array $settings): bool
{
    $remote = (string) ($settings['last_remote_sha'] ?? '');
    $local = (string) ($settings['installed_sha'] ?? '');
    if ($remote === '') {
        return false;
    }
    if ($local === '') {
        return true;
    }
    // Compare tag or full/short sha
    if ($settings['last_remote_tag'] !== '' && $settings['installed_tag'] !== '') {
        return $settings['last_remote_tag'] !== $settings['installed_tag'];
    }
    return strcasecmp($remote, $local) !== 0
        && strncasecmp($remote, $local, 7) !== 0
        && strncasecmp($local, $remote, 7) !== 0;
}

/**
 * @param array<string,mixed>|null $asset
 */
function appUpdaterReleaseAssetDownloadUrl(?array $asset): ?string
{
    if ($asset === null) {
        return null;
    }
    $api = trim((string) ($asset['url'] ?? ''));
    $browser = trim((string) ($asset['browser_download_url'] ?? ''));
    $settings = appUpdaterLoadSettings();
    // Private releases: browser_download_url returns HTTP 404 to API clients.
    // The asset API URL (…/releases/assets/{id}) redirects to a short-lived file URL.
    if ($api !== '' && (appUpdaterPrivateRepoEnabled($settings) || appUpdaterResolveGitHubToken($settings) !== '')) {
        return $api;
    }
    if ($browser !== '') {
        return $browser;
    }
    return $api !== '' ? $api : null;
}

/**
 * @param array<string,mixed> $release
 * @return array<string,mixed>|null
 */
function appUpdaterFindReleaseAsset(array $release, string $assetName): ?array
{
    $want = strtolower(trim($assetName));
    if ($want === '' || empty($release['assets']) || !is_array($release['assets'])) {
        return null;
    }
    foreach ($release['assets'] as $asset) {
        if (!is_array($asset)) {
            continue;
        }
        $name = strtolower((string) ($asset['name'] ?? ''));
        if ($name === $want) {
            return $asset;
        }
    }
    return null;
}

function appUpdaterLocalPackagePath(): string
{
    return appUpdaterDir() . DIRECTORY_SEPARATOR . 'updates' . DIRECTORY_SEPARATOR . 'pos-update.zip';
}

function appUpdaterUpdatesDir(): string
{
    return appUpdaterDir() . DIRECTORY_SEPARATOR . 'updates';
}

/**
 * Newest timestamped package path, if any (pos-update-YYYYMMDD-HHMMSS.zip).
 */
function appUpdaterLatestStampedPackagePath(): ?string
{
    $dir = appUpdaterUpdatesDir();
    if (!is_dir($dir)) {
        return null;
    }
    $matches = glob($dir . DIRECTORY_SEPARATOR . 'pos-update-*.zip') ?: [];
    if ($matches === []) {
        return null;
    }
    usort($matches, static function ($a, $b) {
        return filemtime($b) <=> filemtime($a);
    });
    return $matches[0];
}

/**
 * @return array{exists:bool,path:string,stamped_path:string,size:int,modified:string,readable:bool}
 */
function appUpdaterLocalPackageInfo(): array
{
    $path = appUpdaterLocalPackagePath();
    $stamped = appUpdaterLatestStampedPackagePath();
    $exists = is_file($path);
    $reportPath = $stamped !== null
        ? (APP_UPDATER_DIR_NAME . '/updates/' . basename($stamped))
        : (APP_UPDATER_DIR_NAME . '/updates/pos-update.zip');
    $sizeSource = $exists ? $path : ($stamped ?? '');
    return [
        'exists' => $exists || ($stamped !== null && is_file($stamped)),
        'path' => $reportPath,
        'stamped_path' => $stamped !== null ? (APP_UPDATER_DIR_NAME . '/updates/' . basename($stamped)) : '',
        'latest_path' => APP_UPDATER_DIR_NAME . '/updates/pos-update.zip',
        'size' => ($sizeSource !== '' && is_file($sizeSource)) ? (int) filesize($sizeSource) : 0,
        'modified' => ($sizeSource !== '' && is_file($sizeSource)) ? date('c', (int) filemtime($sizeSource)) : '',
        'readable' => ($exists && is_readable($path)) || ($stamped !== null && is_readable($stamped)),
    ];
}

/**
 * @return array{ok:bool,error:?string,output?:string}
 */
function appUpdaterBuildLocalPackage(): array
{
    $ps1 = appUpdaterDir() . DIRECTORY_SEPARATOR . 'build_update_zip.ps1';
    if (!is_file($ps1)) {
        return ['ok' => false, 'error' => 'build_update_zip.ps1 was not found in updater/.'];
    }

    $powershell = getenv('SystemRoot');
    if (!is_string($powershell) || $powershell === '') {
        $powershell = 'C:\\Windows';
    }
    $powershell .= DIRECTORY_SEPARATOR . 'System32' . DIRECTORY_SEPARATOR . 'WindowsPowerShell' . DIRECTORY_SEPARATOR . 'v1.0' . DIRECTORY_SEPARATOR . 'powershell.exe';
    if (!is_file($powershell)) {
        return ['ok' => false, 'error' => 'PowerShell was not found on this server. Run updater/build_update_zip.bat manually.'];
    }

    $cmd = escapeshellarg($powershell) . ' -NoProfile -ExecutionPolicy Bypass -File ' . escapeshellarg($ps1);
    appUpdaterProgress('build', 'Building local update zip (this may take a minute)…', null);
    $output = [];
    $exitCode = 1;
    if (function_exists('exec')) {
        exec($cmd . ' 2>&1', $output, $exitCode);
    } else {
        return ['ok' => false, 'error' => 'PHP exec() is disabled — run updater/build_update_zip.bat on the server.'];
    }

    $info = appUpdaterLocalPackageInfo();
    if ($exitCode !== 0 || !$info['exists']) {
        return [
            'ok' => false,
            'error' => 'Package build failed (exit ' . $exitCode . ').',
            'output' => implode("\n", $output),
        ];
    }

    return [
        'ok' => true,
        'error' => null,
        'output' => implode("\n", $output),
        'package' => $info,
    ];
}

function appUpdaterFormatBytesShort(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / 1048576, 2) . ' MB';
}

/**
 * @param string[] $headers
 * @return array{ok:bool,status:int,body:string,error:?string}
 */
function appUpdaterHttpRequest(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 120): array
{
    $method = strtoupper(trim($method));
    $allHeaders = appUpdaterMergeHeaders([
        'User-Agent: EasyStock-POS-Updater',
        'Accept: application/vnd.github+json',
    ], $headers);

    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'cURL is required for GitHub uploads.'];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $allHeaders,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $responseBody = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($responseBody === false) {
        return ['ok' => false, 'status' => $status, 'body' => '', 'error' => $error ?: 'HTTP request failed'];
    }

    return [
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'body' => $responseBody,
        'error' => ($status >= 200 && $status < 300) ? null : ('HTTP ' . $status),
    ];
}

/**
 * @return array{ok:bool,error:?string,releases?:array<int,array<string,mixed>>}
 */
function appUpdaterListReleases(int $perPage = 15): array
{
    $settings = appUpdaterLoadSettings();
    $tokenError = appUpdaterRequireGitHubToken($settings);
    if ($tokenError !== null) {
        return ['ok' => false, 'error' => $tokenError];
    }

    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $perPage = max(1, min(30, $perPage));
    $url = "https://api.github.com/repos/{$owner}/{$repo}/releases?per_page={$perPage}";
    $res = appUpdaterHttpGet($url, appUpdaterGitHubApiHeaders($settings), 60);
    if (!$res['ok']) {
        return [
            'ok' => false,
            'error' => appUpdaterRemoteAccessDeniedMessage((int) $res['status'], (string) $res['body'], $settings),
        ];
    }
    $data = json_decode($res['body'], true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'Unexpected GitHub releases response.'];
    }

    $assetName = trim((string) ($settings['release_asset_name'] ?? 'pos-update.zip'));
    $releases = [];
    foreach ($data as $row) {
        if (!is_array($row)) {
            continue;
        }
        $tag = (string) ($row['tag_name'] ?? '');
        $asset = appUpdaterFindReleaseAsset($row, $assetName);
        $releases[] = [
            'id' => (int) ($row['id'] ?? 0),
            'tag' => $tag,
            'name' => (string) ($row['name'] ?? $tag),
            'draft' => !empty($row['draft']),
            'prerelease' => !empty($row['prerelease']),
            'published_at' => (string) ($row['published_at'] ?? ''),
            'html_url' => (string) ($row['html_url'] ?? ''),
            'has_package_asset' => $asset !== null,
            'asset_size' => $asset !== null ? (int) ($asset['size'] ?? 0) : 0,
            'asset_download_count' => $asset !== null ? (int) ($asset['download_count'] ?? 0) : 0,
        ];
    }

    return ['ok' => true, 'error' => null, 'releases' => $releases, 'asset_name' => $assetName];
}

/**
 * @param array<string,mixed> $input tag_name, name, body, draft, prerelease
 * @return array{ok:bool,error:?string,release?:array<string,mixed>}
 */
function appUpdaterPublishReleasePackage(array $input): array
{
    $settings = appUpdaterLoadSettings();
    if (appUpdaterResolveGitHubToken($settings) === '') {
        return ['ok' => false, 'error' => appUpdaterMissingTokenMessage()];
    }

    $tag = trim((string) ($input['tag_name'] ?? ''));
    if ($tag === '') {
        return ['ok' => false, 'error' => 'Release tag is required (example: v1.2.0).'];
    }

    $buildFirst = !empty($input['build_first']);
    if ($buildFirst) {
        $built = appUpdaterBuildLocalPackage();
        if (!$built['ok']) {
            return ['ok' => false, 'error' => $built['error'] ?? 'Could not build local package.'];
        }
    }

    $zipPath = appUpdaterLocalPackagePath();
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        return ['ok' => false, 'error' => 'Local package not found. Build it first (updater/updates/pos-update.zip).'];
    }

    $ownerRaw = trim((string) $settings['github_owner']);
    $repoRaw = trim((string) $settings['github_repo']);
    $repoLabel = $ownerRaw . '/' . $repoRaw;
    $owner = rawurlencode($ownerRaw);
    $repo = rawurlencode($repoRaw);
    $apiHeaders = appUpdaterGitHubApiHeaders($settings);
    $headers = appUpdaterMergeHeaders($apiHeaders, ['Content-Type: application/json']);

    appUpdaterProgress('upload', 'Finding or creating GitHub release…', null);

    $releaseId = 0;
    $lookupUrl = "https://api.github.com/repos/{$owner}/{$repo}/releases/tags/" . rawurlencode($tag);
    $lookup = appUpdaterHttpGet($lookupUrl, $apiHeaders, 60);
    if ($lookup['ok']) {
        $existing = json_decode($lookup['body'], true);
        if (is_array($existing) && !empty($existing['id'])) {
            $releaseId = (int) $existing['id'];
        }
    }

    if ($releaseId <= 0) {
        $payload = json_encode([
            'tag_name' => $tag,
            'name' => (string) ($input['name'] ?? $tag),
            'body' => (string) ($input['body'] ?? 'POS update package (pos-update.zip).'),
            'draft' => !empty($input['draft']),
            'prerelease' => !empty($input['prerelease']),
        ], JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return ['ok' => false, 'error' => 'Could not encode release payload.'];
        }
        $createUrl = "https://api.github.com/repos/{$owner}/{$repo}/releases";
        $created = appUpdaterHttpRequest('POST', $createUrl, $headers, $payload, 120);
        if (!$created['ok']) {
            $detail = appUpdaterGitHubErrorMessage($created['body'], $created['error'] ?? 'Create release failed.');
            return [
                'ok' => false,
                'error' => $detail . " (repo: {$repoLabel}). Token needs permission to create releases on this repository.",
            ];
        }
        $release = json_decode($created['body'], true);
        if (!is_array($release) || empty($release['id'])) {
            return ['ok' => false, 'error' => 'GitHub did not return a release id.'];
        }
        $releaseId = (int) $release['id'];
    } else {
        $release = json_decode($lookup['body'], true);
    }

    $assetName = trim((string) ($settings['release_asset_name'] ?? 'pos-update.zip'));
    if ($assetName === '') {
        $assetName = 'pos-update.zip';
    }

    if (is_array($release) && !empty($release['assets']) && is_array($release['assets'])) {
        foreach ($release['assets'] as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            if (strtolower((string) ($asset['name'] ?? '')) !== strtolower($assetName)) {
                continue;
            }
            $assetId = (int) ($asset['id'] ?? 0);
            if ($assetId > 0) {
                $deleteUrl = "https://api.github.com/repos/{$owner}/{$repo}/releases/assets/{$assetId}";
                appUpdaterHttpRequest('DELETE', $deleteUrl, appUpdaterAuthHeaders($settings), null, 60);
            }
        }
    }

    $upload = appUpdaterUploadReleaseAssetFile($releaseId, $zipPath, $assetName, $settings);
    if (!$upload['ok']) {
        return $upload;
    }

    appUpdaterProgress('upload', 'Upload finished.', 100);

    $uploaded = $upload['asset'] ?? [];
    return [
        'ok' => true,
        'error' => null,
        'release' => [
            'id' => $releaseId,
            'tag' => $tag,
            'html_url' => is_array($release) ? (string) ($release['html_url'] ?? '') : '',
            'asset_name' => $assetName,
            'asset_size' => (int) ($uploaded['size'] ?? filesize($zipPath)),
            'asset_url' => (string) ($uploaded['browser_download_url'] ?? ''),
        ],
    ];
}

/**
 * @return array{ok:bool,error:?string,asset?:array<string,mixed>}
 */
function appUpdaterUploadReleaseAssetFile(int $releaseId, string $filePath, string $assetName, array $settings): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'cURL is required to upload release assets.'];
    }
    $token = appUpdaterResolveGitHubToken($settings);
    if ($token === '') {
        return ['ok' => false, 'error' => 'GitHub token missing.'];
    }
    if (!is_file($filePath) || !is_readable($filePath)) {
        return ['ok' => false, 'error' => 'Package file is not readable.'];
    }

    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $url = 'https://uploads.github.com/repos/' . $owner . '/' . $repo . '/releases/' . $releaseId
        . '/assets?name=' . rawurlencode($assetName);

    $size = filesize($filePath);
    if ($size === false) {
        return ['ok' => false, 'error' => 'Could not read package file size.'];
    }

    appUpdaterProgress('upload', 'Uploading pos-update.zip (' . round($size / 1048576, 1) . ' MB)…', 0);

    $fp = fopen($filePath, 'rb');
    if ($fp === false) {
        return ['ok' => false, 'error' => 'Could not open package file for upload.'];
    }

    $lastProgressAt = 0.0;
    $progressFn = static function ($resource, $downloadTotal, $downloaded, $uploadTotal, $uploaded) use (&$lastProgressAt) {
        unset($resource, $downloadTotal, $downloaded);
        if ($uploadTotal <= 0) {
            return 0;
        }
        $now = microtime(true);
        if ($now - $lastProgressAt < 0.25 && $uploaded < $uploadTotal) {
            return 0;
        }
        $lastProgressAt = $now;
        $pct = (int) floor(($uploaded / $uploadTotal) * 100);
        appUpdaterProgress('upload', 'Uploading…', min(100, max(0, $pct)));
        return 0;
    };

    $ch = curl_init($url);
    $uploadCurlOpts = [
        CURLOPT_UPLOAD => true,
        CURLOPT_INFILE => $fp,
        CURLOPT_INFILESIZE => $size,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 0,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/zip',
            'Accept: application/vnd.github+json',
            'User-Agent: EasyStock-POS-Updater',
        ],
        CURLOPT_SSL_VERIFYPEER => true,
    ];
    appUpdaterApplyCurlProgressOptions($uploadCurlOpts, $progressFn);
    curl_setopt_array($ch, $uploadCurlOpts);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if ($body === false || $status < 200 || $status >= 300) {
        return [
            'ok' => false,
            'error' => appUpdaterGitHubErrorMessage(is_string($body) ? $body : '', $err ?: ('Upload failed (HTTP ' . $status . ')')),
        ];
    }

    $asset = json_decode($body, true);
    if (!is_array($asset)) {
        return ['ok' => false, 'error' => 'Upload succeeded but response was invalid.'];
    }

    return ['ok' => true, 'error' => null, 'asset' => $asset];
}

function appUpdaterGitHubErrorMessage(string $body, string $fallback): string
{
    $data = json_decode($body, true);
    if (is_array($data) && !empty($data['message']) && is_string($data['message'])) {
        $msg = $data['message'];
        if (!empty($data['errors']) && is_array($data['errors'])) {
            $parts = [];
            foreach ($data['errors'] as $err) {
                if (is_array($err) && !empty($err['message'])) {
                    $parts[] = (string) $err['message'];
                }
            }
            if ($parts !== []) {
                $msg .= ' — ' . implode('; ', $parts);
            }
        }
        return $msg;
    }
    return $fallback;
}

/**
 * @param array<string,mixed> $input
 * @return array{ok:bool,error:?string}
 */
function appUpdaterSaveDashboardSettings(array $input): array
{
    $settings = appUpdaterLoadSettings();
    if (isset($input['github_owner'])) {
        $owner = trim((string) $input['github_owner']);
        if ($owner !== '') {
            $settings['github_owner'] = $owner;
        }
    }
    if (isset($input['github_repo'])) {
        $repo = trim((string) $input['github_repo']);
        if ($repo !== '') {
            $settings['github_repo'] = $repo;
        }
    }
    if (isset($input['github_branch'])) {
        $branch = trim((string) $input['github_branch']);
        if ($branch !== '') {
            $settings['github_branch'] = $branch;
        }
    }
    if (isset($input['release_asset_name'])) {
        $asset = trim((string) $input['release_asset_name']);
        if ($asset !== '') {
            $settings['release_asset_name'] = $asset;
        }
    }
    if (array_key_exists('github_token', $input)) {
        $token = trim((string) $input['github_token']);
        if ($token !== '') {
            $settings['github_token'] = $token;
        }
    }
    if (array_key_exists('github_private', $input)) {
        $settings['github_private'] = !empty($input['github_private']);
    }

    if (!appUpdaterSaveSettings($settings)) {
        return ['ok' => false, 'error' => 'Could not save updater settings.'];
    }

    return ['ok' => true, 'error' => null, 'status' => appUpdaterStatusPayload()];
}

/**
 * Download latest release package asset to a temp file.
 *
 * @return array{ok:bool,error:?string,path?:string,filename?:string,size?:int}
 */
/**
 * Build a remote descriptor from a GitHub release API object.
 *
 * @param array<string,mixed> $data
 * @return array<string,mixed>
 */
function appUpdaterRemoteFromReleaseData(array $data, array $settings, bool $resolveSha = true): array
{
    $tag = (string) ($data['tag_name'] ?? '');
    $sha = null;
    if ($resolveSha) {
        $sha = appUpdaterResolveCommitSha($tag, $settings);
        if ($sha === null && !empty($data['target_commitish'])) {
            $sha = appUpdaterResolveCommitSha((string) $data['target_commitish'], $settings);
        }
    } else {
        $target = trim((string) ($data['target_commitish'] ?? ''));
        if (appUpdaterLooksLikeCommitSha($target)) {
            $sha = strtolower($target);
        }
    }
    if ($sha === null || $sha === '') {
        $sha = $tag;
    }

    $assetName = trim((string) ($settings['release_asset_name'] ?? 'pos-update.zip'));
    if ($assetName === '') {
        $assetName = 'pos-update.zip';
    }
    $asset = appUpdaterFindReleaseAsset($data, $assetName);

    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $zipUrl = !empty($data['zipball_url'])
        ? (string) $data['zipball_url']
        : "https://api.github.com/repos/{$owner}/{$repo}/zipball/" . rawurlencode($tag);
    $packageSource = 'zipball';
    $releaseAssetUrl = null;
    $releaseAssetSize = 0;
    $assetDownloadUrl = appUpdaterReleaseAssetDownloadUrl($asset);
    if ($assetDownloadUrl !== null) {
        $zipUrl = $assetDownloadUrl;
        $packageSource = 'release_asset';
        $releaseAssetUrl = $assetDownloadUrl;
        $releaseAssetSize = (int) ($asset['size'] ?? 0);
    }

    return [
        'ok' => true,
        'error' => null,
        'source' => 'release',
        'sha' => $sha,
        'tag' => $tag,
        'name' => (string) ($data['name'] ?? $tag),
        'zip_url' => $zipUrl,
        'package_source' => $packageSource,
        'release_asset_name' => $asset !== null ? $assetName : '',
        'release_asset_url' => $releaseAssetUrl,
        'release_asset_size' => $releaseAssetSize,
        'published_at' => (string) ($data['published_at'] ?? ''),
    ];
}

/**
 * Resolve a specific release tag on GitHub.
 *
 * @return array{ok:bool,error:?string,source:?string,sha:?string,tag:?string,name:?string,zip_url:?string,published_at:?string,package_source?:string,release_asset_url?:?string,release_asset_size?:int}
 */
function appUpdaterCheckRemoteTag(string $tag, bool $resolveSha = true): array
{
    $tag = trim($tag);
    if ($tag === '') {
        return ['ok' => false, 'error' => 'Release tag is required.', 'source' => null, 'sha' => null, 'tag' => null, 'name' => null, 'zip_url' => null, 'published_at' => null];
    }

    $settings = appUpdaterLoadSettings();
    $tokenError = appUpdaterRequireGitHubToken($settings);
    if ($tokenError !== null) {
        return [
            'ok' => false,
            'error' => $tokenError,
            'source' => null,
            'sha' => null,
            'tag' => null,
            'name' => null,
            'zip_url' => null,
            'published_at' => null,
        ];
    }

    $owner = rawurlencode((string) $settings['github_owner']);
    $repo = rawurlencode((string) $settings['github_repo']);
    $url = "https://api.github.com/repos/{$owner}/{$repo}/releases/tags/" . rawurlencode($tag);
    $res = appUpdaterHttpGet($url, appUpdaterGitHubApiHeaders($settings), 60);
    if (!$res['ok']) {
        return [
            'ok' => false,
            'error' => appUpdaterRemoteAccessDeniedMessage((int) $res['status'], (string) $res['body'], $settings),
            'source' => null,
            'sha' => null,
            'tag' => null,
            'name' => null,
            'zip_url' => null,
            'published_at' => null,
        ];
    }
    $data = json_decode($res['body'], true);
    if (!is_array($data) || empty($data['tag_name'])) {
        return ['ok' => false, 'error' => 'Unexpected GitHub release response.', 'source' => null, 'sha' => null, 'tag' => null, 'name' => null, 'zip_url' => null, 'published_at' => null];
    }

    return appUpdaterRemoteFromReleaseData($data, $settings, $resolveSha);
}

/**
 * Save downloaded release package to updater/updates/ with a timestamped name
 * and refresh pos-update.zip as the latest alias.
 *
 * Always resolves GitHub /releases/latest (not a cached tag or caller-supplied tag).
 *
 * @return array{ok:bool,error:?string,package?:array<string,mixed>,remote?:array<string,mixed>}
 */
function appUpdaterDownloadReleasePackageToLocal(?string $tag = null): array
{
    unset($tag);
    $settings = appUpdaterLoadSettings();
    $tokenError = appUpdaterRequireGitHubToken($settings);
    if ($tokenError !== null) {
        return ['ok' => false, 'error' => $tokenError];
    }

    appUpdaterProgress('resolve', 'Looking up latest release on GitHub…', null);
    $remote = appUpdaterCheckRemote($settings, false);
    if (empty($remote['ok'])) {
        return ['ok' => false, 'error' => $remote['error'] ?? 'Could not resolve release.'];
    }

    $packageSource = (string) ($remote['package_source'] ?? 'zipball');
    if ($packageSource === 'zipball') {
        appUpdaterProgress(
            'resolve',
            'No pos-update.zip on this release — downloading full source archive (slower). Upload with option 7 for faster downloads.',
            null
        );
    } else {
        $sizeHint = (int) ($remote['release_asset_size'] ?? 0);
        $sizeLabel = $sizeHint > 0 ? (' (' . round($sizeHint / 1048576, 1) . ' MB)') : '';
        appUpdaterProgress('resolve', 'Release package found' . $sizeLabel . '.', null);
    }

    $dir = appUpdaterUpdatesDir();
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create updater/updates folder.'];
    }

    $stamp = date('Ymd-His');
    $stamped = $dir . DIRECTORY_SEPARATOR . 'pos-update-' . $stamp . '.zip';
    $latest = appUpdaterLocalPackagePath();
    if (is_file($stamped)) {
        @unlink($stamped);
    }

    $url = (string) ($remote['release_asset_url'] ?? '');
    if ($url === '') {
        $url = (string) ($remote['zip_url'] ?? '');
    }
    if ($url === '') {
        return ['ok' => false, 'error' => 'No downloadable zip URL was found on the latest release.'];
    }

    $dl = appUpdaterDownloadFile($url, $stamped, [], 900);
    if (!$dl['ok']) {
        return ['ok' => false, 'error' => $dl['error'] ?? 'Download failed.'];
    }

    if (is_file($latest)) {
        @unlink($latest);
    }
    if (!@copy($stamped, $latest)) {
        return ['ok' => false, 'error' => 'Could not refresh updater/updates/pos-update.zip.'];
    }

    appUpdaterProgress('save', 'Saved to updater/updates/.', 100);

    return [
        'ok' => true,
        'error' => null,
        'package' => appUpdaterLocalPackageInfo(),
        'remote' => $remote,
    ];
}

function appUpdaterDownloadLatestReleaseAssetToTemp(?array $remote = null): array
{
    $settings = appUpdaterLoadSettings();
    if ($remote === null) {
        $remote = appUpdaterCheckRemote($settings);
    }
    if (empty($remote['ok'])) {
        return ['ok' => false, 'error' => $remote['error'] ?? 'Could not resolve remote release.'];
    }

    $url = (string) ($remote['release_asset_url'] ?? '');
    if ($url === '') {
        $url = (string) ($remote['zip_url'] ?? '');
    }
    if ($url === '') {
        return ['ok' => false, 'error' => 'No downloadable zip URL was found on the latest release.'];
    }

    $tmp = appUpdaterDir() . DIRECTORY_SEPARATOR . APP_UPDATER_TMP_DIR;
    if (!is_dir($tmp) && !@mkdir($tmp, 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create temp folder.'];
    }

    $filename = (string) ($settings['release_asset_name'] ?? 'pos-update.zip');
    if ($filename === '') {
        $filename = 'pos-update.zip';
    }
    $dest = $tmp . DIRECTORY_SEPARATOR . $filename;
    if (is_file($dest)) {
        @unlink($dest);
    }

    $dl = appUpdaterDownloadFile($url, $dest, appUpdaterAuthHeaders($settings), 900);
    if (!$dl['ok']) {
        return ['ok' => false, 'error' => $dl['error'] ?? 'Download failed.'];
    }

    return [
        'ok' => true,
        'error' => null,
        'path' => $dest,
        'filename' => $filename,
        'size' => (int) filesize($dest),
        'remote' => $remote,
    ];
}

/**
 * Apply a full zip package downloaded from GitHub.
 *
 * @return array{ok:bool,error:?string,mode?:string,copied?:int,deleted?:int,skipped?:int,failed?:int,errors?:string[],remote?:array}
 */
function appUpdaterApplyFullZipPackage(string $url, array $remote, array $settings, string $mode = 'full'): array
{
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'error' => 'PHP ZipArchive extension is required for full package updates.'];
    }

    $headSha = strtolower((string) ($remote['sha'] ?? ''));

    $root = appUpdaterRoot();
    $tmpBase = appUpdaterDir() . DIRECTORY_SEPARATOR . APP_UPDATER_TMP_DIR;
    if (is_dir($tmpBase)) {
        appUpdaterRemoveTree($tmpBase);
    }
    if (!@mkdir($tmpBase, 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create temporary update folder.'];
    }

    $zipPath = $tmpBase . DIRECTORY_SEPARATOR . 'update.zip';
    $extractDir = $tmpBase . DIRECTORY_SEPARATOR . 'extract';
    if (!@mkdir($extractDir, 0755, true)) {
        appUpdaterRemoveTree($tmpBase);
        return ['ok' => false, 'error' => 'Could not create extract folder.'];
    }

    $download = appUpdaterDownloadFile(
        $url,
        $zipPath,
        appUpdaterAuthHeaders($settings),
        900
    );
    if (!$download['ok']) {
        appUpdaterRemoveTree($tmpBase);
        return ['ok' => false, 'error' => $download['error']];
    }

    $zip = new ZipArchive();
    $opened = $zip->open($zipPath);
    if ($opened !== true) {
        appUpdaterRemoveTree($tmpBase);
        return ['ok' => false, 'error' => 'Could not open downloaded zip (code ' . $opened . ').'];
    }
    if (!$zip->extractTo($extractDir)) {
        $zip->close();
        appUpdaterRemoveTree($tmpBase);
        return ['ok' => false, 'error' => 'Could not extract update zip.'];
    }
    $zip->close();

    $sourceRoot = appUpdaterFindExtractRoot($extractDir);
    if ($sourceRoot === null || !is_dir($sourceRoot)) {
        appUpdaterRemoveTree($tmpBase);
        return ['ok' => false, 'error' => 'Unexpected zip layout — no source root found.'];
    }

    $stats = appUpdaterCopyTree($sourceRoot, $root);
    appUpdaterRemoveTree($tmpBase);

    if ($stats['failed'] > 0 && $stats['copied'] === 0) {
        return [
            'ok' => false,
            'error' => 'Update failed — no files could be copied.',
            'mode' => $mode,
            'copied' => $stats['copied'],
            'deleted' => 0,
            'skipped' => $stats['skipped'],
            'failed' => $stats['failed'],
            'errors' => $stats['errors'],
            'remote' => $remote,
        ];
    }

    $settings = appUpdaterLoadSettings();
    if ($headSha !== '') {
        $settings['installed_sha'] = $headSha;
    } elseif (!empty($remote['sha'])) {
        $settings['installed_sha'] = (string) $remote['sha'];
    }
    $settings['installed_tag'] = (string) ($remote['tag'] ?? '');
    $settings['installed_at'] = date('c');
    appUpdaterSaveSettings($settings);

    return [
        'ok' => true,
        'error' => null,
        'mode' => $mode,
        'copied' => $stats['copied'],
        'deleted' => 0,
        'skipped' => $stats['skipped'],
        'failed' => $stats['failed'],
        'errors' => $stats['errors'],
        'remote' => $remote,
    ];
}

/**
 * Open a SQLite database under the install root.
 */
function appUpdaterOpenLocalSqlite(string $basename): ?PDO
{
    $path = appUpdaterRoot() . DIRECTORY_SEPARATOR . $basename;
    if (!is_file($path)) {
        return null;
    }
    try {
        $db = new PDO('sqlite:' . $path);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA foreign_keys = ON');
        return $db;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Require a helper file from install root if present.
 */
function appUpdaterRequireInstallFile(string $relative): bool
{
    $path = appUpdaterRoot() . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relative);
    if (!is_file($path)) {
        return false;
    }
    require_once $path;
    return true;
}

/**
 * Run one named schema step; catches errors so other steps still run.
 *
 * @return array{name:string,db:string,ok:bool,skipped:bool,error:?string}
 */
function appUpdaterRunSchemaStep(string $name, string $dbLabel, callable $fn): array
{
    try {
        $fn();
        return ['name' => $name, 'db' => $dbLabel, 'ok' => true, 'skipped' => false, 'error' => null];
    } catch (Throwable $e) {
        return [
            'name' => $name,
            'db' => $dbLabel,
            'ok' => false,
            'skipped' => false,
            'error' => $e->getMessage(),
        ];
    }
}

/**
 * Apply all known ensure_* / schema helpers so local DBs match the latest code.
 *
 * @return array{ok:bool,error:?string,ran:int,failed:int,skipped:int,steps:array<int,array<string,mixed>>}
 */
function appUpdaterUpdateDatabaseSchema(): array
{
    @set_time_limit(0);
    $root = appUpdaterRoot();
    $steps = [];

    $pos = appUpdaterOpenLocalSqlite('pos.db');
    $user = appUpdaterOpenLocalSqlite('user.db');
    $info = appUpdaterOpenLocalSqlite('info.db');

    if ($pos === null && $user === null && $info === null) {
        return [
            'ok' => false,
            'error' => 'No local databases found (pos.db / user.db / info.db) under ' . $root,
            'ran' => 0,
            'failed' => 0,
            'skipped' => 0,
            'steps' => [],
        ];
    }

    // --- pos.db ---
    if ($pos instanceof PDO) {
        $posJobs = [
            ['ensure_laybye_schema.php', 'ensureLaybyeSchema', 'Lay-bye schema'],
            ['ensure_recipe_schema.php', 'ensureRecipeSchema', 'Recipe / combo schema'],
            ['ensure_invoicing_schema.php', 'ensureInvoicingSchema', 'Invoicing schema'],
            ['ensure_purchase_order_schema.php', 'ensurePurchaseOrderSchema', 'Purchase order schema'],
            ['ensure_product_report_schema.php', 'ensureProductReportSchema', 'Product report schema'],
            ['ensure_product_discount_schema.php', 'ensureProductDiscountSchema', 'Product discount / deal columns'],
            ['ensure_product_updated_at_schema.php', 'ensureProductUpdatedAtSchema', 'Product updated_at'],
            ['ensure_product_settings_schema.php', 'ensureProductSettingsSchema', 'Product settings columns'],
            ['ensure_eft_payments_source_schema.php', 'ensureEftPaymentsSourceSchema', 'EFT payments source column'],
            ['ensure_orders_tab_snapshot_columns.php', 'ensure_orders_tab_snapshot_columns', 'Orders tab snapshot columns'],
            ['includes/cashup_records_schema_helper.php', 'ensureCashupRecordsSchema', 'Cash-up records schema'],
            ['includes/product_price_change_lib.php', 'ensureProductPriceChangesSchema', 'Product price change log'],
            ['product_deletion_helper.php', 'ensureDeletedProductsSchema', 'Deleted products archive'],
            ['expense_deletion_helper.php', 'ensureDeletedExpensesSchema', 'Deleted expenses archive'],
            ['medical_aid_lib.php', 'ensureMedicalAidSchema', 'Medical aid schema'],
            ['tab_restore_helper.php', 'tab_restore_ensure_tab_payments_schema', 'Tab payments tables'],
            ['includes/report_transaction_edit_audit_helper.php', 'ensureReportTransactionEditsSchema', 'Report transaction edits'],
            ['report_amount_override_helper.php', 'raoEnsureSchema', 'Report amount overrides'],
            ['ensure_tab_gratuity_columns.php', 'ensureTabGratuityColumns', 'Tab gratuity columns'],
            ['ensure_orders_gratuity_columns.php', 'ensure_orders_gratuity_columns', 'Orders gratuity columns'],
            ['ensure_tab_payments_mixed_migration.php', 'ensureTabPaymentsAllowsMixedPaymentMethod', 'Tab payments mixed method'],
            ['ensure_stock_changes_username.php', 'ensureStockChangesUsernameColumnPdo', 'Stock changes username'],
            ['terminal_helper.php', 'ensureTerminalSchema', 'Terminal schema'],
            ['void_transaction_helper.php', 'ensureVoidTransactionsExtendedSchema', 'Void transactions schema'],
            ['tab_item_permissions_helper.php', 'ensureTabItemPermissionsSchema', 'Tab item permissions'],
            ['recipe_stock_helper.php', 'ensureRecipeTables', 'Legacy recipe tables'],
        ];

        foreach ($posJobs as [$file, $fn, $label]) {
            if (!appUpdaterRequireInstallFile($file) || !function_exists($fn)) {
                $steps[] = ['name' => $label, 'db' => 'pos.db', 'ok' => true, 'skipped' => true, 'error' => 'File or function missing'];
                continue;
            }
            $steps[] = appUpdaterRunSchemaStep($label, 'pos.db', static function () use ($fn, $pos) {
                $fn($pos);
            });
        }

        $steps[] = appUpdaterRunSchemaStep('Damaged goods table', 'pos.db', static function () use ($pos) {
            $pos->exec("CREATE TABLE IF NOT EXISTS damaged_goods (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id INTEGER NOT NULL,
                quantity INTEGER NOT NULL,
                reason TEXT,
                date DATETIME DEFAULT CURRENT_TIMESTAMP
            )");
        });

        // tab_balance_helper has several ensure_* helpers
        if (appUpdaterRequireInstallFile('tab_balance_helper.php')) {
            foreach ([
                'ensure_waitress_can_take_tab_payments_column' => 'Waitress tab payments column',
                'ensure_cashier_can_take_account_payments_column' => 'Cashier account payments column',
                'ensureTabPrepaidBalanceColumn' => 'Tab prepaid balance',
                'ensureTabVoidMarkColumns' => 'Tab void mark columns',
                'ensureTabPendingManagerApprovalColumn' => 'Tab pending manager approval',
                'ensureTabItemVoidMarkColumns' => 'Tab item void mark columns',
            ] as $fn => $label) {
                if (!function_exists($fn)) {
                    $steps[] = ['name' => $label, 'db' => 'pos.db', 'ok' => true, 'skipped' => true, 'error' => 'Function missing'];
                    continue;
                }
                $steps[] = appUpdaterRunSchemaStep($label, 'pos.db', static function () use ($fn, $pos) {
                    $fn($pos);
                });
            }
        }
    } else {
        $steps[] = ['name' => 'Open pos.db', 'db' => 'pos.db', 'ok' => false, 'skipped' => true, 'error' => 'pos.db not found'];
    }

    // --- user.db ---
    if ($user instanceof PDO) {
        if (appUpdaterRequireInstallFile('ensure_user_role_constraint.php') && function_exists('ensureUsersTableSupportsHubbly')) {
            $steps[] = appUpdaterRunSchemaStep('User roles (waitress/hubbly)', 'user.db', static function () use ($user) {
                ensureUsersTableSupportsHubbly($user);
            });
        } else {
            $steps[] = ['name' => 'User roles', 'db' => 'user.db', 'ok' => true, 'skipped' => true, 'error' => 'Helper missing'];
        }
        if (appUpdaterRequireInstallFile('manager_pin_helper.php') && function_exists('ensureManagerVoidPinColumn')) {
            $steps[] = appUpdaterRunSchemaStep('Manager void PIN column', 'user.db', static function () use ($user) {
                ensureManagerVoidPinColumn($user);
            });
        }
        if (appUpdaterRequireInstallFile('userdb_fingerprint_helpers.php') && function_exists('userdb_ensure_fingerprint_columns')) {
            $steps[] = appUpdaterRunSchemaStep('User fingerprint columns', 'user.db', static function () use ($user) {
                userdb_ensure_fingerprint_columns($user);
            });
        }
    } else {
        $steps[] = ['name' => 'Open user.db', 'db' => 'user.db', 'ok' => false, 'skipped' => true, 'error' => 'user.db not found'];
    }

    // --- info.db ---
    if ($info instanceof PDO) {
        if (appUpdaterRequireInstallFile('ensure_invoicing_schema.php') && function_exists('ensureDocumentSettingsSchema')) {
            $steps[] = appUpdaterRunSchemaStep('Document settings', 'info.db', static function () use ($info) {
                ensureDocumentSettingsSchema($info);
            });
        }
        $infoJobs = [
            ['cart_permissions_helper.php', 'ensureCartPermissionsSchema', 'Cart permissions'],
            ['ui_cards_helper.php', 'ensureUiCardsSchema', 'UI cards'],
            ['receipt_header_helper.php', 'ensureBusinessInfoReceiptBrandingSchema', 'Receipt branding'],
            ['database_backup_helper.php', 'ensureDatabaseBackupSettingsSchema', 'Database backup settings'],
        ];
        foreach ($infoJobs as [$file, $fn, $label]) {
            if (!appUpdaterRequireInstallFile($file) || !function_exists($fn)) {
                $steps[] = ['name' => $label, 'db' => 'info.db', 'ok' => true, 'skipped' => true, 'error' => 'File or function missing'];
                continue;
            }
            $steps[] = appUpdaterRunSchemaStep($label, 'info.db', static function () use ($fn, $info) {
                $fn($info);
            });
        }
    } else {
        $steps[] = ['name' => 'Open info.db', 'db' => 'info.db', 'ok' => false, 'skipped' => true, 'error' => 'info.db not found'];
    }

    $active = appUpdaterOpenLocalSqlite('active.db');
    if ($active instanceof PDO) {
        if (appUpdaterRequireInstallFile('activation_helper.php')) {
            $steps[] = appUpdaterRunSchemaStep('Activation schema', 'active.db', static function () use ($active) {
                $exists = (bool) $active->query(
                    "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'software_keys' LIMIT 1"
                )->fetchColumn();
                if (!$exists && function_exists('initializeActivationDatabase')) {
                    initializeActivationDatabase($active);
                } elseif (function_exists('ensureActivationSchema')) {
                    ensureActivationSchema($active);
                }
            });
        }
    } else {
        $steps[] = ['name' => 'Open active.db', 'db' => 'active.db', 'ok' => true, 'skipped' => true, 'error' => 'active.db not found (optional)'];
    }

    $ran = 0;
    $failed = 0;
    $skipped = 0;
    foreach ($steps as $step) {
        if (!empty($step['skipped'])) {
            $skipped++;
            continue;
        }
        if (!empty($step['ok'])) {
            $ran++;
        } else {
            $failed++;
        }
    }

    $settings = appUpdaterLoadSettings();
    $settings['last_schema_update_at'] = date('c');
    $settings['last_schema_update_ok'] = $failed === 0;
    $settings['last_schema_update_ran'] = $ran;
    $settings['last_schema_update_failed'] = $failed;
    appUpdaterSaveSettings($settings);

    return [
        'ok' => $failed === 0,
        'error' => $failed > 0 ? ($failed . ' schema step(s) failed.') : null,
        'ran' => $ran,
        'failed' => $failed,
        'skipped' => $skipped,
        'steps' => $steps,
        'updated_at' => $settings['last_schema_update_at'],
    ];
}
