<?php
session_start();

date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header('Location: ../');
    exit();
}

if (strtolower($_SESSION['role']) !== 'admin') {
    header('Location: ../home');
    exit();
}

$successMessage = '';
$errorMessage = '';

require_once __DIR__ . '/../includes/product_discount_helper.php';

try {
    $db = new PDO('sqlite:../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    ensureProductDiscountSchema($db);

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'apply_discount':
                $productIds = $_POST['product_ids'] ?? [];
                $dealType = strtolower(trim((string) ($_POST['deal_type'] ?? 'percent')));
                $discountPercent = floatval($_POST['discount_percent'] ?? 0);
                $discountFixed = floatval($_POST['discount_fixed'] ?? 0);
                $bundleQty = (int) ($_POST['bundle_qty'] ?? 0);
                $bundlePrice = floatval($_POST['bundle_price'] ?? 0);
                $startDate = trim((string) ($_POST['start_date'] ?? ''));
                $endDate = trim((string) ($_POST['end_date'] ?? ''));
                $qtyLimit = !empty($_POST['qty_limit']) ? intval($_POST['qty_limit']) : null;

                $startDateDb = $startDate !== '' ? $startDate : null;
                $endDateDb = $endDate !== '' ? $endDate : null;

                if (empty($productIds)) {
                    $errorMessage = 'Please select at least one product.';
                } elseif ($startDate !== '' && $endDate !== '' && strtotime($endDate) < strtotime($startDate)) {
                    $errorMessage = 'End date must be on or after the start date.';
                } elseif ($dealType === 'multibuy') {
                    if ($bundleQty < 2) {
                        $errorMessage = 'Buy quantity must be at least 2 (e.g. buy 2).';
                    } elseif ($bundlePrice <= 0) {
                        $errorMessage = 'Bundle price must be greater than zero (e.g. 30 for N$30).';
                    } else {
                        $stmt = $db->prepare(
                            'UPDATE products SET discount = 0, discount_type = :dtype, discount_bundle_qty = :bundle_qty, discount_bundle_price = :bundle_price, discount_fixed_amount = NULL, discount_start = :start, discount_end = :end, discount_qty_limit = :qty_limit, discount_qty_sold = 0 WHERE id = :id'
                        );
                        $count = 0;
                        foreach ($productIds as $id) {
                            $stmt->execute([
                                ':dtype' => 'multibuy',
                                ':bundle_qty' => $bundleQty,
                                ':bundle_price' => $bundlePrice,
                                ':start' => $startDateDb,
                                ':end' => $endDateDb,
                                ':qty_limit' => $qtyLimit,
                                ':id' => (int) $id,
                            ]);
                            $count++;
                        }
                        $successMessage = "Buy {$bundleQty} for N$" . number_format($bundlePrice, 2) . " applied to {$count} product(s).";
                    }
                } elseif ($dealType === 'fixed') {
                    if ($discountFixed <= 0) {
                        $errorMessage = 'Fixed discount must be greater than zero (e.g. 5 for N$5 off each unit).';
                    } else {
                        $stmt = $db->prepare(
                            'UPDATE products SET discount = 0, discount_type = :dtype, discount_fixed_amount = :fixed_amt, discount_bundle_qty = NULL, discount_bundle_price = NULL, discount_start = :start, discount_end = :end, discount_qty_limit = :qty_limit, discount_qty_sold = 0 WHERE id = :id'
                        );
                        $count = 0;
                        foreach ($productIds as $id) {
                            $stmt->execute([
                                ':dtype' => 'fixed',
                                ':fixed_amt' => $discountFixed,
                                ':start' => $startDateDb,
                                ':end' => $endDateDb,
                                ':qty_limit' => $qtyLimit,
                                ':id' => (int) $id,
                            ]);
                            $count++;
                        }
                        $successMessage = 'N$' . number_format($discountFixed, 2) . " off each applied to {$count} product(s).";
                    }
                } elseif ($dealType !== 'percent') {
                    $errorMessage = 'Please choose a valid deal type.';
                } elseif ($discountPercent <= 0 || $discountPercent > 100) {
                    $errorMessage = 'Discount must be between 0.1 and 100%.';
                } else {
                    $stmt = $db->prepare(
                        'UPDATE products SET discount = :discount, discount_type = :dtype, discount_bundle_qty = NULL, discount_bundle_price = NULL, discount_fixed_amount = NULL, discount_start = :start, discount_end = :end, discount_qty_limit = :qty_limit, discount_qty_sold = 0 WHERE id = :id'
                    );
                    $count = 0;
                    foreach ($productIds as $id) {
                        $stmt->execute([
                            ':discount' => $discountPercent,
                            ':dtype' => 'percent',
                            ':start' => $startDateDb,
                            ':end' => $endDateDb,
                            ':qty_limit' => $qtyLimit,
                            ':id' => (int) $id,
                        ]);
                        $count++;
                    }
                    $successMessage = "Discount applied to {$count} product(s).";
                }
                break;

            case 'remove_discount':
                $productIds = $_POST['product_ids'] ?? [];
                if (empty($productIds)) {
                    $errorMessage = 'Please select at least one product.';
                } else {
                    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                    $clear = productDiscountClearSqlAssignments();
                    $stmt = $db->prepare("UPDATE products SET $clear WHERE id IN ($placeholders)");
                    $stmt->execute(array_map('intval', $productIds));
                    $successMessage = count($productIds) . ' discount(s) removed.';
                }
                break;
        }
    }

    $filterStatus = $_GET['status'] ?? 'all';
    $filterCategory = $_GET['category'] ?? '';
    $searchTerm = trim((string) ($_GET['search'] ?? ''));

    $configuredSql = productDiscountConfiguredSql();
    $qtyReachedSql = "(discount_qty_limit IS NOT NULL AND discount_qty_limit > 0 AND COALESCE(discount_qty_sold, 0) >= discount_qty_limit)";
    $inDateRangeSql = productDiscountInActiveDateRangeSql();
    $activeDateSql = "$configuredSql AND $inDateRangeSql AND NOT $qtyReachedSql";

    $where = ['1=1'];
    $params = [];

    if ($filterStatus === 'active') {
        $where[] = $activeDateSql;
    } elseif ($filterStatus === 'scheduled') {
        $where[] = "$configuredSql AND discount_start IS NOT NULL AND date(discount_start) > date('now')";
    } elseif ($filterStatus === 'expired') {
        $where[] = "$configuredSql AND discount_end IS NOT NULL AND date(discount_end) < date('now')";
    } elseif ($filterStatus === 'qty_reached') {
        $where[] = "$configuredSql AND $qtyReachedSql";
    } elseif ($filterStatus === 'none') {
        $where[] = "NOT ($configuredSql)";
    }

    if ($filterCategory !== '') {
        $where[] = 'category = :category';
        $params[':category'] = $filterCategory;
    }

    if ($searchTerm !== '') {
        $where[] = '(name LIKE :search OR barcode LIKE :search)';
        $params[':search'] = '%' . $searchTerm . '%';
    }

    $whereClause = implode(' AND ', $where);
    $stmt = $db->prepare(
        "SELECT id, name, barcode, category, price, quantity, discount, discount_type, discount_bundle_qty, discount_bundle_price, discount_fixed_amount, discount_start, discount_end, discount_qty_limit, discount_qty_sold
         FROM products
         WHERE $whereClause
         ORDER BY CASE WHEN discount > 0 THEN 0 ELSE 1 END, name COLLATE NOCASE ASC"
    );
    $stmt->execute($params);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $categories = $db->query(
        "SELECT DISTINCT category FROM products WHERE category IS NOT NULL AND category != '' ORDER BY category COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_COLUMN);

    $stats = [
        'total' => (int) $db->query('SELECT COUNT(*) FROM products')->fetchColumn(),
        'active' => (int) $db->query("SELECT COUNT(*) FROM products WHERE $activeDateSql")->fetchColumn(),
        'scheduled' => (int) $db->query("SELECT COUNT(*) FROM products WHERE $configuredSql AND discount_start IS NOT NULL AND date(discount_start) > date('now')")->fetchColumn(),
        'expired' => (int) $db->query("SELECT COUNT(*) FROM products WHERE $configuredSql AND discount_end IS NOT NULL AND date(discount_end) < date('now')")->fetchColumn(),
        'qty_reached' => (int) $db->query("SELECT COUNT(*) FROM products WHERE $configuredSql AND $qtyReachedSql")->fetchColumn(),
        'none' => (int) $db->query("SELECT COUNT(*) FROM products WHERE NOT ($configuredSql)")->fetchColumn(),
    ];
} catch (PDOException $e) {
    $errorMessage = 'Database error: ' . $e->getMessage();
    $products = [];
    $categories = [];
    $stats = ['total' => 0, 'active' => 0, 'scheduled' => 0, 'expired' => 0, 'qty_reached' => 0, 'none' => 0];
    $filterStatus = 'all';
    $filterCategory = '';
    $searchTerm = '';
}

