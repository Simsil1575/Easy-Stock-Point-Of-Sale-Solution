<?php
/**
 * Trusted wall-clock offset vs PHP time() (Windows system clock).
 * Syncs from NTP with HTTP fallback; caches offset in JSON at repo root.
 */
declare(strict_types=1);

const TT_TIMEZONE = 'Africa/Harare';
const TT_SYNC_INTERVAL_SECONDS = 600;
const TT_NTP_TIMEOUT_SECONDS = 2.0;
const TT_HTTP_TIMEOUT_SECONDS = 5;
const TT_NTP_HOSTS = ['time.windows.com', 'pool.ntp.org'];
const TT_HTTP_TIME_URL = 'https://worldtimeapi.org/api/timezone/Africa/Harare';
const TT_NTP_EPOCH_OFFSET = 2208988800; // 1900-01-01 to 1970-01-01
/** Max allowed difference between PHP wall clock and trusted time before blocking the app. */
const TT_MAX_CLOCK_SKEW_SECONDS = 120;
/** How long a successful clock check may be reused (avoids NTP on every HTTP request). */
const TT_ENFORCE_OK_CACHE_SECONDS = 90;
/** How long a failed clock check is cached before retrying NTP. */
const TT_ENFORCE_FAIL_CACHE_SECONDS = 15;

date_default_timezone_set(TT_TIMEZONE);

/** @var int|null in-request cache */
$GLOBALS['_tt_offset_seconds'] = null;

function tt_cache_path(): string
{
    return dirname(__FILE__) . DIRECTORY_SEPARATOR . 'trusted_time_cache.json';
}

function tt_lock_path(): string
{
    return dirname(__FILE__) . DIRECTORY_SEPARATOR . 'trusted_time_cache.lock';
}

function tt_read_cache_file(): ?array
{
    $path = tt_cache_path();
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

function tt_write_cache_file(array $payload): void
{
    $path = tt_cache_path();
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return;
    }
    @file_put_contents($path, $json, LOCK_EX);
}

function tt_load_offset_from_cache(): int
{
    if ($GLOBALS['_tt_offset_seconds'] !== null) {
        return (int) $GLOBALS['_tt_offset_seconds'];
    }
    $cache = tt_read_cache_file();
    $offset = is_array($cache) ? (int) ($cache['offset_seconds'] ?? 0) : 0;
    $GLOBALS['_tt_offset_seconds'] = $offset;
    return $offset;
}

function tt_set_offset(int $offset): void
{
    $GLOBALS['_tt_offset_seconds'] = $offset;
}

function tt_cache_is_fresh(?array $cache): bool
{
    if ($cache === null) {
        return false;
    }
    $last = (int) ($cache['last_sync_unix'] ?? 0);
    if ($last <= 0) {
        return false;
    }
    return (time() - $last) < TT_SYNC_INTERVAL_SECONDS;
}

function tt_acquire_sync_lock(): bool
{
    $lockPath = tt_lock_path();
    $fp = @fopen($lockPath, 'c+');
    if ($fp === false) {
        return false;
    }
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false;
    }
    $GLOBALS['_tt_lock_fp'] = $fp;
    return true;
}

function tt_release_sync_lock(): void
{
    if (!empty($GLOBALS['_tt_lock_fp']) && is_resource($GLOBALS['_tt_lock_fp'])) {
        flock($GLOBALS['_tt_lock_fp'], LOCK_UN);
        fclose($GLOBALS['_tt_lock_fp']);
        $GLOBALS['_tt_lock_fp'] = null;
    }
}

function tt_fetch_ntp_unix(string $host, float $timeout = TT_NTP_TIMEOUT_SECONDS): ?int
{
    $timeout = max(0.5, min($timeout, 3.0));
    $errno = 0;
    $errstr = '';
    $socket = @fsockopen('udp://' . $host, 123, $errno, $errstr, $timeout);
    if ($socket === false) {
        return null;
    }

    $sec = (int) floor($timeout);
    $usec = (int) round(($timeout - $sec) * 1_000_000);
    stream_set_blocking($socket, true);
    stream_set_timeout($socket, $sec, $usec);

    $packet = str_repeat("\0", 48);
    $packet[0] = "\x1b"; // LI=0, VN=3, Mode=3 (client)

    if (@fwrite($socket, $packet) === false) {
        fclose($socket);
        return null;
    }

    // UDP fread can ignore stream timeout on Windows; wait for readability with a hard cap.
    $read = [$socket];
    $write = null;
    $except = null;
    $selected = @stream_select($read, $write, $except, $sec, $usec);
    if ($selected === false || $selected === 0) {
        fclose($socket);
        return null;
    }

    $response = @fread($socket, 48);
    $meta = stream_get_meta_data($socket);
    fclose($socket);

    if (!empty($meta['timed_out']) || !empty($meta['eof'])) {
        return null;
    }

    if ($response === false || strlen($response) < 44) {
        return null;
    }

    $seconds1900 = unpack('N', substr($response, 40, 4));
    if (!is_array($seconds1900) || !isset($seconds1900[1])) {
        return null;
    }

    $unix = (int) $seconds1900[1] - TT_NTP_EPOCH_OFFSET;
    if ($unix < 946684800) { // before 2000-01-01
        return null;
    }

    return $unix;
}

