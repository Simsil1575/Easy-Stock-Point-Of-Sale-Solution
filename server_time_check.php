<?php
declare(strict_types=1);

/**
 * Clock verification for the server-time guard (separate file so opcode cache
 * cannot serve a stale trusted_time_helper.php without these functions).
 */

if (!defined('TT_MAX_CLOCK_SKEW_SECONDS')) {
    define('TT_MAX_CLOCK_SKEW_SECONDS', 120);
}
if (!defined('TT_ENFORCE_OK_CACHE_SECONDS')) {
    define('TT_ENFORCE_OK_CACHE_SECONDS', 90);
}
if (!defined('TT_ENFORCE_FAIL_CACHE_SECONDS')) {
    define('TT_ENFORCE_FAIL_CACHE_SECONDS', 15);
}

if (!function_exists('tt_enforce_status_path')) {
    function tt_enforce_status_path(): string
    {
        return dirname(__FILE__) . DIRECTORY_SEPARATOR . 'trusted_time_enforce.json';
    }
}

if (!function_exists('tt_read_enforce_status_cache')) {
    function tt_read_enforce_status_cache(): ?array
    {
        $path = tt_enforce_status_path();
        if (!is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }
}

if (!function_exists('tt_write_enforce_status_cache')) {
    function tt_write_enforce_status_cache(array $check): void
    {
        $ok = !empty($check['ok']);
        $ttl = $ok ? TT_ENFORCE_OK_CACHE_SECONDS : TT_ENFORCE_FAIL_CACHE_SECONDS;
        $payload = [
            'checked_at_unix' => time(),
            'expires_at_unix' => time() + $ttl,
            'check' => $check,
        ];
        $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents(tt_enforce_status_path(), $json, LOCK_EX);
        }
    }
}

if (!function_exists('tt_fetch_trusted_unix_live')) {
    function tt_fetch_trusted_unix_live(): ?array
    {
        $hosts = defined('TT_NTP_HOSTS') ? TT_NTP_HOSTS : ['time.windows.com', 'pool.ntp.org'];
        foreach ($hosts as $ntpHost) {
            $trustedUnix = tt_fetch_ntp_unix($ntpHost);
            if ($trustedUnix !== null) {
                return ['unix' => $trustedUnix, 'source' => 'ntp', 'host' => $ntpHost];
            }
        }

        $trustedUnix = tt_fetch_http_unix();
        if ($trustedUnix !== null) {
            return ['unix' => $trustedUnix, 'source' => 'http', 'host' => 'worldtimeapi.org'];
        }

        return null;
    }
}

if (!function_exists('app_verify_system_clock')) {
    function app_verify_system_clock(): array
    {
        $localUnix = time();
        $live = tt_fetch_trusted_unix_live();

        if ($live === null) {
            return [
                'ok' => false,
                'reason' => 'unreachable',
                'local_unix' => $localUnix,
                'trusted_unix' => null,
                'skew_seconds' => null,
                'source' => null,
            ];
        }

        $trustedUnix = (int) $live['unix'];
        $skew = $trustedUnix - $localUnix;

        if (abs($skew) > TT_MAX_CLOCK_SKEW_SECONDS) {
            return [
                'ok' => false,
                'reason' => 'skew',
                'local_unix' => $localUnix,
                'trusted_unix' => $trustedUnix,
                'skew_seconds' => $skew,
                'source' => (string) $live['source'],
            ];
        }

        if (function_exists('tt_write_cache_file') && function_exists('tt_set_offset')) {
            $payload = [
                'offset_seconds' => $skew,
                'last_sync_unix' => $localUnix,
                'trusted_unix_at_sync' => $trustedUnix,
                'local_unix_at_sync' => $localUnix,
                'source' => (string) $live['source'],
                'host' => (string) ($live['host'] ?? ''),
            ];
            tt_write_cache_file($payload);
            tt_set_offset($skew);
        }

        return [
            'ok' => true,
            'reason' => null,
            'local_unix' => $localUnix,
            'trusted_unix' => $trustedUnix,
            'skew_seconds' => $skew,
            'source' => (string) $live['source'],
        ];
    }
}

if (!function_exists('tt_enforce_cached_check_is_usable')) {
    /**
     * Reject cache when the system clock was turned back (e.g. 2026 → 2004).
     * expires_at_unix stays in the "future" after a backward jump, so TTL alone is not enough.
     */
    function tt_enforce_cached_check_is_usable(array $cached, array $check): bool
    {
        $now = time();
        $expires = (int) ($cached['expires_at_unix'] ?? 0);
        if ($expires <= $now) {
            return false;
        }

        $checkedAt = (int) ($cached['checked_at_unix'] ?? 0);
        if ($checkedAt > 0 && $now + 60 < $checkedAt) {
            return false;
        }

        $cachedLocal = (int) ($check['local_unix'] ?? 0);
        if ($cachedLocal > 0 && $now + 60 < $cachedLocal) {
            return false;
        }

        return true;
    }
}

if (!function_exists('app_verify_system_clock_cached')) {
    function app_verify_system_clock_cached(): array
    {
        $cached = tt_read_enforce_status_cache();
        if (is_array($cached)) {
            $check = $cached['check'] ?? null;
            if (is_array($check) && tt_enforce_cached_check_is_usable($cached, $check)) {
                return $check;
            }
        }

        $check = app_verify_system_clock();
        tt_write_enforce_status_cache($check);
        return $check;
    }
}

if (!function_exists('app_format_clock_for_display')) {
    function app_format_clock_for_display(int $unix): string
    {
        $tz = defined('TT_TIMEZONE') ? TT_TIMEZONE : 'Africa/Harare';
        $dt = (new DateTimeImmutable('@' . $unix))->setTimezone(new DateTimeZone($tz));
        return $dt->format('D, j M Y, g:i:s A') . ' (' . $tz . ')';
    }
}
