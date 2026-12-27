<?php

require_once __DIR__ . '/../trusted_time_helper.php';

function ensureReportTransactionEditsSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS report_transaction_edits (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER NOT NULL,
        edited_at DATETIME NOT NULL,
        edited_by TEXT NOT NULL,
        original_cashier_id TEXT,
        old_created_at TEXT,
        new_created_at TEXT,
        old_payment_mode TEXT,
        new_payment_mode TEXT,
        old_total REAL NOT NULL DEFAULT 0,
        new_total REAL NOT NULL DEFAULT 0,
        old_items TEXT NOT NULL DEFAULT '[]',
        new_items TEXT NOT NULL DEFAULT '[]',
        change_detail TEXT NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_report_txn_edits_edited_at ON report_transaction_edits(edited_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_report_txn_edits_order_id ON report_transaction_edits(order_id)');
}

/**
 * @param list<array{product_name?: string, quantity?: float, price?: float}> $dbRows
 * @return list<array{product_name: string, quantity: float, line_total: float}>
 */
function reportTransactionAuditNormalizeDbItems(array $dbRows): array
{
    $out = [];
    foreach ($dbRows as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = (float) ($row['quantity'] ?? 0);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'line_total' => round((float) ($row['price'] ?? 0), 2),
        ];
    }

    return $out;
}

/**
 * @param list<array{product_name: string, quantity: float, line_total: float}> $items
 */
function reportTransactionAuditFormatItemsList(array $items): string
{
    if ($items === []) {
        return '(none)';
    }
    $parts = [];
    foreach ($items as $item) {
        $parts[] = $item['product_name']
            . ' x' . reportTransactionAuditFormatQty($item['quantity'])
            . ' (N$' . number_format((float) $item['line_total'], 2) . ')';
    }

    return implode(', ', $parts);
}

function reportTransactionAuditFormatQty(float $qty): string
{
    if (abs($qty - round($qty)) < 0.0001) {
        return (string) (int) round($qty);
    }

    return rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
}

/**
 * @param array{created_at?: string, payment_mode?: string, total?: float, items?: array} $before
 * @param array{created_at?: string, payment_mode?: string, total?: float, items?: array} $after
 */
function reportTransactionAuditBuildDetail(int $orderId, array $before, array $after): string
{
    $segments = ['Order #' . $orderId];

    $oldDate = trim((string) ($before['created_at'] ?? ''));
    $newDate = trim((string) ($after['created_at'] ?? ''));
    if ($oldDate !== $newDate) {
        $segments[] = 'date ' . $oldDate . ' → ' . $newDate;
    }

    $oldPay = strtolower(trim((string) ($before['payment_mode'] ?? '')));
    $newPay = strtolower(trim((string) ($after['payment_mode'] ?? '')));
    if ($oldPay !== $newPay) {
        $segments[] = 'payment ' . strtoupper($oldPay ?: '?') . ' → ' . strtoupper($newPay ?: '?');
    }

    $oldTotal = round((float) ($before['total'] ?? 0), 2);
    $newTotal = round((float) ($after['total'] ?? 0), 2);
    if (abs($oldTotal - $newTotal) > 0.009) {
        $segments[] = 'total N$' . number_format($oldTotal, 2) . ' → N$' . number_format($newTotal, 2);
    }

    $oldItems = $before['items'] ?? [];
    $newItems = $after['items'] ?? [];
    $oldJson = json_encode($oldItems);
    $newJson = json_encode($newItems);
    if ($oldJson !== $newJson) {
        $segments[] = 'items [' . reportTransactionAuditFormatItemsList($oldItems)
            . '] → [' . reportTransactionAuditFormatItemsList($newItems) . ']';
    }

    return implode('; ', $segments);
}

/**
 * @param array{created_at?: string, payment_mode?: string, total?: float, items?: array} $before
 * @param array{created_at?: string, payment_mode?: string, total?: float, items?: array} $after
 */
function recordReportTransactionEdit(
    PDO $db,
    int $orderId,
    string $editedBy,
    ?string $originalCashierId,
    array $before,
    array $after
): void {
    ensureReportTransactionEditsSchema($db);

    $editedBy = trim($editedBy) !== '' ? trim($editedBy) : 'Unknown';
    $detail = reportTransactionAuditBuildDetail($orderId, $before, $after);

    $stmt = $db->prepare("INSERT INTO report_transaction_edits (
        order_id, edited_at, edited_by, original_cashier_id,
        old_created_at, new_created_at, old_payment_mode, new_payment_mode,
        old_total, new_total, old_items, new_items, change_detail
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

    $stmt->execute([
        $orderId,
        app_date('Y-m-d H:i:s'),
        $editedBy,
        $originalCashierId,
        $before['created_at'] ?? null,
        $after['created_at'] ?? null,
        $before['payment_mode'] ?? null,
        $after['payment_mode'] ?? null,
        round((float) ($before['total'] ?? 0), 2),
        round((float) ($after['total'] ?? 0), 2),
        json_encode($before['items'] ?? [], JSON_UNESCAPED_UNICODE),
        json_encode($after['items'] ?? [], JSON_UNESCAPED_UNICODE),
        $detail,
    ]);
}
