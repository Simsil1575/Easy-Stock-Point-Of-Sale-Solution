<?php

/**
 * Audit trail for product shelf price and cost (buying_price) changes.
 */

function ensureProductPriceChangesSchema(PDO $db): void
{
    static $done = [];
    $key = spl_object_id($db);
    if (isset($done[$key])) {
        return;
    }
    $done[$key] = true;

    $db->exec("
        CREATE TABLE IF NOT EXISTS product_price_changes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_id INTEGER NOT NULL,
            product_name TEXT,
            field TEXT NOT NULL,
            old_value REAL,
            new_value REAL,
            changed_at TEXT NOT NULL DEFAULT (datetime('now')),
            username TEXT,
            source TEXT
        )
    ");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ppc_changed_at ON product_price_changes(changed_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_ppc_product_id ON product_price_changes(product_id)');
}

function productPriceChangeFieldLabel(string $field): string
{
    return $field === 'buying_price' ? 'Cost' : 'Price';
}

function productPriceChangeSourceLabel(string $source): string
{
    $map = [
        'inventory_inline' => 'Inventory (inline edit)',
        'inventory_form' => 'Inventory (edit form)',
        'product_add' => 'New product',
        'receiving' => 'Stock receiving',
        'vat_bulk' => 'VAT settings (bulk)',
    ];
    return $map[$source] ?? ($source !== '' ? $source : '—');
}

function productPriceValuesDiffer($old, $new): bool
{
    $o = $old === null || $old === '' ? null : (float) $old;
    $n = $new === null || $new === '' ? null : (float) $new;
    if ($o === null && $n === null) {
        return false;
    }
    if ($o === null || $n === null) {
        return true;
    }

    return abs($o - $n) > 0.00001;
}

/**
 * @param array{price?: mixed, buying_price?: mixed, name?: string, id?: int} $before
 * @param array{price?: mixed, buying_price?: mixed, name?: string, id?: int} $after
 */
function recordProductPriceChangesFromRows(
    PDO $db,
    array $before,
    array $after,
    string $username,
    string $source,
    ?string $changedAt = null
): void {
    ensureProductPriceChangesSchema($db);

    $productId = (int) ($after['id'] ?? $before['id'] ?? 0);
    if ($productId <= 0) {
        return;
    }

    $productName = trim((string) ($after['name'] ?? $before['name'] ?? ''));
    $fields = ['price', 'buying_price'];

    foreach ($fields as $field) {
        $oldVal = $before[$field] ?? null;
        $newVal = $after[$field] ?? null;
        if (!productPriceValuesDiffer($oldVal, $newVal)) {
            continue;
        }
        recordProductPriceChange(
            $db,
            $productId,
            $field,
            $oldVal === null || $oldVal === '' ? null : (float) $oldVal,
            $newVal === null || $newVal === '' ? null : (float) $newVal,
            $username,
            $source,
            $productName,
            $changedAt
        );
    }
}

function recordProductPriceChange(
    PDO $db,
    int $productId,
    string $field,
    ?float $oldValue,
    ?float $newValue,
    string $username,
    string $source,
    ?string $productName = null,
    ?string $changedAt = null
): void {
    if ($productId <= 0 || !in_array($field, ['price', 'buying_price'], true)) {
        return;
    }
    if (!productPriceValuesDiffer($oldValue, $newValue)) {
        return;
    }

    ensureProductPriceChangesSchema($db);

    if ($productName === null || $productName === '') {
        $nameStmt = $db->prepare('SELECT name FROM products WHERE id = ? LIMIT 1');
        $nameStmt->execute([$productId]);
        $productName = (string) ($nameStmt->fetchColumn() ?: '');
    }

    $at = $changedAt !== null && $changedAt !== '' ? $changedAt : date('Y-m-d H:i:s');

    $stmt = $db->prepare(
        'INSERT INTO product_price_changes
            (product_id, product_name, field, old_value, new_value, changed_at, username, source)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $productId,
        $productName,
        $field,
        $oldValue,
        $newValue,
        $at,
        $username !== '' ? $username : 'Unknown',
        $source,
    ]);
}

/**
 * Log a single-field inline update (update_product.php).
 */
function recordProductPriceChangeSqlite3(
    SQLite3 $db,
    int $productId,
    string $field,
    $oldValue,
    $newValue,
    string $username,
    string $source,
    ?string $productName = null
): void {
    if (!in_array($field, ['price', 'buying_price'], true)) {
        return;
    }
    if (!productPriceValuesDiffer($oldValue, $newValue)) {
        return;
    }

    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS product_price_changes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id INTEGER NOT NULL,
                product_name TEXT,
                field TEXT NOT NULL,
                old_value REAL,
                new_value REAL,
                changed_at TEXT NOT NULL DEFAULT (datetime('now')),
                username TEXT,
                source TEXT
            )
        ");

        if ($productName === null || $productName === '') {
            $nameStmt = $db->prepare('SELECT name FROM products WHERE id = :id LIMIT 1');
            $nameStmt->bindValue(':id', $productId, SQLITE3_INTEGER);
            $res = $nameStmt->execute();
            $row = $res ? $res->fetchArray(SQLITE3_ASSOC) : false;
            $productName = $row ? (string) ($row['name'] ?? '') : '';
        }

        $stmt = $db->prepare(
            'INSERT INTO product_price_changes
                (product_id, product_name, field, old_value, new_value, changed_at, username, source)
             VALUES (:product_id, :product_name, :field, :old_value, :new_value, datetime(\'now\'), :username, :source)'
        );
        $stmt->bindValue(':product_id', $productId, SQLITE3_INTEGER);
        $stmt->bindValue(':product_name', $productName, SQLITE3_TEXT);
        $stmt->bindValue(':field', $field, SQLITE3_TEXT);
        if ($oldValue === null || $oldValue === '') {
            $stmt->bindValue(':old_value', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':old_value', (float) $oldValue, SQLITE3_FLOAT);
        }
        if ($newValue === null || $newValue === '') {
            $stmt->bindValue(':new_value', null, SQLITE3_NULL);
        } else {
            $stmt->bindValue(':new_value', (float) $newValue, SQLITE3_FLOAT);
        }
        $stmt->bindValue(':username', $username !== '' ? $username : 'Unknown', SQLITE3_TEXT);
        $stmt->bindValue(':source', $source, SQLITE3_TEXT);
        $stmt->execute();
    } catch (Throwable $e) {
        error_log('recordProductPriceChangeSqlite3: ' . $e->getMessage());
    }
}

