<?php
/**
 * Restore credit tabs from void_transactions (Tabs History report).
 */
require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/includes/report_datetime_filter.php';
require_once __DIR__ . '/void_transaction_helper.php';
require_once __DIR__ . '/tab_balance_helper.php';
require_once __DIR__ . '/terminal_helper.php';
require_once __DIR__ . '/ensure_tab_payments_mixed_migration.php';
require_once __DIR__ . '/ensure_orders_tab_snapshot_columns.php';
require_once __DIR__ . '/recipe_stock_helper.php';

function session_can_restore_tab_from_history(): bool
{
    $role = strtolower(trim((string) ($_SESSION['role'] ?? '')));

    return in_array($role, ['admin', 'manager'], true);
}

function tab_restore_void_sources(): array
{
    return voidTransactionTabHistorySources();
}

function tab_void_entry_is_restorable(array $void): bool
{
    $src = strtolower(trim((string) ($void['void_source'] ?? '')));
    if (!in_array($src, tab_restore_void_sources(), true)) {
        return false;
    }
    if ((int) ($void['tab_id'] ?? 0) <= 0) {
        return false;
    }
    if (trim((string) ($void['tab_name'] ?? '')) === '') {
        return false;
    }
    if (in_array($src, ['deleted_tab', 'voided_tab'], true)) {
        return true;
    }

    return tab_restore_parse_void_items($void) !== [];
}

/**
 * @return list<array{product_name: string, quantity: float, unit_price: float}>
 */
function tab_restore_parse_void_items(array $void): array
{
    $src = strtolower(trim((string) ($void['void_source'] ?? '')));
    $raw = $void['items'] ?? '';
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }
    $payload = void_transaction_decode_items_payload($raw);
    $out = [];
    foreach ($payload['lines'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $name = trim((string) ($row['product_name'] ?? $row['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = (float) ($row['quantity'] ?? $row['qty'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $price = (float) ($row['price'] ?? $row['line_total'] ?? 0);
        $unitPrice = $price;
        if (in_array($src, ['voided_tab_item', 'deleted_tab_item'], true)) {
            $unitPrice = $qty > 0 ? $price / $qty : $price;
        }
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'unit_price' => round(max(0.0, $unitPrice), 2),
        ];
    }

    return $out;
}

/**
 * @return list<int>
 */
function tab_restore_guess_order_ids_for_void(PDO $db, array $void): array
{
    $cash = (float) ($void['cash_received'] ?? 0);
    $eft = (float) ($void['eft_amount'] ?? 0);
    $target = round($cash + $eft, 2);
    if ($target <= 0.009) {
        return [];
    }

    $voidedAt = trim((string) ($void['voided_at'] ?? ''));
    $voidTs = $voidedAt !== '' ? strtotime($voidedAt) : false;
    $cashier = trim((string) ($void['cashier_id'] ?? ''));

    $stmt = $db->query('
        SELECT o.id, o.total, o.cashier_id, o.created_at,
               COALESCE((SELECT SUM(amount) FROM eft_payments WHERE order_id = o.id), 0) AS eft_sum
        FROM orders o
        WHERE NOT EXISTS (SELECT 1 FROM tab_payments tp WHERE tp.order_id = o.id)
        ORDER BY o.created_at DESC
        LIMIT 300
    ');
    $bestId = 0;
    $bestScore = PHP_INT_MAX;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $orderTotal = (float) ($row['total'] ?? 0);
        $eftSum = (float) ($row['eft_sum'] ?? 0);
        $paid = round($orderTotal, 2);
        if (abs($paid - $target) > 0.06) {
            continue;
        }
        if ($cashier !== '' && strcasecmp(trim((string) ($row['cashier_id'] ?? '')), $cashier) !== 0) {
            continue;
        }
        $score = 0;
        if ($voidTs !== false) {
            $createdTs = strtotime((string) ($row['created_at'] ?? ''));
            if ($createdTs === false) {
                continue;
            }
            if ($createdTs > $voidTs + 7200) {
                continue;
            }
            $score = abs($voidTs - $createdTs);
        }
        if ($score < $bestScore) {
            $bestScore = $score;
            $bestId = (int) ($row['id'] ?? 0);
        }
    }

    return $bestId > 0 ? [$bestId] : [];
}

/**
 * @return list<array{product_name: string, quantity: float, unit_price: float}>
 */
function tab_restore_resolve_void_lines(PDO $db, array $void): array
{
    $lines = tab_restore_parse_void_items($void);
    if ($lines !== []) {
        return $lines;
    }

    $raw = $void['items'] ?? '';
    $orderIds = [];
    if (is_string($raw) && trim($raw) !== '') {
        $orderIds = void_transaction_decode_items_payload($raw)['order_ids'];
    }
    if ($orderIds === []) {
        $orderIds = tab_restore_guess_order_ids_for_void($db, $void);
    }
    if ($orderIds === []) {
        return [];
    }

    return void_transaction_tab_lines_from_order_ids($db, $orderIds);
}

function tab_restore_void_order_ids(PDO $db, array $void): array
{
    $raw = $void['items'] ?? '';
    $orderIds = [];
    if (is_string($raw) && trim($raw) !== '') {
        $orderIds = void_transaction_decode_items_payload($raw)['order_ids'];
    }
    if ($orderIds === []) {
        $orderIds = tab_restore_guess_order_ids_for_void($db, $void);
    }

    return $orderIds;
}

function tab_restore_clear_tab_children(PDO $db, int $tabId): void
{
    tab_restore_ensure_tab_payments_schema($db);
    $db->prepare('DELETE FROM tab_item_payments WHERE tab_item_id IN (SELECT id FROM tab_items WHERE tab_id = ?)')->execute([$tabId]);
    $db->prepare('DELETE FROM tab_payments WHERE tab_id = ?')->execute([$tabId]);
    $db->prepare('DELETE FROM tab_items WHERE tab_id = ?')->execute([$tabId]);
}

/**
 * @return array<string, mixed>|null
 */
function tab_restore_find_repopulate_tab(PDO $db, int $origTabId, string $tabName): ?array
{
    if ($origTabId <= 0) {
        return null;
    }
    $stmt = $db->prepare('SELECT * FROM tabs WHERE id = ?');
    $stmt->execute([$origTabId]);
    $tab = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$tab) {
        return null;
    }
    if (strcasecmp(trim((string) ($tab['tab_name'] ?? '')), trim($tabName)) !== 0) {
        return null;
    }
    $countStmt = $db->prepare('SELECT COUNT(*) FROM tab_items WHERE tab_id = ?');
    $countStmt->execute([$origTabId]);
    $itemCount = (int) $countStmt->fetchColumn();
    if ($itemCount > 0) {
        throw new RuntimeException('Tab #' . $origTabId . ' already has products. Clear it before restoring this history entry again.');
    }

    return $tab;
}

function tab_restore_lines_subtotal(array $lines): float
{
    $total = 0.0;
    foreach ($lines as $line) {
        $total += (float) ($line['quantity'] ?? 0) * (float) ($line['unit_price'] ?? 0);
    }

    return round($total, 2);
}

function tab_restore_ensure_tab_payments_schema(PDO $db): void
{
    ensureTabPaymentsAllowsMixedPaymentMethod($db);
    $db->exec("
        CREATE TABLE IF NOT EXISTS tab_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tab_id INTEGER NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            payment_method TEXT NOT NULL,
            transaction_ref TEXT,
            wallet_provider TEXT,
            cashier_id TEXT,
            payment_date DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY(tab_id) REFERENCES tabs(id)
        )
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS tab_item_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tab_item_id INTEGER NOT NULL,
            payment_id INTEGER NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            FOREIGN KEY(tab_item_id) REFERENCES tab_items(id),
            FOREIGN KEY(payment_id) REFERENCES tab_payments(id)
        )
    ");
    foreach ([
        'ALTER TABLE tab_payments ADD COLUMN order_id INTEGER',
        'ALTER TABLE tab_payments ADD COLUMN tip_amount DECIMAL(10,2) NOT NULL DEFAULT 0',
        'ALTER TABLE tab_payments ADD COLUMN cash_back_amount DECIMAL(10,2) NOT NULL DEFAULT 0',
    ] as $sql) {
        try {
            $db->exec($sql);
        } catch (PDOException $e) {
        }
    }
}

