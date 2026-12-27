<?php
/**
 * Enhanced Recipe Stock Helper
 * Works with the new recipes schema (with names, descriptions, yield, active status)
 */

require_once __DIR__ . '/ensure_recipe_schema.php';

/**
 * Deduct recipe ingredients when a product with a recipe is sold
 * Uses the new 'recipes' and 'recipe_ingredients' schema
 */
function deductRecipeIngredientsOnSale(PDO $db, string $productName, float $soldQty, bool $allowNegative = false): bool
{
    if ($soldQty <= 0) {
        return false;
    }

    // Ensure new recipe schema exists
    ensureRecipeSchema($db);

    // Find recipe for this product
    $recipeQuery = $db->prepare("
        SELECT r.id, r.yield_quantity, ri.ingredient_product_id, ri.quantity_required, ri.unit, p.name AS ingredient_name
        FROM recipes r
        INNER JOIN recipe_ingredients ri ON ri.recipe_id = r.id
        INNER JOIN products main_product ON r.product_id = main_product.id
        INNER JOIN products p ON ri.ingredient_product_id = p.id
        WHERE main_product.name = :product_name AND r.active = 1
    ");
    $recipeQuery->execute([':product_name' => $productName]);
    $ingredients = $recipeQuery->fetchAll(PDO::FETCH_ASSOC);

    if (empty($ingredients)) {
        return false; // No recipe found
    }

    $yieldQuantity = floatval($ingredients[0]['yield_quantity'] ?? 1);
    if ($yieldQuantity <= 0) {
        $yieldQuantity = 1;
    }

    // Log recipe usage
    $recipeId = $ingredients[0]['id'];
    $logStmt = $db->prepare("
        INSERT INTO recipe_ingredient_usage 
        (recipe_id, ingredient_product_id, quantity_deducted, deducted_at, deducted_by)
        VALUES (?, ?, ?, CURRENT_TIMESTAMP, ?)
    ");

    // Deduct each ingredient
    foreach ($ingredients as $ingredient) {
        // Calculate actual quantity to deduct: (quantity_required * soldQty) / yield_quantity
        $deductQty = (floatval($ingredient['quantity_required']) * $soldQty) / $yieldQuantity;
        
        if ($deductQty <= 0) {
            continue;
        }

        try {
            // Deduct the ingredient
            if ($allowNegative) {
                $stmt = $db->prepare('UPDATE products SET quantity = quantity - :q WHERE id = :id');
                $stmt->execute([':q' => $deductQty, ':id' => $ingredient['ingredient_product_id']]);
            } else {
                $stmt = $db->prepare('UPDATE products SET quantity = quantity - :q WHERE id = :id AND quantity >= :q');
                $stmt->execute([':q' => $deductQty, ':id' => $ingredient['ingredient_product_id']]);
                
                if ($stmt->rowCount() === 0) {
                    throw new Exception('Insufficient stock for recipe ingredient: ' . $ingredient['ingredient_name']);
                }
            }

            // Log the deduction
            $logStmt->execute([
                $recipeId,
                $ingredient['ingredient_product_id'],
                $deductQty,
                $_SESSION['username'] ?? 'System'
            ]);

        } catch (Exception $e) {
            throw new Exception('Recipe ingredient error for ' . $productName . ': ' . $e->getMessage());
        }
    }

    return true;
}

/**
 * Restore recipe ingredients when reversing a sale
 */
function restoreRecipeIngredientsOnRefund(PDO $db, string $productName, float $refundQty): bool
{
    if ($refundQty <= 0) {
        return false;
    }

    // Ensure new recipe schema exists
    ensureRecipeSchema($db);

    // Find recipe for this product
    $recipeQuery = $db->prepare("
        SELECT r.yield_quantity, ri.ingredient_product_id, ri.quantity_required
        FROM recipes r
        INNER JOIN recipe_ingredients ri ON ri.recipe_id = r.id
        INNER JOIN products main_product ON r.product_id = main_product.id
        WHERE main_product.name = :product_name AND r.active = 1
    ");
    $recipeQuery->execute([':product_name' => $productName]);
    $ingredients = $recipeQuery->fetchAll(PDO::FETCH_ASSOC);

    if (empty($ingredients)) {
        return false;
    }

    $yieldQuantity = floatval($ingredients[0]['yield_quantity'] ?? 1);
    if ($yieldQuantity <= 0) {
        $yieldQuantity = 1;
    }

    // Restore each ingredient
    $restoreStmt = $db->prepare('UPDATE products SET quantity = quantity + :q WHERE id = :id');

    foreach ($ingredients as $ingredient) {
        $restoreQty = (floatval($ingredient['quantity_required']) * $refundQty) / $yieldQuantity;
        
        if ($restoreQty > 0) {
            $restoreStmt->execute([':q' => $restoreQty, ':id' => $ingredient['ingredient_product_id']]);
        }
    }

    return true;
}

/**
 * Check if product has an active recipe
 */
function productHasActiveRecipe(PDO $db, string $productName): bool
{
    ensureRecipeSchema($db);
    
    $stmt = $db->prepare("
        SELECT 1
        FROM recipes r
        INNER JOIN products p ON r.product_id = p.id
        WHERE p.name = :product_name AND r.active = 1
        LIMIT 1
    ");
    $stmt->execute([':product_name' => $productName]);
    
    return (bool)$stmt->fetchColumn();
}
