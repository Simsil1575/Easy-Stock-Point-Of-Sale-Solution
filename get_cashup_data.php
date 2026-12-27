<?php
/**
 * Get Cash Up Data API
 * Returns calculated values for cash up modal based on selected date and cashier
 * Uses the same business day logic as cashupmaster.php
 */

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Set timezone to Central Africa Time (CAT)
date_default_timezone_set('Africa/Harare');

// Set JSON header
header('Content-Type: application/json');

// Check if user is logged in and has appropriate role
$allowedRoles = ['admin', 'manager', 'cashier', 'waitress', 'hubbly'];
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || !in_array(strtolower($_SESSION['role']), $allowedRoles)) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized access']);
    exit();
}

// Get POST data
$input = json_decode(file_get_contents('php://input'), true);
$today = date('Y-m-d');
$startDate = $input['start_date'] ?? $input['date'] ?? $today;
$startTime = $input['start_time'] ?? '00:00';
$endDate = $input['end_date'] ?? $input['date'] ?? $today;
$endTime = $input['end_time'] ?? '23:59';
$selectedCashier = $input['cashier_id'] ?? 'all';
$includeExpectedAmounts = !empty($input['include_expected_amounts']);
$forceIncludeExpectedAmounts = !empty($input['force_include_expected_amounts']);

$reportBusinessDates = [];
if (!empty($input['report_business_dates']) && is_array($input['report_business_dates'])) {
    $reportBusinessDates = $input['report_business_dates'];
}
// Any cash-up UI that sends business days must use Daily Report card formulas (all roles).
if ($reportBusinessDates !== []) {
    $includeExpectedAmounts = true;
}

// Cashiers/waitresses/hubbly default to own totals unless store-wide logout cash-up is requested.
$role = strtolower((string)($_SESSION['role'] ?? ''));
$storeWideCashup = !empty($input['store_wide_cashup'])
    || (isset($input['cashier_id']) && strtolower((string) $input['cashier_id']) === 'all');
if (in_array($role, ['cashier', 'waitress', 'hubbly'], true)) {
    $includeExpectedAmounts = $includeExpectedAmounts
        || !empty($input['record_cashup_variance']);
    if (!$storeWideCashup) {
        $cu = (string)($_SESSION['username'] ?? '');
        if ($cu === '' && isset($_SESSION['user_id'])) {
            $selectedCashier = (string) $_SESSION['user_id'];
        } else {
            $selectedCashier = $cu;
        }
    } else {
        $selectedCashier = 'all';
    }
}

require_once __DIR__ . '/includes/cashup_business_day_helper.php';
cashupNormalizeVarianceRequestTimes($input ?? [], $startDate, $endDate, $startTime, $endTime);
cashupNormalizeEndAfterStart($startDate, $startTime, $endDate, $endTime);

// Build datetime range (inclusive start, inclusive end) - same as manager/get_cashup_data.php
if (strlen($startTime) === 5) {
    $startDatetime = $startDate . ' ' . $startTime . ':00';
} else {
    $startDatetime = $startDate . ' ' . $startTime;
}
if (strlen($endTime) === 5) {
    $endDatetime = $endDate . ' ' . $endTime . ':59';
} else {
    $endDatetime = $endDate . ' ' . $endTime;
}

// Database connection — always use project root DBs (not cwd-relative admin/*.db copies)
$dbRoot = __DIR__;
try {
    $db = new PDO('sqlite:' . $dbRoot . '/pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $infoDb = new PDO('sqlite:' . $dbRoot . '/info.db');
    $userDb = new PDO('sqlite:' . $dbRoot . '/user.db');
    $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

require_once __DIR__ . '/invoice_transactions_helper.php';
require_once __DIR__ . '/includes/report_datetime_filter.php';
require_once __DIR__ . '/cash_transactions_totals_helper.php';
require_once __DIR__ . '/business_day_helper.php';
require_once __DIR__ . '/void_transaction_helper.php';
try {
    ensureEftPaymentsSourceSchema($db);
    ensureVoidTransactionsExtendedSchema($db);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => 'Database setup failed: ' . $e->getMessage()]);
    exit;
}

// Get business closing time (same as manager/cash.php) for business-day alignment
$closingTime = '22:00';
try {
    $bi = $infoDb->query("SELECT closing_time FROM business_info LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!empty($bi['closing_time'])) {
        $closingTime = trim($bi['closing_time']);
        if (strlen($closingTime) === 5) {
            $closingTime .= ':00';
        }
    }
} catch (PDOException $e) {
    // keep default
}

// Use business-day boundaries when request is single calendar day with full day (00:00–23:59)
// so cash in till matches manager/get_cashup_data.php and cash.php for the same date
$nextBusinessDay = date('Y-m-d', strtotime($startDate . ' +1 day'));
$isAfterMidnight = (int)substr($closingTime, 0, 2) < 12;
$isSingleFullDay = ($startDate === $endDate)
    && (preg_match('/^00:00(:00)?$/i', trim($startTime)))
    && (preg_match('/^23:59(:59)?$/i', trim($endTime)));

if ($isSingleFullDay) {
    $startDatetime = $startDate . ' ' . (strlen($closingTime) === 8 ? $closingTime : $closingTime . ':00');
    $closingHm = substr($closingTime, 0, 5);
    $endDatetime = $nextBusinessDay . ' ' . $closingHm . ':59';
}

