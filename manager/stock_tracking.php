<?php
// ... existing activation check code from inventory.php ...
session_start();

// Set timezone to Central Africa Time (CAT)
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    // Redirect to login page if not logged in
    header("Location: ../");
    exit();
}

// Database connection
$db = new PDO('sqlite:../pos.db');
require_once __DIR__ . '/../ensure_stock_changes_username.php';
require_once __DIR__ . '/../includes/stock_movement_report_lib.php';
require_once __DIR__ . '/../includes/product_display_settings_helper.php';
ensureStockChangesUsernameColumn($db);
backfillStockChangesUsernames($db);
stockMovementEnsureSalesLogged(
    $db,
    date('Y-m-d 00:00:00', strtotime('-120 days')),
    date('Y-m-d 23:59:59')
);

// Pagination setup
$perPageParam = isset($_GET['per_page']) ? $_GET['per_page'] : '25';
$viewAll = ($perPageParam === 'all');
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;

// Search functionality
$search = isset($_GET['search']) ? $_GET['search'] : '';
$searchCondition = $search ? "AND (p.name LIKE :search OR sc.action LIKE :search OR IFNULL(sc.username, '') LIKE :search)" : "";

$stockTrackingDefaultView = stockTrackingDefaultViewFromSettings($db);
$viewMode = stockTrackingNormalizeViewMode($_GET['view'] ?? null, $stockTrackingDefaultView);
$columnFilters = stockTrackingParseColumnFilters($_GET);
$columnCondition = $columnFilters['sql'];
$columnBinds = $columnFilters['binds'];
$filterValues = $columnFilters['values'];
$sortCol = stockTrackingNormalizeSort($_GET['sort'] ?? null);
$sortDir = stockTrackingNormalizeSortDir($_GET['dir'] ?? null);
$orderClause = stockTrackingOrderClause($viewMode, $sortCol, $sortDir);
$filterOptions = stockTrackingFilterOptions($db);

// Date filter for receiving report
$receivingDate = isset($_GET['receiving_date']) ? $_GET['receiving_date'] : '';
$dateCondition = '';
if ($receivingDate) {
    $dateCondition = "AND date(datetime(sc.changed_at)) = :receiving_date";
}

