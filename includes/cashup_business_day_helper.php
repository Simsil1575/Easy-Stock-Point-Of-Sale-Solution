<?php
/**
 * Align cash-up API totals with business-day reporting (cash.php / daily reports).
 */
declare(strict_types=1);

require_once __DIR__ . '/../business_day_helper.php';
require_once __DIR__ . '/../cash_transactions_totals_helper.php';
require_once __DIR__ . '/../invoice_transactions_helper.php';
require_once __DIR__ . '/report_datetime_filter.php';

/** Cashier logout Z-report: always use full business day, not first/last sale times. */
function cashupNormalizeVarianceRequestTimes(array $input, string $startDate, string $endDate, string &$startTime, string &$endTime): void
{
    if (empty($input['record_cashup_variance']) || $startDate !== $endDate) {
        return;
    }
    $startTime = '00:00';
    $endTime = '23:59';
}

/**
 * If end is not after start (common when latest sale is after midnight), roll end date forward.
 */
function cashupNormalizeEndAfterStart(string $startDate, string $startTime, string &$endDate, string &$endTime): void
{
    $startTime = substr(trim($startTime), 0, 5);
    $endTime = substr(trim($endTime), 0, 5);
    if ($startDate === '' || $endDate === '' || $startTime === '' || $endTime === '') {
        return;
    }

    $startTs = strtotime($startDate . ' ' . $startTime . ':00');
    $endTs = strtotime($endDate . ' ' . $endTime . ':59');
    if ($startTs === false || $endTs === false) {
        return;
    }

    while ($endTs <= $startTs) {
        $endDate = date('Y-m-d', strtotime($endDate . ' +1 day'));
        $endTs = strtotime($endDate . ' ' . $endTime . ':59');
    }
}

/**
 * Apply store-wide business-day cash + EFT to cash-up payload variables (mutates by reference).
 */
function cashupSyncStoreBusinessDayTotals(
    PDO $db,
    string $businessDate,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $cashierId,
    ?int $cashierNumericId,
    string &$startDatetime,
    string &$endDatetime,
    &$cashInTill,
    &$cashSalesExpected,
    &$cardSalesExpected,
    &$totalEftSales,
    &$totalCashIn,
    &$totalCashOut,
    &$totalCashSales,
    &$creditCashPayments
): void {
    $cashInTill = (float) ($cashInTill ?? 0);
    $cashSalesExpected = (float) ($cashSalesExpected ?? 0);
    $cardSalesExpected = (float) ($cardSalesExpected ?? 0);
    $totalEftSales = (float) ($totalEftSales ?? 0);
    $totalCashIn = (float) ($totalCashIn ?? 0);
    $totalCashOut = (float) ($totalCashOut ?? 0);
    $totalCashSales = (float) ($totalCashSales ?? 0);
    $creditCashPayments = (float) ($creditCashPayments ?? 0);
    $bdHours = bdLoadBusinessHoursContext();
    $range = bdCashupDatetimeRangeForDate(
        $businessDate,
        $closingTime,
        $isOvernightClosing,
        $bdHours['opening_time'] ?? null
    );
    $startDatetime = $range['start_datetime'];
    $endDatetime = $range['end_datetime'];

    $storeTill = computeCashAvailableInTillForBusinessDay($db, $businessDate, $closingTime, $isOvernightClosing);
    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    $reportsCash = computeDailyReportCashSalesDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing);
    $reportsEft = computeDailyReportEftPaymentsDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing);

    $cashInTill = (float) $storeTill['total'];
    $cashSalesExpected = $reportsCash;
    $totalCashIn = (float) $storeTill['cash_in'];
    $totalCashOut = (float) $storeTill['cash_out'];
    $creditCashPayments = (float) $storeTill['credit_payments'];

    $invoiceCash = sumInvoiceCashPaymentsInRange(
        $db,
        $startDatetime,
        $endDatetime,
        ($cashierId === null || $cashierId === '' || $cashierId === 'all') ? null : $cashierId,
        $cashierNumericId
    );
    $totalCashSales = (float) $storeTill['cash_sales'] + (float) $invoiceCash;

    $cardSalesExpected = $reportsEft;
    $totalEftSales = $reportsEft;
}

