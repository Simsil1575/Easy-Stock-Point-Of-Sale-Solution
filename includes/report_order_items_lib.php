<?php
declare(strict_types=1);

require_once __DIR__ . '/../void_transaction_items_payload.php';
require_once __DIR__ . '/../void_transaction_helper.php';
require_once __DIR__ . '/../tab_restore_helper.php';

/**
 * True when order_items are only a tab-history placeholder (no product breakdown).
 */
function report_order_items_are_tab_placeholder(array $rows): bool
{
    if ($rows === []) {
        return false;
    }
    foreach ($rows as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        if (preg_match('/^Tab:/i', $name) === 1) {
            continue;
        }
        if (strcasecmp($name, 'Tab sale (restored from history)') === 0) {
            continue;
        }

        return false;
    }

    return true;
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_order_item_name_is_tab_placeholder(string $name): bool
{
    $name = trim($name);
    if ($name === '') {
        return false;
    }
    if (preg_match('/^Tab:/i', $name) === 1) {
        return true;
    }

    return strcasecmp($name, 'Tab sale (restored from history)') === 0;
}

function report_transaction_ref_is_tab_hist(?string $transactionRef): bool
{
    $ref = trim((string) $transactionRef);

    return $ref !== '' && preg_match('/^TAB-HIST-\d+$/i', $ref) === 1;
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_order_item_rows_from_order_id(PDO $db, int $orderId, bool $realProductsOnly = false): array
{
    if ($orderId <= 0) {
        return [];
    }
    $stmt = $db->prepare('SELECT product_name, quantity, price FROM order_items WHERE order_id = ? ORDER BY id');
    $stmt->execute([$orderId]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        if ($realProductsOnly && report_order_item_name_is_tab_placeholder($name)) {
            continue;
        }
        $out[] = [
            'product_name' => $name,
            'quantity' => (float) ($row['quantity'] ?? 1),
            'price' => (float) ($row['price'] ?? 0),
        ];
    }

    return $out;
}

/**
 * @param list<int> $orderIds
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_order_item_rows_from_order_ids(PDO $db, array $orderIds): array
{
    $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static function ($id) {
        return $id > 0;
    })));
    if ($orderIds === []) {
        return [];
    }

    $out = [];
    foreach ($orderIds as $oid) {
        foreach (report_order_item_rows_from_order_id($db, $oid, true) as $row) {
            $out[] = $row;
        }
    }

    return $out;
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_order_items_from_void_items_field(?string $itemsField): array
{
    if ($itemsField === null || trim($itemsField) === '') {
        return [];
    }
    $void = ['items' => $itemsField, 'void_source' => 'voided_tab'];
    $lines = tab_restore_parse_void_items($void);
    $out = [];
    foreach ($lines as $line) {
        $name = trim((string) ($line['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = (float) ($line['quantity'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $unit = (float) ($line['unit_price'] ?? 0);
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'price' => round($qty * $unit, 2),
        ];
    }

    return $out;
}

/**
 * Find the original tab payment order (real order_items) for a tab-history synthetic order.
 *
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_find_tab_payment_order_items(
    PDO $db,
    int $excludeOrderId,
    string $tabName,
    float $orderTotal,
    ?string $createdAt
): array {
    $sourceId = tab_restore_find_sibling_source_order_id($db, $excludeOrderId, $tabName, $orderTotal, $createdAt);
    if ($sourceId <= 0) {
        return [];
    }

    return report_order_item_rows_from_order_id($db, $sourceId, true);
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_order_items_from_tab_payment_orders(PDO $db, string $tabName, int $excludeOrderId): array
{
    $tabName = trim($tabName);
    if ($tabName === '') {
        return [];
    }

    try {
        $stmt = $db->prepare("
            SELECT DISTINCT CAST(tp.order_id AS INTEGER) AS order_id
            FROM tab_payments tp
            INNER JOIN tabs t ON t.id = tp.tab_id
            WHERE TRIM(COALESCE(t.tab_name, '')) = ?
              AND tp.order_id IS NOT NULL
              AND CAST(tp.order_id AS INTEGER) > 0
              AND CAST(tp.order_id AS INTEGER) != ?
        ");
        $stmt->execute([$tabName, $excludeOrderId]);
        $orderIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) {
        return [];
    }

    return report_order_item_rows_from_order_ids($db, $orderIds);
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_order_items_from_guessed_tab_orders(
    PDO $db,
    int $excludeOrderId,
    float $orderTotal,
    ?string $createdAt,
    ?string $cashierId,
    float $eftAmount = 0.0
): array {
    $target = $orderTotal > 0.009 ? round($orderTotal, 2) : round($eftAmount, 2);
    if ($target <= 0.009) {
        return [];
    }

    $guessVoid = [
        'total' => $target,
        'cash_received' => 0.0,
        'eft_amount' => $target,
        'voided_at' => trim((string) $createdAt),
        'cashier_id' => trim((string) $cashierId),
    ];
    $guessIds = tab_restore_guess_order_ids_for_void($db, $guessVoid);
    $guessIds = array_values(array_filter($guessIds, static function ($id) use ($excludeOrderId) {
        return (int) $id !== $excludeOrderId;
    }));

    return report_order_item_rows_from_order_ids($db, $guessIds);
}

/**
 * @param list<array{product_name: string, quantity: float, price: float}> $items
 */
function report_persist_tab_hist_line_items(PDO $db, int $orderId, array $items): void
{
    if ($orderId <= 0 || $items === []) {
        return;
    }
    foreach ($items as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '' || report_order_item_name_is_tab_placeholder($name)) {
            return;
        }
    }

    $existing = report_order_item_rows_from_order_id($db, $orderId, true);
    if ($existing !== []) {
        return;
    }

    $db->prepare("
        DELETE FROM order_items
        WHERE order_id = ?
          AND (
              TRIM(COALESCE(product_name, '')) LIKE 'Tab:%'
              OR TRIM(COALESCE(product_name, '')) LIKE 'Tab sale%'
          )
    ")->execute([$orderId]);

    $buyStmt = $db->prepare('SELECT buying_price FROM products WHERE name = ? LIMIT 1');
    $itemIns = $db->prepare('INSERT INTO order_items (order_id, product_name, quantity, price, buying_price) VALUES (?, ?, ?, ?, ?)');
    foreach ($items as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $qty = (float) ($row['quantity'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $lineTotal = round((float) ($row['price'] ?? 0), 2);
        $buyingPrice = null;
        $buyStmt->execute([$name]);
        $bp = $buyStmt->fetchColumn();
        if ($bp !== false) {
            $buyingPrice = $bp;
        }
        $itemIns->execute([$orderId, $name, $qty, $lineTotal, $buyingPrice]);
    }
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_resolve_tab_placeholder_items(
    PDO $db,
    int $orderId,
    ?string $tabName,
    ?string $transactionRef,
    float $orderTotal,
    ?string $createdAt,
    ?string $cashierId,
    float $eftAmount = 0.0
): array {
    $tabName = trim((string) $tabName);

    $try = static function (array $items): array {
        $out = [];
        foreach ($items as $row) {
            $name = trim((string) ($row['product_name'] ?? ''));
            if ($name === '' || report_order_item_name_is_tab_placeholder($name)) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    };

    if ($tabName !== '') {
        $resolved = $try(report_find_tab_payment_order_items($db, $orderId, $tabName, $orderTotal, $createdAt));
        if ($resolved !== []) {
            return $resolved;
        }

        $resolved = $try(report_order_items_from_tab_payment_orders($db, $tabName, $orderId));
        if ($resolved !== []) {
            return $resolved;
        }

        $resolved = $try(report_find_void_history_items_for_tab($db, $tabName, $orderTotal, $createdAt));
        if ($resolved !== []) {
            return $resolved;
        }
    }

    $resolved = $try(report_order_items_from_guessed_tab_orders(
        $db,
        $orderId,
        $orderTotal,
        $createdAt,
        $cashierId,
        $eftAmount
    ));
    if ($resolved !== []) {
        return $resolved;
    }

    if (report_transaction_ref_is_tab_hist($transactionRef) && $tabName !== '') {
        try {
            $stmt = $db->prepare("
                SELECT items
                FROM void_transactions
                WHERE TRIM(COALESCE(tab_name, '')) = ?
                ORDER BY voided_at DESC
                LIMIT 5
            ");
            $stmt->execute([$tabName]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $resolved = $try(report_order_items_from_void_items_field((string) ($row['items'] ?? '')));
                if ($resolved !== []) {
                    return $resolved;
                }
            }
        } catch (Throwable $e) {
            // void_transactions may be unavailable
        }
    }

    if (function_exists('tab_order_items_recovery_fallback')) {
        return tab_order_items_recovery_fallback(
            $db,
            $orderId,
            $tabName !== '' ? $tabName : null,
            $orderTotal,
            $createdAt,
            $cashierId,
            $eftAmount
        );
    }

    return [];
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function report_find_void_history_items_for_tab(
    PDO $db,
    string $tabName,
    float $orderTotal,
    ?string $createdAt
): array {
    $tabName = trim($tabName);
    if ($tabName === '') {
        return [];
    }

    try {
        $stmt = $db->prepare("
            SELECT items, voided_at, total
            FROM void_transactions
            WHERE TRIM(COALESCE(tab_name, '')) = ?
            ORDER BY voided_at DESC
            LIMIT 15
        ");
        $stmt->execute([$tabName]);
    } catch (Throwable $e) {
        return [];
    }

    $createdTs = trim((string) $createdAt) !== '' ? strtotime((string) $createdAt) : false;
    $best = [];
    $bestScore = PHP_INT_MAX;

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $lines = report_order_items_from_void_items_field((string) ($row['items'] ?? ''));
        if ($lines === []) {
            continue;
        }
        $score = 0;
        $histTotal = (float) ($row['total'] ?? 0);
        if ($orderTotal > 0.009 && $histTotal > 0.009) {
            $score += (int) round(abs($histTotal - $orderTotal) * 100);
        }
        if ($createdTs !== false) {
            $voidTs = strtotime((string) ($row['voided_at'] ?? ''));
            if ($voidTs !== false) {
                $score += abs($createdTs - $voidTs);
            }
        }
        if ($score < $bestScore) {
            $bestScore = $score;
            $best = $lines;
        }
    }

    return $best;
}

/**
 * Replace tab-history placeholder order_items with real products when possible.
 *
 * @param list<array<string, mixed>> $itemRows rows from order_items (+ optional category)
 * @return list<array{product_name: string, quantity: float|int, price: float}>
 */
function report_enrich_order_item_rows(
    PDO $db,
    int $orderId,
    array $itemRows,
    ?string $tabName,
    ?string $transactionRef,
    float $orderTotal,
    ?string $createdAt,
    ?string $cashierId = null,
    float $eftAmount = 0.0
): array {
    $mapRows = static function (array $rows, bool $stripTabLabels = false): array {
        $out = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['product_name'] ?? ''));
            if ($name === '') {
                continue;
            }
            if ($stripTabLabels && report_order_item_name_is_tab_placeholder($name)) {
                continue;
            }
            $out[] = [
                'product_name' => $name,
                'quantity' => $row['quantity'] ?? 1,
                'price' => (float) ($row['price'] ?? 0),
            ];
        }

        return $out;
    };

    $isPlaceholder = report_order_items_are_tab_placeholder($itemRows)
        || report_transaction_ref_is_tab_hist($transactionRef);

    if (!$isPlaceholder) {
        return $mapRows($itemRows);
    }

    $tabName = trim((string) $tabName);
    if ($tabName === '') {
        foreach ($itemRows as $row) {
            $name = trim((string) ($row['product_name'] ?? ''));
            if (preg_match('/^Tab:\s*(.+)$/i', $name, $m) === 1) {
                $tabName = trim($m[1]);
                break;
            }
        }
    }

    $resolved = report_resolve_tab_placeholder_items(
        $db,
        $orderId,
        $tabName !== '' ? $tabName : null,
        $transactionRef,
        $orderTotal,
        $createdAt,
        $cashierId,
        $eftAmount
    );

    if ($resolved !== []) {
        if (report_transaction_ref_is_tab_hist($transactionRef) || report_order_items_are_tab_placeholder($itemRows)) {
            report_persist_tab_hist_line_items($db, $orderId, $resolved);
        }

        return $resolved;
    }

    return $mapRows($itemRows, true);
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function report_attach_product_categories(PDO $db, array $rows): array
{
    if ($rows === []) {
        return $rows;
    }
    $catStmt = $db->prepare('SELECT category FROM products WHERE name = ? LIMIT 1');
    foreach ($rows as $i => $row) {
        if (array_key_exists('category', $row) && $row['category'] !== null && $row['category'] !== '') {
            continue;
        }
        $catStmt->execute([(string) ($row['product_name'] ?? '')]);
        $cat = $catStmt->fetchColumn();
        $rows[$i]['category'] = ($cat !== false && $cat !== '') ? $cat : null;
    }

    return $rows;
}

require_once __DIR__ . '/tab_order_items_recovery_lib.php';
