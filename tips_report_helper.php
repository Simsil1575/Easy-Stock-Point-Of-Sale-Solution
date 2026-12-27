<?php

/**
 * Build tips report from recorded tips (tips table) and checkout/tab gratuity (orders.gratuity_amount).
 */
function buildTipsReportData(PDO $db, PDO $userDb, string $tipsWhereClause, string $ordersWhereClause, string $cashierId = ''): array
{
    $selectedCashierUserId = '';
    if ($cashierId !== '') {
        try {
            $uStmt = $userDb->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
            $uStmt->execute([$cashierId]);
            $uid = $uStmt->fetchColumn();
            if ($uid !== false) {
                $selectedCashierUserId = (string) $uid;
            }
        } catch (PDOException $e) {
        }
    }

    $tipsCashierFilter = '';
    $ordersCashierFilter = '';
    $tipsParams = [];
    $ordersParams = [];
    if ($cashierId !== '') {
        $tipsCashierFilter = ' AND t.cashier_id = ?';
        $tipsParams = [$cashierId];
        $ordersCashierFilter = ' AND (
            o.cashier_id = ? OR CAST(o.cashier_id AS TEXT) = ?
            OR NULLIF(TRIM(o.tab_cashier_id), \'\') = ? OR CAST(o.tab_cashier_id AS TEXT) = ?
        )';
        $ordersParams = [$cashierId, $selectedCashierUserId, $cashierId, $selectedCashierUserId];
    }

    $entries = [];
    $byCashier = [];
    $byMethod = [
        'cash' => 0.0,
        'card' => 0.0,
        'inventory' => 0.0,
        'other' => 0.0,
    ];
    $manualTotal = 0.0;
    $orderGratuityTotal = 0.0;

    $tipsTableExists = false;
    try {
        $tipsTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tips'")->fetchColumn() !== false;
    } catch (PDOException $e) {
    }

    if ($tipsTableExists) {
        $tipsStmt = $db->prepare("
            SELECT t.id, t.amount, t.payment_method, t.cashier_id, t.notes, t.created_at
            FROM tips t
            WHERE ($tipsWhereClause)$tipsCashierFilter
            ORDER BY t.created_at DESC
        ");
        $tipsStmt->execute($tipsParams);
        foreach ($tipsStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $cashierName = (string) ($row['cashier_id'] ?? 'Unknown');
            $methodKey = tipsReportMethodKey((string) ($row['payment_method'] ?? ''));
            $manualTotal += $amount;
            $byMethod[$methodKey] = round($byMethod[$methodKey] + $amount, 2);
            tipsReportAccumulateCashier($byCashier, $cashierName, $amount, $methodKey);

            $entries[] = [
                'created_at' => $row['created_at'] ?? '',
                'source' => 'Manual',
                'cashier_name' => $cashierName,
                'payment_method' => tipsReportMethodLabel($methodKey),
                'amount' => $amount,
                'reference' => (string) ($row['notes'] ?? ''),
            ];
        }
    }

    ensure_orders_gratuity_columns_for_tips_report($db);

    $eftTableExists = false;
    $mixedTableExists = false;
    $tabPaymentsExists = false;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn() !== false;
        $mixedTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='mixed_payments'")->fetchColumn() !== false;
        $tabPaymentsExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tab_payments'")->fetchColumn() !== false;
    } catch (PDOException $e) {
    }

    $mixedJoin = '';
    $mixedSelect = ', 0 AS has_mixed, 0.0 AS mixed_cash, 0.0 AS mixed_eft';
    if ($mixedTableExists) {
        $mixedJoin = '
            LEFT JOIN (
                SELECT order_id, SUM(cash_amount) AS mc, SUM(eft_amount) AS me
                FROM mixed_payments GROUP BY order_id
            ) mx ON mx.order_id = o.id';
        $mixedSelect = ',
                CASE WHEN mx.order_id IS NOT NULL THEN 1 ELSE 0 END AS has_mixed,
                COALESCE(mx.mc, 0) AS mixed_cash,
                COALESCE(mx.me, 0) AS mixed_eft';
    }

    $eftJoin = '';
    $eftSelect = ', 0.0 AS eft_total';
    if ($eftTableExists) {
        $eftJoin = '
            LEFT JOIN (
                SELECT order_id, SUM(amount) AS eft_total FROM eft_payments GROUP BY order_id
            ) ep ON ep.order_id = o.id';
        $eftSelect = ', COALESCE(ep.eft_total, 0) AS eft_total';
    }

    require_once __DIR__ . '/ensure_orders_tab_snapshot_columns.php';
    ensure_orders_tab_snapshot_columns($db);
    $tabJoin = tips_report_sql_tab_payment_join($tabPaymentsExists);
    $tabSelect = tips_report_sql_tab_payment_select($tabPaymentsExists);

    $orderStmt = $db->prepare("
        SELECT o.id AS order_id,
               o.created_at,
               COALESCE(o.cashier_id, 'Unknown') AS cashier_name,
               NULLIF(TRIM(o.tab_cashier_id), '') AS tab_cashier_id,
               COALESCE(o.gratuity_amount, 0) AS gratuity_amount
               $mixedSelect
               $eftSelect
               $tabSelect
        FROM orders o
        $mixedJoin
        $eftJoin
        $tabJoin
        WHERE ($ordersWhereClause)$ordersCashierFilter
          AND COALESCE(o.gratuity_amount, 0) > 0
        ORDER BY o.created_at DESC
    ");
    $orderStmt->execute($ordersParams);
    foreach ($orderStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $amount = round((float) ($row['gratuity_amount'] ?? 0), 2);
        if ($amount <= 0) {
            continue;
        }

        $hasMixed = !empty($row['has_mixed']);
        if ($mixedTableExists && $hasMixed) {
            $cashAmt = round((float) ($row['mixed_cash'] ?? 0), 2);
            $cardAmt = round((float) ($row['mixed_eft'] ?? 0), 2);
        } else {
            $eft = round((float) ($row['eft_total'] ?? 0), 2);
            $cardAmt = $eft >= $amount ? $amount : $eft;
            $cashAmt = round(max(0.0, $amount - $cardAmt), 2);
        }

        $cashierName = tipsReportResolveGratuityCashierName($row, $userDb);
        if ($cashierId !== '' && strcasecmp($cashierName, $cashierId) !== 0) {
            continue;
        }

        $orderGratuityTotal += $amount;
        if ($cashAmt > 0) {
            $byMethod['cash'] = round($byMethod['cash'] + $cashAmt, 2);
            tipsReportAccumulateCashier($byCashier, $cashierName, $cashAmt, 'cash');
        }
        if ($cardAmt > 0) {
            $byMethod['card'] = round($byMethod['card'] + $cardAmt, 2);
            tipsReportAccumulateCashier($byCashier, $cashierName, $cardAmt, 'card');
        }

        $source = !empty($row['is_tab_payment']) ? 'Tab payment' : 'Checkout';
        $reference = 'Order #' . (int) ($row['order_id'] ?? 0);
        if (!empty($row['tab_name'])) {
            $reference .= ' — ' . (string) $row['tab_name'];
        }

        $entries[] = [
            'created_at' => $row['created_at'] ?? '',
            'source' => $source,
            'cashier_name' => $cashierName,
            'payment_method' => tipsReportOrderMethodLabel($cashAmt, $cardAmt),
            'amount' => $amount,
            'reference' => $reference,
        ];
    }

    usort($entries, static function (array $a, array $b): int {
        return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
    });

    $byCashierRows = array_values($byCashier);
    usort($byCashierRows, static function (array $a, array $b): int {
        return ($b['total'] <=> $a['total']);
    });

    $totalTips = round($manualTotal + $orderGratuityTotal, 2);

    return [
        'summary' => [
            'total_tips' => $totalTips,
            'manual_tips_total' => round($manualTotal, 2),
            'order_gratuity_total' => round($orderGratuityTotal, 2),
            'total_entries' => count($entries),
            'by_method' => $byMethod,
        ],
        'by_cashier' => $byCashierRows,
        'entries' => $entries,
    ];
}

function tipsReportMethodKey(string $paymentMethod): string
{
    $method = strtolower(trim($paymentMethod));
    if ($method === 'cash') {
        return 'cash';
    }
    if ($method === 'inventory') {
        return 'inventory';
    }
    if ($method === 'card' || $method === 'eft' || strpos($method, 'card') !== false) {
        return 'card';
    }
    return 'other';
}

function tipsReportMethodLabel(string $methodKey): string
{
    $labels = [
        'cash' => 'Cash',
        'card' => 'Card / EFT',
        'inventory' => 'Inventory',
        'other' => 'Other',
    ];
    return $labels[$methodKey] ?? 'Other';
}

function tipsReportOrderMethodLabel(float $cashAmt, float $cardAmt): string
{
    if ($cashAmt > 0 && $cardAmt > 0) {
        return 'Mixed';
    }
    if ($cardAmt > 0) {
        return 'Card / EFT';
    }
    return 'Cash';
}

/** Tab gratuity credits the tab server; checkout gratuity credits the order cashier. */
function tipsReportResolveGratuityCashierName(array $row, PDO $userDb): string
{
    if (!empty($row['is_tab_payment'])) {
        $tabCashier = trim((string) ($row['tab_cashier_id'] ?? ''));
        if ($tabCashier !== '') {
            require_once __DIR__ . '/cashier_helper.php';

            return resolveToUsername($tabCashier, $userDb);
        }
    }

    return (string) ($row['cashier_name'] ?? 'Unknown');
}

function tipsReportAccumulateCashier(array &$byCashier, string $cashierName, float $amount, string $methodKey): void
{
    if (!isset($byCashier[$cashierName])) {
        $byCashier[$cashierName] = [
            'cashier_name' => $cashierName,
            'cash_total' => 0.0,
            'card_total' => 0.0,
            'inventory_total' => 0.0,
            'other_total' => 0.0,
            'total' => 0.0,
        ];
    }

    if ($methodKey === 'cash') {
        $field = 'cash_total';
    } elseif ($methodKey === 'card') {
        $field = 'card_total';
    } elseif ($methodKey === 'inventory') {
        $field = 'inventory_total';
    } else {
        $field = 'other_total';
    }

    $byCashier[$cashierName][$field] = round($byCashier[$cashierName][$field] + $amount, 2);
    $byCashier[$cashierName]['total'] = round($byCashier[$cashierName]['total'] + $amount, 2);
}

/** SQL fragment: detect tab-settled orders even after tab_payments rows are deleted. */
function tips_report_sql_tab_payment_join(bool $tabPaymentsTableExists): string
{
    if (!$tabPaymentsTableExists) {
        return '';
    }

    return '
            LEFT JOIN (
                SELECT tp.order_id, MIN(COALESCE(t.tab_name, "")) AS live_tab_name
                FROM tab_payments tp
                LEFT JOIN tabs t ON t.id = tp.tab_id
                WHERE tp.order_id IS NOT NULL
                GROUP BY tp.order_id
            ) tb ON tb.order_id = o.id';
}

function tips_report_sql_tab_payment_select(bool $tabPaymentsTableExists): string
{
    if ($tabPaymentsTableExists) {
        return ',
                COALESCE(NULLIF(TRIM(tb.live_tab_name), ""), NULLIF(TRIM(o.tab_name), "")) AS tab_name,
                CASE
                    WHEN tb.order_id IS NOT NULL THEN 1
                    WHEN NULLIF(TRIM(o.tab_name), "") IS NOT NULL THEN 1
                    ELSE 0
                END AS is_tab_payment';
    }

    return ',
                NULLIF(TRIM(o.tab_name), "") AS tab_name,
                CASE WHEN NULLIF(TRIM(o.tab_name), "") IS NOT NULL THEN 1 ELSE 0 END AS is_tab_payment';
}

/**
 * Order IDs that belonged to voided/deleted tabs (persist after tab_payments are removed).
 *
 * @return array<int, true>
 */
function tips_report_order_ids_from_voided_or_deleted_tabs(PDO $db): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }

    $cache = [];
    require_once __DIR__ . '/void_transaction_items_payload.php';
    try {
        $stmt = $db->query("
            SELECT items
            FROM void_transactions
            WHERE COALESCE(void_source, '') IN ('voided_tab', 'deleted_tab')
              AND items IS NOT NULL AND TRIM(items) != ''
        ");
        if ($stmt) {
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $payload = void_transaction_decode_items_payload((string) ($row['items'] ?? ''));
                foreach ($payload['order_ids'] as $oid) {
                    $oid = (int) $oid;
                    if ($oid > 0) {
                        $cache[$oid] = true;
                    }
                }
            }
        }
    } catch (PDOException $e) {
    }

    return $cache;
}