// Get all dates that have stock receiving (Restock) data
$receivingDatesQuery = $db->prepare("
    SELECT DISTINCT date(datetime(changed_at)) as receiving_date
    FROM stock_changes
    WHERE action = 'Restock'
    ORDER BY receiving_date DESC
");
$receivingDatesQuery->execute();
$receivingDates = $receivingDatesQuery->fetchAll(PDO::FETCH_COLUMN);

// Categories for optional inventory PDF filter
$categoriesStmt = $db->query("SELECT DISTINCT category FROM products WHERE category IS NOT NULL AND category != '' ORDER BY category");
$productCategories = $categoriesStmt->fetchAll(PDO::FETCH_COLUMN);

$todayDate = date('Y-m-d');

$totalRecords = stockTrackingCountForView($db, $searchCondition, $search ?: null, $columnCondition, $columnBinds, $viewMode);

$filterSummary = stockTrackingFilterSummary($db, $searchCondition, $search ?: null, $columnCondition, $columnBinds);
$listSelect = stockTrackingListSelectSql();

if ($viewAll) {
    $rowsPerPage = max(1, $totalRecords);
    $page = 1;
    $totalPages = 1;
    $offset = 0;
} else {
    $rowsPerPage = in_array((int)$perPageParam, [25, 50, 100], true) ? (int)$perPageParam : 25;
    $totalPages = max(1, (int)ceil($totalRecords / $rowsPerPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $rowsPerPage;
}

$limitClause = $viewAll ? '' : "LIMIT $rowsPerPage OFFSET $offset";

// Handle AJAX request for pagination
if (isset($_GET['ajax']) && $_GET['ajax'] === 'true') {
    $stockChanges = stockTrackingFetchRows(
        $db,
        $searchCondition,
        $search ?: null,
        $columnCondition,
        $columnBinds,
        $viewMode,
        $orderClause,
        $limitClause
    );

    $response = [
        'data' => $stockChanges,
        'pagination' => [
            'page' => $page,
            'totalPages' => $totalPages,
            'totalRecords' => $totalRecords,
            'viewAll' => $viewAll,
            'perPage' => $perPageParam,
            'viewMode' => $viewMode,
            'sort' => $sortCol,
            'dir' => $sortDir,
        ],
        'summary' => $filterSummary,
        'filters' => $filterValues,
    ];
    
    header('Content-Type: application/json');
    echo json_encode($response);
    exit;
}

$stockChanges = stockTrackingFetchRows(
    $db,
    $searchCondition,
    $search ?: null,
    $columnCondition,
    $columnBinds,
    $viewMode,
    $orderClause,
    $limitClause
);

// Check if PDF export is requested
if (isset($_GET['export_pdf']) && $_GET['export_pdf'] == 'true') {
    // Include FPDF library
    require('../fpdf/fpdf.php');
    
    // Create new PDF instance
    class StockChangesPDF extends FPDF {
        protected $pageType = 'stock_changes';
        
        function setPageType($type) {
            $this->pageType = $type;
        }
        
        function Header() {
            // Common header for all pages
            $this->SetFont('Arial', 'B', 15);
            
            if ($this->pageType == 'stock_changes') {
                $this->Cell(0, 10, 'Stock Changes Report', 0, 1, 'C');
                $this->SetFont('Arial', '', 12);
                $this->Cell(0, 10, 'Generated on ' . date('Y-m-d H:i:s'), 0, 1, 'C');
                $this->Ln(10);
                
                // Table header for stock changes
                $this->SetFont('Arial', 'B', 9);
                $this->Cell(32, 8, 'Date', 1);
                $this->Cell(40, 8, 'Product', 1);
                $this->Cell(28, 8, 'Cashier', 1);
                $this->Cell(24, 8, 'Action', 1);
                $this->Cell(22, 8, 'Qty Change', 1);
                $this->Cell(18, 8, 'Old Qty', 1);
                $this->Cell(18, 8, 'New Qty', 1);
                $this->Ln();
            } 
            else if ($this->pageType == 'inventory') {
                $title = !empty($GLOBALS['inventory_date_for_pdf']) && $GLOBALS['inventory_date_for_pdf'] !== date('Y-m-d')
                    ? 'Stock Inventory (As of ' . $GLOBALS['inventory_date_for_pdf'] . ')'
                    : 'Current Stock Inventory';
                $this->Cell(0, 10, $title, 0, 1, 'C');
                $this->SetFont('Arial', '', 12);
                $this->Cell(0, 10, 'Stock On Hand', 0, 1, 'C');
                if (!empty($GLOBALS['inventory_categories_for_pdf'])) {
                    $this->Cell(0, 10, 'Categories: ' . implode(', ', $GLOBALS['inventory_categories_for_pdf']), 0, 1, 'C');
                }
                $this->Cell(0, 10, 'Generated on ' . date('Y-m-d H:i:s'), 0, 1, 'C');
                $this->Ln(5);
                
                // Table header for inventory
                $this->SetFont('Arial', 'B', 11);
                $this->Cell(10, 10, 'ID', 1);
                $this->Cell(55, 10, 'Product Name', 1);
                $this->Cell(25, 10, 'Category', 1);
                $this->Cell(18, 10, 'Quantity', 1);
                $this->Cell(20, 10, 'Price', 1);
                $this->Cell(20, 10, 'Cost', 1);
                $this->Cell(18, 10, 'Restock', 1);
                $this->Cell(24, 10, 'Value', 1);
                $this->Ln();
            }
            else if ($this->pageType == 'stock_receiving') {
                $this->Cell(0, 10, 'Stock Receiving Report', 0, 1, 'C');
                $this->SetFont('Arial', '', 12);
                // Display the selected receiving date instead of generation date
                $receivingDate = isset($GLOBALS['receiving_date_for_pdf']) ? $GLOBALS['receiving_date_for_pdf'] : date('Y-m-d');
                $this->Cell(0, 10, 'Receiving Date: ' . $receivingDate, 0, 1, 'C');
                $this->Cell(0, 10, 'Generated on ' . date('Y-m-d H:i:s'), 0, 1, 'C');
                $this->Ln(10);
                
                // Table header for stock receiving (matching receiving.php format)
                $this->SetFont('Arial', 'B', 10);
                $this->Cell(80, 10, 'Product', 1);
                $this->Cell(35, 10, 'Added', 1);
                $this->Cell(35, 10, 'Unit Price', 1);
                $this->Cell(35, 10, 'Value Added', 1);
                $this->Ln();
            }
        }
        
        function Footer() {
            $this->SetY(-15);
            $this->SetFont('Arial', 'I', 8);
            $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
        }
    }
    
    // Determine which report type to generate
    $reportType = isset($_GET['report_type']) ? $_GET['report_type'] : 'stock_changes';
    
    // Initialize PDF
    $pdf = new StockChangesPDF();
    $pdf->AliasNbPages();
    
    if ($reportType == 'stock_changes') {
        $pdf->setPageType('stock_changes');
        $pdf->AddPage();
        $pdf->SetFont('Arial', '', 10);
        
        // Get all stock changes for PDF (without pagination)
        $pdfStmt = $db->prepare("
            SELECT $listSelect
            FROM stock_changes sc
            JOIN products p ON sc.product_id = p.id
            WHERE 1=1 $searchCondition
            ORDER BY sc.changed_at DESC
        ");
        if ($search) $pdfStmt->bindValue(':search', "%$search%");
        $pdfStmt->execute();
        $allStockChanges = stockTrackingEnrichRowUsernames(
            $db,
            stockTrackingEnrichRowBalances($db, $pdfStmt->fetchAll(PDO::FETCH_ASSOC))
        );
        
        // Add data to PDF
        foreach ($allStockChanges as $change) {
            $cashier = stockTrackingFormatUsernameCell($change)['display'];
            if ($cashier === '—') {
                $cashier = '-';
            }
            $pdf->Cell(32, 8, $change['formatted_date'], 1);
            $pdf->Cell(40, 8, substr($change['product_name'], 0, 22), 1);
            $pdf->Cell(28, 8, substr($cashier, 0, 16), 1);
            $pdf->Cell(24, 8, ucfirst($change['action']), 1);
            $qtyChangeText = ($change['quantity_change'] > 0 ? '+' : '') . $change['quantity_change'];
            $pdf->Cell(22, 8, $qtyChangeText, 1);
            $balance = stockTrackingFormatBalanceCell($change);
            $pdf->Cell(18, 8, $balance['old_display'], 1);
            $pdf->Cell(18, 8, $balance['new_display'], 1);
            $pdf->Ln();
        }
        
        // Output PDF
        $fileName = 'Stock_Changes_Report_' . date('Y-m-d') . '.pdf';
        $pdf->Output('D', $fileName);
    }
    else if ($reportType == 'inventory') {
        $selectedCategories = [];
        if (isset($_GET['categories']) && is_array($_GET['categories'])) {
            $selectedCategories = array_values(array_filter(array_map('trim', $_GET['categories'])));
        } elseif (!empty($_GET['category'])) {
            $selectedCategories = [trim($_GET['category'])];
        }
        $selectedCategories = array_values(array_intersect($selectedCategories, $productCategories));
        if (!empty($selectedCategories)) {
            $GLOBALS['inventory_categories_for_pdf'] = $selectedCategories;
        }

        $inventoryDate = isset($_GET['inventory_date']) ? trim($_GET['inventory_date']) : '';
        if ($inventoryDate && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $inventoryDate)) {
            $inventoryDate = '';
        }
        if ($inventoryDate && $inventoryDate > $todayDate) {
            $inventoryDate = '';
        }
        if ($inventoryDate) {
            $GLOBALS['inventory_date_for_pdf'] = $inventoryDate;
        }

        $useHistoricalInventory = ($inventoryDate !== '' && $inventoryDate !== $todayDate);

        $pdf->setPageType('inventory');
        $pdf->AddPage();

        $inventoryParams = [];
        $categoryPlaceholders = '';
        if (!empty($selectedCategories)) {
            $placeholders = [];
            foreach ($selectedCategories as $i => $cat) {
                $key = ':cat' . $i;
                $placeholders[] = $key;
                $inventoryParams[$key] = $cat;
            }
            $categoryPlaceholders = implode(', ', $placeholders);
        }

        if ($useHistoricalInventory) {
            $inventoryParams[':inv_date'] = $inventoryDate;
            $categoryFilterSql = $categoryPlaceholders ? ' AND p.category IN (' . $categoryPlaceholders . ')' : '';
            $inventorySql = "
                SELECT *
                FROM (
                    SELECT
                        p.id,
                        p.name,
                        p.price,
                        p.buying_price,
                        p.restock_level,
                        p.category,
                        COALESCE(
                            (SELECT dss.closing_quantity
                             FROM daily_stock_summary dss
                             WHERE dss.product_id = p.id AND dss.date = :inv_date),
                            (SELECT sc.new_quantity
                             FROM stock_changes sc
                             WHERE sc.product_id = p.id
                               AND date(datetime(sc.changed_at)) <= :inv_date
                             ORDER BY datetime(sc.changed_at) DESC
                             LIMIT 1),
                            0
                        ) AS quantity
                    FROM products p
                    WHERE 1=1 $categoryFilterSql
                ) inv
                WHERE CAST(quantity AS INTEGER) > 0
                ORDER BY category ASC, name ASC
            ";
        } else {
            $categoryFilterSql = $categoryPlaceholders ? ' AND category IN (' . $categoryPlaceholders . ')' : '';
            $inventorySql = "
                SELECT id, name, quantity, price, buying_price, restock_level, category
                FROM products
                WHERE CAST(quantity AS INTEGER) > 0 $categoryFilterSql
                ORDER BY category ASC, name ASC
            ";
        }

        $inventoryStmt = $db->prepare($inventorySql);
        $inventoryStmt->execute($inventoryParams);
        $currentInventory = $inventoryStmt->fetchAll(PDO::FETCH_ASSOC);

        $pdf->SetFont('Arial', '', 9);
        $totalProducts = 0;
        $totalItems = 0;
        $totalValue = 0;

        foreach ($currentInventory as $product) {
            $lineValue = (float)$product['price'] * (int)$product['quantity'];
            $pdf->Cell(10, 8, $product['id'], 1);
            $pdf->Cell(55, 8, $product['name'], 1);
            $pdf->Cell(25, 8, $product['category'] ?? '', 1);
            $pdf->Cell(18, 8, $product['quantity'], 1);
            $pdf->Cell(20, 8, 'N$' . number_format($product['price'], 2), 1);
            $pdf->Cell(20, 8, 'N$' . number_format($product['buying_price'], 2), 1);
            $pdf->Cell(18, 8, $product['restock_level'], 1);
            $pdf->Cell(24, 8, 'N$' . number_format($lineValue, 2), 1);
            $pdf->Ln();

            $totalProducts++;
            $totalItems += (int)$product['quantity'];
            $totalValue += (float)$product['price'] * (int)$product['quantity'];
        }

        $pdf->Ln(5);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(0, 10, 'Inventory Summary', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 11);
        $pdf->Cell(100, 8, 'Total Product Types:', 0, 0, 'L');
        $pdf->Cell(50, 8, $totalProducts, 0, 1, 'L');
        $pdf->Cell(100, 8, 'Total Items in Stock:', 0, 0, 'L');
        $pdf->Cell(50, 8, $totalItems, 0, 1, 'L');
        $pdf->Cell(100, 8, 'Total Inventory Value:', 0, 0, 'L');
        $pdf->Cell(50, 8, 'N$' . number_format($totalValue, 2), 0, 1, 'L');

        $fileSuffix = !empty($selectedCategories)
            ? '_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', implode('-', $selectedCategories))
            : '';
        $dateSuffix = $useHistoricalInventory ? '_' . $inventoryDate : '';
        $fileName = 'Inventory_Report' . $dateSuffix . $fileSuffix . '_' . date('Y-m-d') . '.pdf';
        $pdf->Output('D', $fileName);
    }
    else if ($reportType == 'stock_receiving') {
        // Get receiving date from query parameter
        $receivingDate = isset($_GET['receiving_date']) ? $_GET['receiving_date'] : '';
        
        if (!$receivingDate) {
            die('Please select a date for the stock receiving report.');
        }
        
        // Store receiving date in global variable for PDF header
        $GLOBALS['receiving_date_for_pdf'] = $receivingDate;
        
        $pdf->setPageType('stock_receiving');
        $pdf->AddPage();
        $pdf->SetFont('Arial', '', 9);
        
        // Get all stock changes for the selected date where action is 'Restock'
        $receivingStmt = $db->prepare("
            SELECT 
                sc.*,
                p.name as product_name,
                p.price as product_price
            FROM stock_changes sc
            JOIN products p ON sc.product_id = p.id
            WHERE sc.action = 'Restock'
                AND date(datetime(sc.changed_at)) = :receiving_date
            ORDER BY p.name ASC
        ");
        $receivingStmt->bindValue(':receiving_date', $receivingDate);
        $receivingStmt->execute();
        $receivingItems = $receivingStmt->fetchAll(PDO::FETCH_ASSOC);
        
        $totalItems = 0;
        $totalValue = 0;
        
        // Add data to PDF (matching receiving.php format exactly)
        foreach ($receivingItems as $item) {
            $addedQuantity = $item['quantity_change'];
            $unitPrice = floatval($item['product_price']);
            $valueAdded = $addedQuantity * $unitPrice;
            
            $pdf->Cell(80, 8, $item['product_name'], 1);
            $pdf->Cell(35, 8, '+' . $addedQuantity, 1);
            $pdf->Cell(35, 8, 'N$' . number_format($unitPrice, 2), 1);
            $pdf->Cell(35, 8, 'N$' . number_format($valueAdded, 2), 1);
            $pdf->Ln();
            
            $totalItems += $addedQuantity;
            $totalValue += $valueAdded;
        }
        
        // Add summary section (matching receiving.php format exactly)
        $pdf->Ln(5);
        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(0, 10, 'Receiving Summary', 0, 1, 'L');
        $pdf->SetFont('Arial', '', 11);
        $pdf->Cell(100, 8, 'Total Items Received:', 0, 0, 'L');
        $pdf->Cell(50, 8, $totalItems, 0, 1, 'L');
        $pdf->Cell(100, 8, 'Total Restock Value:', 0, 0, 'L');
        $pdf->Cell(50, 8, 'N$' . number_format($totalValue, 2), 0, 1, 'L');
        
        // Output PDF
        $fileName = 'Stock_Receiving_Report_' . $receivingDate . '.pdf';
        $pdf->Output('D', $fileName);
    }
    
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Stock Tracking</title>
    <link href="../src/output.css" rel="stylesheet">
    <script src="../navigation.js?v=bc2" async></script>
    <script src="../src/howler.min.js"></script>
    <script src="../src/chart.js"></script>
    <meta name="google" content="notranslate">
    <link rel="icon" href="favicon.ico" type="image/png">
    <link rel="stylesheet" href="../src/font-awesome/css/all.min.css">
    <style>
        .stock-page-toolbar {
            background: #fff;
            border: 1px solid #e5e7eb;
            border-radius: 0.75rem;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.04);
            padding: 1rem 1.25rem;
            margin-bottom: 1rem;
        }
        .stock-log-filters {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 0.65rem 0.75rem;
            padding: 0.75rem 1rem;
            background: #f8fafc;
            border-bottom: 1px solid #e5e7eb;
        }
        @media (min-width: 768px) {
            .stock-log-filters {
                grid-template-columns: repeat(3, minmax(0, 1fr));
            }
        }
        @media (min-width: 1024px) {
            .stock-log-filters {
                grid-template-columns: 1.1fr 1.1fr 1fr 0.85fr 0.85fr 1fr;
            }
        }
        .stock-filter-field {
            display: flex;
            flex-direction: column;
            gap: 0.2rem;
            min-width: 0;
        }
        .stock-filter-field label {
            font-size: 0.625rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #64748b;
        }
        .stock-movement-table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: #f1f5f9;
            padding: 0.35rem 0.5rem;
            font-size: 0.65rem;
        }
        .stock-movement-table tbody td {
            padding: 0.3rem 0.5rem;
            font-size: 0.8125rem;
            line-height: 1.2;
            vertical-align: middle;
        }
        .stock-movement-table tbody tr {
            border-left: 3px solid transparent;
        }
        .stock-compact-type {
            display: inline-block;
            font-size: 0.65rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            padding: 0.12rem 0.4rem;
            border-radius: 0.2rem;
            white-space: nowrap;
        }
        .stock-qty-delta {
            font-variant-numeric: tabular-nums;
            font-weight: 700;
            font-size: 0.8125rem;
            min-width: 2rem;
            text-align: center;
        }
        .stock-on-hand-flow {
            font-variant-numeric: tabular-nums;
            font-size: 0.75rem;
            color: #475569;
            white-space: nowrap;
        }
        .stock-on-hand-flow .stk-arrow {
            color: #94a3b8;
            padding: 0 0.15rem;
        }
        .stock-filter-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.5rem 0.75rem;
            padding: 0.5rem 0.75rem;
            border-bottom: 1px solid #e5e7eb;
            background: #fff;
        }
        .stock-filter-dates {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
        }
        .stock-filter-dates input {
            height: 1.75rem;
            padding: 0 0.35rem;
            font-size: 0.75rem;
            border: 1px solid #e2e8f0;
            border-radius: 0.25rem;
        }
        .stock-more-filters {
            padding: 0.5rem 0.75rem;
            border-bottom: 1px solid #f1f5f9;
            background: #fafafa;
            font-size: 0.75rem;
        }
        .stock-more-filters summary {
            cursor: pointer;
            font-weight: 600;
            color: #64748b;
            user-select: none;
        }
        .stock-more-filters .stock-log-filters {
            margin-top: 0.5rem;
            padding: 0;
            background: transparent;
            border: none;
        }
        .stock-balance-flow {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            font-variant-numeric: tabular-nums;
        }
        .stock-balance-pill {
            min-width: 2rem;
            text-align: center;
            padding: 0.15rem 0.45rem;
            border-radius: 0.375rem;
            font-size: 0.8125rem;
            font-weight: 600;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            color: #334155;
        }
        .stock-balance-arrow {
            color: #94a3b8;
            font-size: 0.75rem;
        }
        .col-sort-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: #475569;
        }
        .col-sort-btn:hover {
            color: #0f766e;
        }
        .col-sort-btn.is-active {
            color: #0f766e;
        }
        .column-filter-input {
            width: 100%;
            height: 2rem;
            padding: 0 0.5rem;
            border: 1px solid #e2e8f0;
            border-radius: 0.375rem;
            font-size: 0.75rem;
            color: #334155;
            background: #fff;
        }
        .column-filter-input:focus {
            outline: none;
            border-color: #14b8a6;
            box-shadow: 0 0 0 2px rgba(20, 184, 166, 0.25);
        }
        .stock-type-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 0.35rem;
            align-items: center;
        }
        .stock-type-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.2rem 0.55rem;
            border-radius: 9999px;
            font-size: 0.6875rem;
            font-weight: 600;
            border: 1px solid #e2e8f0;
            background: #fff;
            color: #475569;
            cursor: pointer;
            transition: background 0.15s, border-color 0.15s, color 0.15s;
        }
        .stock-type-chip:hover {
            border-color: #94a3b8;
            background: #f8fafc;
        }
        .stock-type-chip.is-active {
            border-color: #0d9488;
            background: #ecfdf5;
            color: #0f766e;
        }
        .stock-qty-cell {
            font-variant-numeric: tabular-nums;
            font-size: 0.875rem;
            font-weight: 600;
            color: #334155;
        }
        .stock-username-cell {
            font-size: 0.75rem;
            font-weight: 500;
            color: #334155;
            max-width: 8rem;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            display: block;
        }
        .stock-username-cell.is-unassigned {
            color: #94a3b8;
        }
    </style>
