<?php

use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;

/**
 * Load business_info row used for receipt/drawer printing.
 *
 * @return array<string, mixed>
 */
function receipt_load_business_info(): array
{
    static $cached = null;
    if (is_array($cached)) {
        return $cached;
    }

    $defaults = [
        'name' => 'POS SOLUTION',
        'location' => 'Your Business Address',
        'phone' => 'Your Phone Number',
        'footer_text' => 'Thank you for your purchase!',
        'printer_port' => 'COM4',
        'vat_inclusive' => 'exclusive',
        'vat_rate' => 15.0,
    ];

    try {
        require_once __DIR__ . '/receipt_header_helper.php';
        $db = new PDO('sqlite:' . __DIR__ . '/info.db');
        ensureBusinessInfoReceiptBrandingSchema($db);
        $row = $db->query('SELECT * FROM business_info LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $cached = is_array($row) ? array_merge($defaults, $row) : $defaults;
    } catch (Exception $e) {
        $cached = $defaults;
    }

    return $cached;
}

function receipt_windows_printer_cache_file(): string
{
    $dir = __DIR__ . DIRECTORY_SEPARATOR . 'cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    return $dir . DIRECTORY_SEPARATOR . 'windows_printers.json';
}

/**
 * @return array{printers: array<int, array{name: string, port: string, share: string}>, saved_at: int}|null
 */
function receipt_read_windows_printer_disk_cache(bool $allowStale = false): ?array
{
    $path = receipt_windows_printer_cache_file();
    if (!is_file($path)) {
        return null;
    }

    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['printers'], $data['saved_at']) || !is_array($data['printers'])) {
        return null;
    }

    $age = time() - (int) $data['saved_at'];
    if (!$allowStale && $age > 300) {
        return null;
    }

    return $data;
}

/**
 * @param array<int, array{name: string, port: string, share: string}> $printers
 */
function receipt_write_windows_printer_disk_cache(array $printers): void
{
    $payload = json_encode([
        'saved_at' => time(),
        'printers' => $printers,
    ], JSON_UNESCAPED_UNICODE);
    if (!is_string($payload)) {
        return;
    }

    @file_put_contents(receipt_windows_printer_cache_file(), $payload, LOCK_EX);
}

function receipt_exec_command_with_timeout(string $command, int $timeoutSeconds = 4): ?string
{
    if ($timeoutSeconds < 1) {
        $timeoutSeconds = 1;
    }

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = @proc_open($command, $descriptors, $pipes);
    if (!is_resource($process)) {
        return null;
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $deadline = microtime(true) + $timeoutSeconds;
    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $status = proc_get_status($process);
        if (!$status['running']) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) >= $deadline) {
            @proc_terminate($process);
            break;
        }
        usleep(50_000);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    $stdout = trim($stdout);

    return $stdout === '' ? null : $stdout;
}

/**
 * @return array<int, array{name: string, port: string, share: string}>
 */
