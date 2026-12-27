<?php

require_once __DIR__ . '/../recipe_stock_helper.php';
require_once __DIR__ . '/../recipe_deduction_helper.php';
require_once __DIR__ . '/report_transaction_edit_audit_helper.php';

/**
 * POS orders editable from Daily Report (cash / EFT checkout rows only).
 */
function reportTransactionEditReason(PDO $db, int $orderId): ?string
{
    if ($orderId <= 0) {
        return 'Invalid order.';
    }
    $stmt = $db->prepare('SELECT id FROM orders WHERE id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    if (!$stmt->fetchColumn()) {
        return 'Order not found.';
    }
    $laybye = $db->prepare('SELECT 1 FROM laybye_payments WHERE order_id = ? LIMIT 1');
    $laybye->execute([$orderId]);
    if ($laybye->fetchColumn()) {
        return 'Lay-bye payments cannot be edited here.';
    }
    return null;
}

function reportTransactionResolvePaymentMode(PDO $db, int $orderId): string
{
    $eftStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?');
    $eftStmt->execute([$orderId]);
    $eftSum = round((float) $eftStmt->fetchColumn(), 2);

    $orderStmt = $db->prepare('SELECT total, cash_received FROM orders WHERE id = ?');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return 'cash';
    }
    $total = round((float) ($order['total'] ?? 0), 2);
    $cashReceived = round((float) ($order['cash_received'] ?? 0), 2);

    $mixedStmt = $db->prepare('SELECT 1 FROM mixed_payments WHERE order_id = ? LIMIT 1');
    $mixedStmt->execute([$orderId]);
    $hasMixed = (bool) $mixedStmt->fetchColumn();

    if ($hasMixed || ($eftSum > 0 && $total - $eftSum > 0.009)) {
        return 'mixed';
    }
    if ($eftSum > 0 || ($total > 0 && $cashReceived <= 0.009)) {
        return 'eft';
    }

    return 'cash';
}

