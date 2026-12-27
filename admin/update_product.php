<?php
// Ensure no output before JSON
ob_start();

header('Content-Type: application/json');

date_default_timezone_set('Africa/Harare');

require_once __DIR__ . '/../cashier_helper.php';
requireApiSession(['admin', 'manager']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = json_decode(file_get_contents('php://input'), true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        ob_clean();
        echo json_encode(['success' => false, 'error' => 'Invalid JSON data: ' . json_last_error_msg()]);
        exit;
    }
    
    if (!isset($data['id']) || !isset($data['column']) || !isset($data['value'])) {
        ob_clean();
        echo json_encode(['success' => false, 'error' => 'Missing required fields']);
        exit;
    }
    
        try {
        require_once __DIR__ . '/../recipe_stock_helper.php';
        require_once __DIR__ . '/../ensure_stock_changes_username.php';
        require_once __DIR__ . '/../ensure_product_updated_at_schema.php';
        require_once __DIR__ . '/../inventory_price_helper.php';
        require_once __DIR__ . '/../includes/product_price_change_lib.php';
        $db = new SQLite3('../pos.db');
        configureSqlite3($db);
        ensureStockChangesUsernameColumn($db);
        ensureProductUpdatedAtSchemaSQLite3($db);
        
        if (!$db) {
            ob_clean();
            echo json_encode(['success' => false, 'error' => 'Database connection failed']);
            exit;
        }
    
        // Determine the correct data type based on column
        $dataTypes = [
            'name' => SQLITE3_TEXT,
            'quantity' => SQLITE3_INTEGER,
            'price' => SQLITE3_FLOAT,
            'buying_price' => SQLITE3_FLOAT
        ];

        if (!array_key_exists($data['column'], $dataTypes)) {
            ob_clean();
            echo json_encode(['success' => false, 'error' => 'Invalid column']);
            exit;
        }
        
        $dataType = $dataTypes[$data['column']];
        $safeColumn = $data['column'];

        $db->exec('BEGIN IMMEDIATE');

        $productRow = null;
        if ($safeColumn === 'price' || $safeColumn === 'buying_price') {
            $stmtProduct = $db->prepare('SELECT name, price, buying_price FROM products WHERE id = :id');
            $stmtProduct->bindValue(':id', $data['id'], SQLITE3_INTEGER);
            $productRow = $stmtProduct->execute()->fetchArray(SQLITE3_ASSOC);
            if (!$productRow) {
                $db->exec('ROLLBACK');
                ob_clean();
                echo json_encode(['success' => false, 'error' => 'Product not found']);
                exit;
            }
            $priceCheck = inventory_validate_inline_price_update($safeColumn, $data['value'], $productRow);
            if (!$priceCheck['ok']) {
                $db->exec('ROLLBACK');
                ob_clean();
                echo json_encode(['success' => false, 'error' => $priceCheck['error']]);
                exit;
            }
        }
    
        // Track stock changes for quantity updates
        if ($safeColumn === 'quantity') {
            // Get old quantity before update
            $stmtSelect = $db->prepare("SELECT quantity FROM products WHERE id = :id");
            $stmtSelect->bindValue(':id', $data['id'], SQLITE3_INTEGER);
            $result = $stmtSelect->execute();
            $row = $result->fetchArray(SQLITE3_ASSOC);
            $oldQuantity = $row['quantity'] ?? 0;
        
            // Handle empty or invalid quantity values
            $newQuantity = 0;
            if (!empty($data['value']) && is_numeric($data['value'])) {
                $newQuantity = (int)$data['value'];
            }
            
            // Calculate quantity change and determine action
            $quantityChange = $newQuantity - $oldQuantity;
            
            // Always record stock changes if there's a difference, even if new quantity is 0
            if ($quantityChange !== 0) {
                // Manual inventory qty edits are adjustments, not receiving/restock.
                $stmtInsert = $db->prepare("INSERT INTO stock_changes 
                    (product_id, action, quantity_change, old_quantity, new_quantity, changed_at, username)
                    VALUES (:product_id, 'Adjust', :quantity_change, :old_quantity, :new_quantity, :changed_at, :username)");
                $stmtInsert->bindValue(':product_id', $data['id'], SQLITE3_INTEGER);
                $stmtInsert->bindValue(':quantity_change', $quantityChange, SQLITE3_INTEGER);
                $stmtInsert->bindValue(':old_quantity', $oldQuantity, SQLITE3_INTEGER);
                $stmtInsert->bindValue(':new_quantity', $newQuantity, SQLITE3_INTEGER);
                $stmtInsert->bindValue(':changed_at', productUpdatedAtNow(), SQLITE3_TEXT);
                $stmtInsert->bindValue(':username', currentStockChangeUsername(), SQLITE3_TEXT);
                $stmtInsert->execute();

                // Inventory quantity edits must not auto-adjust linked recipe ingredients
            }
        }
    
        // Prepare the update statement (column whitelisted above)
        $stmt = $db->prepare("UPDATE products SET {$safeColumn} = :value, updated_at = :updated_at WHERE id = :id");
        if ($safeColumn === 'buying_price') {
            $raw = $data['value'];
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                $stmt->bindValue(':value', null, SQLITE3_NULL);
            } elseif (is_numeric($raw)) {
                $stmt->bindValue(':value', (float)$raw, SQLITE3_FLOAT);
            } else {
                ob_clean();
                echo json_encode(['success' => false, 'error' => 'Invalid cost / buying price']);
                exit;
            }
        } else {
            $stmt->bindValue(':value', $data['value'], $dataType);
        }
        $stmt->bindValue(':id', $data['id'], SQLITE3_INTEGER);
        $stmt->bindValue(':updated_at', productUpdatedAtNow(), SQLITE3_TEXT);
        
        if ($stmt->execute()) {
            if (($safeColumn === 'price' || $safeColumn === 'buying_price') && is_array($productRow)) {
                $oldVal = $productRow[$safeColumn] ?? null;
                $newVal = $data['value'];
                recordProductPriceChangeSqlite3(
                    $db,
                    (int) $data['id'],
                    $safeColumn,
                    $oldVal,
                    $newVal,
                    currentStockChangeUsername(),
                    'inventory_inline',
                    (string) ($productRow['name'] ?? '')
                );
            }
            $db->exec('COMMIT');
            ob_clean();
            echo json_encode(['success' => true]);
        } else {
            $db->exec('ROLLBACK');
            ob_clean();
            echo json_encode(['success' => false, 'error' => 'Database update failed']);
        }
        
        $db->close();
        
    } catch (Exception $e) {
        if (isset($db) && $db instanceof SQLite3) {
            @$db->exec('ROLLBACK');
        }
        ob_clean();
        echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
    }
} else {
    ob_clean();
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
}
?> 