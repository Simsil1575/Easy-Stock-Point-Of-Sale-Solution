<?php
session_start();
require_once 'cashier_helper.php';
require_once __DIR__ . '/terminal_helper.php';

// Set timezone
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!validateCashierSession()) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

if (strtolower(trim((string) ($_SESSION['role'] ?? ''))) === 'waitress') {
    echo json_encode(['success' => false, 'message' => 'Waitresses cannot record tips. Ask a cashier or manager.']);
    exit();
}

// Get JSON input
$input = json_decode(file_get_contents('php://input'), true);

if (!$input) {
    echo json_encode(['success' => false, 'message' => 'Invalid input']);
    exit();
}

$db = new PDO('sqlite:pos.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$tipType = $input['tip_type'] ?? 'cash_card';
$notes = trim($input['notes'] ?? '');
$tipDate = isset($input['date']) ? preg_replace('/[^0-9\-]/', '', $input['date']) : '';
if ($tipDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tipDate)) {
    $tipDate = app_date('Y-m-d');
}
$tipTime = isset($input['time']) ? preg_replace('/[^0-9:]/', '', $input['time']) : '';
if ($tipTime === '' || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $tipTime)) {
    $tipTime = app_date('H:i:s');
} elseif (!str_contains($tipTime, ':')) {
    $tipTime = app_date('H:i:s');
} elseif (substr_count($tipTime, ':') === 1) {
    $tipTime .= ':00'; // Add seconds if not provided
}
$timestamp = $tipDate . ' ' . $tipTime;

try {
    ensureTerminalSchema($db);
    $terminal = resolveTerminalFromRequest($input, $db);

    $cashier = getCashierInfo();
    
    // Inventory tip: product given as tip (e.g. drink) – deduct from stock
    if ($tipType === 'inventory') {
        $productId = (int)($input['product_id'] ?? 0);
        $quantity = (int)($input['quantity'] ?? 1);
        if ($productId <= 0 || $quantity <= 0) {
            echo json_encode(['success' => false, 'message' => 'Select a product and quantity.']);
            exit();
        }
        
        $product = $db->prepare("SELECT id, name, price, quantity FROM products WHERE id = ?");
        $product->execute([$productId]);
        $product = $product->fetch(PDO::FETCH_ASSOC);
        if (!$product) {
            echo json_encode(['success' => false, 'message' => 'Product not found.']);
            exit();
        }
        require_once __DIR__ . '/recipe_stock_helper.php';
        configureSqlitePdo($db);
        $allowNegative = isSkipStockChecks($db);

        $amount = (float)$product['price'] * $quantity;
        $paymentMethod = 'inventory';
        $description = 'Tips - ' . $product['name'] . ($quantity > 1 ? " x$quantity" : '');
        if ($notes !== '') {
            $notes = $description . ' | ' . $notes;
        } else {
            $notes = $description;
        }
        
        $db->beginTransaction();
        try {
            $db->exec("CREATE TABLE IF NOT EXISTS tips (id INTEGER PRIMARY KEY AUTOINCREMENT, amount REAL NOT NULL, payment_method TEXT NOT NULL, cashier_id TEXT NOT NULL, notes TEXT, created_at TEXT NOT NULL)");
            $stmt = $db->prepare(
                'INSERT INTO tips (amount, payment_method, cashier_id, notes, created_at, terminal_mac, terminal_name)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $amount,
                $paymentMethod,
                $cashier['username'],
                $notes,
                $timestamp,
                $terminal['mac'] ?? null,
                $terminal['name'] ?? null,
            ]);

            $oldQty = (int)$product['quantity'];
            deductRecipeStockByProductName($db, (string) $product['name'], (float) $quantity, $allowNegative);
            deductProductStockById($db, $productId, (float) $quantity, $allowNegative);
            $newQtyRow = $db->prepare('SELECT quantity FROM products WHERE id = ?');
            $newQtyRow->execute([$productId]);
            $newQty = (int) $newQtyRow->fetchColumn();
            $hasStockChanges = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='stock_changes'")->fetch();
            if ($hasStockChanges) {
                require_once __DIR__ . '/ensure_stock_changes_username.php';
                ensureStockChangesUsernameColumn($db);
                $db->prepare("INSERT INTO stock_changes (product_id, action, quantity_change, old_quantity, new_quantity, username) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$productId, 'tip', -$quantity, $oldQty, $newQty, currentStockChangeUsername()]);
            }
            
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
        
        echo json_encode(['success' => true, 'message' => 'Tip (inventory) recorded and stock updated.', 'amount' => $amount]);
        exit();
    }
    
    // Cash/Card tip
    if (!isset($input['amount']) || !isset($input['payment_method'])) {
        echo json_encode(['success' => false, 'message' => 'Amount and payment method required.']);
        exit();
    }
    
    $amount = floatval($input['amount']);
    $paymentMethod = $input['payment_method'];
    
    if ($amount <= 0) {
        echo json_encode(['success' => false, 'message' => 'Amount must be greater than zero']);
        exit();
    }
    
    $db->exec("CREATE TABLE IF NOT EXISTS tips (id INTEGER PRIMARY KEY AUTOINCREMENT, amount REAL NOT NULL, payment_method TEXT NOT NULL, cashier_id TEXT NOT NULL, notes TEXT, created_at TEXT NOT NULL)");
    $stmt = $db->prepare(
        'INSERT INTO tips (amount, payment_method, cashier_id, notes, created_at, terminal_mac, terminal_name)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $amount,
        $paymentMethod,
        $cashier['username'],
        $notes,
        $timestamp,
        $terminal['mac'] ?? null,
        $terminal['name'] ?? null,
    ]);
    
    echo json_encode([
        'success' => true,
        'message' => 'Tip recorded successfully',
        'amount' => $amount,
        'payment_method' => $paymentMethod
    ]);
    
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode([
        'success' => false,
        'message' => 'Database error: ' . $e->getMessage()
    ]);
}