function discountBuildQuery(array $overrides = []): string
{
    $q = array_merge([
        'status' => $_GET['status'] ?? 'all',
        'category' => $_GET['category'] ?? '',
        'search' => $_GET['search'] ?? '',
    ], $overrides);
    $parts = [];
    foreach ($q as $k => $v) {
        if ($v === '' || $v === null) {
            continue;
        }
        if ($k === 'status' && $v === 'all') {
            continue;
        }
        $parts[] = rawurlencode($k) . '=' . rawurlencode((string) $v);
    }
    return $parts === [] ? 'discounts' : ('discounts?' . implode('&', $parts));
}

$statusTabs = [
    ['key' => 'all', 'label' => 'All', 'count' => $stats['total'], 'icon' => 'fa-list'],
    ['key' => 'active', 'label' => 'Active', 'count' => $stats['active'], 'icon' => 'fa-tags'],
    ['key' => 'scheduled', 'label' => 'Scheduled', 'count' => $stats['scheduled'], 'icon' => 'fa-clock'],
    ['key' => 'expired', 'label' => 'Expired', 'count' => $stats['expired'], 'icon' => 'fa-calendar-times'],
    ['key' => 'qty_reached', 'label' => 'Qty finished', 'count' => $stats['qty_reached'], 'icon' => 'fa-ban'],
    ['key' => 'none', 'label' => 'No discount', 'count' => $stats['none'], 'icon' => 'fa-minus-circle'],
];

