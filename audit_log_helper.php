<?php

/**
 * Unified audit log: login/logout, sales, receiving, adjustments, opening/closing stock,
 * voids/deletes (orders, tabs, credit), deleted expenses/products, and stock reversals.
 */
function buildAuditLogReportData(
    PDO $db,
    ?PDO $userDb,
    string $startDate,
    string $endDate,
    int $limit = 1000,
    int $offset = 0,
    bool $runMaintenance = true,
    string $search = '',
    string $sourceFilter = '',
    string $userFilter = ''
): array
{
    if ($runMaintenance) {
        require_once __DIR__ . '/ensure_stock_changes_username.php';
        require_once __DIR__ . '/includes/product_price_change_lib.php';
        ensureStockChangesUsernameColumn($db);
        backfillStockChangesUsernames($db);
        ensureProductPriceChangesSchema($db);
    }

    $userMap = auditLogBuildUserMap($userDb);
    $logs = [];
    $start = auditLogSanitizeDate($startDate);
    $end = auditLogSanitizeDate($endDate);
    $dateBetween = "BETWEEN '{$start}' AND '{$end}'";

    $parts = [];

    if (auditLogTableExists($db, 'user_log')) {
        $parts[] = "
            SELECT
                'auth' AS source,
                CAST(ul.action_type AS TEXT) AS action_type,
                ul.action_time AS action_time,
                CAST(ul.user_id AS TEXT) AS username,
                NULL AS amount,
                CAST(ul.action_type AS TEXT) AS detail
            FROM user_log ul
            WHERE DATE(ul.action_time) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'orders')) {
        $parts[] = "
            SELECT
                'sale' AS source,
                'sale' AS action_type,
                o.created_at AS action_time,
                CAST(o.cashier_id AS TEXT) AS username,
                CAST(o.total AS REAL) AS amount,
                'Order #' || o.id AS detail
            FROM orders o
            WHERE DATE(o.created_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'credit_sales')) {
        $parts[] = "
            SELECT
                'sale' AS source,
                'credit_sale' AS action_type,
                cs.created_at AS action_time,
                CAST(cs.cashier_id AS TEXT) AS username,
                CAST(cs.total_amount AS REAL) AS amount,
                'Credit sale #' || cs.id AS detail
            FROM credit_sales cs
            WHERE DATE(cs.created_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'receiving_records')) {
        $parts[] = "
            SELECT
                'receiving' AS source,
                'receiving' AS action_type,
                rr.receiving_date AS action_time,
                CAST(rr.username AS TEXT) AS username,
                CAST(rr.total_cost AS REAL) AS amount,
                (CAST(rr.total_items AS TEXT) || ' items / qty ' || CAST(rr.total_quantity AS TEXT)) AS detail
            FROM receiving_records rr
            WHERE DATE(rr.receiving_date) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'stock_changes') && auditLogTableExists($db, 'products')) {
        $parts[] = "
            SELECT
                'adjustment' AS source,
                CAST(sc.action AS TEXT) AS action_type,
                sc.changed_at AS action_time,
                CAST(COALESCE(NULLIF(TRIM(sc.username), ''), '') AS TEXT) AS username,
                NULL AS amount,
                (COALESCE(p.name, 'Product #' || CAST(sc.product_id AS TEXT))
                    || ': ' || CAST(sc.quantity_change AS TEXT)
                    || ' (' || CAST(sc.old_quantity AS TEXT) || '→' || CAST(sc.new_quantity AS TEXT) || ')') AS detail
            FROM stock_changes sc
            LEFT JOIN products p ON p.id = sc.product_id
            WHERE DATE(sc.changed_at) {$dateBetween}
              AND (
                  LOWER(CAST(sc.action AS TEXT)) IN (
                      'adjust', 'damaged', 'add', 'tip', 'restock',
                      'opening stock adjustment', 'closing stock adjustment'
                  )
                  OR LOWER(CAST(sc.action AS TEXT)) LIKE '%reversal%'
                  OR LOWER(CAST(sc.action AS TEXT)) LIKE '%delete%'
              )
        ";
    }

    if (auditLogTableExists($db, 'void_transactions')) {
        $voidDetailSql = "
                (CASE
                    WHEN vt.order_id IS NOT NULL AND vt.order_id > 0 THEN
                        'Order #' || CAST(vt.order_id AS TEXT)
                        || COALESCE(' · ' || NULLIF(TRIM(CAST(vt.payment_method AS TEXT)), ''), '')
                    WHEN vt.credit_sale_id IS NOT NULL AND vt.credit_sale_id > 0 THEN
                        'Credit sale #' || CAST(vt.credit_sale_id AS TEXT)
                        || COALESCE(' · ' || NULLIF(TRIM(CAST(vt.creditor_name AS TEXT)), ''), '')
                    WHEN vt.tab_id IS NOT NULL AND vt.tab_id > 0 THEN
                        COALESCE('Tab: ' || NULLIF(TRIM(CAST(vt.tab_name AS TEXT)), '') || ' ', '')
                        || '(#' || CAST(vt.tab_id AS TEXT) || ')'
                        || COALESCE(' · ' || NULLIF(TRIM(CAST(vt.payment_method AS TEXT)), ''), '')
                    ELSE 'Record #' || CAST(vt.id AS TEXT)
                END)";

        $parts[] = "
            SELECT
                'void' AS source,
                LOWER(COALESCE(NULLIF(TRIM(CAST(vt.void_source AS TEXT)), ''), 'void')) AS action_type,
                vt.voided_at AS action_time,
                CAST(vt.cashier_id AS TEXT) AS username,
                CAST(vt.total AS REAL) AS amount,
                {$voidDetailSql} AS detail
            FROM void_transactions vt
            WHERE DATE(vt.voided_at) {$dateBetween}
              AND COALESCE(NULLIF(TRIM(CAST(vt.void_source AS TEXT)), ''), 'void') <> 'reversed'
        ";

        $parts[] = "
            SELECT
                'reversed' AS source,
                'reversed_transaction' AS action_type,
                vt.voided_at AS action_time,
                CAST(vt.cashier_id AS TEXT) AS username,
                CAST(vt.total AS REAL) AS amount,
                ('Reversed checkout · ' || {$voidDetailSql}) AS detail
            FROM void_transactions vt
            WHERE DATE(vt.voided_at) {$dateBetween}
              AND COALESCE(NULLIF(TRIM(CAST(vt.void_source AS TEXT)), ''), 'void') = 'reversed'
        ";
    }

    if (auditLogTableExists($db, 'deleted_products')) {
        $parts[] = "
            SELECT
                'product' AS source,
                'deleted_product' AS action_type,
                dp.deleted_at AS action_time,
                CAST(dp.deleted_by AS TEXT) AS username,
                CAST(dp.price AS REAL) AS amount,
                ('Deleted product: ' || dp.name
                    || ' (id ' || CAST(dp.product_id AS TEXT)
                    || ', qty ' || CAST(COALESCE(dp.quantity, 0) AS TEXT) || ')') AS detail
            FROM deleted_products dp
            WHERE DATE(dp.deleted_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'opening_stock') && auditLogTableExists($db, 'products')) {
        $parts[] = "
            SELECT
                'opening_stock' AS source,
                'opening_stock' AS action_type,
                os.recorded_at AS action_time,
                CAST(os.recorded_by AS TEXT) AS username,
                NULL AS amount,
                (COALESCE(p.name, 'Product #' || CAST(os.product_id AS TEXT))
                    || ': qty ' || CAST(os.opening_quantity AS TEXT)) AS detail
            FROM opening_stock os
            LEFT JOIN products p ON p.id = os.product_id
            WHERE DATE(os.recorded_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'closing_stock') && auditLogTableExists($db, 'products')) {
        $parts[] = "
            SELECT
                'closing_stock' AS source,
                'closing_stock' AS action_type,
                cs.recorded_at AS action_time,
                CAST(cs.recorded_by AS TEXT) AS username,
                NULL AS amount,
                (COALESCE(p.name, 'Product #' || CAST(cs.product_id AS TEXT))
                    || ': qty ' || CAST(cs.closing_quantity AS TEXT)) AS detail
            FROM closing_stock cs
            LEFT JOIN products p ON p.id = cs.product_id
            WHERE DATE(cs.recorded_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'deleted_expenses')) {
        $parts[] = "
            SELECT
                'expense' AS source,
                'deleted_expense' AS action_type,
                de.deleted_at AS action_time,
                CAST(de.deleted_by AS TEXT) AS username,
                CAST(de.amount AS REAL) AS amount,
                ('Deleted expense #' || de.cash_transaction_id
                    || COALESCE(': ' || de.description, '')) AS detail
            FROM deleted_expenses de
            WHERE DATE(de.deleted_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'report_transaction_edits')) {
        $parts[] = "
            SELECT
                'sale_edit' AS source,
                'edited_order' AS action_type,
                rte.edited_at AS action_time,
                CAST(rte.edited_by AS TEXT) AS username,
                CAST(rte.new_total AS REAL) AS amount,
                CAST(rte.change_detail AS TEXT) AS detail
            FROM report_transaction_edits rte
            WHERE DATE(rte.edited_at) {$dateBetween}
        ";
    }

    if (auditLogTableExists($db, 'product_price_changes')) {
        $parts[] = "
            SELECT
                'price_change' AS source,
                CASE WHEN ppc.field = 'buying_price' THEN 'cost_change' ELSE 'price_change' END AS action_type,
                ppc.changed_at AS action_time,
                CAST(COALESCE(NULLIF(TRIM(ppc.username), ''), 'Unknown') AS TEXT) AS username,
                CAST(ppc.new_value AS REAL) AS amount,
                (COALESCE(ppc.product_name, 'Product #' || CAST(ppc.product_id AS TEXT))
                    || ' · '
                    || CASE WHEN ppc.field = 'buying_price' THEN 'Cost' ELSE 'Price' END
                    || ': '
                    || printf('%.2f', COALESCE(ppc.old_value, 0))
                    || ' → '
                    || printf('%.2f', COALESCE(ppc.new_value, 0))
                    || COALESCE(' · ' || ppc.source, '')) AS detail
            FROM product_price_changes ppc
            WHERE DATE(ppc.changed_at) {$dateBetween}
        ";
    }

    if (empty($parts)) {
        return [
            'logs' => [],
            'summary' => auditLogEmptySummary(),
        ];
    }

    try {
        $rows = auditLogFetchUnionRows(
            $db,
            $parts,
            getActivityLogClearedAt($db),
            $search,
            $limit,
            $offset,
            $sourceFilter,
            $userFilter
        );
    } catch (PDOException $e) {
        error_log('Audit log query failed: ' . $e->getMessage());
        $rows = [];
    }

    $summary = auditLogEmptySummary();

    foreach ($rows as $row) {
        $username = trim((string) ($row['username'] ?? ''));
        $source = (string) ($row['source'] ?? '');
        $action = (string) ($row['action_type'] ?? '');

        // Resolve numeric user ids (opening/closing stock recorded_by)
        if ($username !== '' && ctype_digit($username) && isset($userMap[$username])) {
            $username = $userMap[$username];
        }
        if ($username === '' || $username === '0') {
            $username = 'Unknown';
        }

        $normalizedAction = auditLogNormalizeAction($action, $source);
        $logs[] = [
            'source' => $source,
            'action_type' => $normalizedAction,
            'action_time' => $row['action_time'] ?? '',
            'username' => $username,
            'amount' => isset($row['amount']) && $row['amount'] !== null && $row['amount'] !== ''
                ? (float) $row['amount']
                : null,
            'detail' => (string) ($row['detail'] ?? ''),
        ];

        $summary['total_entries']++;
        if ($source === 'auth') {
            $summary['auth']++;
        } elseif ($source === 'sale') {
            $summary['sales']++;
        } elseif ($source === 'receiving') {
            $summary['receiving']++;
        } elseif ($source === 'adjustment') {
            $summary['adjustments']++;
        } elseif ($source === 'opening_stock') {
            $summary['opening_stock']++;
        } elseif ($source === 'closing_stock') {
            $summary['closing_stock']++;
        } elseif ($source === 'expense') {
            if (!isset($summary['expenses'])) {
                $summary['expenses'] = 0;
            }
            $summary['expenses']++;
        } elseif ($source === 'void') {
            if (!isset($summary['voids'])) {
                $summary['voids'] = 0;
            }
            $summary['voids']++;
        } elseif ($source === 'reversed') {
            if (!isset($summary['reversed'])) {
                $summary['reversed'] = 0;
            }
            $summary['reversed']++;
        } elseif ($source === 'product') {
            if (!isset($summary['deleted_products'])) {
                $summary['deleted_products'] = 0;
            }
            $summary['deleted_products']++;
        } elseif ($source === 'sale_edit') {
            if (!isset($summary['transaction_edits'])) {
                $summary['transaction_edits'] = 0;
            }
            $summary['transaction_edits']++;
        } elseif ($source === 'price_change') {
            if (!isset($summary['price_changes'])) {
                $summary['price_changes'] = 0;
            }
            $summary['price_changes']++;
        }
    }

    return [
        'logs' => $logs,
        'summary' => $summary,
    ];
}

