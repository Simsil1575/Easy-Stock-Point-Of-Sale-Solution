<?php

require_once __DIR__ . '/../ensure_laybye_schema.php';
require_once __DIR__ . '/../ensure_product_updated_at_schema.php';
require_once __DIR__ . '/product_image_helper.php';

/**
 * @return array{lowStock: array<int, array<string, mixed>>, outOfStock: array<int, array<string, mixed>>}
 */
function inventoryListFetchAlerts(PDO $db): array
{
    $lowStock = [];
    $outOfStock = [];
    $stmt = $db->query(
        'SELECT id, name, quantity FROM products WHERE '
        . laybyePaymentProductWhereExclude('name')
        . ' AND quantity < 5 ORDER BY quantity ASC, name COLLATE NOCASE ASC'
    );

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ((int) ($row['quantity'] ?? 0) <= 0) {
            $outOfStock[] = $row;
        } else {
            $lowStock[] = $row;
        }
    }

    return ['lowStock' => $lowStock, 'outOfStock' => $outOfStock];
}

/**
 * @return list<string>
 */
function inventoryListFetchCategories(PDO $db): array
{
    $categories = [];
    $stmt = $db->query(
        "SELECT DISTINCT category FROM products WHERE category IS NOT NULL AND category != '' AND "
        . laybyePaymentProductWhereExclude('name')
        . ' ORDER BY category COLLATE NOCASE ASC'
    );
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $categories[] = (string) $row['category'];
    }

    return $categories;
}

/** Minutes after a stock log entry during which the movement arrow animates. */
const INVENTORY_STOCK_MOVE_RECENT_MINUTES = 180;

/**
 * Sales and other flows may change products.quantity without a new stock_changes row;
 * compare current quantity to the quantity recorded on the latest log entry.
 *
 * @param array{quantity_change: int, new_quantity: int, changed_at: string, is_recent: bool} $chg
 * @return array{quantity_change: int, is_recent: bool}
 */
function inventoryListResolveDisplayStockChange(int $currentQty, array $chg): array
{
    $loggedNew = (int) ($chg['new_quantity'] ?? 0);
    $drift = $currentQty - $loggedNew;
    if ($drift !== 0) {
        return [
            'quantity_change' => $drift,
            'is_recent' => true,
        ];
    }

    return [
        'quantity_change' => (int) ($chg['quantity_change'] ?? 0),
        'is_recent' => !empty($chg['is_recent']),
    ];
}

/**
 * @param list<int> $productIds
 * @return array<int, array{quantity_change: int, new_quantity: int, changed_at: string, is_recent: bool}>
 */
function inventoryListFetchLatestStockChanges(PDO $db, array $productIds): array
{
    $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
    if ($productIds === []) {
        return [];
    }

    try {
        $hasTable = (int) $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='stock_changes'"
        )->fetchColumn() > 0;
        if (!$hasTable) {
            return [];
        }
    } catch (Throwable $e) {
        return [];
    }

    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $sql = "SELECT sc.product_id, sc.quantity_change, sc.new_quantity, sc.changed_at
            FROM stock_changes sc
            INNER JOIN (
                SELECT product_id, MAX(id) AS max_id
                FROM stock_changes
                WHERE product_id IN ({$placeholders})
                GROUP BY product_id
            ) latest ON sc.id = latest.max_id";

    $stmt = $db->prepare($sql);
    foreach ($productIds as $i => $pid) {
        $stmt->bindValue($i + 1, $pid, PDO::PARAM_INT);
    }
    $stmt->execute();

    $cutoff = (new DateTimeImmutable('now'))
        ->modify('-' . INVENTORY_STOCK_MOVE_RECENT_MINUTES . ' minutes');
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $pid = (int) ($row['product_id'] ?? 0);
        if ($pid < 1) {
            continue;
        }
        $changedAtRaw = (string) ($row['changed_at'] ?? '');
        $isRecent = false;
        if ($changedAtRaw !== '') {
            try {
                $changedAt = new DateTimeImmutable($changedAtRaw);
                $isRecent = $changedAt >= $cutoff;
            } catch (Throwable $e) {
                $isRecent = true;
            }
        }
        $out[$pid] = [
            'quantity_change' => (int) ($row['quantity_change'] ?? 0),
            'new_quantity' => (int) ($row['new_quantity'] ?? 0),
            'changed_at' => $changedAtRaw,
            'is_recent' => $isRecent,
        ];
    }

    return $out;
}