function reportTransactionFetchForEdit(PDO $db, int $orderId): array
{
    $block = reportTransactionEditReason($db, $orderId);
    if ($block !== null) {
        throw new Exception($block);
    }

    $orderStmt = $db->prepare('
        SELECT id, total, cash_received, created_at, cashier_id, terminal_mac, terminal_name,
               gratuity_amount, gratuity_included_in_total
        FROM orders WHERE id = ?
    ');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new Exception('Order not found.');
    }

    $itemsStmt = $db->prepare('
        SELECT id, product_name, quantity, price, buying_price
        FROM order_items WHERE order_id = ? ORDER BY id
    ');
    $itemsStmt->execute([$orderId]);
    $rawItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    foreach ($rawItems as $row) {
        $qty = (float) ($row['quantity'] ?? 0);
        $lineTotal = round((float) ($row['price'] ?? 0), 2);
        $unit = $qty > 0 ? round($lineTotal / $qty, 2) : $lineTotal;
        $items[] = [
            'id' => (int) ($row['id'] ?? 0),
            'product_name' => (string) ($row['product_name'] ?? ''),
            'quantity' => $qty,
            'unit_price' => $unit,
            'line_total' => $lineTotal,
        ];
    }

    $eftStmt = $db->prepare('
        SELECT wallet_provider, transaction_ref, amount, payment_date
        FROM eft_payments WHERE order_id = ? ORDER BY id
    ');
    $eftStmt->execute([$orderId]);
    $eftRows = $eftStmt->fetchAll(PDO::FETCH_ASSOC);
    $wallet = null;
    $eftRef = null;
    if ($eftRows) {
        $wallet = $eftRows[0]['wallet_provider'] ?? null;
        $eftRef = $eftRows[0]['transaction_ref'] ?? null;
    }

    $productsStmt = $db->query('SELECT name, price FROM products ORDER BY name COLLATE NOCASE');
    $products = $productsStmt ? $productsStmt->fetchAll(PDO::FETCH_ASSOC) : [];

    return [
        'order_id' => (int) $order['id'],
        'created_at' => (string) ($order['created_at'] ?? ''),
        'payment_mode' => reportTransactionResolvePaymentMode($db, $orderId),
        'wallet_provider' => $wallet,
        'transaction_ref' => $eftRef,
        'cashier_id' => (string) ($order['cashier_id'] ?? ''),
        'total' => round((float) ($order['total'] ?? 0), 2),
        'gratuity_amount' => round((float) ($order['gratuity_amount'] ?? 0), 2),
        'items' => $items,
        'products' => $products,
    ];
}

/**
 * @param array{
 *   created_at?: string,
 *   payment_mode?: string,
 *   wallet_provider?: string|null,
 *   transaction_ref?: string|null,
 *   items?: list<array{id?: int, product_name?: string, quantity?: float, unit_price?: float}>
 * } $payload
 */
function reportTransactionSaveEdit(PDO $db, int $orderId, array $payload, string $editorUsername): array
{
    $block = reportTransactionEditReason($db, $orderId);
    if ($block !== null) {
        throw new Exception($block);
    }

    $createdAt = trim((string) ($payload['created_at'] ?? ''));
    if ($createdAt === '') {
        throw new Exception('Transaction date is required.');
    }
    $ts = strtotime($createdAt);
    if ($ts === false) {
        throw new Exception('Invalid transaction date.');
    }
    $createdAtSql = date('Y-m-d H:i:s', $ts);

    $paymentMode = strtolower(trim((string) ($payload['payment_mode'] ?? 'cash')));
    if (!in_array($paymentMode, ['cash', 'eft'], true)) {
        throw new Exception('Payment type must be Cash or EFT.');
    }

    $incomingItems = $payload['items'] ?? [];
    if (!is_array($incomingItems) || count($incomingItems) === 0) {
        throw new Exception('At least one line item is required.');
    }

    $allowNegative = isSkipStockChecks($db);

    $orderStmt = $db->prepare('SELECT * FROM orders WHERE id = ?');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        throw new Exception('Order not found.');
    }

    $oldItemsStmt = $db->prepare('SELECT id, product_name, quantity, price FROM order_items WHERE order_id = ? ORDER BY id');
    $oldItemsStmt->execute([$orderId]);
    $oldItems = $oldItemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $auditBefore = [
        'created_at' => (string) ($order['created_at'] ?? ''),
        'payment_mode' => reportTransactionResolvePaymentMode($db, $orderId),
        'total' => round((float) ($order['total'] ?? 0), 2),
        'items' => reportTransactionAuditNormalizeDbItems($oldItems),
    ];

    $normalizedNew = [];
    foreach ($incomingItems as $line) {
        if (!is_array($line)) {
            continue;
        }
        $name = trim((string) ($line['product_name'] ?? ''));
        $qty = round((float) ($line['quantity'] ?? 0), 4);
        $unit = round((float) ($line['unit_price'] ?? 0), 2);
        if ($name === '' || $qty <= 0) {
            continue;
        }
        if ($unit < 0) {
            throw new Exception('Unit price cannot be negative.');
        }
        $lineTotal = round($unit * $qty, 2);
        $normalizedNew[] = [
            'id' => isset($line['id']) ? (int) $line['id'] : 0,
            'product_name' => $name,
            'quantity' => $qty,
            'unit_price' => $unit,
            'line_total' => $lineTotal,
        ];
    }
    if ($normalizedNew === []) {
        throw new Exception('At least one valid line item is required.');
    }

    $oldById = [];
    foreach ($oldItems as $row) {
        $oldById[(int) $row['id']] = $row;
    }

    $keptIds = [];
    foreach ($normalizedNew as $line) {
        if ($line['id'] > 0) {
            $keptIds[$line['id']] = true;
        }
    }

    $db->beginTransaction();
    try {
        foreach ($oldItems as $row) {
            $oid = (int) $row['id'];
            if (isset($keptIds[$oid])) {
                continue;
            }
            restoreSaleLineStock($db, (string) $row['product_name'], (float) $row['quantity']);
            $db->prepare('DELETE FROM order_items WHERE id = ? AND order_id = ?')->execute([$oid, $orderId]);
        }

        $stmtGetProductInfo = $db->prepare('SELECT buying_price FROM products WHERE name = :product_name');
        $stmtUpdateItem = $db->prepare('
            UPDATE order_items SET product_name = :product_name, quantity = :quantity, price = :price, buying_price = :buying_price
            WHERE id = :id AND order_id = :order_id
        ');
        $stmtInsertItem = $db->prepare('
            INSERT INTO order_items (order_id, product_name, quantity, price, buying_price)
            VALUES (:order_id, :product_name, :quantity, :price, :buying_price)
        ');

        foreach ($normalizedNew as $line) {
            $buyingPrice = null;
            if (!isNonInventorySaleLineName($line['product_name'])) {
                $stmtGetProductInfo->execute([':product_name' => $line['product_name']]);
                $pinfo = $stmtGetProductInfo->fetch(PDO::FETCH_ASSOC);
                $buyingPrice = $pinfo ? ($pinfo['buying_price'] ?? null) : null;
            }

            $itemId = $line['id'];
            if ($itemId > 0 && isset($oldById[$itemId])) {
                $old = $oldById[$itemId];
                $oldName = (string) $old['product_name'];
                $oldQty = (float) $old['quantity'];
                $newName = $line['product_name'];
                $newQty = (float) $line['quantity'];

                if ($oldName !== $newName) {
                    restoreSaleLineStock($db, $oldName, $oldQty);
                    deductSaleLineStock($db, $newName, $newQty, $allowNegative);
                } elseif (abs($newQty - $oldQty) > 0.0001) {
                    $delta = $newQty - $oldQty;
                    if ($delta > 0) {
                        deductSaleLineStock($db, $newName, $delta, $allowNegative);
                    } else {
                        restoreSaleLineStock($db, $newName, -$delta);
                    }
                }

                $stmtUpdateItem->execute([
                    ':product_name' => $newName,
                    ':quantity' => $newQty,
                    ':price' => $line['line_total'],
                    ':buying_price' => $buyingPrice,
                    ':id' => $itemId,
                    ':order_id' => $orderId,
                ]);
            } else {
                deductSaleLineStock($db, $line['product_name'], (float) $line['quantity'], $allowNegative);
                $stmtInsertItem->execute([
                    ':order_id' => $orderId,
                    ':product_name' => $line['product_name'],
                    ':quantity' => $line['quantity'],
                    ':price' => $line['line_total'],
                    ':buying_price' => $buyingPrice,
                ]);
            }
        }

        $itemsTotal = 0.0;
        foreach ($normalizedNew as $line) {
            $itemsTotal += $line['line_total'];
        }
        $itemsTotal = round($itemsTotal, 2);
        $gratuity = round((float) ($order['gratuity_amount'] ?? 0), 2);
        $gratuityIncluded = (int) ($order['gratuity_included_in_total'] ?? 1);
        $orderTotal = $itemsTotal;
        if ($gratuityIncluded && $gratuity > 0) {
            $orderTotal = round($itemsTotal + $gratuity, 2);
        }

        $wallet = trim((string) ($payload['wallet_provider'] ?? ''));
        $txnRef = trim((string) ($payload['transaction_ref'] ?? ''));

        try {
            $db->prepare('DELETE FROM mixed_payments WHERE order_id = ?')->execute([$orderId]);
        } catch (PDOException $e) {
            // Table may not exist on older installs
        }
        $db->prepare('DELETE FROM eft_payments WHERE order_id = ?')->execute([$orderId]);

        $cashReceived = 0.0;
        if ($paymentMode === 'cash') {
            $cashReceived = $orderTotal;
        } else {
            $cashReceived = 0.0;
            $stmtEft = $db->prepare('
                INSERT INTO eft_payments (order_id, transaction_ref, wallet_provider, amount, cashier_id, payment_date, terminal_mac, terminal_name)
                VALUES (:order_id, :transaction_ref, :wallet_provider, :amount, :cashier_id, :payment_date, :terminal_mac, :terminal_name)
            ');
            $stmtEft->execute([
                ':order_id' => $orderId,
                ':transaction_ref' => $txnRef,
                ':wallet_provider' => $wallet,
                ':amount' => $orderTotal,
                ':cashier_id' => $editorUsername !== '' ? $editorUsername : (string) ($order['cashier_id'] ?? 'Unknown'),
                ':payment_date' => $createdAtSql,
                ':terminal_mac' => $order['terminal_mac'] ?? null,
                ':terminal_name' => $order['terminal_name'] ?? null,
            ]);
        }

        $db->prepare('
            UPDATE orders SET total = :total, cash_received = :cash_received, created_at = :created_at
            WHERE id = :id
        ')->execute([
            ':total' => $orderTotal,
            ':cash_received' => $cashReceived,
            ':created_at' => $createdAtSql,
            ':id' => $orderId,
        ]);

        $auditAfterItems = [];
        foreach ($normalizedNew as $line) {
            $auditAfterItems[] = [
                'product_name' => $line['product_name'],
                'quantity' => (float) $line['quantity'],
                'line_total' => (float) $line['line_total'],
            ];
        }
        $auditAfter = [
            'created_at' => $createdAtSql,
            'payment_mode' => $paymentMode,
            'total' => $orderTotal,
            'items' => $auditAfterItems,
        ];
        recordReportTransactionEdit(
            $db,
            $orderId,
            $editorUsername,
            (string) ($order['cashier_id'] ?? ''),
            $auditBefore,
            $auditAfter
        );

        $db->commit();

        return [
            'order_id' => $orderId,
            'total' => $orderTotal,
            'payment_mode' => $paymentMode,
            'created_at' => $createdAtSql,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}
