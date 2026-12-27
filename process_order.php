<?php
header('Content-Type: application/json');

require_once __DIR__ . '/cashier_helper.php';
requireApiSession();
date_default_timezone_set('Africa/Harare');

$db = new PDO('sqlite:pos.db');
require_once __DIR__ . '/recipe_stock_helper.php';
require_once __DIR__ . '/recipe_deduction_helper.php';
require_once __DIR__ . '/terminal_helper.php';
require_once __DIR__ . '/includes/terminal_catalog_lib.php';
require_once __DIR__ . '/receipt_payment_helper.php';
require_once __DIR__ . '/cashback_accounting_helper.php';
configureSqlitePdo($db);

$json = file_get_contents('php://input');
$data = json_decode($json, true);

try {
    ensureTerminalSchema($db);
    termCatalogEnsureSchema($db);
    $terminal = resolveTerminalFromRequest(is_array($data) ? $data : [], $db);
    if ($terminal['mac'] === null) {
        throw new Exception(terminalTrackingErrorMessage());
    }
    if (!empty($data['items']) && is_array($data['items'])) {
        $saleNames = array_map(static function ($item) {
            return is_array($item) ? (string) ($item['name'] ?? '') : '';
        }, $data['items']);
        termCatalogAssertSaleItemsAllowed($db, (string) $terminal['mac'], $saleNames);
    }
    foreach ([
        "ALTER TABLE orders ADD COLUMN gratuity_amount REAL NOT NULL DEFAULT 0",
        "ALTER TABLE orders ADD COLUMN gratuity_percent_applied REAL",
        "ALTER TABLE orders ADD COLUMN gratuity_included_in_total INTEGER NOT NULL DEFAULT 1",
    ] as $ordersMigrateSql) {
        try {
            $db->exec($ordersMigrateSql);
        } catch (PDOException $e) {
            // Column exists
        }
    }

    $db->beginTransaction();

    $allowNegative = isSkipStockChecks($db);

    $isEftPayment = isset($data['payment_method']) && $data['payment_method'] === 'e-wallet';
    $isMixedPayment = isset($data['payment_method']) && $data['payment_method'] === 'mixed';

    if ($isEftPayment) {
        $cashReceived = 0;
    } else if ($isMixedPayment) {
        $cashReceived = isset($data['cash_amount']) ? floatval($data['cash_amount']) : 0;
    } else {
        $cashReceived = isset($data['cash_received']) ? floatval($data['cash_received']) : 0;
    }

    $gratuityAmount = round(floatval($data['gratuity_amount'] ?? 0), 2);
    if ($gratuityAmount < 0) {
        $gratuityAmount = 0;
    }
    $gratuityPctApplied = null;
    if (array_key_exists('gratuity_percent_applied', $data) && $data['gratuity_percent_applied'] !== null && $data['gratuity_percent_applied'] !== '') {
        $gratuityPctApplied = round(floatval($data['gratuity_percent_applied']), 4);
    }
    $gratuityIncluded = isset($data['gratuity_included_in_total']) ? ((int) $data['gratuity_included_in_total'] ? 1 : 0) : 1;

    $lineItemsTotal = round(floatval($data['total'] ?? 0), 2);

    if ($isMixedPayment) {
        $mixedCash = round($cashReceived, 2);
        $mixedEft = round(floatval($data['eft_amount'] ?? 0), 2);
        if ($mixedCash + $mixedEft + 0.001 < $lineItemsTotal) {
            throw new Exception('Cash + EFT must be at least the order total.');
        }
        $mixedChangeDue = mixed_payment_cash_change($lineItemsTotal, $mixedCash, $mixedEft);
        $cashBackRequested = round(floatval($data['cash_back'] ?? $data['cash_back_amount'] ?? 0), 2);
        if ($mixedChangeDue > 0.005 && $cashBackRequested + 0.02 < $mixedChangeDue) {
            throw new Exception(
                'Select cash back for N$' . number_format($mixedChangeDue, 2) . ' change, or lower the tendered amounts.'
            );
        }
    }

    $orderTotal = resolve_order_total_from_payment(
        $lineItemsTotal,
        (string) ($data['payment_method'] ?? 'cash'),
        is_array($data) ? $data : []
    );

    $stmt = $db->prepare("INSERT INTO orders (total, cash_received, created_at, cashier_id, gratuity_amount, gratuity_percent_applied, gratuity_included_in_total, terminal_mac, terminal_name) VALUES (:total, :cash_received, :created_at, :cashier_id, :gratuity_amount, :gratuity_percent_applied, :gratuity_included_in_total, :terminal_mac, :terminal_name)");
    $stmt->execute([
        ':total' => $orderTotal,
        ':cash_received' => $cashReceived,
        ':created_at' => app_date('Y-m-d H:i:s'),
        ':cashier_id' => $_SESSION['username'] ?? 'Unknown',
        ':gratuity_amount' => $gratuityAmount,
        ':gratuity_percent_applied' => $gratuityPctApplied,
        ':gratuity_included_in_total' => $gratuityIncluded,
        ':terminal_mac' => $terminal['mac'],
        ':terminal_name' => $terminal['name'],
    ]);

    $orderId = $db->lastInsertId();

    $stmtGetProductInfo = $db->prepare("SELECT buying_price, category FROM products WHERE name = :product_name");
    $stmtOrderItems = $db->prepare("INSERT INTO order_items (order_id, product_name, quantity, price, buying_price) VALUES (:order_id, :product_name, :quantity, :price, :buying_price)");

    $stmtUpdateDailySummary = $db->prepare("
        INSERT OR REPLACE INTO daily_stock_summary 
        (date, product_id, opening_quantity, closing_quantity, received_quantity, sold_quantity, damaged_quantity)
        VALUES (
            ?,
            (SELECT id FROM products WHERE name = ?),
            COALESCE((SELECT opening_quantity FROM daily_stock_summary WHERE date = ? AND product_id = (SELECT id FROM products WHERE name = ?)), 0),
            COALESCE((SELECT closing_quantity FROM daily_stock_summary WHERE date = ? AND product_id = (SELECT id FROM products WHERE name = ?)), 0),
            COALESCE((SELECT received_quantity FROM daily_stock_summary WHERE date = ? AND product_id = (SELECT id FROM products WHERE name = ?)), 0),
            COALESCE((SELECT sold_quantity FROM daily_stock_summary WHERE date = ? AND product_id = (SELECT id FROM products WHERE name = ?)), 0) + ?,
            COALESCE((SELECT damaged_quantity FROM daily_stock_summary WHERE date = ? AND product_id = (SELECT id FROM products WHERE name = ?)), 0)
        )
    ");

    $stmtEnsureDailySummary = $db->prepare("
        INSERT OR IGNORE INTO daily_stock_summary 
        (date, product_id, opening_quantity, closing_quantity, received_quantity, sold_quantity, damaged_quantity)
        VALUES (
            ?,
            (SELECT id FROM products WHERE name = ?),
            0, 0, 0, 0, 0
        )
    ");

    $currentDate = app_date('Y-m-d');

    foreach ($data['items'] as $item) {
        $buyingPrice = null;
        if ($item['name'] !== 'EFT Income' && $item['name'] !== 'Lay-bye Payment' && $item['name'] !== 'Cart Discount' && $item['name'] !== 'Gratuity') {
            $stmtGetProductInfo->execute([':product_name' => $item['name']]);
            $productInfo = $stmtGetProductInfo->fetch(PDO::FETCH_ASSOC);
            $buyingPrice = $productInfo ? ($productInfo['buying_price'] ?? null) : null;
        }

        $stmtOrderItems->execute([
            ':order_id' => $orderId,
            ':product_name' => $item['name'],
            ':quantity' => $item['quantity'],
            ':price' => $item['price'],
            ':buying_price' => $buyingPrice
        ]);

        if ($item['name'] !== 'EFT Income' && $item['name'] !== 'Lay-bye Payment' && $item['name'] !== 'Cart Discount' && $item['name'] !== 'Gratuity') {
            // Try new enhanced recipe system first (with yield, descriptions, etc.)
            $hasNewRecipe = deductRecipeIngredientsOnSale($db, $item['name'], floatval($item['quantity']), $allowNegative);
            
            // Fall back to old recipe system if new recipe not found
            if (!$hasNewRecipe) {
                deductRecipeStockByProductName($db, $item['name'], floatval($item['quantity']), $allowNegative);
            }
            
            deductProductStockByName($db, $item['name'], floatval($item['quantity']), $allowNegative);

            $stmtEnsureDailySummary->execute([
                $currentDate,
                $item['name']
            ]);

            $stmtUpdateDailySummary->execute([
                $currentDate,
                $item['name'],
                $currentDate, $item['name'],
                $currentDate, $item['name'],
                $currentDate, $item['name'],
                $currentDate, $item['name'], $item['quantity'],
                $currentDate, $item['name']
            ]);
        }
    }

    if ($isEftPayment || $isMixedPayment) {
        $stmtEftPayment = $db->prepare("INSERT INTO eft_payments (order_id, transaction_ref, wallet_provider, amount, cashier_id, payment_date, terminal_mac, terminal_name) VALUES (:order_id, :transaction_ref, :wallet_provider, :amount, :cashier_id, :payment_date, :terminal_mac, :terminal_name)");
        $eftTenderedMixed = 0.0;
        if ($isEftPayment) {
            $eftFromClient = isset($data['eft_amount']) ? floatval($data['eft_amount']) : 0;
            $eftAmount = $eftFromClient > 0 ? $eftFromClient : floatval($data['total']);
        } else {
            $eftTenderedMixed = isset($data['eft_amount']) ? floatval($data['eft_amount']) : 0;
            $eftAmount = mixed_payment_eft_for_sale($lineItemsTotal, round($cashReceived, 2), $eftTenderedMixed);
        }
        if ($eftAmount > 0) {
            $stmtEftPayment->execute([
                ':order_id' => $orderId,
                ':transaction_ref' => $data['transaction_ref'] ?? null,
                ':wallet_provider' => $data['wallet_provider'] ?? null,
                ':amount' => $eftAmount,
                ':cashier_id' => $_SESSION['username'] ?? 'Unknown',
                ':payment_date' => app_date('Y-m-d H:i:s'),
                ':terminal_mac' => $terminal['mac'],
                ':terminal_name' => $terminal['name'],
            ]);
        }

        if ($isMixedPayment) {
            $db->exec("CREATE TABLE IF NOT EXISTS mixed_payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                order_id INTEGER NOT NULL,
                cash_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
                eft_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
                eft_transaction_ref TEXT,
                eft_wallet_provider TEXT,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                cashier_id TEXT,
                FOREIGN KEY(order_id) REFERENCES orders(id)
            )");

            $stmtMixed = $db->prepare("INSERT INTO mixed_payments (order_id, cash_amount, eft_amount, eft_transaction_ref, eft_wallet_provider, cashier_id, terminal_mac, terminal_name) VALUES (:order_id, :cash_amount, :eft_amount, :eft_transaction_ref, :eft_wallet_provider, :cashier_id, :terminal_mac, :terminal_name)");
            $stmtMixed->execute([
                ':order_id' => $orderId,
                ':cash_amount' => $cashReceived,
                ':eft_amount' => $eftTenderedMixed > 0 ? $eftTenderedMixed : round(floatval($data['eft_amount'] ?? 0), 2),
                ':eft_transaction_ref' => $data['transaction_ref'] ?? null,
                ':eft_wallet_provider' => $data['wallet_provider'] ?? null,
                ':cashier_id' => $_SESSION['username'] ?? 'Unknown',
                ':terminal_mac' => $terminal['mac'],
                ':terminal_name' => $terminal['name'],
            ]);
        }
    }

    $cashBackAmount = round(floatval($data['cash_back'] ?? $data['cash_back_amount'] ?? 0), 2);
    if ($cashBackAmount > 0) {
        recordOrderSaleCashBack(
            $db,
            (int) $orderId,
            $cashBackAmount,
            (string) ($_SESSION['username'] ?? 'Unknown'),
            app_date('Y-m-d H:i:s'),
            isset($data['wallet_provider']) ? (string) $data['wallet_provider'] : null,
            isset($data['transaction_ref']) ? (string) $data['transaction_ref'] : null,
            $terminal['mac'],
            $terminal['name']
        );
    }

    $db->commit();

    echo json_encode([
        'success' => true,
        'order_id' => $orderId,
        'cash_back_recorded' => $cashBackAmount > 0 ? $cashBackAmount : 0,
    ]);
} catch (Exception $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