// Function to get employee name from cashier_id
function getEmployeeName($cashierId, $userDb) {
    if (empty($cashierId)) {
        return 'Unknown Employee';
    }
    
    try {
        $stmt = $userDb->prepare("SELECT username FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$cashierId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            return $user['username'];
        }
    } catch (PDOException $e) {
        // Continue to try by ID
    }
    
    if (is_numeric($cashierId)) {
        try {
            $stmt = $userDb->prepare("SELECT username FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$cashierId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($user) {
                return $user['username'];
            }
        } catch (PDOException $e) {
            // Return cashier_id as fallback
        }
    }
    
    return $cashierId;
}

// Get selected cashier info
$selectedCashierName = 'All Staff';
$selectedCashierNumericId = null;

if ($selectedCashier !== 'all' && !empty($selectedCashier)) {
    $selectedCashierName = getEmployeeName($selectedCashier, $userDb);
    
    try {
        if (is_numeric($selectedCashier)) {
            $selectedCashierNumericId = intval($selectedCashier);
        } else {
            $idLookup = $userDb->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");
            $idLookup->execute([$selectedCashier]);
            $idResult = $idLookup->fetch(PDO::FETCH_ASSOC);
            if ($idResult) {
                $selectedCashierNumericId = intval($idResult['id']);
            }
        }
    } catch (PDOException $e) {
        // If lookup fails, leave as null
    }
}

// Helper function for datetime range WHERE clause (inclusive start and end) - same as manager
function getRangeWhere($dateField) {
    return " (datetime($dateField) >= datetime(:startDatetime) AND datetime($dateField) <= datetime(:endDatetime)) ";
}

// Helper function for cashier filter (username-based)
function getCashierFilter($cashierIdField) {
    global $selectedCashier;
    if ($selectedCashier === 'all' || empty($selectedCashier)) {
        return "";
    }
    return " AND $cashierIdField = :cashierId";
}

// Cashier filter matching username or numeric user id (cash_transactions may store either).
function getCashierFilterHybrid($cashierIdField) {
    global $selectedCashier;
    if ($selectedCashier === 'all' || empty($selectedCashier)) {
        return "";
    }
    return " AND ($cashierIdField = :cashierId OR $cashierIdField = :cashierNumericId) ";
}

function bindCashierParamHybrid($stmt) {
    global $selectedCashier, $selectedCashierNumericId;
    if ($selectedCashier !== 'all' && !empty($selectedCashier)) {
        $stmt->bindValue(':cashierId', $selectedCashier);
        $stmt->bindValue(':cashierNumericId', $selectedCashierNumericId ?? -1, PDO::PARAM_INT);
    }
}

// Helper function for cashier filter (numeric ID-based)
function getCashierFilterNumeric($cashierIdField) {
    global $selectedCashierNumericId;
    if ($selectedCashierNumericId === null) {
        return "";
    }
    return " AND $cashierIdField = :cashierNumericId";
}

// Bind cashier param helper
function bindCashierParam($stmt) {
    global $selectedCashier;
    if ($selectedCashier !== 'all' && !empty($selectedCashier)) {
        $stmt->bindParam(':cashierId', $selectedCashier);
    }
}

// Bind cashier numeric param helper
function bindCashierParamNumeric($stmt) {
    global $selectedCashierNumericId;
    if ($selectedCashierNumericId !== null) {
        $stmt->bindValue(':cashierNumericId', $selectedCashierNumericId, PDO::PARAM_INT);
    }
}

