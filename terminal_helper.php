<?php
/**
 * Terminal / MAC address tracking for POS transactions.
 */

require_once __DIR__ . '/trusted_time_helper.php';

/** SQL ` AND (...)` for a terminal key (`__unknown__` = empty/null MAC). */
function salesReportTerminalKeySqlSuffix(PDO $db, string $column, string $terminalKey): string
{
    if ($terminalKey === '') {
        return '';
    }

    $col = preg_replace('/[^a-zA-Z0-9_.]/', '', $column) ?: 'terminal_mac';
    if ($terminalKey === '__unknown__') {
        return " AND (COALESCE({$col}, '') = '')";
    }

    return ' AND (' . $col . ' = ' . $db->quote($terminalKey) . ')';
}

function normalizeMacAddress(?string $mac): ?string
{
    if ($mac === null || $mac === '') {
        return null;
    }

    $mac = strtoupper(trim($mac));

    // UUID fallback from client (device ID when QZ unavailable)
    if (preg_match('/^UUID:[0-9A-F-]{36}$/i', $mac)) {
        return strtoupper($mac);
    }

    $hex = preg_replace('/[^0-9A-Fa-f]/', '', $mac);
    if (strlen($hex) !== 12 || !ctype_xdigit($hex)) {
        return null;
    }

    return strtoupper(implode(':', str_split($hex, 2)));
}

function ensureTerminalSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS terminals (
        mac_address TEXT PRIMARY KEY,
        terminal_name TEXT NOT NULL DEFAULT '',
        first_seen_at TEXT,
        last_seen_at TEXT
    )");
    try {
        $db->exec("ALTER TABLE terminals ADD COLUMN pole_display_port TEXT NOT NULL DEFAULT ''");
    } catch (PDOException $e) {
        // Column already exists
    }

    $tables = [
        'orders',
        'credit_sales',
        'tab_payments',
        'void_transactions',
        'refunds',
        'eft_payments',
        'mixed_payments',
        'cash_transactions',
        'tabs',
        'tips',
    ];

    foreach ($tables as $table) {
        foreach (['terminal_mac TEXT', 'terminal_name TEXT'] as $columnDef) {
            $column = explode(' ', $columnDef)[0];
            try {
                $db->exec("ALTER TABLE {$table} ADD COLUMN {$columnDef}");
            } catch (PDOException $e) {
                // Column already exists
            }
        }
    }
}

