<?php

/**
 * order_items.price stores the line total (unit × qty), not unit price.
 */

function orderLineUnitPrice(float $quantity, float $linePrice): float
{
    if ($quantity <= 0) {
        return round($linePrice, 2);
    }

    return round($linePrice / $quantity, 4);
}

function orderLineReturnValue(float $quantity, float $linePrice, int $returnQty): float
{
    if ($returnQty <= 0) {
        return 0.0;
    }

    return round(orderLineUnitPrice($quantity, $linePrice) * $returnQty, 2);
}

/** SQL expression: sum of line totals for an order. */
function sqlOrderItemsLineTotalSum(string $orderIdColumn = 'order_id'): string
{
    return "COALESCE((SELECT SUM(oi.price) FROM order_items oi WHERE oi.order_id = {$orderIdColumn} AND oi.quantity > 0), 0)";
}

/**
 * Reduce an order line after a return/exchange; scales stored line total with remaining qty.
 *
 * @return array{ok: bool, unit_price: float, return_value: float, product_name: string}
 */
function reduceOrderItemQuantity(PDO $db, int $orderItemId, int $returnQty): array
{
    $fail = static fn(): array => ['ok' => false, 'unit_price' => 0.0, 'return_value' => 0.0, 'product_name' => ''];

    if ($returnQty <= 0) {
        return $fail();
    }

    $stmt = $db->prepare('SELECT id, order_id, product_name, quantity, price FROM order_items WHERE id = ? LIMIT 1');
    $stmt->execute([$orderItemId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return $fail();
    }

    $currentQty = (int) ($row['quantity'] ?? 0);
    if ($returnQty > $currentQty) {
        return $fail();
    }

    $linePrice = (float) ($row['price'] ?? 0);
    $unitPrice = orderLineUnitPrice($currentQty, $linePrice);
    $returnValue = round($unitPrice * $returnQty, 2);
    $newQty = $currentQty - $returnQty;
    $newLinePrice = $newQty > 0 ? round($unitPrice * $newQty, 2) : 0.0;

    $upd = $db->prepare('UPDATE order_items SET quantity = :qty, price = :price WHERE id = :id');
    $upd->execute([
        ':qty' => $newQty,
        ':price' => $newLinePrice,
        ':id' => $orderItemId,
    ]);

    if ($upd->rowCount() === 0) {
        return $fail();
    }

    return [
        'ok' => true,
        'unit_price' => $unitPrice,
        'return_value' => $returnValue,
        'product_name' => (string) ($row['product_name'] ?? ''),
        'order_id' => (int) ($row['order_id'] ?? 0),
    ];
}

function recalcOrderTotalFromItems(PDO $db, int $orderId): float
{
    $sumStmt = $db->prepare('SELECT COALESCE(SUM(price), 0) FROM order_items WHERE order_id = ? AND quantity > 0');
    $sumStmt->execute([$orderId]);
    $total = round((float) $sumStmt->fetchColumn(), 2);

    $upd = $db->prepare('UPDATE orders SET total = ? WHERE id = ?');
    $upd->execute([$total, $orderId]);

    return $total;
}

function orderHasNonCashTender(PDO $db, int $orderId): bool
{
    $eft = 0.0;
    try {
        $stmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?');
        $stmt->execute([$orderId]);
        $eft = (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        $eft = 0.0;
    }

    if ($eft > 0.005) {
        return true;
    }

    try {
        $stmt = $db->prepare('SELECT COUNT(*) FROM tab_payments WHERE order_id = ?');
        $stmt->execute([$orderId]);
        if ((int) $stmt->fetchColumn() > 0) {
            return true;
        }
    } catch (Throwable $e) {
    }

    try {
        $stmt = $db->prepare('SELECT COALESCE(eft_amount, 0) FROM mixed_payments WHERE order_id = ? LIMIT 1');
        $stmt->execute([$orderId]);
        if ((float) $stmt->fetchColumn() > 0.005) {
            return true;
        }
    } catch (Throwable $e) {
    }

    return false;
}

/**
 * Align EFT/tab/mixed rows when an order total changes (e.g. exchange).
 */
function syncOrderTenderAfterTotalChange(PDO $db, int $orderId, float $oldTotal, float $newTotal): void
{
    $oldTotal = round($oldTotal, 2);
    $newTotal = round($newTotal, 2);
    $delta = round($newTotal - $oldTotal, 2);
    if (abs($delta) < 0.005) {
        return;
    }

    try {
        $stmt = $db->prepare('UPDATE tab_payments SET amount = ? WHERE order_id = ?');
        $stmt->execute([$newTotal, $orderId]);
    } catch (Throwable $e) {
    }

    try {
        $mixedStmt = $db->prepare('SELECT id, cash_amount, eft_amount FROM mixed_payments WHERE order_id = ? LIMIT 1');
        $mixedStmt->execute([$orderId]);
        $mixed = $mixedStmt->fetch(PDO::FETCH_ASSOC);
        if ($mixed) {
            $cash = (float) ($mixed['cash_amount'] ?? 0);
            $eft = (float) ($mixed['eft_amount'] ?? 0);
            $paid = round($cash + $eft, 2);
            if ($paid > 0.005) {
                $eftShare = $eft / $paid;
                $newEft = round($eft + $delta * $eftShare, 2);
                $newCash = round($newTotal - $newEft, 2);
                if ($newCash < 0) {
                    $newCash = 0.0;
                    $newEft = $newTotal;
                }
                $db->prepare('UPDATE mixed_payments SET cash_amount = ?, eft_amount = ? WHERE id = ?')
                    ->execute([$newCash, $newEft, (int) $mixed['id']]);
            }
        }
    } catch (Throwable $e) {
    }

    try {
        $eftStmt = $db->prepare('SELECT id, amount FROM eft_payments WHERE order_id = ? ORDER BY id');
        $eftStmt->execute([$orderId]);
        $eftRows = $eftStmt->fetchAll(PDO::FETCH_ASSOC);
        if ($eftRows === []) {
            return;
        }

        if (count($eftRows) === 1) {
            $newAmount = round((float) $eftRows[0]['amount'] + $delta, 2);
            $db->prepare('UPDATE eft_payments SET amount = ? WHERE id = ?')
                ->execute([$newAmount, (int) $eftRows[0]['id']]);

            return;
        }

        $sum = 0.0;
        foreach ($eftRows as $row) {
            $sum += (float) ($row['amount'] ?? 0);
        }
        $count = count($eftRows);
        foreach ($eftRows as $row) {
            $amt = (float) ($row['amount'] ?? 0);
            $share = $sum > 0.005 ? ($amt / $sum) : (1 / $count);
            $newAmount = round($amt + $delta * $share, 2);
            $db->prepare('UPDATE eft_payments SET amount = ? WHERE id = ?')
                ->execute([$newAmount, (int) $row['id']]);
        }
    } catch (Throwable $e) {
    }
}

/** Current sell unit price from products (incl. active deal). */
function resolveProductUnitSellPrice(PDO $db, string $productName): ?float
{
    require_once __DIR__ . '/ensure_product_discount_schema.php';
    ensureProductDiscountSchema($db);

    $stmt = $db->prepare(
        'SELECT price, discount, discount_type, discount_bundle_qty, discount_bundle_price, discount_fixed_amount,
                discount_start, discount_end, discount_qty_limit, discount_qty_sold
         FROM products WHERE name = ? LIMIT 1'
    );
    $stmt->execute([$productName]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    $price = (float) ($row['price'] ?? 0);
    if (productIsActiveDeal($row)) {
        $preview = productDiscountPricingPreview($row, $price, 1);

        return round((float) $preview['unit_equiv'], 2);
    }

    return round($price, 2);
}
