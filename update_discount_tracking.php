<?php
/**
 * Update discount quantity tracking when products are sold
 * Include this file after recording a sale/transaction
 */

function update_discount_qty_sold($productName, $quantity, PDO $db = null) {
    if ($db === null) {
        try {
            $db = new PDO('sqlite:' . dirname(__FILE__) . '/pos.db');
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            error_log("Failed to connect for discount tracking: " . $e->getMessage());
            return;
        }
    }
    
    try {
        // Get product with active discount
        $stmt = $db->prepare("
            SELECT id, discount, discount_start, discount_end, discount_qty_limit, discount_qty_sold
            FROM products
            WHERE name = :name
            AND discount > 0
            AND discount_start IS NOT NULL
            AND discount_end IS NOT NULL
            AND date(discount_start) <= date('now')
            AND date(discount_end) >= date('now')
        ");
        $stmt->execute([':name' => $productName]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$product) {
            return; // No active discount
        }
        
        // Check if discount has quantity limit
        if ($product['discount_qty_limit'] === null || $product['discount_qty_limit'] <= 0) {
            return; // No quantity limit set
        }
        
        // Check if limit already reached
        $currentSold = (int) ($product['discount_qty_sold'] ?? 0);
        if ($currentSold >= $product['discount_qty_limit']) {
            return; // Already reached limit
        }
        
        // Update the sold quantity
        $newSold = $currentSold + (int) $quantity;
        $updateStmt = $db->prepare("
            UPDATE products
            SET discount_qty_sold = :new_sold
            WHERE id = :id
        ");
        $updateStmt->execute([
            ':new_sold' => $newSold,
            ':id' => $product['id']
        ]);
        
        // Log if limit is now reached
        if ($newSold >= $product['discount_qty_limit']) {
            error_log("Discount quantity limit reached for product: {$productName} ({$newSold}/{$product['discount_qty_limit']})");
        }
        
    } catch (PDOException $e) {
        error_log("Error updating discount tracking: " . $e->getMessage());
    }
}

/**
 * Batch update for multiple products (for cart checkout)
 */
function update_discount_qty_sold_batch(array $cartItems, PDO $db = null) {
    foreach ($cartItems as $item) {
        if (isset($item['product_name']) && isset($item['quantity'])) {
            update_discount_qty_sold($item['product_name'], $item['quantity'], $db);
        } elseif (isset($item['name']) && isset($item['quantity'])) {
            update_discount_qty_sold($item['name'], $item['quantity'], $db);
        }
    }
}

/**
 * Check if discount should be active (considering quantity limit)
 */
function is_discount_active($product): bool {
    if (!is_array($product)) {
        return false;
    }
    
    $discount = $product['discount'] ?? 0;
    $start = $product['discount_start'] ?? null;
    $end = $product['discount_end'] ?? null;
    
    if ($discount <= 0 || !$start || !$end) {
        return false;
    }
    
    // Check date range
    $now = time();
    if (strtotime($start) > $now || strtotime($end) < $now) {
        return false;
    }
    
    // Check quantity limit
    $qtyLimit = $product['discount_qty_limit'] ?? null;
    if ($qtyLimit !== null && $qtyLimit > 0) {
        $qtySold = (int) ($product['discount_qty_sold'] ?? 0);
        if ($qtySold >= $qtyLimit) {
            return false; // Quantity limit reached
        }
    }
    
    return true;
}
