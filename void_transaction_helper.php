<?php
require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/void_transaction_items_payload.php';

/**
 * Ensures void_transactions has columns for deleted-sale tracking and inserts audit rows.
 */
function ensureVoidTransactionsExtendedSchema(PDO $db): void
{
    require_once __DIR__ . '/terminal_helper.php';
    ensureTerminalSchema($db);

    $db->exec("CREATE TABLE IF NOT EXISTS void_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER,
        total DECIMAL(10, 2) NOT NULL,
        cash_received DECIMAL(10, 2) NOT NULL,
        items TEXT NOT NULL,
        payment_method TEXT,
        transaction_ref TEXT,
        wallet_provider TEXT,
        eft_amount DECIMAL(10, 2),
        cashier_id TEXT,
        voided_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )");

    $voidTransactionColumns = [
        'void_source' => "TEXT DEFAULT 'void'",
        'credit_sale_id' => 'INTEGER NULL',
        'creditor_name' => 'TEXT NULL',
        'terminal_mac' => 'TEXT NULL',
        'terminal_name' => 'TEXT NULL',
        'tab_id' => 'INTEGER NULL',
        'tab_name' => 'TEXT NULL',
        'tab_restored_at' => 'TEXT NULL',
        'tab_restored_tab_id' => 'INTEGER NULL',
        'transaction_restored_at' => 'TEXT NULL',
        'transaction_ref' => 'TEXT',
        'wallet_provider' => 'TEXT',
        'eft_amount' => 'DECIMAL(10, 2)',
        'cashier_id' => 'TEXT',
    ];
    foreach ($voidTransactionColumns as $column => $definition) {
        if (!preg_match('/^[a-z_]+$/', $column)) {
            continue;
        }
        try {
            $db->exec("ALTER TABLE void_transactions ADD COLUMN {$column} {$definition}");
        } catch (PDOException $e) {
        }
    }
}

/**
 * @return list<array{product_name: string, quantity: float|int, price: float}>
 */
function void_transaction_items_lines_for_display(?string $itemsField): array
{
    $payload = void_transaction_decode_items_payload($itemsField);
    $out = [];
    foreach ($payload['lines'] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $name = (string) ($row['product_name'] ?? $row['name'] ?? $row['productName'] ?? '');
        $qty = $row['quantity'] ?? $row['qty'] ?? 1;
        $price = $row['price'] ?? $row['line_total'] ?? $row['total'] ?? 0;
        $out[] = [
            'product_name' => $name,
            'quantity' => is_numeric($qty) ? 0 + $qty : 1,
            'price' => is_numeric($price) ? (float) $price : 0.0,
        ];
    }

    return $out;
}

/**
 * @return list<array{product_name: string, quantity: float, unit_price: float}>
 */
function void_transaction_tab_lines_from_order_ids(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static function ($id) {
        return $id > 0;
    })));
    if ($orderIds === []) {
        return [];
    }
    $ph = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $db->prepare("SELECT product_name, quantity, price FROM order_items WHERE order_id IN ($ph) ORDER BY order_id, id");
    $stmt->execute($orderIds);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = (float) ($row['quantity'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $lineTotal = (float) ($row['price'] ?? 0);
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'unit_price' => round($qty > 0 ? $lineTotal / $qty : $lineTotal, 2),
        ];
    }

    return $out;
}

/**
 * Sum cash / EFT collected on a tab (handles mixed via linked orders).
 *
 * @return array{cash: float, eft: float, transaction_ref: ?string, wallet_provider: ?string}
 */