function inventoryListFormatQtyCell(int $quantity, ?int $quantityChange = null, bool $animate = false): string
{
    $arrow = '<span class="stock-move-arrow stock-move-placeholder" aria-hidden="true"></span>';
    if ($quantityChange !== null && $quantityChange !== 0) {
        $isUp = $quantityChange > 0;
        $dirClass = $isUp ? 'stock-move-up' : 'stock-move-down';
        $activeClass = $animate ? ' stock-move-active' : '';
        $signed = ($isUp ? '+' : '') . $quantityChange;
        $title = htmlspecialchars('Last change: ' . $signed, ENT_QUOTES, 'UTF-8');
        $path = $isUp
            ? 'M5 15l7-7 7 7'
            : 'M19 9l-7 7-7-7';
        $arrow = '<span class="stock-move-arrow ' . $dirClass . $activeClass . '" title="' . $title . '" role="img" aria-label="' . $title . '">'
            . '<svg class="stock-move-arrow-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">'
            . '<path stroke-linecap="round" stroke-linejoin="round" d="' . $path . '"></path></svg></span>';
    }

    return '<div class="inventory-qty-cell flex items-center justify-center gap-0.5 sm:gap-1">'
        . $arrow
        . '<span class="inventory-qty-value tabular-nums">' . $quantity . '</span></div>';
}