function receipt_parse_windows_printer_json(?string $json): array
{
    if (!is_string($json) || trim($json) === '') {
        return [];
    }

    $decoded = json_decode(trim($json), true);
    if (!is_array($decoded)) {
        return [];
    }
    if (isset($decoded['Name'])) {
        $decoded = [$decoded];
    }

    $printers = [];
    foreach ($decoded as $row) {
        if (!is_array($row)) {
            continue;
        }
        $name = trim((string) ($row['Name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $printers[] = [
            'name' => $name,
            'port' => trim((string) ($row['PortName'] ?? '')),
            'share' => trim((string) ($row['ShareName'] ?? '')),
        ];
    }

    return $printers;
}

/**
 * Installed Windows printers (per-request, disk, and PowerShell with timeout).
 *
 * @return array<int, array{name: string, port: string, share: string}>
 */
function receipt_list_windows_printers(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $cache = [];
    if (PHP_OS_FAMILY !== 'Windows') {
        return $cache;
    }

    $diskCache = receipt_read_windows_printer_disk_cache(false);
    if ($diskCache !== null) {
        $cache = $diskCache['printers'];
        return $cache;
    }

    $powershell = 'C:\\Windows\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (!is_file($powershell)) {
        $powershell = 'powershell';
    }
    $cmd = $powershell . ' -NoProfile -Command "Get-Printer | Select-Object Name,PortName,ShareName | ConvertTo-Json -Compress"';
    $json = receipt_exec_command_with_timeout($cmd, 4);
    $cache = receipt_parse_windows_printer_json($json);
    if ($cache !== []) {
        receipt_write_windows_printer_disk_cache($cache);
        return $cache;
    }

    $stale = receipt_read_windows_printer_disk_cache(true);
    if ($stale !== null) {
        $cache = $stale['printers'];
    }

    return $cache;
}

/**
 * @return array<string, string> port value => option label
 */
function receipt_printer_port_options(string $selectedPort = '', bool $includeWindowsPrinters = true): array
{
    $selectedPort = trim($selectedPort);
    $ports = [];
    foreach (['COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'LPT1'] as $comPort) {
        $ports[$comPort] = $comPort;
    }

    if ($includeWindowsPrinters) {
        foreach (receipt_list_windows_printers() as $winPrinter) {
            $label = $winPrinter['name'];
            if ($winPrinter['port'] !== '') {
                $label .= ' (' . $winPrinter['port'] . ')';
            }
            $ports[$winPrinter['name']] = $label;
            if ($winPrinter['port'] !== '' && preg_match('/^USB\d+$/i', $winPrinter['port'])) {
                $ports[$winPrinter['port']] = $winPrinter['port'] . ' -> ' . $winPrinter['name'];
            }
        }
    }

    $ports['/dev/usb/lp0'] = '/dev/usb/lp0 (Linux)';
    if ($selectedPort !== '' && !array_key_exists($selectedPort, $ports) && !in_array($selectedPort, $ports, true)) {
        $ports[$selectedPort] = $selectedPort;
    }

    return $ports;
}

function receipt_echo_printer_port_select_options(string $selectedPort, bool $includeWindowsPrinters = true): void
{
    foreach (receipt_printer_port_options($selectedPort, $includeWindowsPrinters) as $value => $label) {
        $optionValue = is_int($value) ? $label : $value;
        $optionLabel = is_int($value) ? $label : $label;
        $selected = ($optionValue === $selectedPort) ? 'selected' : '';
        echo '<option value="' . htmlspecialchars($optionValue, ENT_QUOTES, 'UTF-8') . '" ' . $selected . '>'
            . htmlspecialchars($optionLabel, ENT_QUOTES, 'UTF-8') . '</option>';
    }
}

/**
 * Map a Windows port or printer name to a Mike42 WindowsPrintConnector target.
 */
function receipt_resolve_windows_printer_target(string $portOrName): ?string
{
    $portOrName = trim($portOrName);
    if ($portOrName === '') {
        return null;
    }

    foreach (receipt_list_windows_printers() as $printer) {
        if (strcasecmp($printer['port'], $portOrName) === 0) {
            if ($printer['share'] !== '') {
                return $printer['share'];
            }

            return $printer['name'];
        }
    }

    foreach (receipt_list_windows_printers() as $printer) {
        if (strcasecmp($printer['name'], $portOrName) === 0) {
            return $printer['share'] !== '' ? $printer['share'] : $printer['name'];
        }
        if ($printer['share'] !== '' && strcasecmp($printer['share'], $portOrName) === 0) {
            return $printer['share'];
        }
    }

    return null;
}

/**
 * Resolve configured printer target from business settings, with legacy IP fallback.
 *
 * @return array{connector: PrintConnector, label: string, is_network: bool}
 */
function receipt_create_printer_connector(?array $businessInfo = null): array
{
    $businessInfo = $businessInfo ?? receipt_load_business_info();
    $configuredPort = trim((string) ($businessInfo['printer_port'] ?? 'COM4'));
    $printerPort = $configuredPort !== '' ? $configuredPort : 'COM4';
    $connectorLabel = $printerPort;

    // host:port network printer in printer_port field
    if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):(\d{1,5})$/', $printerPort, $m)) {
        $host = $m[1];
        $port = (int) $m[2];
        if ($port > 0 && $port <= 65535) {
            return [
                'connector' => new NetworkPrintConnector($host, $port),
                'label' => $host . ':' . $port,
                'is_network' => true,
            ];
        }
    }

    // smb://computer/share — pass through to Mike42
    if (preg_match('/^smb:\/\//i', $printerPort)) {
        return [
            'connector' => new WindowsPrintConnector($printerPort),
            'label' => $printerPort,
            'is_network' => false,
        ];
    }

    // COM/LPT: direct port write (Mike42 local mode)
    if (preg_match('/^(?:COM\d+|LPT\d+)$/i', $printerPort)) {
        return [
            'connector' => new WindowsPrintConnector(strtoupper($printerPort)),
            'label' => strtoupper($printerPort),
            'is_network' => false,
        ];
    }

    // USB port or printer name: resolve to installed Windows printer share/name
    if (PHP_OS_FAMILY === 'Windows') {
        $resolved = receipt_resolve_windows_printer_target($printerPort);
        if ($resolved !== null) {
            $connectorLabel = $resolved;
            if (strcasecmp($resolved, $printerPort) !== 0) {
                $connectorLabel = $printerPort . ' -> ' . $resolved;
            }
            $printerPort = $resolved;
        } elseif (preg_match('/^USB\d+$/i', $printerPort)) {
            throw new Exception(
                'No printer found on Windows port ' . $configuredPort . '. '
                . 'Open Settings and set Printer Port to your receipt printer name (e.g. XP-58SERIES) '
                . 'or the correct USB port shown in Windows printer properties.'
            );
        }
    }

    return [
        'connector' => new WindowsPrintConnector($printerPort),
        'label' => $connectorLabel,
        'is_network' => false,
    ];
}

