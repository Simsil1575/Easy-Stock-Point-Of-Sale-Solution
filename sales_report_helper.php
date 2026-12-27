<?php

require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
require_once __DIR__ . '/cash_transactions_totals_helper.php';
require_once __DIR__ . '/business_day_helper.php';
require_once __DIR__ . '/reports_daily_transactions_helper.php';

/** Outstanding balance on a credit sale row (paid portions belong in cash/card, not credit total). */
function salesReportCreditOutstandingAmount(array $sale): float
{
    $total = (float) ($sale['total_amount'] ?? 0);
    $paid = (float) ($sale['paid_amount'] ?? 0);
    $outstanding = round($total - $paid, 2);

    return $outstanding > 0.005 ? $outstanding : 0.0;
}

/** Sum outstanding credit for sales report summary / grand total. */
function salesReportSumCreditOutstanding(array $creditSales): float
{
    $sum = 0.0;
    foreach ($creditSales as $sale) {
        $sum += salesReportCreditOutstandingAmount($sale);
    }

    return round($sum, 2);
}

/** Credit sale statuses that may have cash collected via the payments table (matches till / gross cash). */
function salesReportCreditPaymentEligibleStatusesSql(string $creditAlias = 'cs'): string
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $creditAlias) ?: 'cs';

    return "{$alias}.payment_status IN ('paid', 'partial', 'eft', 'paid_mixed')";
}

/**
 * Credit repayments in a report period by payment_date (not credit sale date).
 *
 * @return array{
 *     cash: float,
 *     eft: float,
 *     cash_payments: list<array<string, mixed>>,
 *     eft_payments: list<array<string, mixed>>,
 *     by_day: array<string, array{cash: float, eft: float}>
 * }
 */