/**
 * Store-wide expected cash + EFT for one business date (matches admin/reports.php summary cards).
 *
 * @return array{cash_sales_expected: float, card_sales_expected: float, cash_in_till: float}
 */
function cashupDailyReportExpectedTotals(
    PDO $db,
    string $businessDate,
    string $closingTime,
    bool $isOvernightClosing
): array {
    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    $till = computeCashAvailableInTillForBusinessDay($db, $businessDate, $closingTime, $isOvernightClosing);

    return [
        'cash_sales_expected' => computeDailyReportCashSalesDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing),
        'card_sales_expected' => computeDailyReportEftPaymentsDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing),
        'cash_in_till' => (float) ($till['total'] ?? 0),
    ];
}

/** Unpaid Credit card on admin/reports.php for one business date. */
function cashupDailyReportUnpaidCredit(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): float {
    $bdWhereCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $q = $db->prepare("
        SELECT COALESCE(SUM(CASE
            WHEN payment_status = 'unpaid' THEN total_amount - paid_amount
            WHEN payment_status = 'partial' THEN total_amount - paid_amount
            ELSE 0
        END), 0)
        FROM credit_sales
        WHERE ({$bdWhereCreated})
    ");
    bdBindSingleDayParams($q, $selectedDate, $nextDay);
    $q->execute();

    return round((float) ($q->fetchColumn() ?: 0), 2);
}

/** Unpaid Credit for one business date and one cashier (matches Daily Report cashier filter on credit rows). */
function cashupDailyReportUnpaidCreditForCashier(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername,
    string $cashierUserId
): float {
    require_once __DIR__ . '/sales_report_cashier_filter.php';

    $bdWhereCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $q = $db->prepare("
        SELECT COALESCE(SUM(CASE
            WHEN payment_status = 'unpaid' THEN total_amount - paid_amount
            WHEN payment_status = 'partial' THEN total_amount - paid_amount
            ELSE 0
        END), 0)
        FROM credit_sales
        WHERE ({$bdWhereCreated}){$cashierSql}
    ");
    bdBindSingleDayParams($q, $selectedDate, $nextDay);
    $q->execute();

    return round((float) ($q->fetchColumn() ?: 0), 2);
}

/**
 * @param list<string> $businessDates
 */
function cashupSumDailyReportUnpaidCreditForDates(
    PDO $db,
    array $businessDates,
    string $closingTime,
    bool $isOvernightClosing,
    bool $isAllStaff,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    $businessDates = array_values(array_unique(array_filter(array_map('strval', $businessDates))));
    sort($businessDates);

    $total = 0.0;
    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        if ($isAllStaff || ($cashierUsername === '' && $cashierUserId === '')) {
            $total += cashupDailyReportUnpaidCredit($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing);
        } else {
            $total += cashupDailyReportUnpaidCreditForCashier(
                $db,
                $businessDate,
                $nextDay,
                $closingTime,
                $isOvernightClosing,
                $cashierUsername,
                $cashierUserId
            );
        }
    }

    return round($total, 2);
}

/**
 * Align cash-up payload with admin Daily Report summary cards (store-wide).
 *
 * @return array{daily_report_cash_sales: float, daily_report_eft_payments: float, daily_report_unpaid_credit: float, daily_report_total_revenue: float, store_business_date: string}
 */
function cashupApplyAdminDailyReportTotals(
    PDO $db,
    string $businessDate,
    string $closingTime,
    bool $isOvernight,
    bool $mutatePayload,
    &$cashSalesExpected,
    &$cardSalesExpected,
    &$totalEftSales,
    &$cashInTill,
    &$unpaidCreditSales
): array {
    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    $expected = cashupDailyReportExpectedTotals($db, $businessDate, $closingTime, $isOvernight);
    $unpaid = cashupDailyReportUnpaidCredit($db, $businessDate, $nextDay, $closingTime, $isOvernight);
    $revenue = round($expected['cash_sales_expected'] + $expected['card_sales_expected'] + $unpaid, 2);

    if ($mutatePayload) {
        $cashSalesExpected = $expected['cash_sales_expected'];
        $cardSalesExpected = $expected['card_sales_expected'];
        $totalEftSales = $expected['card_sales_expected'];
        $cashInTill = $expected['cash_in_till'];
        $unpaidCreditSales = $unpaid;
    }

    return [
        'daily_report_cash_sales' => $expected['cash_sales_expected'],
        'daily_report_eft_payments' => $expected['card_sales_expected'],
        'daily_report_unpaid_credit' => $unpaid,
        'daily_report_total_revenue' => $revenue,
        'store_business_date' => $businessDate,
    ];
}

/**
 * Sum admin/reports.php Cash Sales + EFT cards for one or more labeled business dates (store-wide).
 *
 * @param list<string> $businessDates
 * @return array{cash: float, eft: float}
 */
function cashupSumAdminDailyReportCardsForDates(
    PDO $db,
    array $businessDates,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): array {
    $businessDates = array_values(array_unique(array_filter(array_map('strval', $businessDates))));
    sort($businessDates);

    $cash = 0.0;
    $eft = 0.0;
    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $cash += computeDailyReportCashSalesDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing, $openingTime);
        $eft += computeDailyReportEftPaymentsDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernightClosing);
    }

    return [
        'cash' => round($cash, 2),
        'eft' => round($eft, 2),
    ];
}

