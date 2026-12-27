<?php

declare(strict_types=1);

require_once __DIR__ . '/business_day_helper.php';
require_once __DIR__ . '/cash_transactions_totals_helper.php';
require_once __DIR__ . '/credit_report_rows_helper.php';
require_once __DIR__ . '/invoice_transactions_helper.php';
require_once __DIR__ . '/medical_aid_transactions_helper.php';
require_once __DIR__ . '/tips_report_helper.php';
require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
require_once __DIR__ . '/ensure_eft_payments_source_schema.php';

if (!function_exists('reportsTxnCategory')) {
    /** Same categories as admin/reports.php summary filter (updateSummaryCards). */
    function reportsTxnCategory(array $row): string
    {
        $st = strtolower((string) ($row['sale_type'] ?? ''));
        $ps = strtolower((string) ($row['payment_status'] ?? ''));

        if (($st === 'credit' && $ps === 'unpaid') || $st === 'medical_aid_unpaid' || $ps === 'partial') {
            return 'unpaid';
        }
        if ($st === 'cash_in' || $st === 'tip_cash') {
            return 'cash';
        }
        if ($st === 'tip_eft') {
            return 'eft';
        }
        if ($st === 'exchange') {
            return reportsExchangeTxnCategory();
        }
        if ($st === 'cash_back' && cashBackRowIsEftWallet($row)) {
            return 'eft_cash_back';
        }
        if ($st === 'expense' || $st === 'refund' || $st === 'cash_back') {
            return 'expense';
        }
        $products = (string) ($row['products'] ?? '');
        if (stripos($products, 'Refund for Order #') !== false) {
            return 'expense';
        }
        if ($st === 'eft' || $ps === 'eft' || $st === 'invoice_eft' || $ps === 'paid_mixed' || $st === 'mixed') {
            return 'eft';
        }
        if (strpos($st, 'eft') !== false) {
            return 'eft';
        }

        return 'cash';
    }
}

/**
 * POS order EFT income rows for daily breakdown unions (business date from ep.payment_date).
 */
function sqlDailyReportBreakdownPosEftIncomeRows(string $bdCaseEpPayment): string
{
    $orderEftOnly = sqlEftPaymentIsOrder('ep');
    $excludeCashBack = sqlExcludeEftCashBackMirrorRows('ep');

    return "
        SELECT
            {$bdCaseEpPayment} AS business_date,
            ep.amount AS amount,
            'eft' AS source,
            'income' AS transaction_type
        FROM eft_payments ep
        INNER JOIN orders o ON o.id = ep.order_id
        WHERE {$orderEftOnly} AND {$excludeCashBack}
    ";
}

/**
 * Daily Report POS order rows: cash by order created_at; EFT by eft_payments.payment_date (matches summary cards / cash-up).
 *
 * @return list<array<string, mixed>>
 */