function fetchSalesReportCreditPaymentsForPeriod(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $cashierUsername = '',
    string $cashierUserId = ''
): array {
    $paymentWhere = 'p.payment_date >= ' . $db->quote($startDateTime)
        . ' AND p.payment_date <= ' . $db->quote($endDateTime);
    $paymentWhere = salesReportAppendCashierSql($db, $paymentWhere, 'p.cashier_id', $cashierUsername, $cashierUserId);

    $eftWhere = 'ep.payment_date >= ' . $db->quote($startDateTime)
        . ' AND ep.payment_date <= ' . $db->quote($endDateTime);
    $eftWhere = salesReportAppendCashierSql($db, $eftWhere, 'ep.cashier_id', $cashierUsername, $cashierUserId);

    $statusSql = salesReportCreditPaymentEligibleStatusesSql('cs');
    $cashPayments = [];
    $eftPayments = [];
    $byDay = [];
    $totalCash = 0.0;
    $totalEft = 0.0;

    try {
        $cashStmt = $db->query("
            SELECT p.id, p.amount, p.payment_date, p.cashier_id,
                   cs.id AS sale_id, COALESCE(c.name, 'Unknown') AS creditor_name
            FROM payments p
            JOIN credit_sales cs ON p.sale_id = cs.id
            LEFT JOIN creditors c ON cs.creditor_id = c.id
            WHERE ($paymentWhere) AND ($statusSql)
            ORDER BY p.payment_date DESC
        ");
        if ($cashStmt) {
            $cashPayments = $cashStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
    } catch (PDOException $e) {
        $cashPayments = [];
    }

    foreach ($cashPayments as $row) {
        $amount = round((float) ($row['amount'] ?? 0), 2);
        if ($amount < 0.005) {
            continue;
        }
        $totalCash += $amount;
        $day = substr((string) ($row['payment_date'] ?? ''), 0, 10);
        if ($day !== '') {
            if (!isset($byDay[$day])) {
                $byDay[$day] = ['cash' => 0.0, 'eft' => 0.0];
            }
            $byDay[$day]['cash'] = round($byDay[$day]['cash'] + $amount, 2);
        }
    }
    $totalCash = round($totalCash, 2);

    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            $eftStmt = $db->query("
                SELECT ep.id, ep.amount, ep.payment_date, ep.cashier_id, ep.transaction_ref,
                       cs.id AS sale_id, COALESCE(c.name, 'Unknown') AS creditor_name
                FROM eft_payments ep
                INNER JOIN credit_sales cs ON ep.order_id = cs.id
                LEFT JOIN creditors c ON cs.creditor_id = c.id
                WHERE COALESCE(ep.source, 'order') = 'credit' AND ($eftWhere)
                ORDER BY ep.payment_date DESC
            ");
            if ($eftStmt) {
                $eftPayments = $eftStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        }
    } catch (PDOException $e) {
        $eftPayments = [];
    }

    foreach ($eftPayments as $row) {
        $amount = round((float) ($row['amount'] ?? 0), 2);
        if ($amount < 0.005) {
            continue;
        }
        $totalEft += $amount;
        $day = substr((string) ($row['payment_date'] ?? ''), 0, 10);
        if ($day !== '') {
            if (!isset($byDay[$day])) {
                $byDay[$day] = ['cash' => 0.0, 'eft' => 0.0];
            }
            $byDay[$day]['eft'] = round($byDay[$day]['eft'] + $amount, 2);
        }
    }
    $totalEft = round($totalEft, 2);

    return [
        'cash' => $totalCash,
        'eft' => $totalEft,
        'cash_payments' => $cashPayments,
        'eft_payments' => $eftPayments,
        'by_day' => $byDay,
    ];
}

/**
 * Merge credit payment collections into sales report daily breakdown (payment_date).
 *
 * @return array{
 *     applied: bool,
 *     cash: float,
 *     eft: float,
 *     cash_payments: list<array<string, mixed>>,
 *     eft_payments: list<array<string, mixed>>
 * }
 */
function salesReportAttachCreditPaymentCollections(
    PDO $db,
    array &$dailyBreakdown,
    string $startDateTime,
    string $endDateTime,
    string $cashierUsername = '',
    string $cashierUserId = '',
    bool $skip = false
): array {
    $empty = [
        'applied' => false,
        'cash' => 0.0,
        'eft' => 0.0,
        'cash_payments' => [],
        'eft_payments' => [],
    ];
    if ($skip) {
        return $empty;
    }

    $bundle = fetchSalesReportCreditPaymentsForPeriod(
        $db,
        $startDateTime,
        $endDateTime,
        $cashierUsername,
        $cashierUserId
    );

    if ($bundle['cash'] < 0.005 && $bundle['eft'] < 0.005) {
        return $empty;
    }

    $days = [];
    foreach ($dailyBreakdown['days'] ?? [] as $row) {
        $date = (string) ($row['date'] ?? '');
        if ($date !== '') {
            $days[$date] = $row;
        }
    }

    foreach ($bundle['by_day'] as $date => $amounts) {
        if (!isset($days[$date])) {
            $days[$date] = [
                'date' => $date,
                'order_count' => 0,
                'cash_sales' => 0.0,
                'card_sales' => 0.0,
                'credit_sales' => 0.0,
                'cash_in' => 0.0,
                'cash_out' => 0.0,
                'sales_subtotal' => 0.0,
                'day_total' => 0.0,
            ];
        }
        $days[$date]['cash_sales'] = round(
            (float) ($days[$date]['cash_sales'] ?? 0) + (float) ($amounts['cash'] ?? 0),
            2
        );
        $days[$date]['card_sales'] = round(
            (float) ($days[$date]['card_sales'] ?? 0) + (float) ($amounts['eft'] ?? 0),
            2
        );
    }

    $totalCashIn = 0.0;
    $totalCashOut = 0.0;
    $totalCashSales = 0.0;
    $totalCardSales = 0.0;
    $totalCreditSales = 0.0;
    $totalOrders = 0;

    foreach ($days as &$dayRow) {
        $dayRow['sales_subtotal'] = round(
            (float) ($dayRow['cash_sales'] ?? 0)
            + (float) ($dayRow['card_sales'] ?? 0)
            + (float) ($dayRow['credit_sales'] ?? 0),
            2
        );
        $dayRow['day_total'] = round(
            $dayRow['sales_subtotal']
            + (float) ($dayRow['cash_in'] ?? 0)
            - (float) ($dayRow['cash_out'] ?? 0),
            2
        );
        $totalCashIn += (float) ($dayRow['cash_in'] ?? 0);
        $totalCashOut += (float) ($dayRow['cash_out'] ?? 0);
        $totalCashSales += (float) ($dayRow['cash_sales'] ?? 0);
        $totalCardSales += (float) ($dayRow['card_sales'] ?? 0);
        $totalCreditSales += (float) ($dayRow['credit_sales'] ?? 0);
        $totalOrders += (int) ($dayRow['order_count'] ?? 0);
    }
    unset($dayRow);

    $dailyRows = array_values(array_filter($days, static fn(array $dayRow): bool => salesReportDailyRowHasActivity($dayRow)));
    usort($dailyRows, static fn($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

    $salesSubtotal = round($totalCashSales + $totalCardSales + $totalCreditSales, 2);

    $dailyBreakdown['days'] = $dailyRows;
    $dailyBreakdown['totals']['cash_sales'] = round($totalCashSales, 2);
    $dailyBreakdown['totals']['card_sales'] = round($totalCardSales, 2);
    $dailyBreakdown['totals']['credit_sales'] = round($totalCreditSales, 2);
    $dailyBreakdown['totals']['sales_subtotal'] = $salesSubtotal;
    $dailyBreakdown['totals']['cash_in_total'] = round($totalCashIn, 2);
    $dailyBreakdown['totals']['cash_out_total'] = round($totalCashOut, 2);
    $dailyBreakdown['totals']['order_count'] = $totalOrders;
    $dailyBreakdown['totals']['adjusted_grand_total'] = round($salesSubtotal + $totalCashIn - $totalCashOut, 2);

    return [
        'applied' => true,
        'cash' => $bundle['cash'],
        'eft' => $bundle['eft'],
    ];
}

/**
 * Supplemental totals for sales reports: product sales, gratuity, manual tips, cash back.
 */
function buildSalesReportBreakdown(PDO $db, string $ordersWhereClause, string $startDateTime, string $endDateTime): array
{
    ensure_orders_gratuity_columns_for_sales_report($db);

    $productSalesStmt = $db->prepare("
        SELECT COALESCE(SUM(oi.price), 0)
        FROM order_items oi
        JOIN orders o ON oi.order_id = o.id
        WHERE ($ordersWhereClause)
    ");
    $productSalesStmt->execute();
    $productSalesTotal = round((float) $productSalesStmt->fetchColumn(), 2);

    $gratuityStmt = $db->prepare("
        SELECT COALESCE(SUM(COALESCE(o.gratuity_amount, 0)), 0)
        FROM orders o
        WHERE ($ordersWhereClause)
    ");
    $gratuityStmt->execute();
    $gratuityTotal = round((float) $gratuityStmt->fetchColumn(), 2);

    $manualTipsTotal = 0.0;
    try {
        $tipsWhere = str_replace('o.created_at', 't.created_at', $ordersWhereClause);
        if ($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tips'")->fetchColumn()) {
            $tipsStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM tips t WHERE ($tipsWhere)");
            $tipsStmt->execute();
            $manualTipsTotal = round((float) $tipsStmt->fetchColumn(), 2);
        }
    } catch (PDOException $e) {
    }

    $cashBackOrders = [];
    $cashBackTotal = 0.0;
    try {
        $cashBackStmt = $db->prepare("
            SELECT o.id, o.total, o.created_at, COALESCE(o.cashier_id, 'Unknown') AS cashier_name,
                   COALESCE(ep.eft_amount, 0) AS eft_amount
            FROM orders o
            LEFT JOIN (
                SELECT order_id, SUM(amount) AS eft_amount
                FROM eft_payments
                GROUP BY order_id
            ) ep ON ep.order_id = o.id
            WHERE ($ordersWhereClause)
              AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id)
              AND (
                  EXISTS (
                      SELECT 1 FROM eft_payments ep2
                      WHERE ep2.order_id = o.id
                        AND (
                            LOWER(COALESCE(ep2.transaction_ref, '')) LIKE '%cash back%'
                            OR LOWER(COALESCE(ep2.wallet_provider, '')) IN ('hubbly', 'beerhouse', 'customer')
                        )
                  )
                  OR EXISTS (
                      SELECT 1 FROM cash_transactions ct
                      WHERE ct.type = 'cash-out'
                        AND LOWER(COALESCE(ct.description, '')) LIKE '%cash back%'
                        AND ct.created_at = o.created_at
                  )
              )
            ORDER BY o.created_at DESC
        ");
        $cashBackStmt->execute();
        foreach ($cashBackStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = round((float) ($row['total'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $cashBackTotal += $amount;
            $cashBackOrders[] = [
                'id' => (int) ($row['id'] ?? 0),
                'total' => $amount,
                'created_at' => $row['created_at'] ?? '',
                'cashier_name' => $row['cashier_name'] ?? 'Unknown',
                'eft_amount' => round((float) ($row['eft_amount'] ?? 0), 2),
                'cash_amount' => round(max(0.0, $amount - (float) ($row['eft_amount'] ?? 0)), 2),
                'order_type' => 'cash_back',
                'items' => [[
                    'product_name' => 'Cash Back',
                    'quantity' => 1,
                    'price' => $amount,
                ]],
            ];
        }
        $cashBackTotal = round($cashBackTotal, 2);
    } catch (PDOException $e) {
    }

    $existingCashBackOrderIds = [];
    foreach ($cashBackOrders as $cb) {
        $existingCashBackOrderIds[(int) ($cb['id'] ?? 0)] = true;
    }

    try {
        $cashTxWhere = preg_replace('/\bo\.created_at\b/', 'created_at', $ordersWhereClause) ?: $ordersWhereClause;
        $cashBackWhere = cashBackDescriptionSql('description');
        $cashTxStmt = $db->prepare("
            SELECT id, amount, description, cashier_id, created_at
            FROM cash_transactions
            WHERE type = 'cash-out'
              AND {$cashBackWhere}
              AND ({$cashTxWhere})
            ORDER BY created_at DESC
        ");
        $cashTxStmt->execute();
        $orderAtTimeStmt = $db->prepare('
            SELECT 1 FROM orders o
            WHERE o.created_at = ?
              AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id)
            LIMIT 1
        ');
        foreach ($cashTxStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $amount = round((float) ($row['amount'] ?? 0), 2);
            if ($amount <= 0) {
                continue;
            }
            $description = (string) ($row['description'] ?? '');
            if (preg_match('/Order #(\d+)/', $description, $m)) {
                $linkedOrderId = (int) ($m[1] ?? 0);
                if ($linkedOrderId > 0 && isset($existingCashBackOrderIds[$linkedOrderId])) {
                    continue;
                }
            }
            $createdAt = (string) ($row['created_at'] ?? '');
            if ($createdAt !== '') {
                $orderAtTimeStmt->execute([$createdAt]);
                if ($orderAtTimeStmt->fetchColumn()) {
                    continue;
                }
            }
            $pseudoId = -1 * (int) ($row['id'] ?? 0);
            if ($pseudoId === 0) {
                continue;
            }
            $cashBackTotal += $amount;
            $cashBackOrders[] = [
                'id' => $pseudoId,
                'total' => $amount,
                'created_at' => $row['created_at'] ?? '',
                'cashier_name' => $row['cashier_id'] ?? 'Unknown',
                'eft_amount' => 0.0,
                'cash_amount' => $amount,
                'order_type' => 'cash_back',
                'items' => [[
                    'product_name' => trim((string) ($row['description'] ?? '')) !== ''
                        ? (string) $row['description']
                        : 'Cash Back',
                    'quantity' => 1,
                    'price' => $amount,
                ]],
            ];
        }
        $cashBackTotal = round($cashBackTotal, 2);
    } catch (PDOException $e) {
    }

    return [
        'product_sales_total' => $productSalesTotal,
        'gratuity_total' => $gratuityTotal,
        'manual_tips_total' => $manualTipsTotal,
        'cash_back_total' => $cashBackTotal,
        'cash_back_orders' => $cashBackOrders,
    ];
}

/**
 * Sales breakdown lines for product/category-filtered reports.
 *
 * @param array<int, array<string, mixed>> $orders
 * @param array<int, array<string, mixed>> $creditSales
 */
function buildSalesReportBreakdownFromFilteredSales(array $orders, array $creditSales): array
{
    $productSalesTotal = 0.0;
    $gratuityTotal = 0.0;

    foreach ($orders as $order) {
        foreach ($order['items'] ?? [] as $item) {
            $productSalesTotal += (float) ($item['price'] ?? 0);
        }
        $gratuityTotal += (float) ($order['filtered_gratuity'] ?? 0);
    }

    foreach ($creditSales as $sale) {
        foreach ($sale['items'] ?? [] as $item) {
            $productSalesTotal += (float) ($item['price'] ?? 0);
        }
    }

    return [
        'product_sales_total' => round($productSalesTotal, 2),
        'gratuity_total' => round($gratuityTotal, 2),
        'manual_tips_total' => 0.0,
        'cash_back_total' => 0.0,
        'cash_back_orders' => [],
    ];
}

/**
 * Whether a daily breakdown row has any orders, sales, or cash movement (skip all-zero days in reports).
 */
function salesReportDailyRowHasActivity(array $dayRow): bool
{
    if ((int) ($dayRow['order_count'] ?? 0) > 0) {
        return true;
    }
    foreach (['cash_sales', 'card_sales', 'credit_sales', 'cash_in', 'cash_out', 'sales_subtotal', 'day_total'] as $key) {
        if (abs((float) ($dayRow[$key] ?? 0)) >= 0.005) {
            return true;
        }
    }

    return false;
}

/**
 * Daily breakdown from already-filtered order/credit rows (product or category filter).
 * Sales columns reflect the filter; cash in/out are store-wide for overlapping business days.
 */
function buildSalesReportDailyBreakdownFromFilteredSales(
    array $orders,
    array $creditSales,
    string $startDateTime,
    string $endDateTime,
    ?PDO $db = null,
    ?string $closingTime = null,
    bool $isOvernight = false,
    ?string $openingTime = null
): array {
    $days = [];
    $startDay = substr($startDateTime, 0, 10);
    $endDay = substr($endDateTime, 0, 10);
    $cursor = new DateTime($startDay);
    $end = new DateTime($endDay);
    while ($cursor <= $end) {
        $day = $cursor->format('Y-m-d');
        $days[$day] = [
            'date' => $day,
            'order_count' => 0,
            'cash_sales' => 0.0,
            'card_sales' => 0.0,
            'credit_sales' => 0.0,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'sales_subtotal' => 0.0,
            'day_total' => 0.0,
        ];
        $cursor->modify('+1 day');
    }

    foreach ($orders as $order) {
        $day = substr((string) ($order['created_at'] ?? ''), 0, 10);
        if ($day === '' || !isset($days[$day])) {
            continue;
        }
        $days[$day]['order_count']++;
        $days[$day]['cash_sales'] = round(
            $days[$day]['cash_sales'] + (float) ($order['cash_amount'] ?? 0),
            2
        );
        $days[$day]['card_sales'] = round(
            $days[$day]['card_sales'] + (float) ($order['eft_amount'] ?? 0),
            2
        );
    }

    foreach ($creditSales as $sale) {
        $day = substr((string) ($sale['created_at'] ?? ''), 0, 10);
        if ($day === '' || !isset($days[$day])) {
            continue;
        }
        $days[$day]['credit_sales'] = round(
            $days[$day]['credit_sales'] + salesReportCreditOutstandingAmount($sale),
            2
        );
    }

    $totalCashSales = 0.0;
    $totalCardSales = 0.0;
    $totalCreditSales = 0.0;
    $totalOrders = 0;

    if ($db instanceof PDO && $closingTime !== null && $closingTime !== '') {
        $businessDates = salesReportBusinessDatesOverlappingRange(
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
        foreach ($businessDates as $businessDate) {
            if (!isset($days[$businessDate])) {
                continue;
            }
            $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
            $bdWhereCashCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernight);
            try {
                $cashInStmt = $db->prepare("
                    SELECT COALESCE(SUM(amount), 0)
                    FROM cash_transactions
                    WHERE type = 'cash-in' AND ({$bdWhereCashCreated})
                ");
                bdBindSingleDayParams($cashInStmt, $businessDate, $nextDay);
                $cashInStmt->execute();
                $days[$businessDate]['cash_in'] = round((float) $cashInStmt->fetchColumn(), 2);
                $days[$businessDate]['cash_out'] = computeSalesReportCashOutForBusinessDay(
                    $db,
                    $businessDate,
                    $nextDay,
                    $closingTime,
                    $isOvernight
                );
            } catch (PDOException $e) {
            }
        }
    }

    $totalCashIn = 0.0;
    $totalCashOut = 0.0;

    foreach ($days as &$dayRow) {
        $dayRow['sales_subtotal'] = round(
            $dayRow['cash_sales'] + $dayRow['card_sales'] + $dayRow['credit_sales'],
            2
        );
        $dayRow['day_total'] = round(
            $dayRow['sales_subtotal'] + $dayRow['cash_in'] - $dayRow['cash_out'],
            2
        );
        $totalCashIn += $dayRow['cash_in'];
        $totalCashOut += $dayRow['cash_out'];
        $totalCashSales += $dayRow['cash_sales'];
        $totalCardSales += $dayRow['card_sales'];
        $totalCreditSales += $dayRow['credit_sales'];
        $totalOrders += $dayRow['order_count'];
    }
    unset($dayRow);

    $dailyRows = array_values(array_filter($days, static fn(array $dayRow): bool => salesReportDailyRowHasActivity($dayRow)));
    usort($dailyRows, static fn($a, $b) => strcmp($b['date'], $a['date']));

    $salesSubtotal = round($totalCashSales + $totalCardSales + $totalCreditSales, 2);

    return [
        'days' => $dailyRows,
        'cash_movements' => [],
        'totals' => [
            'order_count' => $totalOrders,
            'cash_sales' => round($totalCashSales, 2),
            'card_sales' => round($totalCardSales, 2),
            'credit_sales' => round($totalCreditSales, 2),
            'sales_subtotal' => $salesSubtotal,
            'cash_in_total' => round($totalCashIn, 2),
            'cash_out_total' => round($totalCashOut, 2),
            'adjusted_grand_total' => round($salesSubtotal + $totalCashIn - $totalCashOut, 2),
        ],
    ];
}

/**
 * Business dates whose store day window overlaps a report datetime range.
 *
 * @return list<string> Y-m-d business date labels
 */
function salesReportBusinessDatesOverlappingRange(
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime
): array {
    $startDate = substr($startDateTime, 0, 10);
    $endDate = substr($endDateTime, 0, 10);
    $dates = [];
    $cursor = new DateTime(date('Y-m-d', strtotime($startDate . ' -2 days')));
    $end = new DateTime(date('Y-m-d', strtotime($endDate . ' +2 days')));

    while ($cursor <= $end) {
        $candidate = $cursor->format('Y-m-d');
        $window = bdCashupDatetimeRangeForDate($candidate, $closingTime, $isOvernight, $openingTime);
        if ($window['start_datetime'] <= $endDateTime && $window['end_datetime'] >= $startDateTime) {
            $dates[] = $candidate;
        }
        $cursor->modify('+1 day');
    }

    $dates = array_values(array_unique($dates));
    rsort($dates);

    return $dates;
}

/**
 * Daily breakdown aligned with admin Daily Report (business days + till cash), all cashiers.
 */
function buildSalesReportStoreBusinessDayBreakdown(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime
): array {
    $businessDates = salesReportBusinessDatesOverlappingRange(
        $startDateTime,
        $endDateTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );

    $days = [];
    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $clip = salesReportClipWindowForBusinessDate(
            $businessDate,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
        if ($clip === null) {
            continue;
        }
        $txnTotals = sumDailyReportCashAndEftForBusinessDayAndCashier(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernight,
            '',
            '',
            $clip['start'],
            $clip['end']
        );
        $days[$businessDate] = [
            'date' => $businessDate,
            'order_count' => 0,
            'cash_sales' => $txnTotals['cash'],
            'card_sales' => $txnTotals['eft'],
            'credit_sales' => 0.0,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'sales_subtotal' => 0.0,
            'day_total' => 0.0,
        ];
    }

    foreach ($businessDates as $businessDate) {
        if (!isset($days[$businessDate])) {
            continue;
        }
        $clip = salesReportClipWindowForBusinessDate(
            $businessDate,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
        if ($clip === null) {
            continue;
        }
        $ordersWhere = 'o.created_at >= ' . $db->quote($clip['start'])
            . ' AND o.created_at <= ' . $db->quote($clip['end']);

        try {
            $orderCountStmt = $db->prepare("SELECT COUNT(*) FROM orders o WHERE ({$ordersWhere})");
            $orderCountStmt->execute();
            $days[$businessDate]['order_count'] = (int) $orderCountStmt->fetchColumn();
        } catch (PDOException $e) {
        }

        $creditWhere = 'cs.created_at >= ' . $db->quote($clip['start'])
            . ' AND cs.created_at <= ' . $db->quote($clip['end']);
        try {
            $creditStmt = $db->prepare("
                SELECT COALESCE(SUM(
                    CASE
                        WHEN (total_amount - COALESCE(paid_amount, 0)) > 0.005
                        THEN (total_amount - COALESCE(paid_amount, 0))
                        ELSE 0
                    END
                ), 0)
                FROM credit_sales cs
                WHERE ({$creditWhere})
            ");
            $creditStmt->execute();
            $days[$businessDate]['credit_sales'] = round((float) $creditStmt->fetchColumn(), 2);
        } catch (PDOException $e) {
        }

        try {
            $cashInWhere = 'created_at >= ' . $db->quote($clip['start'])
                . ' AND created_at <= ' . $db->quote($clip['end']);
            $cashInStmt = $db->prepare("
                SELECT COALESCE(SUM(amount), 0)
                FROM cash_transactions
                WHERE type = 'cash-in' AND ({$cashInWhere})
            ");
            $cashInStmt->execute();
            $days[$businessDate]['cash_in'] = round((float) $cashInStmt->fetchColumn(), 2);

            $cashOutWhere = 'created_at >= ' . $db->quote($clip['start'])
                . ' AND created_at <= ' . $db->quote($clip['end']);
            $days[$businessDate]['cash_out'] = sumSalesReportCashOutForCreatedAtWhere($db, $cashOutWhere);
        } catch (PDOException $e) {
        }
    }

    $cashMovements = [];
    try {
        $tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cash_transactions'")->fetchColumn();
        if ($tableExists) {
            $cashWhere = 'created_at >= ' . $db->quote($startDateTime) . ' AND created_at <= ' . $db->quote($endDateTime);
            $cashMovements = $db->query("
                SELECT id, type, amount, description, cashier_id, created_at
                FROM cash_transactions
                WHERE ($cashWhere)
                ORDER BY created_at ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
    }

    $totalCashIn = 0.0;
    $totalCashOut = 0.0;
    $totalCashSales = 0.0;
    $totalCardSales = 0.0;
    $totalCreditSales = 0.0;
    $totalOrders = 0;

    foreach ($days as &$dayRow) {
        $dayRow['sales_subtotal'] = round(
            $dayRow['cash_sales'] + $dayRow['card_sales'] + $dayRow['credit_sales'],
            2
        );
        $dayRow['day_total'] = round(
            $dayRow['sales_subtotal'] + $dayRow['cash_in'] - $dayRow['cash_out'],
            2
        );
        $totalCashIn += $dayRow['cash_in'];
        $totalCashOut += $dayRow['cash_out'];
        $totalCashSales += $dayRow['cash_sales'];
        $totalCardSales += $dayRow['card_sales'];
        $totalCreditSales += $dayRow['credit_sales'];
        $totalOrders += $dayRow['order_count'];
    }
    unset($dayRow);

    $dailyRows = array_values(array_filter($days, static fn(array $dayRow): bool => salesReportDailyRowHasActivity($dayRow)));
    usort($dailyRows, static fn($a, $b) => strcmp($b['date'], $a['date']));

    $salesSubtotal = round($totalCashSales + $totalCardSales + $totalCreditSales, 2);

    return [
        'days' => $dailyRows,
        'cash_movements' => $cashMovements,
        'totals' => [
            'order_count' => $totalOrders,
            'cash_sales' => round($totalCashSales, 2),
            'card_sales' => round($totalCardSales, 2),
            'credit_sales' => round($totalCreditSales, 2),
            'sales_subtotal' => $salesSubtotal,
            'cash_in_total' => round($totalCashIn, 2),
            'cash_out_total' => round($totalCashOut, 2),
            'adjusted_grand_total' => round($salesSubtotal + $totalCashIn - $totalCashOut, 2),
        ],
    ];
}

/**
 * Intersection of a business day window and the report's from/to datetimes.
 *
 * @return array{start: string, end: string}|null
 */
function salesReportClipWindowForBusinessDate(
    string $businessDate,
    string $reportStartDateTime,
    string $reportEndDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime
): ?array {
    $window = bdCashupDatetimeRangeForDate($businessDate, $closingTime, $isOvernight, $openingTime);
    $clipStart = $reportStartDateTime > $window['start_datetime']
        ? $reportStartDateTime
        : $window['start_datetime'];
    $clipEnd = $reportEndDateTime < $window['end_datetime']
        ? $reportEndDateTime
        : $window['end_datetime'];
    if ($clipStart > $clipEnd) {
        return null;
    }

    return ['start' => $clipStart, 'end' => $clipEnd];
}

/**
 * Daily breakdown for one cashier — same business-day cash / EFT as admin Daily Report.
 */
function buildSalesReportCashierBusinessDayBreakdown(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime,
    string $cashierUsername,
    string $cashierUserId
): array {
    $businessDates = salesReportBusinessDatesOverlappingRange(
        $startDateTime,
        $endDateTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );

    $days = [];
    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $clip = salesReportClipWindowForBusinessDate(
            $businessDate,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
        if ($clip === null) {
            continue;
        }
        $txnTotals = sumDailyReportCashAndEftForBusinessDayAndCashier(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernight,
            $cashierUsername,
            $cashierUserId,
            $clip['start'],
            $clip['end']
        );
        $days[$businessDate] = [
            'date' => $businessDate,
            'order_count' => 0,
            'cash_sales' => $txnTotals['cash'],
            'card_sales' => $txnTotals['eft'],
            'credit_sales' => 0.0,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'sales_subtotal' => 0.0,
            'day_total' => 0.0,
        ];
    }

    $cashierOrders = salesReportCashierSqlSuffix($db, 'o.cashier_id', $cashierUsername, $cashierUserId);
    $cashierCash = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);

    foreach ($businessDates as $businessDate) {
        if (!isset($days[$businessDate])) {
            continue;
        }
        $clip = salesReportClipWindowForBusinessDate(
            $businessDate,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
        if ($clip === null) {
            continue;
        }
        $ordersWhere = 'o.created_at >= ' . $db->quote($clip['start'])
            . ' AND o.created_at <= ' . $db->quote($clip['end'])
            . $cashierOrders;

        try {
            $orderCountStmt = $db->prepare("SELECT COUNT(*) FROM orders o WHERE ({$ordersWhere})");
            $orderCountStmt->execute();
            $days[$businessDate]['order_count'] = (int) $orderCountStmt->fetchColumn();
        } catch (PDOException $e) {
        }

        $creditWhere = 'cs.created_at >= ' . $db->quote($clip['start'])
            . ' AND cs.created_at <= ' . $db->quote($clip['end']);
        $creditWhere = salesReportAppendCashierSql($db, $creditWhere, 'cs.cashier_id', $cashierUsername, $cashierUserId);
        try {
            $creditStmt = $db->prepare("
                SELECT COALESCE(SUM(
                    CASE
                        WHEN (total_amount - COALESCE(paid_amount, 0)) > 0.005
                        THEN (total_amount - COALESCE(paid_amount, 0))
                        ELSE 0
                    END
                ), 0)
                FROM credit_sales cs
                WHERE ({$creditWhere})
            ");
            $creditStmt->execute();
            $days[$businessDate]['credit_sales'] = round((float) $creditStmt->fetchColumn(), 2);
        } catch (PDOException $e) {
        }

        try {
            $cashInWhere = 'created_at >= ' . $db->quote($clip['start'])
                . ' AND created_at <= ' . $db->quote($clip['end'])
                . $cashierCash;
            $cashInStmt = $db->prepare("
                SELECT COALESCE(SUM(amount), 0)
                FROM cash_transactions
                WHERE type = 'cash-in' AND ({$cashInWhere})
            ");
            $cashInStmt->execute();
            $days[$businessDate]['cash_in'] = round((float) $cashInStmt->fetchColumn(), 2);

            $cashOutWhere = 'created_at >= ' . $db->quote($clip['start'])
                . ' AND created_at <= ' . $db->quote($clip['end']);
            $days[$businessDate]['cash_out'] = sumSalesReportCashOutForCreatedAtWhere(
                $db,
                $cashOutWhere,
                $cashierCash
            );
        } catch (PDOException $e) {
        }
    }

    $cashMovements = [];
    try {
        $tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cash_transactions'")->fetchColumn();
        if ($tableExists) {
            $cashWhere = 'created_at >= ' . $db->quote($startDateTime) . ' AND created_at <= ' . $db->quote($endDateTime);
            $cashWhere = salesReportAppendCashierSql($db, $cashWhere, 'cashier_id', $cashierUsername, $cashierUserId);
            $cashMovements = $db->query("
                SELECT id, type, amount, description, cashier_id, created_at
                FROM cash_transactions
                WHERE ($cashWhere)
                ORDER BY created_at ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (PDOException $e) {
    }

    $totalCashIn = 0.0;
    $totalCashOut = 0.0;
    $totalCashSales = 0.0;
    $totalCardSales = 0.0;
    $totalCreditSales = 0.0;
    $totalOrders = 0;

    foreach ($days as &$dayRow) {
        $dayRow['sales_subtotal'] = round(
            $dayRow['cash_sales'] + $dayRow['card_sales'] + $dayRow['credit_sales'],
            2
        );
        $dayRow['day_total'] = round(
            $dayRow['sales_subtotal'] + $dayRow['cash_in'] - $dayRow['cash_out'],
            2
        );
        $totalCashIn += $dayRow['cash_in'];
        $totalCashOut += $dayRow['cash_out'];
        $totalCashSales += $dayRow['cash_sales'];
        $totalCardSales += $dayRow['card_sales'];
        $totalCreditSales += $dayRow['credit_sales'];
        $totalOrders += $dayRow['order_count'];
    }
    unset($dayRow);

    $dailyRows = array_values(array_filter($days, static fn(array $dayRow): bool => salesReportDailyRowHasActivity($dayRow)));
    usort($dailyRows, static fn($a, $b) => strcmp($b['date'], $a['date']));

    $salesSubtotal = round($totalCashSales + $totalCardSales + $totalCreditSales, 2);

    return [
        'days' => $dailyRows,
        'cash_movements' => $cashMovements,
        'totals' => [
            'order_count' => $totalOrders,
            'cash_sales' => round($totalCashSales, 2),
            'card_sales' => round($totalCardSales, 2),
            'credit_sales' => round($totalCreditSales, 2),
            'sales_subtotal' => $salesSubtotal,
            'cash_in_total' => round($totalCashIn, 2),
            'cash_out_total' => round($totalCashOut, 2),
            'adjusted_grand_total' => round($salesSubtotal + $totalCashIn - $totalCashOut, 2),
        ],
    ];
}

/**
 * Daily sales breakdown with cash in/out affecting each day's and period grand total.
 */
function buildSalesReportDailyBreakdown(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $cashierUsername = '',
    string $cashierUserId = '',
    ?array $storeBusinessContext = null,
    ?array $businessDayContext = null
): array {
    $useStoreTotals = is_array($storeBusinessContext)
        && !empty($storeBusinessContext['use_daily_report_totals'])
        && trim($cashierUsername) === ''
        && trim($cashierUserId) === '';

    if ($useStoreTotals) {
        return buildSalesReportStoreBusinessDayBreakdown(
            $db,
            $startDateTime,
            $endDateTime,
            (string) ($storeBusinessContext['closing_time'] ?? '00:00'),
            (bool) ($storeBusinessContext['is_overnight'] ?? false),
            $storeBusinessContext['opening_time'] ?? null
        );
    }

    $cashierFiltered = trim($cashierUsername) !== '' || trim($cashierUserId) !== '';
    if ($cashierFiltered) {
        $ctx = is_array($businessDayContext) ? $businessDayContext : bdLoadBusinessHoursContext();
        $closingTime = (string) ($ctx['closing_time'] ?? '00:00');
        $isOvernight = (bool) (
            $ctx['is_overnight']
            ?? $ctx['is_after_midnight']
            ?? $ctx['is_overnight_closing']
            ?? bdIsOvernightClosing($closingTime)
        );
        $openingTime = $ctx['opening_time'] ?? null;

        return buildSalesReportCashierBusinessDayBreakdown(
            $db,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime,
            $cashierUsername,
            $cashierUserId
        );
    }

    $cashWhere = "created_at >= " . $db->quote($startDateTime) . " AND created_at <= " . $db->quote($endDateTime);
    $ordersWhere = "o.created_at >= " . $db->quote($startDateTime) . " AND o.created_at <= " . $db->quote($endDateTime);
    $creditWhere = "created_at >= " . $db->quote($startDateTime) . " AND created_at <= " . $db->quote($endDateTime);

    $cashWhere = salesReportAppendCashierSql($db, $cashWhere, 'cashier_id', $cashierUsername, $cashierUserId);
    $ordersWhere = salesReportAppendCashierSql($db, $ordersWhere, 'o.cashier_id', $cashierUsername, $cashierUserId);
    $creditWhere = salesReportAppendCashierSql($db, $creditWhere, 'cashier_id', $cashierUsername, $cashierUserId);

    $days = [];
    $startDay = substr($startDateTime, 0, 10);
    $endDay = substr($endDateTime, 0, 10);
    $cursor = new DateTime($startDay);
    $end = new DateTime($endDay);
    while ($cursor <= $end) {
        $day = $cursor->format('Y-m-d');
        $days[$day] = [
            'date' => $day,
            'order_count' => 0,
            'cash_sales' => 0.0,
            'card_sales' => 0.0,
            'credit_sales' => 0.0,
            'cash_in' => 0.0,
            'cash_out' => 0.0,
            'sales_subtotal' => 0.0,
            'day_total' => 0.0,
        ];
        $cursor->modify('+1 day');
    }

    try {
        $orderRows = $db->query("
            SELECT DATE(o.created_at) AS day,
                   COUNT(*) AS order_count,
                   COALESCE(SUM(o.total - COALESCE(eft.eft_amount, 0)), 0) AS cash_sales,
                   COALESCE(SUM(COALESCE(eft.eft_amount, 0)), 0) AS card_sales
            FROM orders o
            LEFT JOIN (
                SELECT order_id, SUM(amount) AS eft_amount
                FROM eft_payments
                GROUP BY order_id
            ) eft ON eft.order_id = o.id
            WHERE ($ordersWhere)
            GROUP BY DATE(o.created_at)
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($orderRows as $row) {
            $day = (string) ($row['day'] ?? '');
            if ($day === '' || !isset($days[$day])) {
                continue;
            }
            $days[$day]['order_count'] = (int) ($row['order_count'] ?? 0);
            $days[$day]['cash_sales'] = round((float) ($row['cash_sales'] ?? 0), 2);
            $days[$day]['card_sales'] = round((float) ($row['card_sales'] ?? 0), 2);
        }
    } catch (PDOException $e) {
    }

    try {
        $creditRows = $db->query("
            SELECT DATE(created_at) AS day,
                   COALESCE(SUM(
                       CASE
                           WHEN (total_amount - COALESCE(paid_amount, 0)) > 0.005
                           THEN (total_amount - COALESCE(paid_amount, 0))
                           ELSE 0
                       END
                   ), 0) AS credit_sales
            FROM credit_sales
            WHERE ($creditWhere)
            GROUP BY DATE(created_at)
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($creditRows as $row) {
            $day = (string) ($row['day'] ?? '');
            if ($day === '' || !isset($days[$day])) {
                continue;
            }
            $days[$day]['credit_sales'] = round((float) ($row['credit_sales'] ?? 0), 2);
        }
    } catch (PDOException $e) {
    }

    $cashMovements = [];
    try {
        $tableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='cash_transactions'")->fetchColumn();
        if ($tableExists) {
            $cashMovements = $db->query("
                SELECT id, type, amount, description, cashier_id, created_at
                FROM cash_transactions
                WHERE ($cashWhere)
                ORDER BY created_at ASC
            ")->fetchAll(PDO::FETCH_ASSOC);

            foreach ($cashMovements as $mv) {
                $day = substr((string) ($mv['created_at'] ?? ''), 0, 10);
                if ($day === '' || !isset($days[$day])) {
                    continue;
                }
                $amount = round((float) ($mv['amount'] ?? 0), 2);
                if (($mv['type'] ?? '') === 'cash-in') {
                    $days[$day]['cash_in'] = round($days[$day]['cash_in'] + $amount, 2);
                } elseif (($mv['type'] ?? '') === 'cash-out') {
                    $desc = strtolower((string) ($mv['description'] ?? ''));
                    if (strpos($desc, 'tip') === false) {
                        $days[$day]['cash_out'] = round($days[$day]['cash_out'] + $amount, 2);
                    }
                } elseif (($mv['type'] ?? '') === 'refund') {
                    $days[$day]['cash_out'] = round($days[$day]['cash_out'] + abs($amount), 2);
                }
            }
        }
    } catch (PDOException $e) {
    }

    $totalCashIn = 0.0;
    $totalCashOut = 0.0;
    $totalCashSales = 0.0;
    $totalCardSales = 0.0;
    $totalCreditSales = 0.0;
    $totalOrders = 0;

    foreach ($days as &$dayRow) {
        $dayRow['sales_subtotal'] = round(
            $dayRow['cash_sales'] + $dayRow['card_sales'] + $dayRow['credit_sales'],
            2
        );
        $dayRow['day_total'] = round(
            $dayRow['sales_subtotal'] + $dayRow['cash_in'] - $dayRow['cash_out'],
            2
        );
        $totalCashIn += $dayRow['cash_in'];
        $totalCashOut += $dayRow['cash_out'];
        $totalCashSales += $dayRow['cash_sales'];
        $totalCardSales += $dayRow['card_sales'];
        $totalCreditSales += $dayRow['credit_sales'];
        $totalOrders += $dayRow['order_count'];
    }
    unset($dayRow);

    $dailyRows = array_values(array_filter($days, static fn(array $dayRow): bool => salesReportDailyRowHasActivity($dayRow)));
    usort($dailyRows, static fn($a, $b) => strcmp($b['date'], $a['date']));

    $salesSubtotal = round($totalCashSales + $totalCardSales + $totalCreditSales, 2);

    return [
        'days' => $dailyRows,
        'cash_movements' => $cashMovements,
        'totals' => [
            'order_count' => $totalOrders,
            'cash_sales' => round($totalCashSales, 2),
            'card_sales' => round($totalCardSales, 2),
            'credit_sales' => round($totalCreditSales, 2),
            'sales_subtotal' => $salesSubtotal,
            'cash_in_total' => round($totalCashIn, 2),
            'cash_out_total' => round($totalCashOut, 2),
            'adjusted_grand_total' => round($salesSubtotal + $totalCashIn - $totalCashOut, 2),
        ],
    ];
}

function computeSalesReportCreditOutstandingForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = '',
    string $terminalKey = ''
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/terminal_helper.php';

    $bdWhereCsCreated = bdSingleDayWhereSql('cs.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierCs = salesReportCashierSqlSuffix($db, 'cs.cashier_id', $cashierUsername, $cashierUserId);
    $terminalCs = salesReportTerminalKeySqlSuffix($db, 'cs.terminal_mac', $terminalKey);

    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(
                CASE
                    WHEN (cs.total_amount - COALESCE(cs.paid_amount, 0)) > 0.005
                    THEN (cs.total_amount - COALESCE(cs.paid_amount, 0))
                    ELSE 0
                END
            ), 0)
            FROM credit_sales cs
            WHERE ({$bdWhereCsCreated}){$cashierCs}{$terminalCs}
        ");
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();

        return round((float) $stmt->fetchColumn(), 2);
    } catch (PDOException $e) {
        return 0.0;
    }
}

function buildPaymentSummaryReportData(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime = null
): array {
    $storeBreakdown = buildSalesReportDailyBreakdown($db, $startDateTime, $endDateTime, '', '', [
        'use_daily_report_totals' => true,
        'closing_time' => $closingTime,
        'is_overnight' => $isOvernight,
        'opening_time' => $openingTime,
    ]);
    $cashTotal = (float) ($storeBreakdown['totals']['cash_sales'] ?? 0);
    $eftTotal = (float) ($storeBreakdown['totals']['card_sales'] ?? 0);
    $creditOutstanding = (float) ($storeBreakdown['totals']['credit_sales'] ?? 0);

    $creditWhereClause = "created_at >= " . $db->quote($startDateTime) . " AND created_at <= " . $db->quote($endDateTime);
    $creditRow = ['total' => 0, 'paid' => 0];
    try {
        $creditQuery = $db->prepare("
            SELECT COALESCE(SUM(total_amount), 0) as total, COALESCE(SUM(paid_amount), 0) as paid
            FROM credit_sales WHERE ($creditWhereClause)
        ");
        $creditQuery->execute();
        $creditRow = $creditQuery->fetch(PDO::FETCH_ASSOC) ?: $creditRow;
    } catch (PDOException $e) {
    }

    $tabWhereClause = "payment_date >= " . $db->quote($startDateTime) . " AND payment_date <= " . $db->quote($endDateTime);
    $tabCash = 0.0;
    $tabEft = 0.0;
    try {
        $tabCash = (float) $db->query("
            SELECT COALESCE(SUM(amount), 0) FROM tab_payments
            WHERE payment_method = 'cash' AND ($tabWhereClause)
        ")->fetchColumn();
        $tabEft = (float) $db->query("
            SELECT COALESCE(SUM(amount), 0) FROM tab_payments
            WHERE payment_method = 'eft' AND ($tabWhereClause)
        ")->fetchColumn();
    } catch (PDOException $e) {
    }

    $maUnpaid = 0.0;
    $maPayments = 0.0;
    try {
        $maSalesWhere = "created_at >= " . $db->quote($startDateTime) . " AND created_at <= " . $db->quote($endDateTime);
        $maPayWhere = $maSalesWhere;
        $maUnpaid = (float) $db->query("
            SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM medical_aid_sales
            WHERE payment_status IN ('unpaid','partial') AND ($maSalesWhere)
        ")->fetchColumn();
        $maPayments = (float) $db->query("
            SELECT COALESCE(SUM(amount), 0) FROM medical_aid_payments WHERE ($maPayWhere)
        ")->fetchColumn();
    } catch (PDOException $e) {
    }

    $creditIssued = (float) ($creditRow['total'] ?? 0);
    $creditPaid = (float) ($creditRow['paid'] ?? 0);

    return [
        'summary' => [
            'cash_sales' => round($cashTotal, 2),
            'eft_sales' => round($eftTotal, 2),
            'credit_sales_total' => round($creditIssued, 2),
            'credit_sales_paid' => round($creditPaid, 2),
            'credit_outstanding' => round($creditOutstanding, 2),
            'tab_cash_payments' => round($tabCash, 2),
            'tab_eft_payments' => round($tabEft, 2),
            'medical_aid_unpaid' => round($maUnpaid, 2),
            'medical_aid_payments' => round($maPayments, 2),
            'grand_total' => round($cashTotal + $eftTotal + $creditOutstanding + $maUnpaid + $maPayments, 2),
        ],
    ];
}

/**
 * @return list<string>
 */
function salesReportDiscoverTerminalKeysForDatetimeRange(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime
): array {
    require_once __DIR__ . '/terminal_helper.php';

    $keys = [];
    $businessDates = salesReportBusinessDatesOverlappingRange(
        $startDateTime,
        $endDateTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );

    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernight);
        $bdWhereCsCreated = bdSingleDayWhereSql('cs.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernight);

        try {
            $orderStmt = $db->prepare("SELECT DISTINCT COALESCE(o.terminal_mac, '') AS terminal_mac FROM orders o WHERE ({$bdWhereOCreated})");
            bdBindSingleDayParams($orderStmt, $businessDate, $nextDay);
            $orderStmt->execute();
            foreach ($orderStmt->fetchAll(PDO::FETCH_COLUMN) as $mac) {
                $keys[trim((string) $mac) === '' ? '__unknown__' : (string) $mac] = true;
            }
        } catch (PDOException $e) {
        }

        try {
            $creditStmt = $db->prepare("SELECT DISTINCT COALESCE(cs.terminal_mac, '') AS terminal_mac FROM credit_sales cs WHERE ({$bdWhereCsCreated})");
            bdBindSingleDayParams($creditStmt, $businessDate, $nextDay);
            $creditStmt->execute();
            foreach ($creditStmt->fetchAll(PDO::FETCH_COLUMN) as $mac) {
                $keys[trim((string) $mac) === '' ? '__unknown__' : (string) $mac] = true;
            }
        } catch (PDOException $e) {
        }
    }

    $list = array_keys($keys);
    sort($list);

    return $list;
}

/**
 * @return array{cash_sales: float, eft_sales: float, credit_sales: float, order_count: int}
 */
function sumTerminalSalesMetricsForReportDatetimeRange(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime,
    string $terminalKey
): array {
    $businessDates = salesReportBusinessDatesOverlappingRange(
        $startDateTime,
        $endDateTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );

    $cashSales = 0.0;
    $eftSales = 0.0;
    $creditSales = 0.0;
    $orderCount = 0;

    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $cashSales += computeSalesReportGrossCashSalesForBusinessDay(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernight,
            '',
            '',
            $terminalKey
        );
        $eftSales += computeEftSalesForBusinessDay(
            $db,
            $businessDate,
            $closingTime,
            $isOvernight,
            '',
            '',
            $terminalKey
        )['total'];
        $creditSales += computeSalesReportCreditOutstandingForBusinessDay(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernight,
            '',
            '',
            $terminalKey
        );

        $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernight);
        require_once __DIR__ . '/terminal_helper.php';
        $terminalOrders = salesReportTerminalKeySqlSuffix($db, 'o.terminal_mac', $terminalKey);
        try {
            $orderCountStmt = $db->prepare("SELECT COUNT(*) FROM orders o WHERE ({$bdWhereOCreated}){$terminalOrders}");
            bdBindSingleDayParams($orderCountStmt, $businessDate, $nextDay);
            $orderCountStmt->execute();
            $orderCount += (int) $orderCountStmt->fetchColumn();
        } catch (PDOException $e) {
        }
    }

    return [
        'cash_sales' => round($cashSales, 2),
        'eft_sales' => round($eftSales, 2),
        'credit_sales' => round($creditSales, 2),
        'order_count' => $orderCount,
    ];
}

function buildTerminalSalesReportData(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime,
    string $filterTerminalMac = ''
): array {
    require_once __DIR__ . '/terminal_helper.php';
    ensureTerminalSchema($db);

    $normalizedFilter = '';
    if ($filterTerminalMac !== '') {
        $normalized = normalizeMacAddress($filterTerminalMac);
        $normalizedFilter = $normalized ?? $filterTerminalMac;
    }

    $terminalKeys = salesReportDiscoverTerminalKeysForDatetimeRange(
        $db,
        $startDateTime,
        $endDateTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );
    if ($normalizedFilter !== '') {
        $terminalKeys = in_array($normalizedFilter, $terminalKeys, true)
            ? [$normalizedFilter]
            : [$normalizedFilter];
    }

    $terminals = [];
    foreach ($terminalKeys as $terminalKey) {
        $metrics = sumTerminalSalesMetricsForReportDatetimeRange(
            $db,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime,
            $terminalKey
        );
        $cashSales = $metrics['cash_sales'];
        $cardSales = $metrics['eft_sales'];
        $creditTotal = $metrics['credit_sales'];
        $grandTotal = round($cashSales + $cardSales + $creditTotal, 2);
        if ($grandTotal <= 0.005 && $metrics['order_count'] <= 0) {
            continue;
        }

        $displayMac = $terminalKey === '__unknown__' ? null : $terminalKey;
        $terminalName = null;
        if ($displayMac !== null) {
            $row = $db->prepare('SELECT terminal_name FROM terminals WHERE mac_address = ? LIMIT 1');
            $row->execute([$displayMac]);
            $terminalName = $row->fetchColumn() ?: null;
        }

        $terminals[] = [
            'terminal_mac' => $displayMac,
            'terminal_name' => formatTerminalLabel($terminalName, $displayMac),
            'order_count' => $metrics['order_count'],
            'cash_sales' => $cashSales,
            'card_sales' => $cardSales,
            'credit_total' => $creditTotal,
            'grand_total' => $grandTotal,
        ];
    }

    usort($terminals, static fn($a, $b) => $b['grand_total'] <=> $a['grand_total']);

    $storeBreakdown = buildSalesReportDailyBreakdown($db, $startDateTime, $endDateTime, '', '', [
        'use_daily_report_totals' => true,
        'closing_time' => $closingTime,
        'is_overnight' => $isOvernight,
        'opening_time' => $openingTime,
    ]);

    return [
        'terminals' => $terminals,
        'summary' => [
            'total_terminals' => count($terminals),
            'total_cash' => round((float) ($storeBreakdown['totals']['cash_sales'] ?? 0), 2),
            'total_card' => round((float) ($storeBreakdown['totals']['card_sales'] ?? 0), 2),
            'total_credit' => round((float) ($storeBreakdown['totals']['credit_sales'] ?? 0), 2),
            'total_sales' => round(
                (float) ($storeBreakdown['totals']['cash_sales'] ?? 0)
                + (float) ($storeBreakdown['totals']['card_sales'] ?? 0)
                + (float) ($storeBreakdown['totals']['credit_sales'] ?? 0),
                2
            ),
        ],
    ];
}

/**
 * @return array{cash_sales: float, eft_sales: float, credit_sales: float, cash_out: float, order_count: int}
 */
function sumCashierSalesMetricsForReportDatetimeRange(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime,
    string $cashierUsername,
    string $cashierUserId
): array {
    $businessDates = salesReportBusinessDatesOverlappingRange(
        $startDateTime,
        $endDateTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );

    $cashSales = 0.0;
    $eftSales = 0.0;
    $creditSales = 0.0;
    $cashOut = 0.0;
    $orderCount = 0;

    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $clip = salesReportClipWindowForBusinessDate(
            $businessDate,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
        if ($clip === null) {
            continue;
        }
        $txnTotals = sumDailyReportCashAndEftForBusinessDayAndCashier(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernight,
            $cashierUsername,
            $cashierUserId,
            $clip['start'],
            $clip['end']
        );
        $cashSales += $txnTotals['cash'];
        $eftSales += $txnTotals['eft'];

        $creditWhere = 'cs.created_at >= ' . $db->quote($clip['start'])
            . ' AND cs.created_at <= ' . $db->quote($clip['end']);
        $cashierOrders = salesReportCashierSqlSuffix($db, 'cs.cashier_id', $cashierUsername, $cashierUserId);
        try {
            $creditStmt = $db->prepare("
                SELECT COALESCE(SUM(
                    CASE
                        WHEN (total_amount - COALESCE(paid_amount, 0)) > 0.005
                        THEN (total_amount - COALESCE(paid_amount, 0))
                        ELSE 0
                    END
                ), 0)
                FROM credit_sales cs
                WHERE ({$creditWhere}){$cashierOrders}
            ");
            $creditStmt->execute();
            $creditSales += round((float) $creditStmt->fetchColumn(), 2);
        } catch (PDOException $e) {
        }

        $cashOutWhere = 'created_at >= ' . $db->quote($clip['start'])
            . ' AND created_at <= ' . $db->quote($clip['end']);
        $cashierWhere = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
        try {
            $cashOut += sumSalesReportCashOutForCreatedAtWhere($db, $cashOutWhere, $cashierWhere);
        } catch (PDOException $e) {
        }

        $ordersWhere = 'o.created_at >= ' . $db->quote($clip['start'])
            . ' AND o.created_at <= ' . $db->quote($clip['end']);
        $cashierOrdersFilter = salesReportCashierSqlSuffix($db, 'o.cashier_id', $cashierUsername, $cashierUserId);
        try {
            $orderCountStmt = $db->prepare("SELECT COUNT(*) FROM orders o WHERE ({$ordersWhere}){$cashierOrdersFilter}");
            $orderCountStmt->execute();
            $orderCount += (int) $orderCountStmt->fetchColumn();
        } catch (PDOException $e) {
        }
    }

    return [
        'cash_sales' => round($cashSales, 2),
        'eft_sales' => round($eftSales, 2),
        'credit_sales' => round($creditSales, 2),
        'cash_out' => round($cashOut, 2),
        'order_count' => $orderCount,
    ];
}

/**
 * Cashier sales using the same business-day cash / card / credit rules as the store sales report.
 */
function buildCashierSalesReportData(
    PDO $db,
    PDO $userDb,
    string $ordersWhereClause,
    string $creditWhereClause,
    string $creditDetailWhere,
    string $cashierId = '',
    string $cashTransactionsWhereClause = '1=1',
    ?array $salesReportContext = null
): array {
    $useSalesReportTotals = is_array($salesReportContext)
        && !empty($salesReportContext['start_datetime'])
        && !empty($salesReportContext['end_datetime'])
        && isset($salesReportContext['closing_time']);

    $outflowWhere = cashReportOutflowWhereSql('description');
    $cashBackWhere = cashBackDescriptionSql('description');
    $expenseSumSql = "
        SELECT COALESCE(SUM(" . cashWithdrawalsSumExpr() . "), 0)
        FROM cash_transactions
        WHERE {$outflowWhere}
        AND (cashier_id = ? OR CAST(cashier_id AS TEXT) = ?)
        AND ($cashTransactionsWhereClause)
    ";
    $cashBackSumSql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-out'
        AND {$cashBackWhere}
        AND (cashier_id = ? OR CAST(cashier_id AS TEXT) = ?)
        AND ($cashTransactionsWhereClause)
    ";
    $expenseListSql = "
        SELECT id, type, amount, description, created_at
        FROM cash_transactions
        WHERE {$outflowWhere}
        AND (cashier_id = ? OR CAST(cashier_id AS TEXT) = ?)
        AND ($cashTransactionsWhereClause)
        ORDER BY created_at ASC
    ";
    $cashBackListSql = "
        SELECT id, type, amount, description, created_at
        FROM cash_transactions
        WHERE type = 'cash-out'
        AND {$cashBackWhere}
        AND (cashier_id = ? OR CAST(cashier_id AS TEXT) = ?)
        AND ($cashTransactionsWhereClause)
        ORDER BY created_at ASC
    ";

    $cashiersQuery = $userDb->query("SELECT id, username, role FROM users");
    $allCashiers = $cashiersQuery->fetchAll(PDO::FETCH_ASSOC);

    $eftTableExists = false;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn() !== false;
    } catch (PDOException $e) {
    }

    if (!$useSalesReportTotals) {
        if ($eftTableExists) {
            $salesSql = "
                SELECT COUNT(*) as order_count,
                       COALESCE(SUM(o.total), 0) as total_sales,
                       COALESCE(SUM(" . sqlOrderCashPortion('o') . "), 0) as cash_sales,
                       COALESCE(SUM(COALESCE((SELECT SUM(amount) FROM eft_payments WHERE order_id = o.id), 0)), 0) as eft_sales
                FROM orders o
                WHERE (o.cashier_id = ? OR CAST(o.cashier_id AS TEXT) = ?) AND ($ordersWhereClause)
            ";
        } else {
            $salesSql = "
                SELECT COUNT(*) as order_count,
                       COALESCE(SUM(o.total), 0) as total_sales,
                       COALESCE(SUM(o.total), 0) as cash_sales,
                       0 as eft_sales
                FROM orders o
                WHERE (o.cashier_id = ? OR CAST(o.cashier_id AS TEXT) = ?) AND ($ordersWhereClause)
            ";
        }
    }

    $creditOutstandingSql = "
        SELECT COUNT(*) as credit_count,
               COALESCE(SUM(
                   CASE
                       WHEN (total_amount - COALESCE(paid_amount, 0)) > 0.005
                       THEN (total_amount - COALESCE(paid_amount, 0))
                       ELSE 0
                   END
               ), 0) as credit_total
        FROM credit_sales
        WHERE (cashier_id = ? OR CAST(cashier_id AS TEXT) = ?) AND ($creditWhereClause)
    ";

    $cashierSales = [];
    foreach ($allCashiers as $cashier) {
        if ($cashierId && $cashier['username'] != $cashierId) {
            continue;
        }

        $cashBackTotal = 0.0;

        if ($useSalesReportTotals) {
            $metrics = sumCashierSalesMetricsForReportDatetimeRange(
                $db,
                (string) $salesReportContext['start_datetime'],
                (string) $salesReportContext['end_datetime'],
                (string) $salesReportContext['closing_time'],
                (bool) ($salesReportContext['is_overnight'] ?? false),
                $salesReportContext['opening_time'] ?? null,
                $cashier['username'],
                (string) $cashier['id']
            );
            $cashSales = $metrics['cash_sales'];
            $eftSales = $metrics['eft_sales'];
            $creditTotal = $metrics['credit_sales'];
            $tillDeductions = $metrics['cash_out'];
            $orderCount = $metrics['order_count'];
            $totalSales = round($cashSales + $eftSales + $creditTotal, 2);

            $creditQuery = $db->prepare($creditOutstandingSql);
            $creditQuery->execute([$cashier['username'], $cashier['id']]);
            $creditData = $creditQuery->fetch(PDO::FETCH_ASSOC) ?: [];
        } else {
            $salesQuery = $db->prepare($salesSql);
            $salesQuery->execute([$cashier['username'], $cashier['id']]);
            $salesData = $salesQuery->fetch(PDO::FETCH_ASSOC) ?: [];

            $creditQuery = $db->prepare($creditOutstandingSql);
            $creditQuery->execute([$cashier['username'], $cashier['id']]);
            $creditData = $creditQuery->fetch(PDO::FETCH_ASSOC) ?: [];

            $totalSales = round((float) ($salesData['total_sales'] ?? 0), 2);
            $cashSales = round((float) ($salesData['cash_sales'] ?? 0), 2);
            $eftSales = round((float) ($salesData['eft_sales'] ?? 0), 2);
            $creditTotal = round((float) ($creditData['credit_total'] ?? 0), 2);
            $orderCount = (int) ($salesData['order_count'] ?? 0);

            $expenseQuery = $db->prepare($expenseSumSql);
            $expenseQuery->execute([$cashier['username'], $cashier['id']]);
            $expenseTotal = round((float) ($expenseQuery->fetchColumn() ?: 0), 2);

            $cashBackQuery = $db->prepare($cashBackSumSql);
            $cashBackQuery->execute([$cashier['username'], $cashier['id']]);
            $cashBackTotal = round((float) ($cashBackQuery->fetchColumn() ?: 0), 2);
            $tillDeductions = round($expenseTotal + $cashBackTotal, 2);
        }

        $expenseListQuery = $db->prepare($expenseListSql);
        $expenseListQuery->execute([$cashier['username'], $cashier['id']]);
        $expenseItems = $expenseListQuery->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $cashBackListQuery = $db->prepare($cashBackListSql);
        $cashBackListQuery->execute([$cashier['username'], $cashier['id']]);
        $cashBackItems = $cashBackListQuery->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $expenseItems = array_merge($expenseItems, $cashBackItems);

        $salesSubtotal = round($cashSales + $eftSales + $creditTotal, 2);

        $cashierSales[] = [
            'cashier_id' => $cashier['username'],
            'cashier_name' => $cashier['username'],
            'role' => $cashier['role'],
            'order_count' => (int) $orderCount,
            'total_sales' => $totalSales,
            'cash_sales' => $cashSales,
            'eft_sales' => $eftSales,
            'credit_count' => (int) ($creditData['credit_count'] ?? 0),
            'credit_total' => $creditTotal,
            'expense_total' => $tillDeductions,
            'cash_back_total' => $cashBackTotal,
            'expenses' => $expenseItems,
            'net_cash' => round($cashSales - $tillDeductions, 2),
            'gross_total' => $salesSubtotal,
            'grand_total' => round($salesSubtotal - $tillDeductions, 2),
        ];
    }

    usort($cashierSales, static fn($a, $b) => $b['grand_total'] <=> $a['grand_total']);

    $allExpenses = [];
    foreach ($cashierSales as $cashierRow) {
        foreach ($cashierRow['expenses'] as $expense) {
            $allExpenses[] = [
                'id' => $expense['id'],
                'cashier_name' => $cashierRow['cashier_name'],
                'amount' => round(abs((float) ($expense['amount'] ?? 0)), 2),
                'description' => $expense['description'] !== '' ? $expense['description'] : ((($expense['type'] ?? '') === 'refund') ? 'Refund' : 'Expense'),
                'created_at' => $expense['created_at'],
            ];
        }
    }
    usort($allExpenses, static fn($a, $b) => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));

    $totalCash = round(array_sum(array_column($cashierSales, 'cash_sales')), 2);
    $totalEft = round(array_sum(array_column($cashierSales, 'eft_sales')), 2);
    $totalCredit = round(array_sum(array_column($cashierSales, 'credit_total')), 2);
    $totalExpenses = round(array_sum(array_column($cashierSales, 'expense_total')), 2);
    $grossSales = round($totalCash + $totalEft + $totalCredit, 2);

    return [
        'cashiers' => $cashierSales,
        'expenses' => $allExpenses,
        'order_transactions' => [],
        'credit_transactions' => [],
        'summary' => [
            'total_cashiers' => count(array_filter(
                $cashierSales,
                static fn(array $row): bool => ($row['grand_total'] ?? 0) > 0 || ($row['expense_total'] ?? 0) > 0
            )),
            'total_cash' => $totalCash,
            'total_eft' => $totalEft,
            'total_credit' => $totalCredit,
            'total_expenses' => $totalExpenses,
            'gross_sales' => $grossSales,
            'net_cash_expected' => round($totalCash - $totalExpenses, 2),
            'total_sales' => round($grossSales - $totalExpenses, 2),
            'cashier_label' => $cashierId !== '' ? $cashierId : 'All cashiers',
        ],
    ];
}

function salesReportAnnotateOrder(array &$order, array $itemRows): void
{
    $gratuity = round((float) ($order['gratuity_amount'] ?? 0), 2);
    $order['gratuity_amount'] = $gratuity;
    $order['items_subtotal'] = round(array_sum(array_map(static fn($r) => (float) ($r['price'] ?? 0), $itemRows)), 2);
    $order['order_type'] = 'sale';

    if ($gratuity > 0) {
        $order['items'][] = [
            'product_name' => 'Gratuity',
            'quantity' => 1,
            'price' => $gratuity,
        ];
    }
}

function salesReportIsCashBackOrder(PDO $db, int $orderId): bool
{
    if ($orderId <= 0) {
        return false;
    }
    $stmt = $db->prepare("
        SELECT 1
        FROM orders o
        WHERE o.id = ?
          AND NOT EXISTS (SELECT 1 FROM order_items oi WHERE oi.order_id = o.id)
          AND EXISTS (
              SELECT 1 FROM eft_payments ep
              WHERE ep.order_id = o.id
                AND LOWER(COALESCE(ep.transaction_ref, '')) LIKE '%cash back%'
          )
        LIMIT 1
    ");
    $stmt->execute([$orderId]);
    return (bool) $stmt->fetchColumn();
}

function ensure_orders_gratuity_columns_for_sales_report(PDO $db): void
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
