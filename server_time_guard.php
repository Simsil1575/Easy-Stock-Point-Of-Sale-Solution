<?php
declare(strict_types=1);

/**
 * Loaded via php auto_prepend_file (.htaccess) so every web request validates clock time.
 */
if (defined('TT_SERVER_TIME_GUARD_LOADED')) {
    return;
}
define('TT_SERVER_TIME_GUARD_LOADED', true);

require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/server_time_check.php';
require_once __DIR__ . '/server_time_enforce.php';
app_enforce_system_time();