/**
 * @param list<array{product_name: string, quantity: float, unit_price: float}> $lines
 */
function tab_restore_insert_items(PDO $db, int $tabId, array $lines, string $addedBy): void
{
    ensureTabItemVoidMarkColumns($db);
    $ins = $db->prepare('INSERT INTO tab_items (tab_id, product_name, quantity, price, added_by) VALUES (?, ?, ?, ?, ?)');
    foreach ($lines as $line) {
        $ins->execute([
            $tabId,
            $line['product_name'],
            $line['quantity'],
            $line['unit_price'],
            $addedBy,
        ]);
    }
}

/**
 * @param list<array{product_name: string, quantity: float, unit_price: float}> $lines
 */
function tab_restore_apply_recorded_payments(PDO $db, int $tabId, array $void, array $lines, string $cashierId, ?array $orderIds = null): void
{
    $cashIn = (float) ($void['cash_received'] ?? 0);
    $eft = (float) ($void['eft_amount'] ?? 0);
    $paidTotal = round($cashIn + $eft, 2);
    $linesTotal = tab_restore_lines_subtotal($lines);
    if ($linesTotal > 0.009) {
        $paidTotal = $linesTotal;
    } elseif ($paidTotal <= 0.009) {
        $paidTotal = (float) ($void['total'] ?? 0);
    }
    if ($paidTotal <= 0.009) {
        return;
    }

    tab_restore_ensure_tab_payments_schema($db);

    $method = 'cash';
    if ($eft > 0.009 && $cashIn > 0.009) {
        $method = 'mixed';
    } elseif ($eft > 0.009) {
        $method = 'eft';
    }

    $orderIds = $orderIds ?? tab_restore_void_order_ids($db, $void);
    $linkOrderId = $orderIds !== [] ? (int) $orderIds[0] : null;

    $payIns = $db->prepare("
        INSERT INTO tab_payments (tab_id, amount, tip_amount, cash_back_amount, payment_method, transaction_ref, wallet_provider, cashier_id, order_id, payment_date)
        VALUES (?, ?, 0, 0, ?, ?, ?, ?, ?, datetime('now'))
    ");
    $payIns->execute([
        $tabId,
        $paidTotal,
        $method,
        $void['transaction_ref'] ?? null,
        $void['wallet_provider'] ?? null,
        $cashierId !== '' ? $cashierId : null,
        $linkOrderId,
    ]);
    $paymentId = (int) $db->lastInsertId();

    $itemRows = $db->prepare('SELECT id, quantity, price FROM tab_items WHERE tab_id = ? ORDER BY id');
    $itemRows->execute([$tabId]);
    $items = $itemRows->fetchAll(PDO::FETCH_ASSOC);
    if ($items === []) {
        return;
    }

    $lineTotalSum = 0.0;
    foreach ($items as $it) {
        $lineTotalSum += (float) $it['quantity'] * (float) $it['price'];
    }
    $lineTotalSum = round($lineTotalSum, 2);
    if ($lineTotalSum <= 0.009) {
        return;
    }

    $linkIns = $db->prepare('INSERT INTO tab_item_payments (tab_item_id, payment_id, amount) VALUES (?, ?, ?)');
    $remaining = $paidTotal;
    $lastIdx = count($items) - 1;
    foreach ($items as $idx => $it) {
        $lineTotal = round((float) $it['quantity'] * (float) $it['price'], 2);
        if ($idx === $lastIdx) {
            $alloc = round($remaining, 2);
        } else {
            $alloc = round($paidTotal * ($lineTotal / $lineTotalSum), 2);
            $remaining -= $alloc;
        }
        if ($alloc > 0.009) {
            $linkIns->execute([(int) $it['id'], $paymentId, $alloc]);
        }
    }
}

/**
 * @param list<array{product_name: string, quantity: float, unit_price: float}> $lines
 */
function tab_restore_adjust_stock_for_voided_lines(PDO $db, array $lines): void
{
    foreach ($lines as $line) {
        $name = (string) $line['product_name'];
        if (tab_product_skips_inventory($name)) {
            continue;
        }
        $qty = (float) $line['quantity'];
        if ($qty <= 0) {
            continue;
        }
        deductSaleLineStock($db, $name, $qty);
    }
}

/**
 * @return array{ok: bool, error?: string, tab_id?: int, tab_name?: string, view_url?: string}
 */
function restore_tab_from_void_transaction(PDO $db, int $voidTransactionId, ?string $restoredByUsername = null): array
{
    ensureVoidTransactionsExtendedSchema($db);
    ensureTabGratuityColumns($db);
    ensureTerminalSchema($db);

    $stmt = $db->prepare('SELECT * FROM void_transactions WHERE id = ?');
    $stmt->execute([$voidTransactionId]);
    $void = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$void) {
        return ['ok' => false, 'error' => 'History entry not found'];
    }
    if (!tab_void_entry_is_restorable($void)) {
        return ['ok' => false, 'error' => 'This entry cannot be restored as a tab'];
    }

    $src = strtolower(trim((string) ($void['void_source'] ?? '')));
    $origTabId = (int) ($void['tab_id'] ?? 0);
    $tabName = trim((string) ($void['tab_name'] ?? ''));
    $lines = tab_restore_resolve_void_lines($db, $void);
    if ($lines === [] && in_array($src, ['deleted_tab', 'voided_tab'], true)) {
        $amount = (float) ($void['total'] ?? 0);
        if ($amount <= 0.009) {
            $amount = (float) ($void['cash_received'] ?? 0) + (float) ($void['eft_amount'] ?? 0);
        }
        if ($amount > 0.009) {
            $lines = [[
                'product_name' => 'Restored tab total',
                'quantity' => 1.0,
                'unit_price' => round($amount, 2),
            ]];
        }
    }
    $orderIds = tab_restore_void_order_ids($db, $void);
    $actor = trim((string) ($restoredByUsername ?? ''));
    if ($actor === '') {
        $actor = trim((string) ($_SESSION['username'] ?? 'Unknown'));
    }
    $cashierId = trim((string) ($void['cashier_id'] ?? ''));
    if ($cashierId === '') {
        $cashierId = $actor;
    }

    $isItemOnly = in_array($src, ['voided_tab_item', 'deleted_tab_item'], true);

    $db->beginTransaction();
    try {
        if ($isItemOnly) {
            $tabStmt = $db->prepare('SELECT * FROM tabs WHERE id = ?');
            $tabStmt->execute([$origTabId]);
            $existingTab = $tabStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingTab) {
                tab_restore_insert_items($db, $origTabId, $lines, $actor);
                if (in_array($src, ['voided_tab_item'], true)) {
                    tab_restore_adjust_stock_for_voided_lines($db, $lines);
                }
                recalculateTabBalance($db, $origTabId);
                $db->prepare('DELETE FROM void_transactions WHERE id = ?')->execute([$voidTransactionId]);
                $db->commit();

                return [
                    'ok' => true,
                    'tab_id' => $origTabId,
                    'tab_name' => (string) ($existingTab['tab_name'] ?? $tabName),
                    'view_url' => 'view-tab.php?id=' . $origTabId,
                ];
            }
        }

        $openDup = $db->prepare("SELECT id FROM tabs WHERE tab_name = ? AND status = 'open' AND id != ? LIMIT 1");
        $openDup->execute([$tabName, $origTabId]);
        if ($openDup->fetchColumn()) {
            throw new RuntimeException('An open tab with this name already exists. Close or rename it first.');
        }

        // Restore all tabs as OPEN without payments so they can be paid again
        $wasClosedPaidTab = false; // Always restore as unpaid/open
        $status = 'open';
        $terminalMac = $void['terminal_mac'] ?? null;
        $terminalName = $void['terminal_name'] ?? null;
        $gratuityOn = tab_default_gratuity_enabled_on_create($db);

        $repopulateTab = tab_restore_find_repopulate_tab($db, $origTabId, $tabName);
        $reuseId = null;
        if ($repopulateTab === null) {
            $idCheck = $db->prepare('SELECT id FROM tabs WHERE id = ?');
            $idCheck->execute([$origTabId]);
            if (!$idCheck->fetchColumn()) {
                $reuseId = $origTabId;
            }
        }

        if ($repopulateTab !== null) {
            $newTabId = $origTabId;
            tab_restore_clear_tab_children($db, $newTabId);
            $updTab = $db->prepare("
                UPDATE tabs
                SET tab_name = ?, opening_balance = 0, current_balance = 0, status = ?, cashier_id = ?,
                    gratuity_enabled = ?, terminal_mac = ?, terminal_name = ?, closed_at = CASE WHEN ? = 'closed' THEN datetime('now') ELSE NULL END
                WHERE id = ?
            ");
            $updTab->execute([$tabName, $status, $cashierId, $gratuityOn, $terminalMac, $terminalName, $status, $newTabId]);
        } elseif ($reuseId !== null) {
            $insTab = $db->prepare("
                INSERT INTO tabs (id, tab_name, opening_balance, current_balance, status, cashier_id, gratuity_enabled, terminal_mac, terminal_name, opened_at)
                VALUES (?, ?, 0, 0, ?, ?, ?, ?, ?, datetime('now'))
            ");
            $insTab->execute([$reuseId, $tabName, $status, $cashierId, $gratuityOn, $terminalMac, $terminalName]);
            $newTabId = $reuseId;
            $seqRow = $db->query('SELECT seq FROM sqlite_sequence WHERE name = \'tabs\'')->fetch(PDO::FETCH_ASSOC);
            if ($seqRow && (int) ($seqRow['seq'] ?? 0) < $reuseId) {
                $db->prepare('UPDATE sqlite_sequence SET seq = ? WHERE name = \'tabs\'')->execute([$reuseId]);
            } elseif (!$seqRow) {
                $db->prepare('INSERT INTO sqlite_sequence (name, seq) VALUES (\'tabs\', ?)')->execute([$reuseId]);
            }
        } else {
            $insTab = $db->prepare("
                INSERT INTO tabs (tab_name, opening_balance, current_balance, status, cashier_id, gratuity_enabled, terminal_mac, terminal_name, opened_at)
                VALUES (?, 0, 0, ?, ?, ?, ?, ?, datetime('now'))
            ");
            $insTab->execute([$tabName, $status, $cashierId, $gratuityOn, $terminalMac, $terminalName]);
            $newTabId = (int) $db->lastInsertId();
        }

        tab_restore_insert_items($db, $newTabId, $lines, $actor);

        if ($src === 'voided_tab') {
            tab_restore_adjust_stock_for_voided_lines($db, $lines);
        }

        // Only replay payments for tabs deleted from the list after they were fully paid.
        // Voided tabs come back open so staff can take payment again.
        if ($wasClosedPaidTab) {
            tab_restore_apply_recorded_payments($db, $newTabId, $void, $lines, $cashierId, $orderIds);
        }

        recalculateTabBalance($db, $newTabId);

        // Always keep restored tabs open so they can be paid
        $db->prepare("UPDATE tabs SET status = 'open', closed_at = NULL, closed_by = NULL WHERE id = ?")->execute([$newTabId]);
        recalculateTabBalance($db, $newTabId);

        $db->prepare('DELETE FROM void_transactions WHERE id = ?')->execute([$voidTransactionId]);
        $db->commit();

        return [
            'ok' => true,
            'tab_id' => $newTabId,
            'tab_name' => $tabName,
            'view_url' => 'view-tab.php?id=' . $newTabId,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        return ['ok' => false, 'error' => $e->getMessage()];
    }
}

/**
 * @param list<int> $voidTransactionIds
 * @return array{
 *   ok: bool,
 *   restored: int,
 *   failed: int,
 *   results: list<array{void_id: int, ok: bool, tab_id?: int, tab_name?: string, error?: string}>,
 *   error?: string
 * }
 */
function restore_tabs_from_void_transactions_bulk(PDO $db, array $voidTransactionIds, ?string $restoredByUsername = null): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $voidTransactionIds), static function ($id) {
        return $id > 0;
    })));
    if ($ids === []) {
        return ['ok' => false, 'restored' => 0, 'failed' => 0, 'results' => [], 'error' => 'No history entries selected'];
    }

    $results = [];
    $restored = 0;
    $failed = 0;
    foreach ($ids as $voidId) {
        $one = restore_tab_from_void_transaction($db, $voidId, $restoredByUsername);
        if ($one['ok'] ?? false) {
            $restored++;
            $results[] = [
                'void_id' => $voidId,
                'ok' => true,
                'tab_id' => (int) ($one['tab_id'] ?? 0),
                'tab_name' => (string) ($one['tab_name'] ?? ''),
            ];
        } else {
            $failed++;
            $results[] = [
                'void_id' => $voidId,
                'ok' => false,
                'error' => (string) ($one['error'] ?? 'Restore failed'),
            ];
        }
    }

    return [
        'ok' => $restored > 0,
        'restored' => $restored,
        'failed' => $failed,
        'results' => $results,
        'error' => $restored === 0 ? 'No tabs could be restored' : null,
    ];
}

