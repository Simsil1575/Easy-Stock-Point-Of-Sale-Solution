<?php
require_once __DIR__ . '/ensure_product_discount_schema.php';
require_once __DIR__ . '/recipe_stock_helper.php';
require_once __DIR__ . '/terminal_helper.php';
require_once __DIR__ . '/includes/terminal_catalog_lib.php';

$db = new PDO('sqlite:pos.db');
configureSqlitePdo($db);
ensureProductDiscountSchema($db);
termCatalogEnsureSchema($db);

$terminalMac = normalizeMacAddress($_GET['terminal_mac'] ?? $_COOKIE['pos_terminal_mac'] ?? null);
$policy = termCatalogGetPolicy($db, $terminalMac);

// Fetch product quantities and discount information from the database
$stmt = $db->query(
    'SELECT id, name, quantity, price, category, discount, discount_type, discount_bundle_qty, discount_bundle_price, discount_fixed_amount,
            discount_start, discount_end, discount_qty_limit, discount_qty_sold
     FROM products'
);
$products = [];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
    if (termCatalogRowVisible($policy, $row)) {
        unset($row['id'], $row['category']);
        $products[] = $row;
    }
}

// Send the data as JSON
header('Content-Type: application/json');
echo json_encode($products);
