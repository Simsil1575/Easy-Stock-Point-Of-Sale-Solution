<?php
/**
 * Per-terminal product catalog — set $terminalCatalogRoleFolder = 'admin'|'manager' before include.
 */
if (!isset($terminalCatalogRoleFolder)) {
    $terminalCatalogRoleFolder = isset($roleFolder) ? $roleFolder : 'admin';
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

require_once __DIR__ . '/terminal_catalog_lib.php';

$flash = (string) ($_SESSION['term_cat_flash'] ?? '');
$flashErr = (string) ($_SESSION['term_cat_flash_err'] ?? '');
unset($_SESSION['term_cat_flash'], $_SESSION['term_cat_flash_err']);

$viewMacRaw = trim((string) ($_GET['mac'] ?? $_POST['mac'] ?? ''));
$viewMac = normalizeMacAddress($viewMacRaw) ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $postMac = normalizeMacAddress((string) ($_POST['mac'] ?? ''));
    $redirect = 'terminal_products';
    if ($postMac) {
        $redirect .= '?' . http_build_query(['mac' => $postMac]);
    }

    try {
        if ($postMac === null || $postMac === '') {
            throw new RuntimeException('Terminal is required.');
        }

        if ($action === 'set_mode') {
            termCatalogSetMode($db, $postMac, (string) ($_POST['catalog_mode'] ?? 'all'));
            $_SESSION['term_cat_flash'] = 'Catalog mode updated.';
        } elseif ($action === 'assign_products') {
            $count = termCatalogAssignProducts($db, $postMac, (array) ($_POST['product_ids'] ?? []));
            if ($count === 0) {
                throw new RuntimeException('No products were added. They may already be assigned directly.');
            }
            $_SESSION['term_cat_flash'] = $count . ' product(s) assigned to this terminal.';
        } elseif ($action === 'remove_products') {
            $count = termCatalogRemoveProducts($db, $postMac, (array) ($_POST['product_ids'] ?? []));
            $_SESSION['term_cat_flash'] = $count . ' direct product assignment(s) removed.';
        } elseif ($action === 'assign_categories') {
            $count = termCatalogAssignCategories($db, $postMac, (array) ($_POST['category_names'] ?? []));
            if ($count === 0) {
                throw new RuntimeException('No categories were added.');
            }
            $_SESSION['term_cat_flash'] = $count . ' categor' . ($count === 1 ? 'y' : 'ies') . ' assigned to this terminal.';
        } elseif ($action === 'remove_categories') {
            $count = termCatalogRemoveCategories($db, $postMac, (array) ($_POST['category_names'] ?? []));
            $_SESSION['term_cat_flash'] = $count . ' categor' . ($count === 1 ? 'y' : 'ies') . ' removed.';
        } else {
            throw new RuntimeException('Invalid action.');
        }
    } catch (Throwable $e) {
        $_SESSION['term_cat_flash_err'] = $e->getMessage();
    }

    header('Location: ' . $redirect);
    exit();
}

$terminals = termCatalogListTerminalRows($db);
$viewTerminal = null;
$catalogMode = 'all';
$directProducts = [];
$assignedCategories = [];
$pickerProducts = [];
$pickerCategories = [];
$visibleCount = 0;

if ($viewMac !== '') {
    $viewTerminal = getTerminalByMac($db, $viewMac);
    if (!$viewTerminal) {
        $_SESSION['term_cat_flash_err'] = 'Terminal not found. It must connect to the POS at least once before you can configure it here.';
        header('Location: terminal_products');
        exit();
    }
    $catalogMode = termCatalogGetMode($db, $viewMac);
    $directProducts = termCatalogListDirectProducts($db, $viewMac);
    $assignedCategories = termCatalogListAssignedCategories($db, $viewMac);
    $pickerProducts = termCatalogListProductsForPicker($db, $viewMac);
    $pickerCategories = termCatalogListCategoriesForPicker($db, $viewMac);
    $visibleCount = termCatalogVisibleProductCount($db, $viewMac);
}