/**
 * @return array{rows: list<array<string, mixed>>, summary: array<string, int|float>}
 */
function productPriceChangesBuildReportData(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    ?string $productSearch = null
): array {
    ensureProductPriceChangesSchema($db);

    $sql = "
        SELECT ppc.*,
               COALESCE(ppc.product_name, p.name, 'Product #' || ppc.product_id) AS display_name
        FROM product_price_changes ppc
        LEFT JOIN products p ON p.id = ppc.product_id
        WHERE ppc.changed_at >= :start AND ppc.changed_at <= :end
    ";
    $params = [':start' => $startDateTime, ':end' => $endDateTime];

    if ($productSearch !== null && trim($productSearch) !== '') {
        $sql .= " AND (ppc.product_name LIKE :search OR p.name LIKE :search)";
        $params[':search'] = '%' . trim($productSearch) . '%';
    }

    $sql .= ' ORDER BY ppc.changed_at DESC, ppc.id DESC';

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $priceChanges = 0;
    $costChanges = 0;
    foreach ($rows as $row) {
        if (($row['field'] ?? '') === 'buying_price') {
            $costChanges++;
        } else {
            $priceChanges++;
        }
    }

    return [
        'changes' => $rows,
        'summary' => [
            'total_changes' => count($rows),
            'price_changes' => $priceChanges,
            'cost_changes' => $costChanges,
        ],
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function productPriceChangesFetchPage(
    PDO $db,
    int $limit,
    int $offset,
    ?string $search = null,
    ?string $fieldFilter = null,
    ?string $dateFrom = null,
    ?string $dateTo = null
): array {
    ensureProductPriceChangesSchema($db);

    $where = ['1=1'];
    $params = [];

    if ($search !== null && trim($search) !== '') {
        $where[] = '(ppc.product_name LIKE :search OR p.name LIKE :search OR ppc.username LIKE :search)';
        $params[':search'] = '%' . trim($search) . '%';
    }
    if ($fieldFilter === 'price' || $fieldFilter === 'buying_price') {
        $where[] = 'ppc.field = :field';
        $params[':field'] = $fieldFilter;
    }
    if ($dateFrom !== null && $dateFrom !== '') {
        $where[] = 'DATE(ppc.changed_at) >= :date_from';
        $params[':date_from'] = $dateFrom;
    }
    if ($dateTo !== null && $dateTo !== '') {
        $where[] = 'DATE(ppc.changed_at) <= :date_to';
        $params[':date_to'] = $dateTo;
    }

    $sql = "
        SELECT ppc.*,
               COALESCE(ppc.product_name, p.name, 'Product #' || ppc.product_id) AS display_name
        FROM product_price_changes ppc
        LEFT JOIN products p ON p.id = ppc.product_id
        WHERE " . implode(' AND ', $where) . "
        ORDER BY ppc.changed_at DESC, ppc.id DESC
        LIMIT " . (int) $limit . ' OFFSET ' . (int) $offset;

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function productPriceChangesCount(
    PDO $db,
    ?string $search = null,
    ?string $fieldFilter = null,
    ?string $dateFrom = null,
    ?string $dateTo = null
): int {
    ensureProductPriceChangesSchema($db);

    $where = ['1=1'];
    $params = [];

    if ($search !== null && trim($search) !== '') {
        $where[] = '(ppc.product_name LIKE :search OR p.name LIKE :search OR ppc.username LIKE :search)';
        $params[':search'] = '%' . trim($search) . '%';
    }
    if ($fieldFilter === 'price' || $fieldFilter === 'buying_price') {
        $where[] = 'ppc.field = :field';
        $params[':field'] = $fieldFilter;
    }
    if ($dateFrom !== null && $dateFrom !== '') {
        $where[] = 'DATE(ppc.changed_at) >= :date_from';
        $params[':date_from'] = $dateFrom;
    }
    if ($dateTo !== null && $dateTo !== '') {
        $where[] = 'DATE(ppc.changed_at) <= :date_to';
        $params[':date_to'] = $dateTo;
    }

    $sql = "
        SELECT COUNT(*)
        FROM product_price_changes ppc
        LEFT JOIN products p ON p.id = ppc.product_id
        WHERE " . implode(' AND ', $where);

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}

function productPriceChangeFormatMoney($value): string
{
    if ($value === null || $value === '') {
        return '—';
    }

    return 'N$ ' . number_format((float) $value, 2);
}