/**
 * Paginated activity rows for admin/logs (fast — no schema backfill, one page of HTML).
 *
 * @return array{logs: list<array>, page: int, per_page: int, has_prev: bool, has_next: bool}
 */
function buildAuditLogActivityPage(
    PDO $db,
    ?PDO $userDb,
    int $page,
    int $perPage = 25,
    array $listFilters = []
): array {
    ensureAuditLogListIndexes($db);
    $page = max(1, $page);
    $perPage = min(100, max(10, $perPage));
    $offset = ($page - 1) * $perPage;
    $fetchLimit = $perPage + 1;

    $parsed = auditLogNormalizeListFilters($listFilters);
    [$startDate, $endDate] = auditLogDateRangeFromPreset($parsed['range']);

    $data = buildAuditLogReportData(
        $db,
        $userDb,
        $startDate,
        $endDate,
        $fetchLimit,
        $offset,
        false,
        $parsed['q'],
        $parsed['source'],
        $parsed['user']
    );

    $logs = $data['logs'] ?? [];
    $hasNext = count($logs) > $perPage;
    if ($hasNext) {
        array_pop($logs);
    }

    $normalized = [];
    foreach ($logs as $log) {
        $normalized[] = [
            'source' => $log['source'],
            'user_id' => $log['username'],
            'action_type' => $log['action_type'],
            'action_time' => $log['action_time'],
            'cashier_id' => $log['username'],
            'amount' => $log['amount'],
            'username' => $log['username'],
            'detail' => $log['detail'],
        ];
    }

    return [
        'logs' => $normalized,
        'page' => $page,
        'per_page' => $perPage,
        'has_prev' => $page > 1,
        'has_next' => $hasNext,
    ];
}

