<?php
/**
 * Restock levels hub — set $restockRoleFolder = 'admin'|'manager' before include.
 */
if (!isset($restockRoleFolder)) {
    $restockRoleFolder = isset($roleFolder) ? $roleFolder : 'admin';
}

session_start();
date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header('Location: ../');
    exit();
}

$pdo = new PDO('sqlite:../active.db');
$activationStatus = $pdo->query("SELECT COUNT(*) FROM software_keys WHERE is_used = 1")->fetchColumn();
if ($activationStatus == 0) {
    header('Location: settings');
    exit();
}

try {
    $db = new PDO('sqlite:../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die('Database connection failed: ' . $e->getMessage());
}

require_once __DIR__ . '/restock_levels_lib.php';

$flash = (string) ($_SESSION['restock_flash'] ?? '');
$flashErr = (string) ($_SESSION['restock_flash_err'] ?? '');
unset($_SESSION['restock_flash'], $_SESSION['restock_flash_err']);

$smartDefaults = [
    'analysis_days' => 30,
    'lead_time_days' => 7,
    'safety_factor' => 1.5,
    'min_level' => 1,
    'max_level' => 0,
    'no_sales_strategy' => 'buffer_on_hand',
    'buffer_on_hand_pct' => 0.15,
];

function restockSmartOptsFromPost(array $smartDefaults): array
{
    return [
        'analysis_days' => (int) ($_POST['analysis_days'] ?? $smartDefaults['analysis_days']),
        'lead_time_days' => (int) ($_POST['lead_time_days'] ?? $smartDefaults['lead_time_days']),
        'safety_factor' => (float) ($_POST['safety_factor'] ?? $smartDefaults['safety_factor']),
        'min_level' => (int) ($_POST['min_level'] ?? $smartDefaults['min_level']),
        'max_level' => (int) ($_POST['max_level'] ?? $smartDefaults['max_level']),
        'no_sales_strategy' => (string) ($_POST['no_sales_strategy'] ?? $smartDefaults['no_sales_strategy']),
        'buffer_on_hand_pct' => (float) ($_POST['buffer_on_hand_pct'] ?? $smartDefaults['buffer_on_hand_pct']),
    ];
}

function restockBuildRedirect(?string $category, string $search): string
{
    $q = [];
    if ($category !== null && $category !== '') {
        $q['category'] = $category;
    }
    if (trim($search) !== '') {
        $q['q'] = trim($search);
    }
  return 'restock_levels' . ($q !== [] ? '?' . http_build_query($q) : '');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $redirectCategory = trim((string) ($_POST['redirect_category'] ?? $_GET['category'] ?? ''));
    $searchQ = trim((string) ($_POST['redirect_q'] ?? $_GET['q'] ?? ''));
    $redirect = restockBuildRedirect($redirectCategory !== '' ? $redirectCategory : null, $searchQ);

    if ($action === 'smart_preview') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $ids = $_POST['product_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $ids = array_values(array_filter(array_map('intval', $ids)));
            $scope = (string) ($_POST['scope'] ?? 'selected');
            if ($scope === 'category' && $redirectCategory !== '') {
                $prods = restockListProducts($db, $redirectCategory, $searchQ);
                $ids = array_map(static fn($p) => (int) $p['id'], $prods);
            } elseif ($scope === 'all') {
                $ids = [];
            }
            $opts = restockSmartOptsFromPost($smartDefaults);
            $result = restockApplySmartGenerate($db, $ids, $opts, true);
            echo json_encode(['ok' => true, 'preview' => $result['preview'], 'count' => count($result['preview'])]);
        } catch (Throwable $e) {
            echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
        }
        exit();
    }

    try {
        if ($action === 'save_levels') {
            $levels = $_POST['restock'] ?? [];
            if (!is_array($levels)) {
                throw new RuntimeException('No restock values submitted.');
            }
            $map = [];
            foreach ($levels as $id => $val) {
                $map[(int) $id] = (int) $val;
            }
            $n = restockSaveLevels($db, $map);
            $_SESSION['restock_flash'] = $n > 0
                ? "Saved restock levels for $n product(s)."
                : 'No changes were needed.';
        } elseif ($action === 'bulk_adjust') {
            $ids = $_POST['product_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $op = (string) ($_POST['bulk_operation'] ?? 'set');
            $val = $_POST['bulk_value'] ?? 0;
            $n = restockBulkAdjust($db, $ids, $op, $val);
            if ($n === 0) {
                throw new RuntimeException('Select at least one product for bulk adjust.');
            }
            $_SESSION['restock_flash'] = "Updated restock level on $n product(s).";
        } elseif ($action === 'smart_generate') {
            $ids = $_POST['product_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $ids = array_values(array_filter(array_map('intval', $ids)));
            $scope = (string) ($_POST['scope'] ?? 'selected');
            if ($scope === 'category' && $redirectCategory !== '') {
                $prods = restockListProducts($db, $redirectCategory, $searchQ);
                $ids = array_map(static fn($p) => (int) $p['id'], $prods);
            } elseif ($scope === 'all') {
                $ids = [];
            } elseif ($scope === 'selected' && $ids === []) {
                throw new RuntimeException('Select products or choose a broader scope.');
            }
            $opts = restockSmartOptsFromPost($smartDefaults);
            $result = restockApplySmartGenerate($db, $ids, $opts, false);
            $_SESSION['restock_flash'] = 'Smart restock applied to ' . $result['updated'] . ' product(s).';
        } else {
            throw new RuntimeException('Invalid action.');
        }
    } catch (Throwable $e) {
        $_SESSION['restock_flash_err'] = $e->getMessage();
    }
    header('Location: ' . $redirect);
    exit();
}

$viewCategory = trim((string) ($_GET['category'] ?? ''));
$searchQ = trim((string) ($_GET['q'] ?? ''));
$viewAll = isset($_GET['view']) && $_GET['view'] === 'all';

$categorySummaries = restockListCategorySummaries($db);

$totals = ['products' => 0, 'low' => 0, 'zero' => 0];
foreach ($categorySummaries as $c) {
    $totals['products'] += $c['product_count'];
    $totals['low'] += $c['low_count'];
    $totals['zero'] += $c['zero_restock_count'];
}

$products = [];
$salesStats = [];
$suggestedById = [];
if ($viewCategory !== '' || $viewAll) {
    $catFilter = $viewAll ? null : $viewCategory;
    if (!$viewAll && $viewCategory !== '') {
        $found = false;
        foreach ($categorySummaries as $c) {
            if (strcasecmp($c['category'], $viewCategory) === 0) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            $_SESSION['restock_flash_err'] = 'Category not found.';
            header('Location: restock_levels');
            exit();
        }
    }
    $products = restockListProducts($db, $catFilter, $searchQ);
    $salesStats = restockFetchSalesStats($db, $smartDefaults['analysis_days']);
    $opts = $smartDefaults;
    $byCat = [];
    foreach ($products as $p) {
        $cat = trim((string) ($p['category'] ?? ''));
        if ($cat === '') {
            $cat = 'Uncategorized';
        }
        $id = (int) $p['id'];
        $avg = $salesStats[$id]['daily_avg'] ?? 0.0;
        if ($avg > 0) {
            $byCat[$cat][] = $avg;
        }
    }
    $categoryMedians = [];
    foreach ($byCat as $cat => $avgs) {
        sort($avgs);
        $n = count($avgs);
        $categoryMedians[$cat] = $n % 2 === 1
            ? $avgs[(int) floor($n / 2)]
            : ($avgs[$n / 2 - 1] + $avgs[$n / 2]) / 2;
    }
    foreach ($products as $p) {
        $id = (int) $p['id'];
        $cat = trim((string) ($p['category'] ?? ''));
        if ($cat === '') {
            $cat = 'Uncategorized';
        }
        $suggestedById[$id] = restockSmartLevelForProduct(
            $p,
            $salesStats[$id] ?? null,
            $categoryMedians[$cat] ?? null,
            $opts
        );
    }
}

$pageTitle = 'Restock levels';
$menuBackHref = $restockRoleFolder === 'manager' ? 'manager-center' : 'admin-center';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Restock levels - POS System</title>
    <script src="../navigation.js?v=rl1" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <link rel="stylesheet" href="../src/font-awesome/css/all.min.css">
    <style>
        .rl-table-row { transition: background-color 0.15s ease; }
        .rl-table-row:hover { background-color: #f9fafb; }
        .rl-selected-row { background-color: #fff7ed !important; }
        .modal-overlay { position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 9999; display: flex; align-items: center; justify-content: center; opacity: 0; visibility: hidden; transition: all 0.2s ease; }
        .modal-overlay.active { opacity: 1; visibility: visible; }
        .modal-panel { background: white; border-radius: 1rem; width: 95%; max-width: 32rem; max-height: 90vh; overflow-y: auto; transform: scale(0.96); transition: transform 0.2s ease; }
        .modal-panel.modal-wide { max-width: 44rem; }
        .modal-overlay.active .modal-panel { transform: scale(1); }
        .hamburger { display: flex; flex-direction: column; cursor: pointer; padding: 8px; z-index: 10000; position: relative; }
        .hamburger span { width: 25px; height: 3px; background-color: #333; margin: 3px 0; transition: 0.3s; border-radius: 2px; }
        .sidebar-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 80; }
        .sidebar-overlay.active { display: block; }
        .restock-input { width: 5rem; text-align: right; }
        @media (max-width: 1023px) {
            #sidebar { transform: translateX(-100%); transition: transform 0.3s ease; }
            #sidebar.open { transform: translateX(0); }
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
    <div class="flex min-h-screen">
        <?php include __DIR__ . '/../' . $restockRoleFolder . '/sidebar.php'; ?>

        <div class="content flex-1 lg:ml-64">
            <div class="lg:hidden bg-white shadow-sm p-4 flex items-center justify-between sticky top-0 z-50">
                <a href="<?= htmlspecialchars($menuBackHref, ENT_QUOTES, 'UTF-8') ?>" class="text-amber-700 hover:text-amber-900 p-1" aria-label="Back to Menu">
                    <i class="fas fa-arrow-left"></i>
                </a>
                <h1 class="text-lg font-semibold text-gray-800">Restock levels</h1>
                <div class="hamburger" onclick="toggleSidebar()">
                    <span></span><span></span><span></span>
                </div>
            </div>

            <main class="p-4 lg:p-6">
                <div class="mb-4">
                    <a href="<?= htmlspecialchars($menuBackHref, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 text-sm font-medium text-amber-700 hover:text-amber-900 no-underline">
                        <i class="fas fa-arrow-left"></i> Back to Menu
                    </a>
                </div>
                <?php if ($flash !== ''): ?>
                    <div class="mb-4 p-3 rounded-lg bg-teal-50 text-teal-800 text-sm"><?= htmlspecialchars($flash) ?></div>
                <?php endif; ?>
                <?php if ($flashErr !== ''): ?>
                    <div class="mb-4 p-3 rounded-lg bg-red-50 text-red-800 text-sm"><?= htmlspecialchars($flashErr) ?></div>
                <?php endif; ?>

                <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div class="min-w-0 flex-1">
                        <?php if ($viewCategory !== '' || $viewAll): ?>
                            <a href="restock_levels" class="inline-flex items-center gap-1 text-sm text-amber-700 hover:text-amber-900 mb-2">
                                <i class="fas fa-arrow-left"></i> All categories
                            </a>
                            <h1 class="text-2xl lg:text-3xl font-bold text-gray-800 mb-2">
                                <?= $viewAll ? 'All products' : htmlspecialchars($viewCategory) ?>
                            </h1>
                            <p class="text-gray-600"><?= count($products) ?> products — edit restock levels in bulk or use smart suggestions</p>
                        <?php else: ?>
                            <h1 class="text-2xl lg:text-3xl font-bold text-gray-800 mb-2">Restock levels</h1>
                            <p class="text-gray-600">Set minimum stock alerts by category. Use smart analysis from recent sales to auto-fill levels.</p>
                        <?php endif; ?>
                    </div>
                    <?php if ($viewCategory !== '' || $viewAll): ?>
                    <form method="get" class="w-full sm:w-72 shrink-0 flex gap-2">
                        <?php if (!$viewAll): ?>
                            <input type="hidden" name="category" value="<?= htmlspecialchars($viewCategory, ENT_QUOTES, 'UTF-8') ?>">
                        <?php else: ?>
                            <input type="hidden" name="view" value="all">
                        <?php endif; ?>
                        <div class="relative flex-1">
                            <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm pointer-events-none"></i>
                            <input type="search" name="q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>"
                                class="w-full pl-9 pr-3 py-2.5 text-sm border border-gray-300 rounded-lg bg-white shadow-sm focus:outline-none focus:ring-2 focus:ring-amber-500"
                                placeholder="Search products..." autocomplete="off">
                        </div>
                        <button type="submit" class="px-3 py-2 text-sm bg-white border border-gray-200 rounded-lg hover:bg-gray-50">Go</button>
                    </form>
                    <?php endif; ?>
                </div>

                <?php if ($viewCategory === '' && !$viewAll): ?>
                <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-6">
                    <div class="bg-white rounded-xl border border-gray-100 p-4 shadow-sm">
                        <p class="text-xs text-gray-500 mb-1">Products</p>
                        <p class="text-2xl font-bold text-gray-800"><?= (int) $totals['products'] ?></p>
                    </div>
                    <div class="bg-white rounded-xl border border-gray-100 p-4 shadow-sm">
                        <p class="text-xs text-gray-500 mb-1">At / below restock</p>
                        <p class="text-2xl font-bold text-red-600"><?= (int) $totals['low'] ?></p>
                    </div>
                    <div class="bg-white rounded-xl border border-gray-100 p-4 shadow-sm">
                        <p class="text-xs text-gray-500 mb-1">No restock set</p>
                        <p class="text-2xl font-bold text-amber-600"><?= (int) $totals['zero'] ?></p>
                    </div>
                    <a href="restock_levels?view=all" class="bg-amber-50 hover:bg-amber-100 rounded-xl border border-amber-100 p-4 shadow-sm transition-colors no-underline">
                        <p class="text-xs text-amber-800 mb-1">Bulk edit</p>
                        <p class="text-sm font-semibold text-amber-900 flex items-center gap-2">
                            All products
                            <i class="fas fa-arrow-right text-xs"></i>
                        </p>
                    </a>
                </div>

                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                    <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                        <h2 class="text-lg font-semibold text-gray-800">By category</h2>
                        <a href="inventory" class="inline-flex items-center px-3 py-2 text-sm text-gray-700 border border-gray-200 rounded-lg bg-white hover:bg-gray-50">Open inventory</a>
                    </div>
                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="min-w-full text-sm divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Category</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Products</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Low stock</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">No level</th>
                                    <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase"></th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                            <?php foreach ($categorySummaries as $row):
                                $url = '?category=' . urlencode($row['category']);
                            ?>
                                <tr class="rl-table-row cursor-pointer" onclick="window.location.href=<?= json_encode('restock_levels' . $url) ?>">
                                    <td class="px-4 py-3 font-medium text-gray-900">
                                        <span class="inline-flex items-center gap-2">
                                            <span class="w-8 h-8 bg-amber-100 rounded-lg flex items-center justify-center"><i class="fas fa-layer-group text-amber-600 text-xs"></i></span>
                                            <?= htmlspecialchars($row['category']) ?>
                                        </span>
                                    </td>
                                    <td class="px-4 py-3 text-right text-gray-700"><?= (int) $row['product_count'] ?></td>
                                    <td class="px-4 py-3 text-right <?= $row['low_count'] > 0 ? 'text-red-600 font-medium' : 'text-gray-500' ?>"><?= (int) $row['low_count'] ?></td>
                                    <td class="px-4 py-3 text-right text-gray-700"><?= (int) $row['zero_restock_count'] ?></td>
                                    <td class="px-4 py-3 text-right" onclick="event.stopPropagation()">
                                        <a href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>" class="text-sm text-amber-700 hover:text-amber-900 font-medium no-underline">Edit levels</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php else: ?>

                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-4 mb-4 flex flex-wrap gap-2 items-center">
                    <button type="button" onclick="openBulkModal()" class="inline-flex items-center gap-2 px-3 py-2 text-sm border border-gray-200 rounded-lg hover:bg-gray-50">
                        <i class="fas fa-sliders-h"></i> Bulk adjust selected
                    </button>
                    <button type="button" onclick="openSmartModal()" class="inline-flex items-center gap-2 px-3 py-2 text-sm bg-amber-600 text-white rounded-lg hover:bg-amber-700">
                        <i class="fas fa-magic"></i> Smart generate
                    </button>
                    <button type="button" onclick="applyAllSuggestions()" class="inline-flex items-center gap-2 px-3 py-2 text-sm border border-amber-200 text-amber-800 rounded-lg hover:bg-amber-50">
                        <i class="fas fa-fill-drip"></i> Copy suggestions into fields
                    </button>
                    <span class="text-xs text-gray-500 ml-auto">Suggestions use last <?= (int) $smartDefaults['analysis_days'] ?> days of sales</span>
                </div>

                <?php if ($products === []): ?>
                    <div class="text-center py-12 text-gray-500 bg-white rounded-xl border">No products found.</div>
                <?php else: ?>
                <form method="post" id="restockLevelsForm">
                    <input type="hidden" name="action" value="save_levels">
                    <input type="hidden" name="redirect_category" value="<?= htmlspecialchars($viewAll ? '' : $viewCategory, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="redirect_q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="overflow-x-auto bg-white rounded-xl border border-gray-200 shadow-sm">
                        <table class="min-w-full text-sm divide-y divide-gray-200">
                            <thead class="bg-gray-50 sticky top-0 z-10">
                                <tr>
                                    <th class="px-3 py-2 w-10"><input type="checkbox" id="selectAllProducts" class="rounded border-gray-300 text-amber-600 focus:ring-amber-500"></th>
                                    <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase">Product</th>
                                    <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 uppercase">On hand</th>
                                    <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 uppercase">Restock level</th>
                                    <th class="px-3 py-2 text-right text-xs font-medium text-gray-500 uppercase">Smart tip</th>
                                    <th class="px-3 py-2 text-center text-xs font-medium text-gray-500 uppercase">Status</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                            <?php foreach ($products as $p):
                                $id = (int) $p['id'];
                                $qty = (int) ($p['quantity'] ?? 0);
                                $restock = (int) ($p['restock_level'] ?? 0);
                                $sug = $suggestedById[$id] ?? ['suggested' => $restock, 'reason' => '', 'daily_avg' => 0];
                                $isLow = $restock > 0 && $qty <= $restock;
                                $isZero = $restock === 0;
                            ?>
                                <tr class="rl-table-row" data-product-id="<?= $id ?>" data-suggested="<?= (int) $sug['suggested'] ?>">
                                    <td class="px-3 py-2">
                                        <input type="checkbox" name="product_ids[]" value="<?= $id ?>" class="rl-product-cb rounded border-gray-300 text-amber-600 focus:ring-amber-500">
                                    </td>
                                    <td class="px-3 py-2">
                                        <span class="font-medium text-gray-900"><?= htmlspecialchars($p['name']) ?></span>
                                        <?php if (trim((string)($p['category'] ?? '')) !== ''): ?>
                                            <span class="block text-xs text-gray-500"><?= htmlspecialchars($p['category']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="px-3 py-2 text-right text-gray-700"><?= number_format($qty, 0) ?></td>
                                    <td class="px-3 py-2 text-right">
                                        <input type="number" min="0" step="1" name="restock[<?= $id ?>]" value="<?= $restock ?>"
                                            class="restock-input border border-gray-300 rounded-md px-2 py-1 text-sm focus:ring-amber-500 focus:border-amber-500 rl-restock-field">
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <button type="button" class="text-amber-700 hover:text-amber-900 text-sm font-medium"
                                            title="<?= htmlspecialchars($sug['reason'], ENT_QUOTES, 'UTF-8') ?>"
                                            onclick="setRestockField(<?= $id ?>, <?= (int) $sug['suggested'] ?>)">
                                            <?= (int) $sug['suggested'] ?>
                                        </button>
                                        <span class="block text-xs text-gray-400"><?= number_format($sug['daily_avg'], 2) ?>/day</span>
                                    </td>
                                    <td class="px-3 py-2 text-center">
                                        <?php if ($isZero): ?>
                                            <span class="text-xs px-2 py-0.5 rounded-full bg-gray-100 text-gray-600">Not set</span>
                                        <?php elseif ($isLow): ?>
                                            <span class="text-xs px-2 py-0.5 rounded-full bg-red-100 text-red-700">Low</span>
                                        <?php else: ?>
                                            <span class="text-xs px-2 py-0.5 rounded-full bg-green-100 text-green-700">OK</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-4 flex justify-end">
                        <button type="submit" class="inline-flex items-center gap-2 px-5 py-2.5 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700">
                            <i class="fas fa-save"></i> Save all changes
                        </button>
                    </div>
                </form>

                <form method="post" id="bulkAdjustForm" class="hidden">
                    <input type="hidden" name="action" value="bulk_adjust">
                    <input type="hidden" name="redirect_category" value="<?= htmlspecialchars($viewAll ? '' : $viewCategory, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="redirect_q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="bulk_operation" id="bulkOperationField" value="set">
                    <input type="hidden" name="bulk_value" id="bulkValueField" value="0">
                    <div id="bulkHiddenIds"></div>
                </form>

                <form method="post" id="smartGenerateForm">
                    <input type="hidden" name="action" value="smart_generate">
                    <input type="hidden" name="redirect_category" value="<?= htmlspecialchars($viewAll ? '' : $viewCategory, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="redirect_q" value="<?= htmlspecialchars($searchQ, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="scope" id="smartScopeField" value="selected">
                    <div id="smartHiddenIds"></div>
                </form>
                <?php endif; ?>
                <?php endif; ?>
            </main>
        </div>
    </div>

    <div id="bulkModal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-panel p-6">
            <h3 class="text-lg font-semibold text-gray-800 mb-4">Bulk adjust restock levels</h3>
            <p class="text-sm text-gray-600 mb-4">Applies to checked products only.</p>
            <div class="space-y-3">
                <label class="block text-sm font-medium text-gray-700">Operation</label>
                <select id="bulkOpSelect" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
                    <option value="set">Set to value</option>
                    <option value="add">Add amount</option>
                    <option value="subtract">Subtract amount</option>
                    <option value="multiply">Multiply by factor</option>
                </select>
                <label class="block text-sm font-medium text-gray-700">Value</label>
                <input type="number" step="any" id="bulkValueInput" value="10" class="w-full border border-gray-300 rounded-lg px-3 py-2 text-sm">
            </div>
            <div class="mt-6 flex justify-end gap-2">
                <button type="button" onclick="closeBulkModal()" class="px-4 py-2 text-sm border border-gray-200 rounded-lg">Cancel</button>
                <button type="button" onclick="submitBulkAdjust()" class="px-4 py-2 text-sm bg-amber-600 text-white rounded-lg hover:bg-amber-700">Apply</button>
            </div>
        </div>
    </div>

    <div id="smartModal" class="modal-overlay" role="dialog" aria-modal="true">
        <div class="modal-panel modal-wide p-6">
            <h3 class="text-lg font-semibold text-gray-800 mb-2">Smart restock analysis</h3>
            <p class="text-sm text-gray-600 mb-4">Uses recent POS sales to estimate demand, then targets enough stock to cover lead time with a safety buffer.</p>
            <hr class="border-gray-100 mb-4">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                <div>
                    <label class="block font-medium text-gray-700 mb-1">Sales lookback (days)</label>
                    <input type="number" name="analysis_days" form="smartGenerateForm" min="7" max="365" value="<?= (int) $smartDefaults['analysis_days'] ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div>
                    <label class="block font-medium text-gray-700 mb-1">Supplier lead time (days)</label>
                    <input type="number" name="lead_time_days" form="smartGenerateForm" min="1" max="90" value="<?= (int) $smartDefaults['lead_time_days'] ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div>
                    <label class="block font-medium text-gray-700 mb-1">Safety factor</label>
                    <input type="number" name="safety_factor" form="smartGenerateForm" min="1" max="5" step="0.1" value="<?= htmlspecialchars((string)$smartDefaults['safety_factor']) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                    <p class="text-xs text-gray-500 mt-1">Restock ≈ daily sales × lead time × safety</p>
                </div>
                <div>
                    <label class="block font-medium text-gray-700 mb-1">Minimum level</label>
                    <input type="number" name="min_level" form="smartGenerateForm" min="0" value="<?= (int) $smartDefaults['min_level'] ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div>
                    <label class="block font-medium text-gray-700 mb-1">Maximum cap (0 = none)</label>
                    <input type="number" name="max_level" form="smartGenerateForm" min="0" value="<?= (int) $smartDefaults['max_level'] ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                </div>
                <div>
                    <label class="block font-medium text-gray-700 mb-1">If no sales</label>
                    <select name="no_sales_strategy" form="smartGenerateForm" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                        <option value="buffer_on_hand">% of on-hand qty</option>
                        <option value="category_median">Category median demand</option>
                        <option value="keep_current">Keep current level</option>
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label class="block font-medium text-gray-700 mb-1">On-hand buffer % (no sales)</label>
                    <input type="number" name="buffer_on_hand_pct" form="smartGenerateForm" min="0" max="1" step="0.05" value="<?= htmlspecialchars((string)$smartDefaults['buffer_on_hand_pct']) ?>" class="w-full border border-gray-300 rounded-lg px-3 py-2">
                </div>
            </div>
            <div class="mt-4">
                <label class="block text-sm font-medium text-gray-700 mb-2">Apply to</label>
                <div class="flex flex-wrap gap-3 text-sm">
                    <label class="inline-flex items-center gap-2"><input type="radio" name="scope_ui" value="selected" checked onchange="document.getElementById('smartScopeField').value='selected'"> Selected products</label>
                    <?php if (!$viewAll && $viewCategory !== ''): ?>
                    <label class="inline-flex items-center gap-2"><input type="radio" name="scope_ui" value="category" onchange="document.getElementById('smartScopeField').value='category'"> This category</label>
                    <?php endif; ?>
                    <label class="inline-flex items-center gap-2"><input type="radio" name="scope_ui" value="all" onchange="document.getElementById('smartScopeField').value='all'"> Entire catalog</label>
                </div>
            </div>
            <div id="smartPreviewArea" class="mt-4 hidden border border-gray-200 rounded-lg max-h-48 overflow-y-auto text-xs divide-y"></div>
            <div class="mt-6 flex flex-wrap justify-end gap-2">
                <button type="button" onclick="closeSmartModal()" class="px-4 py-2 text-sm border border-gray-200 rounded-lg">Cancel</button>
                <button type="button" onclick="runSmartPreview()" class="px-4 py-2 text-sm border border-amber-200 text-amber-800 rounded-lg hover:bg-amber-50">Preview</button>
                <button type="button" onclick="submitSmartGenerate()" class="px-4 py-2 text-sm bg-amber-600 text-white rounded-lg hover:bg-amber-700">Apply &amp; save</button>
            </div>
        </div>
    </div>

    <script>
        function toggleSidebar() {
            document.getElementById('sidebar')?.classList.toggle('open');
            document.getElementById('sidebarOverlay')?.classList.toggle('active');
        }
        function closeSidebar() {
            document.getElementById('sidebar')?.classList.remove('open');
            document.getElementById('sidebarOverlay')?.classList.remove('active');
        }
        function selectedProductIds() {
            return Array.from(document.querySelectorAll('.rl-product-cb:checked')).map(cb => cb.value);
        }
        function setRestockField(id, val) {
            const input = document.querySelector('input[name="restock[' + id + ']"]');
            if (input) input.value = val;
        }
        function applyAllSuggestions() {
            document.querySelectorAll('tr[data-product-id]').forEach(row => {
                const id = row.getAttribute('data-product-id');
                const sug = row.getAttribute('data-suggested');
                if (id && sug !== null) setRestockField(id, sug);
            });
        }
        const selectAll = document.getElementById('selectAllProducts');
        if (selectAll) {
            selectAll.addEventListener('change', function () {
                document.querySelectorAll('.rl-product-cb').forEach(cb => { cb.checked = selectAll.checked; });
            });
        }
        function openBulkModal() {
            if (selectedProductIds().length === 0) {
                alert('Select at least one product.');
                return;
            }
            document.getElementById('bulkModal').classList.add('active');
        }
        function closeBulkModal() { document.getElementById('bulkModal').classList.remove('active'); }
        function submitBulkAdjust() {
            const ids = selectedProductIds();
            const holder = document.getElementById('bulkHiddenIds');
            holder.innerHTML = '';
            ids.forEach(id => {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'product_ids[]';
                inp.value = id;
                holder.appendChild(inp);
            });
            document.getElementById('bulkOperationField').value = document.getElementById('bulkOpSelect').value;
            document.getElementById('bulkValueField').value = document.getElementById('bulkValueInput').value;
            if (!confirm('Update restock levels for ' + ids.length + ' product(s)?')) return;
            document.getElementById('bulkAdjustForm').submit();
        }
        function openSmartModal() {
            document.getElementById('smartModal').classList.add('active');
        }
        function closeSmartModal() {
            document.getElementById('smartModal').classList.remove('active');
        }
        function collectSmartFormData(extra) {
            const fd = new FormData(document.getElementById('smartGenerateForm'));
            fd.set('action', extra.action);
            fd.set('scope', document.getElementById('smartScopeField').value);
            selectedProductIds().forEach(id => fd.append('product_ids[]', id));
            return fd;
        }
        async function runSmartPreview() {
            const scope = document.getElementById('smartScopeField').value;
            if (scope === 'selected' && selectedProductIds().length === 0) {
                alert('Select products or choose a broader scope.');
                return;
            }
            const fd = collectSmartFormData({ action: 'smart_preview' });
            const res = await fetch('restock_levels', { method: 'POST', body: fd });
            const data = await res.json();
            const area = document.getElementById('smartPreviewArea');
            if (!data.ok) {
                alert(data.error || 'Preview failed');
                return;
            }
            area.classList.remove('hidden');
            area.innerHTML = data.preview.slice(0, 50).map(row =>
                '<div class="px-3 py-2 flex justify-between gap-2"><span class="truncate">' + escapeHtml(row.name) +
                '</span><span>' + row.current + ' → <strong>' + row.suggested + '</strong></span></div>'
            ).join('') + (data.preview.length > 50 ? '<div class="px-3 py-2 text-gray-500">…and ' + (data.preview.length - 50) + ' more</div>' : '');
        }
        function escapeHtml(s) {
            return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
        }
        function submitSmartGenerate() {
            const scope = document.getElementById('smartScopeField').value;
            if (scope === 'selected' && selectedProductIds().length === 0) {
                alert('Select products or choose a broader scope.');
                return;
            }
            const holder = document.getElementById('smartHiddenIds');
            holder.innerHTML = '';
            selectedProductIds().forEach(id => {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = 'product_ids[]';
                inp.value = id;
                holder.appendChild(inp);
            });
            if (!confirm('Apply smart restock levels and save to the database?')) return;
            document.getElementById('smartGenerateForm').submit();
        }
    </script>
</body>
</html>