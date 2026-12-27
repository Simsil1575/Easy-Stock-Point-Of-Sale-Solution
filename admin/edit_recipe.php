<?php
session_start();
date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header("Location: ../");
    exit();
}

require_once '../activation_helper.php';
$activationCheck = checkActivationStatus();
if ($activationCheck['status'] === 'not_activated' || $activationCheck['status'] === 'expired') {
    header('Location: settings');
    exit();
}

$recipeId = $_GET['id'] ?? null;
if (!$recipeId) {
    header('Location: recipes.php');
    exit();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $db = new PDO('sqlite:../pos.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        require_once '../ensure_recipe_schema.php';
        ensureRecipeSchema($db);
        
        if (empty($_POST['name'])) {
            throw new Exception('Recipe name is required');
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
            $_POST['name'],
            !empty($_POST['product_id']) ? $_POST['product_id'] : null,
            $_POST['description'] ?? '',
            $_POST['yield_quantity'],
            isset($_POST['active']) ? 1 : 0,
            $recipeId
        ]);
        
        // Delete existing ingredients
        $deleteStmt = $db->prepare("DELETE FROM recipe_ingredients WHERE recipe_id = ?");
        $deleteStmt->execute([$recipeId]);
        
        // Insert new ingredients
        if (!empty($_POST['ingredients']) && is_array($_POST['ingredients'])) {
            $ingredientStmt = $db->prepare("
                INSERT INTO recipe_ingredients (recipe_id, ingredient_product_id, quantity_required, unit)
                VALUES (?, ?, ?, ?)
            ");
            
            foreach ($_POST['ingredients'] as $ingredient) {
                if (empty($ingredient['product_id']) || empty($ingredient['quantity'])) {
                    continue;
                }
                
                $ingredientStmt->execute([
                    $recipeId,
                    $ingredient['product_id'],
                    $ingredient['quantity'],
                    $ingredient['unit'] ?? 'pieces'
                ]);
            }
        }
        
        $db->commit();
        
        header('Location: recipes.php?success=Recipe updated successfully');
        exit();
        
    } catch (Exception $e) {
        if (isset($db)) {
            $db->rollBack();
        }
        $error_message = $e->getMessage();
    }
}