/** @deprecated Use buildAuditLogActivityPage */
function buildAuditLogActivityRows(PDO $db, ?PDO $userDb = null, int $limit = 5000): array
{
    $page = buildAuditLogActivityPage($db, $userDb, 1, min(100, max(1, $limit)), ['range' => 'all']);

    return $page['logs'];
}

function auditLogBadgeClass(string $actionType): string
{
    $action = strtolower($actionType);
    if (in_array($action, ['login', 'sale', 'receiving', 'opening_stock'], true)) {
        return 'badge-success';
    }
    if (in_array($action, ['logout', 'damaged', 'adjust', 'closing_stock', 'deleted_expense', 'deleted_product', 'edited_order'], true)) {
        return 'badge-warning';
    }
    if (in_array($action, ['reversed', 'reversed_transaction'], true)) {
        return 'badge-warning';
    }
    if (preg_match('/^(deleted_|voided_)/', $action) || in_array($action, ['void', 'deleted_order', 'deleted_credit', 'deleted_tab', 'voided_tab'], true)) {
        return 'badge-danger';
    }
    if (in_array($action, ['credit_sale'], true)) {
        return 'badge-info';
    }
    return 'badge-info';
}

function auditLogNormalizeAction(string $action, string $source): string
{
    $action = trim($action);
    if ($action === '') {
        return $source !== '' ? $source : 'activity';
    }
    $map = [
        'Adjust' => 'adjust',
        'Restock' => 'restock',
        'Opening Stock Adjustment' => 'opening_adjust',
        'Closing Stock Adjustment' => 'closing_adjust',
    ];
    if (isset($map[$action])) {
        return $map[$action];
    }
    return strtolower(str_replace(' ', '_', $action));
}