function fetchDailyReportOrderRows(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    ensureEftPaymentsSourceSchema($db);

    $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWhereEpPayment = bdSingleDayWhereSql('ep.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $orderEftOnly = sqlEftPaymentIsOrder('ep');
    $excludeCashBack = sqlExcludeEftCashBackMirrorRows('ep');
    $orderCashFromEftSumSql = sqlOrderCashPortionFromEftSum('o.total', 'os.eft_sum');

    $ordersQuery = $db->prepare("
        WITH order_sums AS (
            SELECT order_id, SUM(amount) AS eft_sum, MIN(wallet_provider) AS provider_name
            FROM eft_payments
            WHERE COALESCE(source, 'order') = 'order'
            GROUP BY order_id
        ), order_products AS (
            SELECT oi.order_id, GROUP_CONCAT(oi.product_name || ' (x' || oi.quantity || ')', ', ') AS products
            FROM order_items oi
            GROUP BY oi.order_id
        ), order_tab_info AS (
            SELECT
                tp.order_id,
                t.tab_name,
                MIN(tp.cashier_id) as tab_cashier_id,
                COALESCE(SUM(tp.tip_amount), 0) as tips
            FROM tab_payments tp
            JOIN tabs t ON tp.tab_id = t.id
            GROUP BY tp.order_id, t.tab_name
        ), order_laybye AS (
            SELECT lp.order_id, lp.laybye_id, lp.payment_kind AS laybye_payment_kind,
                   la.reference AS laybye_reference, cr.name AS laybye_creditor_name
            FROM laybye_payments lp
            INNER JOIN laybye_accounts la ON la.id = lp.laybye_id
            LEFT JOIN creditors cr ON cr.id = la.creditor_id
        ), order_splits AS (
            SELECT o.id, o.total, o.created_at, o.cashier_id, o.terminal_name, o.terminal_mac, op.products, os.eft_sum, os.provider_name,
                   {$orderCashFromEftSumSql} AS cash_amount,
                   MAX(COALESCE(os.eft_sum,0), 0) AS eft_amount,
                   COALESCE(oti.tab_name, NULLIF(TRIM(o.tab_name), '')) AS tab_name,
                   COALESCE(oti.tab_cashier_id, NULLIF(TRIM(o.tab_cashier_id), '')) AS tab_cashier_id,
                   COALESCE(oti.tips, 0) as tips,
                   COALESCE(o.gratuity_amount, 0) AS gratuity_amount,
                   MAX(olb.laybye_id) AS laybye_id, MAX(olb.laybye_reference) AS laybye_reference,
                   MAX(olb.laybye_payment_kind) AS laybye_payment_kind, MAX(olb.laybye_creditor_name) AS laybye_creditor_name
            FROM orders o
            LEFT JOIN order_sums os ON os.order_id = o.id
            LEFT JOIN order_products op ON op.order_id = o.id
            LEFT JOIN order_tab_info oti ON oti.order_id = o.id
            LEFT JOIN order_laybye olb ON olb.order_id = o.id
            WHERE ($bdWhereOCreated)
            GROUP BY o.id
        ), day_eft AS (
            SELECT
                ep.order_id,
                SUM(ep.amount) AS eft_day_amount,
                MIN(ep.wallet_provider) AS provider_name,
                MAX(ep.payment_date) AS payment_date
            FROM eft_payments ep
            WHERE ($bdWhereEpPayment) AND {$orderEftOnly} AND {$excludeCashBack}
            GROUP BY ep.order_id
        ), eft_splits AS (
            SELECT o.id, o.total, de.payment_date AS created_at, de.payment_date AS payment_date,
                   o.cashier_id, o.terminal_name, o.terminal_mac, op.products,
                   COALESCE(os.eft_sum, 0) AS order_eft_sum, de.provider_name,
                   {$orderCashFromEftSumSql} AS cash_amount,
                   de.eft_day_amount AS eft_amount,
                   COALESCE(oti.tab_name, NULLIF(TRIM(o.tab_name), '')) AS tab_name,
                   COALESCE(oti.tab_cashier_id, NULLIF(TRIM(o.tab_cashier_id), '')) AS tab_cashier_id,
                   COALESCE(oti.tips, 0) as tips,
                   COALESCE(o.gratuity_amount, 0) AS gratuity_amount,
                   MAX(olb.laybye_id) AS laybye_id, MAX(olb.laybye_reference) AS laybye_reference,
                   MAX(olb.laybye_payment_kind) AS laybye_payment_kind, MAX(olb.laybye_creditor_name) AS laybye_creditor_name
            FROM day_eft de
            INNER JOIN orders o ON o.id = de.order_id
            LEFT JOIN order_sums os ON os.order_id = o.id
            LEFT JOIN order_products op ON op.order_id = o.id
            LEFT JOIN order_tab_info oti ON oti.order_id = o.id
            LEFT JOIN order_laybye olb ON olb.order_id = o.id
            GROUP BY o.id
        )
        SELECT id, cash_amount AS total, tips, created_at, products, 'cash' AS sale_type, 'paid' AS payment_status, NULL AS provider_name, NULL AS creditor_name, cashier_id, tab_name, tab_cashier_id,
               laybye_id, laybye_reference, laybye_payment_kind, laybye_creditor_name, terminal_name, terminal_mac, gratuity_amount,
               NULL AS payment_date,
               CASE WHEN cash_amount > 0.009 AND eft_amount > 0.009 THEN 1 ELSE 0 END AS is_mixed
        FROM order_splits
        WHERE cash_amount > 0
        UNION ALL
        SELECT id, eft_amount AS total, tips, created_at,
               CASE WHEN COALESCE(TRIM(products), '') = '' AND COALESCE(TRIM(provider_name), '') != ''
                   THEN 'via ' || provider_name ELSE products END AS products,
               'eft' AS sale_type, 'paid' AS payment_status, provider_name, NULL AS creditor_name, cashier_id, tab_name, tab_cashier_id,
               laybye_id, laybye_reference, laybye_payment_kind, laybye_creditor_name, terminal_name, terminal_mac, gratuity_amount,
               payment_date,
               CASE WHEN cash_amount > 0.009 AND order_eft_sum > 0.009 THEN 1 ELSE 0 END AS is_mixed
        FROM eft_splits
        WHERE eft_amount > 0
        ORDER BY created_at DESC
    ");
    $ordersQuery->bindParam(':selectedDate', $selectedDate);
    $ordersQuery->bindParam(':nextDay', $nextDay);
    $ordersQuery->execute();
    $ordersResult = $ordersQuery->fetchAll(PDO::FETCH_ASSOC) ?: [];
    reportsAnnotateExchangeOnOrderRows($db, $ordersResult);

    return $ordersResult;
}

/**
 * All transaction rows shown on admin Daily Report for one business day (same SQL merges as reports.php).
 *
 * @return list<array<string, mixed>>
 */
function fetchDailyReportSalesDataForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    $bdWhereCsCreated = bdSingleDayWhereSql('cs.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWherePayment = bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWhereEpPayment = bdSingleDayWhereSql('ep.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);

    $ordersResult = fetchDailyReportOrderRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);

    $creditResult = fetchCreditSaleReportRows(
        $db,
        $bdWhereCsCreated,
        $bdWherePayment,
        $bdWhereEpPayment,
        $selectedDate,
        $nextDay
    );
    $invoicePaymentRows = fetchInvoicePaymentReportRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $medicalAidSaleRows = fetchMedicalAidSaleReportRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $medicalAidPaymentRows = fetchMedicalAidPaymentReportRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $expenseRows = fetchExpenseReportRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $cashBackRows = fetchCashBackReportRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $cashInRows = fetchCashInReportRows($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $dailyTipReport = fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $tipRows = $dailyTipReport['rows'] ?? [];

    return array_merge(
        $ordersResult,
        $creditResult,
        $invoicePaymentRows,
        $medicalAidSaleRows,
        $medicalAidPaymentRows,
        $cashInRows,
        $expenseRows,
        $cashBackRows,
        $tipRows
    );
}

/**
 * Distinct cashier_id values from Daily Report row set (admin/reports.php filter dropdown).
 *
 * @param list<array<string, mixed>> $salesData
 * @return list<string>
 */
function reportsDistinctCashiersFromSalesData(array $salesData): array
{
    $reportCashiers = [];
    foreach ($salesData as $row) {
        $cashierName = trim((string) ($row['cashier_id'] ?? ''));
        if ($cashierName !== '' && !in_array($cashierName, $reportCashiers, true)) {
            $reportCashiers[] = $cashierName;
        }
    }
    sort($reportCashiers, SORT_NATURAL | SORT_FLAG_CASE);

    return $reportCashiers;
}

/**
 * Cashiers with activity on Daily Report for one or more store business dates.
 *
 * @param list<string> $businessDates
 * @return list<string>
 */
function fetchDailyReportDistinctCashiersForBusinessDates(
    PDO $db,
    array $businessDates,
    string $closingTime,
    bool $isAfterMidnight
): array {
    $union = [];
    foreach ($businessDates as $rawDate) {
        $selectedDate = trim((string) $rawDate);
        if ($selectedDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
            continue;
        }
        $nextDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
        $rows = fetchDailyReportSalesDataForBusinessDay($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
        foreach (reportsDistinctCashiersFromSalesData($rows) as $cashierName) {
            if (!in_array($cashierName, $union, true)) {
                $union[] = $cashierName;
            }
        }
    }
    sort($union, SORT_NATURAL | SORT_FLAG_CASE);

    return $union;
}

/**
 * Cash / EFT inflows for sales reports (sum of daily-report transaction rows).
 *
 * Counts cash and EFT inflow rows only — expense/refund/cash_back outflows are omitted here
 * because sales reports list them under Cash Out (avoid double-subtracting expenses).
 *
 * @return array{cash: float, eft: float}
 */
function sumDailyReportCashAndEftForBusinessDayAndCashier(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = '',
    ?string $clipStartDateTime = null,
    ?string $clipEndDateTime = null
): array {
    $rows = fetchDailyReportSalesDataForBusinessDay($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);

    $cash = 0.0;
    $eft = 0.0;
    $filterCashier = trim($cashierUsername) !== '' || trim($cashierUserId) !== '';
    $clipStart = $clipStartDateTime !== null && $clipStartDateTime !== '' ? $clipStartDateTime : null;
    $clipEnd = $clipEndDateTime !== null && $clipEndDateTime !== '' ? $clipEndDateTime : null;

    foreach ($rows as $row) {
        if ($filterCashier && !salesReportCashierRowMatches((string) ($row['cashier_id'] ?? ''), $cashierUsername, $cashierUserId)) {
            continue;
        }
        $rowTs = trim((string) ($row['payment_date'] ?? ''));
        if ($rowTs === '') {
            $rowTs = trim((string) ($row['created_at'] ?? ''));
        }
        if ($rowTs !== '' && $clipStart !== null && $rowTs < $clipStart) {
            continue;
        }
        if ($rowTs !== '' && $clipEnd !== null && $rowTs > $clipEnd) {
            continue;
        }
        $category = reportsTxnCategory($row);
        if ($category === 'exchange' || $category === 'eft_cash_back') {
            continue;
        }
        $amount = reportsDisplayTotal($row);
        if ($category === 'cash') {
            $cash += $amount;
        } elseif ($category === 'eft') {
            $eft += $amount;
        }
    }

    return [
        'cash' => round($cash, 2),
        'eft' => round($eft, 2),
    ];
}