/**
 * @param list<int> $orderIds
 * @return list<int>
 */
function tab_restore_filter_existing_order_ids(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static function ($id) {
        return $id > 0;
    })));
    if ($orderIds === []) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $db->prepare("SELECT id FROM orders WHERE id IN ($ph)");
    $stmt->execute($orderIds);
    $found = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    return array_values(array_intersect($orderIds, $found));
}

/**
 * Copy real order_items from linked POS orders (void JSON order_ids).
 *
 * @param list<int> $sourceOrderIds
 */
function tab_restore_sql_copy_order_items_from_orders(PDO $db, int $targetOrderId, array $sourceOrderIds): int
{
    if ($targetOrderId <= 0) {
        return 0;
    }
    $sourceOrderIds = tab_restore_filter_existing_order_ids($db, $sourceOrderIds);
    if ($sourceOrderIds === []) {
        return 0;
    }
    $ph = implode(',', array_fill(0, count($sourceOrderIds), '?'));
    $stmt = $db->prepare("
        INSERT INTO order_items (order_id, product_name, quantity, price, buying_price)
        SELECT ?, oi.product_name, oi.quantity, oi.price, oi.buying_price
        FROM order_items oi
        WHERE oi.order_id IN ($ph)
          AND TRIM(COALESCE(oi.product_name, '')) NOT LIKE 'Tab:%'
          AND TRIM(COALESCE(oi.product_name, '')) NOT LIKE 'Tab sale%'
        ORDER BY oi.order_id, oi.id
    ");
    $params = array_merge([$targetOrderId], $sourceOrderIds);
    $stmt->execute($params);

    return $stmt->rowCount();
}

/**
 * Best POS order on the same tab (real line items, not TAB-HIST synthetic).
 */
function tab_restore_find_sibling_source_order_id(
    PDO $db,
    int $excludeOrderId,
    string $tabName,
    float $orderTotal,
    ?string $createdAt
): int {
    if ($excludeOrderId <= 0) {
        return 0;
    }
    $tabName = trim($tabName);
    if ($tabName === '') {
        return 0;
    }
    $createdAt = trim((string) $createdAt);
    if ($createdAt === '') {
        $createdAt = app_date('Y-m-d H:i:s');
    }
    $tabLineExact = 'Tab: ' . $tabName;

    $stmt = $db->prepare("
        SELECT src.id
        FROM orders src
        WHERE src.id != ?
          AND (
              TRIM(COALESCE(src.tab_name, '')) = ?
              OR EXISTS (
                  SELECT 1 FROM order_items x
                  WHERE x.order_id = src.id
                    AND TRIM(COALESCE(x.product_name, '')) = ?
              )
              OR src.id IN (
                  SELECT CAST(tp.order_id AS INTEGER)
                  FROM tab_payments tp
                  INNER JOIN tabs t ON t.id = tp.tab_id
                  WHERE TRIM(COALESCE(t.tab_name, '')) = ?
                    AND tp.order_id IS NOT NULL
                    AND CAST(tp.order_id AS INTEGER) > 0
              )
          )
          AND EXISTS (
              SELECT 1 FROM order_items x
              WHERE x.order_id = src.id
                AND TRIM(COALESCE(x.product_name, '')) NOT LIKE 'Tab:%'
                AND TRIM(COALESCE(x.product_name, '')) NOT LIKE 'Tab sale%'
          )
          AND NOT EXISTS (
              SELECT 1 FROM eft_payments ep
              WHERE ep.order_id = src.id
                AND COALESCE(ep.transaction_ref, '') LIKE 'TAB-HIST-%'
          )
        ORDER BY ABS(src.total - ?),
                 ABS(
                     CAST(strftime('%s', src.created_at) AS INTEGER)
                     - CAST(strftime('%s', ?) AS INTEGER)
                 )
        LIMIT 1
    ");
    $stmt->execute([
        $excludeOrderId,
        $tabName,
        $tabLineExact,
        $tabName,
        $orderTotal,
        $createdAt,
    ]);
    $id = (int) $stmt->fetchColumn();

    return $id > 0 ? $id : 0;
}

/**
 * Copy order_items from the best matching non–TAB-HIST order on the same tab.
 */
function tab_restore_sql_copy_order_items_from_sibling_tab(
    PDO $db,
    int $targetOrderId,
    string $tabName,
    float $orderTotal,
    ?string $createdAt
): int {
    if ($targetOrderId <= 0) {
        return 0;
    }
    $sourceId = tab_restore_find_sibling_source_order_id($db, $targetOrderId, $tabName, $orderTotal, $createdAt);
    if ($sourceId <= 0) {
        return 0;
    }

    return tab_restore_sql_copy_order_items_from_orders($db, $targetOrderId, [$sourceId]);
}

/**
 * Insert order_items from void_transactions.items JSON (lines array).
 */
function tab_restore_sql_insert_order_items_from_void_json(PDO $db, int $targetOrderId, int $voidTransactionId): int
{
    if ($targetOrderId <= 0 || $voidTransactionId <= 0) {
        return 0;
    }
    $stmt = $db->prepare("
        INSERT INTO order_items (order_id, product_name, quantity, price, buying_price)
        SELECT
            ?,
            TRIM(COALESCE(
                json_extract(j.value, '$.product_name'),
                json_extract(j.value, '$.name'),
                ''
            )),
            CAST(COALESCE(
                NULLIF(json_extract(j.value, '$.quantity'), ''),
                NULLIF(json_extract(j.value, '$.qty'), ''),
                1
            ) AS REAL),
            ROUND(
                CASE
                    WHEN ABS(COALESCE(CAST(json_extract(j.value, '$.unit_price') AS REAL), 0)) > 0.001
                        THEN CAST(COALESCE(json_extract(j.value, '$.quantity'), json_extract(j.value, '$.qty'), 1) AS REAL)
                             * CAST(json_extract(j.value, '$.unit_price') AS REAL)
                    WHEN ABS(COALESCE(CAST(json_extract(j.value, '$.line_total') AS REAL), 0)) > 0.001
                        THEN CAST(json_extract(j.value, '$.line_total') AS REAL)
                    ELSE CAST(COALESCE(json_extract(j.value, '$.price'), 0) AS REAL)
                END,
                2
            ),
            (
                SELECT p.buying_price
                FROM products p
                WHERE p.name = TRIM(COALESCE(
                    json_extract(j.value, '$.product_name'),
                    json_extract(j.value, '$.name'),
                    ''
                ))
                LIMIT 1
            )
        FROM void_transactions vt,
             json_each(
                 CASE
                     WHEN json_valid(vt.items) = 1
                          AND json_type(vt.items, '$.lines') = 'array'
                         THEN json_extract(vt.items, '$.lines')
                     WHEN json_valid(vt.items) = 1
                          AND json_type(vt.items) = 'array'
                         THEN vt.items
                     ELSE '[]'
                 END
             ) AS j
        WHERE vt.id = ?
          AND TRIM(COALESCE(
              json_extract(j.value, '$.product_name'),
              json_extract(j.value, '$.name'),
              ''
          )) != ''
          AND TRIM(COALESCE(
              json_extract(j.value, '$.product_name'),
              json_extract(j.value, '$.name'),
              ''
          )) NOT LIKE 'Tab:%'
    ");
    $stmt->execute([$targetOrderId, $voidTransactionId]);

    return $stmt->rowCount();
}

/**
 * Prefer SQL copies from history payload / sibling tab orders before placeholder lines.
 *
 * @param list<array{product_name: string, quantity: float, unit_price: float}> $fallbackLines
 */
function tab_restore_insert_order_items_for_void_order(
    PDO $db,
    int $orderId,
    array $void,
    string $tabName,
    float $orderTotal,
    string $createdAt,
    array $fallbackLines
): void {
    $voidId = (int) ($void['id'] ?? 0);
    $linkedIds = tab_restore_void_order_ids($db, $void);
    $inserted = tab_restore_sql_copy_order_items_from_orders($db, $orderId, $linkedIds);
    if ($inserted <= 0 && $voidId > 0) {
        $inserted = tab_restore_sql_insert_order_items_from_void_json($db, $orderId, $voidId);
    }
    if ($inserted <= 0) {
        $inserted = tab_restore_sql_copy_order_items_from_sibling_tab(
            $db,
            $orderId,
            $tabName,
            $orderTotal,
            $createdAt
        );
    }
    if ($inserted > 0) {
        return;
    }

    $buyStmt = $db->prepare('SELECT buying_price FROM products WHERE name = ? LIMIT 1');
    $itemIns = $db->prepare('INSERT INTO order_items (order_id, product_name, quantity, price, buying_price) VALUES (?, ?, ?, ?, ?)');
    foreach ($fallbackLines as $line) {
        $lineTotal = round((float) $line['quantity'] * (float) $line['unit_price'], 2);
        $buyingPrice = null;
        $buyStmt->execute([$line['product_name']]);
        $bp = $buyStmt->fetchColumn();
        if ($bp !== false) {
            $buyingPrice = $bp;
        }
        $itemIns->execute([
            $orderId,
            $line['product_name'],
            $line['quantity'],
            $lineTotal,
            $buyingPrice,
        ]);
    }
}

/**
 * One-time backfill: replace Tab:… placeholders on TAB-HIST orders with real lines.
 *
 * @return array{orders_scanned: int, orders_fixed: int, items_inserted: int}
 */
function tab_restore_backfill_tab_hist_order_items(PDO $db): array
{
    $ordersScanned = 0;
    $ordersFixed = 0;
    $itemsInserted = 0;

    $stmt = $db->query("
        SELECT DISTINCT o.id, o.tab_name, o.total, o.created_at
        FROM orders o
        INNER JOIN eft_payments ep
            ON ep.order_id = o.id
           AND COALESCE(ep.transaction_ref, '') LIKE 'TAB-HIST-%'
        WHERE NOT EXISTS (
            SELECT 1 FROM order_items oi
            WHERE oi.order_id = o.id
              AND TRIM(COALESCE(oi.product_name, '')) NOT LIKE 'Tab:%'
              AND TRIM(COALESCE(oi.product_name, '')) NOT LIKE 'Tab sale%'
        )
        ORDER BY o.id
    ");
    $targets = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $delPlaceholder = $db->prepare("
        DELETE FROM order_items
        WHERE order_id = ?
          AND (
              TRIM(COALESCE(product_name, '')) LIKE 'Tab:%'
              OR TRIM(COALESCE(product_name, '')) LIKE 'Tab sale%'
          )
    ");

    foreach ($targets as $row) {
        $ordersScanned++;
        $orderId = (int) ($row['id'] ?? 0);
        if ($orderId <= 0) {
            continue;
        }
        $tabName = trim((string) ($row['tab_name'] ?? ''));
        $total = (float) ($row['total'] ?? 0);
        $createdAt = trim((string) ($row['created_at'] ?? ''));

        if (!function_exists('tab_order_items_recovery_materialize')) {
            require_once __DIR__ . '/includes/report_order_items_lib.php';
        }

        $recovered = tab_order_items_recovery_materialize(
            $db,
            $orderId,
            $tabName !== '' ? $tabName : null,
            null,
            $total,
            $createdAt,
            null,
            null
        );
        $inserted = count($recovered);
        if ($inserted <= 0) {
            continue;
        }
        $delPlaceholder->execute([$orderId]);
        $ordersFixed++;
        $itemsInserted += $inserted;
    }

    return [
        'orders_scanned' => $ordersScanned,
        'orders_fixed' => $ordersFixed,
        'items_inserted' => $itemsInserted,
    ];
}

/**
 * Order lines for reports only — never touches inventory.
 *
 * @param list<array{product_name: string, quantity: float, unit_price: float}> $resolvedLines
 * @return list<array{product_name: string, quantity: float, unit_price: float}>
 */
function tab_restore_order_lines_for_report(PDO $db, array $void, array $resolvedLines): array
{
    $lines = $resolvedLines;
    if ($lines === []) {
        $lines = tab_restore_parse_void_items($void);
    }
    if ($lines === []) {
        $orderIds = tab_restore_void_order_ids($db, $void);
        $existing = tab_restore_filter_existing_order_ids($db, $orderIds);
        if ($existing !== []) {
            return void_transaction_tab_lines_from_order_ids($db, $existing);
        }
    }

    $out = [];
    foreach ($lines as $line) {
        $name = trim((string) ($line['product_name'] ?? ''));
        if ($name === '' || strcasecmp($name, 'Restored tab total') === 0) {
            continue;
        }
        $qty = (float) ($line['quantity'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $unitPrice = round((float) ($line['unit_price'] ?? 0), 2);
        if ($unitPrice <= 0.001) {
            $unitPrice = round((float) ($line['price'] ?? 0), 2);
            if ($qty > 0 && $unitPrice > $qty) {
                $unitPrice = round($unitPrice / $qty, 2);
            }
        }
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
        ];
    }

    if ($out !== []) {
        return $out;
    }

    require_once __DIR__ . '/includes/report_order_items_lib.php';
    $tabName = trim((string) ($void['tab_name'] ?? ''));
    $voidedAt = trim((string) ($void['voided_at'] ?? ''));
    $historyTotal = round((float) ($void['total'] ?? 0), 2);
    if ($historyTotal <= 0.009) {
        $historyTotal = round((float) ($void['cash_received'] ?? 0) + (float) ($void['eft_amount'] ?? 0), 2);
    }
    $fromSibling = report_find_tab_payment_order_items($db, 0, $tabName, $historyTotal, $voidedAt);
    if ($fromSibling === []) {
        $fromSibling = report_find_void_history_items_for_tab($db, $tabName, $historyTotal, $voidedAt);
    }
    foreach ($fromSibling as $line) {
        $name = trim((string) ($line['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = (float) ($line['quantity'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $lineTotal = round((float) ($line['price'] ?? 0), 2);
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'unit_price' => round($qty > 0 ? $lineTotal / $qty : $lineTotal, 2),
        ];
    }
    if ($out !== []) {
        return $out;
    }

    return tab_restore_fallback_report_lines($void);
}

/**
 * @return list<array{product_name: string, quantity: float, unit_price: float}>
 */
function tab_restore_fallback_report_lines(array $void): array
{
    $total = round((float) ($void['total'] ?? 0), 2);
    if ($total <= 0.009) {
        $total = round((float) ($void['cash_received'] ?? 0) + (float) ($void['eft_amount'] ?? 0), 2);
    }
    if ($total <= 0.009) {
        throw new RuntimeException('No sale amount found on this history entry.');
    }

    $tabName = trim((string) ($void['tab_name'] ?? ''));
    $label = $tabName !== '' ? ('Tab: ' . $tabName) : 'Tab sale (restored from history)';

    return [[
        'product_name' => $label,
        'quantity' => 1.0,
        'unit_price' => $total,
    ]];
}

/**
 * Recreate a POS order from a tab history void row (no credit tab, no stock changes).
 *
 * @param list<array{product_name: string, quantity: float, unit_price: float}> $lines
 */
function tab_restore_create_order_from_void_snapshot(PDO $db, array $void, array $lines, string $cashierId): int
{
    ensure_orders_tab_snapshot_columns($db);

    $orderLines = tab_restore_order_lines_for_report($db, $void, $lines);

    $payAmounts = void_transaction_report_payment_amounts($db, $void);
    $cashIn = round((float) ($payAmounts['cash'] ?? 0), 2);
    $eft = round((float) ($payAmounts['eft'] ?? 0), 2);
    $linesTotal = tab_restore_lines_subtotal($orderLines);
    $total = round((float) ($void['total'] ?? 0), 2);
    if ($total <= 0.009) {
        $total = $linesTotal;
    }
    if ($total <= 0.009) {
        $total = round($cashIn + $eft, 2);
    }
    if ($total <= 0.009) {
        $total = $linesTotal;
    }

    if ($cashIn <= 0.009 && $eft <= 0.009) {
        $cashIn = $total;
    } elseif ($eft > 0.009 && $cashIn <= 0.009 && $total > $eft) {
        $cashIn = round($total - $eft, 2);
    } elseif ($cashIn > 0.009 && $eft <= 0.009 && $total > $cashIn) {
        $eft = round($total - $cashIn, 2);
    }

    $voidedAt = trim((string) ($void['voided_at'] ?? ''));
    $createdAt = $voidedAt !== '' ? $voidedAt : app_date('Y-m-d H:i:s');
    $tabName = trim((string) ($void['tab_name'] ?? ''));
    $tabCashier = trim((string) ($void['cashier_id'] ?? ''));
    if ($tabCashier === '') {
        $tabCashier = $cashierId;
    }

    $orderIns = $db->prepare('
        INSERT INTO orders (
            total, cash_received, created_at, cashier_id,
            terminal_mac, terminal_name, tab_name, tab_cashier_id
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ');
    $orderIns->execute([
        $total,
        $cashIn > 0.009 ? $cashIn : ($eft > 0.009 ? 0 : $total),
        $createdAt,
        $cashierId !== '' ? $cashierId : null,
        $void['terminal_mac'] ?? null,
        $void['terminal_name'] ?? null,
        $tabName !== '' ? $tabName : null,
        $tabCashier !== '' ? $tabCashier : null,
    ]);
    $orderId = (int) $db->lastInsertId();

    tab_restore_insert_order_items_for_void_order(
        $db,
        $orderId,
        $void,
        $tabName,
        $total,
        $createdAt,
        $orderLines
    );

    $transactionRef = trim((string) ($void['transaction_ref'] ?? ''));
    $walletProvider = trim((string) ($void['wallet_provider'] ?? ''));
    if ($walletProvider === '' && !empty($void['tab_id'])) {
        $fromTab = void_transaction_summarize_tab_payments($db, (int) $void['tab_id']);
        $walletProvider = trim((string) ($fromTab['wallet_provider'] ?? ''));
    }
    if ($transactionRef === '') {
        $transactionRef = 'TAB-HIST-' . $orderId;
    }
    require_once __DIR__ . '/receipt_payment_helper.php';
    $walletProvider = normalize_eft_wallet_provider($walletProvider);
    if ($eft > 0.009) {
        $db->exec("CREATE TABLE IF NOT EXISTS eft_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            transaction_ref TEXT,
            wallet_provider TEXT,
            amount REAL NOT NULL,
            cashier_id TEXT,
            payment_date TEXT,
            terminal_mac TEXT,
            terminal_name TEXT
        )");
        $eftIns = $db->prepare('
            INSERT INTO eft_payments (order_id, transaction_ref, wallet_provider, amount, cashier_id, payment_date, terminal_mac, terminal_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $eftIns->execute([
            $orderId,
            $transactionRef,
            $walletProvider,
            $eft,
            $cashierId !== '' ? $cashierId : null,
            $createdAt,
            $void['terminal_mac'] ?? null,
            $void['terminal_name'] ?? null,
        ]);
    }

    if ($cashIn > 0.009 && $eft > 0.009) {
        $db->exec("CREATE TABLE IF NOT EXISTS mixed_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            order_id INTEGER NOT NULL,
            cash_amount REAL NOT NULL,
            eft_amount REAL NOT NULL,
            eft_transaction_ref TEXT,
            eft_wallet_provider TEXT,
            cashier_id TEXT,
            terminal_mac TEXT,
            terminal_name TEXT
        )");
        $mixedIns = $db->prepare('
            INSERT INTO mixed_payments (order_id, cash_amount, eft_amount, eft_transaction_ref, eft_wallet_provider, cashier_id, terminal_mac, terminal_name)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $mixedIns->execute([
            $orderId,
            $cashIn,
            $eft,
            $transactionRef,
            $walletProvider,
            $cashierId !== '' ? $cashierId : null,
            $void['terminal_mac'] ?? null,
            $void['terminal_name'] ?? null,
        ]);
    }

    return $orderId;
}

/**
 * Remove tab history entry and keep/restore sales on Transactions (reports.php), not Credit Tabs.
 *
 * @return array{
 *   ok: bool,
 *   error?: string,
 *   order_ids?: list<int>,
 *   reports_url?: string,
 *   business_date?: string
 * }
 */
function restore_transaction_from_void_transaction(PDO $db, int $voidTransactionId, ?string $restoredByUsername = null): array
{
    ensureVoidTransactionsExtendedSchema($db);

    $stmt = $db->prepare('SELECT * FROM void_transactions WHERE id = ?');
    $stmt->execute([$voidTransactionId]);
    $void = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$void) {
        return ['ok' => false, 'error' => 'History entry not found'];
    }
    if (!tab_void_entry_is_restorable($void)) {
        return ['ok' => false, 'error' => 'This entry cannot be restored as a transaction'];
    }

    $lines = tab_restore_resolve_void_lines($db, $void);
    $orderIds = tab_restore_void_order_ids($db, $void);
    $existingOrderIds = tab_restore_filter_existing_order_ids($db, $orderIds);

    $actor = trim((string) ($restoredByUsername ?? ''));
    if ($actor === '') {
        $actor = trim((string) ($_SESSION['username'] ?? 'Unknown'));
    }
    $cashierId = trim((string) ($void['cashier_id'] ?? ''));
    if ($cashierId === '') {
        $cashierId = $actor;
    }
    $tabName = trim((string) ($void['tab_name'] ?? ''));
    $tabCashier = $cashierId;

    $db->beginTransaction();
    try {
        $finalOrderIds = $existingOrderIds;

        if ($finalOrderIds === []) {
            $newOrderId = tab_restore_create_order_from_void_snapshot($db, $void, $lines, $cashierId);
            $finalOrderIds = [$newOrderId];
        } elseif ($tabName !== '') {
            orders_snapshot_tab_on_orders($db, $finalOrderIds, $tabName, $tabCashier);
        }

        $db->prepare('DELETE FROM void_transactions WHERE id = ?')->execute([$voidTransactionId]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }

        return ['ok' => false, 'error' => $e->getMessage()];
    }

    $voidedAt = trim((string) ($void['voided_at'] ?? ''));
    $businessDate = $voidedAt !== '' ? date('Y-m-d', strtotime($voidedAt)) : date('Y-m-d');

    return [
        'ok' => true,
        'order_ids' => $finalOrderIds,
        'business_date' => $businessDate,
        'reports_url' => 'reports.php',
    ];
}

/**
 * @param list<int> $voidTransactionIds
 * @return array{
 *   ok: bool,
 *   restored: int,
 *   failed: int,
 *   results: list<array{void_id: int, ok: bool, order_ids?: list<int>, business_date?: string, error?: string}>,
 *   error?: string
 * }
 */
function restore_transactions_from_void_transactions_bulk(PDO $db, array $voidTransactionIds, ?string $restoredByUsername = null): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $voidTransactionIds), static function ($id) {
        return $id > 0;
    })));
    if ($ids === []) {
        return ['ok' => false, 'restored' => 0, 'failed' => 0, 'results' => [], 'error' => 'No history entries selected'];
    }

    $results = [];
    $restored = 0;
    $failed = 0;
    foreach ($ids as $voidId) {
        $one = restore_transaction_from_void_transaction($db, $voidId, $restoredByUsername);
        if ($one['ok'] ?? false) {
            $restored++;
            $results[] = [
                'void_id' => $voidId,
                'ok' => true,
                'order_ids' => $one['order_ids'] ?? [],
                'business_date' => (string) ($one['business_date'] ?? ''),
            ];
        } else {
            $failed++;
            $results[] = [
                'void_id' => $voidId,
                'ok' => false,
                'error' => (string) ($one['error'] ?? 'Restore failed'),
            ];
        }
    }

    return [
        'ok' => $restored > 0,
        'restored' => $restored,
        'failed' => $failed,
        'results' => $results,
        'error' => $restored === 0 ? 'No transactions could be restored' : null,
    ];
}
