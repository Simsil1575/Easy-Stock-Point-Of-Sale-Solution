<?php
/**
 * Price & cost change audit trail (product_price_changes).
 * Expects: $db (PDO), $assetPrefix, $sidebarPath, $backHref (default inventory)
 */
$assetPrefix = $assetPrefix ?? '../';
$sidebarPath = $sidebarPath ?? 'sidebar.php';
$backHref = $backHref ?? 'inventory';

require_once __DIR__ . '/product_price_change_lib.php';
ensureProductPriceChangesSchema($db);

$search = isset($_GET['search']) ? trim((string) $_GET['search']) : '';
$fieldFilter = isset($_GET['field']) ? trim((string) $_GET['field']) : '';
$dateFrom = isset($_GET['date_from']) ? trim((string) $_GET['date_from']) : '';
$dateTo = isset($_GET['date_to']) ? trim((string) $_GET['date_to']) : '';
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;

$total = productPriceChangesCount($db, $search, $fieldFilter, $dateFrom, $dateTo);
$totalPages = max(1, (int) ceil($total / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;
$rows = productPriceChangesFetchPage($db, $perPage, $offset, $search, $fieldFilter, $dateFrom, $dateTo);

$queryBase = [
    'search' => $search,
    'field' => $fieldFilter,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];
$buildPageUrl = static function (int $p) use ($queryBase): string {
    $q = array_filter($queryBase, static fn ($v) => $v !== '');
    $q['page'] = $p;

    return '?' . http_build_query($q);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Price &amp; Cost Changes</title>
    <script src="<?= htmlspecialchars($assetPrefix) ?>navigation.js?v=bc2" async></script>
    <link href="<?= htmlspecialchars($assetPrefix) ?>src/output.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix) ?>src/font-awesome/css/all.min.css">
    <script src="<?= htmlspecialchars($assetPrefix) ?>lucide.js"></script>
</head>
<body class="bg-gray-50">
<div class="flex min-h-screen">
    <?php include $sidebarPath; ?>
    <div class="content flex-1 lg:ml-64 min-w-0">
        <div class="w-full p-4 lg:p-6 max-w-7xl mx-auto">
            <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
                <div class="flex items-center gap-3 min-w-0">
                    <a href="<?= htmlspecialchars($backHref) ?>" class="inline-flex items-center px-3 py-2 bg-gray-200 hover:bg-gray-300 rounded-lg text-sm font-medium text-gray-800">
                        <i data-lucide="arrow-left" class="w-4 h-4 mr-2"></i> Back
                    </a>
                    <div>
                        <h1 class="text-xl lg:text-2xl font-bold text-gray-900">Price &amp; Cost Changes</h1>
                        <p class="text-sm text-gray-500">Audit trail when shelf price or cost is updated</p>
                    </div>
                </div>
                <a href="generate_report_pdf.php?report_type=price_cost_changes&amp;start_date=<?= urlencode($dateFrom ?: date('Y-m-d', strtotime('-30 days'))) ?>&amp;end_date=<?= urlencode($dateTo ?: date('Y-m-d')) ?>"
                   target="_blank" rel="noopener"
                   class="inline-flex items-center gap-2 px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg text-sm font-medium">
                    <i data-lucide="file-text" class="w-4 h-4"></i> Print report
                </a>
            </div>

            <form method="get" class="bg-white rounded-xl border border-gray-200 shadow-sm p-4 mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-5 gap-3">
                <div class="sm:col-span-2 lg:col-span-2">
                    <label class="block text-xs font-medium text-gray-500 mb-1">Search</label>
                    <input type="text" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Product or user…"
                           class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">Field</label>
                    <select name="field" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                        <option value="">All</option>
                        <option value="price" <?= $fieldFilter === 'price' ? 'selected' : '' ?>>Price only</option>
                        <option value="buying_price" <?= $fieldFilter === 'buying_price' ? 'selected' : '' ?>>Cost only</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">From</label>
                    <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-500 mb-1">To</label>
                    <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo) ?>" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm">
                </div>
                <div class="sm:col-span-2 lg:col-span-5 flex gap-2">
                    <button type="submit" class="px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg text-sm font-medium">Filter</button>
                    <a href="price_cost_changes" class="px-4 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-sm font-medium">Clear</a>
                </div>
            </form>

            <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Date / time</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Product</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Field</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold text-gray-600 uppercase">Previous</th>
                                <th class="px-4 py-3 text-right text-xs font-semibold text-gray-600 uppercase">New</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Changed by</th>
                                <th class="px-4 py-3 text-left text-xs font-semibold text-gray-600 uppercase">Source</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                        <?php if ($rows === []): ?>
                            <tr>
                                <td colspan="7" class="px-4 py-8 text-center text-gray-500">
                                    No price or cost changes recorded yet. Edits from inventory, receiving, or VAT bulk updates will appear here.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rows as $row): ?>
                            <tr class="hover:bg-gray-50">
                                <td class="px-4 py-3 whitespace-nowrap text-gray-700 tabular-nums">
                                    <?= htmlspecialchars(date('Y-m-d H:i', strtotime((string) ($row['changed_at'] ?? '')))) ?>
                                </td>
                                <td class="px-4 py-3 text-gray-900 font-medium">
                                    <?= htmlspecialchars((string) ($row['display_name'] ?? '')) ?>
                                    <span class="text-gray-400 text-xs">#<?= (int) ($row['product_id'] ?? 0) ?></span>
                                </td>
                                <td class="px-4 py-3">
                                    <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold <?= ($row['field'] ?? '') === 'buying_price' ? 'bg-orange-100 text-orange-800' : 'bg-blue-100 text-blue-800' ?>">
                                        <?= htmlspecialchars(productPriceChangeFieldLabel((string) ($row['field'] ?? 'price'))) ?>
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums text-gray-600">
                                    <?= htmlspecialchars(productPriceChangeFormatMoney($row['old_value'] ?? null)) ?>
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums font-medium text-gray-900">
                                    <?= htmlspecialchars(productPriceChangeFormatMoney($row['new_value'] ?? null)) ?>
                                </td>
                                <td class="px-4 py-3 text-gray-700"><?= htmlspecialchars((string) ($row['username'] ?? '—')) ?></td>
                                <td class="px-4 py-3 text-gray-500 text-xs"><?= htmlspecialchars(productPriceChangeSourceLabel((string) ($row['source'] ?? ''))) ?></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($totalPages > 1): ?>
                <div class="px-4 py-3 border-t border-gray-200 flex items-center justify-between text-sm text-gray-600">
                    <span>Page <?= $page ?> of <?= $totalPages ?> (<?= $total ?> entries)</span>
                    <div class="flex gap-2">
                        <?php if ($page > 1): ?>
                            <a href="<?= htmlspecialchars($buildPageUrl($page - 1)) ?>" class="px-3 py-1 border rounded hover:bg-gray-50">Prev</a>
                        <?php endif; ?>
                        <?php if ($page < $totalPages): ?>
                            <a href="<?= htmlspecialchars($buildPageUrl($page + 1)) ?>" class="px-3 py-1 border rounded hover:bg-gray-50">Next</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof lucide !== 'undefined') lucide.createIcons();
});
</script>
</body>
</html>
