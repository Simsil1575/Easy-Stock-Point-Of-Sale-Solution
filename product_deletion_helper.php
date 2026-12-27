<?php

/**
 * Audit trail when a product row is removed from inventory.
 */
function ensureDeletedProductsSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS deleted_products (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        product_id INTEGER NOT NULL,
        name TEXT NOT NULL,
        quantity REAL,
        price REAL,
        buying_price REAL,
        deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deleted_by TEXT NOT NULL,
        delete_source TEXT NOT NULL DEFAULT 'inventory'
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_deleted_products_deleted_at ON deleted_products(deleted_at)');
}

/**
 * Snapshot a product into deleted_products before it is removed (no-op if missing).
 */
function recordDeletedProductById(PDO $db, int $productId, string $deletedBy, string $deleteSource = 'inventory'): bool
{
    if ($productId <= 0) {
        return false;
    }
    ensureDeletedProductsSchema($db);

    $stmt = $db->prepare('SELECT id, name, quantity, price, buying_price FROM products WHERE id = ? LIMIT 1');
    $stmt->execute([$productId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return false;
    }

    $deletedBy = trim($deletedBy) !== '' ? trim($deletedBy) : 'Unknown';
    $deleteSource = trim($deleteSource) !== '' ? trim($deleteSource) : 'inventory';

    $ins = $db->prepare('INSERT INTO deleted_products (
        product_id, name, quantity, price, buying_price, deleted_at, deleted_by, delete_source
    ) VALUES (?, ?, ?, ?, ?, datetime(\'now\'), ?, ?)');
    $ins->execute([
        (int) $row['id'],
        (string) $row['name'],
        isset($row['quantity']) ? (float) $row['quantity'] : null,
        isset($row['price']) ? (float) $row['price'] : null,
        isset($row['buying_price']) && $row['buying_price'] !== null && $row['buying_price'] !== ''
            ? (float) $row['buying_price']
            : null,
        $deletedBy,
        $deleteSource,
    ]);

    return true;
}
