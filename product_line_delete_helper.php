<?php

require_once __DIR__ . '/business_day_helper.php';
require_once __DIR__ . '/recipe_stock_helper.php';
require_once __DIR__ . '/void_transaction_helper.php';
require_once __DIR__ . '/cashback_accounting_helper.php';
require_once __DIR__ . '/laybye_order_helper.php';

/**
 * Remove one product from sales without deleting the rest of each transaction.
 *
 * Matching line items are deleted and stock is restored. Parent order and credit
 * totals (and their payments) shrink by that line only. A transaction is removed
 * only when this product was its last line.
 *
 * @return array{message: string, lines_removed: int, transactions_updated: int, transactions_removed: int}
 */
function deleteProductLinesFromSales(
    PDO $db,
    string $productName,
    ?string $businessDate = null,
    string $paymentMethod = 'all',
    bool $manageTransaction = true
): array {
    $productName = trim($productName);
    if ($productName === '') {
        throw new Exception('Product name is required.');
    }

    $paymentMethod = strtolower(trim($paymentMethod));
    if (!in_array($paymentMethod, ['all', 'cash', 'eft', 'credit'], true)) {
        throw new Exception('Invalid payment method.');
    }

    $businessDate = $businessDate !== null ? trim($businessDate) : '';
    if ($businessDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) {
        throw new Exception('Invalid date.');
    }

    if ($manageTransaction) {
        $db->beginTransaction();
    }

    try {
        $orderIds = productLineDeleteFindOrderIds($db, $productName, $businessDate, $paymentMethod);
        $saleIds = productLineDeleteFindCreditSaleIds($db, $productName, $businessDate, $paymentMethod);

        $linesRemoved = 0;
        $transactionsUpdated = 0;
        $transactionsRemoved = 0;

        foreach ($orderIds as $orderId) {
            $outcome = productLineDeleteFromOrder($db, $orderId, $productName);
            $linesRemoved += $outcome['lines'];
            if ($outcome['removed_transaction']) {
                $transactionsRemoved++;
            } elseif ($outcome['lines'] > 0) {
                $transactionsUpdated++;
            }
        }

        foreach ($saleIds as $saleId) {
            $outcome = productLineDeleteFromCreditSale($db, $saleId, $productName);
            $linesRemoved += $outcome['lines'];
            if ($outcome['removed_transaction']) {
                $transactionsRemoved++;
            } elseif ($outcome['lines'] > 0) {
                $transactionsUpdated++;
            }
        }

        if ($linesRemoved === 0) {
            throw new Exception('No matching sales of this product were found for the selected date.');
        }

        $message = 'Removed ' . $productName . ' from ' . $transactionsUpdated . ' transaction'
            . ($transactionsUpdated === 1 ? '' : 's') . '. Other items on those transactions were kept.';
        if ($transactionsRemoved > 0) {
            $message .= ' ' . $transactionsRemoved . ' transaction'
                . ($transactionsRemoved === 1 ? '' : 's')
                . ' that only contained this product ' . ($transactionsRemoved === 1 ? 'was' : 'were') . ' deleted.';
        }

        if ($manageTransaction) {
            $db->commit();
        }

        return [
            'message' => $message,
            'lines_removed' => $linesRemoved,
            'transactions_updated' => $transactionsUpdated,
            'transactions_removed' => $transactionsRemoved,
        ];
    } catch (Throwable $e) {
        if ($manageTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        if ($e instanceof Exception) {
            throw $e;
        }
        throw new Exception($e->getMessage(), 0, $e);
    }
}

function productLineDeleteFindOrderIds(PDO $db, string $productName, string $businessDate, string $paymentMethod): array
{
    if ($paymentMethod === 'credit') {
        return [];
    }

    $sql = 'SELECT DISTINCT oi.order_id
            FROM order_items oi
            JOIN orders o ON o.id = oi.order_id
            WHERE oi.product_name = :name';
    $params = [':name' => $productName];

    if ($paymentMethod === 'eft') {
        $sql .= ' AND EXISTS (SELECT 1 FROM eft_payments e WHERE e.order_id = o.id)';
    } elseif ($paymentMethod === 'cash') {
        $sql .= ' AND NOT EXISTS (SELECT 1 FROM eft_payments e WHERE e.order_id = o.id)';
    }

    if ($businessDate !== '') {
        $sql .= ' AND ' . productLineDeleteBusinessDaySql('o.created_at');
        $params[':selectedDate'] = $businessDate;
        $params[':nextDay'] = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    return $ids;
}

function productLineDeleteFindCreditSaleIds(PDO $db, string $productName, string $businessDate, string $paymentMethod): array
{
    $sql = 'SELECT DISTINCT csi.sale_id
            FROM credit_sale_items csi
            JOIN credit_sales cs ON cs.id = csi.sale_id
            WHERE csi.product_name = :name';
    $params = [':name' => $productName];

    if ($paymentMethod === 'eft') {
        $sql .= " AND cs.payment_status = 'eft'";
    } elseif ($paymentMethod === 'cash') {
        $sql .= " AND cs.payment_status = 'paid'";
    } elseif ($paymentMethod === 'credit') {
        $sql .= " AND (cs.payment_status IS NULL OR cs.payment_status NOT IN ('eft', 'paid'))";
    }

    if ($businessDate !== '') {
        $sql .= ' AND ' . productLineDeleteBusinessDaySql('cs.created_at');
        $params[':selectedDate'] = $businessDate;
        $params[':nextDay'] = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $ids = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    return $ids;
}

function productLineDeleteBusinessDaySql(string $dateField): string
{
    static $ctx = null;
    if ($ctx === null) {
        $ctx = bdLoadClosingContext(__DIR__ . '/info.db');
    }

    return bdSingleDayWhereSql(
        $dateField,
        ':selectedDate',
        ':nextDay',
        (string) $ctx['closing_time'],
        (bool) $ctx['is_after_midnight'],
        (string) ($ctx['opening_time'] ?? null)
    );
}

/**
 * @return array{lines: int, removed_transaction: bool}
 */
function productLineDeleteFromOrder(PDO $db, int $orderId, string $productName): array
{
    $orderStmt = $db->prepare('SELECT * FROM orders WHERE id = ?');
    $orderStmt->execute([$orderId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        return ['lines' => 0, 'removed_transaction' => false];
    }

    $itemsStmt = $db->prepare('SELECT id, product_name, quantity, price FROM order_items WHERE order_id = ? ORDER BY id');
    $itemsStmt->execute([$orderId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $remove = [];
    $keep = [];
    foreach ($items as $item) {
        if ((string) $item['product_name'] === $productName) {
            $remove[] = $item;
        } else {
            $keep[] = $item;
        }
    }
    if ($remove === []) {
        return ['lines' => 0, 'removed_transaction' => false];
    }

    if ($keep === []) {
        productLineDeleteEntireOrder($db, $orderId, $items);
        return ['lines' => count($remove), 'removed_transaction' => true];
    }

    $gratuity = round((float) ($order['gratuity_amount'] ?? 0), 2);
    $gratuityIncluded = (int) ($order['gratuity_included_in_total'] ?? 1) === 1;
    $oldTotal = round((float) ($order['total'] ?? 0), 2);
    $expectedItems = $oldTotal;
    if ($gratuityIncluded && $gratuity > 0) {
        $expectedItems = round($oldTotal - $gratuity, 2);
    }
    $priceIsLineTotal = productLinePriceIsLineTotal($items, $expectedItems);

    $removedValue = 0.0;
    foreach ($remove as $item) {
        $removedValue += productLineValue($item, $priceIsLineTotal);
        if (!laybyeIsSyntheticOrderItemName((string) $item['product_name'])) {
            restoreSaleLineStock($db, (string) $item['product_name'], (float) $item['quantity']);
        }
        $db->prepare('DELETE FROM order_items WHERE id = ? AND order_id = ?')->execute([(int) $item['id'], $orderId]);
    }
    $removedValue = round($removedValue, 2);

    $minTotal = ($gratuityIncluded && $gratuity > 0) ? $gratuity : 0.0;
    $newTotal = round($oldTotal - $removedValue, 2);
    if ($newTotal < $minTotal) {
        $newTotal = round($minTotal, 2);
    }
    if ($newTotal < 0) {
        $newTotal = 0.0;
    }

    $eftStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?');
    $eftStmt->execute([$orderId]);
    $eftSum = round((float) $eftStmt->fetchColumn(), 2);
    $oldCashPortion = round(max(0, $oldTotal - $eftSum), 2);

    $eftReduction = 0.0;
    if ($oldTotal > 0.009 && $eftSum > 0.009) {
        if ($oldCashPortion <= 0.009) {
            $eftReduction = $removedValue;
        } else {
            $eftReduction = round($removedValue * ($eftSum / $oldTotal), 2);
        }
    }
    $newEft = round($eftSum - $eftReduction, 2);
    if ($newEft < 0) {
        $newEft = 0.0;
    }
    if ($newEft > $newTotal) {
        $newEft = $newTotal;
    }
    $appliedEftReduction = round($eftSum - $newEft, 2);
    productLineAdjustAmountRows($db, 'eft_payments', 'order_id', $orderId, $appliedEftReduction);

    $newCashPortion = round(max(0, $newTotal - $newEft), 2);
    $cashReceived = round((float) ($order['cash_received'] ?? 0), 2);
    $newCashReceived = 0.0;
    if ($cashReceived > 0.009) {
        if ($oldCashPortion <= 0.009) {
            $ratio = $oldTotal > 0.009 ? ($newTotal / $oldTotal) : 0.0;
            $newCashReceived = round($cashReceived * $ratio, 2);
        } else {
            $overTender = max(0, round($cashReceived - $oldCashPortion, 2));
            $newCashReceived = round($newCashPortion + $overTender, 2);
        }
    }

    $db->prepare('UPDATE orders SET total = ?, cash_received = ? WHERE id = ?')
        ->execute([$newTotal, $newCashReceived, $orderId]);

    productLineScaleMixedPayments($db, $orderId, $oldCashPortion, $newCashPortion, $eftSum, $newEft);

    return ['lines' => count($remove), 'removed_transaction' => false];
}

/**
 * @param list<array<string, mixed>> $items
 */
function productLineDeleteEntireOrder(PDO $db, int $orderId, array $items): void
{
    laybyeRevertPaymentOrder($db, $orderId);

    foreach ($items as $item) {
        if (!laybyeIsSyntheticOrderItemName((string) ($item['product_name'] ?? ''))) {
            restoreSaleLineStock($db, (string) $item['product_name'], (float) $item['quantity']);
        }
    }

    recordVoidForDeletedOrder($db, $orderId);

    try {
        $db->prepare('DELETE FROM mixed_payments WHERE order_id = ?')->execute([$orderId]);
    } catch (PDOException $e) {
    }

    $db->prepare('DELETE FROM eft_payments WHERE order_id = ?')->execute([$orderId]);
    deleteCashBackAccountingForOrder($db, $orderId);
    $db->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$orderId]);
    $db->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
}

/**
 * @return array{lines: int, removed_transaction: bool}
 */
function productLineDeleteFromCreditSale(PDO $db, int $saleId, string $productName): array
{
    $saleStmt = $db->prepare('SELECT * FROM credit_sales WHERE id = ?');
    $saleStmt->execute([$saleId]);
    $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);
    if (!$sale) {
        return ['lines' => 0, 'removed_transaction' => false];
    }

    $itemsStmt = $db->prepare('SELECT id, product_name, quantity, price FROM credit_sale_items WHERE sale_id = ? ORDER BY id');
    $itemsStmt->execute([$saleId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $remove = [];
    $keep = [];
    foreach ($items as $item) {
        if ((string) $item['product_name'] === $productName) {
            $remove[] = $item;
        } else {
            $keep[] = $item;
        }
    }
    if ($remove === []) {
        return ['lines' => 0, 'removed_transaction' => false];
    }

    if ($keep === []) {
        productLineDeleteEntireCreditSale($db, $saleId, $items);
        return ['lines' => count($remove), 'removed_transaction' => true];
    }

    $oldTotal = round((float) ($sale['total_amount'] ?? 0), 2);
    $priceIsLineTotal = productLinePriceIsLineTotal($items, $oldTotal);
    $removedValue = 0.0;
    foreach ($remove as $item) {
        $removedValue += productLineValue($item, $priceIsLineTotal);
        restoreSaleLineStock($db, (string) $item['product_name'], (float) $item['quantity']);
        $db->prepare('DELETE FROM credit_sale_items WHERE id = ? AND sale_id = ?')->execute([(int) $item['id'], $saleId]);
    }
    $removedValue = round($removedValue, 2);

    $newTotal = round(max(0, $oldTotal - $removedValue), 2);
    $oldPaid = round((float) ($sale['paid_amount'] ?? 0), 2);
    $newPaid = round(min($oldPaid, $newTotal), 2);
    $paymentReduction = round($oldPaid - $newPaid, 2);

    if ($paymentReduction > 0.009) {
        $cashPaid = productLineSumAmount($db, 'payments', 'sale_id', $saleId);
        $canTouchEft = productLineEftBelongsToCreditSale($db, $saleId);
        $eftPaid = $canTouchEft ? productLineSumAmount($db, 'eft_payments', 'order_id', $saleId) : 0.0;
        $recorded = round($cashPaid + $eftPaid, 2);
        if ($recorded > 0.009) {
            $cashCut = round($paymentReduction * ($cashPaid / $recorded), 2);
            $eftCut = round($paymentReduction - $cashCut, 2);
            productLineAdjustAmountRows($db, 'payments', 'sale_id', $saleId, $cashCut);
            if ($canTouchEft) {
                productLineAdjustAmountRows($db, 'eft_payments', 'order_id', $saleId, $eftCut);
            }
        }
    }

    $status = (string) ($sale['payment_status'] ?? 'unpaid');
    if ($newPaid <= 0.009) {
        $status = 'unpaid';
    } elseif ($newPaid + 0.009 >= $newTotal) {
        if (!in_array($status, ['eft', 'paid', 'paid_mixed'], true)) {
            $status = 'paid';
        }
    } else {
        $status = 'partial';
    }

    $db->prepare('UPDATE credit_sales SET total_amount = ?, paid_amount = ?, payment_status = ? WHERE id = ?')
        ->execute([$newTotal, $newPaid, $status, $saleId]);

    return ['lines' => count($remove), 'removed_transaction' => false];
}

/**
 * @param list<array<string, mixed>> $items
 */
function productLineDeleteEntireCreditSale(PDO $db, int $saleId, array $items): void
{
    foreach ($items as $item) {
        restoreSaleLineStock($db, (string) ($item['product_name'] ?? ''), (float) ($item['quantity'] ?? 0));
    }

    recordVoidForDeletedCreditSale($db, $saleId);

    $db->prepare('DELETE FROM payment_logs WHERE sale_id = ?')->execute([$saleId]);
    $db->prepare('DELETE FROM payments WHERE sale_id = ?')->execute([$saleId]);
    if (productLineEftBelongsToCreditSale($db, $saleId)) {
        $db->prepare('DELETE FROM eft_payments WHERE order_id = ?')->execute([$saleId]);
    }
    $db->prepare('DELETE FROM credit_sale_items WHERE sale_id = ?')->execute([$saleId]);
    $db->prepare('DELETE FROM credit_sales WHERE id = ?')->execute([$saleId]);
}

/**
 * EFT rows are keyed by order id. Skip them for a credit sale when a POS order uses the same id.
 */
function productLineEftBelongsToCreditSale(PDO $db, int $saleId): bool
{
    $stmt = $db->prepare('SELECT 1 FROM orders WHERE id = ?');
    $stmt->execute([$saleId]);
    return $stmt->fetchColumn() === false;
}

function productLineSumAmount(PDO $db, string $table, string $ownerColumn, int $ownerId): float
{
    $stmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM {$table} WHERE {$ownerColumn} = ?");
    $stmt->execute([$ownerId]);
    return round((float) $stmt->fetchColumn(), 2);
}

/**
 * Positive $reduceBy shrinks recorded payments. Negative grows the latest row.
 */
function productLineAdjustAmountRows(PDO $db, string $table, string $ownerColumn, int $ownerId, float $reduceBy): void
{
    if (abs($reduceBy) < 0.005) {
        return;
    }

    $stmt = $db->prepare("SELECT id, amount FROM {$table} WHERE {$ownerColumn} = ? ORDER BY id DESC");
    $stmt->execute([$ownerId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        return;
    }

    if ($reduceBy < 0) {
        $id = (int) $rows[0]['id'];
        $amount = round((float) $rows[0]['amount'] + (-$reduceBy), 2);
        $db->prepare("UPDATE {$table} SET amount = ? WHERE id = ?")->execute([$amount, $id]);
        return;
    }

    $left = round($reduceBy, 2);
    $update = $db->prepare("UPDATE {$table} SET amount = ? WHERE id = ?");
    $delete = $db->prepare("DELETE FROM {$table} WHERE id = ?");
    foreach ($rows as $row) {
        if ($left <= 0.005) {
            break;
        }
        $amount = round((float) $row['amount'], 2);
        $id = (int) $row['id'];
        if ($amount <= $left + 0.005) {
            $delete->execute([$id]);
            $left = round($left - $amount, 2);
        } else {
            $update->execute([round($amount - $left, 2), $id]);
            $left = 0.0;
        }
    }
}

function productLineScaleMixedPayments(
    PDO $db,
    int $orderId,
    float $oldCash,
    float $newCash,
    float $oldEft,
    float $newEft
): void {
    try {
        $stmt = $db->prepare('SELECT id, cash_amount, eft_amount FROM mixed_payments WHERE order_id = ? ORDER BY id');
        $stmt->execute([$orderId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return;
    }
    if ($rows === []) {
        return;
    }

    $cashRatio = $oldCash > 0.009 ? ($newCash / $oldCash) : 0.0;
    $eftRatio = $oldEft > 0.009 ? ($newEft / $oldEft) : 0.0;
    $update = $db->prepare('UPDATE mixed_payments SET cash_amount = ?, eft_amount = ? WHERE id = ?');
    foreach ($rows as $row) {
        $update->execute([
            round((float) $row['cash_amount'] * $cashRatio, 2),
            round((float) $row['eft_amount'] * $eftRatio, 2),
            (int) $row['id'],
        ]);
    }
}

/**
 * @param list<array<string, mixed>> $items
 */
function productLinePriceIsLineTotal(array $items, float $expectedItemsTotal): bool
{
    $sumPrice = 0.0;
    $sumExtended = 0.0;
    foreach ($items as $item) {
        $price = (float) ($item['price'] ?? 0);
        $qty = (float) ($item['quantity'] ?? 0);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $sumPrice += $price;
        $sumExtended += $price * $qty;
    }

    return abs(round($sumPrice, 2) - round($expectedItemsTotal, 2))
        <= abs(round($sumExtended, 2) - round($expectedItemsTotal, 2));
}

/**
 * @param array<string, mixed> $item
 */
function productLineValue(array $item, bool $priceIsLineTotal): float
{
    $price = (float) ($item['price'] ?? 0);
    $qty = (float) ($item['quantity'] ?? 0);
    if ($priceIsLineTotal || $qty <= 0) {
        return round($price, 2);
    }

    return round($price * $qty, 2);
}