function auditLogTableExists(PDO $db, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($db) . ':' . $table;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        $stmt = $db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        $cache[$key] = $stmt->fetchColumn() !== false;
    } catch (PDOException $e) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

function auditLogBuildUserMap(?PDO $userDb): array
{
    $map = [];
    if (!$userDb) {
        return $map;
    }
    try {
        $rows = $userDb->query('SELECT id, username FROM users')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $map[(string) $row['id']] = (string) $row['username'];
        }
    } catch (PDOException $e) {
    }
    return $map;
}

function auditLogEmptySummary(): array
{
    return [
        'total_entries' => 0,
        'auth' => 0,
        'sales' => 0,
        'receiving' => 0,
        'adjustments' => 0,
        'opening_stock' => 0,
        'closing_stock' => 0,
        'expenses' => 0,
        'voids' => 0,
        'reversed' => 0,
        'deleted_products' => 0,
        'transaction_edits' => 0,
        'price_changes' => 0,
    ];
}

function auditLogSanitizeDate(string $date): string
{
    $dt = DateTime::createFromFormat('Y-m-d', $date);
    if ($dt && $dt->format('Y-m-d') === $date) {
        return $date;
    }
    return date('Y-m-d');
}

function ensureActivityLogClearedAtColumn(PDO $db): void
{
    try {
        $db->exec('ALTER TABLE product_settings ADD COLUMN activity_log_cleared_at TEXT');
    } catch (PDOException $e) {
        // column exists
    }
}

