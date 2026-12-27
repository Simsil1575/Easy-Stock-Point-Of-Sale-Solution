<?php
// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Set timezone to Central Africa Time (CAT)
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    // Redirect to login page if not logged in
    header("Location: ../");
    exit();
}



// Optimized database connections with connection pooling
class DatabaseManager {
    private static $connections = [];
    
    public static function getConnection($dbPath) {
        if (!isset(self::$connections[$dbPath])) {
            try {
                $pdo = new PDO("sqlite:$dbPath");
                $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $pdo->setAttribute(PDO::ATTR_TIMEOUT, 30);
                self::$connections[$dbPath] = $pdo;
            } catch (PDOException $e) {
                error_log("Database connection failed for $dbPath: " . $e->getMessage());
                throw $e;
            }
        }
        return self::$connections[$dbPath];
    }
}

// Get database connections
try {
    $db = DatabaseManager::getConnection('../pos.db');
    $activationDb = DatabaseManager::getConnection('../active.db');
    $infoDb = DatabaseManager::getConnection('../info.db');
    $userDb = DatabaseManager::getConnection('../user.db');
} catch (PDOException $e) {
    echo "Connection failed: " . $e->getMessage();
    exit;
}

// Receipt printing mode (receipt.php vs qzreceipt.php)
$use_qz_tray = 0;
try {
    $db->exec("ALTER TABLE product_settings ADD COLUMN use_qz_tray BOOLEAN NOT NULL DEFAULT 0");
} catch (PDOException $e) {
    // Column already exists, continue
}
try {
    $settingStmt = $db->query("SELECT use_qz_tray FROM product_settings LIMIT 1");
    $setting = $settingStmt->fetch(PDO::FETCH_ASSOC);
    $use_qz_tray = (int)($setting['use_qz_tray'] ?? 0);
} catch (PDOException $e) {
    $use_qz_tray = 0;
}

// All users for cash up modal dropdown
$allCashUpEmployees = [];
try {
    $allCashUpEmployees = $userDb->query("SELECT id, username, role FROM users ORDER BY username")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // If query fails, leave empty
}

// Load display settings for cash back section visibility (same as admin)
$enableCashbackSection = 1;
try {
    $settingsQuery = $db->query("SELECT enable_cashback_section FROM product_settings LIMIT 1");
    $settings = $settingsQuery->fetch(PDO::FETCH_ASSOC);
    if ($settings && isset($settings['enable_cashback_section'])) {
        $enableCashbackSection = (int) $settings['enable_cashback_section'];
    }
} catch (PDOException $e) {
    // Column might not exist yet, default to enabled
}

require_once __DIR__ . '/../includes/role_display_settings_helper.php';
$cashupHideExpectedUi = cashupHideExpectedForSession($db);

// Check activation status
$activationStatus = $activationDb->query("SELECT COUNT(*) FROM software_keys WHERE is_used = 1")->fetchColumn();
if ($activationStatus == 0) {
    header('Location: settings');
    exit();
}

require_once __DIR__ . '/../business_day_helper.php';
require_once __DIR__ . '/../cogs_helper.php';
require_once __DIR__ . '/../cash_transactions_totals_helper.php';

$businessInfo = [];
try {
    $businessInfo = $infoDb->query("SELECT * FROM business_info LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
} catch (PDOException $e) {
    $businessInfo = [];
}

// Match admin/cash.php business-day boundaries
$bdCtx = bdLoadBusinessHoursContext(__DIR__ . '/../info.db');
$closingTime = $bdCtx['closing_time'];
$isAfterMidnight = $bdCtx['is_after_midnight'];
$openingTime = $bdCtx['opening_time'] ?? '08:00';
$cashUpOpenHourDefault = (int) substr(preg_replace('/[^0-9:]/', '', (string) $openingTime) ?: '08:00', 0, 2);
$cashUpCloseHourDefault = (int) substr(preg_replace('/[^0-9:]/', '', (string) $closingTime) ?: '22:00', 0, 2);
$menuBusinessHours = $bdCtx;
require_once __DIR__ . '/../includes/cashup_load_report_dates.php';
$cashUpClosingHmJs = '22:00';
if (!empty($closingTime) && preg_match('/^(\d{1,2}:\d{2})/', trim($closingTime), $cashUpClosingMatch)) {
    $cashUpClosingHmJs = $cashUpClosingMatch[1];
}
$currentBusinessDate = bdDefaultSelectedDate($closingTime, $isAfterMidnight);
$nextBusinessDay = date('Y-m-d', strtotime($currentBusinessDate . ' +1 day'));
$bdWhereCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
$bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
$bdWherePPayment = bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
$bdWhereEPayment = bdSingleDayWhereSql('e.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);

// Optimized business day WHERE clause with caching
class BusinessDayCache {
    private static $cache = [];
    
    public static function getWhereClause($dateField, $startDate, $endDate, $closingTime, $isAfterMidnight) {
        $cacheKey = "$dateField-$startDate-$endDate-$closingTime-$isAfterMidnight";
        
        if (!isset(self::$cache[$cacheKey])) {
            self::$cache[$cacheKey] = bdDateRangeWhereSql($dateField, $startDate, $endDate, $closingTime, $isAfterMidnight);
        }
        
        return self::$cache[$cacheKey];
    }
    
    public static function clearCache() {
        self::$cache = [];
    }
}

// Optimized function to get total cash in for date range (using business days)
function getTotalCashIn($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        $whereClause = BusinessDayCache::getWhereClause('created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) 
            FROM cash_transactions 
            WHERE type = 'cash-in' AND ($whereClause)
        ");
        $stmt->execute();
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error in getTotalCashIn: " . $e->getMessage());
        return 0;
    }
}

// Optimized function to get total cash out for date range (using business days)
function getTotalCashOut($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        $whereClause = BusinessDayCache::getWhereClause('created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $stmt = $db->prepare('
            SELECT ' . cashWithdrawalsSumSql() . '
            FROM cash_transactions 
            WHERE (' . $whereClause . ')
        ');
        $stmt->execute();
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error in getTotalCashOut: " . $e->getMessage());
        return 0;
    }
}
?>       
            <?php
// Handle date selection
if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['selected_date'])) {
    $selectedDate = $_POST['selected_date'];
    $startDate = $selectedDate;
    $endDate = $selectedDate;
} else {
    // Default to current year if no date selected
    $selectedDate = date('Y-m-d');
    $startDate = date('Y-01-01');
    $endDate = date('Y-12-31');
}

// Optimized function to get total sales (using business days with caching)
function getCashSales($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        // Check if eft_payments table exists (cached check)
        static $eftTableExists = null;
        if ($eftTableExists === null) {
        try {
            $checkEftTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'");
            $eftTableExists = ($checkEftTable->fetchColumn() !== false);
        } catch (PDOException $e) {
            $eftTableExists = false;
            }
        }
        
        $orderWhereClause = BusinessDayCache::getWhereClause('o.created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $paymentWhereClause = BusinessDayCache::getWhereClause('p.payment_date', $startDate, $endDate, $closingTime, $isAfterMidnight);
        
        if ($eftTableExists) {
            $stmt = $db->prepare("
                SELECT 
                    (SELECT COALESCE(SUM(o.total), 0) 
                     FROM orders o
                     LEFT JOIN eft_payments e ON o.id = e.order_id
                     WHERE e.order_id IS NULL AND ($orderWhereClause))
                    +
                    (SELECT COALESCE(SUM(p.amount), 0) 
                     FROM payments p 
                     WHERE ($paymentWhereClause))
            ");
        } else {
            $stmt = $db->prepare("
                SELECT 
                    (SELECT COALESCE(SUM(total), 0) 
                     FROM orders o
                     WHERE ($orderWhereClause))
                    +
                    (SELECT COALESCE(SUM(amount), 0) 
                     FROM payments p
                     WHERE ($paymentWhereClause))
            ");
        }
        
        $stmt->execute();
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error in getCashSales: " . $e->getMessage());
        return 0;
    }
}

// Function to get total credit sales (using business days)
function getCreditSales($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        $whereClause = BusinessDayCache::getWhereClause('created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(total_amount - paid_amount), 0)
            FROM credit_sales 
            WHERE ($whereClause)
        ");
        $stmt->execute();
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error in getCreditSales: " . $e->getMessage());
        return 0;
    }
}

// Function to get total cost of goods sold (using business days)
function getCostOfGoodsSold($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        $orderWhereClause = BusinessDayCache::getWhereClause('o.created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $creditWhereClause = BusinessDayCache::getWhereClause('cs.created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);

        return sumCostOfGoodsSoldForWhere($db, $orderWhereClause, $creditWhereClause);
    } catch (PDOException $e) {
        error_log("Error in getCostOfGoodsSold: " . $e->getMessage());
        return 0;
    }
}

// Function to calculate gross profit
function calculateGrossProfit($totalSales, $costOfGoodsSold) {
    return floatval($totalSales) - floatval($costOfGoodsSold);
}

// Function to get top-selling products (using business days)
function getTopSellingProducts($db, $startDate, $endDate, $closingTime, $isAfterMidnight, $limit = 10) {
    try {
        $orderWhereClause = BusinessDayCache::getWhereClause('o.created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $creditWhereClause = BusinessDayCache::getWhereClause('cs.created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        
        $stmt = $db->prepare("
            SELECT product_name, SUM(quantity) as total_quantity
            FROM (
                SELECT oi.product_name, oi.quantity
                FROM order_items oi
                JOIN orders o ON oi.order_id = o.id
                WHERE ($orderWhereClause)
                UNION ALL
                SELECT csi.product_name, csi.quantity 
                FROM credit_sale_items csi
                JOIN credit_sales cs ON csi.sale_id = cs.id
                WHERE ($creditWhereClause)
            ) combined
            GROUP BY product_name
            ORDER BY total_quantity DESC
            LIMIT :limit
        ");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error in getTopSellingProducts: " . $e->getMessage());
        return [];
    }
}

// Function to get unpaid credit sales (using business days)
function getUnpaidCreditSales($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        $whereClause = BusinessDayCache::getWhereClause('created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(total_amount - paid_amount), 0) as unpaid_amount
            FROM credit_sales
            WHERE ($whereClause) AND payment_status != 'paid'
        ");
        $stmt->execute();
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error in getUnpaidCreditSales: " . $e->getMessage());
        return 0;
    }
}

// Optimized function to get total EFT payments (using business days with caching)
function getTotalEftPayments($db, $startDate, $endDate, $closingTime, $isAfterMidnight) {
    try {
        // Check if eft_payments table exists (cached check)
        static $eftTableExists = null;
        if ($eftTableExists === null) {
        try {
            $checkEftTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'");
            $eftTableExists = ($checkEftTable->fetchColumn() !== false);
        } catch (PDOException $e) {
            $eftTableExists = false;
            }
        }
        
        if (!$eftTableExists) {
            return 0;
        }
        
        $whereClause = BusinessDayCache::getWhereClause('payment_date', $startDate, $endDate, $closingTime, $isAfterMidnight);
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) as eft_total
            FROM eft_payments
            WHERE ($whereClause) AND status = 'completed'
        ");
        $stmt->execute();
        return $stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error in getTotalEftPayments: " . $e->getMessage());
        return 0;
    }
}

// Function to calculate net profit
function calculateNetProfit($grossProfit, $totalCashIn, $totalCashOut) {
    return calculateNetProfitFromStatement($grossProfit, $totalCashOut);
}

// Initialize with default values to avoid slow initial load
$cashSales = 0;
$creditSales = 0;
$costOfGoodsSold = 0;
$totalRevenue = 0;
$grossProfit = 0;
$topSellingProducts = [];
$totalCashIn = 0;
$totalCashOut = 0;
$netProfit = 0;
$unpaidCreditSales = 0;
$totalEftPayments = 0;
$overviewTotalRevenue = 0;
$totalCreditPayments = 0;

// Determine date display format
$dateDisplay = ($startDate === $endDate) ? $startDate : "$startDate to $endDate";

// Get sales data based on selected view (using business days)
function getSalesData($db, $view = 'daily', $closingTime = '00:00', $isAfterMidnight = false) {
    $query = "";
    switch($view) {
        case 'monthly':
            // For monthly view, we'll use business day logic for each month
            $query = "
                WITH RECURSIVE months(month) AS (
                    SELECT date('now', 'start of year')
                    UNION ALL
                    SELECT date(month, '+1 month')
                    FROM months
                    WHERE month < date('now', 'start of year', '+11 months')
                ),
                order_totals AS (
                    SELECT 
                        strftime('%Y-%m', created_at) as period,
                        COALESCE(SUM(total), 0) as order_total
                    FROM orders
                    GROUP BY strftime('%Y-%m', created_at)
                ),
                credit_totals AS (
                    SELECT 
                        strftime('%Y-%m', created_at) as period,
                        COALESCE(SUM(total_amount), 0) as credit_total
                    FROM credit_sales
                    GROUP BY strftime('%Y-%m', created_at)
                )
                SELECT 
                    strftime('%Y-%m', months.month) as period,
                    (COALESCE(order_totals.order_total, 0) + COALESCE(credit_totals.credit_total, 0)) as total_sales
                FROM months
                LEFT JOIN order_totals ON strftime('%Y-%m', months.month) = order_totals.period
                LEFT JOIN credit_totals ON strftime('%Y-%m', months.month) = credit_totals.period
                ORDER BY months.month ASC";
            break;
            
        case 'weekly':
            $query = "
                WITH RECURSIVE weeks(week_num) AS (
                    SELECT 1
                    UNION ALL
                    SELECT week_num + 1
                    FROM weeks
                    WHERE week_num < 4
                ),
                order_totals AS (
                    SELECT 
                        CASE 
                            WHEN date(created_at) BETWEEN date('now', 'start of month') AND date('now', 'start of month', '+6 days') THEN 1
                            WHEN date(created_at) BETWEEN date('now', 'start of month', '+7 days') AND date('now', 'start of month', '+13 days') THEN 2
                            WHEN date(created_at) BETWEEN date('now', 'start of month', '+14 days') AND date('now', 'start of month', '+20 days') THEN 3
                            WHEN date(created_at) BETWEEN date('now', 'start of month', '+21 days') AND date('now', 'start of month', '+1 month', '-1 day') THEN 4
                        END as week_num,
                        COALESCE(SUM(total), 0) as order_total
                    FROM orders
                    WHERE date(created_at) >= date('now', 'start of month')
                    AND date(created_at) <= date('now', 'start of month', '+1 month', '-1 day')
                    GROUP BY week_num
                ),
                credit_totals AS (
                    SELECT 
                        CASE 
                            WHEN date(created_at) BETWEEN date('now', 'start of month') AND date('now', 'start of month', '+6 days') THEN 1
                            WHEN date(created_at) BETWEEN date('now', 'start of month', '+7 days') AND date('now', 'start of month', '+13 days') THEN 2
                            WHEN date(created_at) BETWEEN date('now', 'start of month', '+14 days') AND date('now', 'start of month', '+20 days') THEN 3
                            WHEN date(created_at) BETWEEN date('now', 'start of month', '+21 days') AND date('now', 'start of month', '+1 month', '-1 day') THEN 4
                        END as week_num,
                        COALESCE(SUM(total_amount), 0) as credit_total
                    FROM credit_sales
                    WHERE date(created_at) >= date('now', 'start of month')
                    AND date(created_at) <= date('now', 'start of month', '+1 month', '-1 day')
                    GROUP BY week_num
                )
                SELECT 
                    weeks.week_num as period,
                    (COALESCE(order_totals.order_total, 0) + COALESCE(credit_totals.credit_total, 0)) as total_sales
                FROM weeks
                LEFT JOIN order_totals ON weeks.week_num = order_totals.week_num
                LEFT JOIN credit_totals ON weeks.week_num = credit_totals.week_num
                ORDER BY weeks.week_num ASC";
            break;
            
        case 'daily':
        default:
            // For daily view, we'll use business day logic for the last 7 days
            $query = "
                WITH RECURSIVE dates(date) AS (
                    SELECT date('now', '-6 days')
                    UNION ALL
                    SELECT date(date, '+1 day')
                    FROM dates
                    WHERE date < date('now')
                ),
                order_totals AS (
                    SELECT 
                        date(created_at) as period,
                        COALESCE(SUM(total), 0) as order_total
                    FROM orders
                    WHERE date(created_at) >= date('now', '-6 days')
                    AND date(created_at) <= date('now')
                    GROUP BY date(created_at)
                ),
                credit_totals AS (
                    SELECT 
                        date(created_at) as period,
                        COALESCE(SUM(total_amount), 0) as credit_total
                    FROM credit_sales
                    WHERE date(created_at) >= date('now', '-6 days')
                    AND date(created_at) <= date('now')
                    GROUP BY date(created_at)
                )
                SELECT 
                    dates.date as period,
                    (COALESCE(order_totals.order_total, 0) + COALESCE(credit_totals.credit_total, 0)) as total_sales
                FROM dates
                LEFT JOIN order_totals ON dates.date = order_totals.period
                LEFT JOIN credit_totals ON dates.date = credit_totals.period
                ORDER BY dates.date ASC";
            break;
    }
    
    $stmt = $db->query($query);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Initialize chart data with empty arrays for fast loading
$view = 'daily';
$labels = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$salesData = [0, 0, 0, 0, 0, 0, 0];
?> 

<?php
// Initialize with empty arrays for fast loading - data will be loaded via AJAX
$products = [];
$lowStock = [];
$outOfStock = [];
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/pwa_single_instance_script.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manager Dashboard</title>
    <script src="../session_guard.js?v=bc2"></script>
    <script src="../navigation.js?v=bc2"></script>
    <link href="../src/output.css" rel="stylesheet">
    <script src="../src/chart.js"></script>
    <!-- Load sendToPrinter function from receipt.php -->
        <?php if (empty($use_qz_tray)) { ?>
            <script src="../receipt.php?js=true"></script>
        <?php } ?>
    <link rel="icon" href="../favicon.ico" type="image/png">
    <link rel="stylesheet" href="../src/font-awesome/css/all.min.css">
    <style>
        /* Ensure no horizontal overflow */
        * {
            box-sizing: border-box;
        }
        
        /* Custom scrollbar for notifications */
        .custom-scrollbar::-webkit-scrollbar {
            width: 6px;
        }
        
        .custom-scrollbar::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-radius: 3px;
        }
        
        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: #c1c1c1;
            border-radius: 3px;
        }
        
        .custom-scrollbar::-webkit-scrollbar-thumb:hover {
            background: #a8a8a8;
        }
        
        /* Ensure chart container doesn't overflow */
        canvas {
            max-width: 100% !important;
            /* Remove height: auto to maintain aspect ratio */
        }
        
        /* Chart container improvements */
        .chart-container {
            position: relative;
            width: 100%;
            height: 500px;
        }
        
        /* Ensure chart canvases maintain their dimensions */
        canvas[id*="Chart"] {
            display: block !important;
            box-sizing: border-box !important;
        }
        
        /* Mobile hamburger menu styles - matches credit-tabs.php */
        .hamburger {
            position: relative;
            width: 30px;
            height: 24px;
            cursor: pointer;
            z-index: 10000; /* Highest - always accessible, matches credit-tabs.php */
        }
        
        .hamburger span {
            display: block;
            position: absolute;
            height: 3px;
            width: 100%;
            background: rgb(0, 0, 0);
            border-radius: 2px;
            opacity: 1;
            left: 0;
            transform: rotate(0deg);
            transition: .25s ease-in-out;
        }
        
        .hamburger span:nth-child(1) {
            top: 0px;
        }
        
        .hamburger span:nth-child(2) {
            top: 10px;
        }
        
        .hamburger span:nth-child(3) {
            top: 20px;
        }
        
        .hamburger.open span:nth-child(1) {
            top: 10px;
            transform: rotate(135deg);
        }
        
        .hamburger.open span:nth-child(2) {
            opacity: 0;
            left: -60px;
        }
        
        .hamburger.open span:nth-child(3) {
            top: 10px;
            transform: rotate(-135deg);
        }
        
        /* Mobile sidebar overlay - matches credit-tabs.php */
        .mobile-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            z-index: 80; /* Below sidebar (10000) and hamburger (10000) - matches credit-tabs.php */
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s ease;
        }
        
        .mobile-overlay.active {
            opacity: 1;
            visibility: visible;
        }
        
        /* Mobile responsive adjustments */
        @media (max-width: 1023px) {
            /* Hide sidebar on mobile by default - sidebar.php handles its own styling */
            /* Remove left margin on mobile */
            .ml-64 {
                margin-left: 0 !important;
            }
            
            /* Ensure content takes full width on mobile */
            .flex-1 {
                width: 100%;
                max-width: 100vw;
                overflow-x: hidden;
            }
        }
        
        /* Responsive adjustments for very small screens */
        @media (max-width: 640px) {
            /* Ensure charts don't get too small on mobile */
            .chart-container {
                min-height: 400px !important;
                height: 400px !important;
            }
            
            canvas[id*="Chart"] {
                min-height: 400px !important;
            }
        }
        
        /* Card hover effects */
        [data-card] {
            transition: all 0.3s ease;
        }
        
        [data-card]:hover {
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.15);
            transform: translateY(-2px);
        }
        
        [data-card]:active {
            transform: scale(0.98);
        }
        
        /* Click indicator animation */
        [data-card] .fa-arrow-right {
            transition: transform 0.2s ease;
        }
        
        [data-card]:hover .fa-arrow-right {
            transform: translateX(3px);
        }
        
        /* Stock report button animation */
        .stock-report-btn {
            transition: all 0.3s ease;
        }
        
        .stock-report-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(249, 115, 22, 0.3);
        }
        
        .stock-report-btn:active {
            transform: scale(0.95);
        }
    </style>
