<?php
declare(strict_types=1);

require_once __DIR__ . '/report_datetime_filter.php';
require_once __DIR__ . '/../void_transaction_items_payload.php';
require_once __DIR__ . '/../tab_restore_helper.php';
require_once __DIR__ . '/../business_day_helper.php';

/**
 * @return list<string>
 */
function tabsHistoryReconcileGapReasons(): array
{
    return [
        'missing_orders',
        'partial_orders_missing',
        'no_order_link',
        'order_no_line_items',
        'amount_mismatch',
        'ok_on_reports',
    ];
}

/**
 * @return array<string, mixed>
 */
function tabsHistoryReconcileAnalyzeVoid(PDO $db, array $void, string $bdCaseOrderCreated): array
{
    $voidId = (int) ($void['id'] ?? 0);
    $payload = void_transaction_decode_items_payload((string) ($void['items'] ?? ''));
    $orderIds = array_values(array_unique(array_map('intval', $payload['order_ids'] ?? [])));
    if ($orderIds === []) {
        $orderIds = tab_restore_void_order_ids($db, $void);
    }

    $historyTotal = round((float) ($void['total'] ?? 0), 2);
    if ($historyTotal <= 0.009) {
        $historyTotal = round((float) ($void['cash_received'] ?? 0) + (float) ($void['eft_amount'] ?? 0), 2);
    }

    $existingIds = tab_restore_filter_existing_order_ids($db, $orderIds);
    $missingIds = array_values(array_diff($orderIds, $existingIds));

    $ordersDetail = [];
    $ordersTotal = 0.0;
    if ($existingIds !== []) {
        $ph = implode(',', array_fill(0, count($existingIds), '?'));
        $stmt = $db->prepare("
            SELECT o.id, o.total, o.created_at, o.cashier_id, o.tab_name,
                   $bdCaseOrderCreated AS business_date,
                   (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.id) AS item_count,
                   COALESCE((SELECT SUM(amount) FROM eft_payments ep WHERE ep.order_id = o.id), 0) AS eft_sum
            FROM orders o
            WHERE o.id IN ($ph)
            ORDER BY o.created_at ASC
        ");
        $stmt->execute($existingIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $oid = (int) ($row['id'] ?? 0);
            $total = round((float) ($row['total'] ?? 0), 2);
            $ordersTotal += $total;
            $ordersDetail[] = [
                'id' => $oid,
                'total' => $total,
                'created_at' => (string) ($row['created_at'] ?? ''),
                'business_date' => (string) ($row['business_date'] ?? ''),
                'cashier_id' => (string) ($row['cashier_id'] ?? ''),
                'tab_name' => (string) ($row['tab_name'] ?? ''),
                'item_count' => (int) ($row['item_count'] ?? 0),
                'eft_sum' => round((float) ($row['eft_sum'] ?? 0), 2),
            ];
        }
    }

    $lines = tab_restore_resolve_void_lines($db, $void);
    $saleLines = tab_restore_sale_lines_from_void($lines);
    $linesSubtotal = tab_restore_lines_subtotal($saleLines);

    $reason = 'ok_on_reports';
    $severity = 'ok';
    $notes = [];

    if ($orderIds === []) {
        $reason = 'no_order_link';
        $severity = 'gap';
        $notes[] = 'No order_id stored on this history row; nothing to match on Transactions until you use To Transactions.';
    } elseif ($missingIds !== [] && $existingIds === []) {
        $reason = 'missing_orders';
        $severity = 'gap';
        $notes[] = 'Linked order(s) ' . implode(', ', $missingIds) . ' are not in the database.';
    } elseif ($missingIds !== []) {
        $reason = 'partial_orders_missing';
        $severity = 'gap';
        $notes[] = 'Missing order id(s): ' . implode(', ', $missingIds);
    }

    foreach ($ordersDetail as $od) {
        if ((int) $od['item_count'] <= 0) {
            $reason = 'order_no_line_items';
            $severity = 'gap';
            $notes[] = 'Order #' . $od['id'] . ' has no order_items (may not show product detail on reports).';
        }
    }

    if ($severity === 'ok' && $historyTotal > 0.009 && $ordersTotal > 0.009) {
        if (abs($historyTotal - $ordersTotal) > 0.06) {
            $reason = 'amount_mismatch';
            $severity = 'warn';
            $notes[] = 'History total N$' . number_format($historyTotal, 2)
                . ' vs order total N$' . number_format($ordersTotal, 2) . '.';
        }
    }

    if ($severity === 'ok' && $existingIds === [] && $linesSubtotal > 0.009) {
        $reason = 'no_order_link';
        $severity = 'gap';
        $notes[] = 'Line items exist on history but no POS order row.';
    }

    $voidedAt = (string) ($void['voided_at'] ?? '');
    $voidBusinessDate = $voidedAt !== '' ? date('Y-m-d', strtotime($voidedAt)) : '';
    $saleDates = array_values(array_unique(array_filter(array_column($ordersDetail, 'business_date'))));
    if ($severity === 'ok' && $voidBusinessDate !== '' && $saleDates !== []) {
        if (!in_array($voidBusinessDate, $saleDates, true)) {
            $notes[] = 'Sale business date(s) on reports: ' . implode(', ', $saleDates)
                . ' — history voided on ' . $voidBusinessDate . ' (pick that sale date on Daily Report).';
        }
    }

    return [
        'void_id' => $voidId,
        'tab_id' => (int) ($void['tab_id'] ?? 0),
        'tab_name' => (string) ($void['tab_name'] ?? ''),
        'void_source' => (string) ($void['void_source'] ?? ''),
        'voided_at' => $voidedAt,
        'void_business_date' => $voidBusinessDate,
        'cashier_id' => (string) ($void['cashier_id'] ?? ''),
        'history_total' => $historyTotal,
        'lines_subtotal' => round($linesSubtotal, 2),
        'order_ids_expected' => $orderIds,
        'order_ids_found' => $existingIds,
        'order_ids_missing' => $missingIds,
        'orders' => $ordersDetail,
        'sale_business_dates' => $saleDates,
        'reason' => $reason,
        'severity' => $severity,
        'is_gap' => $severity === 'gap',
        'notes' => $notes,
    ];
}

/**
 * @return array{rows: list<array<string, mixed>>, summary: array<string, int>}
 */
function tabsHistoryReconcileRun(
    PDO $db,
    string $startDate,
    string $endDate,
    string $closingTime,
    bool $isOvernightClosing,
    bool $gapsOnly = true
): array {
    $voids = fetchVoidTransactionsForReport(
        $db,
        $startDate,
        $endDate,
        $closingTime,
        $isOvernightClosing,
        'tabs_history'
    );

    $bdCase = bdBusinessDateCaseSql('o.created_at', $closingTime, $isOvernightClosing);
    $rows = [];
    $summary = [
        'history_entries' => 0,
        'gaps' => 0,
        'warnings' => 0,
        'ok' => 0,
    ];

    foreach ($voids as $void) {
        $summary['history_entries']++;
        $row = tabsHistoryReconcileAnalyzeVoid($db, $void, $bdCase);
        if ($row['severity'] === 'gap') {
            $summary['gaps']++;
        } elseif ($row['severity'] === 'warn') {
            $summary['warnings']++;
        } else {
            $summary['ok']++;
        }
        if ($gapsOnly && !$row['is_gap'] && $row['severity'] !== 'warn') {
            continue;
        }
        $rows[] = $row;
    }

    return ['rows' => $rows, 'summary' => $summary];
}

function tabsHistoryReconcileReasonLabel(string $reason): string
{
    $map = [
        'missing_orders' => 'Missing orders (not on reports)',
        'partial_orders_missing' => 'Some linked orders missing',
        'no_order_link' => 'No order linked',
        'order_no_line_items' => 'Order has no line items',
        'amount_mismatch' => 'Amount mismatch',
        'ok_on_reports' => 'OK — should appear on reports',
    ];

    return $map[$reason] ?? $reason;
}
