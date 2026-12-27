<?php
declare(strict_types=1);

define('TT_SKIP_TIME_ENFORCE', true);
require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/server_time_check.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$check = app_verify_system_clock_cached();
echo json_encode([
    'ok' => !empty($check['ok']),
    'reason' => $check['reason'],
    'local_time' => app_format_clock_for_display((int) ($check['local_unix'] ?? time())),
    'trusted_time' => isset($check['trusted_unix']) && $check['trusted_unix'] !== null
        ? app_format_clock_for_display((int) $check['trusted_unix'])
        : null,
    'skew_seconds' => $check['skew_seconds'],
], JSON_UNESCAPED_SLASHES);