// Load recipe data
try {
    $db = new PDO('sqlite:../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $stmt = $db->prepare("
        SELECT r.*, p.name as product_name
        FROM recipes r
        LEFT JOIN products p ON r.product_id = p.id
        WHERE r.id = ?
    ");
    $stmt->execute([$recipeId]);
    $recipe = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$recipe) {
        header('Location: recipes.php');
        exit();
    }
    
    // Load ingredients
    $ingredientsStmt = $db->prepare("
        SELECT ri.*, p.name as product_name, p.buying_price
        FROM recipe_ingredients ri
        LEFT JOIN products p ON ri.ingredient_product_id = p.id
        WHERE ri.recipe_id = ?
        ORDER BY p.name
    ");
    $ingredientsStmt->execute([$recipeId]);
    $ingredients = $ingredientsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Load all products for dropdowns
    $stmt = $db->query("SELECT id, name, price, buying_price FROM products ORDER BY name ASC");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    header('Location: recipes.php');
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Edit Recipe - POS System</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <script src="../sweetalert2@11.js"></script>
    
    <style>
        .ingredient-row {
            display: grid;
            grid-template-columns: 1fr 130px 100px 35px;
            gap: 8px;
            margin-bottom: 8px;
            align-items: end;
        }
        
        @media (max-width: 768px) {
            .ingredient-row {
                grid-template-columns: 1fr;
                gap: 6px;
            }
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="flex">
        <?php include 'sidebar.php'; ?>
        
        <div class="flex-1 ml-64 p-4 md:p-8">
            <div class="max-w-5xl mx-auto">
                <div class="flex items-center gap-4 mb-4">
                    <button onclick="window.location.href='recipes.php'" 
                            class="flex items-center gap-2 px-4 py-2 text-gray-600 hover:text-gray-800 hover:bg-gray-200 rounded-lg transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                        </svg>
                        Back to Recipes
                    </button>
                    <h1 class="text-3xl font-bold text-gray-800">Edit Recipe</h1>
                </div>
                
                <?php if (isset($error_message)): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <?php echo htmlspecialchars($error_message); ?>
                    </div>
                <?php endif; ?>
                
                <div class="bg-white rounded-lg shadow-sm p-4 md:p-6">
                    <form method="POST" id="recipeForm">
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Recipe Name *</label>
                                <input type="text" name="name" value="<?php echo htmlspecialchars($recipe['name']); ?>" required 
                                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Linked Product (Optional)</label>
                                <select name="product_id" id="productId" 
                                        class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                                    <option value="">-- No product linked --</option>
                                    <?php foreach ($products as $product): ?>
                                        <option value="<?php echo $product['id']; ?>" 
                                                <?php echo ($recipe['product_id'] == $product['id']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($product['name']); ?> 
                                            ($<?php echo number_format($product['price'], 2); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="text-xs text-gray-500 mt-1">When this product is sold, ingredients will be automatically deducted</p>
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Yield Quantity *</label>
                                <input type="number" name="yield_quantity" id="yieldQuantity" step="0.01" min="0.01" 
                                       value="<?php echo $recipe['yield_quantity']; ?>" required 
                                       class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"
                                       onchange="updateCostSummary()">
                                <p class="text-xs text-gray-500 mt-1">How many units this recipe makes</p>
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-2">Description</label>
                                <textarea name="description" rows="3" 
                                          class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"><?php echo htmlspecialchars($recipe['description'] ?? ''); ?></textarea>
                            </div>
                            
                            <div>
                                <div class="flex justify-between items-center mb-3">
                                    <label class="block text-sm font-medium text-gray-700">Ingredients *</label>
                                    <button type="button" onclick="addIngredientRow()" 
                                            class="text-teal-600 hover:text-teal-700 text-sm font-medium">
                                        + Add Ingredient
                                    </button>
                                </div>
                                <div id="ingredientsContainer" class="space-y-2"></div>
                            </div>
                            
                            <div class="bg-gray-50 rounded-lg p-4">
                                <h3 class="font-medium text-gray-700 mb-3">Cost Summary</h3>
                                <div class="grid grid-cols-2 gap-4">
                                    <div>
                                        <p class="text-sm text-gray-600">Total Cost:</p>
                                        <p class="text-xl font-bold text-gray-800" id="totalCost">$0.00</p>
                                    </div>
                                    <div>
                                        <p class="text-sm text-gray-600">Cost per Unit:</p>
                                        <p class="text-xl font-bold text-gray-800" id="costPerUnit">$0.00</p>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="flex items-center">
                                <input type="checkbox" name="active" id="active" <?php echo $recipe['active'] ? 'checked' : ''; ?>
                                       class="w-4 h-4 text-teal-600 border-gray-300 rounded focus:ring-teal-500">
                                <label for="active" class="ml-2 text-sm text-gray-700">Active (ingredients will be deducted when sold)</label>
                            </div>
                        </div>
                        
                        <div class="flex gap-3 mt-8">
                            <button type="submit" 
                                    class="flex-1 bg-teal-600 hover:bg-teal-700 text-white py-3 rounded-lg font-medium">
                                Update Recipe
                            </button>
                            <button type="button" onclick="window.location.href='recipes.php'" 
                                    class="px-8 bg-gray-200 hover:bg-gray-300 text-gray-700 py-3 rounded-lg font-medium">
                                Cancel
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        const allProducts = <?php echo json_encode($products); ?>;
        const existingIngredients = <?php echo json_encode($ingredients); ?>;
        
        function addIngredientRow(ingredient = null) {
            const container = document.getElementById('ingredientsContainer');
            const rowId = Date.now() + Math.random();
            
            const row = document.createElement('div');
            row.className = 'ingredient-row';
            row.id = `ingredient-${rowId}`;
            
            const selectedProduct = ingredient ? ingredient.ingredient_product_id : '';
            const selectedUnit = ingredient ? ingredient.unit : 'pieces';
            const quantity = ingredient ? ingredient.quantity_required : '';
            
            row.innerHTML = `
                <select name="ingredients[${rowId}][product_id]" class="ingredient-select px-3 py-2 border border-gray-300 rounded-lg" 
                        onchange="updateCostSummary()" required>
                    <option value="">-- Select ingredient --</option>
                    ${allProducts.map(p => `
                        <option value="${p.id}" data-price="${p.buying_price || 0}" ${p.id == selectedProduct ? 'selected' : ''}>
                            ${escapeHtml(p.name)} (Buy: $${parseFloat(p.buying_price || 0).toFixed(2)})
                        </option>
                    `).join('')}
                </select>
                <input type="number" name="ingredients[${rowId}][quantity]" step="0.0001" min="0.0001" placeholder="Quantity" 
                       value="${quantity}" class="ingredient-quantity px-3 py-2 border border-gray-300 rounded-lg" 
                       onchange="updateCostSummary()" required>
                <select name="ingredients[${rowId}][unit]" class="ingredient-unit px-3 py-2 border border-gray-300 rounded-lg">
                    <option value="pieces" ${selectedUnit === 'pieces' ? 'selected' : ''}>Pieces</option>
                    <option value="g" ${selectedUnit === 'g' ? 'selected' : ''}>g</option>
                    <option value="kg" ${selectedUnit === 'kg' ? 'selected' : ''}>kg</option>
                    <option value="ml" ${selectedUnit === 'ml' ? 'selected' : ''}>ml</option>
                    <option value="L" ${selectedUnit === 'L' ? 'selected' : ''}>L</option>
                    <option value="oz" ${selectedUnit === 'oz' ? 'selected' : ''}>oz</option>
                    <option value="lb" ${selectedUnit === 'lb' ? 'selected' : ''}>lb</option>
                </select>
                <button type="button" onclick="removeIngredientRow('${rowId}')" 
                        class="text-red-600 hover:text-red-700 font-bold text-xl">×</button>
            `;
            
            container.appendChild(row);
            updateCostSummary();
        }
        
        function removeIngredientRow(rowId) {
            const row = document.getElementById(`ingredient-${rowId}`);
            if (row) {
                row.remove();
                updateCostSummary();
            }
        }
        
        function updateCostSummary() {
            const yieldQuantity = parseFloat(document.getElementById('yieldQuantity').value) || 1;
            let totalCost = 0;
            
            document.querySelectorAll('.ingredient-row').forEach(row => {
                const select = row.querySelector('.ingredient-select');
                const quantity = parseFloat(row.querySelector('.ingredient-quantity').value) || 0;
                const selectedOption = select.options[select.selectedIndex];
                const price = parseFloat(selectedOption.getAttribute('data-price')) || 0;
                
                totalCost += quantity * price;
            });
            
            const costPerUnit = totalCost / yieldQuantity;
            
            document.getElementById('totalCost').textContent = `$${totalCost.toFixed(2)}`;
            document.getElementById('costPerUnit').textContent = `$${costPerUnit.toFixed(2)}`;
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Load existing ingredients
        document.addEventListener('DOMContentLoaded', () => {
            if (existingIngredients.length > 0) {
                existingIngredients.forEach(ingredient => {
                    addIngredientRow(ingredient);
                });
            } else {
                addIngredientRow();
            }
        });
    </script>
</body>
</html>
