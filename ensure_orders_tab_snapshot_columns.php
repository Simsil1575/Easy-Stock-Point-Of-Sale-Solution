<?php
/**
 * Persist tab label on orders so Transactions (reports.php) still show [Tab: …] after tab delete.
 */
require_once __DIR__ . '/void_transaction_items_payload.php';

function ensure_orders_tab_snapshot_columns(PDO $db): void
{
    foreach ([
        'ALTER TABLE orders ADD COLUMN tab_name TEXT',
        'ALTER TABLE orders ADD COLUMN tab_cashier_id TEXT',
    ] as $sql) {
        try {
            $db->exec($sql);
        } catch (PDOException $e) {
            // Column already exists
        }
    }
}

function orders_backfill_tab_snapshots(PDO $db): void
{
    ensure_orders_tab_snapshot_columns($db);
    orders_backfill_tab_snapshot_from_tab_payments($db);
    orders_backfill_tab_snapshot_from_void_history($db);
}

function orders_snapshot_tab_on_order(PDO $db, int $orderId, string $tabName, string $tabCashierId): void
{
    if ($orderId <= 0) {
        return;
    }
    ensure_orders_tab_snapshot_columns($db);
    $tabName = trim($tabName);
    $tabCashierId = trim($tabCashierId);
    if ($tabName === '') {
        return;
    }
    $stmt = $db->prepare('
        UPDATE orders
        SET tab_name = COALESCE(NULLIF(TRIM(tab_name), ""), ?),
            tab_cashier_id = COALESCE(NULLIF(TRIM(tab_cashier_id), ""), ?)
        WHERE id = ?
    ');
    $stmt->execute([$tabName, $tabCashierId !== '' ? $tabCashierId : null, $orderId]);
}

/**
 * After a tab payment creates an orders row, persist tab label on the order for reports/history.
 * Tip amount is stored on tab_payments and orders.gratuity_amount at insert time; $tipAmount is kept for callers.
 */
function orders_apply_tab_payment_snapshot(
    PDO $db,
    int $orderId,
    string $tabName,
    string $tabCashierId,
    float $tipAmount = 0.0
): void {
    orders_snapshot_tab_on_order($db, $orderId, $tabName, $tabCashierId);
}

/**
 * @param list<int|string> $orderIds
 */
function orders_snapshot_tab_on_orders(PDO $db, array $orderIds, string $tabName, string $tabCashierId): void
{
    foreach (array_unique(array_map('intval', $orderIds)) as $orderId) {
        if ($orderId > 0) {
            orders_snapshot_tab_on_order($db, $orderId, $tabName, $tabCashierId);
        }
    }
}

function orders_backfill_tab_snapshot_from_tab_payments(PDO $db): void
{
    $db->exec('
        UPDATE orders
        SET tab_name = (
                SELECT t.tab_name
                FROM tab_payments tp
                INNER JOIN tabs t ON t.id = tp.tab_id
                WHERE tp.order_id = orders.id
                LIMIT 1
            ),
            tab_cashier_id = COALESCE(
                NULLIF(TRIM(tab_cashier_id), ""),
                (
                    SELECT MIN(tp.cashier_id)
                    FROM tab_payments tp
                    WHERE tp.order_id = orders.id
                )
            )
        WHERE (tab_name IS NULL OR TRIM(tab_name) = "")
          AND EXISTS (SELECT 1 FROM tab_payments tp WHERE tp.order_id = orders.id)
    ');
}

function orders_backfill_tab_snapshot_from_void_history(PDO $db): void
{
    $stmt = $db->query("
        SELECT tab_name, cashier_id, items
        FROM void_transactions
        WHERE tab_name IS NOT NULL AND TRIM(tab_name) != ''
    ");
    if (!$stmt) {
        return;
    }
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $tabName = trim((string) ($row['tab_name'] ?? ''));
        if ($tabName === '') {
            continue;
        }
        $cashier = trim((string) ($row['cashier_id'] ?? ''));
        $payload = void_transaction_decode_items_payload((string) ($row['items'] ?? ''));
        if ($payload['order_ids'] === []) {
            continue;
        }
        orders_snapshot_tab_on_orders($db, $payload['order_ids'], $tabName, $cashier);
    }
}