/**
 * Sum Daily Report cash + EFT cards for one cashier across business dates (same as admin/reports.php filter).
 *
 * @param list<string> $businessDates
 * @return array{cash: float, eft: float}
 */
function cashupSumDailyReportCardsForCashierForDates(
    PDO $db,
    array $businessDates,
    string $closingTime,
    bool $isOvernightClosing,
    string $cashierUsername,
    string $cashierUserId
): array {
    require_once dirname(__DIR__) . '/cash_transactions_totals_helper.php';

    $businessDates = array_values(array_unique(array_filter(array_map('strval', $businessDates))));
    sort($businessDates);

    $cash = 0.0;
    $eft = 0.0;
    foreach ($businessDates as $businessDate) {
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $cash += computeDailyReportCashSalesDisplayForCashier(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernightClosing,
            $cashierUsername,
            $cashierUserId
        );
        $eft += computeDailyReportEftPaymentsDisplayForCashier(
            $db,
            $businessDate,
            $nextDay,
            $closingTime,
            $isOvernightClosing,
            $cashierUsername,
            $cashierUserId
        );
    }

    return [
        'cash' => round($cash, 2),
        'eft' => round($eft, 2),
    ];
}

/**
 * @return list<string>
 */
function cashupResolveReportBusinessDatesForExpectedAmounts(
    array $reportBusinessDates,
    string $startDatetime,
    string $endDatetime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime
): array {
    $datesForCards = [];
    foreach ($reportBusinessDates as $d) {
        $d = trim((string) $d);
        if ($d !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            $datesForCards[] = $d;
        }
    }
    if ($datesForCards === []) {
        [$startDate, $startTime] = array_pad(explode(' ', $startDatetime, 2), 2, '00:00:00');
        [$endDate, $endTime] = array_pad(explode(' ', $endDatetime, 2), 2, '23:59:59');
        $startTime = substr(trim($startTime), 0, 5);
        $endTime = substr(trim($endTime), 0, 5);
        $datesForCards = bdCashupBusinessDatesFromUiWindow(
            $startDate,
            $startTime,
            $endDate,
            $endTime,
            $closingTime,
            $isOvernight,
            $openingTime
        );
    }

    return $datesForCards;
}

/**
 * Replace cash-up expected cash and EFT with the Daily Report summary-card formula
 * for the same datetime window (store-wide, or one cashier).
 *
 * When store-wide and report business dates are provided (or the range is one store business day),
 * uses the same per-day functions as admin/reports.php — not raw created_at windows.
 *
 * @param list<string> $reportBusinessDates
 * @param bool $requireDailyReportFormula When true, never use the legacy datetime-range fallback (cash-up UI).
 * @param string|null $fallbackBusinessDate Used when no dates could be resolved but strict mode is on.
 * @param float|null $unpaidCreditSales When provided, set from the same business-day unpaid credit formula as Daily Report.
 * @return bool True when cash/EFT expected came from Daily Report business-day functions (not datetime fallback).
 */