$totalProducts = (int) $db->query('SELECT COUNT(*) FROM products')->fetchColumn();
$pageTitle = 'Terminal products';
$menuBackHref = $terminalCatalogRoleFolder === 'manager' ? 'manager-center' : 'admin-center';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Terminal products - POS System</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <link rel="stylesheet" href="../src/font-awesome/css/all.min.css">
    <style>
        .term-table-row { cursor: pointer; transition: background-color 0.15s ease; }
        .term-table-row:hover { background-color: #f9fafb; }
        .term-selectable-row { cursor: pointer; }
        .term-selectable-row:hover { background-color: #f9fafb; }
        .hamburger { display: flex; flex-direction: column; cursor: pointer; padding: 8px; z-index: 10000; position: relative; }
        .hamburger span { width: 25px; height: 3px; background-color: #333; margin: 3px 0; transition: 0.3s; border-radius: 2px; }
        .sidebar-overlay { display: none; position: fixed; inset: 0; background: rgba(0,0,0,0.5); z-index: 80; }
        .sidebar-overlay.active { display: block; }
        @media (max-width: 1023px) {
            #sidebar { transform: translateX(-100%); transition: transform 0.3s ease; }
            #sidebar.open { transform: translateX(0); }
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
    <div class="flex min-h-screen">
        <?php include __DIR__ . '/../' . $terminalCatalogRoleFolder . '/sidebar.php'; ?>

        <div class="content flex-1 lg:ml-64">
            <div class="lg:hidden bg-white shadow-sm p-4 flex items-center justify-between sticky top-0 z-50">
                <a href="<?= htmlspecialchars($menuBackHref, ENT_QUOTES, 'UTF-8') ?>" class="text-teal-700 hover:text-teal-900 p-1" aria-label="Back to Menu">
                    <i class="fas fa-arrow-left"></i>
                </a>
                <h1 class="text-lg font-semibold text-gray-800">Terminal products</h1>
                <div class="hamburger" onclick="toggleSidebar()">
                    <span></span><span></span><span></span>
                </div>
            </div>

            <main class="p-4 lg:p-6">
                <div class="mb-4">
                    <a href="<?= htmlspecialchars($menuBackHref, ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 text-sm font-medium text-teal-700 hover:text-teal-900 no-underline">
                        <i class="fas fa-arrow-left"></i> Back to Menu
                    </a>
                </div>
                <?php if ($flash !== ''): ?>
                    <div class="mb-4 p-3 rounded-lg bg-teal-50 text-teal-800 text-sm"><?= htmlspecialchars($flash) ?></div>
                <?php endif; ?>
                <?php if ($flashErr !== ''): ?>
                    <div class="mb-4 p-3 rounded-lg bg-red-50 text-red-800 text-sm"><?= htmlspecialchars($flashErr) ?></div>
                <?php endif; ?>

                <?php if ($viewTerminal): ?>
                    <?php
                    $label = formatTerminalLabel($viewTerminal['terminal_name'] ?? null, $viewMac);
                    ?>
                    <a href="terminal_products" class="inline-flex items-center gap-1 text-sm text-teal-700 hover:text-teal-900 mb-2">
                        <i class="fas fa-arrow-left"></i> All terminals
                    </a>
                    <h1 class="text-2xl lg:text-3xl font-bold text-gray-800 mb-1"><?= htmlspecialchars($label) ?></h1>
                    <p class="text-gray-600 text-sm mb-1 font-mono break-all"><?= htmlspecialchars($viewMac) ?></p>
                    <p class="text-gray-600 mb-6">
                        <?= $catalogMode === 'restricted'
                            ? (int) $visibleCount . ' product(s) visible on this terminal (categories + direct assignments)'
                            : 'All ' . (int) $totalProducts . ' products visible (default)' ?>
                    </p>

                    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mb-6">
                        <h2 class="text-lg font-semibold text-gray-800 mb-3">Catalog mode</h2>
                        <form method="post" class="flex flex-col sm:flex-row sm:items-end gap-3">
                            <input type="hidden" name="action" value="set_mode">
                            <input type="hidden" name="mac" value="<?= htmlspecialchars($viewMac, ENT_QUOTES, 'UTF-8') ?>">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1" for="catalog_mode">What this terminal shows</label>
                                <select id="catalog_mode" name="catalog_mode" class="border border-gray-300 rounded-lg px-3 py-2 text-sm min-w-[16rem]">
                                    <option value="all" <?= $catalogMode === 'all' ? 'selected' : '' ?>>All products</option>
                                    <option value="restricted" <?= $catalogMode === 'restricted' ? 'selected' : '' ?>>Only assigned categories &amp; products</option>
                                </select>
                            </div>
                            <button type="submit" class="px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg text-sm font-medium">Save mode</button>
                        </form>
                        <?php if ($catalogMode === 'restricted'): ?>
                            <p class="text-xs text-gray-500 mt-3">Assign whole categories and/or individual products below. Cashiers on this device only see that combined set.</p>
                        <?php endif; ?>
                    </div>

                    <?php if ($catalogMode === 'restricted'): ?>
                    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mb-6">
                        <h2 class="text-lg font-semibold text-gray-800 mb-3">Assigned categories</h2>
                        <?php if (empty($assignedCategories)): ?>
                            <p class="text-sm text-gray-500 mb-4">No categories assigned yet. Products in assigned categories appear automatically on this terminal.</p>
                        <?php else: ?>
                            <form method="post" class="mb-4">
                                <input type="hidden" name="action" value="remove_categories">
                                <input type="hidden" name="mac" value="<?= htmlspecialchars($viewMac, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="overflow-x-auto border border-gray-200 rounded-lg">
                                    <table class="min-w-full text-sm divide-y divide-gray-200">
                                        <thead class="bg-gray-50">
                                            <tr>
                                                <th class="px-3 py-2 w-10"></th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase">Category</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                        <?php foreach ($assignedCategories as $catName): ?>
                                            <tr class="term-selectable-row" onclick="toggleRowCheckbox(event, this)">
                                                <td class="px-3 py-2" onclick="event.stopPropagation()">
                                                    <input type="checkbox" name="category_names[]" value="<?= htmlspecialchars($catName, ENT_QUOTES, 'UTF-8') ?>" class="rounded border-gray-300 text-teal-600">
                                                </td>
                                                <td class="px-3 py-2 font-medium text-gray-900"><?= htmlspecialchars($catName) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="mt-3 flex justify-end">
                                    <button type="submit" class="px-3 py-1.5 text-sm border border-red-200 text-red-700 rounded-lg hover:bg-red-50" onclick="return confirm('Remove selected categories from this terminal?');">Remove selected</button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <?php if (!empty($pickerCategories)): ?>
                            <h3 class="text-sm font-semibold text-gray-800 mb-2">Add categories</h3>
                            <form method="post">
                                <input type="hidden" name="action" value="assign_categories">
                                <input type="hidden" name="mac" value="<?= htmlspecialchars($viewMac, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="border border-gray-200 rounded-lg max-h-48 overflow-y-auto divide-y divide-gray-100 mb-3">
                                    <?php foreach ($pickerCategories as $catName): ?>
                                        <label class="flex items-center gap-3 px-3 py-2 hover:bg-gray-50 cursor-pointer">
                                            <input type="checkbox" name="category_names[]" value="<?= htmlspecialchars($catName, ENT_QUOTES, 'UTF-8') ?>" class="rounded border-gray-300 text-teal-600">
                                            <span class="text-sm font-medium text-gray-900"><?= htmlspecialchars($catName) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <button type="submit" class="px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg text-sm font-medium">Add selected categories</button>
                            </form>
                        <?php elseif (empty($assignedCategories)): ?>
                            <p class="text-sm text-amber-700 bg-amber-50 border border-amber-100 rounded-lg px-3 py-2">Create categories under <a href="categories" class="text-teal-700 underline">Categories</a> first, then assign them here.</p>
                        <?php endif; ?>
                    </div>

                    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6 mb-6">
                        <h2 class="text-lg font-semibold text-gray-800 mb-1">Direct product assignments</h2>
                        <p class="text-sm text-gray-500 mb-4">Optional: pin extra products that are not in an assigned category, or assign one-off items.</p>
                        <?php if (empty($directProducts)): ?>
                            <p class="text-sm text-gray-500 mb-4">No direct product assignments.</p>
                        <?php else: ?>
                            <form method="post" class="mb-4">
                                <input type="hidden" name="action" value="remove_products">
                                <input type="hidden" name="mac" value="<?= htmlspecialchars($viewMac, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="overflow-x-auto border border-gray-200 rounded-lg">
                                    <table class="min-w-full text-sm divide-y divide-gray-200">
                                        <thead class="bg-gray-50">
                                            <tr>
                                                <th class="px-3 py-2 w-10"></th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase">Product</th>
                                                <th class="px-3 py-2 text-left text-xs font-medium text-gray-500 uppercase">Category</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                        <?php foreach ($directProducts as $p): ?>
                                            <tr class="term-selectable-row" onclick="toggleRowCheckbox(event, this)">
                                                <td class="px-3 py-2" onclick="event.stopPropagation()">
                                                    <input type="checkbox" name="product_ids[]" value="<?= (int) $p['id'] ?>" class="rounded border-gray-300 text-teal-600">
                                                </td>
                                                <td class="px-3 py-2 font-medium text-gray-900"><?= htmlspecialchars($p['name']) ?></td>
                                                <td class="px-3 py-2 text-gray-600"><?= $p['category'] !== '' ? htmlspecialchars($p['category']) : '—' ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="mt-3 flex justify-end">
                                    <button type="submit" class="px-3 py-1.5 text-sm border border-red-200 text-red-700 rounded-lg hover:bg-red-50" onclick="return confirm('Remove direct assignments for selected products?');">Remove selected</button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <?php if (!empty($pickerProducts)): ?>
                            <h3 class="text-sm font-semibold text-gray-800 mb-2">Add products</h3>
                            <form method="post">
                                <input type="hidden" name="action" value="assign_products">
                                <input type="hidden" name="mac" value="<?= htmlspecialchars($viewMac, ENT_QUOTES, 'UTF-8') ?>">
                                <span class="block text-xs text-gray-500 mb-2">Only products not already visible on this terminal are listed.</span>
                                <div class="border border-gray-200 rounded-lg max-h-64 overflow-y-auto divide-y divide-gray-100 mb-3">
                                    <?php foreach ($pickerProducts as $p): ?>
                                        <label class="flex items-center gap-3 px-3 py-2 hover:bg-gray-50 cursor-pointer">
                                            <input type="checkbox" name="product_ids[]" value="<?= (int) $p['id'] ?>" class="rounded border-gray-300 text-teal-600">
                                            <span class="flex-1 min-w-0">
                                                <span class="block text-sm font-medium text-gray-900 truncate"><?= htmlspecialchars($p['name']) ?></span>
                                                <span class="block text-xs text-gray-500"><?= $p['category'] !== '' ? htmlspecialchars($p['category']) : 'Uncategorized' ?></span>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <button type="submit" class="px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg text-sm font-medium">Add selected products</button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                <?php else: ?>
                    <h1 class="text-2xl lg:text-3xl font-bold text-gray-800 mb-2">Terminal products</h1>
                    <p class="text-gray-600 mb-6">Choose which products each POS terminal can sell. Terminals with <strong>All products</strong> behave as today; restricted terminals only show assigned categories and products.</p>

                    <div class="grid grid-cols-2 md:grid-cols-3 gap-3 mb-6">
                        <div class="bg-white rounded-xl border border-gray-100 p-4 shadow-sm">
                            <p class="text-xs text-gray-500 mb-1">Terminals</p>
                            <p class="text-2xl font-bold text-gray-800"><?= count($terminals) ?></p>
                        </div>
                        <div class="bg-white rounded-xl border border-gray-100 p-4 shadow-sm">
                            <p class="text-xs text-gray-500 mb-1">Products (catalog)</p>
                            <p class="text-2xl font-bold text-gray-800"><?= (int) $totalProducts ?></p>
                        </div>
                        <a href="categories" class="bg-teal-50 hover:bg-teal-100 rounded-xl border border-teal-100 p-4 shadow-sm transition-colors no-underline">
                            <p class="text-xs text-teal-700 mb-1">Categories</p>
                            <p class="text-sm font-semibold text-teal-800 flex items-center gap-2">Manage categories <i class="fas fa-arrow-right text-xs"></i></p>
                        </a>
                    </div>

                    <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                        <h2 class="text-lg font-semibold text-gray-800 mb-4">Registered terminals</h2>
                        <?php if (empty($terminals)): ?>
                            <div class="text-center py-10 text-gray-500">
                                <i class="fas fa-desktop text-4xl mb-3 text-gray-300"></i>
                                <p class="font-medium text-gray-600">No terminals yet</p>
                                <p class="text-sm mt-1">Open the cashier POS on each device (Settings → POS terminal) so they appear here.</p>
                            </div>
                        <?php else: ?>
                            <div class="overflow-x-auto border border-gray-200 rounded-lg">
                                <table class="min-w-full text-sm divide-y divide-gray-200">
                                    <thead class="bg-gray-50">
                                        <tr>
                                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Terminal</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Device ID</th>
                                            <th class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Mode</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Products shown</th>
                                            <th class="px-4 py-3 text-right text-xs font-medium text-gray-500 uppercase">Last seen</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-gray-100">
                                    <?php foreach ($terminals as $row):
                                        $mac = $row['mac_address'];
                                        $name = formatTerminalLabel($row['terminal_name'] !== '' ? $row['terminal_name'] : null, $mac);
                                        $viewUrl = '?' . http_build_query(['mac' => $mac]);
                                    ?>
                                        <tr class="term-table-row" onclick="window.location.href='<?= htmlspecialchars($viewUrl, ENT_QUOTES, 'UTF-8') ?>'">
                                            <td class="px-4 py-3 font-medium text-gray-900"><?= htmlspecialchars($name) ?></td>
                                            <td class="px-4 py-3 text-gray-600 font-mono text-xs"><?= htmlspecialchars($mac) ?></td>
                                            <td class="px-4 py-3">
                                                <?php if ($row['catalog_mode'] === 'restricted'): ?>
                                                    <span class="text-xs font-medium px-2 py-1 rounded-full bg-amber-100 text-amber-800">Restricted</span>
                                                <?php else: ?>
                                                    <span class="text-xs font-medium px-2 py-1 rounded-full bg-gray-100 text-gray-700">All products</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="px-4 py-3 text-right text-gray-700"><?= (int) $row['visible_product_count'] ?></td>
                                            <td class="px-4 py-3 text-right text-gray-500 whitespace-nowrap"><?= htmlspecialchars((string) ($row['last_seen_at'] ?? '—')) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </main>
        </div>
    </div>
    <script>
        function toggleRowCheckbox(event, row) {
            if (event.target && event.target.tagName === 'INPUT') return;
            var cb = row.querySelector('input[type="checkbox"]');
            if (cb) cb.checked = !cb.checked;
        }
    </script>
</body>
</html>