$today = date('Y-m-d');
$resultCount = count($products);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Discount Management</title>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="stylesheet" href="../src/font-awesome/css/all.min.css">
    <script src="../navigation.js?v=bc2" async></script>
    <link rel="icon" href="../favicon.ico" type="image/png">
    <style>
        .product-row.selected { background-color: #ecfdf5 !important; }
        .status-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            padding: 0.4rem 0.85rem;
            border-radius: 9999px;
            border: 1px solid #e5e7eb;
            background: #fff;
            color: #374151;
            font-size: 0.8125rem;
            font-weight: 500;
            white-space: nowrap;
            transition: all 0.15s ease;
        }
        .status-pill:hover { background: #f9fafb; border-color: #d1d5db; }
        .status-pill.active {
            background: #0f766e;
            border-color: #0f766e;
            color: #fff;
        }
        .status-pill .count {
            font-size: 0.7rem;
            font-weight: 700;
            padding: 0.1rem 0.45rem;
            border-radius: 9999px;
            background: #f3f4f6;
            color: #4b5563;
        }
        .status-pill.active .count {
            background: rgba(255,255,255,0.2);
            color: #fff;
        }
        #selection-bar {
            transform: translateY(120%);
            transition: transform 0.2s ease;
        }
        #selection-bar.visible { transform: translateY(0); }
        .discount-table th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: #f9fafb;
        }
        /* Modals: do not rely on Tailwind hidden/fixed (may be purged); one open at a time */
        .discount-modal-backdrop {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 10000;
            align-items: center;
            justify-content: center;
            padding: 1rem;
            background: rgba(15, 23, 42, 0.55);
        }
        .discount-modal-backdrop.is-open {
            display: flex;
        }
        .discount-modal-panel {
            width: 100%;
            max-width: 28rem;
            max-height: min(90vh, 640px);
            overflow-y: auto;
            background: #fff;
            border-radius: 0.75rem;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
        }
        body.discount-modal-open {
            overflow: hidden;
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="flex min-h-screen">
        <div class="sidebar fixed h-full">
            <?php include 'sidebar.php'; ?>
        </div>

        <div class="content flex-1 lg:ml-64 pb-28">
            <div class="w-full px-4 lg:px-6 py-5">
                <!-- Header -->
                <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3 mb-5">
                    <div>
                        <a href="admin-center" class="inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-gray-800 mb-2">
                            <i class="fas fa-arrow-left text-xs"></i>
                            Back to Admin Center
                        </a>
                        <h1 class="text-2xl font-bold text-gray-900">Discounts</h1>
                        <p class="text-sm text-gray-500 mt-0.5">Filter products, select them, then apply or remove a discount.</p>
                    </div>
                    <button type="button" onclick="showApplyDiscountModal()" id="header-apply-btn" disabled
                        class="inline-flex items-center justify-center px-4 py-2.5 bg-teal-700 hover:bg-teal-800 disabled:bg-gray-300 disabled:cursor-not-allowed text-white text-sm font-medium rounded-lg transition-colors shadow-sm">
                        <i class="fas fa-tag mr-2"></i>
                        Apply discount
                    </button>
                </div>

                <?php if ($successMessage !== ''): ?>
                    <div class="mb-4 rounded-lg border border-teal-200 bg-teal-50 px-4 py-3 text-sm text-teal-800 flex items-start gap-2">
                        <i class="fas fa-check-circle mt-0.5"></i>
                        <span><?= htmlspecialchars($successMessage) ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($errorMessage !== ''): ?>
                    <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 flex items-start gap-2">
                        <i class="fas fa-exclamation-circle mt-0.5"></i>
                        <span><?= htmlspecialchars($errorMessage) ?></span>
                    </div>
                <?php endif; ?>

                <!-- How it works -->
                <div class="mb-4 rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <div class="flex flex-col md:flex-row md:items-center gap-3 md:gap-6 text-sm text-gray-600">
                        <div class="flex items-center gap-2">
                            <span class="w-6 h-6 rounded-full bg-teal-100 text-teal-800 text-xs font-bold flex items-center justify-center">1</span>
                            Filter the list
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="w-6 h-6 rounded-full bg-teal-100 text-teal-800 text-xs font-bold flex items-center justify-center">2</span>
                            Tick the products
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="w-6 h-6 rounded-full bg-teal-100 text-teal-800 text-xs font-bold flex items-center justify-center">3</span>
                            % / N$ off / buy X for Y, dates, optional qty limit
                        </div>
                    </div>
                </div>

                <!-- Status pills -->
                <div class="flex flex-wrap gap-2 mb-4">
                    <?php foreach ($statusTabs as $tab):
                        $isActive = $filterStatus === $tab['key'];
                    ?>
                        <a href="<?= htmlspecialchars(discountBuildQuery(['status' => $tab['key']])) ?>"
                           class="status-pill<?= $isActive ? ' active' : '' ?>">
                            <i class="fas <?= htmlspecialchars($tab['icon']) ?> text-xs opacity-80"></i>
                            <?= htmlspecialchars($tab['label']) ?>
                            <span class="count"><?= (int) $tab['count'] ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <!-- Search / category -->
                <form method="GET" action="discounts" class="bg-white rounded-xl border border-gray-200 shadow-sm p-3 sm:p-4 mb-4">
                    <?php if ($filterStatus !== 'all'): ?>
                        <input type="hidden" name="status" value="<?= htmlspecialchars($filterStatus) ?>">
                    <?php endif; ?>
                    <div class="grid grid-cols-1 md:grid-cols-12 gap-3">
                        <div class="md:col-span-5">
                            <label for="search" class="block text-xs font-medium text-gray-500 mb-1">Search</label>
                            <div class="relative">
                                <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
                                <input type="text" id="search" name="search" value="<?= htmlspecialchars($searchTerm) ?>"
                                    placeholder="Product name or barcode…"
                                    class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                            </div>
                        </div>
                        <div class="md:col-span-4">
                            <label for="category" class="block text-xs font-medium text-gray-500 mb-1">Category</label>
                            <select id="category" name="category"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                onchange="this.form.submit()">
                                <option value="">All categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>" <?= $filterCategory === $cat ? 'selected' : '' ?>><?= htmlspecialchars($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="md:col-span-3 flex items-end gap-2">
                            <button type="submit" class="flex-1 px-4 py-2 bg-teal-700 hover:bg-teal-800 text-white text-sm font-medium rounded-lg">
                                Search
                            </button>
                            <?php if ($searchTerm !== '' || $filterCategory !== '' || $filterStatus !== 'all'): ?>
                                <a href="discounts" class="px-3 py-2 border border-gray-300 text-gray-600 hover:bg-gray-50 text-sm rounded-lg" title="Clear filters">
                                    <i class="fas fa-times"></i>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>

                <!-- Results header -->
                <div class="flex flex-wrap items-center justify-between gap-2 mb-2 px-1">
                    <p class="text-sm text-gray-600">
                        Showing <span class="font-semibold text-gray-900"><?= $resultCount ?></span> product<?= $resultCount === 1 ? '' : 's' ?>
                        <?php if ($filterStatus !== 'all'): ?>
                            <span class="text-gray-400">·</span>
                            <span class="text-teal-700 font-medium"><?= htmlspecialchars(ucfirst(str_replace('_', ' ', $filterStatus))) ?></span>
                        <?php endif; ?>
                    </p>
                    <div class="flex items-center gap-2 text-sm">
                        <button type="button" onclick="selectAll()" class="text-teal-700 hover:text-teal-900 font-medium">Select all</button>
                        <span class="text-gray-300">|</span>
                        <button type="button" onclick="deselectAll()" class="text-gray-500 hover:text-gray-800">Clear</button>
                    </div>
                </div>

                <!-- Table -->
                <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
                    <div class="overflow-x-auto max-h-[calc(100vh-22rem)] custom-scrollbar">
                        <table class="w-full discount-table text-sm">
                            <thead class="border-b border-gray-200 text-xs uppercase tracking-wide text-gray-500">
                                <tr>
                                    <th class="px-3 py-2.5 text-left w-10">
                                        <input type="checkbox" id="select-all-checkbox" class="h-4 w-4 rounded border-gray-300 text-teal-600 focus:ring-teal-500" onclick="toggleSelectAll(this)">
                                    </th>
                                    <th class="px-3 py-2.5 text-left">Product</th>
                                    <th class="px-3 py-2.5 text-left whitespace-nowrap">Price</th>
                                    <th class="px-3 py-2.5 text-left">Stock</th>
                                    <th class="px-3 py-2.5 text-left">Discount</th>
                                    <th class="px-3 py-2.5 text-left">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <?php if ($products === []): ?>
                                    <tr>
                                        <td colspan="6" class="px-4 py-12 text-center text-gray-500">
                                            <i class="fas fa-tags text-3xl text-gray-300 mb-3 block"></i>
                                            <p class="font-medium text-gray-700">No products match this filter</p>
                                            <p class="text-sm mt-1">Try another status, category, or search term.</p>
                                            <a href="discounts" class="inline-block mt-3 text-teal-700 hover:underline text-sm">Show all products</a>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($products as $product):
                                        $listPrice = (float) $product['price'];
                                        $hasDeal = productHasConfiguredDeal($product);
                                        $qtyLimit = isset($product['discount_qty_limit']) && $product['discount_qty_limit'] !== null && $product['discount_qty_limit'] !== ''
                                            ? (int) $product['discount_qty_limit'] : 0;
                                        $qtySold = (int) ($product['discount_qty_sold'] ?? 0);
                                        $qtyReached = productDiscountQtyLimitReached($product);
                                        $isActive = productIsActiveDeal($product);
                                        $isScheduled = productDiscountIsScheduled($product);
                                        $isExpired = productDiscountIsExpired($product);
                                        $dateRangeLabel = productDiscountDateRangeLabel($product);
                                        $dealLabel = productDiscountDealSummary($product);
                                        $preview = productDiscountPricingPreview($product, $listPrice, 1);
                                        $dealTypeRow = productDiscountType($product);
                                        $salePrice = $isActive && in_array($dealTypeRow, ['percent', 'fixed'], true)
                                            ? (float) $preview['unit_equiv']
                                            : $listPrice;
                                    ?>
                                        <tr class="product-row hover:bg-gray-50 transition-colors" data-product-id="<?= (int) $product['id'] ?>">
                                            <td class="px-3 py-2.5 align-middle">
                                                <input type="checkbox" class="product-checkbox h-4 w-4 rounded border-gray-300 text-teal-600 focus:ring-teal-500" value="<?= (int) $product['id'] ?>" onchange="updateSelection()">
                                            </td>
                                            <td class="px-3 py-2.5 align-middle min-w-[12rem]">
                                                <p class="font-medium text-gray-900 leading-snug"><?= htmlspecialchars($product['name']) ?></p>
                                                <p class="text-xs text-gray-500 mt-0.5">
                                                    <?= htmlspecialchars((string) ($product['barcode'] ?? '')) ?>
                                                    <?php if (!empty($product['category'])): ?>
                                                        <span class="text-gray-300 mx-1">·</span><?= htmlspecialchars($product['category']) ?>
                                                    <?php endif; ?>
                                                </p>
                                            </td>
                                            <td class="px-3 py-2.5 align-middle whitespace-nowrap">
                                                <?php if ($isActive && in_array(productDiscountType($product), ['percent', 'fixed'], true)): ?>
                                                    <div class="font-semibold text-teal-800">N$<?= number_format($salePrice, 2) ?></div>
                                                    <div class="text-xs text-gray-400 line-through">N$<?= number_format($listPrice, 2) ?></div>
                                                <?php elseif ($isActive && productDiscountType($product) === 'multibuy'): ?>
                                                    <div class="font-semibold text-teal-800">N$<?= number_format($listPrice, 2) ?></div>
                                                    <div class="text-xs text-teal-700"><?= htmlspecialchars($dealLabel) ?></div>
                                                <?php else: ?>
                                                    <span class="text-gray-800">N$<?= number_format((float) $product['price'], 2) ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-3 py-2.5 align-middle text-gray-700"><?= htmlspecialchars((string) $product['quantity']) ?></td>
                                            <td class="px-3 py-2.5 align-middle">
                                                <?php if ($hasDeal && $dealLabel !== ''): ?>
                                                    <div class="space-y-1">
                                                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-semibold bg-red-50 text-red-700 border border-red-100">
                                                            <?= htmlspecialchars($dealLabel) ?>
                                                        </span>
                                                        <div class="text-xs text-gray-500">
                                                            <?= htmlspecialchars($dateRangeLabel) ?>
                                                        </div>
                                                        <?php if ($qtyLimit > 0): ?>
                                                            <div class="text-xs <?= $qtyReached ? 'text-red-600 font-medium' : 'text-gray-500' ?>">
                                                                Qty sold: <?= $qtySold ?> / <?= $qtyLimit ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <div class="text-xs text-gray-400">No qty limit</div>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="text-gray-400">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-3 py-2.5 align-middle">
                                                <?php if ($qtyReached): ?>
                                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-red-50 text-red-700 border border-red-100">
                                                        <i class="fas fa-ban text-[10px]"></i> Qty finished
                                                    </span>
                                                <?php elseif ($isActive): ?>
                                                    <span class="inline-flex items-center gap-1.5 px-2 py-0.5 rounded-full text-xs font-medium bg-teal-50 text-teal-800 border border-teal-100">
                                                        <span class="w-1.5 h-1.5 rounded-full bg-teal-500"></span> Active
                                                    </span>
                                                <?php elseif ($isScheduled): ?>
                                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-sky-50 text-sky-800 border border-sky-100">
                                                        <i class="fas fa-clock text-[10px]"></i> Scheduled
                                                    </span>
                                                <?php elseif ($isExpired): ?>
                                                    <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600 border border-gray-200">
                                                        Expired
                                                    </span>
                                                <?php else: ?>
                                                    <span class="text-xs text-gray-400">None</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Sticky selection bar -->
    <div id="selection-bar" class="fixed bottom-0 left-0 right-0 lg:left-64 z-40 px-4 pb-4 pointer-events-none">
        <div class="pointer-events-auto mx-auto max-w-4xl rounded-xl border border-teal-200 bg-white shadow-lg px-4 py-3 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <div>
                <p class="text-sm font-semibold text-gray-900"><span id="selected-count">0</span> selected</p>
                <p class="text-xs text-gray-500">Apply a new discount or clear existing ones</p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button" onclick="deselectAll()" class="px-3 py-2 text-sm border border-gray-300 rounded-lg text-gray-700 hover:bg-gray-50">
                    Clear selection
                </button>
                <button type="button" onclick="showRemoveDiscountModal()" class="px-3 py-2 text-sm bg-red-600 hover:bg-red-700 text-white rounded-lg">
                    <i class="fas fa-trash-alt mr-1.5"></i>Remove
                </button>
                <button type="button" onclick="showApplyDiscountModal()" class="px-3 py-2 text-sm bg-teal-700 hover:bg-teal-800 text-white rounded-lg">
                    <i class="fas fa-tag mr-1.5"></i>Apply discount
                </button>
            </div>
        </div>
    </div>

    <!-- Apply modal -->
    <div id="apply-discount-modal" class="discount-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="apply-discount-title" hidden
         onclick="if (event.target === this) closeAllDiscountModals();">
        <div class="discount-modal-panel" onclick="event.stopPropagation();">
            <form method="POST" action="">
                <input type="hidden" name="action" value="apply_discount">
                <div id="product-ids-container"></div>
                <div class="px-5 py-4 border-b border-gray-100">
                    <h3 id="apply-discount-title" class="text-lg font-semibold text-gray-900">Apply discount</h3>
                    <p class="text-sm text-gray-500 mt-0.5">Will update <span id="modal-product-count" class="font-semibold text-teal-800">0</span> product(s)</p>
                </div>
                <div class="px-5 py-4 space-y-4">
                    <div>
                        <span class="block text-sm font-medium text-gray-700 mb-2">Deal type</span>
                        <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                            <label class="relative flex cursor-pointer rounded-lg border border-gray-200 p-3 hover:border-teal-400 has-[:checked]:border-teal-600 has-[:checked]:bg-teal-50">
                                <input type="radio" name="deal_type" value="percent" class="sr-only" checked onchange="toggleDealTypeFields()">
                                <span class="text-sm font-medium text-gray-800">% off each</span>
                            </label>
                            <label class="relative flex cursor-pointer rounded-lg border border-gray-200 p-3 hover:border-teal-400 has-[:checked]:border-teal-600 has-[:checked]:bg-teal-50">
                                <input type="radio" name="deal_type" value="fixed" class="sr-only" onchange="toggleDealTypeFields()">
                                <span class="text-sm font-medium text-gray-800">N$ off each</span>
                            </label>
                            <label class="relative flex cursor-pointer rounded-lg border border-gray-200 p-3 hover:border-teal-400 has-[:checked]:border-teal-600 has-[:checked]:bg-teal-50">
                                <input type="radio" name="deal_type" value="multibuy" class="sr-only" onchange="toggleDealTypeFields()">
                                <span class="text-sm font-medium text-gray-800">Buy X for Y</span>
                            </label>
                        </div>
                    </div>
                    <div id="deal-fields-percent">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Discount %</label>
                        <input type="number" name="discount_percent" min="0.1" max="100" step="0.1"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                            placeholder="e.g. 15">
                    </div>
                    <div id="deal-fields-fixed" class="hidden">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Amount off each unit (N$)</label>
                        <input type="number" name="discount_fixed" min="0.01" step="0.01"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                            placeholder="e.g. 5">
                        <p class="text-xs text-gray-500 mt-1">Subtracts this amount from the shelf price per unit (cannot go below N$0).</p>
                    </div>
                    <div id="deal-fields-multibuy" class="hidden space-y-3">
                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Buy quantity</label>
                                <input type="number" name="bundle_qty" min="2" step="1"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                    placeholder="e.g. 2">
                            </div>
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Total price (N$)</label>
                                <input type="number" name="bundle_price" min="0.01" step="0.01"
                                    class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                                    placeholder="e.g. 30">
                            </div>
                        </div>
                        <p class="text-xs text-gray-500">Example: buy 2 for N$30 — units not in a full set use the normal shelf price.</p>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Starts <span class="text-gray-400 font-normal">(optional)</span></label>
                            <input type="date" name="start_date"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Ends <span class="text-gray-400 font-normal">(optional)</span></label>
                            <input type="date" name="end_date"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                        </div>
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700 mb-1">Quantity limit <span class="text-gray-400 font-normal">(optional)</span></label>
                        <input type="number" name="qty_limit" min="1" step="1"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500"
                            placeholder="Leave blank for no limit">
                        <p class="text-xs text-gray-500 mt-1">Discount turns off after this many units are sold.</p>
                    </div>
                </div>
                <div class="px-5 py-4 bg-gray-50 flex justify-end gap-2">
                    <button type="button" onclick="closeAllDiscountModals()" class="px-4 py-2 text-sm border border-gray-300 rounded-lg text-gray-700 hover:bg-white">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm bg-teal-700 hover:bg-teal-800 text-white rounded-lg font-medium">Save discount</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Remove modal -->
    <div id="remove-discount-modal" class="discount-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="remove-discount-title" hidden
         onclick="if (event.target === this) closeAllDiscountModals();">
        <div class="discount-modal-panel" onclick="event.stopPropagation();">
            <form method="POST" action="">
                <input type="hidden" name="action" value="remove_discount">
                <div id="remove-product-ids-container"></div>
                <div class="px-5 py-4 border-b border-gray-100">
                    <h3 id="remove-discount-title" class="text-lg font-semibold text-gray-900">Remove discount</h3>
                    <p class="text-sm text-gray-500 mt-0.5">Clear discount on <span id="remove-modal-product-count" class="font-semibold">0</span> product(s)?</p>
                </div>
                <div class="px-5 py-4 text-sm text-gray-600">
                    This clears the deal (% off, N$ off, or buy X for Y), dates, quantity limit, and sold counter. Shelf prices stay the same.
                </div>
                <div class="px-5 py-4 bg-gray-50 flex justify-end gap-2">
                    <button type="button" onclick="closeAllDiscountModals()" class="px-4 py-2 text-sm border border-gray-300 rounded-lg text-gray-700 hover:bg-white">Cancel</button>
                    <button type="submit" class="px-4 py-2 text-sm bg-red-600 hover:bg-red-700 text-white rounded-lg font-medium">Remove</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function updateSelection() {
            const checked = document.querySelectorAll('.product-checkbox:checked');
            const count = checked.length;
            document.getElementById('selected-count').textContent = count;
            document.getElementById('header-apply-btn').disabled = count === 0;

            const bar = document.getElementById('selection-bar');
            if (count > 0) bar.classList.add('visible');
            else bar.classList.remove('visible');

            document.querySelectorAll('.product-row').forEach((row) => {
                const cb = row.querySelector('.product-checkbox');
                row.classList.toggle('selected', !!(cb && cb.checked));
            });

            const all = document.querySelectorAll('.product-checkbox');
            const master = document.getElementById('select-all-checkbox');
            master.checked = all.length > 0 && Array.from(all).every((cb) => cb.checked);
            master.indeterminate = count > 0 && count < all.length;
        }

        function toggleSelectAll(master) {
            document.querySelectorAll('.product-checkbox').forEach((cb) => { cb.checked = master.checked; });
            updateSelection();
        }

        function selectAll() {
            document.querySelectorAll('.product-checkbox').forEach((cb) => { cb.checked = true; });
            updateSelection();
        }

        function deselectAll() {
            document.querySelectorAll('.product-checkbox').forEach((cb) => { cb.checked = false; });
            document.getElementById('select-all-checkbox').checked = false;
            document.getElementById('select-all-checkbox').indeterminate = false;
            updateSelection();
        }

        function getSelectedIds() {
            return Array.from(document.querySelectorAll('.product-checkbox:checked')).map((cb) => cb.value);
        }

        function fillHiddenIds(containerId, ids) {
            const container = document.getElementById(containerId);
            container.innerHTML = '';
            ids.forEach((id) => {
                const input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'product_ids[]';
                input.value = id;
                container.appendChild(input);
            });
        }

        function closeAllDiscountModals() {
            document.querySelectorAll('.discount-modal-backdrop').forEach((el) => {
                el.classList.remove('is-open');
                el.setAttribute('hidden', '');
            });
            document.body.classList.remove('discount-modal-open');
        }

        function openDiscountModal(modalId) {
            closeAllDiscountModals();
            const modal = document.getElementById(modalId);
            if (!modal) {
                return;
            }
            modal.removeAttribute('hidden');
            modal.classList.add('is-open');
            document.body.classList.add('discount-modal-open');
        }

        function toggleDealTypeFields() {
            const dealType = document.querySelector('input[name="deal_type"]:checked')?.value || 'percent';
            const percentWrap = document.getElementById('deal-fields-percent');
            const fixedWrap = document.getElementById('deal-fields-fixed');
            const multibuyWrap = document.getElementById('deal-fields-multibuy');
            const percentInput = document.querySelector('input[name="discount_percent"]');
            const fixedInput = document.querySelector('input[name="discount_fixed"]');
            if (percentWrap) {
                percentWrap.classList.toggle('hidden', dealType !== 'percent');
            }
            if (fixedWrap) {
                fixedWrap.classList.toggle('hidden', dealType !== 'fixed');
            }
            if (multibuyWrap) {
                multibuyWrap.classList.toggle('hidden', dealType !== 'multibuy');
            }
            if (percentInput) {
                percentInput.required = dealType === 'percent';
            }
            if (fixedInput) {
                fixedInput.required = dealType === 'fixed';
            }
        }

        function showApplyDiscountModal() {
            const ids = getSelectedIds();
            if (!ids.length) {
                return;
            }
            fillHiddenIds('product-ids-container', ids);
            document.getElementById('modal-product-count').textContent = ids.length;
            const percentRadio = document.querySelector('input[name="deal_type"][value="percent"]');
            if (percentRadio) {
                percentRadio.checked = true;
            }
            toggleDealTypeFields();
            openDiscountModal('apply-discount-modal');
        }

        function showRemoveDiscountModal() {
            const ids = getSelectedIds();
            if (!ids.length) {
                return;
            }
            fillHiddenIds('remove-product-ids-container', ids);
            document.getElementById('remove-modal-product-count').textContent = ids.length;
            openDiscountModal('remove-discount-modal');
        }

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                closeAllDiscountModals();
            }
        });
    </script>
</body>
</html>