function cashupApplyDailyReportExpectedAmounts(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $selectedCashier,
    ?int $selectedCashierNumericId,
    string $selectedCashierName,
    &$cashSalesExpected,
    &$cardSalesExpected,
    &$totalEftSales,
    ?string $infoDbPath = null,
    array $reportBusinessDates = [],
    bool $requireDailyReportFormula = false,
    ?string $fallbackBusinessDate = null,
    ?float &$unpaidCreditSales = null
): bool {
    $cashierUsername = '';
    $cashierUserId = '';
    $cashierNumericId = null;

    $isAllStaff = $selectedCashier === '' || strcasecmp($selectedCashier, 'all') === 0;
    if (!$isAllStaff) {
        if (is_numeric($selectedCashier)) {
            $cashierNumericId = (int) $selectedCashier;
            $cashierUserId = (string) $cashierNumericId;
            $nameIsUsername = $selectedCashierName !== ''
                && strcasecmp($selectedCashierName, 'All Staff') !== 0
                && $selectedCashierName !== (string) $selectedCashier;
            if ($nameIsUsername) {
                $cashierUsername = $selectedCashierName;
            }
        } else {
            $cashierUsername = $selectedCashier;
            if ($selectedCashierNumericId !== null) {
                $cashierNumericId = $selectedCashierNumericId;
                $cashierUserId = (string) $selectedCashierNumericId;
            }
        }
    }

    $infoDbPath = $infoDbPath ?? dirname(__DIR__) . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);
    $closingTime = $bd['closing_time'];
    $isOvernight = (bool) $bd['is_after_midnight'];
    $openingTime = $bd['opening_time'] ?? null;

    $datesForCards = cashupResolveReportBusinessDatesForExpectedAmounts(
        $reportBusinessDates,
        $startDatetime,
        $endDatetime,
        $closingTime,
        $isOvernight,
        $openingTime
    );

    if ($datesForCards === [] && $requireDailyReportFormula) {
        $fallback = trim((string) ($fallbackBusinessDate ?? ''));
        if ($fallback !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fallback)) {
            $datesForCards = [$fallback];
        } else {
            $default = bdDefaultSelectedDate($closingTime, $isOvernight, $openingTime);
            if ($default !== '') {
                $datesForCards = [$default];
            }
        }
    }

    if ($datesForCards !== []) {
        if ($isAllStaff) {
            $sums = cashupSumAdminDailyReportCardsForDates($db, $datesForCards, $closingTime, $isOvernight, $openingTime);
        } else {
            if ($cashierUsername === '' && $selectedCashierName !== '' && strcasecmp($selectedCashierName, 'All Staff') !== 0) {
                $cashierUsername = $selectedCashierName;
            }
            $sums = cashupSumDailyReportCardsForCashierForDates(
                $db,
                $datesForCards,
                $closingTime,
                $isOvernight,
                $cashierUsername,
                $cashierUserId
            );
        }
        $cashSalesExpected = $sums['cash'];
        $cardSalesExpected = $sums['eft'];
        $totalEftSales = $sums['eft'];

        if ($unpaidCreditSales !== null) {
            $unpaidCreditSales = cashupSumDailyReportUnpaidCreditForDates(
                $db,
                $datesForCards,
                $closingTime,
                $isOvernight,
                $isAllStaff,
                $cashierUsername,
                $cashierUserId
            );
        }

        return true;
    }

    if ($requireDailyReportFormula) {
        return false;
    }

    $cashSalesExpected = computeDailyReportCashSalesDisplayInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $cashierUsername,
        $cashierUserId,
        $cashierNumericId,
        $infoDbPath
    );
    $cardSalesExpected = computeDailyReportEftPaymentsDisplayInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $cashierUsername,
        $cashierUserId,
        $cashierNumericId,
        $infoDbPath
    );
    $totalEftSales = $cardSalesExpected;

    return false;
}

