<?php
/**
 * Apply discount logic at POS
 * Check if product has active discount (considering quantity limits)
 */

require_once __DIR__ . '/includes/product_discount_helper.php';

function getEffectiveDiscount(array $product): float
{
    if (!productIsActiveDeal($product)) {
        return 0;
    }
    if (productDiscountType($product) !== 'percent') {
        return 0;
    }

    return (float) ($product['discount'] ?? 0);
}

/**
 * Update discount sold quantities after a successful transaction
 * Call this after recording a sale
 */
function incrementDiscountSoldQuantities(array $items): void
{
    try {
        $db = new PDO('sqlite:' . dirname(__FILE__) . '/pos.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        ensureProductDiscountSchema($db);

        foreach ($items as $item) {
            $productName = $item['product_name'] ?? $item['name'] ?? '';
            $quantity = (int) ($item['quantity'] ?? 0);

            if ($productName === '' || $quantity <= 0) {
                continue;
            }

            $stmt = $db->prepare(
                'SELECT id, discount, discount_type, discount_bundle_qty, discount_bundle_price, discount_fixed_amount, discount_start, discount_end, discount_qty_limit, discount_qty_sold
                 FROM products
                 WHERE name = :name'
            );
            $stmt->execute([':name' => $productName]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product || !productIsActiveDeal($product)) {
                continue;
            }

            $qtyLimit = $product['discount_qty_limit'] ?? null;
            if ($qtyLimit === null || (int) $qtyLimit <= 0) {
                continue;
            }

            $currentSold = (int) ($product['discount_qty_sold'] ?? 0);
            $newSold = $currentSold + $quantity;

            $updateStmt = $db->prepare('UPDATE products SET discount_qty_sold = :new_sold WHERE id = :id');
            $updateStmt->execute([
                ':new_sold' => $newSold,
                ':id' => $product['id'],
            ]);

            if ($newSold >= (int) $qtyLimit) {
                error_log("Discount quantity limit reached for product: {$productName} ({$newSold}/{$qtyLimit})");
            }
        }
    } catch (Exception $e) {
        error_log('Error tracking discount quantities: ' . $e->getMessage());
    }
}