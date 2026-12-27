<?php
/**
 * Build receipt payload for void transaction printing.
 */
require_once __DIR__ . '/receipt_payment_helper.php';

/**
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function buildVoidReceiptData(array $params): array
{
    $items = $params['items'] ?? [];
    $formattedItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $formattedItems[] = [
            'product_name' => $item['product_name'] ?? $item['name'] ?? 'Unknown',
            'quantity' => $item['quantity'] ?? 1,
            'price' => $item['price'] ?? 0,
        ];
    }

    $priceIsLineTotal = empty($params['credit_sale_id']);

    $receipt = [
        'is_void_receipt' => true,
        'void_id' => $params['void_id'] ?? null,
        'order_id' => $params['order_id'] ?? null,
        'credit_sale_id' => $params['credit_sale_id'] ?? null,
        'items' => $formattedItems,
        'total' => floatval($params['total'] ?? 0),
        'payment_method' => $params['payment_method'] ?? 'cash',
        'cash_received' => floatval($params['cash_received'] ?? 0),
        'eft_amount' => isset($params['eft_amount']) ? floatval($params['eft_amount']) : null,
        'cash_back' => floatval($params['cash_back'] ?? $params['cash_back_amount'] ?? 0),
        'cash_back_amount' => floatval($params['cash_back_amount'] ?? $params['cash_back'] ?? 0),
        'transaction_ref' => $params['transaction_ref'] ?? null,
        'wallet_provider' => $params['wallet_provider'] ?? null,
        'cashier_username' => $params['cashier_username'] ?? $params['cashier_id'] ?? 'Unknown',
        'void_source' => $params['void_source'] ?? 'void',
        'creditor_name' => $params['creditor_name'] ?? null,
        'reason' => $params['reason'] ?? null,
        'print_only' => true,
        '_price_is_line_total' => $priceIsLineTotal,
    ];

    return finalizeVoidReceiptData($receipt);
}

/**
 * Align void receipt amounts with the original order when possible.
 *
 * @param array<string, mixed> $receipt
 * @return array<string, mixed>
 */
function finalizeVoidReceiptData(array $receipt, ?PDO $db = null): array
{
    $priceIsLineTotal = !isset($receipt['_price_is_line_total']) || $receipt['_price_is_line_total'] !== false;
    $orderId = isset($receipt['order_id']) ? (int) $receipt['order_id'] : 0;

    if ($db instanceof PDO && $orderId > 0) {
        try {
            $orderStmt = $db->prepare('SELECT total, cash_received FROM orders WHERE id = ? LIMIT 1');
            $orderStmt->execute([$orderId]);
            $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
            if ($order) {
                $receipt['total'] = round(floatval($order['total']), 2);
                if (floatval($order['cash_received']) > 0.001) {
                    $receipt['cash_received'] = round(floatval($order['cash_received']), 2);
                }

                $itemsStmt = $db->prepare(
                    'SELECT product_name, quantity, price FROM order_items WHERE order_id = ? ORDER BY id'
                );
                $itemsStmt->execute([$orderId]);
                $rows = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
                if ($rows) {
                    $formattedItems = [];
                    foreach ($rows as $row) {
                        $formattedItems[] = [
                            'product_name' => $row['product_name'],
                            'quantity' => floatval($row['quantity']),
                            'price' => round(floatval($row['price']), 2),
                        ];
                    }
                    $receipt['items'] = $formattedItems;
                    $priceIsLineTotal = true;
                }

                $eftStmt = $db->prepare('SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?');
                $eftStmt->execute([$orderId]);
                $eftSum = round(floatval($eftStmt->fetchColumn()), 2);
                if ($eftSum > 0.001) {
                    $receipt['eft_amount'] = $eftSum;
                    $eftMeta = $db->prepare(
                        'SELECT transaction_ref, wallet_provider FROM eft_payments WHERE order_id = ? ORDER BY id LIMIT 1'
                    );
                    $eftMeta->execute([$orderId]);
                    $meta = $eftMeta->fetch(PDO::FETCH_ASSOC);
                    if ($meta) {
                        if (empty($receipt['transaction_ref']) && !empty($meta['transaction_ref'])) {
                            $receipt['transaction_ref'] = $meta['transaction_ref'];
                        }
                        if (empty($receipt['wallet_provider']) && !empty($meta['wallet_provider'])) {
                            $receipt['wallet_provider'] = $meta['wallet_provider'];
                        }
                    }
                }

                try {
                    $mixedStmt = $db->prepare(
                        'SELECT cash_amount, eft_amount, eft_transaction_ref, eft_wallet_provider
                         FROM mixed_payments WHERE order_id = ? LIMIT 1'
                    );
                    $mixedStmt->execute([$orderId]);
                    $mixed = $mixedStmt->fetch(PDO::FETCH_ASSOC);
                    if ($mixed) {
                        $receipt['cash_received'] = round(floatval($mixed['cash_amount']), 2);
                        $receipt['eft_amount'] = round(floatval($mixed['eft_amount']), 2);
                        $receipt['payment_method'] = 'mixed';
                        if (empty($receipt['transaction_ref'])) {
                            $receipt['transaction_ref'] = $mixed['eft_transaction_ref'] ?? null;
                        }
                        if (empty($receipt['wallet_provider'])) {
                            $receipt['wallet_provider'] = $mixed['eft_wallet_provider'] ?? null;
                        }
                    }
                } catch (PDOException $e) {
                    // mixed_payments may not exist
                }
            }
        } catch (PDOException $e) {
            // keep payload as passed
        }
    }

    $itemsSubtotal = receipt_void_items_subtotal($receipt['items'] ?? [], $priceIsLineTotal);
    $eftDisplay = receipt_void_display_eft_amount($receipt, $itemsSubtotal);
    if ($eftDisplay !== null) {
        $receipt['eft_amount'] = $eftDisplay;
    }

    unset($receipt['_price_is_line_total']);

    return $receipt;
}
