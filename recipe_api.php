<?php
/**
 * Recipe Management API
 * Handles CRUD operations for recipes and recipe ingredients
 */

session_start();
header('Content-Type: application/json');

// Authentication check
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

// Database connection
try {
    $db = new PDO('sqlite:pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Ensure schema exists
    require_once 'ensure_recipe_schema.php';
    ensureRecipeSchema($db);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit();
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'list_recipes':
        listRecipes($db);
        break;
    
    case 'get_recipe':
        getRecipe($db, $_GET['id'] ?? null);
        break;
    
    case 'create_recipe':
        createRecipe($db);
        break;
    
    case 'update_recipe':
        updateRecipe($db);
        break;
    
    case 'delete_recipe':
        deleteRecipe($db, $_POST['id'] ?? null);
        break;
    
    case 'toggle_recipe':
        toggleRecipe($db, $_POST['id'] ?? null);
        break;
    
    case 'recipe_cost':
        getRecipeCost($db, $_GET['id'] ?? null);
        break;
    
    case 'get_products':
        getProducts($db);
        break;
    
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}

/**
 * List all recipes with basic info
 */
function listRecipes($db) {
    try {
        $search = $_GET['search'] ?? '';
        $active_only = isset($_GET['active_only']) ? (bool)$_GET['active_only'] : false;
        
        $sql = "SELECT r.*, p.name as product_name, p.price as product_price, p.category
                FROM recipes r
                LEFT JOIN products p ON r.product_id = p.id
                WHERE 1=1";
        
        $params = [];
        
        if (!empty($search)) {
            $sql .= " AND (r.name LIKE ? OR p.name LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }
        
        if ($active_only) {
            $sql .= " AND r.active = 1";
        }
        
        $sql .= " ORDER BY r.name ASC";
        
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $recipes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Get ingredient counts and costs for each recipe
        foreach ($recipes as &$recipe) {
            // Get ingredient count
            $countStmt = $db->prepare("SELECT COUNT(*) as count FROM recipe_ingredients WHERE recipe_id = ?");
            $countStmt->execute([$recipe['id']]);
            $recipe['ingredient_count'] = $countStmt->fetch(PDO::FETCH_ASSOC)['count'];
            
            // Calculate total cost
            $costStmt = $db->prepare("
                SELECT SUM(ri.quantity_required * COALESCE(p.buying_price, 0)) as total_cost
                FROM recipe_ingredients ri
                LEFT JOIN products p ON ri.ingredient_product_id = p.id
                WHERE ri.recipe_id = ?
            ");
            $costStmt->execute([$recipe['id']]);
            $costResult = $costStmt->fetch(PDO::FETCH_ASSOC);
            $recipe['total_cost'] = $costResult['total_cost'] ?? 0;
            $recipe['cost_per_unit'] = $recipe['yield_quantity'] > 0 ? 
                $recipe['total_cost'] / $recipe['yield_quantity'] : 0;
        }
        
        echo json_encode(['success' => true, 'recipes' => $recipes]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Get detailed recipe information including ingredients
 */
function getRecipe($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Recipe ID required']);
        return;
    }
    
    try {
        // Get recipe info
        $stmt = $db->prepare("
            SELECT r.*, p.name as product_name, p.price as product_price, 
                   p.buying_price as product_buying_price, p.category
            FROM recipes r
            LEFT JOIN products p ON r.product_id = p.id
            WHERE r.id = ?
        ");
        $stmt->execute([$id]);
        $recipe = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$recipe) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Recipe not found']);
            return;
        }
        
        // Get ingredients
        $ingredientsStmt = $db->prepare("
            SELECT ri.*, p.name as product_name, p.buying_price, p.quantity as stock_quantity
            FROM recipe_ingredients ri
            LEFT JOIN products p ON ri.ingredient_product_id = p.id
            WHERE ri.recipe_id = ?
            ORDER BY p.name
        ");
        $ingredientsStmt->execute([$id]);
        $recipe['ingredients'] = $ingredientsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Calculate total cost
        $totalCost = 0;
        foreach ($recipe['ingredients'] as &$ingredient) {
            $ingredient['line_cost'] = $ingredient['quantity_required'] * ($ingredient['buying_price'] ?? 0);
            $totalCost += $ingredient['line_cost'];
        }
        
        $recipe['total_cost'] = $totalCost;
        $recipe['cost_per_unit'] = $recipe['yield_quantity'] > 0 ? 
            $totalCost / $recipe['yield_quantity'] : 0;
        
        echo json_encode(['success' => true, 'recipe' => $recipe]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Create new recipe
 */
function createRecipe($db) {
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (empty($data['name'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Recipe name is required']);
            return;
        }
        
        if (empty($data['yield_quantity']) || $data['yield_quantity'] <= 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid yield quantity is required']);
            return;
        }
        
        $db->beginTransaction();
        
        // Insert recipe
        $stmt = $db->prepare("
            INSERT INTO recipes (name, product_id, description, yield_quantity, active)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['name'],
            $data['product_id'] ?? null,
            $data['description'] ?? '',
            $data['yield_quantity'],
            $data['active'] ?? 1
        ]);
        
        $recipeId = $db->lastInsertId();
        
        // Insert ingredients
        if (!empty($data['ingredients']) && is_array($data['ingredients'])) {
            $ingredientStmt = $db->prepare("
                INSERT INTO recipe_ingredients (recipe_id, ingredient_product_id, quantity_required, unit)
                VALUES (?, ?, ?, ?)
            ");
            
            foreach ($data['ingredients'] as $ingredient) {
                if (empty($ingredient['ingredient_product_id']) || empty($ingredient['quantity_required'])) {
                    continue;
                }
                
                $ingredientStmt->execute([
                    $recipeId,
                    $ingredient['ingredient_product_id'],
                    $ingredient['quantity_required'],
                    $ingredient['unit'] ?? 'pieces'
                ]);
            }
        }
        
        $db->commit();
        
        echo json_encode(['success' => true, 'message' => 'Recipe created successfully', 'recipe_id' => $recipeId]);
    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Update existing recipe
 */
function updateRecipe($db) {
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (empty($data['id'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Recipe ID is required']);
            return;
        }
        
        if (empty($data['name'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Recipe name is required']);
            return;
        }
        
        $db->beginTransaction();
        
        // Update recipe
        $stmt = $db->prepare("
            UPDATE recipes 
            SET name = ?, product_id = ?, description = ?, yield_quantity = ?, 
                active = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $stmt->execute([
            $data['name'],
            $data['product_id'] ?? null,
            $data['description'] ?? '',
            $data['yield_quantity'],
            $data['active'] ?? 1,
            $data['id']
        ]);
        
        // Delete existing ingredients
        $deleteStmt = $db->prepare("DELETE FROM recipe_ingredients WHERE recipe_id = ?");
        $deleteStmt->execute([$data['id']]);
        
        // Insert new ingredients
        if (!empty($data['ingredients']) && is_array($data['ingredients'])) {
            $ingredientStmt = $db->prepare("
                INSERT INTO recipe_ingredients (recipe_id, ingredient_product_id, quantity_required, unit)
                VALUES (?, ?, ?, ?)
            ");
            
            foreach ($data['ingredients'] as $ingredient) {
                if (empty($ingredient['ingredient_product_id']) || empty($ingredient['quantity_required'])) {
                    continue;
                }
                
                $ingredientStmt->execute([
                    $data['id'],
                    $ingredient['ingredient_product_id'],
                    $ingredient['quantity_required'],
                    $ingredient['unit'] ?? 'pieces'
                ]);
            }
        }
        
        $db->commit();
        
        echo json_encode(['success' => true, 'message' => 'Recipe updated successfully']);
    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Delete recipe
 */
function deleteRecipe($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Recipe ID required']);
        return;
    }
    
    try {
        $stmt = $db->prepare("DELETE FROM recipes WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'message' => 'Recipe deleted successfully']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Toggle recipe active status
 */
function toggleRecipe($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Recipe ID required']);
        return;
    }
    
    try {
        $stmt = $db->prepare("UPDATE recipes SET active = NOT active WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'message' => 'Recipe status updated']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Calculate recipe cost
 */
function getRecipeCost($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Recipe ID required']);
        return;
    }
    
    try {
        $stmt = $db->prepare("
            SELECT r.*, p.price as product_price
            FROM recipes r
            LEFT JOIN products p ON r.product_id = p.id
            WHERE r.id = ?
        ");
        $stmt->execute([$id]);
        $recipe = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$recipe) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Recipe not found']);
            return;
        }
        
        // Calculate total ingredient cost
        $costStmt = $db->prepare("
            SELECT SUM(ri.quantity_required * COALESCE(p.buying_price, 0)) as total_cost,
                   COUNT(*) as ingredient_count
            FROM recipe_ingredients ri
            LEFT JOIN products p ON ri.ingredient_product_id = p.id
            WHERE ri.recipe_id = ?
        ");
        $costStmt->execute([$id]);
        $costResult = $costStmt->fetch(PDO::FETCH_ASSOC);
        
        $totalCost = $costResult['total_cost'] ?? 0;
        $costPerUnit = $recipe['yield_quantity'] > 0 ? $totalCost / $recipe['yield_quantity'] : 0;
        
        $result = [
            'recipe_id' => $recipe['id'],
            'recipe_name' => $recipe['name'],
            'yield_quantity' => $recipe['yield_quantity'],
            'total_cost' => $totalCost,
            'cost_per_unit' => $costPerUnit,
            'ingredient_count' => $costResult['ingredient_count'],
            'product_price' => $recipe['product_price'] ?? 0
        ];
        
        // Calculate profitability if product is linked
        if ($recipe['product_price']) {
            $result['markup_percentage'] = $costPerUnit > 0 ? 
                (($recipe['product_price'] - $costPerUnit) / $costPerUnit) * 100 : 0;
            $result['profit_margin'] = $recipe['product_price'] > 0 ? 
                (($recipe['product_price'] - $costPerUnit) / $recipe['product_price']) * 100 : 0;
            $result['profit_per_unit'] = $recipe['product_price'] - $costPerUnit;
        }
        
        echo json_encode(['success' => true, 'cost' => $result]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Get all products for dropdowns
 */
function getProducts($db) {
    try {
        $stmt = $db->query("
            SELECT id, name, price, buying_price, quantity, category
            FROM products
            ORDER BY name ASC
        ");
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode(['success' => true, 'products' => $products]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}
