<?php
session_start();

// Set timezone to Central Africa Time (CAT)
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header("Location: ../");
    exit();
}

require_once __DIR__ . '/../includes/report_request_input.php';
require_once __DIR__ . '/../includes/report_product_filter_request.php';

// Get parameters (POST for large product lists; GET still supported)
$reportType = reportRequestString('report_type');
$startDateRaw = reportRequestString('start_date', date('Y-m-d') . 'T00:00');
$endDateRaw = reportRequestString('end_date', date('Y-m-d') . 'T23:59');
$cashierId = reportRequestString('cashier_id');
$terminalMac = reportRequestString('terminal_mac');
$creditorId = reportRequestString('creditor_id');
$category = reportRequestString('category');
$reportProductFilters = reportProductFiltersFromRequest();
$supplierId = reportRequestString('supplier_id');
$profitLossCostMethod = reportRequestString('cost_method', 'sale') === 'current' ? 'current' : 'sale';

function parseReportDateTime($input, $isEnd = false) {
    $input = trim(str_replace('T', ' ', urldecode((string) $input)));
    if ($input === '') {
        return date('Y-m-d') . ($isEnd ? ' 23:59:59' : ' 00:00:00');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
        return $input . ($isEnd ? ' 23:59:59' : ' 00:00:00');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $input)) {
        return $input . ($isEnd ? ':59' : ':00');
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $input)) {
        return $input;
    }
    return date('Y-m-d') . ($isEnd ? ' 23:59:59' : ' 00:00:00');
}

$startDateTime = parseReportDateTime($startDateRaw, false);
$endDateTime = parseReportDateTime($endDateRaw, true);
$startDate = substr($startDateTime, 0, 10);
$endDate = substr($endDateTime, 0, 10);

require_once __DIR__ . '/../purchase_order_lib.php';
require_once __DIR__ . '/../ensure_purchase_order_schema.php';
require_once __DIR__ . '/../terminal_helper.php';
require_once __DIR__ . '/../receipt_payment_helper.php';

// Database connections
try {
    $db = new PDO('sqlite:../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $userDb = new PDO('sqlite:../user.db');
    $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $infoDb = new PDO('sqlite:../info.db');
    $infoDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    require_once __DIR__ . '/../medical_aid_lib.php';
    medicalAidBootstrap();
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

require_once __DIR__ . '/../ensure_product_report_schema.php';
require_once __DIR__ . '/../includes/report_line_item_filter.php';
require_once __DIR__ . '/../includes/report_line_revenue_helper.php';
require_once __DIR__ . '/../includes/report_order_items_lib.php';
ensureProductReportSchema($db);

$reportLineItemCombined = reportLineItemWhereInclude('combined.product_name');
$reportLineItemOi = reportLineItemWhereInclude('oi.product_name');
$reportLineItemCsi = reportLineItemWhereInclude('csi.product_name');
$reportProductWhere = reportProductWhereInclude();
$reportProductWhereP = reportProductWhereInclude('p');

$reportProductFilters = reportCollapseProductFiltersIfAllSelected($db, $reportProductFilters, $category, $reportProductWhere);
$reportProductFilter = reportProductFilterSummaryLabel($reportProductFilters);

require_once __DIR__ . '/../report_amount_override_helper.php';
$reportScope = raoBuildReportScope(
    $reportType,
    $startDateTime,
    $endDateTime,
    $cashierId,
    $terminalMac,
    $creditorId,
    $category,
    $supplierId
);
$reportAmountOverrides = raoLoadActiveOverrides($db, $reportScope);

// Get business info
$businessInfo = [];
try {
    $businessInfo = $infoDb->query("SELECT * FROM business_info LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $businessInfo = ['name' => 'POS System', 'address' => '', 'phone' => ''];
}

$businessName = $businessInfo['name'] ?? 'POS System';
$businessAddress = $businessInfo['address'] ?? '';
$businessPhone = $businessInfo['phone'] ?? '';

require_once __DIR__ . '/../business_day_helper.php';
require_once __DIR__ . '/../cash_transactions_totals_helper.php';
require_once __DIR__ . '/../includes/sales_report_cashier_filter.php';
require_once __DIR__ . '/../sales_report_helper.php';

// Get closing time for business day calculations
$closingTime = $businessInfo['closing_time'] ?? '00:00';
$isAfterMidnight = bdIsOvernightClosing($closingTime);

// Date/time WHERE clause generator
function getDateTimeWhereClause($dateField, $startDateTime, $endDateTime) {
    if (empty($startDateTime) || empty($endDateTime)) {
        return "1=1";
    }
    return "$dateField >= '$startDateTime' AND $dateField <= '$endDateTime'";
}

require_once __DIR__ . '/../includes/report_datetime_filter.php';

// Legacy business day WHERE clause (kept for getCashDataForDate)
function getBusinessDayWhereClause($dateField, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    if (empty($startDate) || empty($endDate)) {
        return "1=1";
    }

    $start = new DateTime($startDate);
    $end = new DateTime($endDate);
    $daysDiff = $start->diff($end)->days;

    if ($daysDiff > 7) {
        $endPlusOne = date('Y-m-d', strtotime($endDate . ' +1 day'));
        return "DATE($dateField) >= '$startDate' AND DATE($dateField) <= '$endPlusOne'";
    }

    return bdDateRangeWhereSql($dateField, $startDate, $endDate, $closingTime, (bool) $isAfterMidnight);
}

// Format currency
function formatCurrency($amount) {
    return number_format((float)$amount, 2);
}

/** Print HTML for a table cell: each line item with qty and line total (price is line total in DB). */
function renderTransactionItemsCell(array $items): void {
    if ($items === []) {
        echo '—';
        return;
    }
    echo '<div class="tx-items">';
    foreach ($items as $li) {
        $name = htmlspecialchars((string) ($li['product_name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $qty = (int) ($li['quantity'] ?? 0);
        $lineTotal = formatCurrency($li['price'] ?? 0);
        echo '<div class="tx-item-line">' . $name . ' ×' . $qty . ' — N$' . $lineTotal . '</div>';
    }
    echo '</div>';
}

/**
 * Parse void_transactions.items (JSON from POS / deleted-order snapshot, or legacy text).
 * @return list<array{product_name: string, quantity: float|int, price: float}>
 */
function parseVoidTransactionItemsField(?string $itemsField): array {
    require_once __DIR__ . '/../void_transaction_helper.php';

    return void_transaction_items_lines_for_display($itemsField);
}

/** Line items cell for voids (supports fractional quantities). */
function renderVoidLineItemsCell(array $items): void {
    if ($items === []) {
        echo '—';
        return;
    }
    echo '<div class="tx-items">';
    foreach ($items as $li) {
        $name = htmlspecialchars((string) ($li['product_name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $q = $li['quantity'] ?? 1;
        if (is_numeric($q)) {
            $qf = (float) $q;
            $qtyStr = (abs(fmod($qf, 1.0)) < 1e-6) ? (string) (int) $qf : rtrim(rtrim(sprintf('%.3f', $qf), '0'), '.');
        } else {
            $qtyStr = '1';
        }
        $lineTotal = formatCurrency($li['price'] ?? 0);
        echo '<div class="tx-item-line">' . $name . ' ×' . $qtyStr . ' — N$' . $lineTotal . '</div>';
    }
    echo '</div>';
}

function voidSourceLabel(?string $voidSource): string {
    $s = $voidSource ?? 'void';
    $map = [
        'void' => 'Void',
        'reversed' => 'Reversed transaction',
        'cancelled' => 'Cancelled transaction',
        'deleted_order' => 'Deleted order',
        'deleted_credit' => 'Deleted credit',
        'voided_tab' => 'Voided tab',
        'voided_tab_item' => 'Voided tab item',
        'deleted_tab' => 'Deleted tab',
        'deleted_tab_item' => 'Deleted tab item',
    ];
    return $map[$s] ?? ucfirst(str_replace('_', ' ', $s));
}

// Get cash data for one business day (includes all fields from admin/get_cashup_data.php)
function getCashDataForDate($db, $selectedDate, $closingTime, $isAfterMidnight) {
    $nextBusinessDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
    $eftTableExists = false;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn() !== false;
    } catch (PDOException $e) {
    }
    $isOvernight = (bool) $isAfterMidnight;
    $bdWhereCreated = bdSingleDayWhereSql('created_at', ':d', ':nbd', $closingTime, $isOvernight);
    $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':d', ':nbd', $closingTime, $isOvernight);
    $bdWherePayment = bdSingleDayWhereSql('p.payment_date', ':d', ':nbd', $closingTime, $isOvernight);
    $bdWhereEPayment = bdSingleDayWhereSql('ep.payment_date', ':d', ':nbd', $closingTime, $isOvernight);
    $bdWhereOpened = bdSingleDayWhereSql('opened_at', ':d', ':nbd', $closingTime, $isOvernight);
    $bdWhereVoided = bdSingleDayWhereSql('voided_at', ':d', ':nbd', $closingTime, $isOvernight);
    $dayParams = [':d' => $selectedDate, ':nbd' => $nextBusinessDay];
    
    // 1. Cash in (deposits)
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
        WHERE type='cash-in' AND ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $totalCashIn = (float)$stmt->fetchColumn();
    
    // 2. Cash sales (orders with no EFT, or sum(total - eft) if mixed)
    if ($eftTableExists) {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(
                o.total - COALESCE((SELECT SUM(amount) FROM eft_payments ep WHERE ep.order_id = o.id), 0)
            ), 0) FROM orders o
            WHERE ($bdWhereOCreated)
        ");
    } else {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(total), 0) FROM orders
            WHERE ($bdWhereCreated)
        ");
    }
    $stmt->execute($dayParams);
    $totalCashSales = (float)$stmt->fetchColumn();
    
    // 3. Credit payments (cash received against credit sales)
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(p.amount), 0) FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE cs.payment_status = 'paid' AND ($bdWherePayment)
    ");
    $stmt->execute($dayParams);
    $totalCreditPayments = (float)$stmt->fetchColumn();
    
    // 4. Cash out (withdrawals)
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
        WHERE type='cash-out' AND ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $totalCashOut = (float)$stmt->fetchColumn();
    
    // 5. Card Sales Expected (EFT payments)
    $cardSalesExpected = 0;
    if ($eftTableExists) {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(ep.amount), 0) FROM eft_payments ep
            JOIN orders o ON ep.order_id = o.id
            WHERE ($bdWhereEPayment)
        ");
        $stmt->execute($dayParams);
        $cardSalesExpected = (float)$stmt->fetchColumn();
    }
    
    // 6. Unpaid Credit Sales
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM credit_sales
        WHERE payment_status = 'unpaid' AND ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $unpaidCreditSales = (float)$stmt->fetchColumn();
    
    // 7. Open Tabs Balance
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(current_balance), 0) FROM tabs
        WHERE status = 'open' AND ($bdWhereOpened)
    ");
    $stmt->execute($dayParams);
    $openTabsBalance = (float)$stmt->fetchColumn();
    $unpaidTabs = $unpaidCreditSales + $openTabsBalance;
    
    // 8. Credit Returns
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(return_amount), 0) FROM credit_returns
        WHERE ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $creditReturnsAmount = (float)$stmt->fetchColumn();
    $creditReturns = $creditReturnsAmount + $totalCreditPayments;
    
    // 9. Expenses (excluding tips and cash back)
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
        WHERE type = 'cash-out' 
        AND (description NOT LIKE '%Tips%' AND description NOT LIKE '%Cash Back%' AND description NOT LIKE '%tip%' AND description NOT LIKE '%cash back%')
        AND ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $expenses = (float)$stmt->fetchColumn();
    
    // 10. Cash Back (system value)
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
        WHERE type = 'cash-out' 
        AND (description LIKE '%Cash Back%' OR description LIKE '%cash back%')
        AND ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $cashBackSystem = (float)$stmt->fetchColumn();
    
    // 11. Tips (system value) — from tips table only (never cash-out)
    $tipsSystem = 0;
    try {
        if ($db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='tips'")->fetchColumn()) {
            $stmt = $db->prepare("
                SELECT COALESCE(SUM(amount), 0) FROM tips
                WHERE ($bdWhereCreated)
            ");
            $stmt->execute($dayParams);
            $tipsSystem = (float) $stmt->fetchColumn();
        }
    } catch (PDOException $e) {
        $tipsSystem = 0;
    }
    
    // 12. Voids
    $voids = 0;
    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(total), 0) FROM void_transactions
            WHERE ($bdWhereVoided) AND " . voidTransactionsSqlPosVoidsReportScope() . "
        ");
        $stmt->execute($dayParams);
        $voids = (float)$stmt->fetchColumn();
    } catch (PDOException $e) {
        // Table might not exist
    }
    
    // 13. Refunds
    $refunds = 0;
    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(total_amount), 0) FROM refunds
            WHERE ($bdWhereCreated)
        ");
        $stmt->execute($dayParams);
        $refunds = (float)$stmt->fetchColumn();
    } catch (PDOException $e) {
        // Table might not exist
    }
    
    // 14. Total Items Sold
    $stmt = $db->prepare("
        SELECT COALESCE(SUM(total), 0) FROM orders
        WHERE ($bdWhereCreated)
    ");
    $stmt->execute($dayParams);
    $totalItemsSold = (float)$stmt->fetchColumn();
    
    $cashInTill = $totalCashIn + $totalCashSales + $totalCreditPayments - $totalCashOut;
    
    return [
        'totalCashIn' => $totalCashIn,
        'totalCashSales' => $totalCashSales,
        'totalCreditPayments' => $totalCreditPayments,
        'totalCashOut' => $totalCashOut,
        'cashInTill' => $cashInTill,
        'totalCashReceived' => $totalCashIn + $totalCashSales + $totalCreditPayments,
        'cardSalesExpected' => $cardSalesExpected,
        'unpaidCreditSales' => $unpaidCreditSales,
        'openTabsBalance' => $openTabsBalance,
        'unpaidTabs' => $unpaidTabs,
        'creditReturns' => $creditReturns,
        'expenses' => $expenses,
        'cashBackSystem' => $cashBackSystem,
        'tipsSystem' => $tipsSystem,
        'voids' => $voids,
        'refunds' => $refunds,
        'totalItemsSold' => $totalItemsSold
    ];
}

// Get report title
function getReportTitle($type) {
    $titles = [
        'sales' => 'Sales Report',
        'daily_sales' => 'Daily Sales Report',
        'monthly_sales' => 'Monthly Sales Report',
        'plu' => 'PLU Report',
        'item_sales' => 'Item Sales Report',
        'cash_sales' => 'Cash Sales Report',
        'card_sales' => 'Card Sales Report',
        'payment_summary' => 'Payment Summary Report',
        'cashup' => 'Cash-Up Report',
        'credit_sales' => 'Credit Sales Report',
        'outstanding_credit' => 'Outstanding Credit Report',
        'tabs' => 'Tabs Report',
        'medical_aid' => 'Medical Aid Report',
        'medical_aid_sales' => 'Medical Aid Sales Report',
        'medical_aid_payments' => 'Medical Aid Payments Report',
        'expenses' => 'Expenses Report',
        'current_stock' => 'Current Stock Report',
        'stock_movement' => 'Stock Movement Report',
        'low_stock' => 'Low Stock Report',
        'stock_variance' => 'Stock Variance Report',
        'refunds' => 'Refunds Report',
        'voids' => 'Voids Report',
        'reversed_transactions' => 'Reversed Transactions Report',
        'tabs_history' => 'Tabs History Report',
        'cashier_sales' => 'Cashier Sales Report',
        'terminal_sales' => 'Terminal Sales Report',
        'gratuity' => 'Tips Report',
        'tips' => 'Tips Report',
        'shift' => 'Shift Report',
        'profit_loss' => 'Profit & Loss Report',
        'audit_log' => 'Audit Log Report',
        'vat' => 'VAT Report',
        'supplier_receiving' => 'Receiving by Supplier Report',
        'price_cost_changes' => 'Price & Cost Changes Report',
    ];
    return $titles[$type] ?? 'Report';
}

function formatReportDateRange($startDateTime, $endDateTime) {
    $startTs = strtotime($startDateTime);
    $endTs = strtotime($endDateTime);
    $startDay = date('Y-m-d', $startTs);
    $endDay = date('Y-m-d', $endTs);

    if ($startDateTime === $endDateTime) {
        return date('F j, Y g:i A', $startTs);
    }
    if ($startDay === $endDay) {
        return date('F j, Y', $startTs) . ' ' . date('g:i A', $startTs) . ' - ' . date('g:i A', $endTs);
    }
    return date('M j, Y g:i A', $startTs) . ' - ' . date('M j, Y g:i A', $endTs);
}

// Generate report data based on type
$reportData = [];
$reportTitle = getReportTitle($reportType);
$dateRange = formatReportDateRange($startDateTime, $endDateTime);

$whereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);