try {
    // Check if eft_payments table exists
    $eftTableExists = false;
    try {
        $checkEftTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'");
        $eftTableExists = ($checkEftTable->fetchColumn() !== false);
    } catch (PDOException $e) {
        $eftTableExists = false;
    }

    // 1. Cash Sales (Expected) - orders.cashier_id is INTEGER; filter by id or username (same as manager logic)
    $ordersCashierFilter = (($selectedCashier === 'all' || empty($selectedCashier)) ? '' : " AND (o.cashier_id = :cashierId OR o.cashier_id = :cashierNumericId) ");
    $ordersCashierFilterNoAlias = (($selectedCashier === 'all' || empty($selectedCashier)) ? '' : " AND (cashier_id = :cashierId OR cashier_id = :cashierNumericId) ");
    $excludeCreditEftFromOrders = sqlExcludeEftPaymentsForCreditSales('ep');
    if ($eftTableExists) {
        $cashSalesQuery = $db->prepare("
            SELECT COALESCE(SUM(
                o.total - COALESCE((SELECT SUM(amount) FROM eft_payments ep WHERE ep.order_id = o.id AND {$excludeCreditEftFromOrders}), 0)
            ), 0)
            FROM orders o
            WHERE (" . getRangeWhere('o.created_at') . ")" . $ordersCashierFilter . "
        ");
    } else {
        $cashSalesQuery = $db->prepare("
            SELECT COALESCE(SUM(total), 0) 
            FROM orders 
            WHERE (" . getRangeWhere('created_at') . ")" . $ordersCashierFilterNoAlias . "
        ");
    }
    $cashSalesQuery->bindParam(':startDatetime', $startDatetime);
    $cashSalesQuery->bindParam(':endDatetime', $endDatetime);
    if ($selectedCashier !== 'all' && !empty($selectedCashier)) {
        $cashSalesQuery->bindValue(':cashierId', $selectedCashier);
        $cashSalesQuery->bindValue(':cashierNumericId', $selectedCashierNumericId ?? -1, PDO::PARAM_INT);
    }
    $cashSalesQuery->execute();
    $totalCashSales = $cashSalesQuery->fetchColumn();

    // Cash In
    $cashInQuery = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) 
        FROM cash_transactions 
        WHERE type='cash-in' AND (" . getRangeWhere('created_at') . ")" . getCashierFilterHybrid('cashier_id') . "
    ");
    $cashInQuery->bindParam(':startDatetime', $startDatetime);
    $cashInQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamHybrid($cashInQuery);
    $cashInQuery->execute();
    $totalCashIn = $cashInQuery->fetchColumn();

    // Credit Payments
    $creditPaymentsQuery = $db->prepare("
        SELECT COALESCE(SUM(p.amount), 0) 
        FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE (" . getRangeWhere('p.payment_date') . ")" . getCashierFilterHybrid('p.cashier_id') . "
    ");
    $creditPaymentsQuery->bindParam(':startDatetime', $startDatetime);
    $creditPaymentsQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamHybrid($creditPaymentsQuery);
    $creditPaymentsQuery->execute();
    $totalCreditPayments = $creditPaymentsQuery->fetchColumn();

    $creditCashPayments = 0.0;
    $creditEftPayments = 0.0;
    if ($eftTableExists) {
        $creditCashPaymentsQuery = $db->prepare("
            SELECT COALESCE(SUM(p.amount), 0)
            FROM payments p
            JOIN credit_sales cs ON p.sale_id = cs.id
            WHERE (" . getRangeWhere('p.payment_date') . ")" . getCashierFilterHybrid('p.cashier_id') . "
            AND NOT EXISTS (
                SELECT 1 FROM eft_payments ep
                WHERE ep.order_id = p.sale_id
                AND ABS(CAST(ep.amount AS REAL) - CAST(p.amount AS REAL)) < 0.021
                AND date(ep.payment_date) = date(p.payment_date)
                AND strftime('%H:%M', ep.payment_date) = strftime('%H:%M', p.payment_date)
            )
        ");
        $creditCashPaymentsQuery->bindParam(':startDatetime', $startDatetime);
        $creditCashPaymentsQuery->bindParam(':endDatetime', $endDatetime);
        bindCashierParamHybrid($creditCashPaymentsQuery);
        $creditCashPaymentsQuery->execute();
        $creditCashPayments = floatval($creditCashPaymentsQuery->fetchColumn());

        $creditEftPaymentsQuery = $db->prepare("
            SELECT COALESCE(SUM(ep.amount), 0)
            FROM eft_payments ep
            JOIN credit_sales cs ON ep.order_id = cs.id
            WHERE COALESCE(ep.source, 'order') = 'credit' AND (" . getRangeWhere('ep.payment_date') . ")" . getCashierFilterHybrid('ep.cashier_id') . "
        ");
        $creditEftPaymentsQuery->bindParam(':startDatetime', $startDatetime);
        $creditEftPaymentsQuery->bindParam(':endDatetime', $endDatetime);
        bindCashierParamHybrid($creditEftPaymentsQuery);
        $creditEftPaymentsQuery->execute();
        $creditEftPayments = floatval($creditEftPaymentsQuery->fetchColumn());
    } else {
        $creditCashPayments = floatval($totalCreditPayments);
    }

    // Cash Out (ALL withdrawals – same as manager so cash in till balances)
    $cashOutQuery = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) 
        FROM cash_transactions 
        WHERE type='cash-out' 
        AND (" . getRangeWhere('created_at') . ")" . getCashierFilterHybrid('cashier_id') . "
    ");
    $cashOutQuery->bindParam(':startDatetime', $startDatetime);
    $cashOutQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamHybrid($cashOutQuery);
    $cashOutQuery->execute();
    $totalCashOut = $cashOutQuery->fetchColumn();

    $invoiceCashPayments = sumInvoiceCashPaymentsInRange(
        $db,
        $startDatetime,
        $endDatetime,
        ($selectedCashier === 'all' || empty($selectedCashier)) ? null : $selectedCashier,
        $selectedCashierNumericId
    );
    $totalCashSales = floatval($totalCashSales) + $invoiceCashPayments;

    // Calculate cash in till (same formula as manager)
    $cashInTill = $totalCashIn + $totalCashSales + $totalCreditPayments - $totalCashOut;

    // 2. Card Sales (Expected) - eft_payments.cashier_id is INTEGER; filter by id or username (same as manager)
    $cardSalesExpected = 0;
    if ($eftTableExists) {
        $eftCashierFilter = (($selectedCashier === 'all' || empty($selectedCashier)) ? '' : " AND (ep.cashier_id = :cashierId OR ep.cashier_id = :cashierNumericId) ");
        $excludeCreditEftOnEp = sqlExcludeEftPaymentsForCreditSales('ep');
        $cardSalesQuery = $db->prepare("
            SELECT COALESCE(SUM(ep.amount), 0)
            FROM eft_payments ep
            JOIN orders o ON ep.order_id = o.id
            WHERE (" . getRangeWhere('ep.payment_date') . ") AND {$excludeCreditEftOnEp}" . $eftCashierFilter . "
        ");
        $cardSalesQuery->bindParam(':startDatetime', $startDatetime);
        $cardSalesQuery->bindParam(':endDatetime', $endDatetime);
        if ($selectedCashier !== 'all' && !empty($selectedCashier)) {
            $cardSalesQuery->bindValue(':cashierId', $selectedCashier);
            $cardSalesQuery->bindValue(':cashierNumericId', $selectedCashierNumericId ?? -1, PDO::PARAM_INT);
        }
        $cardSalesQuery->execute();
        $cardSalesExpected = floatval($cardSalesQuery->fetchColumn()) + $creditEftPayments;
    }
    
    // Add EFT from invoices (matches reports.php calculation)
    $invoiceEftPayments = sumInvoiceEftPaymentsInRange(
        $db,
        $startDatetime,
        $endDatetime,
        ($selectedCashier === 'all' || empty($selectedCashier)) ? null : $selectedCashier,
        $selectedCashierNumericId
    );
    $cardSalesExpected += $invoiceEftPayments;
    
    $totalEftSales = floatval($cardSalesExpected);

    // 3. Unpaid Credit Sales
    $unpaidCreditSalesQuery = $db->prepare("
        SELECT COALESCE(SUM(total_amount - paid_amount), 0)
        FROM credit_sales
        WHERE payment_status = 'unpaid' AND (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
    ");
    $unpaidCreditSalesQuery->bindParam(':startDatetime', $startDatetime);
    $unpaidCreditSalesQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParam($unpaidCreditSalesQuery);
    $unpaidCreditSalesQuery->execute();
    $unpaidCreditSales = $unpaidCreditSalesQuery->fetchColumn();

    // 4. Open Tabs Balance
    $openTabsQuery = $db->prepare("
        SELECT COALESCE(SUM(current_balance), 0)
        FROM tabs
        WHERE status = 'open' AND (" . getRangeWhere('opened_at') . ")" . getCashierFilterNumeric('cashier_id') . "
    ");
    $openTabsQuery->bindParam(':startDatetime', $startDatetime);
    $openTabsQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamNumeric($openTabsQuery);
    $openTabsQuery->execute();
    $openTabsBalance = $openTabsQuery->fetchColumn();

    $unpaidTabs = $unpaidCreditSales + $openTabsBalance;

    // 5. Credit Returns
    $creditReturnsQuery = $db->prepare("
        SELECT COALESCE(SUM(return_amount), 0)
        FROM credit_returns
        WHERE (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
    ");
    $creditReturnsQuery->bindParam(':startDatetime', $startDatetime);
    $creditReturnsQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParam($creditReturnsQuery);
    $creditReturnsQuery->execute();
    $creditReturnsAmount = $creditReturnsQuery->fetchColumn();
    $creditReturns = $creditReturnsAmount + $totalCreditPayments;

    // 6. Expenses — same rules as Cash Management / daily reports
    $expensesCashierUsername = ($selectedCashier === 'all' || $selectedCashier === '') ? '' : (string) $selectedCashier;
    $expensesCashierUserId = $expensesCashierUsername === '' ? '' : (string) ($selectedCashierNumericId ?? '');
    $expenses = sumCashUpExpensesForDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $expensesCashierUsername,
        $expensesCashierUserId
    );
    $expensesStoreTotal = $expenses;
    if ($expensesCashierUsername !== '') {
        $expensesStoreTotal = sumCashUpExpensesForDatetimeRange($db, $startDatetime, $endDatetime, '', '');
    }

    // 7. Cash Back (system value)
    $cashBackQuery = $db->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-out' 
        AND (description LIKE '%Cash Back%' OR description LIKE '%cash back%')
        AND (" . getRangeWhere('created_at') . ")" . getCashierFilterHybrid('cashier_id') . "
    ");
    $cashBackQuery->bindParam(':startDatetime', $startDatetime);
    $cashBackQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamHybrid($cashBackQuery);
    $cashBackQuery->execute();
    $cashBackSystem = $cashBackQuery->fetchColumn();

    // 8. Tips (system value) — from tips table only (never cash-out / not expenses)
    $tipsSystem = 0;
    try {
        if ($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tips'")->fetchColumn()) {
            $tipsQuery = $db->prepare("
                SELECT COALESCE(SUM(amount), 0)
                FROM tips
                WHERE (" . getRangeWhere('created_at') . ")" . getCashierFilterHybrid('cashier_id') . "
            ");
            $tipsQuery->bindParam(':startDatetime', $startDatetime);
            $tipsQuery->bindParam(':endDatetime', $endDatetime);
            bindCashierParamHybrid($tipsQuery);
            $tipsQuery->execute();
            $tipsSystem = (float) $tipsQuery->fetchColumn();
        }
    } catch (PDOException $e) {
        $tipsSystem = 0;
    }

    // Cash back by type (for step 2 summary) - Hubbly, Hansa, Wine, Beerhouse, Customer
    $cashBackBeerhouse = 0;
    $cashBackHubbly = 0;
    $cashBackHansa = 0;
    $cashBackWine = 0;
    $cashBackCustomer = 0;
    try {
        $cbBeerhouse = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
            WHERE type = 'cash-out' 
            AND (LOWER(description) LIKE '%cash back%') 
            AND (LOWER(description) LIKE '%beerhouse%' OR LOWER(description) LIKE '%beerhaus%')
            AND (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
        ");
        $cbBeerhouse->bindParam(':startDatetime', $startDatetime);
        $cbBeerhouse->bindParam(':endDatetime', $endDatetime);
        bindCashierParam($cbBeerhouse);
        $cbBeerhouse->execute();
        $cashBackBeerhouse = floatval($cbBeerhouse->fetchColumn());

        $cbHubbly = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
            WHERE type = 'cash-out' 
            AND (LOWER(description) LIKE '%cash back%') 
            AND (LOWER(description) LIKE '%hubbly%')
            AND (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
        ");
        $cbHubbly->bindParam(':startDatetime', $startDatetime);
        $cbHubbly->bindParam(':endDatetime', $endDatetime);
        bindCashierParam($cbHubbly);
        $cbHubbly->execute();
        $cashBackHubbly = floatval($cbHubbly->fetchColumn());

        $cbHansa = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
            WHERE type = 'cash-out' 
            AND (LOWER(description) LIKE '%cash back%') 
            AND (LOWER(description) LIKE '%hansa%')
            AND (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
        ");
        $cbHansa->bindParam(':startDatetime', $startDatetime);
        $cbHansa->bindParam(':endDatetime', $endDatetime);
        bindCashierParam($cbHansa);
        $cbHansa->execute();
        $cashBackHansa = floatval($cbHansa->fetchColumn());

        $cbWine = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
            WHERE type = 'cash-out' 
            AND (LOWER(description) LIKE '%cash back%') 
            AND (LOWER(description) LIKE '%wine%')
            AND (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
        ");
        $cbWine->bindParam(':startDatetime', $startDatetime);
        $cbWine->bindParam(':endDatetime', $endDatetime);
        bindCashierParam($cbWine);
        $cbWine->execute();
        $cashBackWine = floatval($cbWine->fetchColumn());

        // Customer = cash back that's NOT Beerhouse/Beerhaus, Hubbly, Hansa, or Wine
        $cbCustomer = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
            WHERE type = 'cash-out' 
            AND (LOWER(description) LIKE '%cash back%') 
            AND (LOWER(description) NOT LIKE '%beerhouse%' AND LOWER(description) NOT LIKE '%beerhaus%' 
                 AND LOWER(description) NOT LIKE '%hubbly%' AND LOWER(description) NOT LIKE '%hansa%' 
                 AND LOWER(description) NOT LIKE '%wine%')
            AND (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
        ");
        $cbCustomer->bindParam(':startDatetime', $startDatetime);
        $cbCustomer->bindParam(':endDatetime', $endDatetime);
        bindCashierParam($cbCustomer);
        $cbCustomer->execute();
        $cashBackCustomer = floatval($cbCustomer->fetchColumn());
    } catch (PDOException $e) {
        // If breakdown fails, leave zeros
    }

    // Hansa Draught: total value, units, and split into cash vs EFT (same as manager)
    $hansaTotal = 0;
    $hansaUnits = 0;
    $hansaCash = 0;
    $hansaEft = 0;
    $hansaProductMatch = " (LOWER(TRIM(product_name)) LIKE '%hansa draught%' OR LOWER(TRIM(product_name)) = 'hansa draught') ";
    try {
        $orderItemsTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='order_items'")->fetchColumn();
        if ($orderItemsTable) {
            $hansaOrders = $db->prepare("
                SELECT COALESCE(SUM(oi.price), 0) as total_value, COALESCE(SUM(oi.quantity), 0) as total_qty
                FROM order_items oi
                JOIN orders o ON oi.order_id = o.id
                WHERE (datetime(o.created_at) >= datetime(:startDatetime) AND datetime(o.created_at) <= datetime(:endDatetime))
                AND " . str_replace('product_name', 'oi.product_name', $hansaProductMatch) . "
                " . getCashierFilter('o.cashier_id') . "
            ");
            $hansaOrders->bindParam(':startDatetime', $startDatetime);
            $hansaOrders->bindParam(':endDatetime', $endDatetime);
            bindCashierParam($hansaOrders);
            $hansaOrders->execute();
            $row = $hansaOrders->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $hansaTotal += floatval($row['total_value']);
                $hansaUnits += intval($row['total_qty']);
            }
            if ($eftTableExists) {
                $hansaSplitStmt = $db->prepare("
                    SELECT o.id, o.total AS order_total,
                        COALESCE((SELECT SUM(ep.amount) FROM eft_payments ep WHERE ep.order_id = o.id AND " . sqlExcludeEftPaymentsForCreditSales('ep') . "), 0) AS order_eft,
                        (SELECT COALESCE(SUM(oi.price), 0) FROM order_items oi WHERE oi.order_id = o.id AND " . str_replace('product_name', 'oi.product_name', $hansaProductMatch) . ") AS hansa_line
                    FROM orders o
                    JOIN order_items oi ON oi.order_id = o.id
                    WHERE (datetime(o.created_at) >= datetime(:startDatetime) AND datetime(o.created_at) <= datetime(:endDatetime))
                    AND " . str_replace('product_name', 'oi.product_name', $hansaProductMatch) . "
                    " . getCashierFilter('o.cashier_id') . "
                    GROUP BY o.id
                ");
                $hansaSplitStmt->bindParam(':startDatetime', $startDatetime);
                $hansaSplitStmt->bindParam(':endDatetime', $endDatetime);
                bindCashierParam($hansaSplitStmt);
                $hansaSplitStmt->execute();
                while ($orderRow = $hansaSplitStmt->fetch(PDO::FETCH_ASSOC)) {
                    $orderTotal = floatval($orderRow['order_total']);
                    $orderEft = floatval($orderRow['order_eft']);
                    $hansaLine = floatval($orderRow['hansa_line']);
                    if ($hansaLine <= 0) continue;
                    $eftRatio = ($orderTotal > 0) ? ($orderEft / $orderTotal) : 0;
                    $hansaCash += $hansaLine * (1 - $eftRatio);
                    $hansaEft += $hansaLine * $eftRatio;
                }
            } else {
                $hansaCash = $hansaTotal;
                $hansaEft = 0;
            }
        }
        $creditSaleItemsTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='credit_sale_items'")->fetchColumn();
        if ($creditSaleItemsTable) {
            $hansaCredit = $db->prepare("
                SELECT COALESCE(SUM(csi.price), 0) as total_value, COALESCE(SUM(csi.quantity), 0) as total_qty
                FROM credit_sale_items csi
                JOIN credit_sales cs ON csi.sale_id = cs.id
                WHERE (datetime(cs.created_at) >= datetime(:startDatetime) AND datetime(cs.created_at) <= datetime(:endDatetime))
                AND " . str_replace('product_name', 'csi.product_name', $hansaProductMatch) . "
                " . getCashierFilter('cs.cashier_id') . "
            ");
            $hansaCredit->bindParam(':startDatetime', $startDatetime);
            $hansaCredit->bindParam(':endDatetime', $endDatetime);
            bindCashierParam($hansaCredit);
            $hansaCredit->execute();
            $row = $hansaCredit->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $creditHansa = floatval($row['total_value']);
                $hansaTotal += $creditHansa;
                $hansaUnits += intval($row['total_qty']);
                $hansaCash += $creditHansa;
            }
        }
    } catch (PDOException $e) {
        $hansaTotal = 0;
        $hansaUnits = 0;
        $hansaCash = 0;
        $hansaEft = 0;
    }

    $cashSalesExpected = floatval($cashInTill);

    $isFullCalendarDayRange = bdCashupIsFullCalendarDayRange($startDate, $endDate, $startTime, $endTime);
    $bdCtxTill = bdLoadBusinessHoursContext(__DIR__ . '/info.db');
    $rangeMatchesStoreBusinessDay = bdCashupRangeMatchesStoreBusinessDay(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $bdCtxTill['closing_time'],
        (bool) $bdCtxTill['is_after_midnight'],
        $bdCtxTill['opening_time']
    );
    $storeBusinessDate = bdCashupBusinessDateForMatchingRange(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $bdCtxTill['closing_time'],
        (bool) $bdCtxTill['is_after_midnight'],
        $bdCtxTill['opening_time']
    );
    $useStoreBusinessDayTotals = bdCashupShouldUseBusinessDayTotals(
        $input ?? [],
        $isSingleFullDay,
        $isFullCalendarDayRange,
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $bdCtxTill['closing_time'],
        (bool) $bdCtxTill['is_after_midnight'],
        $bdCtxTill['opening_time']
    );
    if ($useStoreBusinessDayTotals && ($selectedCashier === 'all' || empty($selectedCashier))) {
        cashupSyncStoreBusinessDayTotals(
            $db,
            $storeBusinessDate ?? $startDate,
            $bdCtxTill['closing_time'],
            (bool) $bdCtxTill['is_after_midnight'],
            null,
            null,
            $startDatetime,
            $endDatetime,
            $cashInTill,
            $cashSalesExpected,
            $cardSalesExpected,
            $totalEftSales,
            $totalCashIn,
            $totalCashOut,
            $totalCashSales,
            $creditCashPayments
        );
    }

    // Damages (same as manager)
    $damagesAmount = 0;
    try {
        $dgExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='damaged_goods'")->fetchColumn();
        if ($dgExists) {
            $damagesQuery = $db->prepare("
                SELECT COALESCE(SUM(d.quantity * p.price), 0)
                FROM damaged_goods d
                JOIN products p ON d.product_id = p.id
                WHERE datetime(d.date) >= datetime(:startDatetime) AND datetime(d.date) <= datetime(:endDatetime)
            ");
            $damagesQuery->bindParam(':startDatetime', $startDatetime);
            $damagesQuery->bindParam(':endDatetime', $endDatetime);
            $damagesQuery->execute();
            $damagesAmount = floatval($damagesQuery->fetchColumn());
        }
    } catch (PDOException $e) {
        $damagesAmount = 0;
    }

    // 9. Voids (POS voids only — exclude deleted/voided tabs from Tabs History)
    $voidScopeSql = voidTransactionsSqlPosVoidsReportScope();
    $voidsQuery = $db->prepare("
        SELECT COALESCE(SUM(total), 0)
        FROM void_transactions
        WHERE (" . getRangeWhere('voided_at') . ") AND {$voidScopeSql}" . getCashierFilterHybrid('cashier_id') . "
    ");
    $voidsQuery->bindParam(':startDatetime', $startDatetime);
    $voidsQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamHybrid($voidsQuery);
    $voidsQuery->execute();
    $voids = $voidsQuery->fetchColumn();
    
    // 9b. Voids Count
    $voidsCountQuery = $db->prepare("
        SELECT COUNT(*)
        FROM void_transactions
        WHERE (" . getRangeWhere('voided_at') . ") AND {$voidScopeSql}" . getCashierFilterHybrid('cashier_id') . "
    ");
    $voidsCountQuery->bindParam(':startDatetime', $startDatetime);
    $voidsCountQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParamHybrid($voidsCountQuery);
    $voidsCountQuery->execute();
    $voidsCount = $voidsCountQuery->fetchColumn();

    // 10. Refunds
    $refundsQuery = $db->prepare("
        SELECT COALESCE(SUM(total_amount), 0)
        FROM refunds
        WHERE (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
    ");
    $refundsQuery->bindParam(':startDatetime', $startDatetime);
    $refundsQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParam($refundsQuery);
    $refundsQuery->execute();
    $refunds = $refundsQuery->fetchColumn();
    
    // 10b. Refunds Count
    $refundsCountQuery = $db->prepare("
        SELECT COUNT(*)
        FROM refunds
        WHERE (" . getRangeWhere('created_at') . ")" . getCashierFilter('cashier_id') . "
    ");
    $refundsCountQuery->bindParam(':startDatetime', $startDatetime);
    $refundsCountQuery->bindParam(':endDatetime', $endDatetime);
    bindCashierParam($refundsCountQuery);
    $refundsCountQuery->execute();
    $refundsCount = $refundsCountQuery->fetchColumn();

    // 11. Total Value of Items Sold (same cashier filter as cash sales - orders)
    $totalItemsSoldQuery = $db->prepare("
        SELECT COALESCE(SUM(total), 0)
        FROM orders
        WHERE (" . getRangeWhere('created_at') . ")" . $ordersCashierFilterNoAlias . "
    ");
    $totalItemsSoldQuery->bindParam(':startDatetime', $startDatetime);
    $totalItemsSoldQuery->bindParam(':endDatetime', $endDatetime);
    if ($selectedCashier !== 'all' && !empty($selectedCashier)) {
        $totalItemsSoldQuery->bindValue(':cashierId', $selectedCashier);
        $totalItemsSoldQuery->bindValue(':cashierNumericId', $selectedCashierNumericId ?? -1, PDO::PARAM_INT);
    }
    $totalItemsSoldQuery->execute();
    $totalItemsSold = $totalItemsSoldQuery->fetchColumn() ?? 0;

    $storeWideReport = $storeWideCashup || $selectedCashier === 'all' || $selectedCashier === '' || empty($selectedCashier);
    $reportBusinessDate = $storeBusinessDate;
    if ($reportBusinessDate === null && $storeWideReport) {
        $reportBusinessDate = bdDefaultSelectedDate(
            $bdCtxTill['closing_time'],
            (bool) $bdCtxTill['is_after_midnight'],
            $bdCtxTill['opening_time'] ?? null
        );
    }
    $dailyReportCards = [];
    if ($storeWideReport && $reportBusinessDate !== null && $reportBusinessDate !== '') {
        $dailyReportCards = cashupApplyAdminDailyReportTotals(
            $db,
            $reportBusinessDate,
            $bdCtxTill['closing_time'],
            (bool) $bdCtxTill['is_after_midnight'],
            true,
            $cashSalesExpected,
            $cardSalesExpected,
            $totalEftSales,
            $cashInTill,
            $unpaidCreditSales
        );
        if ($storeBusinessDate === null) {
            $storeBusinessDate = $reportBusinessDate;
        }
        if (!$rangeMatchesStoreBusinessDay) {
            $rangeMatchesStoreBusinessDay = bdCashupRangeMatchesStoreBusinessDay(
                $startDate,
                $startTime,
                $endDate,
                $endTime,
                $bdCtxTill['closing_time'],
                (bool) $bdCtxTill['is_after_midnight'],
                $bdCtxTill['opening_time']
            );
        }
    }

    $usedDailyReportFormula = cashupApplyDailyReportExpectedAmounts(
        $db,
        $startDatetime,
        $endDatetime,
        $selectedCashier,
        $selectedCashierNumericId,
        $selectedCashierName,
        $cashSalesExpected,
        $cardSalesExpected,
        $totalEftSales,
        __DIR__ . '/info.db',
        $reportBusinessDates,
        $includeExpectedAmounts,
        $storeBusinessDate ?? $startDate,
        $unpaidCreditSales
    );

    $isAllStaffCashup = $selectedCashier === '' || strcasecmp((string) $selectedCashier, 'all') === 0;
    $datesForTill = [];
    if ($includeExpectedAmounts && $isAllStaffCashup) {
        foreach ($reportBusinessDates as $d) {
            $d = trim((string) $d);
            if ($d !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $datesForTill[] = $d;
            }
        }
        if ($datesForTill === []) {
            $datesForTill = bdCashupBusinessDatesFromUiWindow(
                $startDate,
                $startTime,
                $endDate,
                $endTime,
                $bdCtxTill['closing_time'],
                (bool) $bdCtxTill['is_after_midnight'],
                $bdCtxTill['opening_time'] ?? null
            );
        }
        if ($datesForTill !== []) {
            $cashInTill = 0.0;
            foreach ($datesForTill as $businessDate) {
                $tillRow = computeCashAvailableInTillForBusinessDay(
                    $db,
                    $businessDate,
                    $bdCtxTill['closing_time'],
                    (bool) $bdCtxTill['is_after_midnight']
                );
                $cashInTill += (float) ($tillRow['total'] ?? 0);
            }
            $cashInTill = round($cashInTill, 2);
        }
    }

    if ($includeExpectedAmounts) {
        $dailyReportCards = [
            'daily_report_cash_sales' => round((float) $cashSalesExpected, 2),
            'daily_report_eft_payments' => round((float) $cardSalesExpected, 2),
            'daily_report_unpaid_credit' => round((float) $unpaidCreditSales, 2),
            'daily_report_total_revenue' => round(
                (float) $cashSalesExpected + (float) $cardSalesExpected + (float) $unpaidCreditSales,
                2
            ),
        ];
        $payloadExpectedMeta = [
            'expected_amounts_formula' => $usedDailyReportFormula ? 'daily_report_business_day' : 'datetime_range_legacy',
            'report_business_dates_used' => cashupResolveReportBusinessDatesForExpectedAmounts(
                $reportBusinessDates,
                $startDatetime,
                $endDatetime,
                $bdCtxTill['closing_time'],
                (bool) $bdCtxTill['is_after_midnight'],
                $bdCtxTill['opening_time'] ?? null
            ),
        ];
        if ($isAllStaffCashup && !empty($datesForTill[0])) {
            $storeBusinessDate = $storeBusinessDate ?? $datesForTill[0];
        }
    }

    // Return all calculated values (same keys as manager/get_cashup_data.php so amounts always balance)
    $payload = [
        'success' => true,
        'date' => $endDate,
        'start_datetime' => $startDatetime,
        'end_datetime' => $endDatetime,
        'range_matches_store_business_day' => $rangeMatchesStoreBusinessDay,
        'store_business_date' => $storeBusinessDate,
        'cashier_id' => $selectedCashier,
        'cashier_name' => $selectedCashierName,
        // CASH section
        'cash_sales_expected' => floatval($cashSalesExpected),
        'cash_in_till' => floatval($cashInTill),
        'total_cash_sales' => floatval($totalCashSales),
        'credit_cash_payments' => floatval($creditCashPayments),
        'credit_eft_payments' => floatval($creditEftPayments),
        'total_credit_payments' => floatval($totalCreditPayments),
        'invoice_cash_payments' => floatval($invoiceCashPayments),
        // CARD & CREDIT section
        'card_sales_expected' => floatval($cardSalesExpected),
        'total_eft_sales' => floatval($totalEftSales),
        'unpaid_credit_sales' => floatval($unpaidCreditSales),
        'open_tabs_balance' => floatval($openTabsBalance),
        'unpaid_tabs' => floatval($unpaidTabs),
        'credit_returns' => floatval($creditReturns),
        // DEDUCTIONS section
        'expenses' => floatval($expenses),
        'expenses_store_total' => floatval($expensesStoreTotal),
        'cash_back_system' => floatval($cashBackSystem),
        'tips_system' => floatval($tipsSystem),
        // Cash back by type
        'cash_back_beerhouse' => floatval($cashBackBeerhouse),
        'cash_back_hubbly' => floatval($cashBackHubbly),
        'cash_back_hansa' => floatval($cashBackHansa),
        'cash_back_wine' => floatval($cashBackWine),
        'cash_back_customer' => floatval($cashBackCustomer),
        // Hansa
        'hansa_total' => floatval($hansaTotal),
        'hansa_cash' => floatval($hansaCash),
        'hansa_eft' => floatval($hansaEft),
        'hansa_units' => intval($hansaUnits),
        'damages' => floatval($damagesAmount),
        // ADJUSTMENTS section
        'voids' => floatval($voids),
        'voids_count' => intval($voidsCount),
        'refunds' => floatval($refunds),
        'refunds_count' => intval($refundsCount),
        // TOTAL section
        'total_items_sold' => floatval($totalItemsSold),
        'cash_in' => floatval($totalCashIn),
        'cash_out' => floatval($totalCashOut)
    ];

    if ($dailyReportCards !== []) {
        $payload['daily_report_cash_sales'] = $dailyReportCards['daily_report_cash_sales'];
        $payload['daily_report_eft_payments'] = $dailyReportCards['daily_report_eft_payments'];
        $payload['daily_report_unpaid_credit'] = $dailyReportCards['daily_report_unpaid_credit'];
        $payload['daily_report_total_revenue'] = $dailyReportCards['daily_report_total_revenue'];
    }

    // Surplus/shortage for Z-report only — do not insert into cash_transactions (Cash Management).
    if (!empty($input['record_cashup_variance']) && isset($input['actual_cash_in_till'])) {
        $actualAmount = floatval($input['actual_cash_in_till']);
        $expectedCashAtCashup = floatval($cashInTill);
        $difference = $actualAmount - $expectedCashAtCashup;
        $payload['expected_cash_at_cashup'] = $expectedCashAtCashup;
        $payload['cash_difference'] = $difference;
    }

    require_once __DIR__ . '/includes/role_display_settings_helper.php';
    $roleDisplaySettings = loadRoleDisplaySettings($db);
    $hideExpectedForRole = cashupHideExpectedForRole($roleDisplaySettings, $role);
    $stripExpectedFromResponse = !$includeExpectedAmounts
        || ($hideExpectedForRole && !$forceIncludeExpectedAmounts);

    if ($stripExpectedFromResponse) {
        unset(
            $payload['cash_sales_expected'],
            $payload['cash_in_till'],
            $payload['card_sales_expected'],
            $payload['daily_report_cash_sales'],
            $payload['daily_report_eft_payments'],
            $payload['daily_report_unpaid_credit'],
            $payload['daily_report_total_revenue']
        );
        $payload['expected_amounts_hidden'] = true;
        // total_eft_sales, credit_cash_payments, expenses remain for printed Z-report
    } elseif (isset($payloadExpectedMeta)) {
        $payload['expected_amounts_formula'] = $payloadExpectedMeta['expected_amounts_formula'];
        $payload['report_business_dates_used'] = $payloadExpectedMeta['report_business_dates_used'];
        // Keep summary fields identical for UI that reads either key.
        $payload['cash_sales_expected'] = $payload['daily_report_cash_sales'] ?? $payload['cash_sales_expected'];
        $payload['card_sales_expected'] = $payload['daily_report_eft_payments'] ?? $payload['card_sales_expected'];
        if ($payload['expected_amounts_formula'] !== 'daily_report_business_day') {
            $payload['expected_amounts_warning'] = 'Expected amounts could not use Daily Report business-day rules. Select at least one business day in Cash Up step 1.';
        }
    }
    echo json_encode($payload);

} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}
