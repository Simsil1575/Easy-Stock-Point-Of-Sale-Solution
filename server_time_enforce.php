<?php
declare(strict_types=1);

/**
 * HTTP blocking when the system clock is wrong. Loaded after trusted_time_helper.php.
 */

function tt_time_enforce_is_exempt_script(): bool
{
    $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? '')));
    if ($script === '') {
        return false;
    }
    static $exempt = [
        'wrong_server_time.php',
        'server_time_status.php',
    ];
    return in_array($script, $exempt, true);
}

function tt_time_enforce_request_wants_json(): bool
{
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (strpos($accept, 'application/json') !== false) {
        return true;
    }
    $xhr = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    if ($xhr === 'xmlhttprequest') {
        return true;
    }
    $script = basename(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? '')));
  $scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
    if ($script === '') {
        return false;
    }
    if (strpos($scriptPath, '/api/') !== false) {
        return true;
    }
    if (strncmp($script, 'process_', 8) === 0) {
        return true;
    }
    if (substr($script, -8) === '_ajax.php' || substr($script, -4) === '_api.php') {
        return true;
    }
    return false;
}

function app_block_wrong_server_time(array $check): void
{
    $reason = (string) ($check['reason'] ?? 'skew');
    if (tt_time_enforce_request_wants_json()) {
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        echo json_encode([
            'ok' => false,
            'error' => 'server_time_blocked',
            'reason' => $reason,
            'message' => $reason === 'unreachable'
                ? 'Easy Stock cannot verify server time. Check your internet connection and system clock.'
                : 'Easy Stock blocked: this computer\'s date and time are wrong. Fix Windows Date & time, then try again.',
            'local_time' => app_format_clock_for_display((int) ($check['local_unix'] ?? time())),
            'trusted_time' => isset($check['trusted_unix']) && $check['trusted_unix'] !== null
                ? app_format_clock_for_display((int) $check['trusted_unix'])
                : null,
            'skew_seconds' => $check['skew_seconds'] ?? null,
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $qs = http_build_query([
        'reason' => $reason,
        'local' => (int) ($check['local_unix'] ?? time()),
        'trusted' => $check['trusted_unix'] ?? '',
        'skew' => $check['skew_seconds'] ?? '',
    ]);
    if (!headers_sent()) {
        header('Location: /wrong_server_time.php?' . $qs, true, 302);
        header('Cache-Control: no-store');
    }
    exit;
}

function app_enforce_system_time(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    if (defined('TT_SKIP_TIME_ENFORCE') && TT_SKIP_TIME_ENFORCE) {
        return;
    }
    if (defined('TT_TIME_ENFORCE_RAN')) {
        return;
    }
    define('TT_TIME_ENFORCE_RAN', true);

    if (tt_time_enforce_is_exempt_script()) {
        return;
    }

    // Check if time enforcement is disabled in admin settings
    if (!tt_is_time_enforcement_enabled()) {
        return;
    }

    $check = app_verify_system_clock_cached();
    if (!empty($check['ok'])) {
        return;
    }

    app_block_wrong_server_time($check);
}

function tt_is_time_enforcement_enabled(): bool
{
    try {
        require_once __DIR__ . '/database_backup_helper.php';
        $settings = loadDatabaseBackupSettings();
        return !empty($settings['enforce_time_check']);
    } catch (Throwable $e) {
        // If we can't read settings, default to disabled (allow app to work)
        return false;
    }
}