switch ($reportType) {
    case 'sales':
    case 'daily_sales':
    case 'monthly_sales':
        $salesCashierContext = salesReportResolveCashierContext($userDb, $cashierId);
        // Get orders
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $ordersWhereClause = salesReportAppendCashierSql(
            $db,
            $ordersWhereClause,
            'o.cashier_id',
            $salesCashierContext['username'],
            $salesCashierContext['user_id']
        );
        $creditWhereClause = getDateTimeWhereClause('cs.created_at', $startDateTime, $endDateTime);
        $creditWhereClause = salesReportAppendCashierSql(
            $db,
            $creditWhereClause,
            'cs.cashier_id',
            $salesCashierContext['username'],
            $salesCashierContext['user_id']
        );
        $ordersQuery = $db->prepare("
            SELECT o.id, o.total, o.cash_received, o.created_at, o.cashier_id, o.tab_name,
                   COALESCE(o.gratuity_amount, 0) AS gratuity_amount,
                   COALESCE(o.cashier_id, 'Unknown') as cashier_name
            FROM orders o
            WHERE ($ordersWhereClause)
            ORDER BY o.created_at DESC
        ");
        $ordersQuery->execute();
        $orders = $ordersQuery->fetchAll(PDO::FETCH_ASSOC);

        $lineItemFilterActive = reportLineItemFilterActive($category, $reportProductFilters);
        $orderItemsStmt = $db->prepare("
            SELECT oi.product_name, oi.quantity, oi.price, p.category
            FROM order_items oi
            LEFT JOIN products p ON oi.product_name = p.name
            WHERE oi.order_id = ?
        ");
        $eftStmt = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM eft_payments WHERE order_id = ?");
        $eftRefStmt = $db->prepare('SELECT transaction_ref FROM eft_payments WHERE order_id = ? ORDER BY id DESC LIMIT 1');

        $filteredOrders = [];
        foreach ($orders as $order) {
            $orderItemsStmt->execute([$order['id']]);
            $itemRows = $orderItemsStmt->fetchAll(PDO::FETCH_ASSOC);

            $eftStmt->execute([$order['id']]);
            $eftAmount = (float) $eftStmt->fetchColumn();
            $origTotal = (float) $order['total'];

            $eftRefStmt->execute([$order['id']]);
            $transactionRef = trim((string) ($eftRefStmt->fetchColumn() ?: ''));
            $itemRows = report_enrich_order_item_rows(
                $db,
                (int) $order['id'],
                $itemRows,
                isset($order['tab_name']) ? (string) $order['tab_name'] : null,
                $transactionRef !== '' ? $transactionRef : null,
                $origTotal,
                isset($order['created_at']) ? (string) $order['created_at'] : null,
                isset($order['cashier_id']) ? (string) $order['cashier_id'] : null,
                $eftAmount
            );
            if ($lineItemFilterActive) {
                $itemRows = report_attach_product_categories($db, $itemRows);
            }

            if ($lineItemFilterActive) {
                $catItems = [];
                foreach ($itemRows as $row) {
                    if (reportLineItemMatches($row, $category, $reportProductFilters)) {
                        $catItems[] = $row;
                    }
                }
                if (count($catItems) === 0) {
                    continue;
                }
                $categorySubtotal = 0.0;
                foreach ($catItems as $ci) {
                    $categorySubtotal += (float) $ci['price'];
                }
                $ratio = ($origTotal > 0) ? ($categorySubtotal / $origTotal) : 0.0;
                $order['total'] = $categorySubtotal;
                $order['eft_amount'] = round($eftAmount * $ratio, 2);
                $order['cash_amount'] = round($categorySubtotal - $order['eft_amount'], 2);
                $order['filtered_gratuity'] = round((float) ($order['gratuity_amount'] ?? 0) * $ratio, 2);
                $order['items'] = array_map(static function ($row) {
                    return [
                        'product_name' => $row['product_name'],
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                    ];
                }, $catItems);
            } else {
                $order['eft_amount'] = $eftAmount;
                $order['cash_amount'] = $origTotal - $eftAmount;
                $order['items'] = array_map(static function ($row) {
                    return [
                        'product_name' => $row['product_name'],
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                    ];
                }, $itemRows);
            }
            if (!$lineItemFilterActive) {
                if (count($order['items'] ?? []) === 0 && salesReportIsCashBackOrder($db, (int) $order['id'])) {
                    $order['order_type'] = 'cash_back';
                    $order['items'] = [[
                        'product_name' => 'Cash Back',
                        'quantity' => 1,
                        'price' => (float) $order['total'],
                    ]];
                } else {
                    salesReportAnnotateOrder($order, $itemRows);
                }
            }
            $filteredOrders[] = $order;
        }
        $orders = $filteredOrders;

        $cashTotal = 0;
        $cardTotal = 0;
        foreach ($orders as $order) {
            $cashTotal += $order['cash_amount'];
            $cardTotal += $order['eft_amount'];
        }

        // Get credit sales
        $creditQuery = $db->prepare("
            SELECT cs.*, c.name as creditor_name
            FROM credit_sales cs
            LEFT JOIN creditors c ON cs.creditor_id = c.id
            WHERE ($creditWhereClause)
            ORDER BY cs.created_at DESC
        ");
        $creditQuery->execute();
        $creditSalesRaw = $creditQuery->fetchAll(PDO::FETCH_ASSOC);

        $creditItemsStmt = $db->prepare("
            SELECT csi.product_name, csi.quantity, csi.price, p.category
            FROM credit_sale_items csi
            LEFT JOIN products p ON csi.product_name = p.name
            WHERE csi.sale_id = ?
        ");

        $creditSales = [];
        foreach ($creditSalesRaw as $sale) {
            if ($lineItemFilterActive) {
                $creditItemsStmt->execute([$sale['id']]);
                $crows = $creditItemsStmt->fetchAll(PDO::FETCH_ASSOC);
                $catRows = [];
                foreach ($crows as $row) {
                    if (reportLineItemMatches($row, $category, $reportProductFilters)) {
                        $catRows[] = $row;
                    }
                }
                if (count($catRows) === 0) {
                    continue;
                }
                $categorySubtotal = 0.0;
                foreach ($catRows as $cr) {
                    $categorySubtotal += (float) $cr['price'];
                }
                $origCreditTotal = (float) $sale['total_amount'];
                $ratio = ($origCreditTotal > 0) ? ($categorySubtotal / $origCreditTotal) : 0.0;
                $sale['total_amount'] = $categorySubtotal;
                $sale['paid_amount'] = round((float) $sale['paid_amount'] * $ratio, 2);
                $outstanding = $sale['total_amount'] - $sale['paid_amount'];
                if ($outstanding <= 0.005) {
                    $sale['payment_status'] = 'paid';
                } elseif ($sale['paid_amount'] > 0) {
                    $sale['payment_status'] = 'partial';
                } else {
                    $sale['payment_status'] = 'unpaid';
                }
                $sale['items'] = array_map(static function ($r) {
                    return [
                        'product_name' => $r['product_name'],
                        'quantity' => $r['quantity'],
                        'price' => $r['price'],
                    ];
                }, $catRows);
            }
            $creditSales[] = $sale;
        }

        if (!$lineItemFilterActive) {
            $csiPlainStmt = $db->prepare("SELECT product_name, quantity, price FROM credit_sale_items WHERE sale_id = ?");
            foreach ($creditSales as &$cs) {
                $csiPlainStmt->execute([$cs['id']]);
                $cs['items'] = $csiPlainStmt->fetchAll(PDO::FETCH_ASSOC);
            }
            unset($cs);
        }

        $creditIssuedTotal = round(array_sum(array_column($creditSales, 'total_amount')), 2);
        $creditPaid = round(array_sum(array_column($creditSales, 'paid_amount')), 2);
        $creditOutstandingTotal = salesReportSumCreditOutstanding($creditSales);
        $creditTotal = $creditOutstandingTotal;

        $salesGrandTotal = $cashTotal + $cardTotal + $creditTotal;

        $orderCashGrossTotal = $cashTotal;
        $orderCardGrossTotal = $cardTotal;
        $salesCashierUnset = trim((string) $cashierId) === '' || $cashierId === 'all';
        $openingTime = $businessInfo['opening_time'] ?? bdLoadBusinessHoursContext()['opening_time'] ?? null;
        $businessDayContext = [
            'closing_time' => $closingTime,
            'is_overnight' => (bool) $isAfterMidnight,
            'opening_time' => $openingTime,
        ];
        $storeBusinessContext = null;
        if (!$lineItemFilterActive && $salesCashierUnset) {
            $storeBusinessContext = [
                'use_daily_report_totals' => true,
                'closing_time' => $closingTime,
                'is_overnight' => (bool) $isAfterMidnight,
                'opening_time' => $openingTime,
            ];
        }

        if ($lineItemFilterActive) {
            $dailyBreakdown = buildSalesReportDailyBreakdownFromFilteredSales(
                $orders,
                $creditSales,
                $startDateTime,
                $endDateTime,
                $db,
                $closingTime,
                (bool) $isAfterMidnight,
                $openingTime
            );
        } else {
            $dailyBreakdown = buildSalesReportDailyBreakdown(
                $db,
                $startDateTime,
                $endDateTime,
                $salesCashierContext['username'],
                $salesCashierContext['user_id'],
                $storeBusinessContext,
                $businessDayContext
            );
        }

        if (!$lineItemFilterActive && $salesCashierUnset) {
            $cashTotal = (float) ($dailyBreakdown['totals']['cash_sales'] ?? $cashTotal);
            $cardTotal = (float) ($dailyBreakdown['totals']['card_sales'] ?? $cardTotal);
            $creditTotal = (float) ($dailyBreakdown['totals']['credit_sales'] ?? $creditTotal);
        } elseif (!$lineItemFilterActive && !$salesCashierUnset) {
            $cashTotal = (float) ($dailyBreakdown['totals']['cash_sales'] ?? $cashTotal);
            $cardTotal = (float) ($dailyBreakdown['totals']['card_sales'] ?? $cardTotal);
            $creditTotal = (float) ($dailyBreakdown['totals']['credit_sales'] ?? $creditTotal);
        }

        $skipCreditPaymentCollections = $lineItemFilterActive
            || $storeBusinessContext !== null
            || !$salesCashierUnset;
        salesReportAttachCreditPaymentCollections(
            $db,
            $dailyBreakdown,
            $startDateTime,
            $endDateTime,
            $salesCashierContext['username'],
            $salesCashierContext['user_id'],
            $skipCreditPaymentCollections
        );

        $creditPaymentCollections = fetchSalesReportCreditPaymentsForPeriod(
            $db,
            $startDateTime,
            $endDateTime,
            $salesCashierContext['username'],
            $salesCashierContext['user_id']
        );

        $adjustedGrandTotal = $dailyBreakdown['totals']['adjusted_grand_total'];
        $salesGrandTotal = round($cashTotal + $cardTotal + $creditTotal, 2);

        if ($lineItemFilterActive) {
            $salesBreakdown = buildSalesReportBreakdownFromFilteredSales($orders, $creditSales);
        } else {
            $salesBreakdown = buildSalesReportBreakdown($db, $ordersWhereClause, $startDateTime, $endDateTime);
        }

        $orderIds = [];
        foreach ($orders as $ord) {
            $orderIds[(int) ($ord['id'] ?? 0)] = true;
        }
        foreach ($salesBreakdown['cash_back_orders'] ?? [] as $cbOrder) {
            $cbId = (int) ($cbOrder['id'] ?? 0);
            if ($cbId > 0 && isset($orderIds[$cbId])) {
                continue;
            }
            $orders[] = $cbOrder;
            if ($cbId > 0) {
                $orderIds[$cbId] = true;
            }
        }

        $reportData = [
            'orders' => $orders,
            'credit_sales' => $creditSales,
            'daily' => $dailyBreakdown['days'],
            'cash_movements' => $dailyBreakdown['cash_movements'],
            'summary' => array_merge([
                'total_orders' => count($orders),
                'total_credit_sales' => count($creditSales),
                'cash_total' => $cashTotal,
                'order_cash_gross' => $orderCashGrossTotal,
                'order_card_gross' => $orderCardGrossTotal,
                'card_total' => $cardTotal,
                'credit_issued' => $creditIssuedTotal,
                'credit_total' => $creditTotal,
                'credit_paid' => $creditPaid,
                'credit_outstanding' => $creditOutstandingTotal,
                'sales_grand_total' => $salesGrandTotal,
                'cash_in_total' => $dailyBreakdown['totals']['cash_in_total'],
                'cash_out_total' => $dailyBreakdown['totals']['cash_out_total'],
                'grand_total' => $salesGrandTotal,
                'adjusted_grand_total' => $adjustedGrandTotal,
                'credit_payments_cash' => (float) ($creditPaymentCollections['cash'] ?? 0),
                'credit_payments_eft' => (float) ($creditPaymentCollections['eft'] ?? 0),
                'credit_payments_total' => round(
                    (float) ($creditPaymentCollections['cash'] ?? 0) + (float) ($creditPaymentCollections['eft'] ?? 0),
                    2
                ),
            ], $salesBreakdown),
        ];
        break;
        
    case 'plu':
        // Get all products with their PLU/barcode
        $categoryCondition = $category ? " AND category = " . $db->quote($category) : "";
        $productCondition = reportProductNameSqlCondition($db, $reportProductFilters, 'name');
        $productsQuery = $db->query("
            SELECT id, name, barcode, price, buying_price, quantity, category, restock_level
            FROM products
            WHERE {$reportProductWhere} $categoryCondition $productCondition
            ORDER BY name ASC
        ");
        $reportData = [
            'products' => $productsQuery->fetchAll(PDO::FETCH_ASSOC)
        ];
        break;
        
    case 'item_sales':
        $categoryCondition = $category ? " AND p.category = " . $db->quote($category) : "";
        $productCondition = reportProductNameSqlCondition($db, $reportProductFilters, 'combined.product_name');
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $creditWhereClause = getDateTimeWhereClause('cs.created_at', $startDateTime, $endDateTime);
        $oiLineRev = reportSqlOrderItemLineRevenue('oi');
        $csiLineRev = reportSqlCreditItemLineRevenue('csi');

        $itemsQuery = $db->prepare("
            SELECT 
                combined.product_name,
                SUM(combined.quantity) as total_quantity,
                SUM(combined.total_value) as total_value,
                CASE WHEN SUM(combined.quantity) > 0
                    THEN SUM(combined.total_value) * 1.0 / SUM(combined.quantity)
                    ELSE COALESCE(p.price, 0)
                END as unit_price,
                COALESCE(p.buying_price, 0) as unit_cost,
                COALESCE(p.category, 'Uncategorized') as category
            FROM (
                SELECT oi.product_name, oi.quantity, ($oiLineRev) as total_value
                FROM order_items oi
                JOIN orders o ON oi.order_id = o.id
                LEFT JOIN products p ON p.name = oi.product_name
                WHERE ($ordersWhereClause)
                UNION ALL
                SELECT csi.product_name, csi.quantity, ($csiLineRev) as total_value
                FROM credit_sale_items csi
                JOIN credit_sales cs ON csi.sale_id = cs.id
                LEFT JOIN products p ON p.name = csi.product_name
                WHERE ($creditWhereClause)
            ) combined
            LEFT JOIN products p ON combined.product_name = p.name
            WHERE {$reportLineItemCombined} $categoryCondition $productCondition
            GROUP BY combined.product_name
            ORDER BY total_quantity DESC
        ");
        $itemsQuery->execute();
        $items = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $totalQty = array_sum(array_column($items, 'total_quantity'));
        $totalValue = array_sum(array_column($items, 'total_value'));
        
        $reportData = [
            'items' => $items,
            'summary' => [
                'total_items' => count($items),
                'total_quantity' => $totalQty,
                'total_value' => $totalValue
            ]
        ];
        break;
        
    case 'cash_sales':
        // Get cash sales only
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $ordersQuery = $db->prepare("
            SELECT o.id, o.total, o.cash_received, o.created_at, o.cashier_id,
                   COALESCE((SELECT SUM(amount) FROM eft_payments WHERE order_id = o.id), 0) as eft_amount
            FROM orders o
            WHERE ($ordersWhereClause)
            ORDER BY o.created_at DESC
        ");
        $ordersQuery->execute();
        $orders = $ordersQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $lineItemFilterActive = reportLineItemFilterActive($category, $reportProductFilters);
        $oiCashStmt = $db->prepare("
            SELECT oi.product_name, oi.quantity, oi.price, p.category
            FROM order_items oi
            LEFT JOIN products p ON oi.product_name = p.name
            WHERE oi.order_id = ?
        ");
        
        // Filter to cash only and calculate cash amount
        $cashOrders = [];
        $totalCash = 0;
        foreach ($orders as $order) {
            $origTotal = (float) $order['total'];
            $eftAmount = (float) $order['eft_amount'];
            $cashAmount = $origTotal - $eftAmount;
            
            if ($cashAmount <= 0) {
                continue; // Skip orders with no cash component
            }
            
            $oiCashStmt->execute([$order['id']]);
            $itemRows = $oiCashStmt->fetchAll(PDO::FETCH_ASSOC);
            
            if ($lineItemFilterActive) {
                $catItems = [];
                foreach ($itemRows as $row) {
                    if (reportLineItemMatches($row, $category, $reportProductFilters)) {
                        $catItems[] = $row;
                    }
                }
                if (count($catItems) === 0) {
                    continue; // Skip orders with no items in the filtered category
                }
                $categorySubtotal = 0.0;
                foreach ($catItems as $ci) {
                    $categorySubtotal += (float) $ci['price'];
                }
                // Proportionally calculate cash amount for this category
                $ratio = ($origTotal > 0) ? ($categorySubtotal / $origTotal) : 0.0;
                $cashAmount = round($cashAmount * $ratio, 2);
                $order['cash_amount'] = $cashAmount;
                $order['items'] = array_map(static function ($row) {
                    return [
                        'product_name' => $row['product_name'],
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                    ];
                }, $catItems);
            } else {
                $order['cash_amount'] = $cashAmount;
                $order['items'] = array_map(static function ($row) {
                    return [
                        'product_name' => $row['product_name'],
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                    ];
                }, $itemRows);
            }
            
            if ($cashAmount > 0) {
                $cashOrders[] = $order;
                $totalCash += $cashAmount;
            }
        }
        
        $reportData = [
            'orders' => $cashOrders,
            'summary' => [
                'total_transactions' => count($cashOrders),
                'total_cash' => $totalCash
            ]
        ];
        break;
        
    case 'card_sales':
        // Get card/EFT sales only
        $whereClause = getDateTimeWhereClause('ep.payment_date', $startDateTime, $endDateTime);
        if (function_exists('tab_restore_backfill_tab_hist_order_items')) {
            tab_restore_backfill_tab_hist_order_items($db);
        }

        $eftQuery = $db->prepare("
            SELECT ep.*, o.total as order_total, o.created_at as order_date, o.tab_name, o.cashier_id AS order_cashier_id
            FROM eft_payments ep
            JOIN orders o ON ep.order_id = o.id
            WHERE ($whereClause)
            ORDER BY ep.payment_date DESC
        ");
        $eftQuery->execute();
        $eftPayments = $eftQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $lineItemFilterActive = reportLineItemFilterActive($category, $reportProductFilters);
        $oiCardStmt = $db->prepare("
            SELECT oi.product_name, oi.quantity, oi.price, p.category
            FROM order_items oi
            LEFT JOIN products p ON oi.product_name = p.name
            WHERE oi.order_id = ?
        ");
        
        $filteredPayments = [];
        $totalEft = 0;
        foreach ($eftPayments as $payment) {
            $oid = (int) $payment['order_id'];
            $oiCardStmt->execute([$oid]);
            $itemRows = $oiCardStmt->fetchAll(PDO::FETCH_ASSOC);
            $itemRows = report_enrich_order_item_rows(
                $db,
                $oid,
                $itemRows,
                isset($payment['tab_name']) ? (string) $payment['tab_name'] : null,
                isset($payment['transaction_ref']) ? (string) $payment['transaction_ref'] : null,
                (float) ($payment['order_total'] ?? 0),
                isset($payment['order_date']) ? (string) $payment['order_date'] : (isset($payment['payment_date']) ? (string) $payment['payment_date'] : null),
                isset($payment['order_cashier_id']) ? (string) $payment['order_cashier_id'] : (isset($payment['cashier_id']) ? (string) $payment['cashier_id'] : null),
                (float) ($payment['amount'] ?? 0)
            );
            if ($lineItemFilterActive) {
                $itemRows = report_attach_product_categories($db, $itemRows);
            }
            
            if ($lineItemFilterActive) {
                $catItems = [];
                foreach ($itemRows as $row) {
                    if (reportLineItemMatches($row, $category, $reportProductFilters)) {
                        $catItems[] = $row;
                    }
                }
                if (count($catItems) === 0) {
                    continue; // Skip payments with no items in the filtered category
                }
                $categorySubtotal = 0.0;
                foreach ($catItems as $ci) {
                    $categorySubtotal += (float) $ci['price'];
                }
                $orderTotal = (float) $payment['order_total'];
                // Proportionally calculate EFT amount for this category
                $ratio = ($orderTotal > 0) ? ($categorySubtotal / $orderTotal) : 0.0;
                $payment['amount'] = round((float) $payment['amount'] * $ratio, 2);
                $payment['items'] = array_map(static function ($row) {
                    return [
                        'product_name' => $row['product_name'],
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                    ];
                }, $catItems);
            } else {
                $payment['items'] = array_map(static function ($row) {
                    return [
                        'product_name' => $row['product_name'],
                        'quantity' => $row['quantity'],
                        'price' => $row['price'],
                    ];
                }, $itemRows);
            }
            
            if ($payment['amount'] > 0) {
                $payment['wallet_provider'] = normalize_eft_wallet_provider($payment['wallet_provider'] ?? null);
                $filteredPayments[] = $payment;
                $totalEft += (float) $payment['amount'];
            }
        }
        
        $reportData = [
            'payments' => $filteredPayments,
            'summary' => [
                'total_transactions' => count($filteredPayments),
                'total_eft' => $totalEft
            ]
        ];
        break;
        
    case 'payment_summary':
        $reportData = buildPaymentSummaryReportData(
            $db,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isAfterMidnight,
            $businessInfo['opening_time'] ?? null
        );
        break;
        
    case 'cashup':
        // Daily cash data (includes all fields from admin/get_cashup_data.php) for each day in range
        $dailyCash = [];
        $totals = [
            'totalCashIn' => 0, 'totalCashSales' => 0, 'totalCreditPayments' => 0, 'totalCashOut' => 0,
            'cashInTill' => 0, 'totalCashReceived' => 0, 'cardSalesExpected' => 0, 'unpaidCreditSales' => 0,
            'openTabsBalance' => 0, 'unpaidTabs' => 0, 'creditReturns' => 0, 'expenses' => 0,
            'cashBackSystem' => 0, 'tipsSystem' => 0, 'voids' => 0, 'refunds' => 0, 'totalItemsSold' => 0
        ];
        $current = new DateTime($startDate);
        $end = new DateTime($endDate);
        while ($current <= $end) {
            $d = $current->format('Y-m-d');
            $dayData = getCashDataForDate($db, $d, $closingTime, $isAfterMidnight);
            $dayData['date'] = $d;
            $dailyCash[] = $dayData;
            foreach (array_keys($totals) as $k) {
                if (isset($dayData[$k])) {
                    $totals[$k] += $dayData[$k];
                }
            }
            $current->modify('+1 day');
        }
        // Get all cash-out transactions (withdrawals) for the period
        $withdrawalsWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $withdrawalsCashierCondition = $cashierId ? " AND cashier_id = " . $db->quote($cashierId) : "";
        $withdrawalsQuery = $db->prepare("
            SELECT * FROM cash_transactions
            WHERE type = 'cash-out' AND ($withdrawalsWhereClause) $withdrawalsCashierCondition
            ORDER BY created_at DESC
        ");
        $withdrawalsQuery->execute();
        $withdrawals = $withdrawalsQuery->fetchAll(PDO::FETCH_ASSOC);
        
        // Also get cashup_records (recorded cash-ups) for the period
        $cashierCondition = $cashierId ? " AND cashier_id = " . $db->quote($cashierId) : "";
        $cashupQuery = $db->prepare("
            SELECT * FROM cashup_records
            WHERE cashup_date BETWEEN :start AND :end $cashierCondition
            ORDER BY cashup_date DESC, created_at DESC
        ");
        $cashupQuery->execute([':start' => $startDate, ':end' => $endDate]);
        $cashups = $cashupQuery->fetchAll(PDO::FETCH_ASSOC);
        $totalExpected = array_sum(array_column($cashups, 'cash_sales_expected'));
        $totalOnHand = array_sum(array_column($cashups, 'cash_on_hand'));
        $totalVariance = array_sum(array_column($cashups, 'over_short'));
        $reportData = [
            'cashups' => $cashups,
            'daily' => $dailyCash,
            'totals' => $totals,
            'withdrawals' => $withdrawals,
            'summary' => [
                'total_records' => count($cashups),
                'total_expected' => $totalExpected,
                'total_on_hand' => $totalOnHand,
                'total_variance' => $totalVariance
            ]
        ];
        break;
        
    case 'credit_sales':
        // Credit balances grouped by creditor (one row per customer)
        $creditorCondition = $creditorId ? " AND cs.creditor_id = " . $db->quote($creditorId) : "";
        $creditWhereClause = getDateTimeWhereClause('cs.created_at', $startDateTime, $endDateTime);
        $creditQuery = $db->prepare("
            SELECT
                cs.creditor_id,
                c.name as creditor_name,
                c.phone as creditor_phone,
                SUM(cs.total_amount) as total_amount,
                SUM(cs.paid_amount) as paid_amount,
                SUM(cs.total_amount - cs.paid_amount) as balance_owing,
                COUNT(cs.id) as transaction_count
            FROM credit_sales cs
            LEFT JOIN creditors c ON cs.creditor_id = c.id
            WHERE ($creditWhereClause) $creditorCondition
            GROUP BY cs.creditor_id
            ORDER BY balance_owing DESC, c.name ASC
        ");
        $creditQuery->execute();
        $creditSales = $creditQuery->fetchAll(PDO::FETCH_ASSOC);

        $totalAmount = array_sum(array_column($creditSales, 'total_amount'));
        $totalPaid = array_sum(array_column($creditSales, 'paid_amount'));
        $totalTransactions = array_sum(array_column($creditSales, 'transaction_count'));

        $reportData = [
            'sales' => $creditSales,
            'summary' => [
                'total_accounts' => count($creditSales),
                'total_transactions' => $totalTransactions,
                'total_amount' => $totalAmount,
                'total_paid' => $totalPaid,
                'total_outstanding' => $totalAmount - $totalPaid
            ]
        ];
        break;

    case 'outstanding_credit':
        // Outstanding balances grouped by creditor (one row per customer)
        $creditorCondition = $creditorId ? " AND cs.creditor_id = " . $db->quote($creditorId) : "";
        $creditQuery = $db->prepare("
            SELECT
                cs.creditor_id,
                c.name as creditor_name,
                c.phone as creditor_phone,
                SUM(cs.total_amount) as total_amount,
                SUM(cs.paid_amount) as paid_amount,
                SUM(cs.total_amount - cs.paid_amount) as outstanding,
                COUNT(cs.id) as transaction_count,
                MAX(cs.due_date) as latest_due_date
            FROM credit_sales cs
            LEFT JOIN creditors c ON cs.creditor_id = c.id
            WHERE (cs.total_amount - cs.paid_amount) > 0 $creditorCondition
            GROUP BY cs.creditor_id
            HAVING outstanding > 0
            ORDER BY outstanding DESC, c.name ASC
        ");
        $creditQuery->execute();
        $outstanding = $creditQuery->fetchAll(PDO::FETCH_ASSOC);

        $totalAmount = array_sum(array_column($outstanding, 'total_amount'));
        $totalPaid = array_sum(array_column($outstanding, 'paid_amount'));
        $totalOutstanding = array_sum(array_column($outstanding, 'outstanding'));

        $reportData = [
            'outstanding' => $outstanding,
            'summary' => [
                'total_accounts' => count($outstanding),
                'total_amount' => $totalAmount,
                'total_paid' => $totalPaid,
                'total_outstanding' => $totalOutstanding
            ]
        ];
        break;
        
    case 'tabs':
        // Get tabs
        $creditorCondition = $creditorId ? " AND t.creditor_id = " . $db->quote($creditorId) : "";
        $tabsWhereClause = getDateTimeWhereClause('t.opened_at', $startDateTime, $endDateTime);
        $tabsQuery = $db->prepare("
            SELECT t.*, c.name as creditor_name
            FROM tabs t
            LEFT JOIN creditors c ON t.creditor_id = c.id
            WHERE ($tabsWhereClause) $creditorCondition
            ORDER BY t.opened_at DESC
        ");
        $tabsQuery->execute();
        $tabs = $tabsQuery->fetchAll(PDO::FETCH_ASSOC);
        
        // Get items and payments for each tab
        foreach ($tabs as &$tab) {
            $itemsQuery = $db->prepare("SELECT product_name, quantity, price FROM tab_items WHERE tab_id = ?");
            $itemsQuery->execute([$tab['id']]);
            $tab['items'] = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
            
            $paymentsQuery = $db->prepare("SELECT amount, payment_method, payment_date FROM tab_payments WHERE tab_id = ?");
            $paymentsQuery->execute([$tab['id']]);
            $tab['payments'] = $paymentsQuery->fetchAll(PDO::FETCH_ASSOC);
        }
        
        $openTabs = array_filter($tabs, fn($t) => $t['status'] === 'open');
        $closedTabs = array_filter($tabs, fn($t) => $t['status'] === 'closed');
        $totalBalance = array_sum(array_column($tabs, 'current_balance'));
        
        $reportData = [
            'tabs' => $tabs,
            'summary' => [
                'total_tabs' => count($tabs),
                'open_tabs' => count($openTabs),
                'closed_tabs' => count($closedTabs),
                'total_balance' => $totalBalance
            ]
        ];
        break;

    case 'medical_aid':
    case 'medical_aid_sales':
    case 'medical_aid_payments':
        $maWhere = getDateTimeWhereClause('s.created_at', $startDateTime, $endDateTime);
        $salesQuery = $db->prepare("
            SELECT s.*, p.patient_name, p.scheme_name, p.member_number
            FROM medical_aid_sales s
            JOIN medical_aid_patients p ON p.id = s.patient_id
            WHERE ($maWhere)
            ORDER BY s.created_at DESC
        ");
        $salesQuery->execute();
        $maSales = $salesQuery->fetchAll(PDO::FETCH_ASSOC);

        $mpWhere = getDateTimeWhereClause('mp.created_at', $startDateTime, $endDateTime);
        $payQuery = $db->prepare("
            SELECT mp.*, p.patient_name, p.scheme_name
            FROM medical_aid_payments mp
            JOIN medical_aid_patients p ON p.id = mp.patient_id
            WHERE ($mpWhere)
            ORDER BY mp.created_at DESC
        ");
        $payQuery->execute();
        $maPaymentsList = $payQuery->fetchAll(PDO::FETCH_ASSOC);

        $outstanding = 0.0;
        foreach ($maSales as $s) {
            if (in_array($s['payment_status'], ['unpaid', 'partial'], true)) {
                $outstanding += (float) $s['total_amount'] - (float) $s['paid_amount'];
            }
        }
        $paymentsSum = array_sum(array_map(fn($p) => (float) $p['amount'], $maPaymentsList));

        $reportData = [
            'sales' => $maSales,
            'payments' => $maPaymentsList,
            'summary' => [
                'total_sales' => count($maSales),
                'outstanding' => $outstanding,
                'payments_received' => $paymentsSum,
            ],
            'report_subtype' => $reportType,
        ];
        break;
        
    case 'expenses':
        // Get expenses (cash-out transactions)
        $expWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $expensesQuery = $db->prepare("
            SELECT * FROM cash_transactions
            WHERE type = 'cash-out' AND ($expWhereClause)
            ORDER BY created_at DESC
        ");
        $expensesQuery->execute();
        $expenses = $expensesQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $totalExpenses = array_sum(array_column($expenses, 'amount'));
        
        $reportData = [
            'expenses' => $expenses,
            'summary' => [
                'total_transactions' => count($expenses),
                'total_amount' => $totalExpenses
            ]
        ];
        break;
        
    case 'current_stock':
        // Get current stock
        $categoryCondition = $category ? " AND category = " . $db->quote($category) : "";
        $productCondition = reportProductNameSqlCondition($db, $reportProductFilters, 'name');
        $stockQuery = $db->query("
            SELECT id, name, quantity, price, buying_price, restock_level, category, barcode
            FROM products
            WHERE {$reportProductWhere} $categoryCondition $productCondition
            ORDER BY name ASC
        ");
        $products = $stockQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $totalItems = count($products);
        $totalQuantity = array_sum(array_column($products, 'quantity'));
        $totalValue = 0;
        $totalCost = 0;
        
        foreach ($products as $product) {
            $totalValue += $product['quantity'] * $product['price'];
            $totalCost += $product['quantity'] * ($product['buying_price'] ?? 0);
        }
        
        $reportData = [
            'products' => $products,
            'summary' => [
                'total_items' => $totalItems,
                'total_quantity' => $totalQuantity,
                'total_value' => $totalValue,
                'total_cost' => $totalCost
            ]
        ];
        break;
        
    case 'stock_movement':
        require_once __DIR__ . '/../includes/stock_movement_report_lib.php';
        $reportData = stockMovementBuildReportData($db, $startDateTime, $endDateTime, $reportProductWhereP);
        break;
        
    case 'low_stock':
        // Get low stock items
        $categoryCondition = $category ? " AND category = " . $db->quote($category) : "";
        $productCondition = reportProductNameSqlCondition($db, $reportProductFilters, 'name');
        $lowStockQuery = $db->query("
            SELECT id, name, quantity, restock_level, price, category,
                   (restock_level - quantity) as shortage
            FROM products
            WHERE quantity <= restock_level AND restock_level > 0
            AND {$reportProductWhere} $categoryCondition $productCondition
            ORDER BY shortage DESC
        ");
        $lowStock = $lowStockQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $reportData = [
            'products' => $lowStock,
            'summary' => [
                'total_low_stock' => count($lowStock)
            ]
        ];
        break;
        
    case 'stock_variance':
        // Get stock variance from daily stock summary
        $varianceQuery = $db->prepare("
            SELECT dss.*, p.name as product_name
            FROM daily_stock_summary dss
            JOIN products p ON dss.product_id = p.id
            WHERE dss.date BETWEEN :start AND :end
            AND {$reportProductWhereP}
            ORDER BY dss.date DESC, p.name ASC
        ");
        $varianceQuery->execute([':start' => $startDate, ':end' => $endDate]);
        $variance = $varianceQuery->fetchAll(PDO::FETCH_ASSOC);
        
        $reportData = [
            'variance' => $variance,
            'summary' => [
                'total_records' => count($variance)
            ]
        ];
        break;
        
    case 'refunds':
        // Get refunds - cashier_id now stores username directly
        $refundsWhereClause = getDateTimeWhereClause('r.created_at', $startDateTime, $endDateTime);
        $refundsQuery = $db->prepare("
            SELECT r.*, COALESCE(r.cashier_id, 'Unknown') as cashier_name
            FROM refunds r
            WHERE ($refundsWhereClause)
            ORDER BY r.created_at DESC
        ");
        $refundsQuery->execute();
        $refunds = $refundsQuery->fetchAll(PDO::FETCH_ASSOC);
        
        // Get items for each refund
        foreach ($refunds as &$refund) {
            $itemsQuery = $db->prepare("SELECT product_name, quantity, price FROM refund_items WHERE refund_id = ?");
            $itemsQuery->execute([$refund['id']]);
            $refund['items'] = $itemsQuery->fetchAll(PDO::FETCH_ASSOC);
        }
        
        $totalRefunds = array_sum(array_column($refunds, 'total_amount'));
        
        $reportData = [
            'refunds' => $refunds,
            'summary' => [
                'total_refunds' => count($refunds),
                'total_amount' => $totalRefunds
            ]
        ];
        break;
        
    case 'tabs_history':
    case 'voids':
    case 'reversed_transactions':
        $voidScope = 'voids';
        if ($reportType === 'tabs_history') {
            $voidScope = 'tabs_history';
        } elseif ($reportType === 'reversed_transactions') {
            $voidScope = 'reversed';
        }
        $voids = fetchVoidTransactionsForReport($db, $startDate, $endDate, $closingTime, (bool) $isAfterMidnight, $voidScope);

        foreach ($voids as &$v) {
            $v['line_items'] = parseVoidTransactionItemsField($v['items'] ?? null);
        }
        unset($v);
        
        $totalVoids = array_sum(array_column($voids, 'total'));
        
        $reportData = [
            'voids' => $voids,
            'summary' => [
                'total_voids' => count($voids),
                'total_amount' => $totalVoids
            ]
        ];
        break;
        
    case 'cashier_sales':
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $creditWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $creditDetailWhere = getDateTimeWhereClause('cs.created_at', $startDateTime, $endDateTime);
        $expensesWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $reportData = buildCashierSalesReportData(
            $db,
            $userDb,
            $ordersWhereClause,
            $creditWhereClause,
            $creditDetailWhere,
            $cashierId,
            $expensesWhereClause,
            [
                'start_datetime' => $startDateTime,
                'end_datetime' => $endDateTime,
                'closing_time' => $closingTime,
                'is_overnight' => $isAfterMidnight,
                'opening_time' => $businessInfo['opening_time'] ?? null,
            ]
        );
        break;

    case 'terminal_sales':
        $reportData = buildTerminalSalesReportData(
            $db,
            $startDateTime,
            $endDateTime,
            $closingTime,
            $isAfterMidnight,
            $businessInfo['opening_time'] ?? null,
            $terminalMac
        );
        break;

    case 'gratuity':
    case 'tips':
        require_once __DIR__ . '/../tips_report_helper.php';
        $tipsWhereClause = getDateTimeWhereClause('t.created_at', $startDateTime, $endDateTime);
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $reportData = buildTipsReportData($db, $userDb, $tipsWhereClause, $ordersWhereClause, $cashierId);
        break;

    case 'shift':
        // user_log.user_id stores username, not numeric id
        $cashierCondition = $cashierId ? " AND ul.user_id = " . $db->quote($cashierId) : "";
        $shiftQuery = $db->prepare("
            SELECT ul.*, CAST(ul.user_id AS TEXT) AS username
            FROM user_log ul
            WHERE ul.action_time >= :start AND ul.action_time <= :end $cashierCondition
            ORDER BY ul.action_time DESC
        ");
        try {
            $shiftQuery->execute([':start' => $startDateTime, ':end' => $endDateTime]);
            $shifts = $shiftQuery->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            // If user_log table doesn't exist or query fails
            $shifts = [];
        }
        
        $logins = array_filter($shifts, fn($s) => $s['action_type'] === 'login');
        $logouts = array_filter($shifts, fn($s) => $s['action_type'] === 'logout');
        
        $reportData = [
            'shifts' => $shifts,
            'summary' => [
                'total_logins' => count($logins),
                'total_logouts' => count($logouts)
            ]
        ];
        break;
        
    case 'profit_loss':
        // Get profit and loss data
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $creditWhereClause = getDateTimeWhereClause('cs.created_at', $startDateTime, $endDateTime);
        
        // Revenue from orders
        $revenueQuery = $db->prepare("SELECT COALESCE(SUM(total), 0) FROM orders o WHERE ($ordersWhereClause)");
        $revenueQuery->execute();
        $orderRevenue = $revenueQuery->fetchColumn();
        
        // Revenue from credit sales
        $creditRevenueQuery = $db->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM credit_sales cs WHERE ($creditWhereClause)");
        $creditRevenueQuery->execute();
        $creditRevenue = $creditRevenueQuery->fetchColumn();
        
        // Cost of goods sold: historical line-item cost by default, or current product cost when requested.
        $orderCostExpression = $profitLossCostMethod === 'current'
            ? 'COALESCE(p.buying_price, oi.buying_price, 0)'
            : 'COALESCE(oi.buying_price, p.buying_price, 0)';
        $creditCostExpression = $profitLossCostMethod === 'current'
            ? 'COALESCE(p.buying_price, csi.buying_price, 0)'
            : 'COALESCE(csi.buying_price, p.buying_price, 0)';
        $cogsQuery = $db->prepare("
            SELECT COALESCE(SUM(oi.quantity * {$orderCostExpression}), 0)
            FROM order_items oi
            JOIN orders o ON oi.order_id = o.id
            LEFT JOIN products p ON oi.product_name = p.name
            WHERE ($ordersWhereClause) AND {$reportLineItemOi}
        ");
        $cogsQuery->execute();
        $cogs = $cogsQuery->fetchColumn();
        
        // Credit sale COGS
        $creditCogsQuery = $db->prepare("
            SELECT COALESCE(SUM(csi.quantity * {$creditCostExpression}), 0)
            FROM credit_sale_items csi
            JOIN credit_sales cs ON csi.sale_id = cs.id
            LEFT JOIN products p ON csi.product_name = p.name
            WHERE ($creditWhereClause) AND {$reportLineItemCsi}
        ");
        $creditCogsQuery->execute();
        $creditCogs = $creditCogsQuery->fetchColumn();
        
        // Expenses
        $expWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $expQuery = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM cash_transactions WHERE type = 'cash-out' AND ($expWhereClause)");
        $expQuery->execute();
        $expenses = $expQuery->fetchColumn();
        
        // Refunds
        $refundWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $refundQuery = $db->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM refunds WHERE ($refundWhereClause)");
        $refundQuery->execute();
        $refunds = $refundQuery->fetchColumn();
        
        $totalRevenue = $orderRevenue + $creditRevenue;
        $totalCogs = $cogs + $creditCogs;
        $grossProfit = $totalRevenue - $totalCogs;
        $netProfit = $grossProfit - $expenses - $refunds;
        $grossMargin = $totalRevenue > 0 ? ($grossProfit / $totalRevenue) * 100 : 0;
        $netMargin = $totalRevenue > 0 ? ($netProfit / $totalRevenue) * 100 : 0;
        
        $reportData = [
            'summary' => [
                'order_revenue' => $orderRevenue,
                'credit_revenue' => $creditRevenue,
                'total_revenue' => $totalRevenue,
                'cost_of_goods_sold' => $totalCogs,
                'cost_method_label' => $profitLossCostMethod === 'current' ? 'Current product cost prices' : 'Cost recorded at the time of sale',
                'gross_profit' => $grossProfit,
                'expenses' => $expenses,
                'refunds' => $refunds,
                'net_profit' => $netProfit,
                'gross_margin' => $grossMargin,
                'net_margin' => $netMargin
            ]
        ];
        break;
        
    case 'audit_log':
        require_once __DIR__ . '/../audit_log_helper.php';
        $reportData = buildAuditLogReportData($db, $userDb, $startDate, $endDate, 1000);
        break;

    case 'supplier_receiving':
        poRequireAdminOrManager();
        ensurePurchaseOrderSchema($db);
        $supplierIdInt = ($supplierId !== '') ? (int) $supplierId : null;
        if ($supplierIdInt !== null && $supplierIdInt < 1) {
            $supplierIdInt = null;
        }
        $rows = poSupplierReceivingReport($db, $startDate, $endDate, $supplierIdInt);
        $groups = [];
        $grandQty = 0;
        $grandCost = 0;
        $grandLines = 0;
        foreach ($rows as $row) {
            $name = (string) ($row['supplier_name'] ?? 'Unknown');
            if (!isset($groups[$name])) {
                $groups[$name] = ['items' => [], 'total_qty' => 0, 'total_cost' => 0];
            }
            $groups[$name]['items'][] = $row;
            $groups[$name]['total_qty'] += (int) $row['quantity_added'];
            $groups[$name]['total_cost'] += (float) $row['total_cost'];
            $grandQty += (int) $row['quantity_added'];
            $grandCost += (float) $row['total_cost'];
            $grandLines++;
        }
        $reportData = [
            'groups' => $groups,
            'summary' => [
                'total_lines' => $grandLines,
                'total_qty' => $grandQty,
                'total_cost' => $grandCost,
                'supplier_count' => count($groups),
            ],
        ];
        break;
        
    case 'vat': {
        $ordersWhereClause = getDateTimeWhereClause('o.created_at', $startDateTime, $endDateTime);
        $cashQuery = $db->prepare("
            SELECT COALESCE(SUM(o.total - COALESCE((SELECT SUM(amount) FROM eft_payments WHERE order_id = o.id), 0)), 0) as total
            FROM orders o
            WHERE ($ordersWhereClause)
        ");
        $cashQuery->execute();
        $cashTotal = (float) $cashQuery->fetchColumn();
        $eftWhereClause = getDateTimeWhereClause('ep.payment_date', $startDateTime, $endDateTime);
        $eftQuery = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) as total FROM eft_payments ep WHERE ($eftWhereClause)
        ");
        $eftQuery->execute();
        $eftTotal = (float) $eftQuery->fetchColumn();
        $creditWhereClause = getDateTimeWhereClause('created_at', $startDateTime, $endDateTime);
        $creditQuery = $db->prepare("
            SELECT COALESCE(SUM(total_amount), 0) as total
            FROM credit_sales WHERE ($creditWhereClause)
        ");
        $creditQuery->execute();
        $creditTotal = (float) $creditQuery->fetchColumn();
        $tabWhereClause = getDateTimeWhereClause('payment_date', $startDateTime, $endDateTime);
        $tabCashQuery = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM tab_payments WHERE payment_method = 'cash' AND ($tabWhereClause)
        ");
        $tabCashQuery->execute();
        $tabCash = (float) $tabCashQuery->fetchColumn();
        $tabEftQuery = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM tab_payments WHERE payment_method = 'eft' AND ($tabWhereClause)
        ");
        $tabEftQuery->execute();
        $tabEft = (float) $tabEftQuery->fetchColumn();
        $turnover = $cashTotal + $eftTotal + $creditTotal + $tabCash + $tabEft;
        $vatInclusive = $businessInfo['vat_inclusive'] ?? 'exclusive';
        if (!in_array($vatInclusive, ['exclusive', 'inclusive', 'none'], true)) {
            $vatInclusive = 'exclusive';
        }
        $vatR = (float) ($businessInfo['vat_rate'] ?? 15.0);
        if ($vatInclusive === 'none' || $vatR <= 0) {
            $vatAmount = 0.0;
            $exVat = $turnover;
            $gross = $turnover;
        } elseif ($vatInclusive === 'inclusive') {
            $vatAmount = $turnover - ($turnover / (1 + $vatR / 100.0));
            if ($vatAmount < 0) {
                $vatAmount = 0.0;
            }
            $exVat = $turnover - $vatAmount;
            $gross = $turnover;
        } else {
            $vatAmount = $turnover * ($vatR / 100.0);
            $exVat = $turnover;
            $gross = $turnover + $vatAmount;
        }
        $reportData = [
            'vat_inclusive' => $vatInclusive,
            'vat_rate' => $vatR,
            'turnover' => $turnover,
            'components' => [
                'cash' => $cashTotal,
                'eft' => $eftTotal,
                'credit' => $creditTotal,
                'tab_cash' => $tabCash,
                'tab_eft' => $tabEft,
            ],
            'vat_amount' => round($vatAmount, 2),
            'ex_vat' => round($exVat, 2),
            'gross' => round($gross, 2),
        ];
        break;
    }
    
    default:
        $reportData = ['error' => 'Unknown report type'];
        break;
}

require_once __DIR__ . '/../manager_pin_helper.php';
$canBulkDeleteExpenses = ($reportType === 'expenses')
    && in_array(strtolower((string) ($_SESSION['role'] ?? '')), ['admin', 'manager'], true);
$expensesBulkSkipVoidPin = $canBulkDeleteExpenses && !managerVoidPinRequiredForRole();
$expensesBulkReturnUrl = '';
if ($canBulkDeleteExpenses) {
    $expensesBulkReturnQuery = [
        'report_type' => 'expenses',
        'start_date' => $startDateRaw,
        'end_date' => $endDateRaw,
    ];
    if ($cashierId !== '') {
        $expensesBulkReturnQuery['cashier_id'] = $cashierId;
    }
    if ($terminalMac !== '') {
        $expensesBulkReturnQuery['terminal_mac'] = $terminalMac;
    }
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? 'generate_report_pdf.php'));
    $scriptDir = trim(dirname($scriptName), '/.');
    $scriptBase = basename($scriptName);
    $prefix = $scriptDir !== '' ? $scriptDir . '/' : '';
    $expensesBulkReturnUrl = $prefix . $scriptBase . '?' . http_build_query($expensesBulkReturnQuery);
}

// Generate PDF HTML
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($reportTitle) ?> - <?= htmlspecialchars($businessName) ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            font-size: 12px;
            line-height: 1.4;
            color: #333;
            background: #fff;
            padding: 20px;
        }
        
        .header {
            text-align: center;
            margin-bottom: 30px;
            padding-bottom: 20px;
            border-bottom: 2px solid #14b8a6;
        }
        
        .header h1 {
            font-size: 24px;
            color: #14b8a6;
            margin-bottom: 5px;
        }
        
        .header .business-name {
            font-size: 18px;
            font-weight: bold;
            color: #333;
            margin-bottom: 5px;
        }
        
        .header .business-info {
            font-size: 11px;
            color: #666;
        }
        
        .header .date-range {
            font-size: 14px;
            color: #555;
            margin-top: 10px;
            font-weight: 500;
        }
        
        .header .generated {
            font-size: 10px;
            color: #888;
            margin-top: 5px;
        }
        
        .summary-cards {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            margin-bottom: 25px;
        }
        
        .summary-card {
            flex: 1;
            min-width: 150px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 15px;
        }
        
        .summary-card .label {
            font-size: 11px;
            color: #64748b;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        .summary-card .value {
            font-size: 20px;
            font-weight: bold;
            color: #1e293b;
            margin-top: 5px;
        }
        
        .summary-card.positive .value {
            color: #10b981;
        }
        
        .summary-card.negative .value {
            color: #ef4444;
        }
        
        .summary-card .hint {
            font-size: 10px;
            color: #94a3b8;
            margin-top: 4px;
        }
        
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
        }
        
        th, td {
            padding: 10px 12px;
            text-align: left;
            border-bottom: 1px solid #e5e7eb;
        }
        
        th {
            background: #14b8a6;
            color: white;
            font-weight: 600;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        
        tr:nth-child(even) {
            background: #f9fafb;
        }
        
        tr:hover {
            background: #f3f4f6;
        }
        
        .text-right {
            text-align: right;
        }
        
        .text-center {
            text-align: center;
        }
        
        .font-bold {
            font-weight: bold;
        }
        
        .text-green {
            color: #10b981;
        }
        
        .text-red {
            color: #ef4444;
        }
        
        .text-gray {
            color: #6b7280;
        }
        
        .section-title {
            font-size: 16px;
            font-weight: bold;
            color: #1e293b;
            margin: 25px 0 15px 0;
            padding-bottom: 8px;
            border-bottom: 1px solid #e5e7eb;
        }
        
        .total-row {
            background: #f1f5f9 !important;
            font-weight: bold;
        }
        
        .total-row td {
            border-top: 2px solid #14b8a6;
        }
        
        .print-btn {
            position: fixed;
            top: 20px;
            right: 20px;
            background: #14b8a6;
            color: white;
            border: none;
            padding: 12px 24px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 500;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            display: flex;
            align-items: center;
            gap: 8px;
            z-index: 1000;
        }
        
        .print-btn:hover {
            background: #0d9488;
        }

        .back-btn {
            position: fixed;
            top: 20px;
            left: 20px;
            background: #fff;
            color: #0f766e;
            border: 2px solid #14b8a6;
            padding: 12px 24px;
            border-radius: 8px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 500;
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);
            display: flex;
            align-items: center;
            gap: 8px;
            z-index: 1000;
            text-decoration: none;
        }

        .back-btn:hover {
            background: #f0fdfa;
        }

        .no-print {
            display: block;
        }
        .expenses-bulk-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 12px;
            margin-bottom: 16px;
            padding: 12px 14px;
            background: #fef2f2;
            border: 1px solid #fecaca;
            border-radius: 8px;
        }
        .expenses-bulk-bar button {
            border: none;
            border-radius: 8px;
            padding: 8px 14px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            background: #ef4444;
            color: #fff;
        }
        .expenses-bulk-bar button:disabled {
            opacity: 0.45;
            cursor: not-allowed;
        }
        .expenses-bulk-count {
            font-size: 13px;
            color: #991b1b;
        }
        .report-flash {
            margin: 0 0 16px;
            padding: 12px 14px;
            border-radius: 8px;
            font-size: 14px;
        }
        .report-flash-success {
            background: #ecfdf5;
            border: 1px solid #6ee7b7;
            color: #065f46;
        }
        .report-flash-error {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #991b1b;
        }
        .expense-date-with-check {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .expense-inline-check {
            display: inline-flex;
            flex-shrink: 0;
        }
        .expense-inline-check input {
            width: 16px;
            height: 16px;
            margin: 0;
        }

        @media print {
            .print-btn,
            .back-btn,
            .no-print,
            .expenses-bulk-bar,
            .report-flash {
                display: none !important;
            }
            
            body {
                padding: 0;
            }
            
            .header {
                page-break-after: avoid;
            }
            
            table {
                page-break-inside: auto;
            }
            
            tr {
                page-break-inside: avoid;
                page-break-after: auto;
            }
        }
        
        .badge {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 10px;
            font-weight: 600;
            text-transform: uppercase;
        }
        
        .badge-success {
            background: #d1fae5;
            color: #065f46;
        }
        
        .badge-warning {
            background: #fef3c7;
            color: #92400e;
        }
        
        .badge-danger {
            background: #fee2e2;
            color: #991b1b;
        }
        
        .badge-info {
            background: #dbeafe;
            color: #1e40af;
        }
        
        .items-list {
            font-size: 10px;
            color: #666;
            max-width: 300px;
        }
        
        .tx-items {
            font-size: 10px;
            color: #444;
            text-align: left;
            max-width: 320px;
        }
        .tx-item-line {
            margin: 2px 0;
            line-height: 1.35;
        }
        
        .voids-detail-table th {
            font-size: 9px;
            line-height: 1.2;
        }
        .voids-detail-table td {
            font-size: 11px;
            vertical-align: top;
        }
        
        .no-data {
            text-align: center;
            padding: 40px;
            color: #9ca3af;
            font-size: 14px;
        }

        .editable-amount {
            cursor: pointer;
            outline: none;
        }
        .editable-amount:hover {
            background: #ecfdf5 !important;
            box-shadow: inset 0 0 0 1px #99f6e4;
        }
        .editable-amount.editing {
            padding: 4px 6px !important;
            background: #fff !important;
            box-shadow: inset 0 0 0 2px #14b8a6;
        }
        .editable-amount input.amount-edit-input {
            width: 100%;
            min-width: 90px;
            max-width: 160px;
            border: none;
            outline: none;
            background: transparent;
            font: inherit;
            font-weight: inherit;
            color: inherit;
            text-align: right;
            padding: 0;
        }
        @media print {
            .editable-amount:hover,
            .editable-amount.editing,
            .editable-amount.has-override {
                background: transparent !important;
                box-shadow: none !important;
            }
            .override-revert-btn {
                display: none !important;
            }
        }
        .editable-amount.has-override {
            background: #fffbeb !important;
            box-shadow: inset 0 0 0 1px #fcd34d;
        }
        .override-revert-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-left: 6px;
            padding: 0 6px;
            min-width: 18px;
            height: 18px;
            border: 1px solid #d97706;
            border-radius: 9999px;
            background: #fff;
            color: #b45309;
            font-size: 11px;
            line-height: 1;
            cursor: pointer;
            vertical-align: middle;
        }
        .override-revert-btn:hover {
            background: #fef3c7;
        }

        /* Cashier sales report — physical count & A4 print layout */
        body.report-cashier-sales .cash-recon-section {
            margin-top: 18px;
            page-break-inside: avoid;
        }
        body.report-cashier-sales .cash-recon-title {
            margin-top: 16px;
            margin-bottom: 10px;
            font-size: 13px;
        }
        body.report-cashier-sales .cash-verify-table {
            margin-bottom: 10px;
        }
        body.report-cashier-sales .cash-verify-table th,
        body.report-cashier-sales .cash-verify-table td {
            padding: 6px 8px;
            font-size: 11px;
        }
        body.report-cashier-sales .write-cell {
            min-height: 28px;
            min-width: 70px;
            background: #fff;
            border: 1px solid #cbd5e1 !important;
        }
        body.report-cashier-sales .denomination-table {
            margin-bottom: 14px;
            table-layout: fixed;
        }
        body.report-cashier-sales .denomination-table th,
        body.report-cashier-sales .denomination-table td {
            padding: 4px 2px;
            font-size: 9px;
            text-align: center;
            vertical-align: middle;
        }
        body.report-cashier-sales .denomination-table th {
            font-size: 8px;
            line-height: 1.15;
            letter-spacing: 0;
            white-space: nowrap;
        }
        body.report-cashier-sales .denom-row-label {
            width: 42px;
            text-align: left !important;
            font-size: 9px !important;
            padding-left: 6px !important;
        }
        body.report-cashier-sales .denom-cell {
            min-height: 24px;
            min-width: 0;
        }
        body.report-cashier-sales .denom-total-col,
        body.report-cashier-sales .denom-total-cell {
            width: 52px;
            font-weight: 600;
        }
        body.report-cashier-sales .signature-row {
            display: flex;
            gap: 24px;
            margin-top: 8px;
            page-break-inside: avoid;
        }
        body.report-cashier-sales .signature-block {
            flex: 1;
            min-width: 0;
        }
        body.report-cashier-sales .signature-line {
            height: 42px;
            border-bottom: 1px solid #334155;
            margin-bottom: 6px;
        }
        body.report-cashier-sales .signature-label {
            font-size: 11px;
            font-weight: 600;
            color: #1e293b;
            text-align: center;
        }
        body.report-cashier-sales .signature-meta {
            margin-top: 8px;
            font-size: 10px;
            color: #475569;
            text-align: center;
        }
        @media print {
            @page {
                size: A4 portrait;
                margin: 8mm 7mm;
            }
            body.report-cashier-sales {
                padding: 0;
                font-size: 10px;
            }
            body.report-cashier-sales .header {
                margin-bottom: 10px;
                padding-bottom: 8px;
            }
            body.report-cashier-sales .header h1 {
                font-size: 17px;
            }
            body.report-cashier-sales .header .business-name {
                font-size: 14px;
            }
            body.report-cashier-sales .header .date-range {
                font-size: 12px;
                margin-top: 6px;
            }
            body.report-cashier-sales .summary-cards {
                gap: 6px;
                margin-bottom: 10px;
            }
            body.report-cashier-sales .summary-card {
                padding: 6px 8px;
                min-width: 0;
                border-radius: 4px;
            }
            body.report-cashier-sales .summary-card .label {
                font-size: 8px;
            }
            body.report-cashier-sales .summary-card .value {
                font-size: 13px;
                margin-top: 2px;
            }
            body.report-cashier-sales table th,
            body.report-cashier-sales table td {
                padding: 5px 6px;
                font-size: 10px;
            }
            body.report-cashier-sales .cash-recon-section {
                margin-top: 12px;
            }
            body.report-cashier-sales .denomination-table th {
                font-size: 7px;
                padding: 3px 1px;
            }
            body.report-cashier-sales .denomination-table td {
                font-size: 8px;
                padding: 3px 1px;
            }
            body.report-cashier-sales .write-cell {
                min-height: 22px;
                background: #fff !important;
            }
            body.report-cashier-sales .signature-line {
                height: 36px;
            }
        }
    </style>
</head>
<body<?= $reportType === 'cashier_sales' ? ' class="report-cashier-sales"' : '' ?>>
    <a href="reports-center.php" class="back-btn no-print">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M19 12H5"></path>
            <path d="M12 19l-7-7 7-7"></path>
        </svg>
        Go Back
    </a>
    <button class="print-btn" onclick="window.print()">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M6 9V2h12v7"></path>
            <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path>
            <path d="M6 14h12v8H6z"></path>
        </svg>
        Print Report
    </button>

    <?php if ($reportType === 'expenses' && (isset($_SESSION['success']) || isset($_SESSION['error']))): ?>
        <?php if (isset($_SESSION['success'])): ?>
            <div class="report-flash report-flash-success no-print"><?= htmlspecialchars((string) $_SESSION['success']) ?></div>
            <?php unset($_SESSION['success']); ?>
        <?php endif; ?>
        <?php if (isset($_SESSION['error'])): ?>
            <div class="report-flash report-flash-error no-print"><?= htmlspecialchars((string) $_SESSION['error']) ?></div>
            <?php unset($_SESSION['error']); ?>
        <?php endif; ?>
    <?php endif; ?>
    
    <div class="header">
        <h1><?= htmlspecialchars($reportTitle) ?></h1>
        <div class="business-name"><?= htmlspecialchars($businessName) ?></div>
        <?php if ($businessAddress): ?>
            <div class="business-info"><?= htmlspecialchars($businessAddress) ?></div>
        <?php endif; ?>
        <?php if ($businessPhone): ?>
            <div class="business-info">Tel: <?= htmlspecialchars($businessPhone) ?></div>
        <?php endif; ?>
        <div class="date-range"><?= htmlspecialchars($dateRange) ?></div>
        <?php if ($reportType === 'cashier_sales'): ?>
            <div class="business-info">Cashier: <?= htmlspecialchars($cashierId !== '' ? $cashierId : 'All cashiers') ?></div>
        <?php elseif ($cashierId !== ''): ?>
            <div class="business-info">Cashier: <?= htmlspecialchars($cashierId) ?></div>
        <?php endif; ?>
        <?php if ($category !== '' && in_array($reportType, ['sales', 'daily_sales', 'monthly_sales'], true)): ?>
            <div class="business-info">Category: <?= htmlspecialchars($category) ?></div>
        <?php endif; ?>
        <?php if ($reportProductFilters !== [] && in_array($reportType, ['sales', 'daily_sales', 'monthly_sales', 'item_sales', 'cash_sales', 'card_sales', 'current_stock'], true)): ?>
            <div class="business-info">Product<?= count($reportProductFilters) > 1 ? 's' : '' ?>: <?= htmlspecialchars($reportProductFilter) ?></div>
        <?php endif; ?>
        <div class="generated">Generated on <?= date('F j, Y \a\t H:i') ?> by <?= htmlspecialchars($_SESSION['username']) ?></div>
    </div>
    
    <?php
    // Render report based on type
    switch ($reportType):
        case 'sales':
        case 'daily_sales':
        case 'monthly_sales':
    ?>
        <?php include __DIR__ . '/../includes/sales_report_pdf_summary_cards.php'; ?>

        <?php
        if (in_array($reportType, ['sales', 'daily_sales', 'monthly_sales'], true)) {
            $salesPeriodBreakdownTitle = $reportType === 'monthly_sales' ? 'Monthly breakdown' : 'Daily breakdown';
            include __DIR__ . '/../includes/sales_report_pdf_period_breakdown.php';
        }
        ?>

        <h3 class="section-title">Cash & Card Orders</h3>
        <?php if (!empty($reportData['orders'])): ?>
        <table>
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Date/Time</th>
                    <th>Cashier</th>
                    <th>Products</th>
                    <th class="text-right">Cash</th>
                    <th class="text-right">Card</th>
                    <th class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reportData['orders'] as $order): ?>
                <tr>
                    <td>#<?= $order['id'] ?></td>
                    <td><?= date('M j, H:i', strtotime($order['created_at'])) ?></td>
                    <td><?= htmlspecialchars($order['cashier_name'] ?? 'Unknown') ?></td>
                    <td class="items-list"><?php renderTransactionItemsCell($order['items'] ?? []); ?></td>
                    <td class="text-right">N$<?= formatCurrency($order['cash_amount']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($order['eft_amount']) ?></td>
                    <td class="text-right font-bold">N$<?= formatCurrency($order['total']) ?></td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td colspan="4">Total (order cash/card)</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['order_cash_gross'] ?? $reportData['summary']['cash_total']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['order_card_gross'] ?? $reportData['summary']['card_total']) ?></td>
                    <td class="text-right">N$<?= formatCurrency(($reportData['summary']['order_cash_gross'] ?? $reportData['summary']['cash_total']) + ($reportData['summary']['order_card_gross'] ?? $reportData['summary']['card_total'])) ?></td>
                </tr>
            </tbody>
        </table>
        <?php else: ?>
        <div class="no-data">No orders found for this period</div>
        <?php endif; ?>
        
        <?php if (!empty($reportData['credit_sales'])): ?>
        <h3 class="section-title">Credit Sales</h3>
        <table>
            <thead>
                <tr>
                    <th>Sale #</th>
                    <th>Date</th>
                    <th>Customer</th>
                    <th>Products</th>
                    <th class="text-right">Amount</th>
                    <th class="text-right">Paid</th>
                    <th class="text-right">Outstanding</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reportData['credit_sales'] as $sale): ?>
                <tr>
                    <td>#<?= $sale['id'] ?></td>
                    <td><?= date('M j, H:i', strtotime($sale['created_at'])) ?></td>
                    <td><?= htmlspecialchars($sale['creditor_name'] ?? 'Unknown') ?></td>
                    <td class="items-list"><?php renderTransactionItemsCell($sale['items'] ?? []); ?></td>
                    <td class="text-right">N$<?= formatCurrency($sale['total_amount']) ?></td>
                    <td class="text-right text-green">N$<?= formatCurrency($sale['paid_amount']) ?></td>
                    <td class="text-right <?= ($sale['total_amount'] - $sale['paid_amount']) > 0 ? 'text-red' : '' ?>">N$<?= formatCurrency($sale['total_amount'] - $sale['paid_amount']) ?></td>
                    <td>
                        <span class="badge <?= $sale['payment_status'] === 'paid' ? 'badge-success' : 'badge-warning' ?>">
                            <?= ucfirst($sale['payment_status']) ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td colspan="4">Total Credit Sales</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['credit_issued'] ?? $reportData['summary']['credit_total']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['credit_paid']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['credit_outstanding']) ?></td>
                    <td></td>
                </tr>
            </tbody>
        </table>
        <?php endif; ?>

        <?php include __DIR__ . '/../includes/sales_report_pdf_sales_breakdown.php'; ?>

        <?php if (!empty($reportData['cash_movements'])): ?>
        <h3 class="section-title">Cash in / out detail</h3>
        <table>
            <thead>
                <tr>
                    <th>Date / time</th>
                    <th>Type</th>
                    <th>Description</th>
                    <th>Cashier</th>
                    <th class="text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($reportData['cash_movements'] as $mv): ?>
                <tr>
                    <td><?= htmlspecialchars((string) ($mv['created_at'] ?? '')) ?></td>
                    <td><?= ($mv['type'] ?? '') === 'cash-in' ? 'Cash in' : 'Cash out' ?></td>
                    <td><?= htmlspecialchars((string) ($mv['description'] ?? '')) ?></td>
                    <td><?= htmlspecialchars((string) ($mv['cashier_id'] ?? 'Unknown')) ?></td>
                    <td class="text-right <?= ($mv['type'] ?? '') === 'cash-in' ? 'text-green' : 'text-red' ?>">
                        <?= ($mv['type'] ?? '') === 'cash-in' ? '+' : '−' ?>N$<?= formatCurrency($mv['amount'] ?? 0) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td colspan="4"><strong>Net cash movement</strong></td>
                    <td class="text-right">
                        <strong>N$<?= formatCurrency(($reportData['summary']['cash_in_total'] ?? 0) - ($reportData['summary']['cash_out_total'] ?? 0)) ?></strong>
                    </td>
                </tr>
            </tbody>
        </table>
        <?php endif; ?>
        
    <?php break; case 'plu': ?>
        <table>
            <thead>
                <tr>
                    <th>PLU/Barcode</th>
                    <th>Product Name</th>
                    <th>Category</th>
                    <th class="text-right">Price</th>
                    <th class="text-right">Cost</th>
                    <th class="text-right">Stock</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['products'])): ?>
                    <?php foreach ($reportData['products'] as $product): ?>
                    <tr>
                        <td><?= htmlspecialchars($product['barcode'] ?: $product['id']) ?></td>
                        <td><?= htmlspecialchars($product['name']) ?></td>
                        <td><?= htmlspecialchars($product['category'] ?: '-') ?></td>
                        <td class="text-right">N$<?= formatCurrency($product['price']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($product['buying_price'] ?? 0) ?></td>
                        <td class="text-right"><?= $product['quantity'] ?? 0 ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No products found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'item_sales': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Items</div>
                <div class="value"><?= $reportData['summary']['total_items'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Quantity</div>
                <div class="value"><?= $reportData['summary']['total_quantity'] ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Total Value</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_value']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Category</th>
                    <th class="text-right">Qty Sold</th>
                    <th class="text-right">Avg Unit Price</th>
                    <th class="text-right">Total Value</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['items'])): ?>
                    <?php foreach ($reportData['items'] as $item): ?>
                    <tr>
                        <td><?= htmlspecialchars($item['product_name']) ?></td>
                        <td><?= htmlspecialchars($item['category'] ?? '-') ?></td>
                        <td class="text-right"><?= $item['total_quantity'] ?></td>
                        <td class="text-right">N$<?= formatCurrency($item['unit_price']) ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($item['total_value']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="2">Total</td>
                        <td class="text-right"><?= $reportData['summary']['total_quantity'] ?></td>
                        <td></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_value']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="5" class="no-data">No item sales found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'cash_sales': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Transactions</div>
                <div class="value"><?= $reportData['summary']['total_transactions'] ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Total Cash</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_cash']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Date/Time</th>
                    <th>Products</th>
                    <th class="text-right">Cash Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['orders'])): ?>
                    <?php foreach ($reportData['orders'] as $order): ?>
                    <tr>
                        <td>#<?= $order['id'] ?></td>
                        <td><?= date('M j, Y H:i', strtotime($order['created_at'])) ?></td>
                        <td class="items-list"><?php renderTransactionItemsCell($order['items'] ?? []); ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($order['cash_amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="3">Total</td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_cash']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="4" class="no-data">No cash sales found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'card_sales': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Transactions</div>
                <div class="value"><?= $reportData['summary']['total_transactions'] ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Total EFT/Card</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_eft']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Order #</th>
                    <th>Date/Time</th>
                    <th>Products</th>
                    <th>Reference</th>
                    <th>Provider</th>
                    <th class="text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['payments'])): ?>
                    <?php foreach ($reportData['payments'] as $payment): ?>
                    <tr>
                        <td>#<?= $payment['order_id'] ?></td>
                        <td><?= date('M j, Y H:i', strtotime($payment['payment_date'])) ?></td>
                        <td class="items-list"><?php renderTransactionItemsCell($payment['items'] ?? []); ?></td>
                        <td><?= htmlspecialchars($payment['transaction_ref'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($payment['wallet_provider'] ?? '-') ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($payment['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="5">Total</td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_eft']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No card sales found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'payment_summary': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Cash Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['cash_sales']) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">EFT/Card Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['eft_sales']) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Credit Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['credit_outstanding']) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Grand Total</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['grand_total']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Payment Method</th>
                    <th class="text-right">Amount</th>
                    <th class="text-right">Percentage</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $grandTotal = $reportData['summary']['grand_total'];
                $methods = [
                    'Cash Sales' => $reportData['summary']['cash_sales'],
                    'Card/EFT Sales' => $reportData['summary']['eft_sales'],
                    'Credit Sales (Total)' => $reportData['summary']['credit_sales_total'],
                    'Credit Sales (Paid)' => $reportData['summary']['credit_sales_paid'],
                    'Credit Outstanding' => $reportData['summary']['credit_outstanding'],
                    'Tab Payments (Cash)' => $reportData['summary']['tab_cash_payments'],
                    'Tab Payments (EFT)' => $reportData['summary']['tab_eft_payments'],
                    'Medical Aid (Unpaid)' => $reportData['summary']['medical_aid_unpaid'] ?? 0,
                    'Medical Aid Payments' => $reportData['summary']['medical_aid_payments'] ?? 0,
                ];
                foreach ($methods as $method => $amount):
                    $pct = $grandTotal > 0 ? ($amount / $grandTotal) * 100 : 0;
                ?>
                <tr>
                    <td><?= $method ?></td>
                    <td class="text-right">N$<?= formatCurrency($amount) ?></td>
                    <td class="text-right"><?= number_format($pct, 1) ?>%</td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td>Grand Total</td>
                    <td class="text-right">N$<?= formatCurrency($grandTotal) ?></td>
                    <td class="text-right">100%</td>
                </tr>
            </tbody>
        </table>
        
    <?php break; case 'cashup':
        $t = $reportData['totals'];
        ?>
        <h3 class="section-title">Cash Reconciliation (Complete Data from admin/get_cashup_data.php)</h3>
        
        <!-- Summary Cards -->
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Cash In Till</div>
                <div class="value">N$<?= formatCurrency($t['cashInTill']) ?></div>
                <div class="hint">Available cash balance</div>
            </div>
            <div class="summary-card">
                <div class="label">Total Cash Received</div>
                <div class="value">N$<?= formatCurrency($t['totalCashReceived']) ?></div>
                <div class="hint">Deposits + cash sales + credit payments</div>
            </div>
            <div class="summary-card">
                <div class="label">Card Sales</div>
                <div class="value">N$<?= formatCurrency($t['cardSalesExpected']) ?></div>
                <div class="hint">EFT/Card transactions</div>
            </div>
            <div class="summary-card negative">
                <div class="label">Cash Withdrawals</div>
                <div class="value">N$<?= formatCurrency($t['totalCashOut']) ?></div>
                <div class="hint">Total cash out</div>
            </div>
        </div>
        
        <!-- CASH Section -->
        <h3 class="section-title">CASH Section</h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="text-right">Cash In</th>
                    <th class="text-right">Cash Sales</th>
                    <th class="text-right">Credit Payments</th>
                    <th class="text-right">Cash Out</th>
                    <th class="text-right">Cash In Till</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['daily'])): ?>
                    <?php foreach ($reportData['daily'] as $row): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($row['date'])) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['totalCashIn']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['totalCashSales']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['totalCreditPayments']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['totalCashOut']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['cashInTill']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($t['totalCashIn']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['totalCashSales']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['totalCreditPayments']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['totalCashOut']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['cashInTill']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No daily cash data for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- CARD & CREDIT Section -->
        <h3 class="section-title">CARD & CREDIT Section</h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="text-right">Card Sales</th>
                    <th class="text-right">Unpaid Credit</th>
                    <th class="text-right">Open Tabs</th>
                    <th class="text-right">Unpaid Tabs</th>
                    <th class="text-right">Credit Returns</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['daily'])): ?>
                    <?php foreach ($reportData['daily'] as $row): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($row['date'])) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['cardSalesExpected']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['unpaidCreditSales']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['openTabsBalance']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['unpaidTabs']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['creditReturns']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($t['cardSalesExpected']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['unpaidCreditSales']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['openTabsBalance']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['unpaidTabs']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['creditReturns']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No daily data for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- DEDUCTIONS Section -->
        <h3 class="section-title">DEDUCTIONS Section</h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="text-right">Expenses</th>
                    <th class="text-right">Cash Back</th>
                    <th class="text-right">Tips</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['daily'])): ?>
                    <?php foreach ($reportData['daily'] as $row): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($row['date'])) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['expenses']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['cashBackSystem']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['tipsSystem']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($t['expenses']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['cashBackSystem']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['tipsSystem']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="4" class="no-data">No daily data for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- ADJUSTMENTS Section -->
        <h3 class="section-title">ADJUSTMENTS Section</h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="text-right">Voids</th>
                    <th class="text-right">Refunds</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['daily'])): ?>
                    <?php foreach ($reportData['daily'] as $row): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($row['date'])) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['voids']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['refunds']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($t['voids']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($t['refunds']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="3" class="no-data">No daily data for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- WITHDRAWALS Section -->
        <h3 class="section-title">WITHDRAWALS (Cash-Out Transactions)</h3>
        <table>
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>Description</th>
                    <th>Cashier</th>
                    <th class="text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['withdrawals'])): ?>
                    <?php 
                    $withdrawalsTotal = 0;
                    foreach ($reportData['withdrawals'] as $withdrawal): 
                        $withdrawalsTotal += $withdrawal['amount'];
                    ?>
                    <tr>
                        <td><?= date('M j, Y H:i', strtotime($withdrawal['created_at'])) ?></td>
                        <td><?= htmlspecialchars($withdrawal['description'] ?? 'Withdrawal') ?></td>
                        <td><?= htmlspecialchars($withdrawal['cashier_id'] ?? '-') ?></td>
                        <td class="text-right">N$<?= formatCurrency($withdrawal['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="3"><strong>Total Withdrawals</strong></td>
                        <td class="text-right">N$<?= formatCurrency($withdrawalsTotal) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="4" class="no-data">No withdrawals found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
        <!-- TOTAL Section -->
        <h3 class="section-title">TOTAL Section</h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="text-right">Total Items Sold</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['daily'])): ?>
                    <?php foreach ($reportData['daily'] as $row): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($row['date'])) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['totalItemsSold']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($t['totalItemsSold']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="2" class="no-data">No daily data for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php if (!empty($reportData['cashups'])): ?>
        <h3 class="section-title">Recorded Cash-Ups (Manual Entries)</h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Cashier</th>
                    <th class="text-right">Expected</th>
                    <th class="text-right">On Hand</th>
                    <th class="text-right">Variance</th>
                    <th class="text-right">Tips</th>
                    <th class="text-right">Hubbly</th>
                    <th class="text-right">Beerhouse</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $recordedTotals = [
                    'expected' => 0, 'onHand' => 0, 'variance' => 0, 
                    'tips' => 0, 'hubbly' => 0, 'beerhouse' => 0
                ];
                foreach ($reportData['cashups'] as $cashup):
                    $recordedTotals['expected'] += $cashup['cash_sales_expected'] ?? 0;
                    $recordedTotals['onHand'] += $cashup['cash_on_hand'] ?? 0;
                    $recordedTotals['variance'] += $cashup['over_short'] ?? 0;
                    $recordedTotals['tips'] += $cashup['tips'] ?? 0;
                    $recordedTotals['hubbly'] += $cashup['hubbly'] ?? 0;
                    $recordedTotals['beerhouse'] += $cashup['beerhouse'] ?? 0;
                ?>
                <tr>
                    <td><?= date('M j, Y', strtotime($cashup['cashup_date'])) ?></td>
                    <td><?= htmlspecialchars($cashup['cashier_name']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($cashup['cash_sales_expected'] ?? 0) ?></td>
                    <td class="text-right">N$<?= formatCurrency($cashup['cash_on_hand'] ?? 0) ?></td>
                    <td class="text-right <?= ($cashup['over_short'] ?? 0) >= 0 ? 'text-green' : 'text-red' ?>">
                        N$<?= formatCurrency($cashup['over_short'] ?? 0) ?>
                    </td>
                    <td class="text-right">N$<?= formatCurrency($cashup['tips'] ?? 0) ?></td>
                    <td class="text-right">N$<?= formatCurrency($cashup['hubbly'] ?? 0) ?></td>
                    <td class="text-right">N$<?= formatCurrency($cashup['beerhouse'] ?? 0) ?></td>
                    <td>
                        <?php $overShort = $cashup['over_short'] ?? 0; ?>
                        <?php if ($overShort == 0): ?>
                            <span class="badge badge-success">Balanced</span>
                        <?php elseif ($overShort > 0): ?>
                            <span class="badge badge-info">Over</span>
                        <?php else: ?>
                            <span class="badge badge-danger">Short</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td colspan="2"><strong>Total</strong></td>
                    <td class="text-right">N$<?= formatCurrency($recordedTotals['expected']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($recordedTotals['onHand']) ?></td>
                    <td class="text-right <?= $recordedTotals['variance'] >= 0 ? 'text-green' : 'text-red' ?>">
                        N$<?= formatCurrency($recordedTotals['variance']) ?>
                    </td>
                    <td class="text-right">N$<?= formatCurrency($recordedTotals['tips']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($recordedTotals['hubbly']) ?></td>
                    <td class="text-right">N$<?= formatCurrency($recordedTotals['beerhouse']) ?></td>
                    <td></td>
                </tr>
            </tbody>
        </table>
        <?php endif; ?>
        
    <?php break; case 'credit_sales': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Credit Accounts</div>
                <div class="value"><?= $reportData['summary']['total_accounts'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Amount</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Total Paid</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_paid']) ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Balance Owing</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_outstanding']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Customer</th>
                    <th>Phone</th>
                    <th class="text-right">Transactions</th>
                    <th class="text-right">Total Amount</th>
                    <th class="text-right">Paid</th>
                    <th class="text-right">Balance Owing</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['sales'])): ?>
                    <?php foreach ($reportData['sales'] as $sale): ?>
                    <tr>
                        <td><?= htmlspecialchars($sale['creditor_name'] ?? 'Unknown') ?></td>
                        <td><?= htmlspecialchars($sale['creditor_phone'] ?? '-') ?></td>
                        <td class="text-right"><?= (int)($sale['transaction_count'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($sale['total_amount']) ?></td>
                        <td class="text-right text-green">N$<?= formatCurrency($sale['paid_amount']) ?></td>
                        <td class="text-right text-red">N$<?= formatCurrency($sale['balance_owing']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="3"><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_paid']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_outstanding']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No credit sales found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'outstanding_credit': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Credit Accounts</div>
                <div class="value"><?= $reportData['summary']['total_accounts'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Amount</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Total Paid</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_paid']) ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Balance Owing</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_outstanding']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Customer</th>
                    <th>Phone</th>
                    <th>Latest Due Date</th>
                    <th class="text-right">Transactions</th>
                    <th class="text-right">Total Amount</th>
                    <th class="text-right">Paid</th>
                    <th class="text-right">Balance Owing</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['outstanding'])): ?>
                    <?php foreach ($reportData['outstanding'] as $item): ?>
                    <tr>
                        <td><?= htmlspecialchars($item['creditor_name'] ?? 'Unknown') ?></td>
                        <td><?= htmlspecialchars($item['creditor_phone'] ?? '-') ?></td>
                        <td><?= !empty($item['latest_due_date']) ? date('M j, Y', strtotime($item['latest_due_date'])) : '-' ?></td>
                        <td class="text-right"><?= (int)($item['transaction_count'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($item['total_amount']) ?></td>
                        <td class="text-right text-green">N$<?= formatCurrency($item['paid_amount']) ?></td>
                        <td class="text-right text-red font-bold">N$<?= formatCurrency($item['outstanding']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="4"><strong>Total</strong></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_paid']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_outstanding']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="7" class="no-data">No outstanding credit found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'tabs': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Tabs</div>
                <div class="value"><?= $reportData['summary']['total_tabs'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Open Tabs</div>
                <div class="value"><?= $reportData['summary']['open_tabs'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Closed Tabs</div>
                <div class="value"><?= $reportData['summary']['closed_tabs'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Balance</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_balance']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Tab #</th>
                    <th>Name</th>
                    <th>Customer</th>
                    <th>Opened</th>
                    <th>Products</th>
                    <th class="text-right">Balance</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['tabs'])): ?>
                    <?php foreach ($reportData['tabs'] as $tab): ?>
                    <tr>
                        <td>#<?= $tab['id'] ?></td>
                        <td><?= htmlspecialchars($tab['tab_name']) ?></td>
                        <td><?= htmlspecialchars($tab['creditor_name'] ?? '-') ?></td>
                        <td><?= date('M j, Y H:i', strtotime($tab['opened_at'])) ?></td>
                        <td class="items-list"><?php renderTransactionItemsCell($tab['items'] ?? []); ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($tab['current_balance']) ?></td>
                        <td>
                            <span class="badge <?= $tab['status'] === 'open' ? 'badge-warning' : 'badge-success' ?>">
                                <?= ucfirst($tab['status']) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="no-data">No tabs found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'medical_aid':
    case 'medical_aid_sales':
    case 'medical_aid_payments': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Sales / Claims</div>
                <div class="value"><?= (int) ($reportData['summary']['total_sales'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Outstanding</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['outstanding'] ?? 0) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Payments Received</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['payments_received'] ?? 0) ?></div>
            </div>
        </div>
        <?php if (($reportData['report_subtype'] ?? '') !== 'medical_aid_payments'): ?>
        <h3 class="section-title">Medical Aid Sales</h3>
        <table>
            <thead><tr><th>Date</th><th>Patient</th><th>Scheme</th><th>Total</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($reportData['sales'] ?? [] as $s): ?>
                <tr>
                    <td><?= htmlspecialchars(substr($s['created_at'], 0, 16)) ?></td>
                    <td><?= htmlspecialchars($s['patient_name']) ?></td>
                    <td><?= htmlspecialchars($s['scheme_name'] ?? '-') ?></td>
                    <td class="text-right">N$<?= formatCurrency($s['total_amount']) ?></td>
                    <td><?= htmlspecialchars(ucfirst($s['payment_status'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <?php if (($reportData['report_subtype'] ?? '') !== 'medical_aid_sales'): ?>
        <h3 class="section-title">Scheme Payments</h3>
        <table>
            <thead><tr><th>Date</th><th>Patient</th><th>Reference</th><th>Amount</th></tr></thead>
            <tbody>
                <?php foreach ($reportData['payments'] ?? [] as $p): ?>
                <tr>
                    <td><?= htmlspecialchars(substr($p['created_at'], 0, 16)) ?></td>
                    <td><?= htmlspecialchars($p['patient_name']) ?></td>
                    <td><?= htmlspecialchars($p['payment_reference'] ?? '-') ?></td>
                    <td class="text-right">N$<?= formatCurrency($p['amount']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

    <?php break; case 'expenses': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Transactions</div>
                <div class="value"><?= $reportData['summary']['total_transactions'] ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Total Expenses</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></div>
            </div>
        </div>

        <?php if ($canBulkDeleteExpenses && !empty($reportData['expenses'])): ?>
        <div class="expenses-bulk-bar no-print" id="expensesBulkBar">
            <label class="expenses-bulk-count">
                <input type="checkbox" id="expensesSelectAll"> Select all on this page
            </label>
            <button type="button" id="expensesBulkDeleteBtn" disabled>Delete selected</button>
            <span class="expenses-bulk-count" id="expensesSelectedCount">0 selected</span>
        </div>
        <?php endif; ?>
        
        <table id="expensesReportTable">
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>Description</th>
                    <th>Recorded by</th>
                    <th class="text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['expenses'])): ?>
                    <?php foreach ($reportData['expenses'] as $expense): ?>
                    <tr>
                        <td>
                            <div class="expense-date-with-check">
                                <?php if ($canBulkDeleteExpenses): ?>
                                <label class="expense-inline-check no-print">
                                    <input type="checkbox" class="expense-row-check" value="<?= (int) ($expense['id'] ?? 0) ?>">
                                </label>
                                <?php endif; ?>
                                <span><?= date('M j, Y H:i', strtotime($expense['created_at'])) ?></span>
                            </div>
                        </td>
                        <td><?= htmlspecialchars($expense['description'] ?? '-') ?></td>
                        <td><?= htmlspecialchars(cashTransactionRecordedBy($expense)) ?></td>
                        <td class="text-right text-red font-bold">N$<?= formatCurrency($expense['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="3">Total Expenses</td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="4" class="no-data">No expenses found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'current_stock': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Items</div>
                <div class="value"><?= $reportData['summary']['total_items'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Quantity</div>
                <div class="value"><?= $reportData['summary']['total_quantity'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Stock Value (Retail)</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_value']) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Stock Value (Cost)</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_cost']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Category</th>
                    <th>Barcode</th>
                    <th class="text-right">Stock</th>
                    <th class="text-right">Restock Level</th>
                    <th class="text-right">Price</th>
                    <th class="text-right">Value</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['products'])): ?>
                    <?php foreach ($reportData['products'] as $product): ?>
                    <tr>
                        <td><?= htmlspecialchars($product['name']) ?></td>
                        <td><?= htmlspecialchars($product['category'] ?? '-') ?></td>
                        <td><?= htmlspecialchars($product['barcode'] ?? '-') ?></td>
                        <td class="text-right <?= ($product['quantity'] <= ($product['restock_level'] ?? 0) && ($product['restock_level'] ?? 0) > 0) ? 'text-red' : '' ?>">
                            <?= $product['quantity'] ?? 0 ?>
                        </td>
                        <td class="text-right"><?= $product['restock_level'] ?? 0 ?></td>
                        <td class="text-right">N$<?= formatCurrency($product['price']) ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($product['quantity'] * $product['price']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="3">Total</td>
                        <td class="text-right"><?= $reportData['summary']['total_quantity'] ?></td>
                        <td></td>
                        <td></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_value']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="7" class="no-data">No products found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'price_cost_changes': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Changes</div>
                <div class="value"><?= (int) ($reportData['summary']['total_changes'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Price Updates</div>
                <div class="value"><?= (int) ($reportData['summary']['price_changes'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Cost Updates</div>
                <div class="value"><?= (int) ($reportData['summary']['cost_changes'] ?? 0) ?></div>
            </div>
        </div>
        <table>
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>Product</th>
                    <th>Field</th>
                    <th class="text-right">Previous</th>
                    <th class="text-right">New</th>
                    <th>Changed by</th>
                    <th>Source</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['changes'])): ?>
                    <?php foreach ($reportData['changes'] as $chg): ?>
                    <tr>
                        <td><?= date('M j, Y H:i', strtotime((string) ($chg['changed_at'] ?? ''))) ?></td>
                        <td><?= htmlspecialchars((string) ($chg['display_name'] ?? $chg['product_name'] ?? '')) ?></td>
                        <td><?= htmlspecialchars(productPriceChangeFieldLabel((string) ($chg['field'] ?? 'price'))) ?></td>
                        <td class="text-right"><?= htmlspecialchars(productPriceChangeFormatMoney($chg['old_value'] ?? null)) ?></td>
                        <td class="text-right font-bold"><?= htmlspecialchars(productPriceChangeFormatMoney($chg['new_value'] ?? null)) ?></td>
                        <td><?= htmlspecialchars((string) ($chg['username'] ?? '—')) ?></td>
                        <td><?= htmlspecialchars(productPriceChangeSourceLabel((string) ($chg['source'] ?? ''))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="no-data">No price or cost changes in this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

    <?php break; case 'stock_movement': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Movements</div>
                <div class="value"><?= $reportData['summary']['total_movements'] ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Stock In</div>
                <div class="value">+<?= $reportData['summary']['total_in'] ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Stock Out</div>
                <div class="value">-<?= $reportData['summary']['total_out'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Net Change</div>
                <div class="value"><?= $reportData['summary']['net_change'] >= 0 ? '+' : '' ?><?= $reportData['summary']['net_change'] ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>Product</th>
                    <th>Action</th>
                    <th class="text-right">Change</th>
                    <th class="text-right">Old Qty</th>
                    <th class="text-right">New Qty</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['movements'])): ?>
                    <?php foreach ($reportData['movements'] as $movement): ?>
                    <tr>
                        <td><?= date('M j, Y H:i', strtotime($movement['changed_at'])) ?></td>
                        <td><?= htmlspecialchars($movement['product_name']) ?></td>
                        <td><?= htmlspecialchars(ucfirst($movement['action'])) ?></td>
                        <td class="text-right <?= $movement['quantity_change'] >= 0 ? 'text-green' : 'text-red' ?>">
                            <?= $movement['quantity_change'] >= 0 ? '+' : '' ?><?= $movement['quantity_change'] ?>
                        </td>
                        <td class="text-right"><?= $movement['old_quantity'] ?></td>
                        <td class="text-right"><?= $movement['new_quantity'] ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No stock movements found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'low_stock': ?>
        <div class="summary-cards">
            <div class="summary-card negative">
                <div class="label">Low Stock Items</div>
                <div class="value"><?= $reportData['summary']['total_low_stock'] ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Category</th>
                    <th class="text-right">Current Stock</th>
                    <th class="text-right">Restock Level</th>
                    <th class="text-right">Shortage</th>
                    <th class="text-right">Price</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['products'])): ?>
                    <?php foreach ($reportData['products'] as $product): ?>
                    <tr>
                        <td><?= htmlspecialchars($product['name']) ?></td>
                        <td><?= htmlspecialchars($product['category'] ?? '-') ?></td>
                        <td class="text-right text-red"><?= $product['quantity'] ?></td>
                        <td class="text-right"><?= $product['restock_level'] ?></td>
                        <td class="text-right text-red font-bold"><?= $product['shortage'] ?></td>
                        <td class="text-right">N$<?= formatCurrency($product['price']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No low stock items found</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'stock_variance': ?>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Product</th>
                    <th class="text-right">Opening</th>
                    <th class="text-right">Received</th>
                    <th class="text-right">Sold</th>
                    <th class="text-right">Damaged</th>
                    <th class="text-right">Closing</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['variance'])): ?>
                    <?php foreach ($reportData['variance'] as $item): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($item['date'])) ?></td>
                        <td><?= htmlspecialchars($item['product_name']) ?></td>
                        <td class="text-right"><?= $item['opening_quantity'] ?></td>
                        <td class="text-right text-green">+<?= $item['received_quantity'] ?></td>
                        <td class="text-right text-red">-<?= $item['sold_quantity'] ?></td>
                        <td class="text-right text-red">-<?= $item['damaged_quantity'] ?></td>
                        <td class="text-right font-bold"><?= $item['closing_quantity'] ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="7" class="no-data">No stock variance data found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'refunds': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Refunds</div>
                <div class="value"><?= $reportData['summary']['total_refunds'] ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Total Amount</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Refund #</th>
                    <th>Order #</th>
                    <th>Date/Time</th>
                    <th>Cashier</th>
                    <th>Reason</th>
                    <th>Products</th>
                    <th class="text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['refunds'])): ?>
                    <?php foreach ($reportData['refunds'] as $refund): ?>
                    <tr>
                        <td>#<?= $refund['id'] ?></td>
                        <td>#<?= $refund['order_id'] ?></td>
                        <td><?= date('M j, Y H:i', strtotime($refund['created_at'])) ?></td>
                        <td><?= htmlspecialchars($refund['cashier_name'] ?? 'Unknown') ?></td>
                        <td><?= htmlspecialchars($refund['reason'] ?? '-') ?></td>
                        <td class="items-list"><?php renderTransactionItemsCell($refund['items'] ?? []); ?></td>
                        <td class="text-right text-red font-bold">N$<?= formatCurrency($refund['total_amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="6">Total</td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="7" class="no-data">No refunds found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'tabs_history': case 'voids': case 'reversed_transactions':
        require __DIR__ . '/../includes/tabs_history_voids_report_view.php';
    break; case 'cashier_sales': ?>
        <?php require __DIR__ . '/../includes/cashier_sales_report_view.php'; ?>
        
    <?php break; case 'terminal_sales': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Terminals</div>
                <div class="value"><?= $reportData['summary']['total_terminals'] ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Cash Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_cash']) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Card/EFT Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_card']) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Credit Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_credit']) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Grand Total</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_sales']) ?></div>
            </div>
        </div>
        <table>
            <thead>
                <tr>
                    <th>Terminal</th>
                    <th class="text-right">Orders</th>
                    <th class="text-right">Cash</th>
                    <th class="text-right">Card/EFT</th>
                    <th class="text-right">Credit</th>
                    <th class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['terminals'])): ?>
                    <?php foreach ($reportData['terminals'] as $terminal): ?>
                    <?php if ($terminal['grand_total'] > 0): ?>
                    <tr>
                        <td><?= htmlspecialchars($terminal['terminal_name']) ?></td>
                        <td class="text-right"><?= $terminal['order_count'] ?></td>
                        <td class="text-right">N$<?= formatCurrency($terminal['cash_sales']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($terminal['card_sales']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($terminal['credit_total']) ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($terminal['grand_total']) ?></td>
                    </tr>
                    <?php endif; ?>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="2">Total</td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_cash']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_card']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_credit']) ?></td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_sales']) ?></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No terminal sales found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

    <?php break; case 'gratuity':
    case 'tips': ?>
        <div class="summary-cards">
            <div class="summary-card positive">
                <div class="label">Total tips</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_tips'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Manual tips</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['manual_tips_total'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Checkout / tab gratuity</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['order_gratuity_total'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Entries</div>
                <div class="value"><?= (int) ($reportData['summary']['total_entries'] ?? 0) ?></div>
            </div>
        </div>

        <h3 class="section-title">Tips by payment method</h3>
        <table>
            <thead>
                <tr>
                    <th>Method</th>
                    <th class="text-right">Amount</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td>Cash</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['by_method']['cash'] ?? 0) ?></td>
                </tr>
                <tr>
                    <td>Card / EFT</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['by_method']['card'] ?? 0) ?></td>
                </tr>
                <tr>
                    <td>Inventory</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['by_method']['inventory'] ?? 0) ?></td>
                </tr>
                <?php if (($reportData['summary']['by_method']['other'] ?? 0) > 0): ?>
                <tr>
                    <td>Other</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['by_method']['other'] ?? 0) ?></td>
                </tr>
                <?php endif; ?>
                <tr class="total-row">
                    <td><strong>Total</strong></td>
                    <td class="text-right"><strong>N$<?= formatCurrency($reportData['summary']['total_tips'] ?? 0) ?></strong></td>
                </tr>
            </tbody>
        </table>

        <h3 class="section-title">Tips by cashier</h3>
        <table>
            <thead>
                <tr>
                    <th>Cashier</th>
                    <th class="text-right">Cash</th>
                    <th class="text-right">Card / EFT</th>
                    <th class="text-right">Inventory</th>
                    <th class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['by_cashier'])): ?>
                    <?php foreach ($reportData['by_cashier'] as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) ($row['cashier_name'] ?? 'Unknown')) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['cash_total'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['card_total'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['inventory_total'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['total'] ?? 0) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="5" class="no-data">No tips recorded for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>

        <h3 class="section-title">Tip entries</h3>
        <table>
            <thead>
                <tr>
                    <th>Date / time</th>
                    <th>Source</th>
                    <th>Cashier</th>
                    <th>Method</th>
                    <th class="text-right">Amount</th>
                    <th>Reference</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['entries'])): ?>
                    <?php foreach ($reportData['entries'] as $row): ?>
                    <tr>
                        <td><?= htmlspecialchars((string) ($row['created_at'] ?? '')) ?></td>
                        <td><?= htmlspecialchars((string) ($row['source'] ?? '')) ?></td>
                        <td><?= htmlspecialchars((string) ($row['cashier_name'] ?? 'Unknown')) ?></td>
                        <td><?= htmlspecialchars((string) ($row['payment_method'] ?? '')) ?></td>
                        <td class="text-right">N$<?= formatCurrency($row['amount'] ?? 0) ?></td>
                        <td><?= htmlspecialchars((string) ($row['reference'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="6" class="no-data">No tip entries for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'shift': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Logins</div>
                <div class="value"><?= $reportData['summary']['total_logins'] ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Logouts</div>
                <div class="value"><?= $reportData['summary']['total_logouts'] ?></div>
            </div>
        </div>
        
        <table>
            <thead>
                <tr>
                    <th>Date/Time</th>
                    <th>User</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['shifts'])): ?>
                    <?php foreach ($reportData['shifts'] as $shift): ?>
                    <tr>
                        <td><?= date('M j, Y H:i', strtotime($shift['action_time'])) ?></td>
                        <td><?= htmlspecialchars($shift['username'] ?? 'Unknown') ?></td>
                        <td>
                            <span class="badge <?= $shift['action_type'] === 'login' ? 'badge-success' : 'badge-warning' ?>">
                                <?= ucfirst($shift['action_type']) ?>
                            </span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr><td colspan="3" class="no-data">No shift data found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        
    <?php break; case 'profit_loss': ?>
        <h3 class="section-title">Revenue</h3>
        <table>
            <tbody>
                <tr>
                    <td>Cash & Card Order Sales</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['order_revenue']) ?></td>
                </tr>
                <tr>
                    <td>Credit Sales</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['summary']['credit_revenue']) ?></td>
                </tr>
                <tr class="total-row">
                    <td><strong>Total Revenue</strong></td>
                    <td class="text-right text-green"><strong>N$<?= formatCurrency($reportData['summary']['total_revenue']) ?></strong></td>
                </tr>
            </tbody>
        </table>
        
        <h3 class="section-title">Cost of Goods Sold</h3>
        <table>
            <tbody>
                <tr>
                    <td>Cost of Products Sold <span class="text-muted">(<?= htmlspecialchars($reportData['summary']['cost_method_label'], ENT_QUOTES, 'UTF-8') ?>)</span></td>
                    <td class="text-right text-red">N$<?= formatCurrency($reportData['summary']['cost_of_goods_sold']) ?></td>
                </tr>
            </tbody>
        </table>
        
        <h3 class="section-title">Gross Profit</h3>
        <table>
            <tbody>
                <tr class="total-row">
                    <td><strong>Gross Profit</strong></td>
                    <td class="text-right <?= $reportData['summary']['gross_profit'] >= 0 ? 'text-green' : 'text-red' ?>">
                        <strong>N$<?= formatCurrency($reportData['summary']['gross_profit']) ?></strong>
                    </td>
                </tr>
                <tr>
                    <td>Gross Margin</td>
                    <td class="text-right"><?= number_format($reportData['summary']['gross_margin'], 1) ?>%</td>
                </tr>
            </tbody>
        </table>
        
        <h3 class="section-title">Expenses</h3>
        <table>
            <tbody>
                <tr>
                    <td>Operating Expenses</td>
                    <td class="text-right text-red">N$<?= formatCurrency($reportData['summary']['expenses']) ?></td>
                </tr>
                <tr>
                    <td>Refunds</td>
                    <td class="text-right text-red">N$<?= formatCurrency($reportData['summary']['refunds']) ?></td>
                </tr>
            </tbody>
        </table>
        
        <h3 class="section-title">Net Profit</h3>
        <div class="summary-cards">
            <div class="summary-card <?= $reportData['summary']['net_profit'] >= 0 ? 'positive' : 'negative' ?>">
                <div class="label">Net Profit</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['net_profit']) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Net Margin</div>
                <div class="value"><?= number_format($reportData['summary']['net_margin'], 1) ?>%</div>
            </div>
        </div>
        
    <?php break; case 'vat':
        $vm = $reportData['vat_inclusive'] ?? 'exclusive';
        $modeText = $vm === 'inclusive' ? 'VAT included in prices' : ($vm === 'none' ? 'No VAT' : 'VAT excluded (ex VAT)');
    ?>
        <p class="section-title" style="margin-bottom:12px">Uses business VAT settings and sales totals (cash, EFT, credit, tab payments) for the period—same building blocks as the payment summary, plus tab payments.</p>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">VAT mode</div>
                <div class="value" style="font-size:1rem"><?= htmlspecialchars($modeText) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">VAT rate</div>
                <div class="value"><?= rtrim(rtrim(number_format($reportData['vat_rate'] ?? 0, 2, '.', ''), '0'), '.') ?: '0' ?>%</div>
            </div>
            <div class="summary-card">
                <div class="label">Total turnover (N$)</div>
                <div class="value">N$<?= formatCurrency($reportData['turnover'] ?? 0) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Calculated VAT (N$)</div>
                <div class="value">N$<?= formatCurrency($reportData['vat_amount'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Net / ex-VAT (N$)</div>
                <div class="value">N$<?= formatCurrency($reportData['ex_vat'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Gross incl. VAT (N$)</div>
                <div class="value">N$<?= formatCurrency($reportData['gross'] ?? 0) ?></div>
            </div>
        </div>
        <h3 class="section-title">Sales components</h3>
        <table>
            <thead>
                <tr>
                    <th>Source</th>
                    <th class="text-right">Amount (N$)</th>
                </tr>
            </thead>
            <tbody>
                <?php
                $comp = $reportData['components'] ?? [];
                $compRows = [
                    'Cash (orders)' => $comp['cash'] ?? 0,
                    'EFT / card' => $comp['eft'] ?? 0,
                    'Credit sales' => $comp['credit'] ?? 0,
                    'Tab payments (cash)' => $comp['tab_cash'] ?? 0,
                    'Tab payments (EFT)' => $comp['tab_eft'] ?? 0,
                ];
                foreach ($compRows as $label => $amt):
                ?>
                <tr>
                    <td><?= htmlspecialchars($label) ?></td>
                    <td class="text-right">N$<?= formatCurrency($amt) ?></td>
                </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td>Total</td>
                    <td class="text-right">N$<?= formatCurrency($reportData['turnover'] ?? 0) ?></td>
                </tr>
            </tbody>
        </table>
    <?php break; case 'audit_log':
        require __DIR__ . '/../includes/audit_log_report_view.php';
    break; case 'supplier_receiving': ?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Suppliers</div>
                <div class="value"><?= (int) ($reportData['summary']['supplier_count'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Line Items</div>
                <div class="value"><?= (int) ($reportData['summary']['total_lines'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Quantity</div>
                <div class="value"><?= (int) ($reportData['summary']['total_qty'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Total Cost</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_cost'] ?? 0) ?></div>
            </div>
        </div>

        <?php if (!empty($reportData['groups'])): ?>
            <?php foreach ($reportData['groups'] as $supplierName => $group): ?>
                <h3 style="margin: 1.25rem 0 0.5rem; font-size: 1rem;"><?= htmlspecialchars($supplierName) ?></h3>
                <table>
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Product</th>
                            <th>PO #</th>
                            <th>Received By</th>
                            <th class="text-right">Qty</th>
                            <th class="text-right">Cost</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($group['items'] as $item): ?>
                        <tr>
                            <td><?= date('M j, Y H:i', strtotime($item['receiving_date'])) ?></td>
                            <td><?= htmlspecialchars($item['product_name']) ?></td>
                            <td><?= !empty($item['po_id']) ? htmlspecialchars(poFormatNumber((int) $item['po_id'])) : '—' ?></td>
                            <td><?= htmlspecialchars($item['username'] ?? '') ?></td>
                            <td class="text-right"><?= (int) $item['quantity_added'] ?></td>
                            <td class="text-right">N$<?= formatCurrency($item['total_cost']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                        <tr class="total-row">
                            <td colspan="4">Subtotal — <?= htmlspecialchars($supplierName) ?></td>
                            <td class="text-right"><?= (int) $group['total_qty'] ?></td>
                            <td class="text-right">N$<?= formatCurrency($group['total_cost']) ?></td>
                        </tr>
                    </tbody>
                </table>
            <?php endforeach; ?>
        <?php else: ?>
            <table>
                <tbody>
                    <tr><td class="no-data">No receiving records found for this period</td></tr>
                </tbody>
            </table>
        <?php endif; ?>

    <?php break; default: ?>
        <div class="no-data">Unknown report type: <?= htmlspecialchars($reportType) ?></div>
    <?php endswitch; ?>

    <?php
    $canEditReportAmounts = false;
    if (strtolower((string) ($_SESSION['role'] ?? '')) === 'admin') {
        try {
            try {
                $db->exec("ALTER TABLE product_settings ADD COLUMN admin_edit_report_amounts BOOLEAN NOT NULL DEFAULT 0");
            } catch (PDOException $e) {
            }
            $editAmtRow = $db->query("SELECT admin_edit_report_amounts FROM product_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $canEditReportAmounts = (int) ($editAmtRow['admin_edit_report_amounts'] ?? 0) === 1;
        } catch (PDOException $e) {
            $canEditReportAmounts = false;
        }
    }
    ?>
    <script>
    window.REPORT_OVERRIDE_META = <?= json_encode([
        'report_scope' => $reportScope,
        'report_type' => $reportType,
        'start_date' => $startDateTime,
        'end_date' => $endDateTime,
        'cashier_id' => $cashierId,
        'terminal_mac' => $terminalMac,
        'creditor_id' => $creditorId,
        'category' => $category,
        'supplier_id' => $supplierId,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    window.REPORT_AMOUNT_OVERRIDES = <?= json_encode($reportAmountOverrides, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
    window.REPORT_OVERRIDE_CAN_EDIT = <?= $canEditReportAmounts ? 'true' : 'false' ?>;
    </script>
    <script>
    (function () {
        const MONEY_RE = /([+\u2212\-]?)\s*N\$\s*([\d,]+(?:\.\d+)?)/i;
        const CAN_EDIT = !!window.REPORT_OVERRIDE_CAN_EDIT;
        let overrides = Object.assign({}, window.REPORT_AMOUNT_OVERRIDES || {});

        function parseMoney(text) {
            if (text == null) return null;
            const m = String(text).match(MONEY_RE);
            if (!m) return null;
            const sign = (m[1] === '-' || m[1] === '\u2212') ? -1 : 1;
            return sign * parseFloat(m[2].replace(/,/g, ''));
        }

        function hasCurrency(text) {
            return parseMoney(text) !== null;
        }

        function formatMoney(value, sampleText) {
            const n = Number(value) || 0;
            const abs = Math.abs(n).toLocaleString('en-US', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            });
            const sample = sampleText || '';
            if (/\+\s*N\$/i.test(sample)) {
                return (n < 0 ? '\u2212 N$' : '+ N$') + abs;
            }
            if (/[\u2212\-]\s*N\$/i.test(sample) || (n < 0 && /N\$/i.test(sample))) {
                return (n < 0 ? '\u2212 N$' : 'N$') + abs;
            }
            return (n < 0 ? '-N$' : 'N$') + abs;
        }

        function getMoneyText(el) {
            const clone = el.cloneNode(true);
            clone.querySelectorAll('.override-revert-btn').forEach((node) => node.remove());
            return (clone.textContent || '').trim();
        }

        function setMoneyText(el, value) {
            const sample = el.dataset.moneySample || getMoneyText(el);
            const formatted = formatMoney(value, sample);
            const revertBtn = el.querySelector(':scope > .override-revert-btn');
            const strong = el.querySelector(':scope > strong');
            if (strong && !revertBtn && el.children.length === 1) {
                strong.textContent = formatted;
            } else {
                Array.from(el.childNodes).forEach((node) => {
                    if (node.nodeType === Node.ELEMENT_NODE && node.classList.contains('override-revert-btn')) {
                        return;
                    }
                    el.removeChild(node);
                });
                if (revertBtn) {
                    el.insertBefore(document.createTextNode(formatted), revertBtn);
                } else {
                    el.textContent = formatted;
                }
            }
            el.dataset.moneySample = sample;
        }

        function normalizeLabel(text) {
            return String(text || '')
                .toLowerCase()
                .replace(/\(.*?\)/g, ' ')
                .replace(/[^a-z0-9]+/g, ' ')
                .replace(/\b(total|order|orders|sales|amount|n)\b/g, ' ')
                .replace(/\s+/g, ' ')
                .trim();
        }

        function normalizeKeyPart(text) {
            return String(text || '')
                .toLowerCase()
                .replace(/\s+/g, ' ')
                .trim();
        }

        function labelsMatch(a, b) {
            const na = normalizeLabel(a);
            const nb = normalizeLabel(b);
            if (!na || !nb) return false;
            if (na === nb) return true;
            if (na.includes(nb) || nb.includes(na)) return true;
            const tokensA = new Set(na.split(' ').filter(Boolean));
            const tokensB = new Set(nb.split(' ').filter(Boolean));
            let overlap = 0;
            tokensA.forEach(t => { if (tokensB.has(t)) overlap++; });
            return overlap > 0 && (overlap >= Math.min(tokensA.size, tokensB.size));
        }

        function isNestedItemAmount(el) {
            return !!(el.closest('.tx-items, .tx-item-line, .items-list, .hint'));
        }

        function isTotalRow(tr) {
            return tr && tr.classList.contains('total-row');
        }

        function getHeaderCells(table) {
            const ths = table.querySelectorAll('thead th');
            return Array.from(ths).map(th => (th.textContent || '').trim());
        }

        function visualColIndex(td) {
            const tr = td.parentElement;
            let idx = 0;
            for (const cell of tr.children) {
                if (cell === td) return idx;
                idx += parseInt(cell.getAttribute('colspan') || '1', 10);
            }
            return td.cellIndex;
        }

        function cellAtVisualCol(tr, visualCol) {
            let idx = 0;
            for (const cell of tr.children) {
                const span = parseInt(cell.getAttribute('colspan') || '1', 10);
                if (visualCol >= idx && visualCol < idx + span) return cell;
                idx += span;
            }
            return null;
        }

        function dataRows(table) {
            return Array.from(table.querySelectorAll('tbody tr')).filter(tr =>
                !isTotalRow(tr) && !tr.querySelector('.no-data')
            );
        }

        function totalRows(table) {
            return Array.from(table.querySelectorAll('tbody tr.total-row'));
        }

        function currencyCellsInRow(tr) {
            return Array.from(tr.querySelectorAll('td')).filter(td =>
                !isNestedItemAmount(td) && hasCurrency(getMoneyText(td))
            );
        }

        function findRowTotalCell(tr, headers) {
            const cells = currencyCellsInRow(tr);
            if (cells.length < 2) return null;
            for (let i = cells.length - 1; i >= 0; i--) {
                const col = visualColIndex(cells[i]);
                const header = (headers[col] || '').toLowerCase();
                if ((/\b(total|grand)\b/.test(header) && !/subtotal/.test(header)) || header === 'total') {
                    return cells[i];
                }
            }
            for (const cell of cells) {
                const header = (headers[visualColIndex(cell)] || '').toLowerCase();
                if (/outstanding|balance|due/.test(header)) return cell;
            }
            const bold = cells.filter(c => c.classList.contains('font-bold'));
            if (bold.length) return bold[bold.length - 1];
            return cells[cells.length - 1];
        }

        function findOutstandingPair(tr, headers, totalCell) {
            if (!totalCell) return null;
            const totalHeader = (headers[visualColIndex(totalCell)] || '').toLowerCase();
            if (!/outstanding|balance|due/.test(totalHeader)) return null;
            const cells = currencyCellsInRow(tr).filter(c => c !== totalCell);
            let amountCell = null;
            let paidCell = null;
            for (const cell of cells) {
                const h = (headers[visualColIndex(cell)] || '').toLowerCase();
                if (/amount|total|sale/.test(h) && !/paid|outstanding/.test(h)) amountCell = cell;
                if (/paid|received/.test(h)) paidCell = cell;
            }
            if (amountCell && paidCell) return { amountCell, paidCell };
            if (cells.length >= 2) return { amountCell: cells[0], paidCell: cells[1] };
            return null;
        }

        function getSectionTitle(el) {
            const table = el.closest('table');
            if (table) {
                let node = table.previousElementSibling;
                while (node) {
                    if (node.matches && node.matches('h3.section-title')) {
                        return normalizeKeyPart(node.textContent);
                    }
                    node = node.previousElementSibling;
                }
                const caption = table.querySelector('caption');
                if (caption) return normalizeKeyPart(caption.textContent);
            }
            if (el.closest('.summary-card')) return 'summary cards';
            return 'report';
        }

        function getRowKey(tr) {
            if (!tr || isTotalRow(tr)) return '';
            const firstCell = tr.querySelector('td:first-child');
            const text = firstCell ? firstCell.textContent.replace(/\s+/g, ' ').trim() : '';
            if (text && !/^total\b/i.test(text)) return normalizeKeyPart(text);
            const table = tr.closest('table');
            if (!table) return 'row';
            const rows = dataRows(table);
            return 'row_' + rows.indexOf(tr);
        }

        function getColumnKey(el, headers) {
            if (el.classList.contains('value') && el.closest('.summary-card')) {
                const label = el.closest('.summary-card').querySelector('.label');
                return normalizeKeyPart(label ? label.textContent : 'value');
            }
            const td = el.closest('td') || el;
            if (td.tagName !== 'TD') return 'amount';
            const col = visualColIndex(td);
            return normalizeKeyPart(headers[col] || ('col_' + col));
        }

        function getCellKey(el) {
            const td = el.closest('td') || el;
            const tr = td.closest('tr');
            const table = td.closest('table');
            const headers = table ? getHeaderCells(table) : [];
            return [getSectionTitle(el), getRowKey(tr), getColumnKey(el, headers)].join('|');
        }

        function markAmountCell(el) {
            if (!el || el.classList.contains('report-amount-cell')) return;
            el.classList.add('report-amount-cell');
            el.dataset.moneySample = getMoneyText(el);
            if (CAN_EDIT) {
                el.classList.add('editable-amount');
                el.title = 'Double-click to edit amount';
            }
        }

        function initReportAmountCells() {
            document.querySelectorAll('table').forEach(table => {
                const headers = getHeaderCells(table);
                dataRows(table).forEach(tr => {
                    const totalCell = findRowTotalCell(tr, headers);
                    currencyCellsInRow(tr).forEach(td => {
                        if (totalCell && td === totalCell && currencyCellsInRow(tr).length > 1) {
                            td.classList.add('amount-row-total');
                            return;
                        }
                        markAmountCell(td);
                    });
                });
            });

            document.querySelectorAll('.summary-card .value').forEach(el => {
                if (hasCurrency(getMoneyText(el))) markAmountCell(el);
            });

            document.querySelectorAll('table tbody tr').forEach(tr => {
                if (isTotalRow(tr)) return;
                const cells = currencyCellsInRow(tr);
                if (!tr.closest('table').querySelector('thead') && cells.length) {
                    cells.forEach(markAmountCell);
                }
            });
        }

        function assignCellKeys() {
            document.querySelectorAll('.report-amount-cell').forEach(el => {
                el.dataset.cellKey = getCellKey(el);
            });
        }

        function captureOriginalAmounts() {
            document.querySelectorAll('.report-amount-cell').forEach(el => {
                if (el.dataset.originalAmount == null) {
                    const val = parseMoney(getMoneyText(el));
                    if (val !== null) el.dataset.originalAmount = String(val);
                }
            });
        }

        function ensureRevertButton(el) {
            if (!CAN_EDIT || el.querySelector('.override-revert-btn')) return;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'override-revert-btn';
            btn.title = 'Revert to original calculated amount';
            btn.textContent = '\u21BA';
            btn.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
                revertOverride(el);
            });
            el.appendChild(btn);
        }

        function markOverrideState(el, ov) {
            el.classList.add('has-override');
            el.dataset.overrideId = String(ov.id);
            ensureRevertButton(el);
        }

        function clearOverrideState(el) {
            el.classList.remove('has-override');
            delete el.dataset.overrideId;
            el.querySelector('.override-revert-btn')?.remove();
        }

        function sumColumn(table, visualCol) {
            let sum = 0;
            dataRows(table).forEach(tr => {
                const cell = cellAtVisualCol(tr, visualCol);
                if (!cell || isNestedItemAmount(cell)) return;
                const v = parseMoney(getMoneyText(cell));
                if (v !== null) sum += v;
            });
            return sum;
        }

        function updateRowTotal(tr, headers) {
            const totalCell = findRowTotalCell(tr, headers);
            if (!totalCell) return null;
            const pair = findOutstandingPair(tr, headers, totalCell);
            let total;
            if (pair) {
                const amount = parseMoney(getMoneyText(pair.amountCell)) || 0;
                const paid = parseMoney(getMoneyText(pair.paidCell)) || 0;
                total = amount - paid;
                totalCell.classList.toggle('text-red', total > 0);
            } else {
                const components = currencyCellsInRow(tr).filter(c => c !== totalCell);
                total = components.reduce((s, c) => s + (parseMoney(getMoneyText(c)) || 0), 0);
            }
            setMoneyText(totalCell, total);
            return { totalCell, total, col: visualColIndex(totalCell) };
        }

        function updateTableTotals(table, editedVisualCol) {
            const headers = getHeaderCells(table);
            const colsToRefresh = new Set();
            if (editedVisualCol != null) colsToRefresh.add(editedVisualCol);

            dataRows(table).forEach(tr => {
                const result = updateRowTotal(tr, headers);
                if (result) colsToRefresh.add(result.col);
            });

            const sampleRow = dataRows(table)[0];
            if (sampleRow) {
                currencyCellsInRow(sampleRow).forEach(td => colsToRefresh.add(visualColIndex(td)));
                const rt = findRowTotalCell(sampleRow, headers);
                if (rt) colsToRefresh.add(visualColIndex(rt));
            }

            const footerUpdates = [];
            totalRows(table).forEach(tr => {
                colsToRefresh.forEach(col => {
                    const cell = cellAtVisualCol(tr, col);
                    if (!cell || !hasCurrency(getMoneyText(cell))) return;
                    const sum = sumColumn(table, col);
                    setMoneyText(cell, sum);
                    footerUpdates.push({
                        header: headers[col] || '',
                        value: sum,
                        col
                    });
                });
            });

            if (!totalRows(table).length && editedVisualCol != null) {
                footerUpdates.push({
                    header: headers[editedVisualCol] || '',
                    value: sumColumn(table, editedVisualCol),
                    col: editedVisualCol
                });
            }

            return footerUpdates;
        }

        function updateSummaryCards(footerUpdates, table) {
            const cards = Array.from(document.querySelectorAll('.summary-card'));
            if (!cards.length) return;

            const headers = table ? getHeaderCells(table) : [];

            footerUpdates.forEach(upd => {
                cards.forEach(card => {
                    const label = card.querySelector('.label');
                    const valueEl = card.querySelector('.value');
                    if (!label || !valueEl || !hasCurrency(getMoneyText(valueEl))) return;
                    const labelText = label.textContent || '';
                    if (labelsMatch(labelText, upd.header) ||
                        labelsMatch(labelText, upd.header.replace(/\/.*/, '')) ||
                        (/cash/i.test(labelText) && /^cash$/i.test(upd.header.trim())) ||
                        (/card|eft/i.test(labelText) && /card|eft/i.test(upd.header)) ||
                        (/credit/i.test(labelText) && /^credit$/i.test(upd.header.trim()))) {
                        const isGrandCard = /grand\s*total|total\s*sales|total\s*amount|total\s*cost|total\s*tips/i.test(labelText);
                        const isTotalCol = /\b(total|grand)\b/i.test(upd.header);
                        if (isGrandCard && !isTotalCol) return;
                        if (!isGrandCard && isTotalCol && !labelsMatch(labelText, upd.header)) return;
                        if (overrides[valueEl.dataset.cellKey]) return;
                        setMoneyText(valueEl, upd.value);
                    }
                });
            });

            const grandCards = cards.filter(card => {
                const label = (card.querySelector('.label')?.textContent || '');
                return /grand\s*total|total\s*sales|total\s*amount|total\s*cost|total\s*tips|net\s*total/i.test(label);
            });

            if (grandCards.length && table) {
                let grand = null;
                const totalColIdx = headers.findIndex(h => {
                    const x = (h || '').toLowerCase().trim();
                    return x === 'total' || x === 'grand total' || /^total\b/.test(x);
                });
                if (totalColIdx >= 0) {
                    grand = sumColumn(table, totalColIdx);
                } else if (footerUpdates.length) {
                    const seen = new Set();
                    grand = 0;
                    footerUpdates.forEach(u => {
                        if (/\b(total|grand)\b/i.test(u.header) && !/^credit$/i.test(u.header.trim())) return;
                        if (seen.has(u.col)) return;
                        seen.add(u.col);
                        grand += u.value;
                    });
                }
                if (grand != null) {
                    grandCards.forEach(card => {
                        const valueEl = card.querySelector('.value');
                        if (valueEl && !overrides[valueEl.dataset.cellKey]) {
                            setMoneyText(valueEl, grand);
                        }
                    });
                }
            }
        }

        function afterAmountEdit(el) {
            const td = el.closest('td') || el;
            const table = td.closest('table');
            if (table && td.tagName === 'TD') {
                const col = visualColIndex(td);
                const updates = updateTableTotals(table, col);
                updateSummaryCards(updates, table);
            }
        }

        function applySavedOverrides() {
            const tableCells = [];
            const summaryCells = [];

            document.querySelectorAll('.report-amount-cell').forEach(el => {
                const key = el.dataset.cellKey;
                if (!key || !overrides[key]) return;
                if (el.closest('.summary-card')) summaryCells.push(el);
                else tableCells.push(el);
            });

            tableCells.forEach(el => {
                const ov = overrides[el.dataset.cellKey];
                setMoneyText(el, ov.adjusted_amount);
                markOverrideState(el, ov);
            });

            const touchedTables = new Set();
            tableCells.forEach(el => {
                const table = el.closest('table');
                if (table) touchedTables.add(table);
            });
            touchedTables.forEach(table => {
                const updates = updateTableTotals(table, null);
                updateSummaryCards(updates, table);
            });

            summaryCells.forEach(el => {
                const ov = overrides[el.dataset.cellKey];
                setMoneyText(el, ov.adjusted_amount);
                markOverrideState(el, ov);
            });
        }

        async function persistOverride(el, originalAmount, adjustedAmount) {
            if (!CAN_EDIT) return null;
            const cellKey = el.dataset.cellKey || getCellKey(el);
            el.dataset.cellKey = cellKey;

            const payload = Object.assign({}, window.REPORT_OVERRIDE_META || {}, {
                action: 'save',
                cell_key: cellKey,
                original_amount: originalAmount,
                adjusted_amount: adjustedAmount
            });

            const res = await fetch('report_amount_override_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!data.success) {
                alert(data.error || 'Failed to save report change');
                return null;
            }
            overrides[cellKey] = data.override;
            markOverrideState(el, data.override);
            return data.override;
        }

        async function revertOverride(el) {
            if (!CAN_EDIT) return;
            const cellKey = el.dataset.cellKey;
            const ov = overrides[cellKey];
            if (!ov) return;

            const payload = Object.assign({}, window.REPORT_OVERRIDE_META || {}, {
                action: 'revert',
                override_id: ov.id,
                cell_key: cellKey
            });

            const res = await fetch('report_amount_override_api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!data.success) {
                alert(data.error || 'Failed to revert report change');
                return;
            }

            delete overrides[cellKey];
            clearOverrideState(el);
            setMoneyText(el, ov.original_amount);
            afterAmountEdit(el);
        }

        function startEdit(el) {
            if (!CAN_EDIT || el.classList.contains('editing')) return;
            const current = parseMoney(getMoneyText(el));
            if (current === null) return;

            el.classList.add('editing');
            el.dataset.moneySample = el.dataset.moneySample || getMoneyText(el);
            const input = document.createElement('input');
            input.type = 'number';
            input.step = '0.01';
            input.className = 'amount-edit-input';
            input.value = String(current);
            const revertBtn = el.querySelector('.override-revert-btn');
            Array.from(el.childNodes).forEach((node) => {
                if (node === revertBtn) return;
                el.removeChild(node);
            });
            el.insertBefore(input, revertBtn || null);
            input.focus();
            input.select();

            let finished = false;
            const finish = (commit) => {
                if (finished) return;
                finished = true;
                const raw = input.value.trim();
                el.classList.remove('editing');
                input.remove();
                if (!commit || raw === '') {
                    setMoneyText(el, current);
                    return;
                }
                const next = parseFloat(raw);
                if (Number.isNaN(next)) {
                    setMoneyText(el, current);
                    return;
                }
                setMoneyText(el, next);
                afterAmountEdit(el);

                const existing = overrides[el.dataset.cellKey];
                const originalAmount = existing
                    ? existing.original_amount
                    : parseFloat(el.dataset.originalAmount || String(current));
                if (Math.abs(next - originalAmount) < 0.00001) {
                    if (existing) revertOverride(el);
                    return;
                }
                persistOverride(el, originalAmount, next);
            };

            input.addEventListener('keydown', (e) => {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    finish(true);
                } else if (e.key === 'Escape') {
                    e.preventDefault();
                    finish(false);
                }
            });
            input.addEventListener('blur', () => finish(true));
        }

        initReportAmountCells();
        assignCellKeys();
        captureOriginalAmounts();
        applySavedOverrides();

        if (CAN_EDIT) {
            document.addEventListener('dblclick', (e) => {
                const target = e.target.closest('.editable-amount');
                if (!target || target.classList.contains('editing')) return;
                e.preventDefault();
                startEdit(target);
            });
        }
    })();
    </script>

    <?php if ($canBulkDeleteExpenses): ?>
    <script src="../sweetalert2@11.js"></script>
    <script>
    (function () {
        var selectAll = document.getElementById('expensesSelectAll');
        var deleteBtn = document.getElementById('expensesBulkDeleteBtn');
        var countEl = document.getElementById('expensesSelectedCount');
        if (!deleteBtn) return;

        function rowChecks() {
            return Array.from(document.querySelectorAll('.expense-row-check'));
        }

        function selectedIds() {
            return rowChecks().filter(function (cb) { return cb.checked; }).map(function (cb) {
                return cb.value;
            });
        }

        function refreshBulkUi() {
            var ids = selectedIds();
            deleteBtn.disabled = ids.length === 0;
            if (countEl) {
                countEl.textContent = ids.length + ' selected';
            }
            if (selectAll) {
                var checks = rowChecks();
                selectAll.checked = checks.length > 0 && checks.every(function (cb) { return cb.checked; });
                selectAll.indeterminate = ids.length > 0 && !selectAll.checked;
            }
        }

        rowChecks().forEach(function (cb) {
            cb.addEventListener('change', refreshBulkUi);
        });
        if (selectAll) {
            selectAll.addEventListener('change', function () {
                rowChecks().forEach(function (cb) { cb.checked = selectAll.checked; });
                refreshBulkUi();
            });
        }

        var skipVoidPin = <?= $expensesBulkSkipVoidPin ? 'true' : 'false' ?>;

        function submitExpenseBulkDelete(ids, pin) {
            var form = document.createElement('form');
            form.method = 'POST';
            form.action = '../bulk_delete_expenses.php';

            ids.forEach(function (id) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'delete_ids[]';
                input.value = id;
                form.appendChild(input);
            });

            var pinInput = document.createElement('input');
            pinInput.type = 'hidden';
            pinInput.name = 'manager_void_pin';
            pinInput.value = pin || '';
            form.appendChild(pinInput);

            var returnInput = document.createElement('input');
            returnInput.type = 'hidden';
            returnInput.name = 'return_url';
            returnInput.value = <?= json_encode($expensesBulkReturnUrl, JSON_UNESCAPED_SLASHES) ?>;
            form.appendChild(returnInput);

            var sourceInput = document.createElement('input');
            sourceInput.type = 'hidden';
            sourceInput.name = 'delete_source';
            sourceInput.value = 'expenses_report';
            form.appendChild(sourceInput);

            document.body.appendChild(form);
            form.submit();
        }

        deleteBtn.addEventListener('click', function () {
            var ids = selectedIds();
            if (!ids.length) return;

            if (skipVoidPin) {
                Swal.fire({
                    title: 'Delete selected expenses?',
                    text: 'This removes ' + ids.length + ' transaction(s) and records an audit trail.',
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#ef4444',
                    cancelButtonColor: '#6b7280',
                    confirmButtonText: 'Delete selected'
                }).then(function (result) {
                    if (!result.isConfirmed) return;
                    submitExpenseBulkDelete(ids, '');
                });
                return;
            }

            Swal.fire({
                title: 'Delete selected expenses?',
                text: 'This removes ' + ids.length + ' transaction(s) and records an audit trail. Enter manager void PIN.',
                icon: 'warning',
                input: 'password',
                inputLabel: 'Manager void PIN',
                inputAttributes: { autocapitalize: 'off', autocomplete: 'off', inputmode: 'numeric' },
                showCancelButton: true,
                confirmButtonColor: '#ef4444',
                cancelButtonColor: '#6b7280',
                confirmButtonText: 'Delete selected'
            }).then(function (result) {
                if (!result.isConfirmed) return;
                submitExpenseBulkDelete(ids, result.value || '');
            });
        });

        refreshBulkUi();
    })();
    </script>
    <?php endif; ?>
    
</body>
</html>
