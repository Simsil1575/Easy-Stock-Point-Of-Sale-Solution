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

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $db = new PDO('sqlite:../pos.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        require_once '../ensure_recipe_schema.php';
        ensureRecipeSchema($db);
        
        if (empty($_POST['name'])) {
            throw new Exception('Combo name is required');
        }
        
        if (!isset($_POST['combo_price']) || $_POST['combo_price'] < 0) {
            throw new Exception('Valid combo price is required');
        }
        
        if (empty($_POST['products']) || !is_array($_POST['products'])) {
            throw new Exception('At least one product is required');
        }
        
        $db->beginTransaction();
        
        // Insert combo
        $stmt = $db->prepare("
            INSERT INTO combos (name, description, combo_price, discount_percentage, active, image_url)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_POST['name'],
            $_POST['description'] ?? '',
            $_POST['combo_price'],
            $_POST['discount_percentage'] ?? 0,
            isset($_POST['active']) ? 1 : 0,
            $_POST['image_url'] ?? null
        ]);
        
        $comboId = $db->lastInsertId();
        
        // Insert combo items
        $itemStmt = $db->prepare("
            INSERT INTO combo_items (combo_id, product_id, quantity)
            VALUES (?, ?, ?)
        ");
        
        foreach ($_POST['products'] as $product) {
            if (empty($product['product_id']) || empty($product['quantity'])) {
                continue;
            }
            
            $itemStmt->execute([
                $comboId,
                $product['product_id'],
                $product['quantity']
            ]);
        }
        
        $db->commit();
        
        header('Location: combos.php?success=Combo created successfully');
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
    $stmt = $db->query("SELECT id, name, price FROM products ORDER BY name ASC");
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
    <title>Add Combo - POS System</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <script src="../sweetalert2@11.js"></script>
    
    <style>
        .product-row {
            display: grid;
            grid-template-columns: 1fr 100px 35px;
            gap: 8px;
            margin-bottom: 8px;
            align-items: end;
        }
        
        @media (max-width: 768px) {
            .product-row {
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
                    <button onclick="window.location.href='combos.php'" 
                            class="flex items-center gap-2 px-4 py-2 text-gray-600 hover:text-gray-800 hover:bg-gray-200 rounded-lg transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                        </svg>
                        Back to Combos
                    </button>
                    <h1 class="text-3xl font-bold text-gray-800">Add New Combo</h1>
                </div>
                
                <?php if (isset($error_message)): ?>
                    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                        <?php echo htmlspecialchars($error_message); ?>
                    </div>
                <?php endif; ?>
                
                <div class="bg-white rounded-lg shadow-sm p-4 md:p-6">
                    <form method="POST" id="comboForm">
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Combo Name *</label>
                                <input type="text" name="name" required 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Description</label>
                                <textarea name="description" rows="2" 
                                          class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"></textarea>
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Image URL (Optional)</label>
                                <input type="text" name="image_url" placeholder="e.g., uploads/combos/image.jpg"
                                       class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                                <p class="text-xs text-gray-500 mt-1">Relative path to combo image</p>
                            </div>
                            
                            <div>
                                <div class="flex justify-between items-center mb-2">
                                    <label class="block text-sm font-medium text-gray-700">Products *</label>
                                    <button type="button" onclick="addProductRow()" 
                                            class="text-teal-600 hover:text-teal-700 text-sm font-medium">
                                        + Add Product
                                    </button>
                                </div>
                                <div id="productsContainer" class="space-y-2"></div>
                            </div>
                            
                            <div class="bg-gray-50 rounded-lg p-3">
                                <h3 class="font-medium text-gray-700 mb-2 text-sm">Pricing</h3>
                                <div class="grid grid-cols-2 gap-3 mb-3">
                                    <div>
                                        <p class="text-xs text-gray-600">Individual Total:</p>
                                        <p class="text-lg font-bold text-gray-800" id="individualTotal">$0.00</p>
                                    </div>
                                    <div>
                                        <p class="text-xs text-gray-600">Savings:</p>
                                        <p class="text-lg font-bold text-green-600" id="savingsAmount">$0.00</p>
                                    </div>
                                </div>
                                
                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Combo Price *</label>
                                        <input type="number" name="combo_price" id="comboPrice" step="0.01" min="0" value="0" required 
                                               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500"
                                               onchange="updatePricingFromPrice()">
                                    </div>
                                    <div>
                                        <label class="block text-sm font-medium text-gray-700 mb-1">Or Discount %</label>
                                        <input type="number" name="discount_percentage" id="discountPercentage" step="0.1" min="0" max="100" value="0"
                                               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500"
                                               onchange="updatePricingFromDiscount()">
                                    </div>
                                </div>
                            </div>
                            
                            <div class="flex items-center">
                                <input type="checkbox" name="active" id="active" checked 
                                       class="w-4 h-4 text-teal-600 border-gray-300 rounded focus:ring-teal-500">
                                <label for="active" class="ml-2 text-sm text-gray-700">Active</label>
                            </div>
                        </div>
                        
                        <div class="flex gap-3 mt-6">
                            <button type="submit" 
                                    class="flex-1 bg-teal-600 hover:bg-teal-700 text-white py-2.5 rounded-lg font-medium">
                                Save Combo
                            </button>
                            <button type="button" onclick="window.location.href='combos.php'" 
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
        
        function addProductRow() {
            const container = document.getElementById('productsContainer');
            const rowId = Date.now();
            
            const row = document.createElement('div');
            row.className = 'product-row';
            row.id = `product-${rowId}`;
            
            row.innerHTML = `
                <select name="products[${rowId}][product_id]" class="product-select px-2 py-1.5 text-sm border border-gray-300 rounded-lg" 
                        onchange="updatePricingSummary()" required>
                    <option value="">-- Select product --</option>
                    ${allProducts.map(p => `
                        <option value="${p.id}" data-price="${p.price || 0}">
                            ${escapeHtml(p.name)} ($${parseFloat(p.price || 0).toFixed(2)})
                        </option>
                    `).join('')}
                </select>
                <input type="number" name="products[${rowId}][quantity]" min="1" value="1" placeholder="Qty" 
                       class="product-quantity px-2 py-1.5 text-sm border border-gray-300 rounded-lg" 
                       onchange="updatePricingSummary()" required>
                <button type="button" onclick="removeProductRow('${rowId}')" 
                        class="text-red-600 hover:text-red-700 font-bold text-lg px-1">×</button>
            `;
            
            container.appendChild(row);
            updatePricingSummary();
        }
        
        function removeProductRow(rowId) {
            const row = document.getElementById(`product-${rowId}`);
            if (row) {
                row.remove();
                updatePricingSummary();
            }
        }
        
        function updatePricingSummary() {
            let individualTotal = 0;
            
            document.querySelectorAll('.product-row').forEach(row => {
                const select = row.querySelector('.product-select');
                const quantity = parseInt(row.querySelector('.product-quantity').value) || 0;
                const selectedOption = select.options[select.selectedIndex];
                const price = parseFloat(selectedOption.getAttribute('data-price')) || 0;
                
                individualTotal += quantity * price;
            });
            
            const comboPrice = parseFloat(document.getElementById('comboPrice').value) || 0;
            const savings = individualTotal - comboPrice;
            
            document.getElementById('individualTotal').textContent = `$${individualTotal.toFixed(2)}`;
            document.getElementById('savingsAmount').textContent = `$${savings.toFixed(2)}`;
        }
        
        function updatePricingFromPrice() {
            updatePricingSummary();
            
            const individualTotal = parseFloat(document.getElementById('individualTotal').textContent.replace('$', ''));
            const comboPrice = parseFloat(document.getElementById('comboPrice').value) || 0;
            
            if (individualTotal > 0) {
                const discountPercent = ((individualTotal - comboPrice) / individualTotal) * 100;
                document.getElementById('discountPercentage').value = Math.max(0, discountPercent).toFixed(1);
            }
        }
        
        function updatePricingFromDiscount() {
            const individualTotal = parseFloat(document.getElementById('individualTotal').textContent.replace('$', ''));
            const discountPercent = parseFloat(document.getElementById('discountPercentage').value) || 0;
            
            const comboPrice = individualTotal * (1 - discountPercent / 100);
            document.getElementById('comboPrice').value = Math.max(0, comboPrice).toFixed(2);
            
            updatePricingSummary();
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        document.addEventListener('DOMContentLoaded', () => {
            addProductRow();
        });
        
        document.getElementById('comboForm').addEventListener('submit', function(e) {
            const products = document.querySelectorAll('.product-row');
            if (products.length === 0) {
                e.preventDefault();
                Swal.fire('Error', 'Please add at least one product', 'error');
                return false;
            }
        });
    </script>
</body>
</html>