function cashupShouldApplyBusinessDayPrint(array $orderData): bool
{
    if (!empty($orderData['use_custom_cashup_range'])) {
        return false;
    }
    if (!empty($orderData['use_saved_cashup_snapshot']) || !empty($orderData['from_saved_cashup_record'])) {
        return false;
    }
    if (!empty($orderData['record_cashup_variance'])) {
        return true;
    }
    if (!empty($orderData['is_cashup_report'])) {
        // print_only payloads already carry final figures (reprint / cashier Z-report).
        if (!empty($orderData['print_only'])) {
            return false;
        }

        return true;
    }

    $startDate = (string) ($orderData['start_date'] ?? $orderData['date'] ?? '');
    $endDate = (string) ($orderData['end_date'] ?? $orderData['date'] ?? '');
    $startTime = (string) ($orderData['start_time'] ?? '00:00');
    $endTime = (string) ($orderData['end_time'] ?? '23:59');
    if ($startDate === '' || $endDate === '') {
        return true;
    }

    $isSingleFullDay = bdCashupIsSingleFullDay($startDate, $endDate, $startTime, $endTime);
    $isFullCalendarDayRange = bdCashupIsFullCalendarDayRange($startDate, $endDate, $startTime, $endTime);

    $infoPath = dirname(__DIR__) . '/info.db';
    $bdCtx = bdLoadBusinessHoursContext($infoPath);

    return bdCashupShouldUseBusinessDayTotals(
        $orderData,
        $isSingleFullDay,
        $isFullCalendarDayRange,
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $bdCtx['closing_time'],
        (bool) $bdCtx['is_after_midnight'],
        $bdCtx['opening_time']
    );
}

/**
 * Business date for store-wide totals when the payload period matches one business day.
 * Avoids using calendar end_date (often the morning after midnight) as the business label.
 */
function cashupResolveBusinessDateFromPayload(array $orderData, ?string $infoDbPath = null): string
{
    $infoDbPath = $infoDbPath ?? dirname(__DIR__) . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);

    $startDate = trim((string) ($orderData['start_date'] ?? ''));
    $endDate = trim((string) ($orderData['end_date'] ?? ''));
    $startTime = trim((string) ($orderData['start_time'] ?? '00:00'));
    $endTime = trim((string) ($orderData['end_time'] ?? '23:59'));

    if ($startDate !== '' && $endDate !== '') {
        $matched = bdCashupBusinessDateForMatchingRange(
            $startDate,
            $startTime,
            $endDate,
            $endTime,
            $bd['closing_time'],
            (bool) $bd['is_after_midnight'],
            $bd['opening_time']
        );
        if ($matched !== null) {
            return $matched;
        }
    }

    return (string) ($orderData['date'] ?? $orderData['end_date'] ?? $orderData['start_date'] ?? date('Y-m-d'));
}

/**
 * Recompute Z-report / receipt amounts for one business date (store-wide, matches get_cashup_data + daily reports).
 *
 * Preserves user-entered cash_on_hand, optional eft_on_hand, and explicit period; recalculates expected totals.
 */