/**
 * Pulse cash drawer on an open printer connection.
 */
function receipt_pulse_cash_drawer(Printer $printer): void
{
    // Pin 0 = drawer kick connector pin 2 (Epson/XP-58 default). Pulse then feed to flush bytes.
    $printer->pulse(0, 120, 240);
    $printer->feed(1);
}

/**
 * When true, receipt.php should enrich payload and return JSON for device-side printing
 * (Android WebView, optional client_print_only flag) instead of using Windows/server ESC/POS.
 */
function receipt_should_use_client_printer(?array $orderData = null): bool
{
    if (is_array($orderData) && !empty($orderData['client_print_only'])) {
        return true;
    }
    $clientPrintHdr = strtolower(trim((string) ($_SERVER['HTTP_X_EASYSTOCK_CLIENT_PRINT'] ?? '')));
    if (in_array($clientPrintHdr, ['1', 'true', 'yes'], true)) {
        return true;
    }
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua !== '') {
        if (stripos($ua, 'Android') !== false) {
            return true;
        }
        if (stripos($ua, 'wv') !== false && stripos($ua, 'Linux') !== false) {
            return true;
        }
        if (stripos($ua, 'EasyStock') !== false || stripos($ua, 'books.webview') !== false) {
            return true;
        }
    }
    return false;
}

/**
 * @param array<string, mixed> $orderData
 */
function receipt_emit_client_print_json(array $orderData, string $message = 'Receipt ready for client print'): void
{
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'message' => $message,
        'order_data' => $orderData,
        'requires_client_print' => true,
    ]);
    $cashupEmailHelper = __DIR__ . '/includes/cashup_email_helper.php';
    if (!function_exists('dispatchCashupReceiptEmail') && is_file($cashupEmailHelper)) {
        require_once $cashupEmailHelper;
    }
    if (function_exists('dispatchCashupReceiptEmail')) {
        dispatchCashupReceiptEmail($orderData);
    }
}
