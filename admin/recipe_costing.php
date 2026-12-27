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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Recipe Costing Report - POS System</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <script src="../sweetalert2@11.js"></script>
    
    <style>
        .profit-positive { background-color: #d1fae5; color: #065f46; }
        .profit-negative { background-color: #fee2e2; color: #991b1b; }
        .profit-neutral { background-color: #fef3c7; color: #92400e; }
        
        @media print {
            .no-print { display: none; }
            body { background: white; }
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="flex">
        <?php include 'sidebar.php'; ?>
        
        <div class="flex-1 ml-64 p-8">
            <div class="max-w-7xl mx-auto">
                <!-- Back Button and Header -->
                <div class="flex items-center gap-4 mb-6 no-print">
                    <button onclick="window.location.href='reports-center'" 
                            class="flex items-center gap-2 px-4 py-2 text-gray-600 hover:text-gray-800 hover:bg-gray-200 rounded-lg transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                        </svg>
                        Back to Reports
                    </button>
                    <h1 class="text-3xl font-bold text-gray-800">Recipe Costing Report</h1>
                </div>
                
                <div class="flex justify-end items-center mb-6 no-print">
                    <h1 class="text-3xl font-bold text-gray-800">Recipe Costing Report</h1>
                    <button onclick="window.print()" class="bg-teal-600 hover:bg-teal-700 text-white px-6 py-2 rounded-lg font-medium">
                        Print / Export PDF
                    </button>
                </div>
                
                <!-- Filters -->
                <div class="bg-white rounded-lg shadow-sm p-4 mb-6 no-print">
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Search</label>
                            <input type="text" id="searchInput" placeholder="Search recipes..." 
                                   class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500"
                                   onkeyup="loadReport()">
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Sort By</label>
                            <select id="sortBy" onchange="loadReport()" 
                                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500">
                                <option value="name">Name</option>
                                <option value="profit_margin">Profit Margin</option>
                                <option value="markup">Markup %</option>
                                <option value="cost">Cost per Unit</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Filter</label>
                            <select id="profitFilter" onchange="loadReport()" 
                                    class="w-full px-4 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500">
                                <option value="all">All Recipes</option>
                                <option value="profitable">Profitable Only</option>
                                <option value="loss">Loss Making</option>
                                <option value="no_product">No Linked Product</option>
                            </select>
                        </div>
                    </div>
                </div>
                
                <!-- Summary Cards -->
                <div class="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                    <div class="bg-white rounded-lg shadow-sm p-4">
                        <p class="text-sm text-gray-600">Total Recipes</p>
                        <p class="text-2xl font-bold text-gray-800" id="totalRecipes">0</p>
                    </div>
                    <div class="bg-white rounded-lg shadow-sm p-4">
                        <p class="text-sm text-gray-600">Profitable</p>
                        <p class="text-2xl font-bold text-green-600" id="profitableCount">0</p>
                    </div>
                    <div class="bg-white rounded-lg shadow-sm p-4">
                        <p class="text-sm text-gray-600">Loss Making</p>
                        <p class="text-2xl font-bold text-red-600" id="lossCount">0</p>
                    </div>
                    <div class="bg-white rounded-lg shadow-sm p-4">
                        <p class="text-sm text-gray-600">Avg Profit Margin</p>
                        <p class="text-2xl font-bold text-gray-800" id="avgMargin">0%</p>
                    </div>
                </div>
                
                <!-- Report Table -->
                <div class="bg-white rounded-lg shadow-sm overflow-hidden">
                    <div class="overflow-x-auto">
                        <table class="min-w-full divide-y divide-gray-200">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Recipe Name</th>
                                    <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Product</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Selling Price</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Cost/Unit</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Markup %</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Margin %</th>
                                    <th class="px-6 py-3 text-right text-xs font-medium text-gray-500 uppercase tracking-wider">Profit/Unit</th>
                                </tr>
                            </thead>
                            <tbody id="reportTableBody" class="bg-white divide-y divide-gray-200">
                                <tr>
                                    <td colspan="7" class="px-6 py-8 text-center text-gray-500">Loading...</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        let allRecipes = [];
        
        async function loadReport() {
            try {
                const response = await fetch('../recipe_api.php?action=list_recipes');
                const data = await response.json();
                
                if (data.success) {
                    allRecipes = data.recipes;
                    
                    // Calculate costing for each recipe
                    for (let recipe of allRecipes) {
                        if (recipe.product_price && recipe.cost_per_unit) {
                            recipe.markup_percentage = recipe.cost_per_unit > 0 ? 
                                ((recipe.product_price - recipe.cost_per_unit) / recipe.cost_per_unit) * 100 : 0;
                            recipe.profit_margin = recipe.product_price > 0 ? 
                                ((recipe.product_price - recipe.cost_per_unit) / recipe.product_price) * 100 : 0;
                            recipe.profit_per_unit = recipe.product_price - recipe.cost_per_unit;
                        }
                    }
                    
                    filterAndDisplay();
                }
            } catch (error) {
                console.error('Error loading report:', error);
            }
        }
        
        function filterAndDisplay() {
            const search = document.getElementById('searchInput').value.toLowerCase();
            const sortBy = document.getElementById('sortBy').value;
            const profitFilter = document.getElementById('profitFilter').value;
            
            // Filter recipes
            let filtered = allRecipes.filter(recipe => {
                if (search && !recipe.name.toLowerCase().includes(search) && 
                    !(recipe.product_name || '').toLowerCase().includes(search)) {
                    return false;
                }
                
                if (profitFilter === 'profitable' && (!recipe.product_price || recipe.profit_per_unit <= 0)) {
                    return false;
                }
                if (profitFilter === 'loss' && recipe.product_price && recipe.profit_per_unit >= 0) {
                    return false;
                }
                if (profitFilter === 'no_product' && recipe.product_price) {
                    return false;
                }
                
                return true;
            });
            
            // Sort recipes
            filtered.sort((a, b) => {
                switch (sortBy) {
                    case 'profit_margin':
                        return (b.profit_margin || -999) - (a.profit_margin || -999);
                    case 'markup':
                        return (b.markup_percentage || -999) - (a.markup_percentage || -999);
                    case 'cost':
                        return b.cost_per_unit - a.cost_per_unit;
                    default:
                        return a.name.localeCompare(b.name);
                }
            });
            
            displayTable(filtered);
            updateSummary(filtered);
        }
        
        function displayTable(recipes) {
            const tbody = document.getElementById('reportTableBody');
            
            if (recipes.length === 0) {
                tbody.innerHTML = '<tr><td colspan="7" class="px-6 py-8 text-center text-gray-500">No recipes found</td></tr>';
                return;
            }
            
            tbody.innerHTML = recipes.map(recipe => {
                let profitClass = 'profit-neutral';
                if (recipe.product_price) {
                    profitClass = recipe.profit_per_unit > 0 ? 'profit-positive' : 'profit-negative';
                }
                
                return `
                    <tr class="hover:bg-gray-50">
                        <td class="px-6 py-4 whitespace-nowrap">
                            <div class="font-medium text-gray-900">${escapeHtml(recipe.name)}</div>
                            <div class="text-xs text-gray-500">Yield: ${recipe.yield_quantity}</div>
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                            ${recipe.product_name ? escapeHtml(recipe.product_name) : '<span class="text-gray-400">Not linked</span>'}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium text-gray-900">
                            ${recipe.product_price ? `$${parseFloat(recipe.product_price).toFixed(2)}` : '-'}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium text-gray-900">
                            $${parseFloat(recipe.cost_per_unit).toFixed(2)}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm">
                            ${recipe.markup_percentage !== undefined ? 
                                `<span class="${profitClass} px-2 py-1 rounded">${recipe.markup_percentage.toFixed(1)}%</span>` : 
                                '-'}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm">
                            ${recipe.profit_margin !== undefined ? 
                                `<span class="${profitClass} px-2 py-1 rounded">${recipe.profit_margin.toFixed(1)}%</span>` : 
                                '-'}
                        </td>
                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm font-medium">
                            ${recipe.profit_per_unit !== undefined ? 
                                `<span class="${profitClass} px-2 py-1 rounded">$${recipe.profit_per_unit.toFixed(2)}</span>` : 
                                '-'}
                        </td>
                    </tr>
                `;
            }).join('');
        }
        
        function updateSummary(recipes) {
            const total = recipes.length;
            let profitable = 0;
            let loss = 0;
            let totalMargin = 0;
            let marginCount = 0;
            
            recipes.forEach(recipe => {
                if (recipe.product_price) {
                    if (recipe.profit_per_unit > 0) {
                        profitable++;
                    } else {
                        loss++;
                    }
                    totalMargin += recipe.profit_margin;
                    marginCount++;
                }
            });
            
            document.getElementById('totalRecipes').textContent = total;
            document.getElementById('profitableCount').textContent = profitable;
            document.getElementById('lossCount').textContent = loss;
            document.getElementById('avgMargin').textContent = marginCount > 0 ? 
                `${(totalMargin / marginCount).toFixed(1)}%` : '0%';
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Initialize
        document.addEventListener('DOMContentLoaded', loadReport);
    </script>
</body>
</html>