function void_transaction_summarize_tab_payments(PDO $db, int $tabId): array
{
    $cashReceived = 0.0;
    $eftAmount = 0.0;
    $transactionRef = null;
    $walletProvider = null;

    $payStmt = $db->prepare('SELECT payment_method, amount, transaction_ref, wallet_provider, order_id FROM tab_payments WHERE tab_id = ?');
    $payStmt->execute([$tabId]);
    $mixedStmt = null;
    $eftStmt = null;

    foreach ($payStmt->fetchAll(PDO::FETCH_ASSOC) as $payment) {
        $amt = (float) ($payment['amount'] ?? 0);
        $method = strtolower(trim((string) ($payment['payment_method'] ?? 'cash')));
        $orderId = (int) ($payment['order_id'] ?? 0);

        if ($method === 'eft') {
            $eftAmount += $amt;
        } elseif ($method === 'mixed') {
            $splitCash = 0.0;
            $splitEft = 0.0;
            if ($orderId > 0) {
                if ($mixedStmt === null) {
                    $mixedStmt = $db->prepare('SELECT cash_amount, eft_amount FROM mixed_payments WHERE order_id = ? LIMIT 1');
                }
                $mixedStmt->execute([$orderId]);
                $mix = $mixedStmt->fetch(PDO::FETCH_ASSOC);
                if ($mix) {
                    $splitCash = (float) ($mix['cash_amount'] ?? 0);
                    $splitEft = (float) ($mix['eft_amount'] ?? 0);
                } else {
                    if ($eftStmt === null) {
                        $eftStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?');
                    }
                    $eftStmt->execute([$orderId]);
                    $splitEft = (float) $eftStmt->fetchColumn();
                    $splitCash = max(0.0, round($amt - $splitEft, 2));
                }
            }
            if ($splitCash <= 0.009 && $splitEft <= 0.009) {
                $splitCash = $amt;
            }
            $cashReceived += $splitCash;
            $eftAmount += $splitEft;
        } else {
            $cashReceived += $amt;
        }

        if ($transactionRef === null && trim((string) ($payment['transaction_ref'] ?? '')) !== '') {
            $transactionRef = trim((string) $payment['transaction_ref']);
        }
        if ($walletProvider === null && trim((string) ($payment['wallet_provider'] ?? '')) !== '') {
            $walletProvider = trim((string) $payment['wallet_provider']);
        }
    }

    return [
        'cash' => round($cashReceived, 2),
        'eft' => round($eftAmount, 2),
        'transaction_ref' => $transactionRef,
        'wallet_provider' => $walletProvider,
    ];
}

/**
 * @param list<int> $orderIds
 * @return array{cash: float, eft: float}
 */
function void_transaction_cash_eft_from_order_ids(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static function ($id) {
        return $id > 0;
    })));
    if ($orderIds === []) {
        return ['cash' => 0.0, 'eft' => 0.0];
    }

    $cash = 0.0;
    $eft = 0.0;
    $ph = implode(',', array_fill(0, count($orderIds), '?'));
    $orderStmt = $db->prepare("SELECT id, total FROM orders WHERE id IN ($ph)");
    $orderStmt->execute($orderIds);
    $orders = $orderStmt->fetchAll(PDO::FETCH_ASSOC);
    $eftStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?');
    $mixedStmt = $db->prepare('SELECT cash_amount, eft_amount FROM mixed_payments WHERE order_id = ? LIMIT 1');

    foreach ($orders as $order) {
        $orderId = (int) ($order['id'] ?? 0);
        $orderTotal = (float) ($order['total'] ?? 0);
        if ($orderId <= 0) {
            continue;
        }
        $mixedStmt->execute([$orderId]);
        $mix = $mixedStmt->fetch(PDO::FETCH_ASSOC);
        if ($mix) {
            $cash += (float) ($mix['cash_amount'] ?? 0);
            $eft += (float) ($mix['eft_amount'] ?? 0);
            continue;
        }
        $eftStmt->execute([$orderId]);
        $orderEft = (float) $eftStmt->fetchColumn();
        $eft += $orderEft;
        $cash += max(0.0, round($orderTotal - $orderEft, 2));
    }

    return ['cash' => round($cash, 2), 'eft' => round($eft, 2)];
}

/**
 * Cash / EFT columns for Tabs History (prefers stored void row, then linked orders).
 *
 * @return array{cash: float, eft: float, unpaid_void: bool, unpaid_total: float}
 */