function inventoryListBuildRowHtml(array $row): string
{
    $id = (int) ($row['id'] ?? 0);
    $name = htmlspecialchars((string) ($row['name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $quantity = (int) ($row['quantity'] ?? 0);
    $price = htmlspecialchars((string) ($row['price'] ?? '0'), ENT_QUOTES, 'UTF-8');
    $buyingPrice = htmlspecialchars((string) ($row['buying_price'] ?? '0'), ENT_QUOTES, 'UTF-8');
    $category = htmlspecialchars((string) ($row['category'] ?? ''), ENT_QUOTES, 'UTF-8');
    $rawImageUrl = (string) ($row['image_url'] ?? '');
    $hasCustomImage = productImageHasCustomFile($rawImageUrl);
    $imageSrc = htmlspecialchars(productImageDisplayPath($rawImageUrl), ENT_QUOTES, 'UTF-8');
    $nameAttr = htmlspecialchars((string) ($row['name'] ?? ''), ENT_QUOTES, 'UTF-8');
    $latestChange = isset($row['_latest_stock_change']) ? (int) $row['_latest_stock_change'] : null;
    $animateChange = !empty($row['_stock_change_recent']);
    if ($latestChange === 0) {
        $latestChange = null;
    }
    $qtyCell = inventoryListFormatQtyCell($quantity, $latestChange, $animateChange);

    $imageCell = '<i class="fas fa-cube text-gray-400 text-lg sm:text-xl md:text-2xl lg:text-3xl mobile-table-icon"></i>';
    if ($hasCustomImage) {
        $imageCell = '<img src="' . $imageSrc . '" alt="Product" loading="lazy" decoding="async" class="w-6 h-6 sm:w-8 sm:h-8 md:w-9 md:h-9 lg:w-10 lg:h-10 rounded-lg object-cover mobile-table-image" onerror="this.onerror=null;this.style.display=\'none\';this.nextElementSibling.style.display=\'inline-block\';">'
            . '<i class="fas fa-cube text-gray-400 text-lg sm:text-xl md:text-2xl lg:text-3xl mobile-table-icon" style="display:none;"></i>';
    }

    return '<tr class="hover:bg-gray-50 transition-colors" data-category="' . $category . '" data-product-id="' . $id . '">'
        . '<td class="px-2 sm:px-3 md:px-4 lg:px-6 py-2 sm:py-3 md:py-4 lg:py-4 whitespace-nowrap text-[10px] sm:text-xs md:text-sm lg:text-sm font-medium text-black-900 truncate" title="' . $name . '">' . $name . '</td>'
        . '<td class="px-2 sm:px-3 md:px-4 lg:px-6 py-2 sm:py-3 md:py-4 lg:py-4 whitespace-nowrap text-center text-[10px] sm:text-xs md:text-sm lg:text-sm text-black-500 inventory-qty-td">' . $qtyCell . '</td>'
        . '<td class="px-2 sm:px-3 md:px-4 lg:px-6 py-2 sm:py-3 md:py-4 lg:py-4 whitespace-nowrap text-center text-[10px] sm:text-xs md:text-sm lg:text-sm text-black-500">' . $price . '</td>'
        . '<td class="px-2 sm:px-3 md:px-4 lg:px-6 py-2 sm:py-3 md:py-4 lg:py-4 whitespace-nowrap text-center text-[10px] sm:text-xs md:text-sm lg:text-sm text-black-500">' . $buyingPrice . '</td>'
        . '<td class="px-2 sm:px-3 md:px-4 lg:px-6 py-2 sm:py-3 md:py-4 lg:py-4 whitespace-nowrap text-center"><div class="flex items-center justify-center relative">'
        . $imageCell . '</div></td>'
        . '<td class="px-2 sm:px-3 md:px-4 lg:px-6 py-2 sm:py-3 md:py-4 lg:py-4 whitespace-nowrap text-center text-[10px] sm:text-xs md:text-sm lg:text-sm font-medium">'
        . '<a href="edit.php?id=' . $id . '" class="text-teal-600 hover:text-teal-900 mr-0.5 sm:mr-3 lg:mr-3 px-0.5 py-0.5 inline-flex items-center justify-center" title="Edit">'
        . '<svg class="w-3.5 h-3.5 sm:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>'
        . '<span class="hidden sm:inline">Edit</span></a>'
        . '<a href="#" data-product-id="' . $id . '" data-product-name="' . $nameAttr . '" class="delete-link text-red-600 hover:text-red-900 px-0.5 py-0.5 inline-flex items-center justify-center" title="Delete">'
        . '<svg class="w-3.5 h-3.5 sm:hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>'
        . '<span class="hidden sm:inline">Delete</span></a>'
        . '</td></tr>';
}

/**
 * @param array<string, mixed> $params
 * @return array{html: string, items: array<int, array<string, mixed>>, total: int, page: int, per_page: int, total_pages: int}
 */
function inventoryListFetchPage(PDO $db, array $params): array
{
    $page = max(1, (int) ($params['page'] ?? 1));
    $viewAll = !empty($params['view_all']);
    $perPage = (int) ($params['per_page'] ?? 8);
    if ($perPage < 1) {
        $perPage = 8;
    }
    if ($viewAll) {
        $perPage = 10000;
        $page = 1;
    }

    $search = trim((string) ($params['search'] ?? ''));
    $category = trim((string) ($params['category'] ?? ''));
    $allowedSort = [
        'id' => 'id',
        'name' => 'name COLLATE NOCASE',
        'quantity' => 'quantity',
        'price' => 'price',
        'buying_price' => 'buying_price',
        'updated_at' => "COALESCE(updated_at, datetime('1970-01-01'))",
    ];
    $sortKey = (string) ($params['sort_col'] ?? 'name');
    $sortCol = $allowedSort[$sortKey] ?? $allowedSort['name'];
    $sortDir = strtoupper((string) ($params['sort_dir'] ?? 'ASC')) === 'DESC' ? 'DESC' : 'ASC';

    $where = [laybyePaymentProductWhereExclude('name')];
    $bind = [];
    if ($search !== '') {
        $where[] = "(name LIKE :search OR COALESCE(barcode, '') LIKE :search)";
        $bind[':search'] = '%' . $search . '%';
    }
    if ($category !== '') {
        $where[] = "COALESCE(category, '') = :category";
        $bind[':category'] = $category;
    }
    $whereSql = implode(' AND ', $where);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM products WHERE {$whereSql}");
    $countStmt->execute($bind);
    $total = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $offset = ($page - 1) * $perPage;

    $stmt = $db->prepare("SELECT * FROM products WHERE {$whereSql} ORDER BY {$sortCol} {$sortDir} LIMIT :limit OFFSET :offset");
    foreach ($bind as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $productIds = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), $rows);
    $latestChanges = inventoryListFetchLatestStockChanges($db, $productIds);

    $html = '';
    $items = [];
    foreach ($rows as $row) {
        $pid = (int) ($row['id'] ?? 0);
        $displayChange = null;
        if (isset($latestChanges[$pid])) {
            $displayChange = inventoryListResolveDisplayStockChange(
                (int) ($row['quantity'] ?? 0),
                $latestChanges[$pid]
            );
            $row['_latest_stock_change'] = (int) $displayChange['quantity_change'];
            $row['_stock_change_recent'] = !empty($displayChange['is_recent']);
        }
        $html .= inventoryListBuildRowHtml($row);
        $items[] = [
            'id' => $pid,
            'name' => (string) ($row['name'] ?? ''),
            'quantity' => (int) ($row['quantity'] ?? 0),
            'price' => (float) ($row['price'] ?? 0),
            'buying_price' => (float) ($row['buying_price'] ?? 0),
            'category' => (string) ($row['category'] ?? ''),
            'latest_stock_change' => $displayChange !== null
                ? (int) $displayChange['quantity_change']
                : null,
        ];
    }

    if ($html === '') {
        $html = '<tr><td colspan="6" class="py-6 px-6 text-center text-gray-500">No products found</td></tr>';
    }

    return [
        'html' => $html,
        'items' => $items,
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'total_pages' => $totalPages,
    ];
}
