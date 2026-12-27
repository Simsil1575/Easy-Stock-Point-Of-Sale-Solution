<?php

require_once __DIR__ . '/../ensure_stock_changes_username.php';

/**
 * @return list<string>
 */
function stockMovementNonInventoryProductNames(): array
{
    return ['EFT Income', 'Lay-bye Payment', 'Cart Discount', 'Gratuity'];
}

/**
 * Backfill rows from stockMovementEnsureSalesLogged store 0/0 with a negative change and inflate totals.
 */
function stockMovementIsPhantomSaleRow(array $row): bool
{
    if (strcasecmp((string) ($row['action'] ?? ''), 'Sale') !== 0) {
        return false;
    }
    $change = (int) ($row['quantity_change'] ?? 0);
    if ($change === 0) {
        return false;
    }

    return (int) ($row['old_quantity'] ?? 0) === 0 && (int) ($row['new_quantity'] ?? 0) === 0;
}

/** SQL predicate (false = phantom duplicate sale log). */
function stockMovementExcludePhantomSalesSql(string $scAlias = 'sc'): string
{
    $a = $scAlias;

    return "NOT (
        {$a}.action = 'Sale'
        AND {$a}.old_quantity = 0
        AND {$a}.new_quantity = 0
        AND {$a}.quantity_change != 0
    )";
}

/** AND clause for stock tracking list queries (drops duplicate POS backfill lines). */
function stockTrackingPhantomExcludeWhereSql(): string
{
    return ' AND ' . stockMovementExcludePhantomSalesSql('sc');
}

/**
 * Remove phantom POS backfill sale rows (checkout already logged real stock_changes).
 */
function stockMovementPurgePhantomSaleRows(PDO $db): int
{
    try {
        $hasTable = (int) $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='stock_changes'"
        )->fetchColumn() > 0;
        if ($hasTable === 0) {
            return 0;
        }
        $stmt = $db->prepare("
            DELETE FROM stock_changes
            WHERE action = 'Sale'
              AND old_quantity = 0
              AND new_quantity = 0
              AND quantity_change != 0
        ");
        $stmt->execute();

        return $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('stockMovementPurgePhantomSaleRows: ' . $e->getMessage());

        return 0;
    }
}

/**
 * Insert missing Sale rows from POS orders / credit sales so stock movement reports match actual sales.
 */
function stockMovementEnsureSalesLogged(PDO $db, string $startDateTime, string $endDateTime): void
{
    if ($startDateTime === '' || $endDateTime === '') {
        return;
    }

    try {
        $hasTable = (int) $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='stock_changes'"
        )->fetchColumn() > 0;
        if ($hasTable === 0) {
            return;
        }
        ensureStockChangesUsernameColumnPdo($db);
    } catch (Throwable $e) {
        error_log('stockMovementEnsureSalesLogged: ' . $e->getMessage());
        return;
    }

    stockMovementPurgePhantomSaleRows($db);

    $excluded = stockMovementNonInventoryProductNames();
    $namePlaceholders = implode(',', array_fill(0, count($excluded), '?'));

    try {
        $orderSql = "
            INSERT INTO stock_changes (product_id, action, quantity_change, old_quantity, new_quantity, changed_at, username)
            SELECT
                p.id,
                'Sale',
                -CAST(oi.quantity AS INTEGER),
                0,
                0,
                datetime(o.created_at, '+' || oi.id || ' seconds'),
                COALESCE(
                    (SELECT u.username FROM users u WHERE u.id = o.cashier_id LIMIT 1),
                    'POS'
                )
            FROM order_items oi
            INNER JOIN orders o ON o.id = oi.order_id
            INNER JOIN products p ON p.name = oi.product_name
            WHERE o.created_at >= ?
              AND o.created_at <= ?
              AND oi.product_name NOT IN ({$namePlaceholders})
              AND NOT EXISTS (
                  SELECT 1 FROM stock_changes sc
                  WHERE sc.product_id = p.id
                    AND sc.action = 'Sale'
                    AND sc.quantity_change = -CAST(oi.quantity AS INTEGER)
                    AND " . stockMovementExcludePhantomSalesSql('sc') . "
                    AND abs(strftime('%s', sc.changed_at) - strftime('%s', o.created_at)) <= 7200
              )
        ";
        $orderStmt = $db->prepare($orderSql);
        $orderParams = array_merge([$startDateTime, $endDateTime], $excluded);
        $orderStmt->execute($orderParams);

        $hasCreditItems = (int) $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='credit_sale_items'"
        )->fetchColumn() > 0;
        if ($hasCreditItems > 0) {
            $creditSql = "
                INSERT INTO stock_changes (product_id, action, quantity_change, old_quantity, new_quantity, changed_at, username)
                SELECT
                    p.id,
                    'Sale',
                    -CAST(csi.quantity AS INTEGER),
                    0,
                    0,
                    datetime(cs.created_at, '+' || csi.id || ' seconds'),
                    COALESCE(
                        (SELECT u.username FROM users u WHERE u.id = cs.cashier_id LIMIT 1),
                        'POS'
                    )
                FROM credit_sale_items csi
                INNER JOIN credit_sales cs ON cs.id = csi.sale_id
                INNER JOIN products p ON p.name = csi.product_name
                WHERE cs.created_at >= ?
                  AND cs.created_at <= ?
                  AND csi.product_name NOT IN ({$namePlaceholders})
                  AND NOT EXISTS (
                      SELECT 1 FROM stock_changes sc
                      WHERE sc.product_id = p.id
                        AND sc.action = 'Sale'
                        AND sc.quantity_change = -CAST(csi.quantity AS INTEGER)
                        AND " . stockMovementExcludePhantomSalesSql('sc') . "
                        AND abs(strftime('%s', sc.changed_at) - strftime('%s', cs.created_at)) <= 7200
                  )
            ";
            $creditStmt = $db->prepare($creditSql);
            $creditStmt->execute($orderParams);
        }
    } catch (Throwable $e) {
        error_log('stockMovementEnsureSalesLogged insert: ' . $e->getMessage());
    }
}