function void_transaction_report_payment_amounts(PDO $db, array $void): array
{
    $cash = round((float) ($void['cash_received'] ?? 0), 2);
    $eft = round((float) ($void['eft_amount'] ?? 0), 2);
    $total = round((float) ($void['total'] ?? 0), 2);
    $src = strtolower(trim((string) ($void['void_source'] ?? '')));

    if ($cash + $eft <= 0.009) {
        $payload = void_transaction_decode_items_payload((string) ($void['items'] ?? ''));
        $fromOrders = void_transaction_cash_eft_from_order_ids($db, $payload['order_ids']);
        if ($fromOrders['cash'] + $fromOrders['eft'] > 0.009) {
            $cash = $fromOrders['cash'];
            $eft = $fromOrders['eft'];
        }
    }

    $paid = round($cash + $eft, 2);
    $unpaidVoid = in_array($src, ['voided_tab', 'voided_tab_item'], true)
        && $paid <= 0.009
        && $total > 0.009;

    return [
        'cash' => $cash,
        'eft' => $eft,
        'unpaid_void' => $unpaidVoid,
        'unpaid_total' => $unpaidVoid ? $total : 0.0,
    ];
}

/**
 * Snapshot a voided credit tab before its rows are deleted (for void reports).
 *
 * @param array<string, mixed> $tab Row from tabs (must include id, tab_name)
 */
