<?php

declare(strict_types=1);

require_once __DIR__ . '/../terminal_helper.php';
require_once __DIR__ . '/categories_lib.php';

function termCatalogEnsureSchema(PDO $db): void
{
    ensureTerminalSchema($db);
    try {
        $db->exec("ALTER TABLE terminals ADD COLUMN catalog_mode TEXT NOT NULL DEFAULT 'all'");
    } catch (PDOException $e) {
        // Column already exists
    }

    $db->exec("
        CREATE TABLE IF NOT EXISTS terminal_catalog_products (
            mac_address TEXT NOT NULL,
            product_id INTEGER NOT NULL,
            PRIMARY KEY (mac_address, product_id)
        )
    ");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_terminal_catalog_products_mac ON terminal_catalog_products(mac_address)');

    $db->exec("
        CREATE TABLE IF NOT EXISTS terminal_catalog_categories (
            mac_address TEXT NOT NULL,
            category TEXT NOT NULL,
            PRIMARY KEY (mac_address, category)
        )
    ");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_terminal_catalog_categories_mac ON terminal_catalog_categories(mac_address)');
}

function termCatalogNormalizeMode(string $mode): string
{
    $mode = strtolower(trim($mode));
    return $mode === 'restricted' ? 'restricted' : 'all';
}

function termCatalogGetMode(PDO $db, string $mac): string
{
    termCatalogEnsureSchema($db);
    $stmt = $db->prepare('SELECT catalog_mode FROM terminals WHERE mac_address = ? LIMIT 1');
    $stmt->execute([$mac]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return 'all';
    }

    return termCatalogNormalizeMode((string) ($row['catalog_mode'] ?? 'all'));
}

/** @throws RuntimeException */
function termCatalogSetMode(PDO $db, string $mac, string $mode): void
{
    termCatalogEnsureSchema($db);
    $mode = termCatalogNormalizeMode($mode);
    upsertTerminal($db, $mac, null);
    $stmt = $db->prepare('UPDATE terminals SET catalog_mode = ? WHERE mac_address = ?');
    $stmt->execute([$mode, $mac]);
}

/**
 * @return array{restricted: bool, mode: string, product_ids: array<int, true>, categories: array<string, true>}
 */
function termCatalogGetPolicy(PDO $db, ?string $mac): array
{
    $empty = [
        'restricted' => false,
        'mode' => 'all',
        'product_ids' => [],
        'categories' => [],
    ];

    if ($mac === null || trim($mac) === '') {
        return $empty;
    }

    termCatalogEnsureSchema($db);
    $mac = normalizeMacAddress($mac);
    if ($mac === null) {
        return $empty;
    }

    $mode = termCatalogGetMode($db, $mac);
    if ($mode !== 'restricted') {
        return $empty;
    }

    $productIds = [];
    $stmt = $db->prepare('SELECT product_id FROM terminal_catalog_products WHERE mac_address = ?');
    $stmt->execute([$mac]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $id = (int) $id;
        if ($id > 0) {
            $productIds[$id] = true;
        }
    }

    $categories = [];
    $stmt = $db->prepare('SELECT category FROM terminal_catalog_categories WHERE mac_address = ?');
    $stmt->execute([$mac]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cat) {
        $key = strtolower(trim((string) $cat));
        if ($key !== '') {
            $categories[$key] = true;
        }
    }

    return [
        'restricted' => true,
        'mode' => 'restricted',
        'product_ids' => $productIds,
        'categories' => $categories,
    ];
}

function termCatalogIsProductAllowed(PDO $db, ?string $mac, int $productId, ?string $category): bool
{
    $policy = termCatalogGetPolicy($db, $mac);
    if (!$policy['restricted']) {
        return true;
    }

    if ($productId > 0 && isset($policy['product_ids'][$productId])) {
        return true;
    }

    $catKey = strtolower(trim((string) $category));
    if ($catKey !== '' && isset($policy['categories'][$catKey])) {
        return true;
    }

    return false;
}

function termCatalogRowVisible(array $policy, array $productRow): bool
{
    if (empty($policy['restricted'])) {
        return true;
    }

    $id = (int) ($productRow['id'] ?? 0);
    if ($id > 0 && isset($policy['product_ids'][$id])) {
        return true;
    }

    $catKey = strtolower(trim((string) ($productRow['category'] ?? '')));
    if ($catKey !== '' && isset($policy['categories'][$catKey])) {
        return true;
    }

    return false;
}

/**
 * @return list<array{id: int, name: string, quantity: float, price: float, category: string}>
 */
function termCatalogListDirectProducts(PDO $db, string $mac): array
{
    termCatalogEnsureSchema($db);
    $stmt = $db->prepare("
        SELECT p.id, p.name, p.quantity, p.price, COALESCE(TRIM(p.category), '') AS category
        FROM terminal_catalog_products tcp
        INNER JOIN products p ON p.id = tcp.product_id
        WHERE tcp.mac_address = ?
        ORDER BY p.name COLLATE NOCASE
    ");
    $stmt->execute([$mac]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * @return list<string>
 */
function termCatalogListAssignedCategories(PDO $db, string $mac): array
{
    termCatalogEnsureSchema($db);
    $stmt = $db->prepare('SELECT category FROM terminal_catalog_categories WHERE mac_address = ? ORDER BY category COLLATE NOCASE');
    $stmt->execute([$mac]);
    $names = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $cat) {
        $cat = trim((string) $cat);
        if ($cat !== '') {
            $names[] = $cat;
        }
    }
    return $names;
}

/**
 * Count products visible on a terminal (restricted union, or all products when mode is all).
 */
function termCatalogVisibleProductCount(PDO $db, string $mac): int
{
    termCatalogEnsureSchema($db);
    $policy = termCatalogGetPolicy($db, $mac);
    if (!$policy['restricted']) {
        return (int) $db->query('SELECT COUNT(*) FROM products')->fetchColumn();
    }

    $clauses = [];
    $params = [];

    if (!empty($policy['product_ids'])) {
        $ids = array_keys($policy['product_ids']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $clauses[] = "p.id IN ($placeholders)";
        foreach ($ids as $id) {
            $params[] = (int) $id;
        }
    }

    if (!empty($policy['categories'])) {
        $catNames = termCatalogListAssignedCategories($db, $mac);
        if (!empty($catNames)) {
            $catParts = [];
            foreach ($catNames as $catName) {
                $catParts[] = 'TRIM(p.category) = ? COLLATE NOCASE';
                $params[] = $catName;
            }
            $clauses[] = '(' . implode(' OR ', $catParts) . ')';
        }
    }

    if (empty($clauses)) {
        return 0;
    }

    $sql = 'SELECT COUNT(DISTINCT p.id) FROM products p WHERE ' . implode(' OR ', $clauses);
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    return (int) $stmt->fetchColumn();
}

/**
 * @return list<array{mac_address: string, terminal_name: string, last_seen_at: ?string, catalog_mode: string, visible_product_count: int}>
 */
function termCatalogListTerminalRows(PDO $db): array
{
    termCatalogEnsureSchema($db);
    $rows = getAllTerminals($db);
    $out = [];
    foreach ($rows as $row) {
        $mac = (string) ($row['mac_address'] ?? '');
        if ($mac === '') {
            continue;
        }
        $mode = termCatalogGetMode($db, $mac);
        $out[] = [
            'mac_address' => $mac,
            'terminal_name' => (string) ($row['terminal_name'] ?? ''),
            'last_seen_at' => $row['last_seen_at'] ?? null,
            'catalog_mode' => $mode,
            'visible_product_count' => termCatalogVisibleProductCount($db, $mac),
        ];
    }
    return $out;
}

/**
 * Products not already visible on this terminal (for assignment picker).
 *
 * @return list<array{id: int, name: string, quantity: float, price: float, category: string}>
 */
function termCatalogListProductsForPicker(PDO $db, string $mac): array
{
    termCatalogEnsureSchema($db);
    $policy = termCatalogGetPolicy($db, $mac);
    $all = catListAllProductsForAssign($db);
    if (!$policy['restricted']) {
        return $all;
    }

    $picker = [];
    foreach ($all as $row) {
        if (!termCatalogRowVisible($policy, $row)) {
            $picker[] = $row;
        }
    }
    return $picker;
}

/**
 * @return list<string>
 */
function termCatalogListCategoriesForPicker(PDO $db, string $mac): array
{
    $assigned = array_map('strtolower', termCatalogListAssignedCategories($db, $mac));
    $picker = [];
    foreach (catListMerged($db) as $row) {
        $name = (string) $row['category'];
        if ($name === '') {
            continue;
        }
        if (!in_array(strtolower($name), $assigned, true)) {
            $picker[] = $name;
        }
    }
  return $picker;
}

/** @throws RuntimeException */
function termCatalogAssignProducts(PDO $db, string $mac, array $productIds): int
{
    termCatalogEnsureSchema($db);
    upsertTerminal($db, $mac, null);

    $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn($id) => $id > 0)));
    if (empty($ids)) {
        throw new RuntimeException('Select at least one product.');
    }

    $insert = $db->prepare('INSERT OR IGNORE INTO terminal_catalog_products (mac_address, product_id) VALUES (?, ?)');
    $count = 0;
    foreach ($ids as $id) {
        $insert->execute([$mac, $id]);
        $count += (int) $insert->rowCount();
    }

    return $count;
}

/** @throws RuntimeException */
function termCatalogRemoveProducts(PDO $db, string $mac, array $productIds): int
{
    termCatalogEnsureSchema($db);
    $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn($id) => $id > 0)));
    if (empty($ids)) {
        throw new RuntimeException('Select at least one product.');
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("DELETE FROM terminal_catalog_products WHERE mac_address = ? AND product_id IN ($placeholders)");
    $stmt->execute(array_merge([$mac], $ids));

    return (int) $stmt->rowCount();
}