function getActivityLogClearedAt(PDO $db): ?string
{
    if (!auditLogTableExists($db, 'product_settings')) {
        return null;
    }
    ensureActivityLogClearedAtColumn($db);
    try {
        $value = $db->query('SELECT activity_log_cleared_at FROM product_settings LIMIT 1')->fetchColumn();
        if ($value === false || $value === null || trim((string) $value) === '') {
            return null;
        }

        return trim((string) $value);
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * Hide past activity on the logs screen and in audit log reports. Does not delete sales, stock, or orders.
 */
function clearActivityLogDisplay(PDO $db): void
{
    ensureActivityLogClearedAtColumn($db);
    $now = date('Y-m-d H:i:s');
    $db->exec('UPDATE product_settings SET activity_log_cleared_at = ' . $db->quote($now));
    if (auditLogTableExists($db, 'user_log')) {
        $db->exec('DELETE FROM user_log');
    }
}

function ensureAuditLogListIndexes(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $indexes = [
        'CREATE INDEX IF NOT EXISTS idx_orders_created_at ON orders(created_at)',
        'CREATE INDEX IF NOT EXISTS idx_user_log_action_time ON user_log(action_time)',
        'CREATE INDEX IF NOT EXISTS idx_opening_stock_recorded_at ON opening_stock(recorded_at)',
        'CREATE INDEX IF NOT EXISTS idx_closing_stock_recorded_at ON closing_stock(recorded_at)',
        'CREATE INDEX IF NOT EXISTS idx_stock_changes_changed_at ON stock_changes(changed_at)',
        'CREATE INDEX IF NOT EXISTS idx_void_transactions_voided_at ON void_transactions(voided_at)',
    ];
    foreach ($indexes as $sql) {
        try {
            $db->exec($sql);
        } catch (PDOException $e) {
            // ignore missing tables/columns
        }
    }
}

/**
 * @param list<string> $parts
 * @return list<array<string, mixed>>
 */
function auditLogActivitySourceOptions(): array
{
    return [
        '' => 'All types',
        'sale' => 'Sales & credit',
        'auth' => 'Login / logout',
        'receiving' => 'Receiving',
        'opening_stock' => 'Opening stock',
        'closing_stock' => 'Closing stock',
        'adjustment' => 'Adjustments',
        'void' => 'Voids',
        'reversed' => 'Reversed checkout',
        'product' => 'Deleted products',
        'expense' => 'Deleted expenses',
        'sale_edit' => 'Edited orders',
        'price_change' => 'Price changes',
    ];
}

function auditLogActivityRangeOptions(): array
{
    return [
        'today' => 'Today',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        '90d' => 'Last 90 days',
        'all' => 'All time',
    ];
}

/**
 * @param array<string, mixed> $input
 * @return array{q: string, source: string, user: string, range: string}
 */
function auditLogNormalizeListFilters(array $input): array
{
    $allowedSources = array_keys(auditLogActivitySourceOptions());
    $source = isset($input['source']) ? preg_replace('/[^a-z_]/', '', (string) $input['source']) : '';
    if (!in_array($source, $allowedSources, true)) {
        $source = '';
    }

    $allowedRanges = array_keys(auditLogActivityRangeOptions());
    $range = isset($input['range']) ? preg_replace('/[^a-z0-9]/', '', (string) $input['range']) : '30d';
    if (!in_array($range, $allowedRanges, true)) {
        $range = '30d';
    }

    return [
        'q' => isset($input['q']) ? trim((string) $input['q']) : '',
        'source' => $source,
        'user' => isset($input['user']) ? trim((string) $input['user']) : '',
        'range' => $range,
    ];
}

/** @return array{0: string, 1: string} */
function auditLogDateRangeFromPreset(string $range): array
{
    $end = date('Y-m-d');
    switch ($range) {
        case 'today':
            return [$end, $end];
        case '7d':
            return [date('Y-m-d', strtotime('-6 days')), $end];
        case '30d':
            return [date('Y-m-d', strtotime('-29 days')), $end];
        case '90d':
            return [date('Y-m-d', strtotime('-89 days')), $end];
        case 'all':
        default:
            return ['1970-01-01', $end];
    }
}

/**
 * @param array{q?: string, source?: string, user?: string, range?: string} $filters
 */
function auditLogBuildListQuery(array $filters, int $page = 1): string
{
    $params = auditLogNormalizeListFilters($filters);
    $params['page'] = max(1, $page);
    $params = array_filter($params, static function ($value) {
        return $value !== '' && $value !== null;
    });
    if (($params['range'] ?? '') === '30d') {
        unset($params['range']);
    }

    return 'logs?' . http_build_query($params);
}

/**
 * @return list<string>
 */
function auditLogFetchDistinctUsernames(?PDO $userDb): array
{
    if (!$userDb) {
        return [];
    }
    try {
        $rows = $userDb->query(
            "SELECT username FROM users WHERE username IS NOT NULL AND TRIM(username) != '' ORDER BY username COLLATE NOCASE"
        )->fetchAll(PDO::FETCH_COLUMN);

        return array_values(array_filter(array_map('strval', $rows)));
    } catch (PDOException $e) {
        return [];
    }
}

function auditLogFetchUnionRows(
    PDO $db,
    array $parts,
    ?string $clearedAt,
    string $search,
    int $limit,
    int $offset,
    string $sourceFilter = '',
    string $userFilter = ''
): array {
    if ($parts === []) {
        return [];
    }

    $union = implode(' UNION ALL ', $parts);
    $sql = 'SELECT * FROM (' . $union . ') AS _audit WHERE 1=1';
    $params = [];

    if ($clearedAt !== null && $clearedAt !== '') {
        $sql .= ' AND datetime(_audit.action_time) > datetime(?)';
        $params[] = $clearedAt;
    }

    $search = trim($search);
    if ($search !== '') {
        $like = '%' . strtolower($search) . '%';
        $sql .= " AND (LOWER(COALESCE(_audit.detail, '')) LIKE ?"
            . " OR LOWER(COALESCE(_audit.username, '')) LIKE ?"
            . " OR LOWER(COALESCE(_audit.source, '')) LIKE ?"
            . " OR LOWER(COALESCE(_audit.action_type, '')) LIKE ?)";
        array_push($params, $like, $like, $like, $like);
    }

    $sourceFilter = preg_replace('/[^a-z_]/', '', $sourceFilter);
    if ($sourceFilter !== '') {
        $sql .= ' AND _audit.source = ?';
        $params[] = $sourceFilter;
    }

    $userFilter = trim($userFilter);
    if ($userFilter !== '') {
        $sql .= ' AND LOWER(COALESCE(_audit.username, \'\')) = LOWER(?)';
        $params[] = $userFilter;
    }

    $sql .= ' ORDER BY action_time DESC LIMIT ? OFFSET ?';
    $params[] = max(1, $limit);
    $params[] = max(0, $offset);

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
