<?php
/**
 * Save Cash Up Data API (cashier / waitress / shared root endpoint)
 * Persists cash-up records to pos.db for admin Cash-Up Records.
 */

require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/includes/cashup_records_schema_helper.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json');

$allowedRoles = ['admin', 'manager', 'cashier', 'waitress'];
$role = strtolower((string)($_SESSION['role'] ?? ''));
if (!isset($_SESSION['user_id']) || !in_array($role, $allowedRoles, true)) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized access']);
    exit();
}

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    echo json_encode(['success' => false, 'error' => 'Invalid request data']);
    exit();
}

try {
    $db = new PDO('sqlite:' . __DIR__ . '/pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    ensureCashupRecordsSchema($db);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed: ' . $e->getMessage()]);
    exit();
}

$cashupDate = $input['date'] ?? $input['end_date'] ?? date('Y-m-d');
$cashierId = (string) ($input['cashier_id'] ?? 'all');
$cashierName = (string) ($input['cashier_name'] ?? 'All Staff');
$storeWideSave = !empty($input['store_wide_cashup'])
    || strcasecmp(trim($cashierId), 'all') === 0;

if (in_array($role, ['cashier', 'waitress', 'hubbly'], true)) {
    $sessionUser = (string) ($_SESSION['username'] ?? '');
    if ($sessionUser === '') {
        echo json_encode(['success' => false, 'error' => 'Session user not found']);
        exit();
    }
    if ($storeWideSave) {
        $cashierId = 'all';
        if ($cashierName === '' || strcasecmp($cashierName, $sessionUser) === 0) {
            $cashierName = trim($cashierName) !== '' ? $cashierName : 'All Staff';
        }
    } else {
        $cashierId = $sessionUser;
        if ($cashierName === 'All Staff' || $cashierName === '') {
            $cashierName = $sessionUser;
        }
    }
}

$isIndividualCashout = $storeWideSave ? 0 : (($cashierId !== 'all' && $cashierId !== '') ? 1 : 0);

$cashSalesExpected = floatval($input['cash_sales_expected'] ?? 0);
$cashOnHand = floatval($input['cash_on_hand'] ?? 0);
$overShort = floatval($input['over_short'] ?? 0);
$cardSalesExpected = floatval($input['card_sales_expected'] ?? 0);
$eftOnHand = floatval($input['eft_on_hand'] ?? 0);
$eftOverShort = floatval($input['eft_over_short'] ?? 0);
$unpaidCreditSales = floatval($input['unpaid_credit_sales'] ?? 0);
$openTabsBalance = floatval($input['open_tabs_balance'] ?? 0);
$unpaidTabs = floatval($input['unpaid_tabs'] ?? 0);
$creditReturns = floatval($input['credit_returns'] ?? 0);
$expenses = floatval($input['expenses'] ?? 0);
$cashBack = floatval($input['cash_back'] ?? 0);
$tips = floatval($input['tips'] ?? 0);
$hubbly = floatval($input['hubbly'] ?? 0);
$beerhouse = floatval($input['beerhouse'] ?? 0);
$voids = floatval($input['voids'] ?? 0);
$refunds = floatval($input['refunds'] ?? 0);
$totalItemsSold = floatval($input['total_items_sold'] ?? 0);
$createdBy = $_SESSION['username'] ?? 'Staff';
$notes = $input['notes'] ?? null;
if (!empty($input['receipt_snapshot']) && is_array($input['receipt_snapshot'])) {
    $snapshot = $input['receipt_snapshot'];
    $snapshot['printed_by'] = $snapshot['printed_by'] ?? $createdBy;
    $notes = json_encode(['receipt_snapshot' => $snapshot], JSON_UNESCAPED_UNICODE);
}

try {
    $sql = "INSERT INTO cashup_records (
        cashup_date,
        cashier_id,
        cashier_name,
        is_individual_cashout,
        cash_sales_expected,
        cash_on_hand,
        over_short,
        card_sales_expected,
        eft_on_hand,
        eft_over_short,
        unpaid_credit_sales,
        open_tabs_balance,
        unpaid_tabs,
        credit_returns,
        expenses,
        cash_back,
        tips,
        hubbly,
        beerhouse,
        voids,
        refunds,
        total_items_sold,
        created_by,
        created_at,
        notes
    ) VALUES (
        :cashup_date,
        :cashier_id,
        :cashier_name,
        :is_individual_cashout,
        :cash_sales_expected,
        :cash_on_hand,
        :over_short,
        :card_sales_expected,
        :eft_on_hand,
        :eft_over_short,
        :unpaid_credit_sales,
        :open_tabs_balance,
        :unpaid_tabs,
        :credit_returns,
        :expenses,
        :cash_back,
        :tips,
        :hubbly,
        :beerhouse,
        :voids,
        :refunds,
        :total_items_sold,
        :created_by,
        :created_at,
        :notes
    )";

    $stmt = $db->prepare($sql);
    $stmt->bindParam(':cashup_date', $cashupDate);
    $stmt->bindParam(':cashier_id', $cashierId);
    $stmt->bindParam(':cashier_name', $cashierName);
    $stmt->bindParam(':is_individual_cashout', $isIndividualCashout, PDO::PARAM_INT);
    $stmt->bindParam(':cash_sales_expected', $cashSalesExpected);
    $stmt->bindParam(':cash_on_hand', $cashOnHand);
    $stmt->bindParam(':over_short', $overShort);
    $stmt->bindParam(':card_sales_expected', $cardSalesExpected);
    $stmt->bindParam(':eft_on_hand', $eftOnHand);
    $stmt->bindParam(':eft_over_short', $eftOverShort);
    $stmt->bindParam(':unpaid_credit_sales', $unpaidCreditSales);
    $stmt->bindParam(':open_tabs_balance', $openTabsBalance);
    $stmt->bindParam(':unpaid_tabs', $unpaidTabs);
    $stmt->bindParam(':credit_returns', $creditReturns);
    $stmt->bindParam(':expenses', $expenses);
    $stmt->bindParam(':cash_back', $cashBack);
    $stmt->bindParam(':tips', $tips);
    $stmt->bindParam(':hubbly', $hubbly);
    $stmt->bindParam(':beerhouse', $beerhouse);
    $stmt->bindParam(':voids', $voids);
    $stmt->bindParam(':refunds', $refunds);
    $stmt->bindParam(':total_items_sold', $totalItemsSold);
    $stmt->bindParam(':created_by', $createdBy);
    $createdAt = app_date('Y-m-d H:i:s');
    $stmt->bindParam(':created_at', $createdAt);
    $stmt->bindParam(':notes', $notes);
    $stmt->execute();

    echo json_encode([
        'success' => true,
        'message' => 'Cash-up record saved successfully',
        'record_id' => $db->lastInsertId(),
        'date' => $cashupDate,
        'cashier' => $cashierName,
    ]);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => 'Failed to save: ' . $e->getMessage()]);
}