/** @throws RuntimeException */
function termCatalogAssignCategories(PDO $db, string $mac, array $categoryNames): int
{
    termCatalogEnsureSchema($db);
    upsertTerminal($db, $mac, null);

    $names = [];
    foreach ($categoryNames as $name) {
        $name = trim((string) $name);
        if ($name !== '') {
            $names[] = $name;
        }
    }
    $names = array_values(array_unique($names));
    if (empty($names)) {
        throw new RuntimeException('Select at least one category.');
    }

    foreach ($names as $name) {
        if (!catNameExists($db, $name)) {
            throw new RuntimeException('Category not found: ' . $name);
        }
    }

    $insert = $db->prepare('INSERT OR IGNORE INTO terminal_catalog_categories (mac_address, category) VALUES (?, ?)');
    $count = 0;
    foreach ($names as $name) {
        $canonical = catFindByName($db, $name);
        $storeName = $canonical ? (string) $canonical['category'] : $name;
        $insert->execute([$mac, $storeName]);
        $count += (int) $insert->rowCount();
    }

    return $count;
}

/** @throws RuntimeException */
function termCatalogRemoveCategories(PDO $db, string $mac, array $categoryNames): int
{
    termCatalogEnsureSchema($db);
    $names = [];
    foreach ($categoryNames as $name) {
        $name = trim((string) $name);
        if ($name !== '') {
            $names[] = $name;
        }
    }
    if (empty($names)) {
        throw new RuntimeException('Select at least one category.');
    }

    $count = 0;
    $del = $db->prepare('DELETE FROM terminal_catalog_categories WHERE mac_address = ? AND category = ? COLLATE NOCASE');
    foreach ($names as $name) {
        $del->execute([$mac, $name]);
        $count += (int) $del->rowCount();
    }

    return $count;
}

/** @param list<string> $productNames @throws Exception */
function termCatalogAssertSaleItemsAllowed(PDO $db, string $mac, array $productNames): void
{
    $skip = ['EFT Income', 'Lay-bye Payment', 'Cart Discount', 'Gratuity'];
    $policy = termCatalogGetPolicy($db, $mac);
    if (!$policy['restricted']) {
        return;
    }

    $stmt = $db->prepare('SELECT id, category FROM products WHERE name = ? LIMIT 1');
    foreach ($productNames as $name) {
        $name = trim((string) $name);
        if ($name === '' || in_array($name, $skip, true)) {
            continue;
        }
        $stmt->execute([$name]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            continue;
        }
        if (!termCatalogRowVisible($policy, $row)) {
            throw new Exception('Product not available on this terminal: ' . $name);
        }
    }
}