function tt_http_get(string $url, int $timeout = TT_HTTP_TIMEOUT_SECONDS): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => ['User-Agent: EasyStock-POS-TrustedTime'],
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body !== false && $status >= 200 && $status < 300) {
            return (string) $body;
        }
        return null;
    }

    $ctx = stream_context_create([
        'http' => [
            'timeout' => $timeout,
            'header' => "User-Agent: EasyStock-POS-TrustedTime\r\n",
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    return $body !== false ? (string) $body : null;
}

function tt_fetch_http_unix(): ?int
{
    $body = tt_http_get(TT_HTTP_TIME_URL);
    if ($body === null) {
        return null;
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        return null;
    }
    if (isset($data['unixtime'])) {
        return (int) $data['unixtime'];
    }
    if (!empty($data['datetime']) && is_string($data['datetime'])) {
        $ts = strtotime($data['datetime']);
        return $ts !== false ? $ts : null;
    }
    return null;
}

function tt_perform_sync(): ?array
{
    $localUnix = time();
    $trustedUnix = null;
    $source = 'cache';
    $host = '';

    foreach (TT_NTP_HOSTS as $ntpHost) {
        $trustedUnix = tt_fetch_ntp_unix($ntpHost);
        if ($trustedUnix !== null) {
            $source = 'ntp';
            $host = $ntpHost;
            break;
        }
    }

    if ($trustedUnix === null) {
        $trustedUnix = tt_fetch_http_unix();
        if ($trustedUnix !== null) {
            $source = 'http';
            $host = 'worldtimeapi.org';
        }
    }

    if ($trustedUnix === null) {
        return null;
    }

    return [
        'offset_seconds' => $trustedUnix - $localUnix,
        'last_sync_unix' => $localUnix,
        'trusted_unix_at_sync' => $trustedUnix,
        'local_unix_at_sync' => $localUnix,
        'source' => $source,
        'host' => $host,
    ];
}

function app_refresh_trusted_offset_if_needed(bool $force = false): void
{
    if (!$force && !empty($GLOBALS['_tt_offset_refresh_settled'])) {
        return;
    }

    tt_load_offset_from_cache();
    $cache = tt_read_cache_file();

    if (!$force && tt_cache_is_fresh($cache)) {
        $GLOBALS['_tt_offset_refresh_settled'] = true;
        return;
    }

    if (!$force && !empty($GLOBALS['_tt_sync_attempted_this_request'])) {
        if ($cache !== null) {
            tt_set_offset((int) ($cache['offset_seconds'] ?? 0));
        }
        $GLOBALS['_tt_offset_refresh_settled'] = true;
        return;
    }

    if (!$force && $cache !== null && !tt_cache_is_fresh($cache)) {
        // Stale: try sync; if another worker holds lock, use existing cache.
        if (!tt_acquire_sync_lock()) {
            tt_load_offset_from_cache();
            $GLOBALS['_tt_offset_refresh_settled'] = true;
            return;
        }
    } elseif ($force || $cache === null) {
        if (!tt_acquire_sync_lock()) {
            tt_load_offset_from_cache();
            $GLOBALS['_tt_offset_refresh_settled'] = true;
            return;
        }
    } else {
        $GLOBALS['_tt_offset_refresh_settled'] = true;
        return;
    }

    try {
        // Re-check after lock — another process may have refreshed.
        $cache = tt_read_cache_file();
        if (!$force && tt_cache_is_fresh($cache)) {
            tt_load_offset_from_cache();
            $GLOBALS['_tt_offset_refresh_settled'] = true;
            return;
        }

        $GLOBALS['_tt_sync_attempted_this_request'] = true;
        $payload = tt_perform_sync();
        if ($payload !== null) {
            tt_write_cache_file($payload);
            tt_set_offset((int) $payload['offset_seconds']);
            $GLOBALS['_tt_offset_refresh_settled'] = true;
            return;
        }

        if ($cache !== null) {
            tt_set_offset((int) ($cache['offset_seconds'] ?? 0));
            $age = time() - (int) ($cache['last_sync_unix'] ?? 0);
            if ($age > 86400) {
                error_log('trusted_time: sync failed; using offset cache older than 24h');
            }
            $GLOBALS['_tt_offset_refresh_settled'] = true;
            return;
        }

        tt_set_offset(0);
        $GLOBALS['_tt_offset_refresh_settled'] = true;
    } finally {
        tt_release_sync_lock();
    }
}

function app_trusted_offset_seconds(): int
{
    app_refresh_trusted_offset_if_needed(false);
    return tt_load_offset_from_cache();
}

function app_timestamp(): int
{
    return time() + app_trusted_offset_seconds();
}

function app_now(): DateTimeImmutable
{
    $dt = new DateTimeImmutable('@' . app_timestamp());
    return $dt->setTimezone(new DateTimeZone(TT_TIMEZONE));
}

function app_date(string $format = 'Y-m-d H:i:s'): string
{
    return app_now()->format($format);
}