/**
 * @return array{movements: list<array<string, mixed>>, summary: array<string, int>}
 */
function stockMovementBuildReportData(PDO $db, string $startDateTime, string $endDateTime, string $reportProductWhereP): array
{
    stockMovementEnsureSalesLogged($db, $startDateTime, $endDateTime);

    $movementQuery = $db->prepare("
        SELECT sc.*, p.name AS product_name
        FROM stock_changes sc
        JOIN products p ON sc.product_id = p.id
        WHERE sc.changed_at >= :start AND sc.changed_at <= :end
        AND {$reportProductWhereP}
        " . stockTrackingPhantomExcludeWhereSql() . "
        ORDER BY sc.changed_at DESC
    ");
    $movementQuery->execute([':start' => $startDateTime, ':end' => $endDateTime]);
    $movements = $movementQuery->fetchAll(PDO::FETCH_ASSOC);

    $totalIn = 0;
    $totalOut = 0;
    foreach ($movements as $m) {
        $change = (int) ($m['quantity_change'] ?? 0);
        if ($change > 0) {
            $totalIn += $change;
        } else {
            $totalOut += abs($change);
        }
    }

    return [
        'movements' => $movements,
        'summary' => [
            'total_movements' => count($movements),
            'total_in' => $totalIn,
            'total_out' => $totalOut,
            'net_change' => $totalIn - $totalOut,
        ],
    ];
}

/**
 * SQL fragment: stock change list fields with resolved before/after quantities when legacy rows store 0/0.
 */
function stockTrackingListSelectSql(): string
{
    return "
        sc.*,
        p.name AS product_name,
        p.category AS product_category,
        strftime('%Y-%m-%d %H:%M', sc.changed_at) AS formatted_date,
        strftime('%Y-%m-%d', sc.changed_at) AS movement_date,
        strftime('%H:%M', sc.changed_at) AS movement_time
    ";
}

/**
 * @return array<int, array{old: int, new: int}>
 */
function stockTrackingBalanceMapForProduct(PDO $db, int $productId): array
{
    static $cache = [];

    if (isset($cache[$productId])) {
        return $cache[$productId];
    }

    $qtyStmt = $db->prepare('SELECT quantity FROM products WHERE id = ?');
    $qtyStmt->execute([$productId]);
    $onHand = (int) $qtyStmt->fetchColumn();

    $stmt = $db->prepare('
        SELECT id, quantity_change, old_quantity, new_quantity
        FROM stock_changes
        WHERE product_id = ?
        ORDER BY changed_at ASC, id ASC
    ');
    $stmt->execute([$productId]);
    $movements = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $map = [];
    $after = $onHand;
    for ($i = count($movements) - 1; $i >= 0; $i--) {
        $m = $movements[$i];
        $id = (int) $m['id'];
        $change = (int) $m['quantity_change'];
        $oldStored = (int) $m['old_quantity'];
        $newStored = (int) $m['new_quantity'];
        $storedValid = ($newStored === $oldStored + $change)
            && !($oldStored === 0 && $newStored === 0);

        if ($storedValid) {
            $before = $oldStored;
            $afterQty = $newStored;
        } else {
            $afterQty = $after;
            $before = $afterQty - $change;
        }

        $map[$id] = ['old' => $before, 'new' => $afterQty];
        $after = $before;
    }

    $cache[$productId] = $map;

    return $map;
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function stockTrackingEnrichRowBalances(PDO $db, array $rows): array
{
    if ($rows === []) {
        return [];
    }

    $productIds = [];
    foreach ($rows as $row) {
        $productIds[(int) $row['product_id']] = true;
    }

    $maps = [];
    foreach (array_keys($productIds) as $productId) {
        $maps[$productId] = stockTrackingBalanceMapForProduct($db, $productId);
    }

    foreach ($rows as $i => $row) {
        $id = (int) ($row['id'] ?? 0);
        $pid = (int) $row['product_id'];
        if ($id > 0 && isset($maps[$pid][$id])) {
            $rows[$i]['resolved_old_quantity'] = $maps[$pid][$id]['old'];
            $rows[$i]['resolved_new_quantity'] = $maps[$pid][$id]['new'];
        }
    }

    return $rows;
}

/**
 * @return array{total_movements: int, total_in: int, total_out: int, net_change: int}
 */
function stockTrackingFilterSummary(
    PDO $db,
    string $searchCondition,
    ?string $search,
    string $columnCondition,
    array $columnBinds
): array {
    $phantomSql = stockTrackingPhantomExcludeWhereSql();
    $sql = "
        SELECT
            COUNT(*) AS total_movements,
            COALESCE(SUM(CASE WHEN sc.quantity_change > 0 THEN sc.quantity_change ELSE 0 END), 0) AS total_in,
            COALESCE(SUM(CASE WHEN sc.quantity_change < 0 THEN ABS(sc.quantity_change) ELSE 0 END), 0) AS total_out
        FROM stock_changes sc
        JOIN products p ON sc.product_id = p.id
        WHERE 1=1 $phantomSql $searchCondition $columnCondition
    ";
    $stmt = $db->prepare($sql);
    stockTrackingBindWhereParams($stmt, $search, $columnBinds);
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];

    $totalIn = (int) ($row['total_in'] ?? 0);
    $totalOut = (int) ($row['total_out'] ?? 0);

    return [
        'total_movements' => (int) ($row['total_movements'] ?? 0),
        'total_in' => $totalIn,
        'total_out' => $totalOut,
        'net_change' => $totalIn - $totalOut,
    ];
}

/**
 * @param array<string, mixed> $change
 * @return array{direction: string, badge_class: string, icon: string, label: string}
 */
function stockTrackingMovementMeta(array $change): array
{
    $actionRaw = trim((string) ($change['action'] ?? ''));
    $action = strtolower($actionRaw);
    $qtyChange = (int) ($change['quantity_change'] ?? 0);
    $direction = $qtyChange >= 0 ? 'in' : 'out';

    $inActions = ['restock', 'receive', 'receiving', 'return', 'adjustment_in'];
    $outActions = ['sale', 'damage', 'damaged', 'waste', 'adjustment_out'];

    if (in_array($action, $inActions, true) || ($action === 'adjustment' && $qtyChange > 0)) {
        $direction = 'in';
    } elseif (in_array($action, $outActions, true) || ($action === 'adjustment' && $qtyChange < 0)) {
        $direction = 'out';
    }

    $typeKey = 'other';
    $friendlyType = 'Other movement';
    $friendlyDetail = $actionRaw !== '' ? $actionRaw : 'Adjustment';

    if ($action === 'sale') {
        $typeKey = 'sold';
        $friendlyType = 'Sold';
        $friendlyDetail = 'POS sale';
        $direction = 'out';
    } elseif (in_array($action, ['restock', 'receive', 'receiving'], true)) {
        $typeKey = 'received';
        $friendlyType = 'Stock received';
        $friendlyDetail = ucfirst($action);
        $direction = 'in';
    } elseif ($action === 'opening stock adjustment') {
        $typeKey = 'received';
        $friendlyType = 'Opening stock';
        $friendlyDetail = 'Start of day count';
        $direction = $qtyChange >= 0 ? 'in' : 'out';
    } elseif ($action === 'closing stock adjustment') {
        $typeKey = 'closed';
        $friendlyType = 'Stock closed';
        $friendlyDetail = 'End of day count';
        $direction = $qtyChange >= 0 ? 'in' : 'out';
    } elseif (in_array($action, ['damage', 'damaged', 'waste'], true)) {
        $typeKey = 'other';
        $friendlyType = 'Removed';
        $friendlyDetail = ucfirst($action);
        $direction = 'out';
    } elseif ($action === 'adjust') {
        $typeKey = 'other';
        $friendlyType = 'Adjustment';
        $friendlyDetail = 'Manual inventory correction';
        $direction = $qtyChange >= 0 ? 'in' : 'out';
    } elseif (strcasecmp($actionRaw, 'Product total') === 0) {
        $lineCount = (int) ($change['line_count'] ?? 0);
        $soldUnits = (int) ($change['sold_units'] ?? 0);
        $direction = $qtyChange >= 0 ? 'in' : 'out';

        if ($soldUnits > 0 && $soldUnits === abs($qtyChange)) {
            $friendlyType = 'Sold';
            $friendlyDetail = $soldUnits === 1 ? '1 unit sold' : ($soldUnits . ' units sold');
            $label = 'Sold (grouped view)';
            $icon = 'fa-shopping-cart';
            $badge = 'bg-rose-100 text-rose-800 ring-rose-600/20';
        } else {
            $friendlyType = 'Net movement';
            $friendlyDetail = $lineCount . ($lineCount === 1 ? ' movement' : ' movements');
            $label = 'Grouped by product';
            $icon = 'fa-layer-group';
            $badge = 'bg-slate-100 text-slate-800 ring-slate-600/20';
        }

        return [
            'direction' => $direction,
            'type_key' => $soldUnits > 0 && $soldUnits === abs($qtyChange) ? 'sold' : 'summary',
            'friendly_type' => $friendlyType,
            'friendly_detail' => $friendlyDetail,
            'badge_class' => $badge,
            'icon' => $icon,
            'label' => $label,
            'row_accent' => $qtyChange >= 0 ? 'border-l-emerald-400' : 'border-l-rose-400',
        ];
    }

    if ($typeKey === 'closed') {
        return [
            'direction' => $direction,
            'type_key' => $typeKey,
            'friendly_type' => $friendlyType,
            'friendly_detail' => $friendlyDetail,
            'badge_class' => 'bg-amber-100 text-amber-900 ring-amber-600/20',
            'icon' => 'fa-clipboard-check',
            'label' => 'Stock take / close',
            'row_accent' => 'border-l-amber-400',
        ];
    }

    if ($direction === 'in') {
        return [
            'direction' => 'in',
            'type_key' => $typeKey,
            'friendly_type' => $friendlyType,
            'friendly_detail' => $friendlyDetail,
            'badge_class' => 'bg-emerald-100 text-emerald-800 ring-emerald-600/20',
            'icon' => 'fa-truck-loading',
            'label' => 'Adds to stock',
            'row_accent' => 'border-l-emerald-400',
        ];
    }

    return [
        'direction' => 'out',
        'type_key' => $typeKey,
        'friendly_type' => $friendlyType,
        'friendly_detail' => $friendlyDetail,
        'badge_class' => 'bg-rose-100 text-rose-800 ring-rose-600/20',
        'icon' => $typeKey === 'sold' ? 'fa-shopping-cart' : 'fa-minus-circle',
        'label' => $typeKey === 'sold' ? 'Sold' : 'Reduces stock',
        'row_accent' => 'border-l-rose-400',
    ];
}

/**
 * @param array<string, mixed> $change
 */
function stockTrackingFormatBalanceCell(array $change): array
{
    $old = $change['resolved_old_quantity'] ?? $change['old_quantity'] ?? null;
    $new = $change['resolved_new_quantity'] ?? $change['new_quantity'] ?? null;
    $oldInt = ($old === null || $old === '') ? null : (int) $old;
    $newInt = ($new === null || $new === '') ? null : (int) $new;

    return [
        'old' => $oldInt,
        'new' => $newInt,
        'old_display' => $oldInt === null ? '—' : (string) $oldInt,
        'new_display' => $newInt === null ? '—' : (string) $newInt,
    ];
}

/**
 * @return array{by_id: array<string, string>, by_name: array<string, string>}
 */
function stockTrackingUserDirectory(PDO $db): array
{
    static $cache = [];

    $key = spl_object_id($db);
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $dir = ['by_id' => [], 'by_name' => []];
    try {
        foreach ($db->query("SELECT id, username FROM users WHERE TRIM(COALESCE(username, '')) != ''") as $u) {
            $name = trim((string) $u['username']);
            $dir['by_id'][(string) (int) $u['id']] = $name;
            $dir['by_name'][strtolower($name)] = $name;
        }
    } catch (Throwable $e) {
        error_log('stockTrackingUserDirectory: ' . $e->getMessage());
    }

    $cache[$key] = $dir;

    return $dir;
}

function stockTrackingLookupSaleUsername(PDO $db, int $productId, string $changedAt): ?string
{
    static $orderStmt = null;
    static $creditStmt = null;

    if ($productId < 1 || $changedAt === '') {
        return null;
    }

    try {
        if ($orderStmt === null) {
            $orderStmt = $db->prepare("
                SELECT COALESCE(NULLIF(TRIM(u.username), ''), NULL) AS username
                FROM order_items oi
                INNER JOIN orders o ON o.id = oi.order_id
                INNER JOIN products p ON p.name = oi.product_name AND p.id = :product_id
                LEFT JOIN users u ON u.id = o.cashier_id
                WHERE datetime(o.created_at, '+' || oi.id || ' seconds') = :changed_at
                LIMIT 1
            ");
        }
        $orderStmt->execute([':product_id' => $productId, ':changed_at' => $changedAt]);
        $name = $orderStmt->fetchColumn();
        if ($name !== false && trim((string) $name) !== '') {
            return trim((string) $name);
        }

        $hasCredit = (int) $db->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='credit_sale_items'"
        )->fetchColumn() > 0;
        if (!$hasCredit) {
            return null;
        }

        if ($creditStmt === null) {
            $creditStmt = $db->prepare("
                SELECT COALESCE(NULLIF(TRIM(u.username), ''), NULL) AS username
                FROM credit_sale_items csi
                INNER JOIN credit_sales cs ON cs.id = csi.sale_id
                INNER JOIN products p ON p.name = csi.product_name AND p.id = :product_id
                LEFT JOIN users u ON u.id = cs.cashier_id
                WHERE datetime(cs.created_at, '+' || csi.id || ' seconds') = :changed_at
                LIMIT 1
            ");
        }
        $creditStmt->execute([':product_id' => $productId, ':changed_at' => $changedAt]);
        $creditName = $creditStmt->fetchColumn();
        if ($creditName !== false && trim((string) $creditName) !== '') {
            return trim((string) $creditName);
        }
    } catch (Throwable $e) {
        error_log('stockTrackingLookupSaleUsername: ' . $e->getMessage());
    }

    return null;
}

/**
 * @param array<string, mixed> $row
 */
function stockTrackingResolveRowUsername(PDO $db, array $row, ?array $userDirectory = null): string
{
    $userDirectory ??= stockTrackingUserDirectory($db);
    $raw = trim((string) ($row['username'] ?? ''));
    $action = strtolower(trim((string) ($row['action'] ?? '')));

    if ($raw !== '' && strcasecmp($raw, 'pos') !== 0) {
        if (ctype_digit($raw) && isset($userDirectory['by_id'][$raw])) {
            return $userDirectory['by_id'][$raw];
        }
        $lower = strtolower($raw);
        if (isset($userDirectory['by_name'][$lower])) {
            return $userDirectory['by_name'][$lower];
        }

        return $raw;
    }

    if ($action === 'sale') {
        $productId = (int) ($row['product_id'] ?? 0);
        $changedAt = (string) ($row['changed_at'] ?? '');
        $fromSale = stockTrackingLookupSaleUsername($db, $productId, $changedAt);
        if ($fromSale !== null && $fromSale !== '') {
            return $fromSale;
        }
    }

    if (strcasecmp($raw, 'pos') === 0) {
        return 'POS terminal';
    }

    return '—';
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function stockTrackingEnrichRowUsernames(PDO $db, array $rows): array
{
    if ($rows === []) {
        return [];
    }

    $userDirectory = stockTrackingUserDirectory($db);
    foreach ($rows as $i => $row) {
        $rows[$i]['display_username'] = stockTrackingResolveRowUsername($db, $row, $userDirectory);
    }

    return $rows;
}

/**
 * @param array<string, mixed> $change
 * @return array{display: string, is_unassigned: bool}
 */
function stockTrackingFormatUsernameCell(array $change): array
{
    $display = trim((string) ($change['display_username'] ?? $change['username'] ?? ''));
    if ($display === '') {
        $display = '—';
    }

    return [
        'display' => $display,
        'is_unassigned' => $display === '—',
    ];
}

function stockTrackingNormalizeViewMode(?string $raw, ?string $defaultView = null): string
{
    $view = strtolower(trim((string) $raw));
    if (in_array($view, ['detail', 'summed', 'product'], true)) {
        return $view;
    }

    $configured = strtolower(trim((string) $defaultView));
    if (in_array($configured, ['detail', 'summed', 'product'], true)) {
        return $configured;
    }

    if (!function_exists('stockTrackingDefaultViewFromSettings')) {
        require_once __DIR__ . '/product_display_settings_helper.php';
    }

    return stockTrackingDefaultViewFromSettings();
}

function stockTrackingViewUsesGrouping(string $viewMode): bool
{
    return in_array($viewMode, ['summed', 'product'], true);
}

function stockTrackingGroupBySql(string $viewMode): string
{
    if ($viewMode === 'product') {
        return 'sc.product_id';
    }

    return stockTrackingSummedGroupBySql();
}

/**
 * @param array<string, mixed> $row
 * @return array{date: string, sub: string, sub_is_period: bool}
 */
function stockTrackingFormatSummedWhen(array $row): array
{
    $lineCount = (int) ($row['line_count'] ?? 1);
    $startDate = (string) ($row['period_start_date'] ?? $row['movement_date'] ?? '');
    $endDate = (string) ($row['period_end_date'] ?? $startDate);
    $startTime = (string) ($row['period_start_time'] ?? $row['movement_time'] ?? '');
    $endTime = (string) ($row['period_end_time'] ?? $startTime);

    if ($lineCount <= 1) {
        return [
            'date' => $startDate,
            'sub' => $startTime,
            'sub_is_period' => false,
        ];
    }

    if ($startDate === $endDate) {
        $period = ($startTime !== '' && $endTime !== '' && $startTime !== $endTime)
            ? ($startTime . ' – ' . $endTime)
            : ($startTime ?: $endTime);

        return [
            'date' => $startDate,
            'sub' => $period,
            'sub_is_period' => true,
        ];
    }

    $dateLine = $startDate . ' – ' . $endDate;
    $timeLine = '';
    if ($startTime !== '' || $endTime !== '') {
        $timeLine = $startTime . ' – ' . $endTime;
    }

    return [
        'date' => $dateLine,
        'sub' => $timeLine,
        'sub_is_period' => true,
    ];
}

/**
 * @return array{sql: string, binds: array<string, mixed>, values: array<string, string>}
 */
function stockTrackingParseColumnFilters(array $get): array
{
    $binds = [];
    $parts = [];

    $dateFrom = trim((string) ($get['filter_date_from'] ?? ''));
    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $parts[] = "AND date(datetime(sc.changed_at)) >= :filter_date_from";
        $binds[':filter_date_from'] = $dateFrom;
    }

    $dateTo = trim((string) ($get['filter_date_to'] ?? ''));
    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $parts[] = "AND date(datetime(sc.changed_at)) <= :filter_date_to";
        $binds[':filter_date_to'] = $dateTo;
    }

    $product = trim((string) ($get['filter_product'] ?? ''));
    if ($product !== '') {
        $parts[] = 'AND p.name LIKE :filter_product';
        $binds[':filter_product'] = '%' . $product . '%';
    }

    $action = trim((string) ($get['filter_action'] ?? ''));
    if ($action !== '') {
        $parts[] = 'AND sc.action = :filter_action';
        $binds[':filter_action'] = $action;
    }

    $by = trim((string) ($get['filter_by'] ?? ''));
    if ($by !== '') {
        $parts[] = "AND IFNULL(sc.username, '') = :filter_by";
        $binds[':filter_by'] = $by;
    }

    $changeDir = strtolower(trim((string) ($get['filter_change'] ?? '')));
    if ($changeDir === 'in') {
        $parts[] = 'AND sc.quantity_change > 0';
    } elseif ($changeDir === 'out') {
        $parts[] = 'AND sc.quantity_change < 0';
    }

    $movementType = strtolower(trim((string) ($get['filter_movement_type'] ?? '')));
    if ($movementType === 'received') {
        $parts[] = "AND sc.action IN ('Restock', 'Receive', 'Receiving', 'Return', 'Opening Stock Adjustment')";
    } elseif ($movementType === 'sold') {
        $parts[] = "AND sc.action = 'Sale'";
    } elseif ($movementType === 'closed') {
        $parts[] = "AND sc.action = 'Closing Stock Adjustment'";
    }

    return [
        'sql' => implode(' ', $parts),
        'binds' => $binds,
        'values' => [
            'filter_date_from' => $dateFrom,
            'filter_date_to' => $dateTo,
            'filter_product' => $product,
            'filter_action' => $action,
            'filter_by' => $by,
            'filter_change' => $changeDir,
            'filter_movement_type' => $movementType,
        ],
    ];
}

function stockTrackingNormalizeSort(?string $sort): string
{
    $sort = strtolower(trim((string) $sort));
    $allowed = ['when', 'product', 'movement', 'change', 'by'];

    return in_array($sort, $allowed, true) ? $sort : 'when';
}

function stockTrackingNormalizeSortDir(?string $dir): string
{
    return strtolower(trim((string) $dir)) === 'asc' ? 'asc' : 'desc';
}

function stockTrackingOrderClause(string $viewMode, string $sort, string $sortDir): string
{
    $direction = $sortDir === 'asc' ? 'ASC' : 'DESC';

    if (stockTrackingViewUsesGrouping($viewMode)) {
        switch ($sort) {
            case 'product':
                return "ORDER BY p.name $direction, MAX(sc.changed_at) DESC";
            case 'movement':
                if ($viewMode === 'product') {
                    return "ORDER BY COUNT(*) $direction, MAX(sc.changed_at) DESC";
                }

                return "ORDER BY sc.action $direction, MAX(sc.changed_at) DESC";
            case 'change':
                return "ORDER BY SUM(sc.quantity_change) $direction";
            case 'by':
                if ($viewMode === 'product') {
                    return "ORDER BY COUNT(DISTINCT TRIM(COALESCE(sc.username, ''))) $direction, MAX(sc.changed_at) DESC";
                }

                return "ORDER BY TRIM(COALESCE(sc.username, '')) $direction, MAX(sc.changed_at) DESC";
            case 'when':
            default:
                return "ORDER BY MAX(sc.changed_at) $direction";
        }
    }

    switch ($sort) {
        case 'product':
            return "ORDER BY p.name $direction, sc.changed_at DESC";
        case 'movement':
            return "ORDER BY sc.action $direction, sc.changed_at DESC";
        case 'change':
            return "ORDER BY sc.quantity_change $direction, sc.changed_at DESC";
        case 'by':
            return "ORDER BY sc.username $direction, sc.changed_at DESC";
        case 'when':
        default:
            return "ORDER BY sc.changed_at $direction";
    }
}

/**
 * @param array<string, mixed> $binds
 */
function stockTrackingBindWhereParams(PDOStatement $stmt, ?string $search, array $binds): void
{
    if ($search) {
        $stmt->bindValue(':search', '%' . $search . '%');
    }
    foreach ($binds as $key => $value) {
        $stmt->bindValue($key, $value);
    }
}

/**
 * @return array{actions: list<string>, users: list<string>}
 */
function stockTrackingFilterOptions(PDO $db): array
{
    $actions = $db->query(
        "SELECT DISTINCT action FROM stock_changes WHERE TRIM(COALESCE(action, '')) != '' ORDER BY action COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_COLUMN);
    $users = $db->query(
        "SELECT DISTINCT username FROM stock_changes WHERE TRIM(COALESCE(username, '')) != '' ORDER BY username COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_COLUMN);

    return [
        'actions' => array_values(array_filter(array_map('strval', $actions))),
        'users' => array_values(array_filter(array_map('strval', $users))),
    ];
}

/** SQLite GROUP BY keys for summed rows (one batch per product/action/day/user). */
function stockTrackingSummedGroupBySql(): string
{
    return "
        sc.product_id,
        sc.action,
        date(datetime(sc.changed_at)),
        TRIM(COALESCE(sc.username, ''))
    ";
}

/**
 * Row count for pagination (detail lines or summed groups).
 */
function stockTrackingCountForView(
    PDO $db,
    string $searchCondition,
    ?string $search,
    string $columnCondition,
    array $columnBinds,
    string $viewMode
): int {
    $phantomSql = stockTrackingPhantomExcludeWhereSql();
    if (stockTrackingViewUsesGrouping($viewMode)) {
        $groupBy = stockTrackingGroupBySql($viewMode);
        $sql = "
            SELECT COUNT(*) FROM (
                SELECT 1
                FROM stock_changes sc
                JOIN products p ON sc.product_id = p.id
                WHERE 1=1 $phantomSql $searchCondition $columnCondition
                GROUP BY $groupBy
            )
        ";
    } else {
        $sql = "
            SELECT COUNT(*)
            FROM stock_changes sc
            JOIN products p ON sc.product_id = p.id
            WHERE 1=1 $phantomSql $searchCondition $columnCondition
        ";
    }
    $stmt = $db->prepare($sql);
    stockTrackingBindWhereParams($stmt, $search, $columnBinds);
    $stmt->execute();

    return (int) $stmt->fetchColumn();
}

/**
 * @return list<array<string, mixed>>
 */
function stockTrackingFetchRows(
    PDO $db,
    string $searchCondition,
    ?string $search,
    string $columnCondition,
    array $columnBinds,
    string $viewMode,
    string $orderClause,
    string $limitClause
): array {
    $phantomSql = stockTrackingPhantomExcludeWhereSql();
    if (stockTrackingViewUsesGrouping($viewMode)) {
        $groupBy = stockTrackingGroupBySql($viewMode);
        $isProductView = ($viewMode === 'product');
        $soldUnitsSelect = $isProductView
            ? "COALESCE(SUM(CASE WHEN sc.action = 'Sale' THEN ABS(sc.quantity_change) ELSE 0 END), 0) AS sold_units"
            : '0 AS sold_units';
        $actionSelect = $isProductView
            ? "'Product total' AS action"
            : 'sc.action';
        $groupDaySelect = $isProductView
            ? "'' AS group_day"
            : 'date(datetime(sc.changed_at)) AS group_day';
        $groupUserSelect = $isProductView
            ? "'' AS group_username"
            : "TRIM(COALESCE(sc.username, '')) AS group_username";
        $distinctUsersSelect = $isProductView
            ? "COUNT(DISTINCT TRIM(COALESCE(sc.username, ''))) AS distinct_user_count"
            : '1 AS distinct_user_count';
        $sql = "
            SELECT
                sc.product_id,
                $actionSelect,
                p.name AS product_name,
                p.category AS product_category,
                SUM(sc.quantity_change) AS quantity_change,
                COUNT(*) AS line_count,
                $soldUnitsSelect,
                $distinctUsersSelect,
                MAX(sc.changed_at) AS changed_at,
                $groupDaySelect,
                $groupUserSelect,
                MAX(sc.username) AS username,
                strftime('%Y-%m-%d', datetime(MIN(sc.changed_at))) AS period_start_date,
                strftime('%H:%M', datetime(MIN(sc.changed_at))) AS period_start_time,
                strftime('%Y-%m-%d', datetime(MAX(sc.changed_at))) AS period_end_date,
                strftime('%H:%M', datetime(MAX(sc.changed_at))) AS period_end_time,
                strftime('%Y-%m-%d', datetime(MAX(sc.changed_at))) AS movement_date,
                strftime('%H:%M', datetime(MAX(sc.changed_at))) AS movement_time,
                strftime('%Y-%m-%d %H:%M', datetime(MAX(sc.changed_at))) AS formatted_date
            FROM stock_changes sc
            JOIN products p ON sc.product_id = p.id
            WHERE 1=1 $phantomSql $searchCondition $columnCondition
            GROUP BY $groupBy
            $orderClause
            $limitClause
        ";
    } else {
        $listSelect = stockTrackingListSelectSql();
        $sql = "
            SELECT $listSelect
            FROM stock_changes sc
            JOIN products p ON sc.product_id = p.id
            WHERE 1=1 $phantomSql $searchCondition $columnCondition
            $orderClause
            $limitClause
        ";
    }

    $stmt = $db->prepare($sql);
    stockTrackingBindWhereParams($stmt, $search, $columnBinds);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if ($viewMode === 'summed') {
        return stockTrackingEnrichSummedRows($db, $rows, $searchCondition, $search, $columnCondition, $columnBinds);
    }
    if ($viewMode === 'product') {
        return stockTrackingEnrichProductGroupedRows($db, $rows, $searchCondition, $search, $columnCondition, $columnBinds);
    }

    $rows = stockTrackingEnrichRowBalances($db, $rows);

    return stockTrackingEnrichRowUsernames($db, $rows);
}

/**
 * Attach balance before (first line) and after (last line) within the filtered group.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function stockTrackingEnrichSummedRows(
    PDO $db,
    array $rows,
    string $searchCondition,
    ?string $search,
    string $columnCondition,
    array $columnBinds
): array {
    if ($rows === []) {
        return [];
    }

    $listSelect = stockTrackingListSelectSql();
    $phantomSql = stockTrackingPhantomExcludeWhereSql();

    $firstStmt = $db->prepare("
        SELECT $listSelect
        FROM stock_changes sc
        JOIN products p ON sc.product_id = p.id
        WHERE sc.product_id = :product_id
          AND sc.action = :action
          AND date(datetime(sc.changed_at)) = :movement_day
          AND TRIM(COALESCE(sc.username, '')) = :username_key
          $phantomSql
          $searchCondition
          $columnCondition
        ORDER BY sc.changed_at ASC, sc.id ASC
        LIMIT 1
    ");
    $lastStmt = $db->prepare("
        SELECT $listSelect
        FROM stock_changes sc
        JOIN products p ON sc.product_id = p.id
        WHERE sc.product_id = :product_id
          AND sc.action = :action
          AND date(datetime(sc.changed_at)) = :movement_day
          AND TRIM(COALESCE(sc.username, '')) = :username_key
          $phantomSql
          $searchCondition
          $columnCondition
        ORDER BY sc.changed_at DESC, sc.id DESC
        LIMIT 1
    ");

    foreach ($rows as $i => $row) {
        $params = array_merge([
            ':product_id' => (int) $row['product_id'],
            ':action' => (string) $row['action'],
            ':movement_day' => (string) ($row['group_day'] ?? $row['period_start_date'] ?? ''),
            ':username_key' => (string) ($row['group_username'] ?? ''),
        ], $columnBinds);
        if ($search) {
            $params[':search'] = '%' . $search . '%';
        }

        $firstStmt->execute($params);
        $first = stockTrackingEnrichRowBalances($db, [$firstStmt->fetch(PDO::FETCH_ASSOC) ?: []])[0] ?? [];

        $lastStmt->execute($params);
        $last = stockTrackingEnrichRowBalances($db, [$lastStmt->fetch(PDO::FETCH_ASSOC) ?: []])[0] ?? [];

        $rows[$i]['resolved_old_quantity'] = $first['resolved_old_quantity'] ?? $first['old_quantity'] ?? null;
        $rows[$i]['resolved_new_quantity'] = $last['resolved_new_quantity'] ?? $last['new_quantity'] ?? null;
        $rows[$i]['is_summed'] = true;
        $rows[$i]['line_count'] = (int) ($row['line_count'] ?? 1);

        $username = trim((string) ($row['username'] ?? ''));
        $rows[$i]['username'] = $username;
        $rows[$i]['display_username'] = stockTrackingResolveRowUsername($db, $rows[$i]);

        $when = stockTrackingFormatSummedWhen($rows[$i]);
        $rows[$i]['when_display_date'] = $when['date'];
        $rows[$i]['when_display_sub'] = $when['sub'];
        $rows[$i]['when_display_sub_is_period'] = $when['sub_is_period'];
    }

    return $rows;
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function stockTrackingEnrichProductGroupedRows(
    PDO $db,
    array $rows,
    string $searchCondition,
    ?string $search,
    string $columnCondition,
    array $columnBinds
): array {
    if ($rows === []) {
        return [];
    }

    $listSelect = stockTrackingListSelectSql();
    $phantomSql = stockTrackingPhantomExcludeWhereSql();

    $firstStmt = $db->prepare("
        SELECT $listSelect
        FROM stock_changes sc
        JOIN products p ON sc.product_id = p.id
        WHERE sc.product_id = :product_id
          $phantomSql
          $searchCondition
          $columnCondition
        ORDER BY sc.changed_at ASC, sc.id ASC
        LIMIT 1
    ");
    $lastStmt = $db->prepare("
        SELECT $listSelect
        FROM stock_changes sc
        JOIN products p ON sc.product_id = p.id
        WHERE sc.product_id = :product_id
          $phantomSql
          $searchCondition
          $columnCondition
        ORDER BY sc.changed_at DESC, sc.id DESC
        LIMIT 1
    ");

    foreach ($rows as $i => $row) {
        $params = array_merge([
            ':product_id' => (int) $row['product_id'],
        ], $columnBinds);
        if ($search) {
            $params[':search'] = '%' . $search . '%';
        }

        $firstStmt->execute($params);
        $first = stockTrackingEnrichRowBalances($db, [$firstStmt->fetch(PDO::FETCH_ASSOC) ?: []])[0] ?? [];

        $lastStmt->execute($params);
        $last = stockTrackingEnrichRowBalances($db, [$lastStmt->fetch(PDO::FETCH_ASSOC) ?: []])[0] ?? [];

        $rows[$i]['resolved_old_quantity'] = $first['resolved_old_quantity'] ?? $first['old_quantity'] ?? null;
        $rows[$i]['resolved_new_quantity'] = $last['resolved_new_quantity'] ?? $last['new_quantity'] ?? null;
        $rows[$i]['is_summed'] = true;
        $rows[$i]['line_count'] = (int) ($row['line_count'] ?? 1);
        $rows[$i]['sold_units'] = (int) ($row['sold_units'] ?? 0);

        $distinctUsers = (int) ($row['distinct_user_count'] ?? 0);
        $username = trim((string) ($row['username'] ?? ''));
        if ($distinctUsers > 1) {
            $rows[$i]['username'] = $username;
            $rows[$i]['display_username'] = 'Multiple';
        } else {
            $rows[$i]['username'] = $username;
            $rows[$i]['display_username'] = stockTrackingResolveRowUsername($db, $rows[$i]);
        }

        $when = stockTrackingFormatSummedWhen($rows[$i]);
        $rows[$i]['when_display_date'] = $when['date'];
        $rows[$i]['when_display_sub'] = $when['sub'];
        $rows[$i]['when_display_sub_is_period'] = $when['sub_is_period'];
    }

    return $rows;
}
