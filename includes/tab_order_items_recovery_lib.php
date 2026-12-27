<?php
declare(strict_types=1);

require_once __DIR__ . '/../void_transaction_items_payload.php';
require_once __DIR__ . '/../void_transaction_helper.php';
require_once __DIR__ . '/../tab_restore_helper.php';

/**
 * @return list<int>
 */
function tab_order_items_recovery_ranked_order_guesses(
    PDO $db,
    float $targetTotal,
    ?string $anchorDatetime,
    ?string $cashierId,
    int $excludeOrderId,
    int $limit = 8
): array {
    $targetTotal = round($targetTotal, 2);
    if ($targetTotal <= 0.009) {
        return [];
    }

    $anchorTs = trim((string) $anchorDatetime) !== '' ? strtotime((string) $anchorDatetime) : false;
    $cashierId = trim((string) $cashierId);

    $stmt = $db->query('
        SELECT o.id, o.total, o.cashier_id, o.created_at,
               COALESCE((SELECT SUM(amount) FROM eft_payments WHERE order_id = o.id), 0) AS eft_sum
        FROM orders o
        WHERE NOT EXISTS (
            SELECT 1 FROM eft_payments ep
            WHERE ep.order_id = o.id
              AND COALESCE(ep.transaction_ref, \'\') LIKE \'TAB-HIST-%\'
        )
        ORDER BY o.created_at DESC
        LIMIT 800
    ');
    if (!$stmt) {
        return [];
    }

    $scored = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $oid = (int) ($row['id'] ?? 0);
        if ($oid <= 0 || $oid === $excludeOrderId) {
            continue;
        }
        $orderTotal = round((float) ($row['total'] ?? 0), 2);
        if (abs($orderTotal - $targetTotal) > 0.12) {
            continue;
        }
        if ($cashierId !== '' && strcasecmp(trim((string) ($row['cashier_id'] ?? '')), $cashierId) !== 0) {
            continue;
        }
        $score = (int) round(abs($orderTotal - $targetTotal) * 100);
        if ($anchorTs !== false) {
            $createdTs = strtotime((string) ($row['created_at'] ?? ''));
            if ($createdTs === false) {
                continue;
            }
            if ($createdTs > $anchorTs + 86400 * 3) {
                continue;
            }
            $score += (int) min(abs($anchorTs - $createdTs), 86400 * 14);
        }
        $realItems = report_order_item_rows_from_order_id($db, $oid, true);
        if ($realItems === []) {
            continue;
        }
        $scored[] = ['id' => $oid, 'score' => $score];
    }

    usort($scored, static function ($a, $b) {
        return $a['score'] <=> $b['score'];
    });

    $ids = [];
    foreach ($scored as $row) {
        $ids[] = (int) $row['id'];
        if (count($ids) >= $limit) {
            break;
        }
    }

    return $ids;
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function tab_order_items_recovery_from_void_fingerprint(
    PDO $db,
    float $orderTotal,
    ?string $createdAt,
    ?string $tabName
): array {
    $orderTotal = round($orderTotal, 2);
    if ($orderTotal <= 0.009) {
        return [];
    }

    try {
        $stmt = $db->prepare("
            SELECT items, voided_at, total, tab_name,
                   COALESCE(cash_received, 0) + COALESCE(eft_amount, 0) AS paid_total
            FROM void_transactions
            ORDER BY voided_at DESC
            LIMIT 400
        ");
        $stmt->execute();
    } catch (Throwable $e) {
        return [];
    }

    $createdTs = trim((string) $createdAt) !== '' ? strtotime((string) $createdAt) : false;
    $tabName = trim((string) $tabName);
    $best = [];
    $bestScore = PHP_INT_MAX;

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $histTotal = round((float) ($row['total'] ?? 0), 2);
        if ($histTotal <= 0.009) {
            $histTotal = round((float) ($row['paid_total'] ?? 0), 2);
        }
        if ($histTotal <= 0.009 || abs($histTotal - $orderTotal) > 0.12) {
            continue;
        }

        $lines = report_order_items_from_void_items_field((string) ($row['items'] ?? ''));
        if ($lines === []) {
            $payload = void_transaction_decode_items_payload((string) ($row['items'] ?? ''));
            $lines = report_order_item_rows_from_order_ids($db, $payload['order_ids']);
        }
        if ($lines === []) {
            continue;
        }

        $score = (int) round(abs($histTotal - $orderTotal) * 100);
        if ($tabName !== '' && strcasecmp(trim((string) ($row['tab_name'] ?? '')), $tabName) === 0) {
            $score -= 500;
        }
        if ($createdTs !== false) {
            $voidTs = strtotime((string) ($row['voided_at'] ?? ''));
            if ($voidTs !== false) {
                $score += (int) min(abs($createdTs - $voidTs), 86400 * 14);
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
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function tab_order_items_recovery_from_open_tab_items(PDO $db, string $tabName, int $excludeOrderId): array
{
    $tabName = trim($tabName);
    if ($tabName === '') {
        return [];
    }

    try {
        $stmt = $db->prepare('
            SELECT ti.product_name, ti.quantity, ti.price
            FROM tab_items ti
            INNER JOIN tabs t ON t.id = ti.tab_id
            WHERE TRIM(COALESCE(t.tab_name, \'\')) = ?
            ORDER BY ti.id
        ');
        $stmt->execute([$tabName]);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $name = trim((string) ($row['product_name'] ?? ''));
        if ($name === '' || report_order_item_name_is_tab_placeholder($name)) {
            continue;
        }
        $qty = (float) ($row['quantity'] ?? 1);
        if ($qty <= 0) {
            $qty = 1.0;
        }
        $unit = (float) ($row['price'] ?? 0);
        $out[] = [
            'product_name' => $name,
            'quantity' => $qty,
            'price' => round($qty * $unit, 2),
        ];
    }

    return $out;
}

/**
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function tab_order_items_recovery_from_matching_eft_orders(
    PDO $db,
    int $excludeOrderId,
    float $eftAmount,
    ?string $createdAt,
    ?string $cashierId
): array {
    $eftAmount = round($eftAmount, 2);
    if ($eftAmount <= 0.009) {
        return [];
    }

    $createdTs = trim((string) $createdAt) !== '' ? strtotime((string) $createdAt) : false;
    $cashierId = trim((string) $cashierId);

    $stmt = $db->prepare("
        SELECT ep.order_id, ep.payment_date, ep.amount, o.total, o.cashier_id, o.created_at
        FROM eft_payments ep
        INNER JOIN orders o ON o.id = ep.order_id
        WHERE ep.order_id != ?
          AND ABS(ep.amount - ?) <= 0.06
          AND COALESCE(ep.transaction_ref, '') NOT LIKE 'TAB-HIST-%'
        ORDER BY ep.payment_date DESC
        LIMIT 60
    ");
    $stmt->execute([$excludeOrderId, $eftAmount]);

    $best = [];
    $bestScore = PHP_INT_MAX;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $oid = (int) ($row['order_id'] ?? 0);
        if ($oid <= 0) {
            continue;
        }
        if ($cashierId !== '' && strcasecmp(trim((string) ($row['cashier_id'] ?? '')), $cashierId) !== 0) {
            continue;
        }
        $items = report_order_item_rows_from_order_id($db, $oid, true);
        if ($items === []) {
            continue;
        }
        $score = (int) round(abs((float) ($row['amount'] ?? 0) - $eftAmount) * 100);
        if ($createdTs !== false) {
            $payTs = strtotime((string) ($row['payment_date'] ?? $row['created_at'] ?? ''));
            if ($payTs !== false) {
                $score += (int) min(abs($createdTs - $payTs), 86400 * 7);
            }
        }
        if ($score < $bestScore) {
            $bestScore = $score;
            $best = $items;
        }
    }

    return $best;
}

/**
 * Extra recovery strategies when sibling / void-by-name lookups fail.
 *
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function tab_order_items_recovery_fallback(
    PDO $db,
    int $orderId,
    ?string $tabName,
    float $orderTotal,
    ?string $createdAt,
    ?string $cashierId,
    float $eftAmount
): array {
    if ($orderId <= 0) {
        return [];
    }

    $filter = static function (array $items): array {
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

    $tabName = trim((string) $tabName);
    if ($tabName !== '') {
        $resolved = $filter(tab_order_items_recovery_from_open_tab_items($db, $tabName, $orderId));
        if ($resolved !== []) {
            return $resolved;
        }
    }

    $resolved = $filter(tab_order_items_recovery_from_void_fingerprint(
        $db,
        $orderTotal,
        $createdAt,
        $tabName !== '' ? $tabName : null
    ));
    if ($resolved !== []) {
        return $resolved;
    }

    $resolved = $filter(report_order_item_rows_from_order_ids(
        $db,
        tab_order_items_recovery_ranked_order_guesses(
            $db,
            $orderTotal,
            $createdAt,
            $cashierId,
            $orderId
        )
    ));
    if ($resolved !== []) {
        return $resolved;
    }

    $resolved = $filter(tab_order_items_recovery_from_matching_eft_orders(
        $db,
        $orderId,
        $eftAmount,
        $createdAt,
        $cashierId
    ));
    if ($resolved !== []) {
        return $resolved;
    }

    if ($orderTotal > 0.009 && $eftAmount > 0.009 && abs($orderTotal - $eftAmount) > 0.06) {
        $resolved = $filter(tab_order_items_recovery_from_matching_eft_orders(
            $db,
            $orderId,
            $orderTotal,
            $createdAt,
            $cashierId
        ));
        if ($resolved !== []) {
            return $resolved;
        }
    }

    return [];
}

/**
 * Recover and persist real order_items when missing (TAB-HIST and placeholders).
 *
 * @return list<array{product_name: string, quantity: float, price: float}>
 */
function tab_order_items_recovery_materialize(
    PDO $db,
    int $orderId,
    ?string $tabName = null,
    ?string $transactionRef = null,
    ?float $orderTotal = null,
    ?string $createdAt = null,
    ?string $cashierId = null,
    ?float $eftAmount = null
): array {
    if ($orderId <= 0) {
        return [];
    }

    $existing = report_order_item_rows_from_order_id($db, $orderId, true);
    if ($existing !== []) {
        return $existing;
    }

    $orderStmt = $db->prepare('
        SELECT o.total, o.created_at, o.cashier_id, o.tab_name,
               COALESCE((SELECT SUM(amount) FROM eft_payments WHERE order_id = o.id), 0) AS eft_sum
        FROM orders o
        WHERE o.id = ?
        LIMIT 1
    ');
    $orderStmt->execute([$orderId]);
    $orderRow = $orderStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if ($orderTotal === null) {
        $orderTotal = (float) ($orderRow['total'] ?? 0);
    }
    if ($createdAt === null) {
        $createdAt = (string) ($orderRow['created_at'] ?? '');
    }
    if ($cashierId === null) {
        $cashierId = (string) ($orderRow['cashier_id'] ?? '');
    }
    if ($tabName === null) {
        $tabName = (string) ($orderRow['tab_name'] ?? '');
    }
    if ($eftAmount === null) {
        $eftAmount = (float) ($orderRow['eft_sum'] ?? 0);
    }
    if ($transactionRef === null) {
        $refStmt = $db->prepare('SELECT transaction_ref FROM eft_payments WHERE order_id = ? LIMIT 1');
        $refStmt->execute([$orderId]);
        $transactionRef = (string) ($refStmt->fetchColumn() ?: '');
    }

    $items = report_resolve_tab_placeholder_items(
        $db,
        $orderId,
        trim((string) $tabName) !== '' ? $tabName : null,
        $transactionRef,
        (float) $orderTotal,
        $createdAt,
        $cashierId,
        (float) $eftAmount
    );
    if ($items === []) {
        return [];
    }

    report_persist_tab_hist_line_items($db, $orderId, $items);

    return $items;
}