function tips_report_order_is_tab_payment(array $orderRow, array $voidedTabOrderIds): bool
{
    if (!empty($orderRow['is_tab_payment'])) {
        return true;
    }

    return tips_report_order_is_voided_tab($orderRow, $voidedTabOrderIds);
}

/** Orders from voided/deleted tabs (exclude everywhere; tab payment gratuity still counts on the dedicated report). */
function tips_report_order_is_voided_tab(array $orderRow, array $voidedTabOrderIds): bool
{
    $oid = (int) ($orderRow['order_id'] ?? 0);

    return $oid > 0 && !empty($voidedTabOrderIds[$oid]);
}

function ensure_orders_gratuity_columns_for_tips_report(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $helper = __DIR__ . '/ensure_orders_gratuity_columns.php';
    if (is_file($helper)) {
        require_once $helper;
        if (function_exists('ensure_orders_gratuity_columns')) {
            ensure_orders_gratuity_columns($db);
        }
    }
}

/**
 * Daily report rows and totals for tips (manual tips table + order/tab gratuity).
 *
 * @return array{rows: array<int, array<string, mixed>>, totals: array{cash: float, eft: float, total: float}}
 */
function fetchDailyTipReportData(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/terminal_helper.php';
    ensureTerminalSchema($db);

    $rows = [];
    $totals = ['cash' => 0.0, 'eft' => 0.0, 'total' => 0.0];

    $tipsTableExists = false;
    try {
        $tipsTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tips'")->fetchColumn() !== false;
    } catch (PDOException $e) {
    }

    if ($tipsTableExists) {
        $where = bdSingleDayWhereSql('t.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
        try {
            $stmt = $db->prepare("
                SELECT t.id, t.amount, t.payment_method, t.cashier_id, t.notes, t.created_at,
                       t.terminal_name, t.terminal_mac
                FROM tips t
                WHERE ({$where})
                ORDER BY t.created_at DESC
            ");
            bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $tipRow) {
                $amount = round((float) ($tipRow['amount'] ?? 0), 2);
                if ($amount <= 0) {
                    continue;
                }

                $methodKey = tipsReportMethodKey((string) ($tipRow['payment_method'] ?? ''));
                $saleType = dailyTipReportSaleType($methodKey);
                $notes = trim((string) ($tipRow['notes'] ?? ''));
                $label = $notes !== '' ? $notes : dailyTipReportLabel($methodKey);

                dailyTipReportAccumulateTotals($totals, $amount, $methodKey);
                $rows[] = dailyTipReportBuildRow(
                    900000000 + (int) ($tipRow['id'] ?? 0),
                    $amount,
                    (string) ($tipRow['created_at'] ?? ''),
                    $label,
                    $saleType,
                    (string) ($tipRow['cashier_id'] ?? ''),
                    isset($tipRow['terminal_name']) ? (string) $tipRow['terminal_name'] : null,
                    isset($tipRow['terminal_mac']) ? (string) $tipRow['terminal_mac'] : null
                );
            }
        } catch (PDOException $e) {
        }
    }

    ensure_orders_gratuity_columns_for_tips_report($db);
    require_once __DIR__ . '/ensure_orders_tab_snapshot_columns.php';
    ensure_orders_tab_snapshot_columns($db);

    $mixedTableExists = false;
    $eftTableExists = false;
    $tabPaymentsExists = false;
    try {
        $mixedTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='mixed_payments'")->fetchColumn() !== false;
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn() !== false;
        $tabPaymentsExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tab_payments'")->fetchColumn() !== false;
    } catch (PDOException $e) {
    }

    $mixedJoin = '';
    $mixedSelect = ', 0 AS has_mixed, 0.0 AS mixed_cash, 0.0 AS mixed_eft';
    if ($mixedTableExists) {
        $mixedJoin = '
            LEFT JOIN (
                SELECT order_id, SUM(cash_amount) AS mc, SUM(eft_amount) AS me
                FROM mixed_payments GROUP BY order_id
            ) mx ON mx.order_id = o.id';
        $mixedSelect = ',
                CASE WHEN mx.order_id IS NOT NULL THEN 1 ELSE 0 END AS has_mixed,
                COALESCE(mx.mc, 0) AS mixed_cash,
                COALESCE(mx.me, 0) AS mixed_eft';
    }

    $eftJoin = '';
    $eftSelect = ', 0.0 AS eft_total';
    if ($eftTableExists) {
        $eftJoin = '
            LEFT JOIN (
                SELECT order_id, SUM(amount) AS eft_total FROM eft_payments GROUP BY order_id
            ) ep ON ep.order_id = o.id';
        $eftSelect = ', COALESCE(ep.eft_total, 0) AS eft_total';
    }

    $tabJoin = tips_report_sql_tab_payment_join($tabPaymentsExists);
    $tabSelect = tips_report_sql_tab_payment_select($tabPaymentsExists);
    $voidedTabOrderIds = tips_report_order_ids_from_voided_or_deleted_tabs($db);

    $where = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    try {
        $orderStmt = $db->prepare("
            SELECT o.id AS order_id,
                   o.created_at,
                   COALESCE(o.cashier_id, 'Unknown') AS cashier_name,
                   COALESCE(o.gratuity_amount, 0) AS gratuity_amount,
                   o.terminal_name,
                   o.terminal_mac
                   {$mixedSelect}
                   {$eftSelect}
                   {$tabSelect}
            FROM orders o
            {$mixedJoin}
            {$eftJoin}
            {$tabJoin}
            WHERE ({$where})
              AND COALESCE(o.gratuity_amount, 0) > 0
            ORDER BY o.created_at DESC
        ");
        bdBindSingleDayParams($orderStmt, $selectedDate, $nextDay);
        $orderStmt->execute();
        foreach ($orderStmt->fetchAll(PDO::FETCH_ASSOC) as $orderRow) {
            $amount = round((float) ($orderRow['gratuity_amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }

            // Skip tab payment gratuities - already in the tab payment order total (including after tab delete).
            if (tips_report_order_is_tab_payment($orderRow, $voidedTabOrderIds)) {
                continue;
            }

            $hasMixed = !empty($orderRow['has_mixed']);
            if ($mixedTableExists && $hasMixed) {
                $cashAmt = round((float) ($orderRow['mixed_cash'] ?? 0), 2);
                $cardAmt = round((float) ($orderRow['mixed_eft'] ?? 0), 2);
            } else {
                $eft = round((float) ($orderRow['eft_total'] ?? 0), 2);
                $cardAmt = $eft >= $amount ? $amount : $eft;
                $cashAmt = round(max(0.0, $amount - $cardAmt), 2);
            }

            $orderId = (int) ($orderRow['order_id'] ?? 0);
            $tabName = trim((string) ($orderRow['tab_name'] ?? ''));
            $reference = 'Tip — Order #' . $orderId;
            if ($tabName !== '') {
                $reference .= ' [Tab: ' . $tabName . ']';
            }

            $cashierName = (string) ($orderRow['cashier_name'] ?? 'Unknown');
            $createdAt = (string) ($orderRow['created_at'] ?? '');
            $terminalName = $orderRow['terminal_name'] ?? null;
            $terminalMac = $orderRow['terminal_mac'] ?? null;

            if ($cashAmt > 0) {
                dailyTipReportAccumulateTotals($totals, $cashAmt, 'cash');
                $rows[] = dailyTipReportBuildRow(
                    910000000 + $orderId,
                    $cashAmt,
                    $createdAt,
                    $reference,
                    'tip_cash',
                    $cashierName,
                    $terminalName,
                    $terminalMac,
                    $orderId
                );
            }
            if ($cardAmt > 0) {
                dailyTipReportAccumulateTotals($totals, $cardAmt, 'card');
                $rows[] = dailyTipReportBuildRow(
                    920000000 + $orderId,
                    $cardAmt,
                    $createdAt,
                    $reference,
                    'tip_eft',
                    $cashierName,
                    $terminalName,
                    $terminalMac,
                    $orderId
                );
            }
        }
    } catch (PDOException $e) {
    }

    $totals['cash'] = round($totals['cash'], 2);
    $totals['eft'] = round($totals['eft'], 2);
    $totals['total'] = round($totals['cash'] + $totals['eft'], 2);

    return ['rows' => $rows, 'totals' => $totals];
}

function fetchDailyTipReportRows(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    return fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight)['rows'];
}

/** @return array{cash: float, eft: float, total: float} */
function sumDailyTipReportTotals(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    return fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight)['totals'];
}

function dailyTipReportSaleType(string $methodKey): string
{
    if ($methodKey === 'card') {
        return 'tip_eft';
    }
    if ($methodKey === 'inventory') {
        return 'tip_inventory';
    }

    return 'tip_cash';
}

function dailyTipReportLabel(string $methodKey): string
{
    if ($methodKey === 'card') {
        return 'Tip (Card / EFT)';
    }
    if ($methodKey === 'inventory') {
        return 'Tip (Inventory)';
    }

    return 'Tip (Cash)';
}

/** @param array{cash: float, eft: float, total: float} $totals */
function dailyTipReportAccumulateTotals(array &$totals, float $amount, string $methodKey): void
{
    if ($methodKey === 'inventory') {
        return;
    }

    if ($methodKey === 'card') {
        $totals['eft'] += $amount;
    } else {
        $totals['cash'] += $amount;
    }
}

function dailyTipReportBuildRow(
    int $id,
    float $amount,
    string $createdAt,
    string $products,
    string $saleType,
    string $cashierId,
    ?string $terminalName,
    ?string $terminalMac,
    int $tipLinkedOrderId = 0
): array {
    return [
        'id' => $id,
        'total' => $amount,
        'tips' => 0,
        'created_at' => $createdAt,
        'payment_date' => null,
        'products' => $products,
        'sale_type' => $saleType,
        'payment_status' => 'paid',
        'provider_name' => null,
        'creditor_name' => null,
        'cashier_id' => $cashierId,
        'tab_name' => null,
        'tab_cashier_id' => null,
        'laybye_id' => null,
        'laybye_reference' => null,
        'laybye_payment_kind' => null,
        'laybye_creditor_name' => null,
        'terminal_name' => $terminalName,
        'terminal_mac' => $terminalMac,
        'tip_linked_order_id' => $tipLinkedOrderId,
    ];
}

/** Synthetic tip row tied to orders.gratuity_amount (910/920… IDs), not manual tips table. */
function reportsIsOrderLinkedTipRow(array $row): bool
{
    if (((int) ($row['tip_linked_order_id'] ?? 0)) > 0) {
        return true;
    }
    $st = (string) ($row['sale_type'] ?? '');
    if (!in_array($st, ['tip_cash', 'tip_eft'], true)) {
        return false;
    }

    return str_starts_with((string) ($row['products'] ?? ''), 'Tip — Order #');
}

/** @return array<int, float> order id => total gratuity (cash + EFT portions) */
function reportsBuildOrderGratuityMap(array $tipRows): array
{
    $map = [];
    foreach ($tipRows as $row) {
        if (!reportsIsOrderLinkedTipRow($row)) {
            continue;
        }
        $oid = (int) ($row['tip_linked_order_id'] ?? 0);
        if ($oid <= 0 && preg_match('/Tip — Order #(\d+)/', (string) ($row['products'] ?? ''), $m)) {
            $oid = (int) $m[1];
        }
        if ($oid <= 0) {
            continue;
        }
        $map[$oid] = round(($map[$oid] ?? 0.0) + (float) ($row['total'] ?? 0), 2);
    }

    return $map;
}

function reportsTransactionsShowOrderLinkedTipsCheckboxHtml(): string
{
    return '<label class="inline-flex items-center gap-1.5 text-sm text-gray-700 bg-white border border-gray-300 rounded-lg py-1.5 px-2.5 shadow-sm cursor-pointer select-none">'
        . '<input type="checkbox" id="showOrderLinkedTips" class="rounded border-gray-300 text-teal-600 focus:ring-teal-500" onchange="onShowOrderLinkedTipsChange()">'
        . '<span>Separate checkout tip rows</span>'
        . '</label>';
}

function reportsTransactionsTipFilterScriptHtml(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;

    return <<<'HTML'
<script>
function rowMatchesOrderLinkedTipFilter(row) {
    var cb = document.getElementById('showOrderLinkedTips');
    if (cb && cb.checked) {
        return true;
    }
    return row.getAttribute('data-order-linked-tip') !== '1';
}
function onShowOrderLinkedTipsChange() {
    var cb = document.getElementById('showOrderLinkedTips');
    if (cb) {
        try { localStorage.setItem('reportsShowOrderLinkedTips', cb.checked ? '1' : '0'); } catch (e) {}
    }
    if (typeof applySalesFilters === 'function') {
        applySalesFilters();
    } else if (typeof applyOrderLinkedTipsDefaultFilter === 'function') {
        applyOrderLinkedTipsDefaultFilter();
    }
}
document.addEventListener('DOMContentLoaded', function () {
    var cb = document.getElementById('showOrderLinkedTips');
    if (!cb) return;
    try {
        if (localStorage.getItem('reportsShowOrderLinkedTips') === '1') {
            cb.checked = true;
        }
    } catch (e) {}
    if (typeof applySalesFilters === 'function') {
        applySalesFilters();
    } else if (typeof applyOrderLinkedTipsDefaultFilter === 'function') {
        applyOrderLinkedTipsDefaultFilter();
    }
});
</script>
HTML;
}