function recordVoidForDeletedTab(PDO $db, array $tab, ?string $voidedByUsername = null, string $voidSource = 'voided_tab'): ?int
{
    ensureVoidTransactionsExtendedSchema($db);

    $tabId = (int) ($tab['id'] ?? 0);
    if ($tabId <= 0) {
        return null;
    }

    $orderIdsStmt = $db->prepare('SELECT DISTINCT order_id FROM tab_payments WHERE tab_id = ? AND order_id IS NOT NULL');
    $orderIdsStmt->execute([$tabId]);
    $linkedOrderIds = array_values(array_filter(array_map('intval', $orderIdsStmt->fetchAll(PDO::FETCH_COLUMN))));

    $itemsStmt = $db->prepare('SELECT product_name, quantity, price FROM tab_items WHERE tab_id = ? ORDER BY id');
    $itemsStmt->execute([$tabId]);
    $itemsPayload = [];
    $total = 0.0;
    foreach ($itemsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $qty = (float) $row['quantity'];
        $price = (float) $row['price'];
        $itemsPayload[] = [
            'name' => $row['product_name'],
            'quantity' => $qty,
            'price' => $price,
        ];
        $total += $qty * $price;
    }

    if ($itemsPayload === [] && $linkedOrderIds !== []) {
        foreach (void_transaction_tab_lines_from_order_ids($db, $linkedOrderIds) as $line) {
            $itemsPayload[] = [
                'name' => $line['product_name'],
                'quantity' => $line['quantity'],
                'price' => $line['unit_price'],
            ];
            $total += (float) $line['quantity'] * (float) $line['unit_price'];
        }
    }

    $paymentTotals = void_transaction_summarize_tab_payments($db, $tabId);
    $cashReceived = $paymentTotals['cash'];
    $eftAmount = $paymentTotals['eft'];
    $transactionRef = $paymentTotals['transaction_ref'];
    $walletProvider = $paymentTotals['wallet_provider'];

    if ($cashReceived + $eftAmount <= 0.009 && $linkedOrderIds !== []) {
        $fromOrders = void_transaction_cash_eft_from_order_ids($db, $linkedOrderIds);
        $cashReceived = $fromOrders['cash'];
        $eftAmount = $fromOrders['eft'];
    }

    $voidedBy = trim((string) ($voidedByUsername ?? ''));
    if ($voidedBy === '') {
        $voidedBy = trim((string) ($_SESSION['username'] ?? 'Unknown'));
    }
    if ($voidedBy === '') {
        $voidedBy = 'Unknown';
    }

    $tabName = trim((string) ($tab['tab_name'] ?? ''));

    if ($total <= 0.009) {
        $total = $cashReceived + $eftAmount;
    }

    $itemsJson = json_encode([
        'lines' => $itemsPayload,
        'order_ids' => $linkedOrderIds,
    ]);

    $ins = $db->prepare("
        INSERT INTO void_transactions (
            order_id, credit_sale_id, tab_id, tab_name, total, cash_received, items, payment_method,
            transaction_ref, wallet_provider, eft_amount, cashier_id, voided_at, void_source, creditor_name,
            terminal_mac, terminal_name
        ) VALUES (
            NULL, NULL, :tab_id, :tab_name, :total, :cash_received, :items, 'tab',
            :transaction_ref, :wallet_provider, :eft_amount, :cashier_id, :voided_at, :void_source, NULL,
            :terminal_mac, :terminal_name
        )
    ");
    $ins->execute([
        ':tab_id' => $tabId,
        ':tab_name' => $tabName !== '' ? $tabName : null,
        ':total' => round($total, 2),
        ':cash_received' => round($cashReceived, 2),
        ':items' => $itemsJson,
        ':transaction_ref' => $transactionRef,
        ':wallet_provider' => $walletProvider,
        ':eft_amount' => $eftAmount > 0.009 ? round($eftAmount, 2) : null,
        ':cashier_id' => $voidedBy,
        ':voided_at' => app_date('Y-m-d H:i:s'),
        ':void_source' => $voidSource !== '' ? $voidSource : 'voided_tab',
        ':terminal_mac' => $tab['terminal_mac'] ?? null,
        ':terminal_name' => $tab['terminal_name'] ?? null,
    ]);

    return (int) $db->lastInsertId();
}

/**
 * Snapshot a single voided tab line before it is removed (for void reports).
 *
 * @param array<string, mixed> $item Row from tab_items joined with tab (tab_name, tab_id)
 */
function recordVoidForVoidedTabItem(PDO $db, array $item, ?string $voidedByUsername = null, string $voidSource = 'voided_tab_item'): ?int
{
    ensureVoidTransactionsExtendedSchema($db);

    $tabId = (int) ($item['tab_id'] ?? 0);
    $itemId = (int) ($item['id'] ?? 0);
    if ($tabId <= 0 || $itemId <= 0) {
        return null;
    }

    $qty = (float) ($item['quantity'] ?? 0);
    $price = (float) ($item['price'] ?? 0);
    if ($price <= 0.001 && !empty($item['product_name'])) {
        $priceLookup = $db->prepare('SELECT price FROM products WHERE name = ? LIMIT 1');
        $priceLookup->execute([(string) $item['product_name']]);
        $catalogPrice = $priceLookup->fetchColumn();
        if ($catalogPrice !== false) {
            $price = (float) $catalogPrice;
        }
    }
    $lineTotal = round($qty * $price, 2);
    $itemsPayload = [[
        'name' => $item['product_name'] ?? 'Unknown',
        'quantity' => $qty,
        'price' => $lineTotal,
    ]];
    $total = $lineTotal;

    $voidedBy = trim((string) ($voidedByUsername ?? ''));
    if ($voidedBy === '') {
        $voidedBy = trim((string) ($_SESSION['username'] ?? 'Unknown'));
    }
    if ($voidedBy === '') {
        $voidedBy = 'Unknown';
    }

    $tabName = trim((string) ($item['tab_name'] ?? ''));

    $ins = $db->prepare("
        INSERT INTO void_transactions (
            order_id, credit_sale_id, tab_id, tab_name, total, cash_received, items, payment_method,
            transaction_ref, wallet_provider, eft_amount, cashier_id, voided_at, void_source, creditor_name,
            terminal_mac, terminal_name
        ) VALUES (
            NULL, NULL, :tab_id, :tab_name, :total, 0, :items, 'tab_item',
            NULL, NULL, NULL, :cashier_id, :voided_at, :void_source, NULL,
            NULL, NULL
        )
    ");
    $ins->execute([
        ':tab_id' => $tabId,
        ':tab_name' => $tabName !== '' ? $tabName : null,
        ':total' => $total,
        ':items' => json_encode($itemsPayload),
        ':cashier_id' => $voidedBy,
        ':voided_at' => app_date('Y-m-d H:i:s'),
        ':void_source' => $voidSource !== '' ? $voidSource : 'voided_tab_item',
    ]);

    return (int) $db->lastInsertId();
}

/**
 * Snapshot a deleted POS order into void_transactions (call before removing order rows).
 *
 * @return array<string, mixed>|null Receipt payload for printing, or null if order not found
 */
function recordVoidForDeletedOrder(PDO $db, int $orderId): ?array
{
    ensureVoidTransactionsExtendedSchema($db);

    $orderStmt = $db->prepare("SELECT id, total, cash_received, cashier_id, created_at, terminal_mac, terminal_name FROM orders WHERE id = ?");
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return null;
    }

    $itemsStmt = $db->prepare("SELECT product_name, quantity, price FROM order_items WHERE order_id = ? ORDER BY id");
    $itemsStmt->execute([$orderId]);
    $rows = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsPayload = [];
    foreach ($rows as $row) {
        $itemsPayload[] = [
            'name' => $row['product_name'],
            'quantity' => (float) $row['quantity'],
            'price' => (float) $row['price'],
        ];
    }

    $eftStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?");
    $eftStmt->execute([$orderId]);
    $eftSum = (float) $eftStmt->fetchColumn();

    $mixedRow = null;
    try {
        $m = $db->prepare("SELECT cash_amount, eft_amount, eft_transaction_ref, eft_wallet_provider FROM mixed_payments WHERE order_id = ? LIMIT 1");
        $m->execute([$orderId]);
        $mixedRow = $m->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
    }

    $total = (float) $order['total'];
    $paymentMethod = 'cash';
    $transactionRef = null;
    $walletProvider = null;

    if ($mixedRow && ((float) $mixedRow['eft_amount'] > 0 || (float) $mixedRow['cash_amount'] > 0)) {
        $paymentMethod = 'mixed';
        $transactionRef = $mixedRow['eft_transaction_ref'] ?? null;
        $walletProvider = $mixedRow['eft_wallet_provider'] ?? null;
    } elseif ($eftSum > 0.009) {
        $eftRow = $db->prepare("SELECT transaction_ref, wallet_provider FROM eft_payments WHERE order_id = ? ORDER BY id LIMIT 1");
        $eftRow->execute([$orderId]);
        $er = $eftRow->fetch(PDO::FETCH_ASSOC);
        if ($er) {
            $transactionRef = $er['transaction_ref'] ?? null;
            $walletProvider = $er['wallet_provider'] ?? null;
        }
        if ($eftSum >= $total - 0.02) {
            $paymentMethod = 'e-wallet';
        } else {
            $paymentMethod = 'mixed';
        }
    }

    $ins = $db->prepare("
        INSERT INTO void_transactions (
            order_id, credit_sale_id, total, cash_received, items, payment_method,
            transaction_ref, wallet_provider, eft_amount, cashier_id, voided_at, void_source, creditor_name,
            terminal_mac, terminal_name
        ) VALUES (
            :order_id, NULL, :total, :cash_received, :items, :payment_method,
            :transaction_ref, :wallet_provider, :eft_amount, :cashier_id, :voided_at, 'deleted_order', NULL,
            :terminal_mac, :terminal_name
        )
    ");
    $cashierId = $order['cashier_id'] !== null && $order['cashier_id'] !== '' ? (string) $order['cashier_id'] : 'Unknown';
    $ins->execute([
        ':order_id' => $orderId,
        ':total' => $total,
        ':cash_received' => (float) $order['cash_received'],
        ':items' => json_encode($itemsPayload),
        ':payment_method' => $paymentMethod,
        ':transaction_ref' => $transactionRef,
        ':wallet_provider' => $walletProvider,
        ':eft_amount' => $eftSum > 0 ? $eftSum : null,
        ':cashier_id' => $cashierId,
        ':voided_at' => app_date('Y-m-d H:i:s'),
        ':terminal_mac' => $order['terminal_mac'] ?? null,
        ':terminal_name' => $order['terminal_name'] ?? null,
    ]);

    require_once __DIR__ . '/void_receipt_helper.php';

    $receipt = buildVoidReceiptData([
        'void_id' => (int) $db->lastInsertId(),
        'order_id' => $orderId,
        'total' => $total,
        'cash_received' => (float) $order['cash_received'],
        'items' => $itemsPayload,
        'payment_method' => $paymentMethod,
        'transaction_ref' => $transactionRef,
        'wallet_provider' => $walletProvider,
        'eft_amount' => $eftSum > 0 ? $eftSum : null,
        'cashier_username' => $cashierId,
        'void_source' => 'deleted_order',
    ]);

    return finalizeVoidReceiptData($receipt, $db);
}

/**
 * Snapshot a deleted credit sale into void_transactions (call before removing credit sale rows).
 *
 * @return array<string, mixed>|null Receipt payload for printing, or null if sale not found
 */
function recordVoidForDeletedCreditSale(PDO $db, int $saleId): ?array
{
    ensureVoidTransactionsExtendedSchema($db);

    $saleStmt = $db->prepare("
        SELECT cs.*, cr.name AS creditor_name
        FROM credit_sales cs
        LEFT JOIN creditors cr ON cs.creditor_id = cr.id
        WHERE cs.id = ?
    ");
    $saleStmt->execute([$saleId]);
    $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);
    if (!$sale) {
        return null;
    }

    $itemsStmt = $db->prepare("SELECT product_name, quantity, price FROM credit_sale_items WHERE sale_id = ? ORDER BY id");
    $itemsStmt->execute([$saleId]);
    $rows = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $itemsPayload = [];
    foreach ($rows as $row) {
        $itemsPayload[] = [
            'name' => $row['product_name'],
            'quantity' => (float) $row['quantity'],
            'price' => (float) $row['price'],
        ];
    }

    $pm = $sale['payment_status'] ?? 'credit';
    $readablePm = in_array($pm, ['paid', 'eft', 'partial', 'unpaid'], true) ? $pm : 'credit';

    $ins = $db->prepare("
        INSERT INTO void_transactions (
            order_id, credit_sale_id, total, cash_received, items, payment_method,
            transaction_ref, wallet_provider, eft_amount, cashier_id, voided_at, void_source, creditor_name,
            terminal_mac, terminal_name
        ) VALUES (
            NULL, :credit_sale_id, :total, :cash_received, :items, :payment_method,
            NULL, NULL, NULL, :cashier_id, :voided_at, 'deleted_credit', :creditor_name,
            :terminal_mac, :terminal_name
        )
    ");
    $cashierId = $sale['cashier_id'] !== null && $sale['cashier_id'] !== '' ? (string) $sale['cashier_id'] : 'Unknown';
    $ins->execute([
        ':credit_sale_id' => $saleId,
        ':total' => (float) $sale['total_amount'],
        ':cash_received' => 0,
        ':items' => json_encode($itemsPayload),
        ':payment_method' => $readablePm,
        ':cashier_id' => $cashierId,
        ':voided_at' => app_date('Y-m-d H:i:s'),
        ':creditor_name' => $sale['creditor_name'] ?? null,
        ':terminal_mac' => $sale['terminal_mac'] ?? null,
        ':terminal_name' => $sale['terminal_name'] ?? null,
    ]);

    require_once __DIR__ . '/void_receipt_helper.php';

    return buildVoidReceiptData([
        'void_id' => (int) $db->lastInsertId(),
        'credit_sale_id' => $saleId,
        'total' => (float) $sale['total_amount'],
        'cash_received' => 0,
        'items' => $itemsPayload,
        'payment_method' => $readablePm,
        'cashier_username' => $cashierId,
        'void_source' => 'deleted_credit',
        'creditor_name' => $sale['creditor_name'] ?? null,
    ]);
}