function getTerminalByMac(PDO $db, string $mac): ?array
{
    $stmt = $db->prepare('SELECT mac_address, terminal_name, first_seen_at, last_seen_at, pole_display_port FROM terminals WHERE mac_address = ? LIMIT 1');
    $stmt->execute([$mac]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function upsertTerminal(PDO $db, string $mac, ?string $name = null): void
{
    $now = app_date('Y-m-d H:i:s');
    $existing = getTerminalByMac($db, $mac);

    if ($existing) {
        $updateName = ($name !== null && trim($name) !== '') ? trim($name) : $existing['terminal_name'];
        $stmt = $db->prepare('UPDATE terminals SET terminal_name = ?, last_seen_at = ? WHERE mac_address = ?');
        $stmt->execute([$updateName, $now, $mac]);
        return;
    }

    $stmt = $db->prepare('INSERT INTO terminals (mac_address, terminal_name, first_seen_at, last_seen_at) VALUES (?, ?, ?, ?)');
    $stmt->execute([$mac, trim($name ?? ''), $now, $now]);
}

function resolveTerminalMacByRegisteredName(PDO $db, string $name): ?array
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }

    $stmt = $db->prepare(
        'SELECT mac_address, terminal_name FROM terminals WHERE terminal_name = ? COLLATE NOCASE AND TRIM(terminal_name) != \'\' LIMIT 1'
    );
    $stmt->execute([$name]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $mac = normalizeMacAddress($row['mac_address'] ?? null);
    if ($mac === null) {
        return null;
    }

    $resolvedName = trim((string) ($row['terminal_name'] ?? ''));
    if ($resolvedName === '') {
        return null;
    }

    return [
        'mac' => $mac,
        'name' => $resolvedName,
    ];
}

function resolveTerminalFromRequest(array $data, PDO $db): array
{
    ensureTerminalSchema($db);

    $mac = normalizeMacAddress($data['terminal_mac'] ?? null);
    $name = isset($data['terminal_name']) ? trim((string) $data['terminal_name']) : '';

    if ($mac === null) {
        if ($name !== '') {
            $byName = resolveTerminalMacByRegisteredName($db, $name);
            if ($byName !== null) {
                $mac = $byName['mac'];
                $name = $byName['name'];
            }
        }
        if ($mac === null) {
            return ['mac' => null, 'name' => null];
        }
    }

    if ($name === '') {
        $existing = getTerminalByMac($db, $mac);
        $name = $existing['terminal_name'] ?? '';
    }

    upsertTerminal($db, $mac, $name !== '' ? $name : null);

    return [
        'mac' => $mac,
        'name' => $name !== '' ? $name : null,
    ];
}

function rememberSessionTerminal(array $terminal): void
{
    if (($terminal['mac'] ?? null) === null) {
        return;
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION['pos_terminal_mac'] = $terminal['mac'];
    $_SESSION['pos_terminal_name'] = (string) ($terminal['name'] ?? '');
}

function terminalFromSession(PDO $db): array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $mac = normalizeMacAddress($_SESSION['pos_terminal_mac'] ?? null);
    if ($mac === null) {
        return ['mac' => null, 'name' => null];
    }

    $name = trim((string) ($_SESSION['pos_terminal_name'] ?? ''));
    if ($name === '') {
        $existing = getTerminalByMac($db, $mac);
        $name = trim((string) ($existing['terminal_name'] ?? ''));
    }

    return [
        'mac' => $mac,
        'name' => $name !== '' ? $name : null,
    ];
}

/** Request body, then session (last sale / expense on this browser), then registered name lookup. */
function resolveOperationalTerminal(PDO $db, array $input): array
{
    $terminal = resolveTerminalFromRequest($input, $db);
    if (($terminal['mac'] ?? null) !== null) {
        rememberSessionTerminal($terminal);

        return $terminal;
    }

    $terminal = terminalFromSession($db);
    if (($terminal['mac'] ?? null) !== null) {
        if (($terminal['name'] ?? null) === null) {
            $existing = getTerminalByMac($db, (string) $terminal['mac']);
            $name = trim((string) ($existing['terminal_name'] ?? ''));
            if ($name !== '') {
                $terminal['name'] = $name;
            }
        }
        upsertTerminal($db, (string) $terminal['mac'], $terminal['name'] ?? null);

        return $terminal;
    }

    $nameFromInput = trim((string) ($input['terminal_name'] ?? ''));
    if ($nameFromInput !== '') {
        $byName = resolveTerminalMacByRegisteredName($db, $nameFromInput);
        if ($byName !== null) {
            rememberSessionTerminal($byName);
            upsertTerminal($db, (string) $byName['mac'], $byName['name']);

            return $byName;
        }
    }

    return ['mac' => null, 'name' => null];
}

/** Use request terminal, else inherit from an open tab row when paying/closing tabs. */
function mergeTerminalFromTabRow(array $terminal, ?array $tabRow, PDO $db): array
{
    if (($terminal['mac'] ?? null) !== null) {
        return $terminal;
    }
    if (!$tabRow) {
        return $terminal;
    }

    $mac = normalizeMacAddress($tabRow['terminal_mac'] ?? null);
    if ($mac === null) {
        return $terminal;
    }

    $name = trim((string) ($tabRow['terminal_name'] ?? ''));
    if ($name === '') {
        $existing = getTerminalByMac($db, $mac);
        $name = trim((string) ($existing['terminal_name'] ?? ''));
    }

    upsertTerminal($db, $mac, $name !== '' ? $name : null);

    return [
        'mac' => $mac,
        'name' => $name !== '' ? $name : null,
    ];
}

function terminalTrackingErrorMessage(): string
{
    return 'Terminal not identified on this device. Open Settings, register this POS (terminal name), refresh the page, then try again.';
}

function abortIfTerminalMissing(array $terminal, string $redirectUrl): void
{
    if (($terminal['mac'] ?? null) === null) {
        $_SESSION['error'] = terminalTrackingErrorMessage();
        header('Location: ' . $redirectUrl);
        exit();
    }
}

function getAllTerminals(PDO $db): array
{
    ensureTerminalSchema($db);
    $stmt = $db->query('SELECT mac_address, terminal_name, first_seen_at, last_seen_at, pole_display_port FROM terminals ORDER BY terminal_name COLLATE NOCASE, mac_address');
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function setTerminalPoleDisplayPort(PDO $db, string $mac, string $port): void
{
    ensureTerminalSchema($db);
    $port = strtoupper(trim($port));
    if ($port !== 'AUTO' && !preg_match('/^COM\d+$/', $port) && $port !== '') {
        $port = '';
    }
    upsertTerminal($db, $mac, null);
    $stmt = $db->prepare('UPDATE terminals SET pole_display_port = ? WHERE mac_address = ?');
    $stmt->execute([$port, $mac]);
}

function formatTerminalLabel(?string $name, ?string $mac): string
{
    if ($name !== null && trim($name) !== '') {
        return trim($name);
    }
    if ($mac !== null && trim($mac) !== '') {
        if (stripos($mac, 'UUID:') === 0) {
            return 'Unregistered device';
        }
        return $mac;
    }
    return 'Unknown terminal';
}

function reportTerminalFilterKey(?string $name, ?string $mac): string
{
    $mac = trim((string) $mac);
    if ($mac !== '') {
        return $mac;
    }
    $name = trim((string) $name);
    if ($name !== '') {
        return 'name:' . $name;
    }
    return '__unknown__';
}

/** @param array<int, array<string, mixed>> $rows @return array<string, string> */
function buildReportTerminalsList(array $rows): array
{
    $terminals = [];
    foreach ($rows as $row) {
        $name = $row['terminal_name'] ?? null;
        $mac = $row['terminal_mac'] ?? null;
        $key = reportTerminalFilterKey($name, $mac);
        if (!isset($terminals[$key])) {
            $terminals[$key] = formatTerminalLabel($name, $mac);
        }
    }
    asort($terminals, SORT_NATURAL | SORT_FLAG_CASE);
    return $terminals;
}

function reportRowHasTerminal(?string $mac, ?string $name): bool
{
    return trim((string) $mac) !== '' || trim((string) $name) !== '';
}

/**
 * Fill missing terminal_name / terminal_mac for daily-report rows (display + filters).
 *
 * @param array{description?: string, cashier_id?: string, created_at?: string, amount?: float} $context
 * @return array{terminal_mac: ?string, terminal_name: ?string}
 */
function enrichReportTerminalFields(PDO $db, ?string $mac, ?string $name, array $context = []): array
{
    $mac = trim((string) $mac) !== '' ? trim((string) $mac) : null;
    $name = trim((string) $name) !== '' ? trim((string) $name) : null;

    if ($mac !== null && $name === null) {
        $existing = getTerminalByMac($db, $mac);
        if ($existing !== null && trim((string) ($existing['terminal_name'] ?? '')) !== '') {
            $name = trim((string) $existing['terminal_name']);
        }
    }

    if (reportRowHasTerminal($mac, $name)) {
        return ['terminal_mac' => $mac, 'terminal_name' => $name];
    }

    $description = trim((string) ($context['description'] ?? ''));
    if ($description !== '' && preg_match('/Order\s*#\s*(\d+)/i', $description, $orderMatch)) {
        $orderId = (int) $orderMatch[1];
        if ($orderId > 0) {
            $stmt = $db->prepare('SELECT terminal_mac, terminal_name FROM orders WHERE id = ? LIMIT 1');
            $stmt->execute([$orderId]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($order !== false && reportRowHasTerminal($order['terminal_mac'] ?? null, $order['terminal_name'] ?? null)) {
                return [
                    'terminal_mac' => $order['terminal_mac'] ?? null,
                    'terminal_name' => $order['terminal_name'] ?? null,
                ];
            }
        }
    }

    if ($description !== '' && preg_match('/cash\s*back/i', $description)) {
        $cashierId = trim((string) ($context['cashier_id'] ?? ''));
        $createdAt = trim((string) ($context['created_at'] ?? ''));
        $amount = round(abs((float) ($context['amount'] ?? 0)), 2);
        if ($cashierId !== '' && $createdAt !== '' && $amount > 0) {
            try {
                $stmt = $db->prepare('
                    SELECT o.terminal_mac, o.terminal_name
                    FROM orders o
                    INNER JOIN eft_payments ep ON ep.order_id = o.id
                    WHERE o.cashier_id = ?
                      AND o.created_at = ?
                      AND ABS(CAST(o.total AS REAL) - ?) < 0.021
                    LIMIT 1
                ');
                $stmt->execute([$cashierId, $createdAt, $amount]);
                $paired = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($paired !== false && reportRowHasTerminal($paired['terminal_mac'] ?? null, $paired['terminal_name'] ?? null)) {
                    return [
                        'terminal_mac' => $paired['terminal_mac'] ?? null,
                        'terminal_name' => $paired['terminal_name'] ?? null,
                    ];
                }
            } catch (PDOException $e) {
                // eft_payments may be missing on very old databases
            }
        }
    }

    return ['terminal_mac' => null, 'terminal_name' => null];
}