function cashupMergeBusinessDayPrintPayload(array $orderData, PDO $posDb, ?string $infoDbPath = null): array
{
    require_once __DIR__ . '/cashup_eft_sync.php';

    $explicitPeriod = cashupExtractExplicitPeriodLabel($orderData);

    $infoDbPath = $infoDbPath ?? dirname(__DIR__) . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);
    $closing = $bd['closing_time'];
    $overnight = (bool) $bd['is_after_midnight'];
    $businessDate = cashupResolveBusinessDateFromPayload($orderData, $infoDbPath);
    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    $opening = $bd['opening_time'];
    $range = bdCashupDatetimeRangeForDate($businessDate, $closing, $overnight, $opening);
    $bdSql = bdReportSqlFragments($closing, $overnight, $opening);

    $till = computeCashAvailableInTillForBusinessDay($posDb, $businessDate, $closing, $overnight);
    $reportsExpected = cashupDailyReportExpectedTotals($posDb, $businessDate, $closing, $overnight);
    $invoiceCash = sumInvoiceCashPaymentsInRange($posDb, $range['start_datetime'], $range['end_datetime'], null, null);

    $orderCash = (float) $till['cash_sales'] + (float) $invoiceCash;
    $creditCash = (float) $till['credit_payments'];
    $totalCashSalesOrders = $orderCash + $creditCash;
    $cashSalesExpected = (float) $reportsExpected['cash_sales_expected'];
    $cashInTill = (float) $reportsExpected['cash_in_till'];
    $cardSalesExpected = (float) $reportsExpected['card_sales_expected'];

    $cashOnHand = (float) ($orderData['cash_on_hand'] ?? $cashInTill);
    $eftOnHandInput = array_key_exists('eft_on_hand', $orderData) ? (float) $orderData['eft_on_hand'] : null;
    $eftAligned = cashupAlignEftOnHandToExpected($cardSalesExpected, $eftOnHandInput);

    $expenses = sumExpenseReportTotal($posDb, $businessDate, $nextDay, $closing, $overnight);

    $tips = 0.0;
    try {
        if ($posDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tips'")->fetchColumn()) {
            $tipsStmt = $posDb->prepare("
                SELECT COALESCE(SUM(amount), 0) FROM tips WHERE ({$bdSql['where_created']})
            ");
            bdBindSingleDayParams($tipsStmt, $businessDate, $nextDay);
            $tipsStmt->execute();
            $tips = (float) $tipsStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $tips = (float) ($orderData['tips'] ?? $orderData['tips_system'] ?? 0);
    }

    $voidScopeSql = voidTransactionsSqlPosVoidsReportScope();
    $voidsStmt = $posDb->prepare("
        SELECT COALESCE(SUM(total), 0) FROM void_transactions
        WHERE (" . bdSingleDayWhereSql('voided_at', ':selectedDate', ':nextDay', $closing, $overnight) . ") AND {$voidScopeSql}
    ");
    bdBindSingleDayParams($voidsStmt, $businessDate, $nextDay);
    $voidsStmt->execute();
    $voids = (float) $voidsStmt->fetchColumn();

    $voidsCountStmt = $posDb->prepare("
        SELECT COUNT(*) FROM void_transactions
        WHERE (" . bdSingleDayWhereSql('voided_at', ':selectedDate', ':nextDay', $closing, $overnight) . ") AND {$voidScopeSql}
    ");
    bdBindSingleDayParams($voidsCountStmt, $businessDate, $nextDay);
    $voidsCountStmt->execute();
    $voidsCount = (int) $voidsCountStmt->fetchColumn();

    $refundsStmt = $posDb->prepare("
        SELECT COALESCE(SUM(total_amount), 0) FROM refunds
        WHERE (" . bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closing, $overnight) . ")
    ");
    bdBindSingleDayParams($refundsStmt, $businessDate, $nextDay);
    $refundsStmt->execute();
    $refunds = (float) $refundsStmt->fetchColumn();

    $refundsCountStmt = $posDb->prepare("
        SELECT COUNT(*) FROM refunds
        WHERE (" . bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closing, $overnight) . ")
    ");
    bdBindSingleDayParams($refundsCountStmt, $businessDate, $nextDay);
    $refundsCountStmt->execute();
    $refundsCount = (int) $refundsCountStmt->fetchColumn();

    $totalItemsStmt = $posDb->prepare("
        SELECT COALESCE(SUM(total), 0) FROM orders
        WHERE (" . bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closing, $overnight) . ")
    ");
    bdBindSingleDayParams($totalItemsStmt, $businessDate, $nextDay);
    $totalItemsStmt->execute();
    $totalItemsSold = (float) $totalItemsStmt->fetchColumn();

    $unpaidCreditStmt = $posDb->prepare("
        SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM credit_sales
        WHERE payment_status = 'unpaid' AND (" . bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closing, $overnight) . ")
    ");
    bdBindSingleDayParams($unpaidCreditStmt, $businessDate, $nextDay);
    $unpaidCreditStmt->execute();
    $unpaidCreditSales = (float) $unpaidCreditStmt->fetchColumn();

    $openTabsBalance = 0.0;
    try {
        if ($posDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tabs'")->fetchColumn()) {
            $openTabsStmt = $posDb->prepare("
                SELECT COALESCE(SUM(current_balance), 0) FROM tabs
                WHERE status = 'open' AND (" . bdSingleDayWhereSql('opened_at', ':selectedDate', ':nextDay', $closing, $overnight) . ")
            ");
            bdBindSingleDayParams($openTabsStmt, $businessDate, $nextDay);
            $openTabsStmt->execute();
            $openTabsBalance = (float) $openTabsStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $openTabsBalance = (float) ($orderData['open_tabs_balance'] ?? 0);
    }

    $creditReturnsStmt = $posDb->prepare("
        SELECT COALESCE(SUM(return_amount), 0) FROM credit_returns
        WHERE (" . bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closing, $overnight) . ")
    ");
    bdBindSingleDayParams($creditReturnsStmt, $businessDate, $nextDay);
    $creditReturnsStmt->execute();
    $creditReturnsAmount = (float) $creditReturnsStmt->fetchColumn();
    $creditPaidStmt = $posDb->prepare("
        SELECT COALESCE(SUM(p.amount), 0) FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE cs.payment_status = 'paid' AND (" . bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closing, $overnight) . ")
    ");
    bdBindSingleDayParams($creditPaidStmt, $businessDate, $nextDay);
    $creditPaidStmt->execute();
    $creditPaid = (float) $creditPaidStmt->fetchColumn();
    $creditReturns = $creditReturnsAmount + $creditPaid;
    $unpaidTabs = $unpaidCreditSales + $openTabsBalance;

    $grandTotal = $totalCashSalesOrders + $cardSalesExpected;
    $cashDifference = $cashOnHand - $cashSalesExpected;

    $periodLabel = $explicitPeriod !== '' ? $explicitPeriod : (string) ($range['range_label'] ?? '');

    return array_merge($orderData, [
        'date' => $businessDate,
        'date_range' => $periodLabel,
        'range_label' => $periodLabel,
        'start_datetime' => $range['start_datetime'],
        'end_datetime' => $range['end_datetime'],
        'cash_sales_expected' => $cashSalesExpected,
        'cash_in_till' => $cashInTill,
        'expected_cash' => $cashInTill,
        'cash_on_hand' => $cashOnHand,
        'cash_in' => (float) $till['cash_in'],
        'cash_out' => (float) $till['cash_out'],
        'total_cash_sales' => $orderCash,
        'orders_cash_sales' => (float) $till['cash_sales'],
        'credit_cash_payments' => $creditCash,
        'credit_cash' => $creditCash,
        'cash_sales_orders_total' => $totalCashSalesOrders,
        'card_sales_expected' => $cardSalesExpected,
        'eft_sales' => $cardSalesExpected,
        'total_eft_sales' => $cardSalesExpected,
        'eft_on_hand' => $eftAligned['eft_on_hand'],
        'eft_over_short' => $eftAligned['eft_over_short'],
        'unpaid_credit_sales' => $unpaidCreditSales,
        'open_tabs_balance' => $openTabsBalance,
        'unpaid_tabs' => $unpaidTabs,
        'credit_returns' => $creditReturns,
        'expenses' => $expenses,
        'tips' => $tips,
        'tips_system' => $tips,
        'voids' => $voids,
        'voids_count' => $voidsCount,
        'refunds' => $refunds,
        'refunds_count' => $refundsCount,
        'total_items_sold' => $totalItemsSold,
        'grand_total' => $grandTotal,
        'total_income' => $grandTotal,
        'cash_difference' => $cashDifference,
    ]);
}

/**
 * Period string from payload / snapshot fields (no business-day fallback).
 */
function cashupExtractExplicitPeriodLabel(array $orderData): string
{
    foreach (['date_range', 'range_label'] as $key) {
        $value = trim((string) ($orderData[$key] ?? ''));
        if ($value !== '') {
            return $value;
        }
    }

    return cashupFormatRangeFromParts(
        (string) ($orderData['start_date'] ?? ''),
        (string) ($orderData['start_time'] ?? ''),
        (string) ($orderData['end_date'] ?? ''),
        (string) ($orderData['end_time'] ?? '')
    );
}

/** Receipt-safe period (compact range separator; do not touch Y-m-d hyphens). */
function cashupNormalizePeriodLabelForReceipt(string $label): string
{
    $label = trim($label);
    if ($label === '') {
        return '';
    }

    $dateTime = '\d{4}-\d{2}-\d{2}\s+\d{1,2}:\d{2}(?::\d{2})?';
    $rangeSep = '(?:—|–|−|\s*-\s*)';
    $pattern = '/^(' . $dateTime . ')\s*' . $rangeSep . '\s*(' . $dateTime . ')$/u';
    if (preg_match($pattern, $label, $m)) {
        return trim($m[1]) . '-' . trim($m[2]);
    }

    // Labels like "2026-10-26 03:00 — 2026-10-27 02:59" (HH:MM without seconds)
    $patternShort = '/^(\d{4}-\d{2}-\d{2}\s+\d{1,2}:\d{2})\s*' . $rangeSep . '\s*(\d{4}-\d{2}-\d{2}\s+\d{1,2}:\d{2})$/u';
    if (preg_match($patternShort, $label, $m)) {
        return trim($m[1]) . '-' . trim($m[2]);
    }

    // Unicode range dash only (never ASCII hyphens inside dates)
    $normalized = preg_replace('/\s*[—–−]\s*/u', '-', $label);
    if ($normalized === null) {
        return $label;
    }

    return trim((string) preg_replace('/\s{2,}/', ' ', $normalized));
}

function cashupResolveReceiptDisplayDate(array $orderData): string
{
    foreach (['cashup_date', 'date'] as $key) {
        $value = trim((string) ($orderData[$key] ?? ''));
        if ($value !== '') {
            return substr($value, 0, 10);
        }
    }
    $endDate = trim((string) ($orderData['end_date'] ?? ''));
    if ($endDate !== '') {
        return substr($endDate, 0, 10);
    }

    return date('Y-m-d');
}

/**
 * Human-readable cash-up period from explicit range parts.
 */
function cashupFormatRangeFromParts(string $startDate, string $startTime, string $endDate, string $endTime): string
{
    $startDate = trim($startDate);
    $endDate = trim($endDate);
    $startTime = substr(trim($startTime), 0, 5);
    $endTime = substr(trim($endTime), 0, 5);
    if ($startDate === '' || $endDate === '') {
        return '';
    }
    if ($startTime === '') {
        $startTime = '00:00';
    }
    if ($endTime === '') {
        $endTime = '23:59';
    }

    return $startDate . ' ' . $startTime . ' — ' . $endDate . ' ' . $endTime;
}

/**
 * Period label for receipts and reprints (payload fields, snapshot, or business-day default).
 */
function cashupResolvePeriodLabel(array $orderData, ?string $infoDbPath = null): string
{
    $explicit = cashupExtractExplicitPeriodLabel($orderData);
    if ($explicit !== '') {
        return cashupNormalizePeriodLabelForReceipt($explicit);
    }

    $businessDate = trim((string) ($orderData['cashup_date'] ?? $orderData['date'] ?? $orderData['end_date'] ?? ''));
    if ($businessDate === '') {
        return '';
    }

    $infoDbPath = $infoDbPath ?? dirname(__DIR__) . '/info.db';
    if (!is_readable($infoDbPath)) {
        return '';
    }

    $bd = bdLoadBusinessHoursContext($infoDbPath);
    $range = bdCashupDatetimeRangeForDate(
        $businessDate,
        $bd['closing_time'],
        (bool) $bd['is_after_midnight'],
        $bd['opening_time']
    );

    return cashupNormalizePeriodLabelForReceipt(trim((string) ($range['range_label'] ?? '')));
}
