<?php

/**
 * Load exchange receipt payload from pos.db for reprints and reports.
 */
function exchangesTableExists(PDO $db): bool
{
    try {
        $row = $db->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'exchanges' LIMIT 1")->fetchColumn();

        return (bool) $row;
    } catch (Throwable $e) {
        return false;
    }
}

function buildExchangeReceiptDataFromDb(PDO $db, int $exchangeId): array
{
    if (!exchangesTableExists($db)) {
        throw new RuntimeException('Exchange transaction not found');
    }

    $stmt = $db->prepare('
        SELECT id, order_id, new_order_id, return_total, exchange_total, difference, reason, cashier_id, created_at
        FROM exchanges
        WHERE id = ?
        LIMIT 1
    ');
    $stmt->execute([$exchangeId]);
    $exchange = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$exchange) {
        throw new RuntimeException('Exchange transaction not found');
    }

    $returnStmt = $db->prepare('
        SELECT product_name, quantity, price
        FROM exchange_return_items
        WHERE exchange_id = ?
        ORDER BY id
    ');
    $returnStmt->execute([$exchangeId]);
    $returnItems = [];
    foreach ($returnStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $returnItems[] = [
            'product_name' => (string) ($item['product_name'] ?? ''),
            'quantity' => (int) ($item['quantity'] ?? 0),
            'price' => (float) ($item['price'] ?? 0),
        ];
    }

    $newStmt = $db->prepare('
        SELECT product_name, quantity, price
        FROM exchange_new_items
        WHERE exchange_id = ?
        ORDER BY id
    ');
    $newStmt->execute([$exchangeId]);
    $exchangeItems = [];
    foreach ($newStmt->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $exchangeItems[] = [
            'product_name' => (string) ($item['product_name'] ?? ''),
            'quantity' => (int) ($item['quantity'] ?? 0),
            'price' => (float) ($item['price'] ?? 0),
        ];
    }

    return [
        'is_exchange_receipt' => true,
        'exchange_id' => (int) ($exchange['id'] ?? $exchangeId),
        'order_id' => (int) ($exchange['order_id'] ?? 0),
        'new_order_id' => isset($exchange['new_order_id']) ? (int) $exchange['new_order_id'] : null,
        'return_items' => $returnItems,
        'exchange_items' => $exchangeItems,
        'return_total' => round((float) ($exchange['return_total'] ?? 0), 2),
        'exchange_total' => round((float) ($exchange['exchange_total'] ?? 0), 2),
        'difference' => round((float) ($exchange['difference'] ?? 0), 2),
        'reason' => (string) ($exchange['reason'] ?? ''),
        'cashier_username' => trim((string) ($exchange['cashier_id'] ?? '')) !== ''
            ? trim((string) $exchange['cashier_id'])
            : 'Unknown',
        'created_at' => (string) ($exchange['created_at'] ?? ''),
    ];
}