</head>

<body class="bg-gray-100 overflow-x-hidden">
    <div class="flex min-h-screen">
        <?php include 'sidebar.php'; ?>
        <div class="flex-1 content lg:ml-0 ml-0">
            <!-- Mobile Sidebar Overlay -->
            <div id="mobileOverlay" class="mobile-overlay lg:hidden" onclick="closeSidebar()"></div>
            
            <div class="p-4 lg:p-8 w-full min-w-0">
                <!-- Fixed Header Row -->
                <div class="fixed top-0 left-0 lg:left-64 right-0 z-50 bg-gray-50 py-4 flex items-center gap-4 px-4 lg:px-8 shadow-sm">
                    <div class="w-full max-w-full mx-auto flex items-center gap-4 px-4 lg:px-8">
                        <!-- Mobile Controls Row -->
                        <div class="flex items-center gap-3">
                            <!-- Mobile Hamburger Menu Button -->
                            <div class="hamburger lg:hidden bg-[#f3f4f6] p-2" onclick="toggleSidebar()">
                                <span></span>
                                <span></span>
                                <span></span>
                            </div>
                            <h1 class="text-xl lg:text-2xl xl:text-3xl font-bold">Manager Overview</h1>
                            
                            <!-- Action Buttons next to title -->
                            <div class="flex items-center gap-3 ml-2">
                                <a href="../home" class="inline-flex items-center gap-2 px-3 py-2 bg-teal-600 text-white text-sm font-medium rounded-lg hover:bg-teal-700 transition-colors duration-200" title="Open Cashier POS">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                                    </svg>
                                    <span class="hidden sm:inline">POS</span>
                                </a>
                                <button type="button" onclick="window.location.href='chat'" class="p-2 bg-gradient-to-br from-teal-200 to-teal-50 rounded-full hover:shadow-md transition-all duration-200">
                                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z" />
                                    </svg>
                                </button>
                                <div class="relative cursor-pointer">
                                    <svg onclick="toggleNotifications()" class="h-8 w-6 text-gray-400 hover:text-teal-500 transition-colors duration-200" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-1.405-1.405A2.032 2.032 0 0118 14.158V11a6.002 6.002 0 00-4-5.659V5a2 2 0 10-4 0v.341C7.67 6.165 6 8.388 6 11v3.159c0 .538-.214 1.055-.595 1.436L4 17h5m6 0v1a3 3 0 11-6 0v-1m6 0H9" />
                                    </svg>
                                    <span id="notificationCount" class="absolute top-1 right-0 bg-red-500 text-white text-xs rounded-full h-5 w-5 flex items-center justify-center pointer-events-none transform -translate-y-1/4 translate-x-1/4 hidden">
                                        0
                                    </span>
                                    <!-- Notifications Dropdown -->
                                    <div id="notificationsDropdown" class="hidden absolute right-0 mt-2 w-80 sm:w-96 bg-white rounded-2xl shadow-2xl z-50 transform transition-all duration-300 opacity-0 scale-95 border border-gray-100 max-h-[80vh] overflow-y-auto custom-scrollbar max-w-[90vw]">
                                        <div id="notificationsContent">
                                            <div class="p-6 text-center">
                                                <div class="mx-auto w-16 h-16 bg-gray-50 rounded-full flex items-center justify-center mb-4">
                                                    <svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" />
                                                    </svg>
                                                </div>
                                                <p class="text-gray-500 font-medium">Loading notifications...</p>
                                                <p class="text-gray-400 text-sm mt-1">Please wait</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <!-- Stock Report Download Button -->
                                <div class="relative">
                                    <button onclick="downloadStockReport()" class="p-2 bg-gradient-to-br from-orange-200 to-orange-50 rounded-full hover:shadow-md transition-all duration-200 group stock-report-btn" title="Download Stock Alert Report">
                                        <svg class="w-6 h-6 text-orange-600 group-hover:text-orange-700" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                    </button>
                                    <span id="stockReportCount" class="absolute top-1 right-0 bg-orange-500 text-white text-xs rounded-full h-5 w-5 flex items-center justify-center pointer-events-none transform -translate-y-1/4 translate-x-1/4 <?php echo (count($lowStock) + count($outOfStock)) > 0 ? '' : 'hidden'; ?>">
                                        <?php echo count($lowStock) + count($outOfStock); ?>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- Spacer for fixed header -->
                <div class="h-20 mb-4"></div>

            <!-- Cash Transaction Cards -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 lg:gap-6 mb-8">
                <!-- Cash In Till Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="cashInTill" onclick="navigateToCard('cashInTill')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Cash In Till</p>
                            <h3 class="text-2xl font-bold <?php 
                                // Use current business date filters (matches admin/cash.php)
                                $businessDate = $currentBusinessDate;
                                
                                // 1. Today's cash in (deposits)
                                $cashInQuery = $db->prepare("
                                    SELECT COALESCE(SUM(amount), 0) 
                                    FROM cash_transactions 
                                    WHERE type='cash-in' AND ($bdWhereCreated)
                                ");
                                bdBindSingleDayParams($cashInQuery, $businessDate, $nextBusinessDay);
                                $cashInQuery->execute();
                                $totalCashIn = $cashInQuery->fetchColumn();
                                
                                // 2. Today's cash sales (from orders)
                                $eftTableExists = false;
                                try {
                                    $checkEftTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'");
                                    $eftTableExists = ($checkEftTable->fetchColumn() !== false);
                                } catch (PDOException $e) {
                                    $eftTableExists = false;
                                }
                                
                                if ($eftTableExists) {
                                    $orderCashPortionSql = sqlOrderCashPortion('o');
                                    $cashSalesQuery = $db->prepare("
                                        SELECT COALESCE(SUM(
                                            {$orderCashPortionSql}
                                        ), 0)
                                        FROM orders o
                                        WHERE ($bdWhereOCreated)
                                    ");
                                } else {
                                    $cashSalesQuery = $db->prepare("
                                        SELECT COALESCE(SUM(total), 0) 
                                        FROM orders 
                                        WHERE ($bdWhereCreated)
                                    ");
                                }
                                bdBindSingleDayParams($cashSalesQuery, $businessDate, $nextBusinessDay);
                                $cashSalesQuery->execute();
                                $totalCashSales = $cashSalesQuery->fetchColumn();
                                
                                $totalCreditPayments = sumCreditCashPaymentsForBusinessDay(
                                    $db,
                                    $businessDate,
                                    $closingTime,
                                    $isAfterMidnight
                                );

                                $eftTotals = computeEftSalesForBusinessDay($db, $businessDate, $closingTime, $isAfterMidnight);
                                $totalEftPayments = (float) ($eftTotals['total'] ?? 0);

                                // 4. Today's withdrawals (cash-out, refunds, expenses)
                                $cashOutQuery = $db->prepare('
                                    SELECT ' . cashWithdrawalsSumSql() . '
                                    FROM cash_transactions 
                                    WHERE (' . $bdWhereCreated . ')
                                ');
                                bdBindSingleDayParams($cashOutQuery, $businessDate, $nextBusinessDay);
                                $cashOutQuery->execute();
                                $totalCashOut = $cashOutQuery->fetchColumn();
                                
                                // Calculate cash in till for today's business day (matching cash.php)
                                $cashInTill = $totalCashIn + $totalCashSales + $totalCreditPayments - $totalCashOut;
                                $openingBalanceTotal = sumOpeningBalanceCashInReportTotal($db, $businessDate, $nextBusinessDay, $closingTime, $isAfterMidnight);
                                $periodCreditSales = getCreditSales($db, $businessDate, $businessDate, $closingTime, $isAfterMidnight);
                                $overviewTotalRevenue = $cashInTill - $openingBalanceTotal + $totalEftPayments + $periodCreditSales;
                                $costOfGoodsSold = getCostOfGoodsSold($db, $businessDate, $businessDate, $closingTime, $isAfterMidnight);
                                echo $cashInTill >= 0 ? 'text-teal-600' : 'text-red-600';
                            ?>">
                                N$<?php
                                echo number_format($cashInTill, 2);
                                ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-teal-100 rounded-full">
                            <i class="fas fa-dollar-sign text-teal-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Current business day cash balance</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- EFT Payments Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="eftPayments" onclick="navigateToCard('eftPayments')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">EFT Payments</p>
                            <h3 class="text-2xl font-bold text-purple-600">
                                N$<?php echo number_format($totalEftPayments, 2); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-purple-100 rounded-full">
                            <i class="fas fa-credit-card text-purple-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Total electronic payments</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- Total Revenue Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="overviewTotalRevenue" onclick="navigateToCard('overviewTotalRevenue')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Total Revenue</p>
                            <h3 class="text-2xl font-bold <?php echo $overviewTotalRevenue >= 0 ? 'text-gray-600' : 'text-red-600'; ?>">
                                N$<?php echo number_format($overviewTotalRevenue, 2); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-gray-100 rounded-full">
                            <i class="fas fa-wallet text-gray-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Cash in till + EFT payments</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
            </div>

            <!-- Additional Financial Cards - Initially Hidden -->
            <div id="additionalCards" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 lg:gap-6 mb-8 hidden opacity-0 transition-all duration-500 transform -translate-y-4">
                <!-- Unpaid Credit Sales Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="unpaidCredit" onclick="navigateToCard('unpaidCredit')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Unpaid Credit</p>
                            <h3 class="text-2xl font-bold text-amber-600">
                                N$<?php echo number_format($unpaidCreditSales, 2); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-amber-100 rounded-full">
                            <i class="fas fa-hand-holding-usd text-amber-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Outstanding credit to be collected</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- Cost of Goods Sold Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="costOfGoodsSold" onclick="navigateToCard('costOfGoodsSold')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Cost of Goods Sold</p>
                            <h3 class="text-2xl font-bold text-orange-600">
                                N$<?php echo number_format($costOfGoodsSold, 2); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-orange-100 rounded-full">
                            <i class="fas fa-boxes-stacked text-orange-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Product cost for business day sales</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- Cash Out Card (Moved here) -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="cashOut" onclick="navigateToCard('cashOut')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Cash Withdrawals</p>
                            <h3 class="text-2xl font-bold text-red-600">
                                N$<?php echo number_format($totalCashOut, 2); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-red-100 rounded-full">
                            <i class="fas fa-arrow-circle-up text-red-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Total cash withdrawals</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- Total Inventory Value Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="totalInventoryValue" onclick="navigateToCard('totalInventoryValue')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Total Inventory Value</p>
                            <h3 class="text-2xl font-bold text-teal-600">
                                N$<?php echo number_format(0, 2); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-teal-100 rounded-full">
                            <i class="fas fa-boxes text-teal-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Current stock value at cost</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- Total Products Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="totalProducts" onclick="navigateToCard('totalProducts')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Total Products</p>
                            <h3 class="text-2xl font-bold text-cyan-600">
                                <?php echo number_format(0); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-cyan-100 rounded-full">
                            <i class="fas fa-tags text-cyan-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Total products in system</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
                
                <!-- Products In Stock Card -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 transform hover:scale-105 transition-transform duration-200 cursor-pointer" data-card="productsInStock" onclick="navigateToCard('productsInStock')">
                    <div class="flex items-center justify-between mb-4">
                        <div>
                            <p class="text-sm font-medium text-gray-600">Products In Stock</p>
                            <h3 class="text-2xl font-bold text-teal-600">
                                <?php echo number_format(0); ?>
                            </h3>
                        </div>
                        <div class="p-3 bg-teal-100 rounded-full">
                            <i class="fas fa-check-circle text-teal-600 text-lg"></i>
                        </div>
                    </div>
                    <p class="text-sm text-gray-500">Products with stock available</p>
                    <div class="mt-2 flex items-center text-xs text-gray-400">
                        <i class="fas fa-arrow-right mr-1"></i>
                        <span>Click for details</span>
                    </div>
                </div>
            </div>

            <!-- Expand/Collapse Button -->
            <div class="flex justify-center my-4">
                <button type="button" id="toggleCardsBtn" class="text-teal-600 hover:text-purple-600 transition-all duration-300">
                    <i id="toggleIcon" class="fas fa-chevron-down text-2xl text-gray-500 transition-transform duration-300"></i>
                </button>
            </div>

            <!-- Graphs Section -->
            <div class="bg-white rounded-lg shadow-lg p-4 lg:p-6 w-full mb-8 hidden" id="revenueGraphsSection">
                <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-4 gap-4">
                    <h2 class="text-xl lg:text-2xl font-bold text-gray-800">Revenue Overview (Sales + Cash-ins)</h2>
                    <div class="flex flex-wrap gap-2">
                        <button type="button" onclick="updateChart('daily', event); return false;" class="px-3 py-2 text-sm font-medium rounded-md bg-teal-100 text-teal-700 hover:bg-teal-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-teal-500" id="dailyBtn">Daily</button>
                        <button type="button" onclick="updateChart('weekly', event); return false;" class="px-3 py-2 text-sm font-medium rounded-md bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500" id="weeklyBtn">Weekly</button>
                        <button type="button" onclick="updateChart('monthly', event); return false;" class="px-3 py-2 text-sm font-medium rounded-md bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-gray-500" id="monthlyBtn">Monthly</button>
                    </div>
                </div>
                <div class="w-full overflow-hidden chart-container" style="height: 500px;">
                    <canvas id="salesChart" class="w-full h-full max-w-full"></canvas>
                </div>
            </div>

            <!-- Employee Statistics and Creditor Analytics Section -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 lg:gap-6 mb-8">
                <!-- Employee Statistics Section -->
                <div class="bg-white rounded-lg shadow-lg p-4 lg:p-6 w-full">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-6 gap-2">
                        <h2 class="text-lg lg:text-xl font-bold text-gray-800">Employee Statistics</h2>
                        <div class="flex flex-wrap gap-1">
                            <button type="button" onclick="updateEmployeePeriod('all', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-teal-100 text-teal-700 hover:bg-teal-200 focus:outline-none focus:ring-1 focus:ring-teal-500" id="employeeAllBtn">Total</button>
                            <button type="button" onclick="updateEmployeePeriod('today', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="employeeTodayBtn">Today</button>
                            <button type="button" onclick="updateEmployeePeriod('week', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="employeeWeekBtn">Week</button>
                            <button type="button" onclick="updateEmployeePeriod('month', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="employeeMonthBtn">Month</button>
                            <button type="button" onclick="updateEmployeePeriod('year', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="employeeYearBtn">Year</button>
                        </div>
                    </div>
                    
                    <!-- Employee Performance Chart -->
                    <div class="mb-6">
                        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-4 gap-2">
                            <h3 class="text-base font-semibold text-gray-800">Employee Sales Performance</h3>
                            <div class="flex flex-wrap gap-1">
                                <button type="button" onclick="updateEmployeeChartView('sales'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-teal-100 text-teal-700 hover:bg-teal-200 focus:outline-none focus:ring-1 focus:ring-teal-500" id="salesBtn">Sales</button>
                                <button type="button" onclick="updateEmployeeChartView('credit'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditBtn">Credit</button>
                                <button type="button" onclick="updateEmployeeChartView('eft'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="eftBtn">EFT</button>
                                <button type="button" onclick="updateEmployeeChartView('cash'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="cashBtn">Cash</button>
                                <button type="button" onclick="updateEmployeeChartView('orders'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="ordersBtn">Orders</button>
                                <button type="button" onclick="updateEmployeeChartView('avg'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="avgBtn">Avg</button>
                            </div>
                        </div>
                        <div class="w-full overflow-hidden chart-container" style="height: 400px;">
                            <canvas id="employeeChart" class="w-full h-full max-w-full"></canvas>
                        </div>
                    </div>

                    <!-- Employee Performance Table -->
                    <div>
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Employee</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total Sales</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Orders</th>
                                </tr>
                            </thead>
                            <tbody id="employeeTableBody" class="bg-white divide-y divide-gray-200">
                                <tr>
                                    <td colspan="3" class="px-4 py-4 text-center text-gray-500">
                                        <i class="fas fa-spinner fa-spin mr-2"></i>Loading employee data...
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <!-- Pagination Controls -->
                        <div id="employeePagination" class="mt-4 flex items-center justify-between border-t border-gray-200 px-4 py-3 sm:px-6">
                            <div class="flex flex-1 justify-between sm:hidden">
                                <button id="employeePrevBtn" onclick="changeEmployeePage(-1)" class="relative inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">Previous</button>
                                <button id="employeeNextBtn" onclick="changeEmployeePage(1)" class="relative ml-3 inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">Next</button>
                            </div>
                            <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm text-gray-700">
                                        Showing <span id="employeePageInfo" class="font-medium">0-0</span> of <span id="employeeTotalItems" class="font-medium">0</span> results
                                    </p>
                                </div>
                                <div>
                                    <nav class="isolate inline-flex -space-x-px rounded-md shadow-sm" aria-label="Pagination">
                                        <button id="employeePrevBtnDesktop" onclick="changeEmployeePage(-1)" class="relative inline-flex items-center rounded-l-md px-2 py-2 text-gray-400 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                            <span class="sr-only">Previous</span>
                                            <i class="fas fa-chevron-left"></i>
                                        </button>
                                        <button id="employeeNextBtnDesktop" onclick="changeEmployeePage(1)" class="relative inline-flex items-center rounded-r-md px-2 py-2 text-gray-400 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                            <span class="sr-only">Next</span>
                                            <i class="fas fa-chevron-right"></i>
                                        </button>
                                    </nav>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Creditor Analytics Section -->
                <div class="bg-white rounded-lg shadow-lg p-4 lg:p-6 w-full">
                    <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-6 gap-2">
                        <h2 class="text-lg lg:text-xl font-bold text-gray-800">Creditor Analytics</h2>
                        <div class="flex flex-wrap gap-1">
                            <button type="button" onclick="updateCreditorPeriod('all', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-teal-100 text-teal-700 hover:bg-teal-200 focus:outline-none focus:ring-1 focus:ring-teal-500" id="creditorAllBtn">Total</button>
                            <button type="button" onclick="updateCreditorPeriod('today', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorTodayBtn">Today</button>
                            <button type="button" onclick="updateCreditorPeriod('week', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorWeekBtn">Week</button>
                            <button type="button" onclick="updateCreditorPeriod('month', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorMonthBtn">Month</button>
                            <button type="button" onclick="updateCreditorPeriod('year', event); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorYearBtn">Year</button>
                        </div>
                    </div>
                    
                    <!-- Creditor Analytics Chart -->
                    <div class="mb-6">
                        <div class="flex flex-col sm:flex-row sm:justify-between sm:items-center mb-4 gap-2">
                            <h3 class="text-base font-semibold text-gray-800">Creditor Performance</h3>
                            <div class="flex flex-wrap gap-1">
                                <button type="button" onclick="updateCreditorChartView('sales'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-teal-100 text-teal-700 hover:bg-teal-200 focus:outline-none focus:ring-1 focus:ring-teal-500" id="creditorSalesBtn">Sales</button>
                                <button type="button" onclick="updateCreditorChartView('outstanding'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorOutstandingBtn">Outstanding</button>
                                <button type="button" onclick="updateCreditorChartView('paid'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorPaidBtn">Paid</button>
                                <button type="button" onclick="updateCreditorChartView('transactions'); return false;" class="px-2 py-1 text-xs font-medium rounded bg-gray-100 text-gray-700 hover:bg-gray-200 focus:outline-none focus:ring-1 focus:ring-gray-500" id="creditorTransactionsBtn">Txns</button>
                            </div>
                        </div>
                        <div class="w-full overflow-hidden chart-container" style="height: 400px;">
                            <canvas id="creditorChart" class="w-full h-full max-w-full"></canvas>
                        </div>
                    </div>

                    <!-- Creditor Summary Table -->
                    <div>
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Creditor</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Paid</th>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Outstanding</th>
                                </tr>
                            </thead>
                            <tbody id="creditorTableBody" class="bg-white divide-y divide-gray-200">
                                <tr>
                                    <td colspan="3" class="px-4 py-4 text-center text-gray-500">
                                        <i class="fas fa-spinner fa-spin mr-2"></i>Loading creditor data...
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <!-- Pagination Controls -->
                        <div id="creditorPagination" class="mt-4 flex items-center justify-between border-t border-gray-200 px-4 py-3 sm:px-6">
                            <div class="flex flex-1 justify-between sm:hidden">
                                <button id="creditorPrevBtn" onclick="changeCreditorPage(-1)" class="relative inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">Previous</button>
                                <button id="creditorNextBtn" onclick="changeCreditorPage(1)" class="relative ml-3 inline-flex items-center rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">Next</button>
                            </div>
                            <div class="hidden sm:flex sm:flex-1 sm:items-center sm:justify-between">
                                <div>
                                    <p class="text-sm text-gray-700">
                                        Showing <span id="creditorPageInfo" class="font-medium">0-0</span> of <span id="creditorTotalItems" class="font-medium">0</span> results
                                    </p>
                                </div>
                                <div>
                                    <nav class="isolate inline-flex -space-x-px rounded-md shadow-sm" aria-label="Pagination">
                                        <button id="creditorPrevBtnDesktop" onclick="changeCreditorPage(-1)" class="relative inline-flex items-center rounded-l-md px-2 py-2 text-gray-400 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                            <span class="sr-only">Previous</span>
                                            <i class="fas fa-chevron-left"></i>
                                        </button>
                                        <button id="creditorNextBtnDesktop" onclick="changeCreditorPage(1)" class="relative inline-flex items-center rounded-r-md px-2 py-2 text-gray-400 ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:z-20 focus:outline-offset-0 disabled:opacity-50 disabled:cursor-not-allowed">
                                            <span class="sr-only">Next</span>
                                            <i class="fas fa-chevron-right"></i>
                                        </button>
                                    </nav>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <script>
                let salesChart;
                let employeeChart;
                let creditorChart;
                let requestCache = new Map();
                let debounceTimer;
                let creditorChartData = [];
                
                // Pagination state
                let employeePage = 1;
                let employeeData = [];
                let creditorPage = 1;
                let creditorData = [];
                const itemsPerPage = 4;
                
                // Optimized chart setup with loading state
                const ctx = document.getElementById('salesChart').getContext('2d');
                salesChart = new Chart(ctx, {
                    type: 'line',
                    data: {
                        labels: ['Loading...'],
                        datasets: [{
                            label: 'Total Revenue (Sales + Cash-ins) (N$)',
                            data: [0],
                            borderColor: 'rgba(75, 192, 192, 1)',
                            backgroundColor: 'rgba(75, 192, 192, 0.1)',
                            borderWidth: 2,
                            fill: true,
                            tension: 0.1
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        animation: {
                            duration: 800,
                            easing: 'easeOutQuart'
                        },
                        scales: {
                            x: {
                                display: true,
                                title: {
                                    display: true,
                                    text: 'Day'
                                }
                            },
                            y: {
                                display: true,
                                title: {
                                    display: true,
                                    text: 'Revenue Amount (N$)'
                                },
                                beginAtZero: true
                            }
                        },
                        plugins: {
                            legend: {
                                display: true,
                                position: 'top'
                            }
                        }
                    }
                });

                // Optimized initialization with debouncing
                document.addEventListener('DOMContentLoaded', function() {
                    // Load data asynchronously to avoid blocking page load
                    setTimeout(() => {
                        loadTodaysData();
                        loadNotifications();
                        loadInitialChartData();
                        initializeCreditorChart();
                        // Initialize creditor analytics with 'all' period (Total view - all creditors)
                        updateCreditorPeriod('all');
                    }, 100);
                });
                
                // Handle window resize to ensure charts maintain proper dimensions
                window.addEventListener('resize', debounce(function() {
                    if (salesChart) {
                        salesChart.resize();
                    }
                    if (employeeChart) {
                        employeeChart.resize();
                    }
                    if (creditorChart) {
                        creditorChart.resize();
                    }
                }, 250));

                // Optimized fetch function with caching
                async function cachedFetch(url, cacheTime = 30000) { // 30 second cache
                    const cacheKey = url;
                    const cached = requestCache.get(cacheKey);
                    
                    if (cached && (Date.now() - cached.timestamp) < cacheTime) {
                        return cached.data;
                    }
                    
                    const response = await fetch(url);
                    const data = await response.json();
                    
                    requestCache.set(cacheKey, {
                        data: data,
                        timestamp: Date.now()
                    });
                    
                    return data;
                }

                // Debounced function to prevent rapid API calls
                function debounce(func, wait) {
                    return function executedFunction(...args) {
                        const later = () => {
                            clearTimeout(debounceTimer);
                            func(...args);
                        };
                        clearTimeout(debounceTimer);
                        debounceTimer = setTimeout(later, wait);
                    };
                }

                async function loadTodaysData() {
                    // Show loading state while fetching today's data
                    showLoadingState();
                    
                    // Set the period indicator to show "Today"
                    const periodIndicators = domCache.getAll('.period-indicator');
                    periodIndicators.forEach(indicator => {
                        indicator.textContent = 'Loading today\'s data...';
                    });

                    try {
                        // Fetch today's card data with caching
                        const data = await cachedFetch(`get_card_data.php?view=daily`);
                        
                            // Update all cards with today's data
                            updateCardValues(data);
                            
                            // Update period indicator to show "Today"
                            periodIndicators.forEach(indicator => {
                                indicator.textContent = 'Today';
                            });
                    } catch (error) {
                            console.error('Error fetching today\'s data:', error);
                            // Show error message
                            periodIndicators.forEach(indicator => {
                                indicator.textContent = 'Error loading today\'s data';
                            });
                    }
                }

                // Memory cleanup function
                function cleanupMemory() {
                    // Clear request cache older than 5 minutes
                    const fiveMinutesAgo = Date.now() - (5 * 60 * 1000);
                    for (const [key, value] of requestCache.entries()) {
                        if (value.timestamp < fiveMinutesAgo) {
                            requestCache.delete(key);
                        }
                    }
                    
                    // Clear DOM cache if page is hidden (tab switching)
                    if (document.hidden) {
                        domCache.clear();
                    }
                }

                // Set up periodic cleanup
                setInterval(cleanupMemory, 60000); // Run every minute
                
                // Cleanup when page becomes hidden
                document.addEventListener('visibilitychange', cleanupMemory);

                // Employee Statistics Functions
                async function loadEmployeeStatistics(period = 'all') {
                    try {
                        const response = await fetch(`get_employee_stats.php?period=${period}`);
                        const data = await response.json();
                        
                        if (data.success) {
                            updateEmployeeCards(data);
                            updateEmployeeTable(data.employees);
                            
                            // Update chart data
                            employeeChartData = data.employees || [];
                            updateEmployeeChart();
                        } else {
                            console.error('Error loading employee statistics:', data.error);
                            showEmployeeError();
                        }
                    } catch (error) {
                        console.error('Error loading employee statistics:', error);
                        showEmployeeError();
                    }
                }

                function updateEmployeeCards(data) {
                    // Update total employees
                    const totalEmployeesElement = document.getElementById('totalEmployees');
                    if (totalEmployeesElement) {
                        totalEmployeesElement.textContent = data.totalEmployees || 0;
                    }

                    // Update top credit sales
                    const topCreditSalesElement = document.getElementById('topCreditSales');
                    const topCreditSalesAmountElement = document.getElementById('topCreditSalesAmount');
                    if (topCreditSalesElement && topCreditSalesAmountElement) {
                        // Find employee with highest credit sales
                        const topCreditEmployee = data.employees ? data.employees.reduce((top, current) => {
                            return (current.creditSales || 0) > (top.creditSales || 0) ? current : top;
                        }, { name: '-', creditSales: 0 }) : { name: '-', creditSales: 0 };
                        
                        topCreditSalesElement.textContent = topCreditEmployee.name;
                        topCreditSalesAmountElement.textContent = `N$${parseFloat(topCreditEmployee.creditSales || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                    }

                    // Update top performer
                    const topPerformerElement = document.getElementById('topPerformer');
                    const topPerformerSalesElement = document.getElementById('topPerformerSales');
                    if (topPerformerElement && topPerformerSalesElement) {
                        if (data.topPerformer) {
                            topPerformerElement.textContent = data.topPerformer.name;
                            topPerformerSalesElement.textContent = `N$${parseFloat(data.topPerformer.totalSales || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                        } else {
                            topPerformerElement.textContent = '-';
                            topPerformerSalesElement.textContent = 'N$0.00';
                        }
                    }

                    // Update average sales per employee
                    const avgSalesElement = document.getElementById('avgSalesPerEmployee');
                    if (avgSalesElement) {
                        avgSalesElement.textContent = `N$${parseFloat(data.avgSalesPerEmployee || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                    }
                }

                function updateEmployeeTable(employees) {
                    const tableBody = document.getElementById('employeeTableBody');
                    if (!tableBody) return;

                    // Store full data for pagination
                    employeeData = employees || [];
                    employeePage = 1; // Reset to first page when data changes

                    if (!employeeData || employeeData.length === 0) {
                        tableBody.innerHTML = `
                            <tr>
                                <td colspan="3" class="px-4 py-4 text-center text-gray-500">
                                    No employee data available
                                </td>
                            </tr>
                        `;
                        updateEmployeePagination();
                        return;
                    }

                    renderEmployeePage();
                }

                function renderEmployeePage() {
                    const tableBody = document.getElementById('employeeTableBody');
                    if (!tableBody) return;

                    const startIndex = (employeePage - 1) * itemsPerPage;
                    const endIndex = startIndex + itemsPerPage;
                    const pageData = employeeData.slice(startIndex, endIndex);

                    const rows = pageData.map(employee => `
                        <tr class="hover:bg-gray-50 transition-colors duration-200">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="flex items-center">
                                    <div class="flex-shrink-0 h-8 w-8">
                                        <div class="h-8 w-8 rounded-full bg-gradient-to-br from-blue-400 to-blue-600 flex items-center justify-center">
                                            <span class="text-xs font-medium text-white">${employee.name.charAt(0).toUpperCase()}</span>
                                        </div>
                                    </div>
                                    <div class="ml-3">
                                        <div class="text-sm font-medium text-gray-900">${employee.name}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-900">
                                N$${parseFloat(employee.totalSales || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-900">
                                ${employee.totalOrders || 0}
                            </td>
                        </tr>
                    `).join('');

                    tableBody.innerHTML = rows;
                    updateEmployeePagination();
                }

                function updateEmployeePagination() {
                    const totalItems = employeeData.length;
                    const totalPages = Math.ceil(totalItems / itemsPerPage);
                    const startItem = totalItems === 0 ? 0 : (employeePage - 1) * itemsPerPage + 1;
                    const endItem = Math.min(employeePage * itemsPerPage, totalItems);

                    // Update page info
                    document.getElementById('employeePageInfo').textContent = `${startItem}-${endItem}`;
                    document.getElementById('employeeTotalItems').textContent = totalItems;

                    // Update button states
                    const prevDisabled = employeePage === 1;
                    const nextDisabled = employeePage >= totalPages;

                    document.getElementById('employeePrevBtn').disabled = prevDisabled;
                    document.getElementById('employeeNextBtn').disabled = nextDisabled;
                    document.getElementById('employeePrevBtnDesktop').disabled = prevDisabled;
                    document.getElementById('employeeNextBtnDesktop').disabled = nextDisabled;
                }

                function changeEmployeePage(direction) {
                    const totalPages = Math.ceil(employeeData.length / itemsPerPage);
                    const newPage = employeePage + direction;
                    
                    if (newPage >= 1 && newPage <= totalPages) {
                        employeePage = newPage;
                        renderEmployeePage();
                    }
                }

                function showEmployeeError() {
                    const tableBody = document.getElementById('employeeTableBody');
                    if (tableBody) {
                        tableBody.innerHTML = `
                            <tr>
                                <td colspan="3" class="px-4 py-4 text-center text-red-500">
                                    <i class="fas fa-exclamation-triangle mr-2"></i>Error loading employee data
                                </td>
                            </tr>
                        `;
                        updateEmployeePagination();
                    }
                }

                // Employee chart data storage
                let employeeChartData = [];

                // Initialize employee chart
                function initializeEmployeeChart() {
                    const ctx = document.getElementById('employeeChart');
                    if (!ctx) return;
                    
                    employeeChart = new Chart(ctx, {
                        type: 'bar',
                        data: {
                            labels: ['Loading...'],
                            datasets: [{
                                label: 'Employee Performance',
                                data: [0],
                                borderColor: 'rgba(75, 192, 192, 1)',
                                backgroundColor: 'rgba(75, 192, 192, 0.8)',
                                borderWidth: 2,
                                fill: false,
                                borderRadius: 4
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: {
                                duration: 800,
                                easing: 'easeOutQuart'
                            },
                            scales: {
                                x: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: 'Employees'
                                    }
                                },
                                y: {
                                    display: true,
                                    title: {
                                        display: true,
                                        text: 'Sales Amount (N$)'
                                    },
                                    beginAtZero: true
                                }
                            },
                            plugins: {
                                legend: {
                                    display: true,
                                    position: 'top'
                                },
                                tooltip: {
                                    callbacks: {
                                        label: function(context) {
                                            const chartView = document.getElementById('chartView')?.value || 'sales';
                                            if (chartView === 'sales') {
                                                return `Total Sales: N$${parseFloat(context.parsed.y).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                                            } else if (chartView === 'credit') {
                                                return `Credit Sales: N$${parseFloat(context.parsed.y).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                                            } else if (chartView === 'eft') {
                                                return `EFT Sales: N$${parseFloat(context.parsed.y).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                                            } else if (chartView === 'cash') {
                                                return `Cash Sales: N$${parseFloat(context.parsed.y).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                                            } else if (chartView === 'orders') {
                                                return `Orders: ${context.parsed.y}`;
                                            } else {
                                                return `Avg: N$${parseFloat(context.parsed.y).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
                                            }
                                        }
                                    }
                                }
                            }
                        }
                    });
                }

                // Employee color palette - translucent colors
                const employeeColors = [
                    { bg: 'rgba(75, 192, 192, 0.3)', border: 'rgba(75, 192, 192, 0.8)' },   // Teal
                    { bg: 'rgba(255, 99, 132, 0.3)', border: 'rgba(255, 99, 132, 0.8)' },   // Red
                    { bg: 'rgba(54, 162, 235, 0.3)', border: 'rgba(54, 162, 235, 0.8)' },   // Blue
                    { bg: 'rgba(255, 205, 86, 0.3)', border: 'rgba(255, 205, 86, 0.8)' },   // Yellow
                    { bg: 'rgba(153, 102, 255, 0.3)', border: 'rgba(153, 102, 255, 0.8)' }, // Purple
                    { bg: 'rgba(255, 159, 64, 0.3)', border: 'rgba(255, 159, 64, 0.8)' },   // Orange
                    { bg: 'rgba(199, 199, 199, 0.3)', border: 'rgba(199, 199, 199, 0.8)' }, // Gray
                    { bg: 'rgba(83, 102, 255, 0.3)', border: 'rgba(83, 102, 255, 0.8)' },   // teal
                    { bg: 'rgba(255, 99, 132, 0.3)', border: 'rgba(255, 99, 132, 0.8)' },   // teal
                    { bg: 'rgba(34, 197, 94, 0.3)', border: 'rgba(34, 197, 94, 0.8)' }      // teal
                ];

                // Update employee chart view (button click handler)
                function updateEmployeeChartView(view) {
                    // Update button styles
                    document.querySelectorAll('#salesBtn, #creditBtn, #eftBtn, #cashBtn, #ordersBtn, #avgBtn').forEach(btn => {
                        btn.classList.remove('bg-teal-100', 'text-teal-700');
                        btn.classList.add('bg-gray-100', 'text-gray-700');
                    });
                    document.getElementById(view + 'Btn').classList.remove('bg-gray-100', 'text-gray-700');
                    document.getElementById(view + 'Btn').classList.add('bg-teal-100', 'text-teal-700');
                    
                    // Update chart with new view
                    updateEmployeeChart(view);
                }

                // Update employee chart
                function updateEmployeeChart(chartView = 'sales') {
                    if (!employeeChart || !employeeChartData.length) return;
                    let labels = [];
                    let data = [];
                    let yAxisLabel = '';
                    let chartLabel = '';
                    
                    // Sort employees by the selected metric
                    const sortedEmployees = [...employeeChartData].sort((a, b) => {
                        if (chartView === 'sales') {
                            return b.totalSales - a.totalSales;
                        } else if (chartView === 'credit') {
                            return b.creditSales - a.creditSales;
                        } else if (chartView === 'eft') {
                            return b.eftSales - a.eftSales;
                        } else if (chartView === 'cash') {
                            return b.cashSales - a.cashSales;
                        } else if (chartView === 'orders') {
                            return b.totalOrders - a.totalOrders;
                        } else {
                            return b.avgOrderValue - a.avgOrderValue;
                        }
                    });
                    
                    // Take top 10 employees for better visualization
                    const topEmployees = sortedEmployees.slice(0, 10);
                    
                    topEmployees.forEach(employee => {
                        labels.push(employee.name);
                        
                        if (chartView === 'sales') {
                            data.push(employee.totalSales);
                            yAxisLabel = 'Total Sales (N$)';
                            chartLabel = 'Total Sales';
                        } else if (chartView === 'credit') {
                            data.push(employee.creditSales);
                            yAxisLabel = 'Credit Sales (N$)';
                            chartLabel = 'Credit Sales';
                        } else if (chartView === 'eft') {
                            data.push(employee.eftSales);
                            yAxisLabel = 'EFT Sales (N$)';
                            chartLabel = 'EFT Sales';
                        } else if (chartView === 'cash') {
                            data.push(employee.cashSales);
                            yAxisLabel = 'Cash Sales (N$)';
                            chartLabel = 'Cash Sales';
                        } else if (chartView === 'orders') {
                            data.push(employee.totalOrders);
                            yAxisLabel = 'Number of Orders';
                            chartLabel = 'Number of Orders';
                        } else {
                            data.push(employee.avgOrderValue);
                            yAxisLabel = 'Average Order Value (N$)';
                            chartLabel = 'Average Order Value';
                        }
                    });
                    
                    // Update chart
                    employeeChart.data.labels = labels;
                    employeeChart.data.datasets[0].data = data;
                    employeeChart.data.datasets[0].label = chartLabel;
                    employeeChart.options.scales.y.title.text = yAxisLabel;
                    
                    // Assign different colors to each employee
                    const backgroundColors = [];
                    const borderColors = [];
                    
                    topEmployees.forEach((employee, index) => {
                        const colorIndex = index % employeeColors.length;
                        backgroundColors.push(employeeColors[colorIndex].bg);
                        borderColors.push(employeeColors[colorIndex].border);
                    });
                    
                    employeeChart.data.datasets[0].backgroundColor = backgroundColors;
                    employeeChart.data.datasets[0].borderColor = borderColors;
                    employeeChart.data.datasets[0].borderWidth = 2;
                    employeeChart.data.datasets[0].fill = false; // Keep translucent bars without fill
                    
                    employeeChart.update();
                }

                // Initialize employee statistics
                document.addEventListener('DOMContentLoaded', function() {
                    // Initialize employee chart
                    initializeEmployeeChart();
                    
                    // Load initial employee data with 'all' period (Total view - all employees)
                    setTimeout(() => {
                        updateEmployeePeriod('all');
                    }, 200);
                    
                    // Handle chart view change - now using buttons instead of select
                    // The updateEmployeeChartView function will handle button clicks
                });

                // Function to update employee period (button click handler)
                function updateEmployeePeriod(period, event) {
                    // Prevent page scroll
                    if (event) {
                        event.preventDefault();
                    }
                    
                    // Update button styles
                    document.querySelectorAll('#employeeAllBtn, #employeeTodayBtn, #employeeWeekBtn, #employeeMonthBtn, #employeeYearBtn').forEach(btn => {
                        btn.classList.remove('bg-teal-100', 'text-teal-700');
                        btn.classList.add('bg-gray-100', 'text-gray-700');
                    });
                    
                    // Handle 'all' period button ID
                    const buttonId = period === 'all' ? 'employeeAllBtn' : 'employee' + period.charAt(0).toUpperCase() + period.slice(1) + 'Btn';
                    const button = document.getElementById(buttonId);
                    if (button) {
                        button.classList.remove('bg-gray-100', 'text-gray-700');
                        button.classList.add('bg-teal-100', 'text-teal-700');
                    }
                    
                    // Load employee statistics for the selected period
                    loadEmployeeStatistics(period);
                }

                // Creditor Analytics Functions
                function initializeCreditorChart() {
                    const ctx = document.getElementById('creditorChart');
                    if (!ctx) return;
                    
                    creditorChart = new Chart(ctx, {
                        type: 'pie',
                        data: {
                            labels: ['Loading...'],
                            datasets: [{
                                label: 'Creditor Performance',
                                data: [0],
                                backgroundColor: [
                                    'rgba(153, 102, 255, 0.8)',
                                    'rgba(255, 99, 132, 0.8)',
                                    'rgba(54, 162, 235, 0.8)',
                                    'rgba(255, 205, 86, 0.8)',
                                    'rgba(75, 192, 192, 0.8)',
                                    'rgba(255, 159, 64, 0.8)',
                                    'rgba(199, 199, 199, 0.8)',
                                    'rgba(83, 102, 255, 0.8)',
                                    'rgba(34, 197, 94, 0.8)',
                                    'rgba(239, 68, 68, 0.8)'
                                ],
                                borderColor: [
                                    'rgba(153, 102, 255, 1)',
                                    'rgba(255, 99, 132, 1)',
                                    'rgba(54, 162, 235, 1)',
                                    'rgba(255, 205, 86, 1)',
                                    'rgba(75, 192, 192, 1)',
                                    'rgba(255, 159, 64, 1)',
                                    'rgba(199, 199, 199, 1)',
                                    'rgba(83, 102, 255, 1)',
                                    'rgba(34, 197, 94, 1)',
                                    'rgba(239, 68, 68, 1)'
                                ],
                                borderWidth: 2
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            animation: {
                                duration: 800,
                                easing: 'easeOutQuart'
                            },
                            plugins: {
                                legend: {
                                    display: true,
                                    position: 'right'
                                },
                                tooltip: {
                                    callbacks: {
                                        label: function(context) {
                                            const label = context.label || '';
                                            const value = context.parsed || 0;
                                            const total = context.dataset.data.reduce((a, b) => a + b, 0);
                                            const percentage = total > 0 ? ((value / total) * 100).toFixed(1) : 0;
                                            return `${label}: N$${parseFloat(value).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })} (${percentage}%)`;
                                        }
                                    }
                                }
                            }
                        }
                    });
                }

                // Creditor color palette
                const creditorColors = [
                    { bg: 'rgba(153, 102, 255, 0.3)', border: 'rgba(153, 102, 255, 0.8)' }, // Purple
                    { bg: 'rgba(255, 99, 132, 0.3)', border: 'rgba(255, 99, 132, 0.8)' }, // Red
                    { bg: 'rgba(54, 162, 235, 0.3)', border: 'rgba(54, 162, 235, 0.8)' }, // Blue
                    { bg: 'rgba(255, 205, 86, 0.3)', border: 'rgba(255, 205, 86, 0.8)' }, // Yellow
                    { bg: 'rgba(75, 192, 192, 0.3)', border: 'rgba(75, 192, 192, 0.8)' }, // Teal
                    { bg: 'rgba(255, 159, 64, 0.3)', border: 'rgba(255, 159, 64, 0.8)' }, // Orange
                    { bg: 'rgba(199, 199, 199, 0.3)', border: 'rgba(199, 199, 199, 0.8)' }, // Gray
                    { bg: 'rgba(83, 102, 255, 0.3)', border: 'rgba(83, 102, 255, 0.8)' }, // teal
                    { bg: 'rgba(34, 197, 94, 0.3)', border: 'rgba(34, 197, 94, 0.8)' }, // teal
                    { bg: 'rgba(239, 68, 68, 0.3)', border: 'rgba(239, 68, 68, 0.8)' }  // Red
                ];

                async function loadCreditorAnalytics(period = 'all') {
                    try {
                        const response = await fetch(`get_creditor_analytics.php?period=${period}`);
                        const data = await response.json();
                        
                        if (data.success) {
                            creditorChartData = data.creditors || [];
                            updateCreditorTable(data.creditors);
                            updateCreditorChart('sales');
                        } else {
                            console.error('Error loading creditor analytics:', data.error);
                            showCreditorError();
                        }
                    } catch (error) {
                        console.error('Error loading creditor analytics:', error);
                        showCreditorError();
                    }
                }

                function updateCreditorTable(creditors) {
                    const tableBody = document.getElementById('creditorTableBody');
                    if (!tableBody) return;

                    // Store full data for pagination
                    creditorData = creditors || [];
                    creditorPage = 1; // Reset to first page when data changes

                    if (!creditorData || creditorData.length === 0) {
                        tableBody.innerHTML = `
                            <tr>
                                <td colspan="3" class="px-4 py-4 text-center text-gray-500">
                                    No creditor data available
                                </td>
                            </tr>
                        `;
                        updateCreditorPagination();
                        return;
                    }

                    renderCreditorPage();
                }

                function renderCreditorPage() {
                    const tableBody = document.getElementById('creditorTableBody');
                    if (!tableBody) return;

                    const startIndex = (creditorPage - 1) * itemsPerPage;
                    const endIndex = startIndex + itemsPerPage;
                    const pageData = creditorData.slice(startIndex, endIndex);

                    const rows = pageData.map(creditor => `
                        <tr class="hover:bg-gray-50 transition-colors duration-200">
                            <td class="px-4 py-3 whitespace-nowrap">
                                <div class="text-sm font-medium text-gray-900">${creditor.name}</div>
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-sm text-gray-900">
                                N$${parseFloat(creditor.total_paid || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                            </td>
                            <td class="px-4 py-3 whitespace-nowrap text-sm ${parseFloat(creditor.outstanding_balance || 0) > 0 ? 'text-red-600 font-semibold' : 'text-gray-900'}">
                                N$${parseFloat(creditor.outstanding_balance || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                            </td>
                        </tr>
                    `).join('');

                    tableBody.innerHTML = rows;
                    updateCreditorPagination();
                }

                function updateCreditorPagination() {
                    const totalItems = creditorData.length;
                    const totalPages = Math.ceil(totalItems / itemsPerPage);
                    const startItem = totalItems === 0 ? 0 : (creditorPage - 1) * itemsPerPage + 1;
                    const endItem = Math.min(creditorPage * itemsPerPage, totalItems);

                    // Update page info
                    document.getElementById('creditorPageInfo').textContent = `${startItem}-${endItem}`;
                    document.getElementById('creditorTotalItems').textContent = totalItems;

                    // Update button states
                    const prevDisabled = creditorPage === 1;
                    const nextDisabled = creditorPage >= totalPages;

                    document.getElementById('creditorPrevBtn').disabled = prevDisabled;
                    document.getElementById('creditorNextBtn').disabled = nextDisabled;
                    document.getElementById('creditorPrevBtnDesktop').disabled = prevDisabled;
                    document.getElementById('creditorNextBtnDesktop').disabled = nextDisabled;
                }

                function changeCreditorPage(direction) {
                    const totalPages = Math.ceil(creditorData.length / itemsPerPage);
                    const newPage = creditorPage + direction;
                    
                    if (newPage >= 1 && newPage <= totalPages) {
                        creditorPage = newPage;
                        renderCreditorPage();
                    }
                }

                function showCreditorError() {
                    const tableBody = document.getElementById('creditorTableBody');
                    if (tableBody) {
                        tableBody.innerHTML = `
                            <tr>
                                <td colspan="3" class="px-4 py-4 text-center text-red-500">
                                    <i class="fas fa-exclamation-triangle mr-2"></i>Error loading creditor data
                                </td>
                            </tr>
                        `;
                        updateCreditorPagination();
                    }
                }

                function updateCreditorChartView(view) {
                    // Update button styles
                    document.querySelectorAll('#creditorSalesBtn, #creditorOutstandingBtn, #creditorPaidBtn, #creditorTransactionsBtn').forEach(btn => {
                        btn.classList.remove('bg-teal-100', 'text-teal-700');
                        btn.classList.add('bg-gray-100', 'text-gray-700');
                    });
                    document.getElementById('creditor' + view.charAt(0).toUpperCase() + view.slice(1) + 'Btn').classList.remove('bg-gray-100', 'text-gray-700');
                    document.getElementById('creditor' + view.charAt(0).toUpperCase() + view.slice(1) + 'Btn').classList.add('bg-teal-100', 'text-teal-700');
                    
                    // Update chart with new view
                    updateCreditorChart(view);
                }

                function updateCreditorChart(chartView = 'sales') {
                    if (!creditorChart || !creditorChartData.length) return;
                    
                    let labels = [];
                    let data = [];
                    let chartLabel = '';
                    
                    // Sort creditors by the selected metric
                    const sortedCreditors = [...creditorChartData].sort((a, b) => {
                        if (chartView === 'sales') {
                            return b.total_sales - a.total_sales;
                        } else if (chartView === 'outstanding') {
                            return b.outstanding_balance - a.outstanding_balance;
                        } else if (chartView === 'paid') {
                            return b.total_paid - a.total_paid;
                        } else {
                            return b.total_transactions - a.total_transactions;
                        }
                    });
                    
                    // Take top 10 creditors for better visualization
                    const topCreditors = sortedCreditors.slice(0, 10);
                    
                    topCreditors.forEach(creditor => {
                        labels.push(creditor.name);
                        
                        if (chartView === 'sales') {
                            data.push(creditor.total_sales);
                            chartLabel = 'Total Sales';
                        } else if (chartView === 'outstanding') {
                            data.push(creditor.outstanding_balance);
                            chartLabel = 'Outstanding Balance';
                        } else if (chartView === 'paid') {
                            data.push(creditor.total_paid);
                            chartLabel = 'Paid Amount';
                        } else {
                            data.push(creditor.total_transactions);
                            chartLabel = 'Number of Transactions';
                        }
                    });
                    
                    // Pie chart color arrays
                    const pieColors = [
                        'rgba(153, 102, 255, 0.8)',  // Purple
                        'rgba(255, 99, 132, 0.8)',   // Red
                        'rgba(54, 162, 235, 0.8)',   // Blue
                        'rgba(255, 205, 86, 0.8)',   // Yellow
                        'rgba(75, 192, 192, 0.8)',   // Teal
                        'rgba(255, 159, 64, 0.8)',   // Orange
                        'rgba(199, 199, 199, 0.8)',  // Gray
                        'rgba(83, 102, 255, 0.8)',   // teal
                        'rgba(34, 197, 94, 0.8)',    // teal
                        'rgba(239, 68, 68, 0.8)'     // Red
                    ];
                    
                    const pieBorderColors = [
                        'rgba(153, 102, 255, 1)',
                        'rgba(255, 99, 132, 1)',
                        'rgba(54, 162, 235, 1)',
                        'rgba(255, 205, 86, 1)',
                        'rgba(75, 192, 192, 1)',
                        'rgba(255, 159, 64, 1)',
                        'rgba(199, 199, 199, 1)',
                        'rgba(83, 102, 255, 1)',
                        'rgba(34, 197, 94, 1)',
                        'rgba(239, 68, 68, 1)'
                    ];
                    
                    // Assign colors to each creditor
                    const backgroundColors = [];
                    const borderColors = [];
                    
                    topCreditors.forEach((creditor, index) => {
                        const colorIndex = index % pieColors.length;
                        backgroundColors.push(pieColors[colorIndex]);
                        borderColors.push(pieBorderColors[colorIndex]);
                    });
                    
                    // Update chart
                    creditorChart.data.labels = labels;
                    creditorChart.data.datasets[0].data = data;
                    creditorChart.data.datasets[0].label = chartLabel;
                    creditorChart.data.datasets[0].backgroundColor = backgroundColors;
                    creditorChart.data.datasets[0].borderColor = borderColors;
                    creditorChart.data.datasets[0].borderWidth = 2;
                    
                    creditorChart.update();
                }

                // Function to update creditor period (button click handler)
                function updateCreditorPeriod(period, event) {
                    // Prevent page scroll
                    if (event) {
                        event.preventDefault();
                    }
                    
                    // Update button styles
                    document.querySelectorAll('#creditorAllBtn, #creditorTodayBtn, #creditorWeekBtn, #creditorMonthBtn, #creditorYearBtn').forEach(btn => {
                        btn.classList.remove('bg-teal-100', 'text-teal-700');
                        btn.classList.add('bg-gray-100', 'text-gray-700');
                    });
                    
                    // Handle 'all' period button ID
                    const buttonId = period === 'all' ? 'creditorAllBtn' : 'creditor' + period.charAt(0).toUpperCase() + period.slice(1) + 'Btn';
                    const button = document.getElementById(buttonId);
                    if (button) {
                        button.classList.remove('bg-gray-100', 'text-gray-700');
                        button.classList.add('bg-teal-100', 'text-teal-700');
                    }
                    
                    // Load creditor analytics for the selected period
                    loadCreditorAnalytics(period);
                }

                // Load notifications asynchronously
                async function loadNotifications() {
                    try {
                        const response = await fetch('get_notifications.php');
                        const data = await response.json();
                        
                        const notificationCount = data.outOfStock.length + data.lowStock.length;
                        const notificationElement = document.getElementById('notificationCount');
                        const stockReportCountElement = document.getElementById('stockReportCount');
                        
                        if (notificationCount > 0) {
                            notificationElement.textContent = notificationCount < 100 ? notificationCount : '99+';
                            notificationElement.classList.remove('hidden');
                            
                            // Update stock report count
                            stockReportCountElement.textContent = notificationCount < 100 ? notificationCount : '99+';
                            stockReportCountElement.classList.remove('hidden');
                        } else {
                            notificationElement.classList.add('hidden');
                            stockReportCountElement.classList.add('hidden');
                        }
                        
                        // Update notifications content
                        const notificationsContent = document.getElementById('notificationsContent');
                        if (notificationCount === 0) {
                            notificationsContent.innerHTML = `
                                <div class="p-6 text-center">
                                    <div class="mx-auto w-16 h-16 bg-gray-50 rounded-full flex items-center justify-center mb-4">
                                        <svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 13V6a2 2 0 00-2-2H6a2 2 0 00-2 2v7m16 0v5a2 2 0 01-2 2H6a2 2 0 01-2-2v-5m16 0h-2.586a1 1 0 00-.707.293l-2.414 2.414a1 1 0 01-.707.293h-3.172a1 1 0 01-.707-.293l-2.414-2.414A1 1 0 006.586 13H4" />
                                        </svg>
                                    </div>
                                    <p class="text-gray-500 font-medium">No notifications</p>
                                    <p class="text-gray-400 text-sm mt-1">You're all caught up!</p>
                                </div>
                            `;
                        } else {
                            let html = '';
                            
                            if (data.outOfStock.length > 0) {
                                html += `
                                    <div class="p-4 border-b border-gray-100 hover:bg-gray-50 transition-colors duration-200">
                                        <div class="flex items-start">
                                            <div class="flex-shrink-0">
                                                <div class="w-10 h-10 bg-red-100 rounded-full flex items-center justify-center">
                                                    <svg class="w-6 h-6 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                                    </svg>
                                                </div>
                                            </div>
                                            <div class="ml-4 flex-1">
                                                <div class="flex items-center justify-between">
                                                    <h3 class="text-sm font-semibold text-gray-900">Out of Stock Products</h3>
                                                    <span class="text-xs font-medium text-red-500 bg-red-50 px-2 py-1 rounded-full">${data.outOfStock.length}</span>
                                                </div>
                                                <div class="mt-2 space-y-2">
                                                    ${data.outOfStock.map(product => `
                                                        <div class="flex items-center text-sm">
                                                            <svg class="w-4 h-4 text-red-400 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                                            </svg>
                                                            <a href="edit.php?id=${product.id}" class="text-gray-700 hover:text-teal-600 transition-colors">
                                                                ${product.name}
                                                            </a>
                                                        </div>
                                                    `).join('')}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                `;
                            }
                            
                            if (data.lowStock.length > 0) {
                                html += `
                                    <div class="p-4 hover:bg-gray-50 transition-colors duration-200">
                                        <div class="flex items-start">
                                            <div class="flex-shrink-0">
                                                <div class="w-10 h-10 bg-yellow-100 rounded-full flex items-center justify-center">
                                                    <svg class="w-6 h-6 text-yellow-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                                                    </svg>
                                                </div>
                                            </div>
                                            <div class="ml-4 flex-1">
                                                <div class="flex items-center justify-between">
                                                    <h3 class="text-sm font-semibold text-gray-900">Low Stock Alert</h3>
                                                    <span class="text-xs font-medium text-yellow-500 bg-yellow-50 px-2 py-1 rounded-full">${data.lowStock.length}</span>
                                                </div>
                                                <div class="mt-2 space-y-2">
                                                    ${data.lowStock.map(product => `
                                                        <div class="flex items-center justify-between text-sm">
                                                            <div class="flex items-center">
                                                                <svg class="w-4 h-4 text-yellow-400 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                                                                </svg>
                                                                <a href="edit.php?id=${product.id}" class="text-gray-700 hover:text-teal-600 transition-colors">
                                                                    ${product.name}
                                                                </a>
                                                            </div>
                                                            <span class="text-yellow-600 font-medium">${product.quantity} left</span>
                                                        </div>
                                                    `).join('')}
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                `;
                            }
                            
                            notificationsContent.innerHTML = html;
                        }
                    } catch (error) {
                        console.error('Error loading notifications:', error);
                    }
                }

                // Load initial chart data
                async function loadInitialChartData() {
                    try {
                        const chartData = await cachedFetch(`get_sales_data.php?view=daily`);
                        
                        if (chartData.success) {
                            // Destroy existing chart to prevent animation glitches
                            if (salesChart) {
                                salesChart.destroy();
                            }
                            
                            // Create a new chart instance with real data
                            salesChart = new Chart(ctx, {
                                type: 'line',
                                data: {
                                    labels: chartData.labels,
                                    datasets: [{
                                        label: 'Daily Sales (N$)',
                                        data: chartData.sales,
                                        borderColor: 'rgba(75, 192, 192, 1)',
                                        backgroundColor: 'rgba(75, 192, 192, 0.1)',
                                        borderWidth: 2,
                                        fill: true,
                                        tension: 0.1
                                    }]
                                },
                                options: {
                                    responsive: true,
                                    maintainAspectRatio: false,
                                    animation: {
                                        duration: 800,
                                        easing: 'easeOutQuart'
                                    },
                                    scales: {
                                        x: {
                                            display: true,
                                            title: {
                                                display: true,
                                                text: 'Day'
                                            }
                                        },
                                        y: {
                                            display: true,
                                            title: {
                                                display: true,
                                                text: 'Sales Amount (N$)'
                                            },
                                            beginAtZero: true
                                        }
                                    },
                                    plugins: {
                                        legend: {
                                            display: true,
                                            position: 'top'
                                        }
                                    }
                                }
                            });
                        }
                    } catch (error) {
                        console.error('Error loading initial chart data:', error);
                    }
                }

                // Optimized chart update function with debouncing and caching
                const debouncedUpdateChart = debounce(async function updateChart(view, event) {
                    // Prevent page scroll
                    if (event) {
                        event.preventDefault();
                    }
                    
                    // Update button styles
                    document.querySelectorAll('button').forEach(btn => {
                        btn.classList.remove('bg-teal-100', 'text-teal-700');
                        btn.classList.add('bg-gray-100', 'text-gray-700');
                    });
                    document.getElementById(view + 'Btn').classList.remove('bg-gray-100', 'text-gray-700');
                    document.getElementById(view + 'Btn').classList.add('bg-teal-100', 'text-teal-700');

                    // Show loading state for cards
                    showLoadingState();

                    // If daily is selected, ensure we're getting today's data specifically
                    const viewParam = view === 'daily' ? 'daily' : view;

                    try {
                        // Fetch chart data and card data simultaneously with caching
                        const [chartData, cardData] = await Promise.all([
                            cachedFetch(`get_sales_data.php?view=${viewParam}`),
                            cachedFetch(`get_card_data.php?view=${viewParam}`)
                        ]);
                        
                        // Check for errors in responses
                        if (!chartData.success) {
                            throw new Error('Chart data error: ' + (chartData.error || 'Unknown error'));
                        }
                        if (!cardData.success) {
                            throw new Error('Card data error: ' + (cardData.error || 'Unknown error'));
                        }
                        
                        // Destroy existing chart to prevent animation glitches
                        if (salesChart) {
                            salesChart.destroy();
                        }
                        
                        // Use the labels from the response (no need to override for weekly)
                        let labels = chartData.labels;
                        
                        // Create a new chart instance
                        salesChart = new Chart(ctx, {
                            type: 'line',
                            data: {
                                labels: labels,
                                datasets: [{
                                    label: `${view.charAt(0).toUpperCase() + view.slice(1)} Sales (N$)`,
                                    data: chartData.sales,
                                    borderColor: 'rgba(75, 192, 192, 1)',
                                    backgroundColor: 'rgba(75, 192, 192, 0.1)',
                                    borderWidth: 2,
                                    fill: true,
                                    tension: 0.1
                                }]
                            },
                            options: {
                                responsive: true,
                                maintainAspectRatio: false,
                                animation: {
                                    duration: 800,
                                    easing: 'easeOutQuart'
                                },
                                scales: {
                                    x: {
                                        display: true,
                                        title: {
                                            display: true,
                                            text: view === 'weekly' ? 'Weeks' : (view === 'monthly' ? 'Months' : 'Days')
                                        }
                                    },
                                    y: {
                                        display: true,
                                        title: {
                                            display: true,
                                            text: 'Sales Amount (N$)'
                                        },
                                        beginAtZero: true
                                    }
                                },
                                plugins: {
                                    legend: {
                                        display: true,
                                        position: 'top'
                                    }
                                }
                            }
                        });

                        // Update card values
                        updateCardValues(cardData);
                    } catch (error) {
                        console.error('Error fetching data:', error);
                        // Show error message to user
                        const periodIndicators = document.querySelectorAll('.period-indicator');
                        periodIndicators.forEach(indicator => {
                            indicator.textContent = 'Error loading data';
                            indicator.style.color = 'red';
                        });
                        
                        // Optionally show a toast notification
                        if (window.showToast) {
                            window.showToast('Error loading data: ' + error.message, 'error');
                        }
                }
                }, 300); // 300ms debounce

                // Expose the debounced function globally for onclick handlers
                window.updateChart = debouncedUpdateChart;

                function showLoadingState() {
                    // Show loading state for all cards except cash in till (which should remain constant)
                    const cards = domCache.getAll('[data-card]:not([data-card="cashInTill"])');
                    cards.forEach(card => {
                        const h3Element = card.querySelector('h3');
                        if (h3Element) {
                            h3Element.innerHTML = '<i class="fas fa-spinner fa-spin text-gray-400"></i>';
                        }
                    });
                }

                // Cache DOM elements for better performance
                const domCache = {
                    elements: new Map(),
                    get(selector) {
                        if (!this.elements.has(selector)) {
                            this.elements.set(selector, document.querySelector(selector));
                        }
                        return this.elements.get(selector);
                    },
                    getAll(selector) {
                        const cacheKey = selector + '_all';
                        if (!this.elements.has(cacheKey)) {
                            this.elements.set(cacheKey, document.querySelectorAll(selector));
                        }
                        return this.elements.get(cacheKey);
                    },
                    clear() {
                        this.elements.clear();
                    }
                };

                function updateCardValues(data) {
                    // Helper function to format currency
                    const formatCurrency = (amount) => {
                        return 'N$' + parseFloat(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    };

                    // Helper function to determine color class
                    const getColorClass = (amount) => {
                        return amount >= 0 ? 'text-blue-600' : 'text-red-600';
                    };

                    // DON'T UPDATE CASH IN TILL - it should remain constant as it represents current physical cash
                    // The cash in till card will only be updated on page load with current amount
                    
                    // Update Cost of Goods Sold Card
                    const costOfGoodsSoldElement = domCache.get('[data-card="costOfGoodsSold"] h3');
                    if (costOfGoodsSoldElement) {
                        costOfGoodsSoldElement.textContent = formatCurrency(data.costOfGoodsSold);
                        costOfGoodsSoldElement.className = 'text-2xl font-bold text-orange-600';
                    }

                    // Update Total Revenue Card
                    const overviewTotalRevenueElement = domCache.get('[data-card="overviewTotalRevenue"] h3');
                    if (overviewTotalRevenueElement) {
                        overviewTotalRevenueElement.textContent = formatCurrency(data.overviewTotalRevenue);
                        overviewTotalRevenueElement.className = `text-2xl font-bold ${data.overviewTotalRevenue >= 0 ? 'text-gray-600' : 'text-red-600'}`;
                    }

                    // Update additional cards (if visible)
                    const unpaidCreditElement = domCache.get('[data-card="unpaidCredit"] h3');
                    if (unpaidCreditElement) {
                        unpaidCreditElement.textContent = formatCurrency(data.unpaidCreditSales);
                        unpaidCreditElement.className = 'text-2xl font-bold text-amber-600';
                    }

                    const eftPaymentsElement = domCache.get('[data-card="eftPayments"] h3');
                    if (eftPaymentsElement) {
                        eftPaymentsElement.textContent = formatCurrency(data.totalEftPayments);
                        eftPaymentsElement.className = 'text-2xl font-bold text-purple-600';
                    }

                    const cashOutElement = domCache.get('[data-card="cashOut"] h3');
                    if (cashOutElement) {
                        cashOutElement.textContent = formatCurrency(data.totalCashOut);
                        cashOutElement.className = 'text-2xl font-bold text-red-600';
                    }

                    // Update inventory cards
                    const totalInventoryValueElement = domCache.get('[data-card="totalInventoryValue"] h3');
                    if (totalInventoryValueElement) {
                        totalInventoryValueElement.textContent = formatCurrency(data.totalInventoryValue);
                        totalInventoryValueElement.className = 'text-2xl font-bold text-teal-600';
                    }

                    const totalProductsElement = domCache.get('[data-card="totalProducts"] h3');
                    if (totalProductsElement) {
                        totalProductsElement.textContent = data.totalProducts.toLocaleString();
                        totalProductsElement.className = 'text-2xl font-bold text-cyan-600';
                    }

                    const productsInStockElement = domCache.get('[data-card="productsInStock"] h3');
                    if (productsInStockElement) {
                        productsInStockElement.textContent = data.productsInStock.toLocaleString();
                        productsInStockElement.className = 'text-2xl font-bold text-teal-600';
                    }

                    // Update period indicators if they exist
                    const periodIndicators = domCache.getAll('.period-indicator');
                    periodIndicators.forEach(indicator => {
                        let displayText = data.dateRange;
                        if (data.period === 'daily') {
                            displayText = data.dateRange === new Date().toISOString().split('T')[0] ? 'Today' : data.dateRange;
                        } else if (data.period === 'weekly') {
                            displayText = 'This Week (' + data.dateRange + ')';
                        } else if (data.period === 'monthly') {
                            displayText = 'This Month (' + data.dateRange + ')';
                        }
                        indicator.textContent = displayText;
                    });
                }

                // Card navigation function
                function navigateToCard(cardType) {
                    // Add visual feedback
                    const card = document.querySelector(`[data-card="${cardType}"]`);
                    if (card) {
                        card.style.transform = 'scale(0.95)';
                        setTimeout(() => {
                            card.style.transform = '';
                        }, 150);
                    }

                    // Navigate based on card type
                    switch(cardType) {
                        case 'cashInTill':
                            // Navigate to cash transactions page
                            window.location.href = 'cash.php';
                            break;
                        case 'costOfGoodsSold':
                            window.location.href = 'sales.php';
                            break;
                        case 'overviewTotalRevenue':
                            window.location.href = 'reports.php';
                            break;
                        case 'unpaidCredit':
                            // Navigate to credit sales page with unpaid filter
                            window.location.href = 'credit-book.php?status=unpaid';
                            break;
                        case 'eftPayments':
                            // Navigate to EFT payments page
                            window.location.href = 'reports.php';
                            break;
                        case 'cashOut':
                            // Navigate to cash transactions page with withdrawal filter
                            window.location.href = 'cash.php?type=cash-out';
                            break;
                        case 'totalInventoryValue':
                        case 'totalProducts':
                        case 'productsInStock':
                            // Navigate to products/inventory page
                            window.location.href = 'inventory.php';
                            break;
                        default:
                            // Default fallback
                            console.log('Navigation not implemented for card type:', cardType);
                            break;
                    }
                }

                // Download stock report function
                function downloadStockReport() {
                    // Add visual feedback
                    const button = event.target.closest('button');
                    if (button) {
                        button.style.transform = 'scale(0.95)';
                        setTimeout(() => {
                            button.style.transform = '';
                        }, 150);
                    }

                    // Show loading state
                    const originalContent = button.innerHTML;
                    button.innerHTML = '<svg class="w-6 h-6 text-orange-600 animate-spin" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>';
                    
                    // Download the PDF
                    const link = document.createElement('a');
                    link.href = 'generate_stock_report.php';
                    link.download = 'stock_alert_report_' + new Date().toISOString().slice(0, 19).replace(/:/g, '-') + '.pdf';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                    
                    // Restore button content after a short delay
                    setTimeout(() => {
                        button.innerHTML = originalContent;
                    }, 1000);
                }
            </script>

            <script>
                // Toggle additional cards
                document.addEventListener('DOMContentLoaded', function() {
                    const toggleBtn = document.getElementById('toggleCardsBtn');
                    const toggleIcon = document.getElementById('toggleIcon');
                    const additionalCards = document.getElementById('additionalCards');
                    
                    toggleBtn.addEventListener('click', function() {
                        // Toggle visibility
                        additionalCards.classList.toggle('hidden');
                        
                        // After a small delay to allow for the display property to change
                        setTimeout(() => {
                            // Toggle opacity and transform for smooth animation
                            additionalCards.classList.toggle('opacity-0');
                            additionalCards.classList.toggle('-translate-y-4');
                            
                            // Rotate icon
                            toggleIcon.classList.toggle('rotate-180');
                            
                            // Change button text based on state
                            const buttonText = toggleBtn.querySelector('span');
                            if (additionalCards.classList.contains('hidden')) {
                                buttonText.textContent = 'Show Additional Metrics & Inventory';
                            } else {
                                buttonText.textContent = 'Hide Additional Metrics & Inventory';
                            }
                        }, 10);
                    });
                });
            </script>
            </div>
        </div>
    </div>
</body>
</html>

<?php
// Fetch business info for Android printing
$dbInfo = new PDO('sqlite:../info.db');
$businessInfo = $dbInfo->query("SELECT * FROM business_info LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$businessInfo) {
    $businessInfo = [
        'name' => 'POS SOLUTION',
        'location' => '',
        'phone' => '',
        'footer_text' => 'Thank you!',
        'vat_inclusive' => 'exclusive',
        'vat_rate' => 15.0
    ];
}
?>

<?php include __DIR__ . '/../includes/date_range_time_script.php'; ?>
<?php include __DIR__ . '/../includes/cashup_report_date_picker_script.php'; ?>
<script>
    // Business info for Android printing
    if (typeof useQzTray === 'undefined') {
        var useQzTray = <?php echo $use_qz_tray ? 'true' : 'false'; ?>;
    }
    var businessInfo = {
        business_name: <?= json_encode($businessInfo['name'] ?? 'POS SOLUTION') ?>,
        location: <?= json_encode($businessInfo['location'] ?? '') ?>,
        phone: <?= json_encode($businessInfo['phone'] ?? '') ?>,
        footer_text: <?= json_encode($businessInfo['footer_text'] ?? 'Thank you!') ?>,
        vat_inclusive: <?= json_encode($businessInfo['vat_inclusive'] ?? 'exclusive') ?>,
        vat_rate: <?= json_encode(floatval($businessInfo['vat_rate'] ?? 15.0)) ?>
    };

    // sendToPrinter function is now loaded from ../receipt.php?js=true
    // The function is defined in receipt.php and automatically handles Android printing
    // The Android interceptor in MainActivity.java only listens to receipt.php calls
    if (typeof sendToPrinter === 'undefined') {
        console.warn('[Manager/home.php] sendToPrinter not loaded from receipt.php, using fallback');
        function sendToPrinter(receiptData) {
            // Ensure print_only flag is set for regular receipts
            if (!receiptData.print_only && !receiptData.is_cashup_report && !receiptData.is_balance_receipt && !receiptData.is_tab_balance_receipt && !receiptData.is_payment_receipt) {
                receiptData.print_only = true;
            }
            
            // Add business info to receipt data
            var dataWithBusiness = Object.assign({}, receiptData, {
                business_name: receiptData.business_name || businessInfo.business_name,
                location: receiptData.location || businessInfo.location,
                phone: receiptData.phone || businessInfo.phone,
                footer_text: receiptData.footer_text || businessInfo.footer_text,
                vat_inclusive: receiptData.vat_inclusive || businessInfo.vat_inclusive,
                vat_rate: receiptData.vat_rate || businessInfo.vat_rate
            });
            
                var ua = (navigator.userAgent || '').toLowerCase();
                var isAndroidLike = ua.indexOf('android') !== -1 || ua.indexOf('median') !== -1;

                // QZ Tray printing (desktop/web)
                if (useQzTray && !isAndroidLike) {
                    window.__qzTrayPrintQueue = window.__qzTrayPrintQueue || Promise.resolve();
                    window.__qzTrayPrintQueue = window.__qzTrayPrintQueue.then(function() {
                        return new Promise(function(resolve) {
                            var qzSupported = !!dataWithBusiness.is_cashup_report || !!dataWithBusiness.is_balance_receipt
                                || (! (dataWithBusiness.tab_id || dataWithBusiness.table_id)
                                    && !dataWithBusiness.is_tab_balance_receipt
                                    && !dataWithBusiness.is_payment_receipt
                                    && !dataWithBusiness.is_refund_receipt);

                            if (!qzSupported) {
                                return resolve({ success: false, message: 'Unsupported receipt type for QZ Tray' });
                            }

                            var iframe = document.createElement('iframe');
                            iframe.style.display = 'none';
                            iframe.width = '0';
                            iframe.height = '0';

                            var encoded = encodeURIComponent(JSON.stringify(dataWithBusiness));
                            var timeoutId = null;

                            function cleanup(handlerFn, result) {
                                try {
                                    if (handlerFn) window.removeEventListener('message', handlerFn);
                                } catch (e) {}
                                if (timeoutId) clearTimeout(timeoutId);
                                try { iframe.remove(); } catch (e) {}
                                resolve(result);
                            }

                            function onMessage(event) {
                                if (!event || !event.data || event.data.type !== 'printComplete') return;
                                cleanup(onMessage, {
                                    success: !!event.data.success,
                                    message: event.data.message || 'QZ Tray print completed'
                                });
                            }

                            timeoutId = setTimeout(function() {
                                cleanup(onMessage, { success: false, message: 'QZ Tray print timeout' });
                            }, 60000);

                            window.addEventListener('message', onMessage);

                            iframe.src = '../qzreceipt.php?data=' + encoded;
                            document.body.appendChild(iframe);
                        });
                    });

                    return window.__qzTrayPrintQueue;
                }

                // Default: receipt.php (works for Android interceptor and ESC/POS server printing)
                return fetch('../receipt.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(dataWithBusiness)
                }).then(function(r) { 
                    return r.json();
                });
        }
    }

    function toggleNotifications() {
        const dropdown = document.getElementById('notificationsDropdown');
        dropdown.classList.toggle('hidden');
        if (!dropdown.classList.contains('hidden')) {
            dropdown.classList.remove('opacity-0', 'scale-95');
            dropdown.classList.add('opacity-100', 'scale-100');
        } else {
            dropdown.classList.add('opacity-0', 'scale-95');
            dropdown.classList.remove('opacity-100', 'scale-100');
        }
    }

    // Close dropdown when clicking outside
    document.addEventListener('click', function(event) {
        const dropdown = document.getElementById('notificationsDropdown');
        const notificationIcon = event.target.closest('svg');
        if (!dropdown.contains(event.target) && !notificationIcon) {
            dropdown.classList.add('hidden', 'opacity-0', 'scale-95');
            dropdown.classList.remove('opacity-100', 'scale-100');
        }
    });

    // Mobile sidebar functions
    function toggleSidebar() {
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('mobileOverlay');
        const hamburger = document.querySelector('.hamburger');
        
        sidebar.classList.toggle('open');
        overlay.classList.toggle('active');
        hamburger.classList.toggle('open');
    }
    
    function closeSidebar() {
        const sidebar = document.getElementById('sidebar');
        const overlay = document.getElementById('mobileOverlay');
        const hamburger = document.querySelector('.hamburger');
        
        sidebar.classList.remove('open');
        overlay.classList.remove('active');
        hamburger.classList.remove('open');
    }

    // Function to show order details in a modal with print option
    function showOrderDetails(orderId) {
        // Fetch order details
        fetch('fetch_order_details.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: `order_id=${orderId}`
        })
        .then(response => response.json())
        .then(data => {
            if (data.error) {
                alert('Error loading order details: ' + data.error);
                return;
            }
            
            // Create modal
            const modal = document.createElement('div');
            modal.className = 'fixed inset-0 bg-black/60 backdrop-blur-sm flex items-center justify-center z-[10000]';
            modal.id = 'orderDetailsModal';
            modal.onclick = function(e) {
                if (e.target === modal) {
                    modal.remove();
                }
            };
            
            // Determine payment method
            let paymentMethod = 'cash';
            let paymentInfo = '';
            if (data.eft_payment) {
                paymentMethod = 'e-wallet';
                paymentInfo = `<p class="text-sm text-gray-600"><strong>Provider:</strong> ${data.eft_payment.wallet_provider || 'N/A'}</p>
                               <p class="text-sm text-gray-600"><strong>Transaction Ref:</strong> ${data.eft_payment.transaction_ref || 'N/A'}</p>`;
            } else if (data.mixed_payment) {
                paymentMethod = 'mixed';
                paymentInfo = `<p class="text-sm text-gray-600"><strong>Cash:</strong> N$${parseFloat(data.mixed_payment.cash_amount || 0).toFixed(2)}</p>
                               <p class="text-sm text-gray-600"><strong>EFT:</strong> N$${parseFloat(data.mixed_payment.eft_amount || 0).toFixed(2)}</p>
                               <p class="text-sm text-gray-600"><strong>Provider:</strong> ${data.mixed_payment.eft_wallet_provider || 'N/A'}</p>`;
            } else {
                paymentInfo = `<p class="text-sm text-gray-600"><strong>Cash Received:</strong> N$${parseFloat(data.order.cash_received || 0).toFixed(2)}</p>`;
            }
            
            modal.innerHTML = `
                <div class="bg-white rounded-2xl shadow-2xl max-w-2xl w-full max-h-[90vh] overflow-hidden" onclick="event.stopPropagation()">
                    <div class="flex items-center justify-between p-6 bg-gradient-to-r from-teal-600 to-teal-500 rounded-t-2xl">
                        <div class="flex items-center gap-3">
                            <div class="p-2 bg-white/20 rounded-xl">
                                <svg class="w-6 h-6 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"></path>
                                </svg>
                            </div>
                            <div>
                                <h3 class="text-xl font-bold text-white">Order Details</h3>
                                <p class="text-teal-100 text-sm">Order #${orderId}</p>
                            </div>
                        </div>
                        <button onclick="document.getElementById('orderDetailsModal').remove()" class="p-2 hover:bg-white/20 rounded-lg transition-colors">
                            <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                            </svg>
                        </button>
                    </div>
                    <div class="p-6 overflow-y-auto max-h-[calc(90vh-12rem)]">
                        <div class="mb-6">
                            <h4 class="text-lg font-semibold text-teal-700 mb-4">Order Information</h4>
                            <div class="grid grid-cols-2 gap-4 mb-4">
                                <div>
                                    <p class="text-sm text-gray-500">Order ID</p>
                                    <p class="text-base font-medium text-gray-800">#${orderId}</p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-500">Date</p>
                                    <p class="text-base font-medium text-gray-800">${new Date(data.order.created_at).toLocaleString()}</p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-500">Cashier</p>
                                    <p class="text-base font-medium text-gray-800">${data.order.cashier_id || 'Unknown'}</p>
                                </div>
                                <div>
                                    <p class="text-sm text-gray-500">Total</p>
                                    <p class="text-base font-bold text-teal-600">N$${parseFloat(data.order.total || 0).toFixed(2)}</p>
                                </div>
                            </div>
                            <div class="border-t border-gray-200 pt-4">
                                <h5 class="text-sm font-semibold text-gray-700 mb-2">Payment Method</h5>
                                <p class="text-sm font-medium text-gray-800 capitalize">${paymentMethod}</p>
                                ${paymentInfo}
                            </div>
                        </div>
                        
                        <div class="mb-6">
                            <h4 class="text-lg font-semibold text-teal-700 mb-4">Items</h4>
                            <div class="overflow-x-auto">
                                <table class="min-w-full divide-y divide-gray-200">
                                    <thead class="bg-teal-50">
                                        <tr>
                                            <th class="px-4 py-3 text-left text-xs font-medium text-teal-700 uppercase">Product</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium text-teal-700 uppercase">Quantity</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium text-teal-700 uppercase">Price</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium text-teal-700 uppercase">Total</th>
                                        </tr>
                                    </thead>
                                    <tbody class="bg-white divide-y divide-gray-200">
                                        ${data.items.map(item => `
                                            <tr>
                                                <td class="px-4 py-3 text-sm text-gray-800">${item.name}</td>
                                                <td class="px-4 py-3 text-sm text-gray-600 text-right">${item.quantity}</td>
                                                <td class="px-4 py-3 text-sm text-gray-600 text-right">N$${parseFloat(item.price / item.quantity).toFixed(2)}</td>
                                                <td class="px-4 py-3 text-sm font-semibold text-gray-800 text-right">N$${parseFloat(item.price).toFixed(2)}</td>
                                            </tr>
                                        `).join('')}
                                        <tr class="bg-teal-50">
                                            <td colspan="3" class="px-4 py-3 text-right text-sm font-bold text-teal-700">Total:</td>
                                            <td class="px-4 py-3 text-right text-sm font-bold text-teal-700">N$${parseFloat(data.order.total || 0).toFixed(2)}</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                    <div class="flex items-center justify-end gap-3 p-6 border-t border-gray-200 bg-gray-50 rounded-b-2xl">
                        <button onclick="document.getElementById('orderDetailsModal').remove()" class="px-5 py-2.5 text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-100 transition-colors font-medium">
                            Close
                        </button>
                        <button onclick="printOrderReceipt(${orderId})" class="px-6 py-2.5 bg-teal-600 text-white rounded-xl hover:bg-teal-700 transition-colors font-medium flex items-center gap-2">
                            <i class="fas fa-print"></i>
                            Print Receipt
                        </button>
                    </div>
                </div>
            `;
            
            document.body.appendChild(modal);
        })
        .catch(error => {
            console.error('Error fetching order details:', error);
            alert('Error loading order details: ' + error.message);
        });
    }

    // Function to print order receipt
    function printOrderReceipt(orderId) {
        // Show loading state
        const printBtn = event.target;
        const originalText = printBtn.innerHTML;
        printBtn.disabled = true;
        printBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Printing...';

        // First fetch order details
        fetch('fetch_order_details.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: `order_id=${orderId}`
        })
        .then(response => response.json())
        .then(orderData => {
            if (orderData.error) {
                throw new Error(orderData.error);
            }

            // Prepare receipt data
            const receiptData = {
                order_id: orderId,
                items: orderData.items.map(item => ({
                    name: item.name,
                    quantity: parseInt(item.quantity),
                    price: parseFloat(item.price)
                })),
                cashier_username: orderData.order.cashier_id || '<?php echo htmlspecialchars($_SESSION['username'] ?? 'Manager', ENT_QUOTES); ?>',
                total: parseFloat(orderData.order.total || 0),
                cash_received: parseFloat(orderData.order.cash_received || 0),
                created_at: orderData.order.created_at,
                print_only: true
            };

            // Determine payment method and add relevant data
            if (orderData.eft_payment) {
                receiptData.payment_method = 'e-wallet';
                receiptData.transaction_ref = orderData.eft_payment.transaction_ref || '';
                receiptData.wallet_provider = orderData.eft_payment.wallet_provider || '';
            } else if (orderData.mixed_payment) {
                receiptData.payment_method = 'mixed';
                receiptData.cash_amount = parseFloat(orderData.mixed_payment.cash_amount || 0);
                receiptData.eft_amount = parseFloat(orderData.mixed_payment.eft_amount || 0);
                receiptData.eft_transaction_ref = orderData.mixed_payment.eft_transaction_ref || '';
                receiptData.eft_wallet_provider = orderData.mixed_payment.eft_wallet_provider || '';
            } else {
                receiptData.payment_method = 'cash';
            }

            // Send to printer (Android native or server)
            return sendToPrinter(receiptData);
        })
        .then(result => {
            if (result.success) {
                alert('Receipt printed successfully!');
            } else {
                alert('Error printing receipt: ' + (result.message || 'Unknown error'));
            }
        })
        .catch(error => {
            console.error('Print error:', error);
            alert('Error printing receipt: ' + error.message);
        })
        .finally(() => {
            printBtn.disabled = false;
            printBtn.innerHTML = originalText;
        });
    }

    // ==========================================
    // CASH UP MULTI-STEP MODAL
    // ==========================================
    
    // Global variables for cash up modal
    let cashUpCurrentStep = 1;
    let cashUpTotalSteps = 6;
    let cashUpSystemData = null;
    const CASHUP_BUSINESS_CLOSING_HM = <?php echo json_encode($cashUpClosingHmJs); ?>;
    
    function cashUpPad2(n) {
        return String(n).padStart(2, '0');
    }
    
    /** Matches manager/get_cashup_data.php when 00:00–23:59 full calendar range is used. */
    function cashUpBusinessRangeSummary(startYmd, endYmd, startTimeStr, endTimeStr) {
        const fullStart = /^00:00(:00)?$/i.test((startTimeStr || '').trim());
        const fullEnd = /^23:59(:59)?$/i.test((endTimeStr || '').trim());
        if (!fullStart || !fullEnd || !startYmd || !endYmd) {
            return null;
        }
        const closing = CASHUP_BUSINESS_CLOSING_HM || '22:00';
        const startResolved = startYmd + ' ' + closing + ':00';
        const parts = endYmd.split('-').map(function (x) { return parseInt(x, 10); });
        if (parts.length !== 3 || parts.some(function (n) { return isNaN(n); })) {
            return null;
        }
        const y = parts[0], mo = parts[1], d = parts[2];
        const cParts = closing.split(':').map(function (x) { return parseInt(x, 10) || 0; });
        const ch = cParts[0], cmin = cParts[1];
        const endPrev = new Date(y, mo - 1, d, ch, cmin, 0);
        endPrev.setMinutes(endPrev.getMinutes() - 1);
        const dayAfter = new Date(y, mo - 1, d + 1);
        const endResolved = dayAfter.getFullYear() + '-' + cashUpPad2(dayAfter.getMonth() + 1) + '-' + cashUpPad2(dayAfter.getDate()) + ' '
            + cashUpPad2(endPrev.getHours()) + ':' + cashUpPad2(endPrev.getMinutes()) + ':59';
        return 'Data for: ' + startResolved + ' — ' + endResolved + ' (business days · closing ' + closing + ')';
    }
    
    function cashUpOnManualDateInputChange() {
        const sh = document.getElementById('cashup_start_hour');
        const eh = document.getElementById('cashup_end_hour');
        if (sh) sh.value = '0';
        if (eh) eh.value = '23';
        document.querySelectorAll('.cashup-quick-period').forEach(function (el) {
            el.classList.remove('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
            el.classList.add('bg-white', 'text-teal-800', 'hover:bg-teal-50');
        });
        syncCashUpActivityCalendarFromDates();
    }
    
    // 24-hour time from hour-only dropdowns (minutes fixed: start 00, end 59)
    function getCashUpResolvedRange() {
        const st = document.getElementById('cashup_start_time');
        const et = document.getElementById('cashup_end_time');
        if (st && et) {
            if (typeof drSyncCashUpEndDateFromRange === 'function') {
                drSyncCashUpEndDateFromRange('cashup_start_date', 'cashup_end_date', 'cashup_start_time', 'cashup_end_time');
            }
            return {
                startDate: (document.getElementById('cashup_start_date') || {}).value || '',
                startTime: st.value || '00:00',
                endDate: (document.getElementById('cashup_end_date') || {}).value || '',
                endTime: et.value || '23:59'
            };
        }
        const h = document.getElementById('cashup_start_hour');
        const h2 = document.getElementById('cashup_end_hour');
        return {
            startDate: (document.getElementById('cashup_start_date') || {}).value || '',
            startTime: h ? String(parseInt(h.value, 10)).padStart(2, '0') + ':00' : '00:00',
            endDate: (document.getElementById('cashup_end_date') || {}).value || '',
            endTime: h2 ? String(parseInt(h2.value, 10)).padStart(2, '0') + ':59' : '23:59'
        };
    }
    function getCashUpStartTime() {
        return getCashUpResolvedRange().startTime;
    }
    function getCashUpEndTime() {
        return getCashUpResolvedRange().endTime;
    }
    
    function formatCashUpLocalDate(d) {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return y + '-' + m + '-' + day;
    }

    /** Same date logic as reports-center quick select, plus last week (Sun–Sat). */
    function setCashUpQuickPeriod(period, btn) {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        let startD = new Date(today);
        let endD = new Date(today);

        switch (period) {
            case 'today':
                break;
            case 'yesterday':
                startD.setDate(startD.getDate() - 1);
                endD = new Date(startD);
                break;
            case 'week': {
                const weekStart = new Date(today);
                weekStart.setDate(today.getDate() - today.getDay());
                startD = weekStart;
                endD = new Date(today);
                break;
            }
            case 'last_week': {
                const thisWeekSun = new Date(today);
                thisWeekSun.setDate(today.getDate() - today.getDay());
                const lastWeekSun = new Date(thisWeekSun);
                lastWeekSun.setDate(thisWeekSun.getDate() - 7);
                const lastWeekSat = new Date(lastWeekSun);
                lastWeekSat.setDate(lastWeekSun.getDate() + 6);
                startD = lastWeekSun;
                endD = lastWeekSat;
                break;
            }
            case 'month':
                startD = new Date(today.getFullYear(), today.getMonth(), 1);
                endD = new Date(today);
                break;
            case 'year':
                startD = new Date(today.getFullYear(), 0, 1);
                endD = new Date(today);
                break;
            default:
                return;
        }

        document.getElementById('cashup_start_date').value = formatCashUpLocalDate(startD);
        document.getElementById('cashup_end_date').value = formatCashUpLocalDate(endD);
        document.getElementById('cashup_start_hour').value = '0';
        document.getElementById('cashup_end_hour').value = '23';

        document.querySelectorAll('.cashup-quick-period').forEach(function (el) {
            el.classList.remove('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
            el.classList.add('bg-white', 'text-teal-800', 'hover:bg-teal-50');
        });
        if (btn) {
            btn.classList.remove('bg-white', 'text-teal-800', 'hover:bg-teal-50');
            btn.classList.add('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
        }
        clearCashUpDayHighlights();
        syncCashUpActivityCalendarFromDates();
    }

    function highlightCashUpDayButtonsInRange(startYmd, endYmd) {
        clearCashUpDayHighlights();
        if (!startYmd || !endYmd) {
            return;
        }
        document.querySelectorAll('.cashup-day-btn').forEach(function (btn) {
            const d = btn.dataset.date;
            if (d >= startYmd && d <= endYmd) {
                btn.classList.remove('bg-white', 'text-teal-800', 'hover:bg-teal-50');
                btn.classList.add('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
            }
        });
    }

    function updateCashUpSingleDayHint() {
        const hint = document.getElementById('cashup_single_day_hint');
        const startEl = document.getElementById('cashup_start_date');
        const endEl = document.getElementById('cashup_end_date');
        if (!hint || !startEl || !endEl) {
            return;
        }
        const s = startEl.value;
        const e = endEl.value;
        if (s && e && s === e) {
            hint.classList.remove('hidden');
        } else {
            hint.classList.add('hidden');
        }
    }

    async function syncCashUpActivityCalendarFromDates() {
        const startEl = document.getElementById('cashup_start_date');
        const endEl = document.getElementById('cashup_end_date');
        const monthEl = document.getElementById('cashup_activity_month');
        if (!startEl || !endEl || !monthEl) {
            updateCashUpSingleDayHint();
            return;
        }
        const startYmd = startEl.value;
        const endYmd = endEl.value;
        const anchor = endYmd || startYmd;
        if (!anchor) {
            updateCashUpSingleDayHint();
            return;
        }
        monthEl.value = anchor.slice(0, 7);
        await loadCashupActivityCalendar();
        if (startYmd && endYmd && startYmd === endYmd) {
            const btn = document.querySelector('.cashup-day-btn[data-date="' + startYmd + '"]');
            if (btn) {
                clearCashUpDayHighlights();
                btn.classList.remove('bg-white', 'text-teal-800', 'hover:bg-teal-50');
                btn.classList.add('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
            }
        } else if (startYmd && endYmd) {
            highlightCashUpDayButtonsInRange(startYmd, endYmd);
        }
        updateCashUpSingleDayHint();
    }

    function clearCashUpDayHighlights() {
        document.querySelectorAll('.cashup-day-btn').forEach(function (el) {
            el.classList.remove('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
            el.classList.add('bg-white', 'text-teal-800', 'hover:bg-teal-50');
        });
    }

    function setCashUpSingleDay(ymd, btn) {
        document.getElementById('cashup_start_date').value = ymd;
        document.getElementById('cashup_end_date').value = ymd;
        document.getElementById('cashup_start_hour').value = '0';
        document.getElementById('cashup_end_hour').value = '23';
        document.querySelectorAll('.cashup-quick-period').forEach(function (el) {
            el.classList.remove('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
            el.classList.add('bg-white', 'text-teal-800', 'hover:bg-teal-50');
        });
        clearCashUpDayHighlights();
        if (btn) {
            btn.classList.remove('bg-white', 'text-teal-800', 'hover:bg-teal-50');
            btn.classList.add('bg-teal-600', 'text-white', 'border-teal-600', 'shadow-sm');
        }
        updateCashUpSingleDayHint();
    }

    function highlightCashUpQuickPeriod(period) {
        document.querySelectorAll('.cashup-quick-period').forEach(function (el) {
            const on = el.getAttribute('data-cashup-period') === period;
            el.classList.toggle('bg-teal-600', on);
            el.classList.toggle('text-white', on);
            el.classList.toggle('border-teal-600', on);
            el.classList.toggle('shadow-sm', on);
            el.classList.toggle('bg-white', !on);
            el.classList.toggle('text-teal-800', !on);
            el.classList.toggle('hover:bg-teal-50', !on);
        });
    }

    async function loadCashupActivityCalendar() {
        const monthEl = document.getElementById('cashup_activity_month');
        const container = document.getElementById('cashup_activity_days');
        if (!monthEl || !container) return;
        if (!monthEl.value) {
            const t = new Date();
            monthEl.value = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0');
        }
        const parts = monthEl.value.split('-');
        const y = parts[0];
        const m = parts[1];
        container.innerHTML = '<span class="text-xs text-gray-400">Loading…</span>';
        try {
            const r = await fetch('get_cashup_calendar_dates.php?year=' + encodeURIComponent(y) + '&month=' + encodeURIComponent(parseInt(m, 10)));
            const data = await r.json();
            if (!data.success || !Array.isArray(data.dates)) {
                container.innerHTML = '<span class="text-xs text-gray-500">Could not load days</span>';
                return;
            }
            container.innerHTML = '';
            if (data.dates.length === 0) {
                container.innerHTML = '<span class="text-xs text-gray-500">No activity in this month</span>';
                return;
            }
            data.dates.forEach(function (ymd) {
                const dayNum = parseInt(ymd.split('-')[2], 10);
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'cashup-day-btn w-9 h-9 text-sm font-medium rounded-lg border border-teal-200 bg-white text-teal-800 hover:bg-teal-50';
                btn.textContent = String(dayNum);
                btn.dataset.date = ymd;
                btn.onclick = function () { setCashUpSingleDay(ymd, btn); };
                container.appendChild(btn);
            });
        } catch (e) {
            container.innerHTML = '<span class="text-xs text-red-600">Failed to load calendar</span>';
        }
    }

    // Open the cash up modal
    function openCashUpModal() {
        cashUpCurrentStep = 1;
        cashUpSystemData = null;
        
        // Overnight closing: start defaults to previous day; otherwise today
        if (typeof resetCashUpReportDatePickerToDefault === 'function') {
            resetCashUpReportDatePickerToDefault();
        }
        const endDate = <?= json_encode($cashUpDefaultReportDate ?? $cashUpEndDateDefault, JSON_UNESCAPED_UNICODE) ?>;
        const startDate = endDate;
        highlightCashUpQuickPeriod(startDate === endDate ? 'today' : '');
        const actMonth = document.getElementById('cashup_activity_month');
        if (actMonth) {
            actMonth.value = endDate.slice(0, 7);
        }
        loadCashupActivityCalendar().then(function () {
            const endBtn = document.querySelector('.cashup-day-btn[data-date="' + endDate + '"]');
            if (endBtn && startDate === endDate) {
                setCashUpSingleDay(endDate, endBtn);
                highlightCashUpQuickPeriod('today');
            } else {
                clearCashUpDayHighlights();
            }
        });
        document.getElementById('cashup_cashier').value = 'all';
        document.getElementById('cashup_cash_on_hand').value = '';
        if (typeof cashupResetEftOnHandInput === 'function') cashupResetEftOnHandInput();
        document.getElementById('cashup_tips').value = '';
        document.getElementById('cashup_unpaid_credit').value = '';
        document.getElementById('cashup_credit_returns').value = '';
        document.getElementById('cashup_expenses').value = '';
        
        // Show modal
        document.getElementById('cashUpModal').classList.remove('hidden');
        document.body.classList.add('overflow-hidden');
        
        // Update step display
        updateCashUpStepDisplay();
    }
    
    // Close the cash up modal
    function closeCashUpModal() {
        document.getElementById('cashUpModal').classList.add('hidden');
        document.body.classList.remove('overflow-hidden');
    }
    
    // Populate step 2 summary from system data
    function updateCashUpStep2Summary() {
        if (!cashUpSystemData) return;
        const fmt = (n) => (n ?? 0).toFixed(2);
        const el = (id, v) => { const e = document.getElementById(id); if (e) e.textContent = v; };
        el('step2_credit_unpaid', fmt(cashUpSystemData.unpaid_credit_sales));
        el('step2_credit_returns', fmt(cashUpSystemData.credit_returns));
        el('step2_tips', 'N$ ' + fmt(cashUpSystemData.tips_system));
        el('step2_expenses', 'N$ ' + fmt(cashUpSystemData.expenses));

        const enableCashbackSection = <?php echo (int) $enableCashbackSection; ?>;
        const cashbackSection = document.getElementById('cashback_section');
        if (cashbackSection) {
            cashbackSection.style.display = enableCashbackSection ? 'block' : 'none';
        }
        el('step2_cashback_hubbly', 'N$ ' + fmt(cashUpSystemData.cash_back_hubbly));
        el('step2_cashback_hansa', 'N$ ' + fmt(cashUpSystemData.cash_back_hansa));
        el('step2_cashback_wine', 'N$ ' + fmt(cashUpSystemData.cash_back_wine));
        el('step2_cashback_beerhouse', 'N$ ' + fmt(cashUpSystemData.cash_back_beerhouse));
        el('step2_cashback_customer', 'N$ ' + fmt(cashUpSystemData.cash_back_customer));
        el('step2_damages', 'N$ ' + fmt(cashUpSystemData.damages));
    }
    
    // Update step display
    function updateCashUpStepDisplay() {
        // Hide all steps
        for (let i = 1; i <= cashUpTotalSteps; i++) {
            const stepContent = document.getElementById(`cashup_step_${i}`);
            if (stepContent) stepContent.classList.add('hidden');
        }
        
        // Show current step
        const currentStepContent = document.getElementById(`cashup_step_${cashUpCurrentStep}`);
        if (currentStepContent) currentStepContent.classList.remove('hidden');
        
        // Update step indicators
        for (let i = 1; i <= cashUpTotalSteps; i++) {
            const indicator = document.getElementById(`step_indicator_${i}`);
            if (indicator) {
                if (i < cashUpCurrentStep) {
                    indicator.classList.remove('bg-gray-200', 'text-gray-600', 'bg-teal-400', 'ring-2', 'ring-teal-300');
                    indicator.classList.add('bg-teal-500', 'text-white');
                    indicator.innerHTML = '<i class="fas fa-check"></i>';
                } else if (i === cashUpCurrentStep) {
                    indicator.classList.remove('bg-gray-200', 'text-gray-600', 'bg-teal-500');
                    indicator.classList.add('bg-teal-400', 'text-white', 'ring-2', 'ring-teal-300');
                    indicator.textContent = i;
                } else {
                    indicator.classList.remove('bg-teal-400', 'bg-teal-500', 'text-white', 'ring-2', 'ring-teal-300');
                    indicator.classList.add('bg-gray-200', 'text-gray-600');
                    indicator.textContent = i;
                }
            }
        }
        
        // Update buttons
        document.getElementById('cashup_prev_btn').classList.toggle('invisible', cashUpCurrentStep === 1);
        document.getElementById('cashup_next_btn').classList.toggle('hidden', cashUpCurrentStep === cashUpTotalSteps);
        document.getElementById('cashup_submit_btn').classList.toggle('hidden', cashUpCurrentStep !== cashUpTotalSteps);
    }
    
    /** Opens read-only report with the same figures as the printed receipt (cashup_print_report.php). */
    function openCashUpReceiptReport(snapshot) {
        try {
            const json = JSON.stringify(snapshot);
            const s = btoa(unescape(encodeURIComponent(json)));
            window.open('cashup_print_report.php?s=' + encodeURIComponent(s), '_blank');
        } catch (e) {
            console.error('openCashUpReceiptReport', e);
        }
    }
    
    // Go to next step
    async function cashUpNextStep() {
        // Validate current step
        if (cashUpCurrentStep === 1) {
            const startDate = document.getElementById('cashup_start_date').value;
            const startTime = getCashUpStartTime();
            const endDate = document.getElementById('cashup_end_date').value;
            const endTime = getCashUpEndTime();
            const step1Ready = typeof cashUpStorePickerStep1Ready === 'function'
                ? cashUpStorePickerStep1Ready()
                : (typeof getCashUpSelectedReportDates === 'function' && getCashUpSelectedReportDates().length > 0);
            if (!step1Ready || !startDate || !endDate) {
                showCashUpNotification('Please select at least one business day, or enter a manual date & time range', 'error');
                return;
            }
            const startDt = new Date(startDate + 'T' + startTime);
            const endDt = new Date(endDate + 'T' + endTime);
            if (endDt <= startDt) {
                showCashUpNotification('Ending date & time must be after starting date & time', 'error');
                return;
            }
            
            // Fetch system data for selected date range/cashier
            const cashierId = document.getElementById('cashup_cashier').value;
            const today = new Date().toISOString().split('T')[0];
            
            console.log('[CashUpModal] Fetching data for date range:', {
                start: startDate + ' ' + startTime,
                end: endDate + ' ' + endTime,
                cashier: cashierId,
                isToday: startDate === today && endDate === today
            });
            
            // Inform user if using today's date
            if (startDate === today && endDate === today) {
                console.log('[CashUpModal] Using today\'s date (' + today + '). If you need a different date, go back and change it.');
            }
            try {
                document.getElementById('cashup_loading').classList.remove('hidden');
                const response = await fetch('get_cashup_data.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        start_date: startDate,
                        start_time: startTime,
                        end_date: endDate,
                        end_time: endTime,
                        cashier_id: cashierId,
                        report_business_dates: typeof getCashUpSelectedReportDates === 'function' ? getCashUpSelectedReportDates() : [],
                        include_expected_amounts: true
                    })
                });
                cashUpSystemData = await response.json();
                console.log('[CashUpModal] Received data:', cashUpSystemData);
                document.getElementById('cashup_loading').classList.add('hidden');
                
                if (!cashUpSystemData.success) {
                    showCashUpNotification('Error loading data: ' + (cashUpSystemData.error || 'Unknown error'), 'error');
                    return;
                }
                
                // Pre-fill system values (hidden inputs for step 2 / submit)
                document.getElementById('cashup_tips').value = cashUpSystemData.tips_system?.toFixed(2) || '0.00';
                document.getElementById('cashup_unpaid_credit').value = cashUpSystemData.unpaid_credit_sales?.toFixed(2) ?? '';
                document.getElementById('cashup_credit_returns').value = cashUpSystemData.credit_returns?.toFixed(2) ?? '';
                document.getElementById('cashup_expenses').value = cashUpSystemData.expenses?.toFixed(2) ?? '';
                updateCashUpStep2Summary();
                
                // Manager: show system expected cash / EFT in the modal
                const expCash = parseFloat(cashUpSystemData.cash_sales_expected) || 0;
                const expEft = parseFloat(cashUpSystemData.card_sales_expected) || 0;
                document.getElementById('step4_expected').textContent = 'N$ ' + expCash.toFixed(2);
                document.getElementById('cashup_cash_on_hand').value = '';
                document.getElementById('step4_over_short').textContent = '—';
                document.getElementById('step4_over_short').className = 'text-2xl font-bold text-gray-500';
                document.getElementById('step5_eft_expected').textContent = 'N$ ' + expEft.toFixed(2);
                document.getElementById('cashup_eft_on_hand').value = '';
                document.getElementById('step5_eft_over_short').textContent = '—';
                document.getElementById('step5_eft_over_short').className = 'text-2xl font-bold text-gray-500';
                if (typeof cashUpApplyHideExpectedUi === 'function') {
                    cashUpApplyHideExpectedUi();
                }
                
                // Update date range display across all steps (resolved window when 00:00–23:59)
                const dateRangeText = cashUpBusinessRangeSummary(startDate, endDate, startTime, endTime)
                    || ('Data for: ' + startDate + ' ' + startTime + ' — ' + endDate + ' ' + endTime);
                document.getElementById('cashup_date_range_text').textContent = dateRangeText;
                document.getElementById('cashup_date_range_text_step3').textContent = dateRangeText;
                document.getElementById('cashup_date_range_text_step4').textContent = dateRangeText;
                document.getElementById('cashup_date_range_text_step5').textContent = dateRangeText;
                
            } catch (error) {
                document.getElementById('cashup_loading').classList.add('hidden');
                showCashUpNotification('Error loading data: ' + error.message, 'error');
                return;
            }
        }
        
        if (cashUpCurrentStep === 4) {
            const cashOnHand = document.getElementById('cashup_cash_on_hand').value;
            if (!cashOnHand || isNaN(parseFloat(cashOnHand))) {
                showCashUpNotification('Please enter a valid cash on hand amount', 'error');
                return;
            }
        }
        
        if (cashUpCurrentStep === 5) {
            const eftOnHandVal = document.getElementById('cashup_eft_on_hand').value;
            if (!eftOnHandVal || isNaN(parseFloat(eftOnHandVal))) {
                showCashUpNotification('Please enter a valid EFT on hand amount', 'error');
                return;
            }
            updateCashUpReview();
        }
        
        if (cashUpCurrentStep < cashUpTotalSteps) {
            cashUpCurrentStep++;
            updateCashUpStepDisplay();
        }
    }
    
    // Go to previous step
    function cashUpPrevStep() {
        if (cashUpCurrentStep > 1) {
            cashUpCurrentStep--;
            // Clear cached data when going back to step 1 to force fresh data fetch
            if (cashUpCurrentStep === 1) {
                cashUpSystemData = null;
            }
            updateCashUpStepDisplay();
        }
    }
    
    // Update review summary
    function updateCashUpReview() {
        if (!cashUpSystemData) return;
        
        const cashOnHand = parseFloat(document.getElementById('cashup_cash_on_hand').value) || 0;
        const tips = parseFloat(document.getElementById('cashup_tips').value) || 0;
        const unpaidCredit = parseFloat(document.getElementById('cashup_unpaid_credit').value) || 0;
        const creditReturns = parseFloat(document.getElementById('cashup_credit_returns').value) || 0;
        const expenses = parseFloat(document.getElementById('cashup_expenses').value) || 0;
        
        const expCashReview = parseFloat(cashUpSystemData.cash_sales_expected) || 0;
        const expEftReview = parseFloat(cashUpSystemData.card_sales_expected) || 0;
        const eftOnHand = parseFloat(document.getElementById('cashup_eft_on_hand').value) || 0;
        const cashVar = cashOnHand - expCashReview;
        const eftVar = eftOnHand - expEftReview;
        
        // Update summary display
        const startDate = document.getElementById('cashup_start_date').value;
        const startTime = getCashUpStartTime();
        const endDate = document.getElementById('cashup_end_date').value;
        const endTime = getCashUpEndTime();
        document.getElementById('review_date').textContent = cashUpBusinessRangeSummary(startDate, endDate, startTime, endTime)
            || (startDate + ' ' + startTime + ' — ' + endDate + ' ' + endTime);
        document.getElementById('review_cashier').textContent = document.getElementById('cashup_cashier').selectedOptions[0].text;
        
        document.getElementById('review_cash_expected').textContent = 'N$ ' + expCashReview.toFixed(2);
        document.getElementById('review_cash_on_hand').textContent = 'N$ ' + cashOnHand.toFixed(2);
        document.getElementById('review_over_short').textContent = 'N$ ' + cashVar.toFixed(2);
        document.getElementById('review_over_short').className = 'font-semibold ' + (cashVar > 0 ? 'text-green-600' : (cashVar < 0 ? 'text-red-600' : 'text-gray-700'));
        
        document.getElementById('review_eft_expected').textContent = 'N$ ' + expEftReview.toFixed(2);
        document.getElementById('review_eft_on_hand').textContent = 'N$ ' + eftOnHand.toFixed(2);
        document.getElementById('review_eft_over_short').textContent = 'N$ ' + eftVar.toFixed(2);
        document.getElementById('review_eft_over_short').className = 'font-semibold ' + (eftVar > 0 ? 'text-green-600' : (eftVar < 0 ? 'text-red-600' : 'text-gray-700'));
        
        document.getElementById('review_unpaid_credit').textContent = 'N$ ' + unpaidCredit.toFixed(2);
        document.getElementById('review_credit_returns').textContent = 'N$ ' + creditReturns.toFixed(2);
        document.getElementById('review_open_tabs').textContent = 'N$ ' + (cashUpSystemData.open_tabs_balance || 0).toFixed(2);
        
        document.getElementById('review_expenses').textContent = 'N$ ' + expenses.toFixed(2);
        document.getElementById('review_tips').textContent = 'N$ ' + tips.toFixed(2);
        
        document.getElementById('review_voids').textContent = 'N$ ' + (cashUpSystemData.voids || 0).toFixed(2);
        document.getElementById('review_refunds').textContent = 'N$ ' + (cashUpSystemData.refunds || 0).toFixed(2);
        document.getElementById('review_damages').textContent = 'N$ ' + (Number(cashUpSystemData.damages) || 0).toFixed(2);
        document.getElementById('review_total_sold').textContent = 'N$ ' + (cashUpSystemData.total_items_sold || 0).toFixed(2);
    }
    
    // Submit cash up and print receipt
    async function submitCashUp() {
        if (!cashUpSystemData) {
            showCashUpNotification('No data loaded. Please start over.', 'error');
            return;
        }
        
        const startDate = document.getElementById('cashup_start_date').value;
        const startTime = getCashUpStartTime();
        const endDate = document.getElementById('cashup_end_date').value;
        const endTime = getCashUpEndTime();
        const cashierId = document.getElementById('cashup_cashier').value;
        const cashierName = document.getElementById('cashup_cashier').selectedOptions[0].text;
        const cashOnHand = parseFloat(document.getElementById('cashup_cash_on_hand').value) || 0;
        const tips = parseFloat(document.getElementById('cashup_tips').value) || 0;
        const unpaidCreditSales = parseFloat(document.getElementById('cashup_unpaid_credit').value) || 0;
        const creditReturns = parseFloat(document.getElementById('cashup_credit_returns').value) || 0;
        const expenses = parseFloat(document.getElementById('cashup_expenses').value) || 0;
        
        let cashSalesExpected = parseFloat(cashUpSystemData.cash_sales_expected);
        let cardSalesExpected = parseFloat(cashUpSystemData.card_sales_expected);
        if (Number.isNaN(cashSalesExpected) || Number.isNaN(cardSalesExpected)) {
            try {
                const expResp = await fetch('get_cashup_data.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        start_date: startDate,
                        start_time: startTime,
                        end_date: endDate,
                        end_time: endTime,
                        cashier_id: cashierId,
                        report_business_dates: typeof getCashUpSelectedReportDates === 'function' ? getCashUpSelectedReportDates() : [],
                        include_expected_amounts: true,
                        force_include_expected_amounts: true
                })
            });
            const expData = await expResp.json();
                if (!expData.success) {
                    showCashUpNotification('Could not load expected amounts: ' + (expData.error || 'Unknown error'), 'error');
                    return;
                }
                cashSalesExpected = parseFloat(expData.cash_sales_expected) || 0;
                cardSalesExpected = parseFloat(expData.card_sales_expected) || 0;
            } catch (e) {
                showCashUpNotification('Could not load expected amounts: ' + e.message, 'error');
                return;
            }
        }
        
        const overShort = cashOnHand - cashSalesExpected;
        const eftOnHand = parseFloat(document.getElementById('cashup_eft_on_hand').value) || 0;
        const eftOverShort = eftOnHand - cardSalesExpected;
        const dateRangeLabel = startDate + ' ' + startTime + ' — ' + endDate + ' ' + endTime;
        
        // Prepare receipt data for printing
        const receiptData = {
            is_cashup_master_report: true,
            print_only: true,
            start_date: startDate,
            start_time: startTime,
            end_date: endDate,
            end_time: endTime,
            date_range: dateRangeLabel,
            range_label: dateRangeLabel,
            date: endDate,
            cashier_username: '<?php echo htmlspecialchars($_SESSION['username'] ?? 'Manager'); ?>',
            filter_cashier_id: cashierId,
            filter_cashier_name: cashierName,
            is_individual_cashout: cashierId !== 'all',
            // CASH section
            cash_sales_expected: cashSalesExpected,
            cash_on_hand: cashOnHand,
            over_short: overShort,
            // EFT section
            card_sales_expected: cardSalesExpected,
            eft_on_hand: eftOnHand,
            eft_over_short: eftOverShort,
            // CARD & CREDIT section (unpaid credit & credit returns from user input)
            unpaid_credit_sales: unpaidCreditSales,
            open_tabs_balance: cashUpSystemData.open_tabs_balance || 0,
            unpaid_tabs: cashUpSystemData.unpaid_tabs || 0,
            credit_returns: creditReturns,
            // DEDUCTIONS section (expenses from modal input)
            expenses: expenses,
            tips: tips,
            enable_cashback_section: <?php echo (int) $enableCashbackSection; ?>,
            cash_back_system: Number(cashUpSystemData.cash_back_system) || 0,
            cash_back_hubbly: Number(cashUpSystemData.cash_back_hubbly) || 0,
            cash_back_hansa: Number(cashUpSystemData.cash_back_hansa) || 0,
            cash_back_wine: Number(cashUpSystemData.cash_back_wine) || 0,
            cash_back_beerhouse: Number(cashUpSystemData.cash_back_beerhouse) || 0,
            cash_back_customer: Number(cashUpSystemData.cash_back_customer) || 0,
            // ADJUSTMENTS section
            voids: cashUpSystemData.voids || 0,
            refunds: cashUpSystemData.refunds || 0,
            damages: Number(cashUpSystemData.damages) || 0,
            // TOTAL VALUE OF ITEMS SOLD section
            total_items_sold: cashUpSystemData.total_items_sold || 0
        };
        
        console.log('[CashUpModal] Printing receipt:', receiptData);
        
        // Show loading
        const submitBtn = document.getElementById('cashup_submit_btn');
        const originalText = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i>Printing...';
        
        try {
            // Use sendToPrinter (routes to QZ Tray when enabled) or fallback to direct fetch
            const printFn = (typeof window.sendToPrinter === 'function')
                ? (data) => window.sendToPrinter(data)
                : (data) => fetch('../receipt.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(data) }).then(r => r.json());
            const result = await printFn(receiptData);
            
            console.log('[CashUpModal] Print result:', result);
            
            if (result && result.success) {
                const rangeLabelResolved = cashUpBusinessRangeSummary(startDate, endDate, startTime, endTime)
                    || (startDate + ' ' + startTime + ' — ' + endDate + ' ' + endTime);
                const reportSnapshot = {
                    start_date: startDate,
                    start_time: startTime,
                    end_date: endDate,
                    end_time: endTime,
                    range_label: rangeLabelResolved,
                    filter_cashier_name: cashierName,
                    cashier_username: '<?php echo htmlspecialchars($_SESSION['username'] ?? 'Manager'); ?>',
                    is_individual_cashout: cashierId !== 'all',
                    cash_sales_expected: cashSalesExpected,
                    cash_on_hand: cashOnHand,
                    over_short: overShort,
                    card_sales_expected: cardSalesExpected,
                    eft_on_hand: eftOnHand,
                    eft_over_short: eftOverShort,
                    unpaid_credit_sales: unpaidCreditSales,
                    open_tabs_balance: cashUpSystemData.open_tabs_balance || 0,
                    unpaid_tabs: cashUpSystemData.unpaid_tabs || 0,
                    credit_returns: creditReturns,
                    expenses: expenses,
                    tips: tips,
                    voids: cashUpSystemData.voids || 0,
                    refunds: cashUpSystemData.refunds || 0,
                    damages: Number(cashUpSystemData.damages) || 0,
                    total_items_sold: cashUpSystemData.total_items_sold || 0,
                    total_cash_in: Number(cashUpSystemData.total_cash_in) || 0,
                    total_cash_out: Number(cashUpSystemData.total_cash_out) || 0,
                    total_credit_payments: Number(cashUpSystemData.total_credit_payments) || 0,
                    total_cash_received: Number(cashUpSystemData.total_cash_received) || 0,
                    total_cash_sales: Number(cashUpSystemData.total_cash_sales) || 0,
                    enable_cashback_section: <?php echo (int) $enableCashbackSection; ?>,
                    cash_back_system: Number(cashUpSystemData.cash_back_system) || 0,
                    cash_back_hubbly: Number(cashUpSystemData.cash_back_hubbly) || 0,
                    cash_back_hansa: Number(cashUpSystemData.cash_back_hansa) || 0,
                    cash_back_wine: Number(cashUpSystemData.cash_back_wine) || 0,
                    cash_back_beerhouse: Number(cashUpSystemData.cash_back_beerhouse) || 0,
                    cash_back_customer: Number(cashUpSystemData.cash_back_customer) || 0,
                    tips_system: Number(cashUpSystemData.tips_system) || 0
                };
                // Save to database after successful print
                const saveData = {
                    start_date: startDate,
                    start_time: startTime,
                    end_date: endDate,
                    end_time: endTime,
                    date: endDate,
                    cashier_id: cashierId,
                    cashier_name: cashierName,
                    cash_sales_expected: cashSalesExpected,
                    cash_on_hand: cashOnHand,
                    over_short: overShort,
                    card_sales_expected: cardSalesExpected,
                    eft_on_hand: eftOnHand,
                    eft_over_short: eftOverShort,
                    unpaid_credit_sales: unpaidCreditSales,
                    open_tabs_balance: cashUpSystemData.open_tabs_balance || 0,
                    unpaid_tabs: cashUpSystemData.unpaid_tabs || 0,
                    credit_returns: creditReturns,
                    expenses: expenses,
                    cash_back: Number(cashUpSystemData.cash_back_system) || 0,
                    tips: tips,
                    hubbly: Number(cashUpSystemData.cash_back_hubbly) || 0,
                    beerhouse: Number(cashUpSystemData.cash_back_beerhouse) || 0,
                    voids: cashUpSystemData.voids || 0,
                    refunds: cashUpSystemData.refunds || 0,
                    total_items_sold: cashUpSystemData.total_items_sold || 0,
                    receipt_snapshot: reportSnapshot
                };
                
                try {
                    const saveResponse = await fetch('save_cashup.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(saveData)
                    });
                    const saveResult = await saveResponse.json();
                    console.log('[CashUpModal] Save result:', saveResult);
                    
                    if (saveResult.success) {
                        showCashUpNotification('Cash-up printed and saved successfully!', 'success');
                    } else {
                        showCashUpNotification('Printed but failed to save: ' + (saveResult.error || 'Unknown error'), 'error');
                    }
                } catch (saveError) {
                    console.error('[CashUpModal] Save error:', saveError);
                    showCashUpNotification('Printed but failed to save to database', 'error');
                }
                
                setTimeout(() => {
                    closeCashUpModal();
                    window.location.href = 'cashups.php';
                }, 1500);
            } else {
                showCashUpNotification('Print failed: ' + (result?.message || result?.error || 'Unknown error'), 'error');
            }
        } catch (error) {
            console.error('[CashUpModal] Print error:', error);
            showCashUpNotification('Print error: ' + error.message, 'error');
        } finally {
            submitBtn.disabled = false;
            submitBtn.innerHTML = originalText;
        }
    }
    
    // Show notification
    function showCashUpNotification(message, type) {
        const notification = document.createElement('div');
        notification.className = `fixed top-4 right-4 px-6 py-4 rounded-xl shadow-2xl z-[10001] transform transition-all duration-300 ${type === 'success' ? 'bg-teal-500 text-white' : 'bg-red-500 text-white'}`;
        notification.innerHTML = `
            <div class="flex items-center gap-3">
                <i class="fas ${type === 'success' ? 'fa-check-circle' : 'fa-exclamation-circle'} text-xl"></i>
                <span class="font-medium">${message}</span>
            </div>
        `;
        document.body.appendChild(notification);
        
        setTimeout(() => {
            notification.classList.add('opacity-0', 'translate-y-[-10px]');
            setTimeout(() => notification.remove(), 300);
        }, 3000);
    }
    
    function formatCashUpVarianceEl(display, variance, zeroClass) {
        if (!display) return;
        zeroClass = zeroClass || 'text-teal-700';
        display.textContent = 'N$ ' + variance.toFixed(2);
        display.className = 'text-2xl font-bold ' + (variance > 0 ? 'text-green-600' : (variance < 0 ? 'text-red-600' : zeroClass));
    }
    
    // Calculate over/short in real-time (manager modal includes expected amounts)
    document.addEventListener('DOMContentLoaded', function() {
        const cashOnHandInput = document.getElementById('cashup_cash_on_hand');
        if (cashOnHandInput) {
            cashOnHandInput.addEventListener('input', function() {
                const display = document.getElementById('step4_over_short');
                if (!cashUpSystemData || !display) return;
                const exp = parseFloat(cashUpSystemData.cash_sales_expected);
                if (Number.isNaN(exp)) {
                    display.textContent = '—';
                    display.className = 'text-2xl font-bold text-gray-500';
                    return;
                }
                const raw = cashOnHandInput.value.trim();
                if (raw === '') {
                    display.textContent = '—';
                    display.className = 'text-2xl font-bold text-gray-500';
                    return;
                }
                const onHand = parseFloat(raw) || 0;
                formatCashUpVarianceEl(display, onHand - exp, 'text-teal-700');
            });
        }

        const eftOnHandInput = document.getElementById('cashup_eft_on_hand');
        if (eftOnHandInput) {
            eftOnHandInput.addEventListener('input', function() {
                const display = document.getElementById('step5_eft_over_short');
                if (!cashUpSystemData || !display) return;
                const exp = parseFloat(cashUpSystemData.card_sales_expected);
                if (Number.isNaN(exp)) {
                    display.textContent = '—';
                    display.className = 'text-2xl font-bold text-gray-500';
                    return;
                }
                const raw = eftOnHandInput.value.trim();
                if (raw === '') {
                    display.textContent = '—';
                    display.className = 'text-2xl font-bold text-gray-500';
                    return;
                }
                formatCashUpVarianceEl(display, (parseFloat(raw) || 0) - exp, 'text-blue-700');
            });
        }
        
        const cashupMonth = document.getElementById('cashup_activity_month');
        if (cashupMonth) {
            cashupMonth.addEventListener('change', function () {
                loadCashupActivityCalendar();
            });
        }
        
        const cashupStartDateEl = document.getElementById('cashup_start_date');
        const cashupEndDateEl = document.getElementById('cashup_end_date');
        if (cashupStartDateEl) {
            cashupStartDateEl.addEventListener('change', cashUpOnManualDateInputChange);
        }
        if (cashupEndDateEl) {
            cashupEndDateEl.addEventListener('change', cashUpOnManualDateInputChange);
        }
    });
</script>

<!-- Cash Up Multi-Step Modal -->
<div id="cashUpModal" class="hidden fixed inset-0 z-[10000] overflow-y-auto">
    <!-- Backdrop -->
    <div class="fixed inset-0 bg-black/60 backdrop-blur-sm transition-opacity" onclick="closeCashUpModal()"></div>
    
    <!-- Modal Content -->
    <div class="flex min-h-full items-center justify-center p-4">
        <div class="relative w-full max-w-2xl bg-white rounded-2xl shadow-2xl transform transition-all">
            <!-- Header -->
            <div class="bg-gradient-to-r from-teal-600 to-teal-500 rounded-t-2xl px-4 py-2.5">
                <div class="flex items-center justify-between gap-3">
                    <div class="flex items-center gap-2 min-w-0">
                        <div class="p-1.5 bg-white/20 rounded-lg shrink-0">
                            <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                            </svg>
                        </div>
                        <h2 class="text-base font-semibold text-white truncate">Cash Up</h2>
                    </div>
                    <div class="flex items-center gap-1.5 shrink-0">
                        <div id="step_indicator_1" class="w-6 h-6 rounded-full bg-teal-400 text-white flex items-center justify-center text-xs font-semibold ring-2 ring-teal-300">1</div>
                        <div class="w-3 h-0.5 bg-white/30 rounded"></div>
                        <div id="step_indicator_2" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-xs font-semibold">2</div>
                        <div class="w-3 h-0.5 bg-white/30 rounded"></div>
                        <div id="step_indicator_3" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-xs font-semibold">3</div>
                        <div class="w-3 h-0.5 bg-white/30 rounded"></div>
                        <div id="step_indicator_4" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-xs font-semibold">4</div>
                        <div class="w-3 h-0.5 bg-white/30 rounded"></div>
                        <div id="step_indicator_5" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-xs font-semibold">5</div>
                        <div class="w-3 h-0.5 bg-white/30 rounded"></div>
                        <div id="step_indicator_6" class="w-6 h-6 rounded-full bg-gray-200 text-gray-600 flex items-center justify-center text-xs font-semibold">6</div>
                        <button onclick="closeCashUpModal()" class="ml-1 p-1.5 hover:bg-white/20 rounded-lg transition-colors" title="Close">
                            <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>
                </div>
            </div>
            
            <!-- Loading Overlay -->
            <div id="cashup_loading" class="hidden absolute inset-0 bg-white/80 rounded-2xl flex items-center justify-center z-10">
                <div class="text-center">
                    <div class="w-12 h-12 border-4 border-teal-500 border-t-transparent rounded-full animate-spin mx-auto mb-3"></div>
                    <p class="text-gray-600 font-medium">Loading data...</p>
                </div>
            </div>
            
            <!-- Body -->
            <div class="p-6">
                <!-- Step 1: Select Date Range & Cashier -->
                <div id="cashup_step_1">
                    <h3 class="text-lg font-semibold text-teal-700 mb-4">Select Business Day &amp; Staff Member</h3>
                    <div id="cashup_range_warning" class="hidden mb-3 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"></div>
                    <?php include __DIR__ . '/../includes/cashup_step1_business_day_picker.php'; ?>
                    <div class="cashup-legacy-manual-range hidden" aria-hidden="true">
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-2">Quick select</label>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="cashup-quick-period px-3 py-1.5 text-xs font-medium rounded-lg border border-teal-200 bg-teal-600 text-white border-teal-600 shadow-sm" data-cashup-period="today" onclick="setCashUpQuickPeriod('today', this)">Today</button>
                            <button type="button" class="cashup-quick-period px-3 py-1.5 text-xs font-medium rounded-lg border border-teal-200 bg-white text-teal-800 hover:bg-teal-50" data-cashup-period="yesterday" onclick="setCashUpQuickPeriod('yesterday', this)">Yesterday</button>
                            <button type="button" class="cashup-quick-period px-3 py-1.5 text-xs font-medium rounded-lg border border-teal-200 bg-white text-teal-800 hover:bg-teal-50" data-cashup-period="week" onclick="setCashUpQuickPeriod('week', this)">This week</button>
                            <button type="button" class="cashup-quick-period px-3 py-1.5 text-xs font-medium rounded-lg border border-teal-200 bg-white text-teal-800 hover:bg-teal-50" data-cashup-period="last_week" onclick="setCashUpQuickPeriod('last_week', this)">Last week</button>
                            <button type="button" class="cashup-quick-period px-3 py-1.5 text-xs font-medium rounded-lg border border-teal-200 bg-white text-teal-800 hover:bg-teal-50" data-cashup-period="month" onclick="setCashUpQuickPeriod('month', this)">This month</button>
                            <button type="button" class="cashup-quick-period px-3 py-1.5 text-xs font-medium rounded-lg border border-teal-200 bg-white text-teal-800 hover:bg-teal-50" data-cashup-period="year" onclick="setCashUpQuickPeriod('year', this)">This year</button>
                        </div>
                    </div>
                    <div class="mb-4 p-4 bg-gray-50 border border-gray-200 rounded-xl">
                        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                            <label class="text-sm font-medium text-gray-800">Select Date</label>
                            <input type="month" id="cashup_activity_month" value="<?php echo htmlspecialchars(date('Y-m')); ?>" class="text-sm border border-gray-300 rounded-lg px-2 py-1.5 bg-white text-gray-800 focus:ring-2 focus:ring-teal-500 focus:border-teal-500" title="Choose month">
                        </div>
                        <div id="cashup_activity_days" class="flex flex-wrap gap-2 min-h-[2.25rem] items-center"></div>
                    </div>
                    <div class="space-y-4">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Starting Date & Hour (24h)</label>
                                <div class="flex gap-2 items-center">
                                    <input type="date" id="cashup_start_date" class="flex-1 min-w-0 px-3 py-3 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 transition-all bg-teal-50 hover:bg-teal-100" value="<?php echo htmlspecialchars($cashUpStartDateDefault, ENT_QUOTES, 'UTF-8'); ?>">
                                    <select id="cashup_start_hour" class="w-[4.75rem] shrink-0 px-2 py-3 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 bg-teal-50 hover:bg-teal-100 text-center font-medium text-sm" title="Start hour (minutes :00)"><?php for ($h = 0; $h < 24; $h++) { echo '<option value="'.$h.'"'.($h===0?' selected':'').'>'.str_pad($h,2,'0',STR_PAD_LEFT).':00</option>'; } ?></select>
                                </div>
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Ending Date & Hour (24h)</label>
                                <div class="flex gap-2 items-center">
                                    <input type="date" id="cashup_end_date" class="flex-1 min-w-0 px-3 py-3 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 transition-all bg-teal-50 hover:bg-teal-100" value="<?php echo htmlspecialchars($cashUpEndDateDefault, ENT_QUOTES, 'UTF-8'); ?>">
                                    <select id="cashup_end_hour" class="w-[4.75rem] shrink-0 px-2 py-3 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 bg-teal-50 hover:bg-teal-100 text-center font-medium text-sm" title="End hour (includes :59)"><?php for ($h = 0; $h < 24; $h++) { echo '<option value="'.$h.'"'.($h===23?' selected':'').'>'.str_pad($h,2,'0',STR_PAD_LEFT).':59</option>'; } ?></select>
                                </div>
                            </div>
                        </div>
                        <p id="cashup_single_day_hint" class="hidden text-xs text-teal-800 bg-teal-50 border border-teal-100 rounded-lg px-3 py-2 -mt-1 mb-1">
                            <strong>One day selected:</strong> start and end show the same date on purpose (e.g. Yesterday = 21 Sep on both fields, full day 00:00–23:59).
                        </p>
                        <p class="text-xs text-gray-500 -mt-2 mb-1">Selecting dates uses full days (00:00–23:59); totals follow your business closing time (<strong><?php echo htmlspecialchars($cashUpClosingHmJs, ENT_QUOTES, 'UTF-8'); ?></strong>) the same way as cash reports.</p>
                        </div>
                        </div>
                        <div class="mt-4">
                            <label for="cashup_cashier" class="block text-sm font-medium text-gray-700 mb-2">Staff Member (Optional)</label>
                            <select id="cashup_cashier" class="w-full px-4 py-3 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 transition-all bg-teal-50 hover:bg-teal-100">
                                <option value="all">All Staff</option>
                                <?php foreach ($allCashUpEmployees as $employee): ?>
                                <option value="<?php echo htmlspecialchars($employee['username']); ?>">
                                    <?php echo htmlspecialchars($employee['username']); ?> (<?php echo ucfirst($employee['role']); ?>)
                                </option>
                                <?php endforeach; ?>
                            </select>
                            <p class="text-sm text-gray-500 mt-2">Select a specific staff member or "All Staff" for combined totals</p>
                        </div>
                    </div>
                </div>
                
                <!-- Step 2: Summary (read-only) -->
                <div id="cashup_step_2" class="hidden">
                    <div class="bg-teal-50 border border-teal-200 rounded-lg px-4 py-2 mb-4 hidden" id="cashup_date_range_display">
                        <p class="text-sm text-teal-800" id="cashup_date_range_display">
                            <i class="fas fa-calendar-alt mr-2"></i>
                            <span id="cashup_date_range_text"></span>
                        </p>
                    </div>
                    <h3 class="text-lg font-semibold text-teal-700 mb-4">Summary</h3>
                    <!-- Hidden inputs for submit (pre-filled from loaded data) -->
                    <input type="hidden" id="cashup_tips" value="0">
                    <input type="hidden" id="cashup_unpaid_credit" value="0">
                    <input type="hidden" id="cashup_credit_returns" value="0">
                    <div class="space-y-6 font-mono text-sm">
                        <div class="border border-gray-200 rounded-lg overflow-hidden">
                            <div class="bg-gray-100 px-4 py-2 border-b border-gray-200">
                                
                                <span class="font-semibold text-gray-800">Credit</span><br>
                                
                            </div>
                            <div class="px-4 py-3 space-y-1.5 bg-white">
                                <div class="flex justify-between"><span class="text-gray-700">- Credit (Unpaid) (N$)</span><span id="step2_credit_unpaid" class="font-medium text-right">0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-700">- Credit Return (Payments) (N$)</span><span id="step2_credit_returns" class="font-medium text-right">0.00</span></div>
                            </div>
                        </div>
                        <div class="border border-gray-200 rounded-lg overflow-hidden">
                            <div class="px-4 py-3 bg-white">
                                <div class="flex justify-between items-center">
                                    <span class="text-gray-700 font-medium">Tips</span>
                                    <span id="step2_tips" class="font-medium text-right">N$ 0.00</span>
                                </div>
                            </div>
                        </div>
                        <div class="border border-gray-200 rounded-lg overflow-hidden">
                            <div class="px-4 py-3 bg-white">
                                <div class="flex justify-between items-center">
                                    <span class="text-gray-700 font-medium">Expenses</span>
                                    <span id="step2_expenses" class="font-medium text-right">N$ 0.00</span>
                                </div>
                            </div>
                        </div>
                        <div class="border border-gray-200 rounded-lg overflow-hidden" id="cashback_section">
                            <div class="bg-gray-100 px-4 py-2 border-b border-gray-200"><span class="font-semibold text-gray-800">Cash Back</span></div>
                            <div class="px-4 py-3 space-y-1.5 bg-white">
                                <div class="flex justify-between"><span class="text-gray-700">- Hubbly (N$)</span><span id="step2_cashback_hubbly" class="font-medium text-right">0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-700">- Hansa (N$)</span><span id="step2_cashback_hansa" class="font-medium text-right">0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-700">- Wine (N$)</span><span id="step2_cashback_wine" class="font-medium text-right">0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-700">- Beerhouse (N$)</span><span id="step2_cashback_beerhouse" class="font-medium text-right">0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-700">- Customer (N$)</span><span id="step2_cashback_customer" class="font-medium text-right">0.00</span></div>
                            </div>
                        </div>
                        <div class="border border-gray-200 rounded-lg overflow-hidden">
                            <div class="px-4 py-3 bg-white">
                                <div class="flex justify-between items-center">
                                    <span class="text-gray-700 font-medium">Damages</span>
                                    <span id="step2_damages" class="font-medium text-right">N$ 0.00</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Step 3: Expenses -->
                <div id="cashup_step_3" class="hidden">
                    <div class="bg-teal-50 border border-teal-200 rounded-lg px-4 py-2 mb-4">
                        <p class="text-sm text-teal-800" id="cashup_date_range_display_step3">
                            <i class="fas fa-calendar-alt mr-2"></i>
                            <span id="cashup_date_range_text_step3"></span>
                        </p>
                    </div>
                    <h3 class="text-lg font-semibold text-teal-700 mb-4">Expenses</h3>
                    <div class="bg-red-50 rounded-xl p-5">
                        <p class="text-sm text-gray-600 mb-4">Enter total expenses (cash-outs) for this period. System value is pre-filled when data is loaded; you can adjust from your count.</p>
                        <div>
                            <label for="cashup_expenses" class="block text-sm font-medium text-gray-700 mb-2">Total Expenses (N$)</label>
                            <div class="relative">
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-500 font-medium">N$</span>
                                <input type="number" id="cashup_expenses" step="0.01" min="0" placeholder="0.00" class="w-full pl-12 pr-4 py-4 border-2 border-red-200 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 text-xl font-semibold text-right transition-all bg-white">
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Step 4: Enter Cash On Hand -->
                <div id="cashup_step_4" class="hidden">
                    <div class="bg-teal-50 border border-teal-200 rounded-lg px-4 py-2 mb-4">
                        <p class="text-sm text-teal-800" id="cashup_date_range_display_step4">
                            <i class="fas fa-calendar-alt mr-2"></i>
                            <span id="cashup_date_range_text_step4"></span>
                        </p>
                    </div>
                    <h3 class="text-lg font-semibold text-teal-700 mb-4">Enter Cash On Hand</h3>
                    <div class="bg-gradient-to-br from-teal-50 to-cyan-50 rounded-xl p-5 mb-5">
                            <div class="flex justify-between items-center mb-3 cashup-hide-when-expected-hidden">
                                <span class="text-gray-600 font-medium">Cash Sales (Expected)</span>
                                <span id="step4_expected" class="text-xl font-bold text-teal-700">N$ 0.00</span>
                            </div>
                        <div class="border-t border-teal-200 pt-3">
                            <label for="cashup_cash_on_hand" class="block text-sm font-medium text-gray-700 mb-2">Actual Cash On Hand</label>
                            <div class="relative">
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-500 font-medium">N$</span>
                                <input type="number" id="cashup_cash_on_hand" step="0.01" min="0" placeholder="0.00" class="w-full pl-12 pr-4 py-4 border-2 border-teal-300 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 text-xl font-semibold text-right transition-all">
                            </div>
                        </div>
                        <div class="flex justify-between items-center mt-4 pt-3 border-t border-teal-200 cashup-hide-when-expected-hidden">
                            <span class="text-gray-600 font-medium">Over / Short</span>
                            <span id="step4_over_short" class="text-2xl font-bold text-teal-700">N$ 0.00</span>
                        </div>
                    </div>
                </div>
                
                <!-- Step 5: Enter EFT On Hand -->
                <div id="cashup_step_5" class="hidden">
                    <div class="bg-teal-50 border border-teal-200 rounded-lg px-4 py-2 mb-4">
                        <p class="text-sm text-teal-800" id="cashup_date_range_display_step5">
                            <i class="fas fa-calendar-alt mr-2"></i>
                            <span id="cashup_date_range_text_step5"></span>
                        </p>
                    </div>
                    <h3 class="text-lg font-semibold text-teal-700 mb-4">Enter EFT On Hand</h3>
                    <div class="bg-gradient-to-br from-blue-50 to-indigo-50 rounded-xl p-5 mb-5">
                            <div class="flex justify-between items-center mb-3 cashup-hide-when-expected-hidden">
                                <span class="text-gray-600 font-medium">EFT Sales (Expected)</span>
                                <span id="step5_eft_expected" class="text-xl font-bold text-blue-700">N$ 0.00</span>
                            </div>
                        <div class="border-t border-blue-200 pt-3">
                            <label for="cashup_eft_on_hand" class="block text-sm font-medium text-gray-700 mb-2">EFT On Hand</label>
                            <div class="relative">
                                <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-500 font-medium">N$</span>
                                <input type="number" id="cashup_eft_on_hand" step="0.01" min="0" placeholder="0.00" class="w-full pl-12 pr-4 py-4 border-2 border-blue-300 rounded-xl focus:ring-2 focus:ring-blue-200 focus:border-blue-500 text-xl font-semibold text-right transition-all">
                            </div>
                        </div>
                        <div class="flex justify-between items-center mt-4 pt-3 border-t border-blue-200 cashup-hide-when-expected-hidden">
                            <span class="text-gray-600 font-medium">Over / Short</span>
                            <span id="step5_eft_over_short" class="text-2xl font-bold text-blue-700">N$ 0.00</span>
                        </div>
                    </div>
                </div>
                
                <!-- Step 6: Review & Print -->
                <div id="cashup_step_6" class="hidden">
                    <h3 class="text-lg font-semibold text-teal-700 mb-4">Review & Print Receipt</h3>
                    
                    <div class="bg-gray-50 rounded-xl p-4 mb-4">
                        <div class="flex justify-between text-sm mb-2">
                            <span class="text-gray-600">Date:</span>
                            <span id="review_date" class="font-semibold">-</span>
                        </div>
                        <div class="flex justify-between text-sm">
                            <span class="text-gray-600">Staff:</span>
                            <span id="review_cashier" class="font-semibold">-</span>
                        </div>
                    </div>
                    
                    <div class="space-y-3 max-h-64 overflow-y-auto pr-2">
                        <!-- CASH Section -->
                        <div class="border-l-4 border-teal-500 pl-3">
                            <h4 class="font-semibold text-gray-700 text-sm mb-2">CASH</h4>
                            <div class="space-y-1 text-sm">
                                    <div class="flex justify-between cashup-hide-when-expected-hidden"><span class="text-gray-600">Expected:</span><span id="review_cash_expected" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">On Hand:</span><span id="review_cash_on_hand" class="font-medium">N$ 0.00</span></div>
                                    <div class="flex justify-between cashup-hide-when-expected-hidden"><span class="text-gray-600">Over/Short:</span><span id="review_over_short" class="font-semibold">N$ 0.00</span></div>
                            </div>
                        </div>
                        
                        <!-- EFT Section -->
                        <div class="border-l-4 border-blue-500 pl-3">
                            <h4 class="font-semibold text-gray-700 text-sm mb-2">EFT</h4>
                            <div class="space-y-1 text-sm">
                                    <div class="flex justify-between cashup-hide-when-expected-hidden"><span class="text-gray-600">Expected:</span><span id="review_eft_expected" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">On Hand:</span><span id="review_eft_on_hand" class="font-medium">N$ 0.00</span></div>
                                    <div class="flex justify-between cashup-hide-when-expected-hidden"><span class="text-gray-600">Over/Short:</span><span id="review_eft_over_short" class="font-semibold">N$ 0.00</span></div>
                            </div>
                        </div>
                        
                        <!-- CARD & CREDIT Section -->
                        <div class="border-l-4 border-indigo-500 pl-3">
                            <h4 class="font-semibold text-gray-700 text-sm mb-2">CREDIT</h4>
                            <div class="space-y-1 text-sm">
                                <div class="flex justify-between"><span class="text-gray-600">Unpaid Credit Sales:</span><span id="review_unpaid_credit" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">Credit Returns:</span><span id="review_credit_returns" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">Open Tabs:</span><span id="review_open_tabs" class="font-medium">N$ 0.00</span></div>
                            </div>
                        </div>
                        
                        <!-- DEDUCTIONS Section -->
                        <div class="border-l-4 border-red-500 pl-3">
                            <h4 class="font-semibold text-gray-700 text-sm mb-2">DEDUCTIONS</h4>
                            <div class="space-y-1 text-sm">
                                <div class="flex justify-between"><span class="text-gray-600">Expenses:</span><span id="review_expenses" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">Tips:</span><span id="review_tips" class="font-medium">N$ 0.00</span></div>
                            </div>
                        </div>
                        
                        <!-- ADJUSTMENTS Section -->
                        <div class="border-l-4 border-orange-500 pl-3">
                            <h4 class="font-semibold text-gray-700 text-sm mb-2">ADJUSTMENTS</h4>
                            <div class="space-y-1 text-sm">
                                <div class="flex justify-between"><span class="text-gray-600">Voids:</span><span id="review_voids" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">Refunds:</span><span id="review_refunds" class="font-medium">N$ 0.00</span></div>
                                <div class="flex justify-between"><span class="text-gray-600">Damages:</span><span id="review_damages" class="font-medium">N$ 0.00</span></div>
                            </div>
                        </div>
                        
                        <!-- TOTAL Section -->
                        <div class="border-l-4 border-teal-700 pl-3 bg-teal-50 rounded-r-lg py-2">
                            <div class="flex justify-between text-sm">
                                <span class="font-semibold text-teal-700">Total Items Sold:</span>
                                <span id="review_total_sold" class="font-bold text-teal-700">N$ 0.00</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- Footer -->
            <div class="px-6 py-4 bg-gray-50 rounded-b-2xl flex justify-between">
                <button id="cashup_prev_btn" onclick="cashUpPrevStep()" class="invisible px-5 py-2.5 text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-100 transition-colors font-medium flex items-center gap-2">
                    <i class="fas fa-arrow-left"></i> Previous
                </button>
                <div class="flex gap-3">
                    <button onclick="closeCashUpModal()" class="px-5 py-2.5 text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-100 transition-colors font-medium">
                        Cancel
                    </button>
                    <button id="cashup_next_btn" onclick="cashUpNextStep()" class="px-6 py-2.5 bg-teal-600 text-white rounded-xl hover:bg-teal-700 transition-colors font-medium flex items-center gap-2">
                        Next <i class="fas fa-arrow-right"></i>
                    </button>
                    <button id="cashup_submit_btn" onclick="submitCashUp()" class="hidden px-6 py-2.5 bg-teal-600 text-white rounded-xl hover:bg-teal-700 transition-colors font-medium flex items-center gap-2">
                        <i class="fas fa-print"></i> Print Receipt
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include __DIR__ . '/../includes/cashup_hide_expected_ui_script.php'; ?>