</head>
<body class="bg-gray-100 overflow-x-hidden">
    <div class="flex min-h-screen">
        <?php include 'sidebar.php'; ?>

        <div id="mobileOverlay" class="mobile-overlay lg:hidden" onclick="closeSidebar()"></div>

        <div class="content flex-1 lg:ml-64 min-w-0">
            <main class="p-4 lg:p-6">
                <div class="stock-page-toolbar">
                    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div class="flex items-center gap-2 min-w-0">
                            <div class="hamburger lg:hidden bg-[#f3f4f6] p-1.5 rounded flex-shrink-0" onclick="toggleSidebar()">
                                <span></span>
                                <span></span>
                                <span></span>
                            </div>
                            <a href="inventory" class="inline-flex items-center justify-center h-9 px-2.5 border border-gray-300 rounded-md shadow-sm text-xs sm:text-sm font-medium text-gray-700 bg-white hover:bg-gray-50 transition-colors whitespace-nowrap flex-shrink-0">
                                <svg class="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path>
                                </svg>
                                Go Back
                            </a>
                            <h1 class="text-lg sm:text-xl font-bold text-slate-900 truncate">Stock movement</h1>
                        </div>
                        <div class="relative w-full lg:max-w-md">
                            <input type="text" id="searchInput" name="search" placeholder="Search product, action, or user…"
                                   value="<?= htmlspecialchars($search) ?>"
                                   class="h-9 w-full pl-8 pr-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-teal-500 bg-white text-xs sm:text-sm">
                            <svg class="w-4 h-4 absolute left-2.5 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                            </svg>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-lg border border-gray-200 shadow-sm overflow-hidden mb-6">
                    <?php $activeTypeFilter = $filterValues['filter_movement_type'] ?? ''; ?>
                    <?php $net = (int) $filterSummary['net_change']; ?>
                    <div class="stock-filter-bar">
                        <div class="stock-type-chips" id="movementTypeChips" role="group" aria-label="Movement type">
                            <button type="button" class="stock-type-chip <?= $activeTypeFilter === '' ? 'is-active' : '' ?>" data-movement-type="">All</button>
                            <button type="button" class="stock-type-chip <?= $activeTypeFilter === 'received' ? 'is-active' : '' ?>" data-movement-type="received"><span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span> In</button>
                            <button type="button" class="stock-type-chip <?= $activeTypeFilter === 'sold' ? 'is-active' : '' ?>" data-movement-type="sold"><span class="w-1.5 h-1.5 rounded-full bg-rose-500"></span> Sold</button>
                            <button type="button" class="stock-type-chip <?= $activeTypeFilter === 'closed' ? 'is-active' : '' ?>" data-movement-type="closed"><span class="w-1.5 h-1.5 rounded-full bg-amber-500"></span> Counted</button>
                        </div>
                        <span class="hidden md:inline text-slate-300" aria-hidden="true">|</span>
                        <div class="stock-filter-dates">
                            <input type="date" id="filterDateFrom" title="From" value="<?= htmlspecialchars($filterValues['filter_date_from']) ?>">
                            <span class="text-slate-400 text-xs">–</span>
                            <input type="date" id="filterDateTo" title="To" value="<?= htmlspecialchars($filterValues['filter_date_to']) ?>">
                        </div>
                        <span id="stockInlineTotals" class="text-[11px] text-slate-500 ml-auto hidden sm:inline tabular-nums">
                            In <span class="text-emerald-600 font-semibold">+<?= (int) $filterSummary['total_in'] ?></span>
                            · Sold/out <span class="text-rose-600 font-semibold">−<?= (int) $filterSummary['total_out'] ?></span>
                            · Net <span class="<?= $net >= 0 ? 'text-emerald-600' : 'text-rose-600' ?> font-semibold"><?= ($net >= 0 ? '+' : '') . $net ?></span>
                        </span>
                        <select id="view-mode-select" class="h-7 pl-2 pr-6 border border-gray-300 rounded text-[11px] bg-white text-gray-700" title="View mode">
                            <option value="product" <?= $viewMode === 'product' ? 'selected' : '' ?>>Grouped by product</option>
                            <option value="detail" <?= $viewMode === 'detail' ? 'selected' : '' ?>>Each sale</option>
                            <option value="summed" <?= $viewMode === 'summed' ? 'selected' : '' ?>>Grouped by day</option>
                        </select>
                    </div>
                    <details class="stock-more-filters">
                        <summary>More filters</summary>
                        <div class="stock-log-filters">
                            <div class="stock-filter-field">
                                <label for="filterProduct">Product</label>
                                <input type="text" id="filterProduct" class="column-filter-input" placeholder="Any product…"
                                       value="<?= htmlspecialchars($filterValues['filter_product']) ?>">
                            </div>
                            <div class="stock-filter-field">
                                <label for="filterAction">Movement</label>
                                <select id="filterAction" class="column-filter-input">
                                    <option value="">All</option>
                                    <?php foreach ($filterOptions['actions'] as $actionOpt): ?>
                                        <option value="<?= htmlspecialchars($actionOpt) ?>" <?= $filterValues['filter_action'] === $actionOpt ? 'selected' : '' ?>>
                                            <?= htmlspecialchars(ucfirst($actionOpt)) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="stock-filter-field">
                                <label for="filterChange">Change</label>
                                <select id="filterChange" class="column-filter-input">
                                    <option value="">All</option>
                                    <option value="in" <?= $filterValues['filter_change'] === 'in' ? 'selected' : '' ?>>In (+)</option>
                                    <option value="out" <?= $filterValues['filter_change'] === 'out' ? 'selected' : '' ?>>Out (−)</option>
                                </select>
                            </div>
                            <div class="stock-filter-field">
                                <label for="filterBy">Username</label>
                                <select id="filterBy" class="column-filter-input">
                                    <option value="">All</option>
                                    <?php foreach ($filterOptions['users'] as $userOpt): ?>
                                        <option value="<?= htmlspecialchars($userOpt) ?>" <?= $filterValues['filter_by'] === $userOpt ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($userOpt) ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </details>
                    <div class="overflow-x-auto max-h-[calc(100vh-11rem)] overflow-y-auto">
                        <table class="stock-movement-table min-w-full divide-y divide-gray-200">
                            <thead>
                                <tr>
                                    <?php
                                    $sortableHeaders = [
                                        'when' => ['label' => 'When', 'align' => 'text-left'],
                                        'product' => ['label' => 'Product', 'align' => 'text-left'],
                                        'movement' => ['label' => 'What happened', 'align' => 'text-left'],
                                        'change' => ['label' => '+ / −', 'align' => 'text-center'],
                                    ];
                                    foreach ($sortableHeaders as $sortKey => $meta):
                                        $isActive = ($sortCol === $sortKey);
                                        $sortIcon = $isActive ? ($sortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort';
                                    ?>
                                    <th class="px-4 sm:px-6 py-3 <?= $meta['align'] ?>">
                                        <button type="button" class="col-sort-btn <?= $isActive ? 'is-active' : '' ?>" data-sort="<?= htmlspecialchars($sortKey) ?>">
                                            <?= htmlspecialchars($meta['label']) ?>
                                            <i class="fas <?= $sortIcon ?> text-[10px] opacity-80"></i>
                                        </button>
                                    </th>
                                    <?php endforeach; ?>
                                    <th class="px-2 py-3 text-center text-xs font-semibold text-slate-500 uppercase tracking-wider">On hand</th>
                                    <th class="px-4 sm:px-6 py-3 text-left">
                                        <button type="button" class="col-sort-btn <?= $sortCol === 'by' ? 'is-active' : '' ?>" data-sort="by">
                                            Username
                                            <i class="fas <?= $sortCol === 'by' ? ($sortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down') : 'fa-sort' ?> text-[10px] opacity-80"></i>
                                        </button>
                                    </th>
                                </tr>
                            </thead>
                            <tbody id="stockChangesBody" class="bg-white divide-y divide-gray-100">
                                <?php foreach ($stockChanges as $change):
                                    $meta = stockTrackingMovementMeta($change);
                                    $balance = stockTrackingFormatBalanceCell($change);
                                    $qtyChange = (int) $change['quantity_change'];
                                    $usernameCell = stockTrackingFormatUsernameCell($change);
                                    $category = trim((string) ($change['product_category'] ?? ''));
                                    $lineCount = (int) ($change['line_count'] ?? 1);
                                    if (!empty($change['when_display_date'])) {
                                        $whenDate = (string) $change['when_display_date'];
                                        $whenSub = (string) ($change['when_display_sub'] ?? '');
                                        $whenSubIsPeriod = !empty($change['when_display_sub_is_period']);
                                    } else {
                                        $whenDate = (string) ($change['movement_date'] ?? $change['formatted_date'] ?? '');
                                        $whenSub = (string) ($change['movement_time'] ?? '');
                                        $whenSubIsPeriod = false;
                                    }
                                ?>
                                <?php
                                    $rowAccent = $meta['row_accent'] ?? ($meta['direction'] === 'in' ? 'border-l-emerald-400' : 'border-l-rose-400');
                                ?>
                                <?php
                                    $whenLine = trim($whenDate . ($whenSub !== '' && !$whenSubIsPeriod ? ' ' . $whenSub : ''));
                                    $typeLabel = $meta['friendly_type'] ?? ucfirst((string) ($change['action'] ?? ''));
                                ?>
                                <tr class="hover:bg-slate-50/60 border-l-4 <?= $rowAccent ?>">
                                    <td class="whitespace-nowrap text-slate-800 tabular-nums"><?= htmlspecialchars($whenLine) ?></td>
                                    <td class="max-w-[14rem] truncate font-medium text-slate-900" title="<?= htmlspecialchars($change['product_name']) ?>"><?= htmlspecialchars($change['product_name']) ?></td>
                                    <td class="whitespace-nowrap">
                                        <span class="stock-compact-type <?= $meta['badge_class'] ?? '' ?>"><?= htmlspecialchars($typeLabel) ?></span>
                                    </td>
                                    <td class="text-center whitespace-nowrap">
                                        <span class="stock-qty-delta <?= $qtyChange > 0 ? 'text-emerald-600' : 'text-rose-600' ?>">
                                            <?= ($qtyChange > 0 ? '+' : '') . $qtyChange ?>
                                        </span>
                                    </td>
                                    <td class="text-center whitespace-nowrap">
                                        <span class="stock-on-hand-flow"><?= htmlspecialchars($balance['old_display']) ?><span class="stk-arrow">→</span><?= htmlspecialchars($balance['new_display']) ?></span>
                                    </td>
                                    <td class="whitespace-nowrap">
                                        <span class="stock-username-cell <?= $usernameCell['is_unassigned'] ? 'is-unassigned' : '' ?>" title="<?= htmlspecialchars($usernameCell['display']) ?>"><?= htmlspecialchars($usernameCell['display']) ?></span>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php if (count($stockChanges) === 0): ?>
                                <tr>
                                    <td colspan="6" class="px-6 py-8 text-center text-sm text-gray-500">No stock movements match your search.</td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="px-6 py-4 border-t border-gray-200">
                        <div class="flex flex-wrap justify-between items-center gap-2">
                            <button id="prev-page" data-page="<?= max(1, $page - 1) ?>" class="page-button inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-md <?= (!$viewAll && $page > 1) ? 'text-gray-700 bg-white hover:bg-gray-50' : 'text-gray-300 cursor-not-allowed' ?>">
                                Previous
                            </button>

                            <span id="page-info" class="text-sm text-gray-700">
                                <?php if ($viewAll): ?>
                                    Showing all <?= $totalRecords ?> records
                                <?php else: ?>
                                    Page <?= $page ?> of <?= $totalPages ?>
                                <?php endif; ?>
                            </span>

                            <select id="per-page-select" class="h-9 px-2 border border-gray-300 rounded-md text-sm bg-white text-gray-700 focus:outline-none focus:ring-2 focus:ring-teal-500" title="Rows per page">
                                <option value="25" <?= $perPageParam === '25' ? 'selected' : '' ?>>25 per page</option>
                                <option value="50" <?= $perPageParam === '50' ? 'selected' : '' ?>>50 per page</option>
                                <option value="100" <?= $perPageParam === '100' ? 'selected' : '' ?>>100 per page</option>
                                <option value="all" <?= $viewAll ? 'selected' : '' ?>>View All</option>
                            </select>

                            <button id="next-page" data-page="<?= min($totalPages, $page + 1) ?>" class="page-button inline-flex items-center px-4 py-2 border border-gray-300 text-sm font-medium rounded-md <?= (!$viewAll && $page < $totalPages) ? 'text-gray-700 bg-white hover:bg-gray-50' : 'text-gray-300 cursor-not-allowed' ?>">
                                Next
                            </button>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>

    <script>
        // JavaScript for AJAX pagination and real-time search
        document.addEventListener('DOMContentLoaded', function() {
            // Get the current search value from URL
            const urlParams = new URLSearchParams(window.location.search);
            let currentSearch = urlParams.get('search') || '';
            let currentPerPage = urlParams.get('per_page') || '25';
            const configuredStockTrackingDefaultView = <?php echo json_encode($stockTrackingDefaultView, JSON_THROW_ON_ERROR); ?>;
            function normalizeViewMode(mode) {
                const v = String(mode || '').toLowerCase();
                if (v === 'detail' || v === 'summed' || v === 'product') {
                    return v;
                }
                const fallback = String(configuredStockTrackingDefaultView || 'product').toLowerCase();
                if (fallback === 'detail' || fallback === 'summed' || fallback === 'product') {
                    return fallback;
                }
                return 'product';
            }
            function viewModeQueryParam(mode) {
                const normalized = normalizeViewMode(mode);
                if (normalized === configuredStockTrackingDefaultView) {
                    return '';
                }
                return '&view=' + encodeURIComponent(normalized);
            }
            let currentViewMode = normalizeViewMode(urlParams.get('view'));
            let currentSort = urlParams.get('sort') || 'when';
            let currentSortDir = urlParams.get('dir') || 'desc';
            if (!['when', 'product', 'movement', 'change', 'by'].includes(currentSort)) {
                currentSort = 'when';
            }
            if (currentSortDir !== 'asc' && currentSortDir !== 'desc') {
                currentSortDir = 'desc';
            }
            let searchTimeout;
            let columnFilterTimeout;
            let movementTypeFilter = urlParams.get('filter_movement_type') || <?= json_encode($activeTypeFilter) ?>;

            // Add event listener to search input for real-time search
            const searchInput = document.getElementById('searchInput');
            searchInput.addEventListener('input', function() {
                clearTimeout(searchTimeout);
                searchTimeout = setTimeout(function() {
                    currentSearch = searchInput.value;
                    loadData(1); // Reset to first page when search changes
                }, 300); // Debounce for 300ms
            });

            // Function to load data via AJAX
            const perPageSelect = document.getElementById('per-page-select');
            perPageSelect.addEventListener('change', function() {
                currentPerPage = perPageSelect.value;
                loadData(1);
            });

            const viewModeSelect = document.getElementById('view-mode-select');
            if (viewModeSelect) {
                viewModeSelect.value = currentViewMode;
                viewModeSelect.addEventListener('change', function() {
                    currentViewMode = normalizeViewMode(viewModeSelect.value);
                    loadData(1);
                });
            }

            function readColumnFiltersFromDom() {
                return {
                    filter_date_from: document.getElementById('filterDateFrom')?.value || '',
                    filter_date_to: document.getElementById('filterDateTo')?.value || '',
                    filter_product: document.getElementById('filterProduct')?.value || '',
                    filter_action: document.getElementById('filterAction')?.value || '',
                    filter_change: document.getElementById('filterChange')?.value || '',
                    filter_by: document.getElementById('filterBy')?.value || '',
                    filter_movement_type: movementTypeFilter || ''
                };
            }

            let columnFilters = readColumnFiltersFromDom();

            function updateMovementTypeChipsUi() {
                document.querySelectorAll('.stock-type-chip').forEach(function(chip) {
                    const type = chip.dataset.movementType || '';
                    chip.classList.toggle('is-active', type === (movementTypeFilter || ''));
                });
            }

            document.querySelectorAll('.stock-type-chip').forEach(function(chip) {
                chip.addEventListener('click', function() {
                    movementTypeFilter = chip.dataset.movementType || '';
                    updateMovementTypeChipsUi();
                    columnFilters = readColumnFiltersFromDom();
                    loadData(1);
                });
            });

            function buildColumnFilterQuery() {
                const params = [];
                Object.keys(columnFilters).forEach(function(key) {
                    const val = columnFilters[key];
                    if (val) {
                        params.push(encodeURIComponent(key) + '=' + encodeURIComponent(val));
                    }
                });
                return params.length ? '&' + params.join('&') : '';
            }

            function updateSortHeaderUi() {
                document.querySelectorAll('.col-sort-btn').forEach(function(btn) {
                    const col = btn.dataset.sort;
                    const icon = btn.querySelector('i');
                    const active = col === currentSort;
                    btn.classList.toggle('is-active', active);
                    if (!icon) {
                        return;
                    }
                    icon.classList.remove('fa-sort', 'fa-sort-up', 'fa-sort-down');
                    if (active) {
                        icon.classList.add(currentSortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down');
                    } else {
                        icon.classList.add('fa-sort');
                    }
                });
            }

            document.querySelectorAll('.col-sort-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    const col = btn.dataset.sort;
                    if (!col) {
                        return;
                    }
                    if (currentSort === col) {
                        currentSortDir = currentSortDir === 'desc' ? 'asc' : 'desc';
                    } else {
                        currentSort = col;
                        currentSortDir = 'desc';
                    }
                    updateSortHeaderUi();
                    loadData(1);
                });
            });

            function bindColumnFilterListeners() {
                const filterIds = ['filterDateFrom', 'filterDateTo', 'filterProduct', 'filterAction', 'filterChange', 'filterBy'];
                filterIds.forEach(function(id) {
                    const el = document.getElementById(id);
                    if (!el) {
                        return;
                    }
                    const handler = function() {
                        clearTimeout(columnFilterTimeout);
                        columnFilterTimeout = setTimeout(function() {
                            columnFilters = readColumnFiltersFromDom();
                            loadData(1);
                        }, id === 'filterProduct' ? 300 : 0);
                    };
                    el.addEventListener('change', handler);
                    if (id === 'filterProduct') {
                        el.addEventListener('input', handler);
                    }
                });
            }
            bindColumnFilterListeners();
            updateSortHeaderUi();

            function loadData(page) {
                const xhr = new XMLHttpRequest();
                const perPageQuery = `&per_page=${encodeURIComponent(currentPerPage)}`;
                const viewQuery = viewModeQueryParam(currentViewMode);
                const sortQuery = `&sort=${encodeURIComponent(currentSort)}&dir=${encodeURIComponent(currentSortDir)}`;
                const filterQuery = buildColumnFilterQuery();
                xhr.open('GET', `stock_tracking.php?page=${page}&search=${encodeURIComponent(currentSearch)}${perPageQuery}${viewQuery}${sortQuery}${filterQuery}&ajax=true`, true);

                xhr.onload = function() {
                    if (this.status === 200) {
                        const response = JSON.parse(this.responseText);
                        updateTable(response.data);
                        updatePagination(response.pagination);
                        if (response.summary) {
                            updateSummary(response.summary);
                        }
                        const mode = (response.pagination && response.pagination.viewMode) ? response.pagination.viewMode : currentViewMode;
                        currentViewMode = normalizeViewMode(mode);
                        if (viewModeSelect) {
                            viewModeSelect.value = currentViewMode;
                        }
                        if (response.pagination && response.pagination.sort) {
                            currentSort = response.pagination.sort;
                        }
                        if (response.pagination && response.pagination.dir) {
                            currentSortDir = response.pagination.dir;
                        }
                        if (response.filters) {
                            columnFilters = Object.assign(columnFilters, response.filters);
                            movementTypeFilter = columnFilters.filter_movement_type || '';
                            updateMovementTypeChipsUi();
                        }
                        updateSortHeaderUi();

                        // Update URL without reloading
                        const url = `?page=${page}${currentSearch ? '&search=' + encodeURIComponent(currentSearch) : ''}${currentPerPage !== '25' ? '&per_page=' + encodeURIComponent(currentPerPage) : ''}${viewModeQueryParam(currentViewMode)}${sortQuery}${filterQuery}`;
                        history.pushState({
                            page: page,
                            search: currentSearch,
                            perPage: currentPerPage,
                            viewMode: currentViewMode,
                            sort: currentSort,
                            dir: currentSortDir,
                            filters: columnFilters
                        }, '', url);
                    }
                };

                xhr.send();
            }

            function escapeHtml(text) {
                const div = document.createElement('div');
                div.textContent = text == null ? '' : String(text);
                return div.innerHTML;
            }

            function movementMeta(change) {
                const actionRaw = String(change.action || '').trim();
                const action = actionRaw.toLowerCase();
                const qtyChange = parseInt(change.quantity_change, 10) || 0;
                const inActions = ['restock', 'receive', 'receiving', 'return', 'adjustment_in'];
                const outActions = ['sale', 'damage', 'damaged', 'waste', 'adjustment_out'];
                let direction = qtyChange >= 0 ? 'in' : 'out';
                if (inActions.includes(action) || (action === 'adjustment' && qtyChange > 0)) {
                    direction = 'in';
                } else if (outActions.includes(action) || (action === 'adjustment' && qtyChange < 0)) {
                    direction = 'out';
                }

                let typeKey = 'other';
                let friendlyType = 'Other movement';
                let friendlyDetail = actionRaw || 'Adjustment';

                if (action === 'sale') {
                    typeKey = 'sold';
                    friendlyType = 'Sold';
                    friendlyDetail = 'POS sale';
                    direction = 'out';
                } else if (['restock', 'receive', 'receiving'].includes(action)) {
                    typeKey = 'received';
                    friendlyType = 'Stock received';
                    friendlyDetail = actionRaw.charAt(0).toUpperCase() + actionRaw.slice(1);
                    direction = 'in';
                } else if (action === 'opening stock adjustment') {
                    typeKey = 'received';
                    friendlyType = 'Opening stock';
                    friendlyDetail = 'Start of day count';
                    direction = qtyChange >= 0 ? 'in' : 'out';
                } else if (action === 'closing stock adjustment') {
                    typeKey = 'closed';
                    friendlyType = 'Stock closed';
                    friendlyDetail = 'End of day count';
                    direction = qtyChange >= 0 ? 'in' : 'out';
                } else if (['damage', 'damaged', 'waste'].includes(action)) {
                    friendlyType = 'Removed';
                    friendlyDetail = actionRaw.charAt(0).toUpperCase() + actionRaw.slice(1);
                    direction = 'out';
                } else if (action === 'adjust') {
                    friendlyType = 'Adjustment';
                    friendlyDetail = 'Manual inventory correction';
                    direction = qtyChange >= 0 ? 'in' : 'out';
                } else if (action === 'product total') {
                    const lineCount = parseInt(change.line_count, 10) || 0;
                    friendlyType = 'Net movement';
                    friendlyDetail = lineCount + (lineCount === 1 ? ' movement' : ' movements');
                    direction = qtyChange >= 0 ? 'in' : 'out';
                    return {
                        rowClass: 'hover:bg-slate-50/80 transition-colors border-l-4 ' + (qtyChange >= 0 ? 'border-l-emerald-400' : 'border-l-rose-400'),
                        badgeClass: 'bg-slate-100 text-slate-800 ring-slate-600/20',
                        icon: 'fa-layer-group',
                        friendlyType: friendlyType,
                        friendlyDetail: friendlyDetail
                    };
                }

                if (typeKey === 'closed') {
                    return {
                        rowClass: 'hover:bg-slate-50/80 transition-colors border-l-4 border-l-amber-400',
                        badgeClass: 'bg-amber-100 text-amber-900 ring-amber-600/20',
                        icon: 'fa-clipboard-check',
                        friendlyType: friendlyType,
                        friendlyDetail: friendlyDetail
                    };
                }
                if (direction === 'in') {
                    return {
                        rowClass: 'hover:bg-slate-50/80 transition-colors border-l-4 border-l-emerald-400',
                        badgeClass: 'bg-emerald-100 text-emerald-800 ring-emerald-600/20',
                        icon: 'fa-truck-loading',
                        friendlyType: friendlyType,
                        friendlyDetail: friendlyDetail
                    };
                }
                return {
                    rowClass: 'hover:bg-slate-50/80 transition-colors border-l-4 border-l-rose-400',
                    badgeClass: 'bg-rose-100 text-rose-800 ring-rose-600/20',
                    icon: typeKey === 'sold' ? 'fa-shopping-cart' : 'fa-minus-circle',
                    friendlyType: friendlyType,
                    friendlyDetail: friendlyDetail
                };
            }

            function formatUsername(change) {
                const display = (change.display_username || change.username || '').toString().trim();
                const text = display !== '' ? display : '—';
                return {
                    text: text,
                    isUnassigned: text === '—'
                };
            }

            function formatBalance(change) {
                const pick = (v) => (v === null || v === undefined || v === '') ? null : parseInt(v, 10);
                let oldQ = pick(change.resolved_old_quantity);
                let newQ = pick(change.resolved_new_quantity);
                if (oldQ === null) {
                    oldQ = pick(change.old_quantity);
                }
                if (newQ === null) {
                    newQ = pick(change.new_quantity);
                }
                return {
                    old: oldQ === null || Number.isNaN(oldQ) ? '—' : String(oldQ),
                    new: newQ === null || Number.isNaN(newQ) ? '—' : String(newQ)
                };
            }

            function updateSummary(summary) {
                const el = document.getElementById('stockInlineTotals');
                if (!el || !summary) {
                    return;
                }
                const net = summary.net_change;
                el.innerHTML = 'In <span class="text-emerald-600 font-semibold">+' + summary.total_in + '</span>'
                    + ' · Sold/out <span class="text-rose-600 font-semibold">−' + summary.total_out + '</span>'
                    + ' · Net <span class="' + (net >= 0 ? 'text-emerald-600' : 'text-rose-600') + ' font-semibold">' + (net >= 0 ? '+' : '') + net + '</span>';
            }

            function formatWhenDisplay(change) {
                if (change.when_display_date) {
                    return {
                        date: String(change.when_display_date),
                        sub: change.when_display_sub ? String(change.when_display_sub) : '',
                        subIsPeriod: !!change.when_display_sub_is_period
                    };
                }
                return {
                    date: change.movement_date || change.formatted_date || '',
                    sub: change.movement_time ? String(change.movement_time) : '',
                    subIsPeriod: false
                };
            }

            function updateTable(data) {
                const tbody = document.getElementById('stockChangesBody');
                tbody.innerHTML = '';

                if (!data.length) {
                    tbody.innerHTML = '<tr><td colspan="6" class="px-6 py-8 text-center text-sm text-gray-500">No stock movements match your search.</td></tr>';
                    return;
                }

                data.forEach(change => {
                    const row = document.createElement('tr');
                    const meta = movementMeta(change);
                    row.className = meta.rowClass.replace('transition-colors', '');
                    const username = formatUsername(change);
                    const qtyChange = parseInt(change.quantity_change, 10) || 0;
                    const balance = formatBalance(change);
                    const when = formatWhenDisplay(change);
                    const whenLine = when.sub && !when.subIsPeriod
                        ? `${when.date} ${when.sub}`.trim()
                        : String(when.date || '');

                    row.innerHTML = `
                        <td class="whitespace-nowrap text-slate-800 tabular-nums">${escapeHtml(whenLine)}</td>
                        <td class="max-w-[14rem] truncate font-medium text-slate-900" title="${escapeHtml(change.product_name)}">${escapeHtml(change.product_name)}</td>
                        <td class="whitespace-nowrap"><span class="stock-compact-type ${meta.badgeClass}">${escapeHtml(meta.friendlyType)}</span></td>
                        <td class="text-center whitespace-nowrap"><span class="stock-qty-delta ${qtyChange > 0 ? 'text-emerald-600' : 'text-rose-600'}">${(qtyChange > 0 ? '+' : '') + escapeHtml(String(qtyChange))}</span></td>
                        <td class="text-center whitespace-nowrap"><span class="stock-on-hand-flow">${escapeHtml(balance.old)}<span class="stk-arrow">→</span>${escapeHtml(balance.new)}</span></td>
                        <td class="whitespace-nowrap"><span class="stock-username-cell ${username.isUnassigned ? 'is-unassigned' : ''}" title="${escapeHtml(username.text)}">${escapeHtml(username.text)}</span></td>
                    `;

                    tbody.appendChild(row);
                });
            }

            // Function to update pagination controls
            function updatePagination(pagination) {
                const pageInfo = document.getElementById('page-info');
                if (pagination.viewAll) {
                    pageInfo.textContent = `Showing all ${pagination.totalRecords} records`;
                } else {
                    pageInfo.textContent = `Page ${pagination.page} of ${pagination.totalPages}`;
                }

                const prevButton = document.getElementById('prev-page');
                const nextButton = document.getElementById('next-page');

                if (!pagination.viewAll && pagination.page > 1) {
                    prevButton.classList.remove('text-gray-300', 'cursor-not-allowed');
                    prevButton.classList.add('text-gray-700', 'bg-white', 'hover:bg-gray-50');
                    prevButton.dataset.page = pagination.page - 1;
                } else {
                    prevButton.classList.remove('text-gray-700', 'bg-white', 'hover:bg-gray-50');
                    prevButton.classList.add('text-gray-300', 'cursor-not-allowed');
                    prevButton.dataset.page = 1;
                }

                if (!pagination.viewAll && pagination.page < pagination.totalPages) {
                    nextButton.classList.remove('text-gray-300', 'cursor-not-allowed');
                    nextButton.classList.add('text-gray-700', 'bg-white', 'hover:bg-gray-50');
                    nextButton.dataset.page = pagination.page + 1;
                } else {
                    nextButton.classList.remove('text-gray-700', 'bg-white', 'hover:bg-gray-50');
                    nextButton.classList.add('text-gray-300', 'cursor-not-allowed');
                    nextButton.dataset.page = pagination.totalPages;
                }

                if (pagination.perPage && perPageSelect.value !== pagination.perPage) {
                    perPageSelect.value = pagination.perPage;
                }
            }

            // Add event listeners to pagination buttons
            document.addEventListener('click', function(e) {
                if (e.target.matches('.page-button') || e.target.closest('.page-button')) {
                    e.preventDefault();
                    const button = e.target.matches('.page-button') ? e.target : e.target.closest('.page-button');
                    const page = parseInt(button.dataset.page);

                    if (!button.classList.contains('cursor-not-allowed')) {
                        loadData(page);
                    }
                }
            });

            // Handle back/forward browser navigation
            window.addEventListener('popstate', function(e) {
                if (e.state) {
                    if (e.state.search !== undefined) {
                        currentSearch = e.state.search;
                        searchInput.value = currentSearch;
                    }
                    if (e.state.perPage !== undefined) {
                        currentPerPage = e.state.perPage;
                        perPageSelect.value = currentPerPage;
                    }
                    if (e.state.viewMode !== undefined) {
                        currentViewMode = normalizeViewMode(e.state.viewMode);
                        if (viewModeSelect) {
                            viewModeSelect.value = currentViewMode;
                        }
                    }
                    if (e.state.sort) {
                        currentSort = e.state.sort;
                    }
                    if (e.state.dir) {
                        currentSortDir = e.state.dir;
                    }
                    if (e.state.filters) {
                        columnFilters = e.state.filters;
                        const map = {
                            filterDateFrom: 'filter_date_from',
                            filterDateTo: 'filter_date_to',
                            filterProduct: 'filter_product',
                            filterAction: 'filter_action',
                            filterChange: 'filter_change',
                            filterBy: 'filter_by'
                        };
                        Object.keys(map).forEach(function(elId) {
                            const el = document.getElementById(elId);
                            if (el) {
                                el.value = columnFilters[map[elId]] || '';
                            }
                        });
                        movementTypeFilter = columnFilters.filter_movement_type || '';
                        updateMovementTypeChipsUi();
                        updateSortHeaderUi();
                    }
                    loadData(e.state.page || 1);
                } else {
                    loadData(1);
                }
            });

            // Initialize state for current page
            history.replaceState({
                page: <?= $page ?>,
                search: currentSearch,
                perPage: currentPerPage,
                viewMode: currentViewMode,
                sort: currentSort,
                dir: currentSortDir,
                filters: columnFilters
            }, '', window.location.href);
        });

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

    </script>
</body>
</html>
