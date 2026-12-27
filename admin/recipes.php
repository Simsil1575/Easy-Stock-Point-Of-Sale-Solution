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
    <title>Recipe Management - POS System</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <script src="../sweetalert2@11.js"></script>
    
    <style>
        .cost-indicator {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 0.875rem;
            font-weight: 600;
        }
        
        .cost-positive {
            background-color: #d1fae5;
            color: #065f46;
        }
        
        .cost-negative {
            background-color: #fee2e2;
            color: #991b1b;
        }
        
        .cost-neutral {
            background-color: #e5e7eb;
            color: #374151;
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="flex">
        <?php include 'sidebar.php'; ?>
        
        <div class="flex-1 ml-64 p-4 md:p-8">
            <div class="max-w-7xl mx-auto">
                <!-- Back Button and Header -->
                <div class="flex items-center gap-4 mb-4">
                    <button onclick="window.location.href='admin-center'" 
                            class="flex items-center gap-2 px-4 py-2 text-gray-600 hover:text-gray-800 hover:bg-gray-200 rounded-lg transition-colors">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/>
                        </svg>
                        Back to Menu
                    </button>
                    <h1 class="text-2xl md:text-3xl font-bold text-gray-800">Recipe Management</h1>
                </div>
                
                <div class="flex justify-between items-center mb-4">
                    <p class="text-gray-600">Create and manage recipes with automatic ingredient deduction</p>
                    <button onclick="window.location.href='add_recipe.php'" 
                            class="bg-teal-600 hover:bg-teal-700 text-white px-6 py-2 rounded-lg font-medium">
                        + Add New Recipe
                    </button>
                </div>
                
                <!-- Search and Filter -->
                <div class="bg-white rounded-lg shadow-sm p-3 mb-4">
                    <div class="flex gap-3">
                        <input type="text" id="searchInput" placeholder="Search recipes..." 
                               class="flex-1 px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"
                               onkeyup="loadRecipes()">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" id="activeOnlyFilter" checked onchange="loadRecipes()" 
                                   class="w-4 h-4 text-teal-600 border-gray-300 rounded focus:ring-teal-500">
                            <span class="text-sm text-gray-700">Active Only</span>
                        </label>
                    </div>
                </div>
                
                <!-- Recipes List -->
                <div id="recipesContainer" class="space-y-4">
                    <div class="text-center py-8 text-gray-500">Loading recipes...</div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        // Load recipes
        async function loadRecipes() {
            const search = document.getElementById('searchInput').value;
            const activeOnly = document.getElementById('activeOnlyFilter').checked;
            
            try {
                const response = await fetch(`../recipe_api.php?action=list_recipes&search=${encodeURIComponent(search)}&active_only=${activeOnly ? 1 : 0}`);
                const data = await response.json();
                
                if (data.success) {
                    displayRecipes(data.recipes);
                }
            } catch (error) {
                console.error('Error loading recipes:', error);
                document.getElementById('recipesContainer').innerHTML = 
                    '<div class="text-center py-8 text-red-500">Error loading recipes</div>';
            }
        }
        
        function displayRecipes(recipes) {
            const container = document.getElementById('recipesContainer');
            
            if (recipes.length === 0) {
                container.innerHTML = '<div class="text-center py-8 text-gray-500">No recipes found</div>';
                return;
            }
            
            container.innerHTML = recipes.map(recipe => {
                const isProfitable = recipe.product_price && recipe.product_price > recipe.cost_per_unit;
                const profitIndicator = recipe.product_price ? 
                    (isProfitable ? 
                        `<span class="cost-indicator cost-positive">Profitable</span>` : 
                        `<span class="cost-indicator cost-negative">Loss</span>`) :
                    `<span class="cost-indicator cost-neutral">No Product</span>`;
                
                return `
                    <div class="bg-white rounded-lg shadow-sm p-4">
                        <div class="flex justify-between items-start">
                            <div class="flex-1">
                                <div class="flex items-center gap-2 mb-2">
                                    <h3 class="text-lg font-bold text-gray-800">${escapeHtml(recipe.name)}</h3>
                                    ${recipe.active ? 
                                        '<span class="px-2 py-0.5 bg-green-100 text-green-800 text-xs rounded-full">Active</span>' :
                                        '<span class="px-2 py-0.5 bg-gray-100 text-gray-800 text-xs rounded-full">Inactive</span>'
                                    }
                                    ${profitIndicator}
                                </div>
                                <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-2 text-sm">
                                    <div>
                                        <p class="text-gray-600 text-xs">Linked Product:</p>
                                        <p class="font-medium">${recipe.product_name || 'None'}</p>
                                    </div>
                                    <div>
                                        <p class="text-gray-600 text-xs">Yield:</p>
                                        <p class="font-medium">${recipe.yield_quantity}</p>
                                    </div>
                                    <div>
                                        <p class="text-gray-600 text-xs">Ingredients:</p>
                                        <p class="font-medium">${recipe.ingredient_count}</p>
                                    </div>
                                    <div>
                                        <p class="text-gray-600 text-xs">Cost per Unit:</p>
                                        <p class="font-medium text-base">$${parseFloat(recipe.cost_per_unit).toFixed(2)}</p>
                                    </div>
                                </div>
                            </div>
                            <div class="flex gap-2 ml-4">
                                <button onclick="window.location.href='edit_recipe.php?id=${recipe.id}'" 
                                        class="px-3 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm">
                                    Edit
                                </button>
                                <button onclick="toggleRecipeStatus(${recipe.id})" 
                                        class="px-3 py-1.5 bg-gray-600 hover:bg-gray-700 text-white rounded-lg text-sm">
                                    ${recipe.active ? 'Deactivate' : 'Activate'}
                                </button>
                                <button onclick="deleteRecipe(${recipe.id})" 
                                        class="px-3 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded-lg text-sm">
                                    Delete
                                </button>
                            </div>
                        </div>
                    </div>
                `;
            }).join('');
        }
        
        async function deleteRecipe(id) {
            const result = await Swal.fire({
                title: 'Delete Recipe?',
                text: 'This action cannot be undone',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                confirmButtonText: 'Yes, delete it'
            });
            
            if (result.isConfirmed) {
                try {
                    const response = await fetch('../recipe_api.php?action=delete_recipe', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({id: id})
                    });
                    
                    const data = await response.json();
                    
                    if (data.success) {
                        Swal.fire('Deleted!', data.message, 'success');
                        loadRecipes();
                    } else {
                        Swal.fire('Error', data.message, 'error');
                    }
                } catch (error) {
                    console.error('Error deleting recipe:', error);
                    Swal.fire('Error', 'Failed to delete recipe', 'error');
                }
            }
        }
        
        async function toggleRecipeStatus(id) {
            try {
                const response = await fetch('../recipe_api.php?action=toggle_recipe', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({id: id})
                });
                
                const data = await response.json();
                
                if (data.success) {
                    loadRecipes();
                } else {
                    Swal.fire('Error', data.message, 'error');
                }
            } catch (error) {
                console.error('Error toggling recipe status:', error);
                Swal.fire('Error', 'Failed to update recipe status', 'error');
            }
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Initialize
        document.addEventListener('DOMContentLoaded', () => {
            loadRecipes();
        });
    </script>
</body>
</html>
