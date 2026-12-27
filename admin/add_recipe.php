<?php
session_start();
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header("Location: ../");
    exit();
}

// Check activation status
require_once '../activation_helper.php';
$activationCheck = checkActivationStatus();
if ($activationCheck['status'] === 'not_activated' || $activationCheck['status'] === 'expired') {
    header('Location: settings');
    exit();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $db = new PDO('sqlite:../pos.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        require_once '../ensure_recipe_schema.php';
        ensureRecipeSchema($db);
        
        // Validate inputs
        if (empty($_POST['name'])) {
            throw new Exception('Recipe name is required');
        }
        
        if (empty($_POST['yield_quantity']) || $_POST['yield_quantity'] <= 0) {
            throw new Exception('Valid yield quantity is required');
        }
        
        if (empty($_POST['ingredients']) || !is_array($_POST['ingredients'])) {
            throw new Exception('At least one ingredient is required');
        }
        
        $db->beginTransaction();
        
        // Insert recipe
        $stmt = $db->prepare("
            INSERT INTO recipes (name, product_id, description, yield_quantity, active)
            VALUES (?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_POST['name'],
            !empty($_POST['product_id']) ? $_POST['product_id'] : null,
            $_POST['description'] ?? '',
            $_POST['yield_quantity'],
            isset($_POST['active']) ? 1 : 0
        ]);
        
        $recipeId = $db->lastInsertId();
        
        // Insert ingredients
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
        
        $db->commit();
        
        header('Location: recipes.php?success=Recipe created successfully');
        exit();
        
    } catch (Exception $e) {
        if (isset($db)) {
            $db->rollBack();
        }
        $error_message = $e->getMessage();
    }
}

// Load products for dropdowns
try {
    $db = new PDO('sqlite:../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stmt = $db->query("SELECT id, name, price, buying_price FROM products ORDER BY name ASC");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $products = [];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Recipe - POS System</title>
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
                <!-- Back Button and Header -->
                <div class="flex items-center gap-4 mb-4">
                    <button onclick="window.location.href='recipes.php'" 
                            class="flex items-center gap-2 px-4 py-2 text-gray-600 hover:text-gray-800 hover:bg-gray-200 rounded-lg transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                        </svg>
                        Back to Recipes
                    </button>
                    <h1 class="text-2xl md:text-3xl font-bold text-gray-800">Add New Recipe</h1>
                </div>
                
                <?php if (isset($error_message)): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <?php echo htmlspecialchars($error_message); ?>
                    </div>
                <?php endif; ?>
                
                <div class="bg-white rounded-lg shadow-sm p-4 md:p-6">
                    <form method="POST" id="recipeForm">
                        <div class="space-y-4">
                            <!-- Recipe Name -->
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Recipe Name *</label>
                                <input type="text" name="name" required 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                            
                            <!-- Linked Product -->
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Linked Product (Optional)</label>
                                <select name="product_id" id="productId" 
                                        class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                                    <option value="">-- No product linked --</option>
                                    <?php foreach ($products as $product): ?>
                                        <option value="<?php echo $product['id']; ?>">
                                            <?php echo htmlspecialchars($product['name']); ?> 
                                            ($<?php echo number_format($product['price'], 2); ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="text-xs text-gray-500 mt-1">When this product is sold, ingredients will be automatically deducted</p>
                            </div>
                            
                            <!-- Yield Quantity -->
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Yield Quantity *</label>
                                <input type="number" name="yield_quantity" id="yieldQuantity" step="0.01" min="0.01" value="1" required 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"
                                       onchange="updateCostSummary()">
                                <p class="text-xs text-gray-500 mt-1">How many units this recipe makes</p>
                            </div>
                            
                            <!-- Description -->
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                                <textarea name="description" rows="2" 
                                          class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"></textarea>
                            </div>
                            
                            <!-- Ingredients Section -->
                            <div>
                                <div class="flex justify-between items-center mb-2">
                                    <label class="block text-sm font-medium text-gray-700">Ingredients *</label>
                                    <button type="button" onclick="addIngredientRow()" 
                                            class="text-teal-600 hover:text-teal-700 text-sm font-medium">
                                        + Add Ingredient
                                    </button>
                                </div>
                                <div id="ingredientsContainer" class="space-y-2">
                                    <!-- Ingredient rows will be added here -->
                                </div>
                            </div>
                            
                            <!-- Cost Summary -->
                            <div class="bg-gray-50 rounded-lg p-3">
                                <h3 class="font-medium text-gray-700 mb-2 text-sm">Cost Summary</h3>
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <p class="text-xs text-gray-600">Total Cost:</p>
                                        <p class="text-lg font-bold text-gray-800" id="totalCost">$0.00</p>
                                    </div>
                                    <div>
                                        <p class="text-xs text-gray-600">Cost per Unit:</p>
                                        <p class="text-lg font-bold text-gray-800" id="costPerUnit">$0.00</p>
                                    </div>
                                </div>
                            </div>
                            
                            <!-- Active Status -->
                            <div class="flex items-center">
                                <input type="checkbox" name="active" id="active" checked 
                                       class="w-4 h-4 text-teal-600 border-gray-300 rounded focus:ring-teal-500">
                                <label for="active" class="ml-2 text-sm text-gray-700">Active (ingredients will be deducted when sold)</label>
                            </div>
                        </div>
                        
                        <!-- Form Actions -->
                        <div class="flex gap-3 mt-6">
                            <button type="submit" 
                                    class="flex-1 bg-teal-600 hover:bg-teal-700 text-white py-2.5 rounded-lg font-medium">
                                Save Recipe
                            </button>
                            <button type="button" onclick="window.location.href='recipes.php'" 
                                    class="px-6 bg-gray-200 hover:bg-gray-300 text-gray-700 py-2.5 rounded-lg font-medium">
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
        
        function addIngredientRow() {
            const container = document.getElementById('ingredientsContainer');
            const rowId = Date.now();
            
            const row = document.createElement('div');
            row.className = 'ingredient-row';
            row.id = `ingredient-${rowId}`;
            
            row.innerHTML = `
                <select name="ingredients[${rowId}][product_id]" class="ingredient-select px-2 py-1.5 text-sm border border-gray-300 rounded-lg" 
                        onchange="updateCostSummary()" required>
                    <option value="">-- Select ingredient --</option>
                    ${allProducts.map(p => `
                        <option value="${p.id}" data-price="${p.buying_price || 0}">
                            ${escapeHtml(p.name)} (Buy: $${parseFloat(p.buying_price || 0).toFixed(2)})
                        </option>
                    `).join('')}
                </select>
                <input type="number" name="ingredients[${rowId}][quantity]" step="0.0001" min="0.0001" placeholder="Quantity" 
                       class="ingredient-quantity px-2 py-1.5 text-sm border border-gray-300 rounded-lg" 
                       onchange="updateCostSummary()" required>
                <select name="ingredients[${rowId}][unit]" class="ingredient-unit px-2 py-1.5 text-sm border border-gray-300 rounded-lg">
                    <option value="pieces">Pieces</option>
                    <option value="g">g</option>
                    <option value="kg">kg</option>
                    <option value="ml">ml</option>
                    <option value="L">L</option>
                    <option value="oz">oz</option>
                    <option value="lb">lb</option>
                </select>
                <button type="button" onclick="removeIngredientRow('${rowId}')" 
                        class="text-red-600 hover:text-red-700 font-bold text-lg px-1">×</button>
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
        
        // Add initial ingredient row
        document.addEventListener('DOMContentLoaded', () => {
            addIngredientRow();
        });
        
        // Form validation
        document.getElementById('recipeForm').addEventListener('submit', function(e) {
            const ingredients = document.querySelectorAll('.ingredient-row');
            if (ingredients.length === 0) {
                e.preventDefault();
                Swal.fire('Error', 'Please add at least one ingredient', 'error');
                return false;
            }
            
            // Check if all ingredient rows are filled
            let hasEmpty = false;
            ingredients.forEach(row => {
                const select = row.querySelector('.ingredient-select');
                const quantity = row.querySelector('.ingredient-quantity');
                if (!select.value || !quantity.value) {
                    hasEmpty = true;
                }
            });
            
            if (hasEmpty) {
                e.preventDefault();
                Swal.fire('Error', 'Please complete all ingredient fields or remove empty rows', 'error');
                return false;
            }
        });
    </script>
</body>
</html>
