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
    <title>Combo Management - POS System</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <script src="../sweetalert2@11.js"></script>
    
    <style>
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            overflow: auto;
            background-color: rgba(0,0,0,0.5);
        }
        
        .modal-content {
            background-color: #fefefe;
            margin: 2% auto;
            padding: 20px;
            border: 1px solid #888;
            border-radius: 8px;
            width: 90%;
            max-width: 800px;
            max-height: 90vh;
            overflow-y: auto;
        }
        
        .close {
            color: #aaa;
            float: right;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
        }
        
        .close:hover,
        .close:focus {
            color: #000;
        }
        
        .product-row {
            display: grid;
            grid-template-columns: 1fr 120px 40px;
            gap: 10px;
            margin-bottom: 10px;
            align-items: end;
        }
        
        .combo-card {
            transition: transform 0.2s, box-shadow 0.2s;
        }
        
        .combo-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 10px 20px rgba(0,0,0,0.1);
        }
        
        .combo-image {
            width: 100%;
            height: 200px;
            object-fit: cover;
            background-color: #f3f4f6;
        }
        
        .savings-badge {
            position: absolute;
            top: 10px;
            right: 10px;
            background-color: #dc2626;
            color: white;
            padding: 4px 12px;
            border-radius: 20px;
            font-weight: 600;
            font-size: 0.875rem;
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
                    <h1 class="text-2xl md:text-3xl font-bold text-gray-800">Combo Management</h1>
                </div>
                
                <div class="flex justify-between items-center mb-4">
                    <p class="text-gray-600">Create product bundles with special pricing</p>
                    <button onclick="window.location.href='add_combo.php'" 
                            class="bg-teal-600 hover:bg-teal-700 text-white px-6 py-2 rounded-lg font-medium">
                        + Add New Combo
                    </button>
                </div>
                
                <!-- Search and Filter -->
                <div class="bg-white rounded-lg shadow-sm p-3 mb-4">
                    <div class="flex gap-3">
                        <input type="text" id="searchInput" placeholder="Search combos..." 
                               class="flex-1 px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent"
                               onkeyup="loadCombos()">
                        <label class="flex items-center gap-2">
                            <input type="checkbox" id="activeOnlyFilter" checked onchange="loadCombos()" 
                                   class="w-4 h-4 text-teal-600 border-gray-300 rounded focus:ring-teal-500">
                            <span class="text-sm text-gray-700">Active Only</span>
                        </label>
                    </div>
                </div>
                
                <!-- Combos Grid -->
                <div id="combosContainer" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    <div class="text-center py-8 text-gray-500 col-span-full">Loading combos...</div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
        // Load combos
        async function loadCombos() {
            const search = document.getElementById('searchInput').value;
            const activeOnly = document.getElementById('activeOnlyFilter').checked;
            
            try {
                const response = await fetch(`../combo_api.php?action=list_combos&search=${encodeURIComponent(search)}&active_only=${activeOnly ? 1 : 0}`);
                const data = await response.json();
                
                if (data.success) {
                    displayCombos(data.combos);
                }
            } catch (error) {
                console.error('Error loading combos:', error);
                document.getElementById('combosContainer').innerHTML = 
                    '<div class="text-center py-8 text-red-500 col-span-full">Error loading combos</div>';
            }
        }
        
        function displayCombos(combos) {
            const container = document.getElementById('combosContainer');
            
            if (combos.length === 0) {
                container.innerHTML = '<div class="text-center py-8 text-gray-500 col-span-full">No combos found</div>';
                return;
            }
            
            container.innerHTML = combos.map(combo => {
                const savingsPercent = combo.savings_percentage.toFixed(0);
                const imageUrl = combo.image_url || '../logo.png';
                
                return `
                    <div class="combo-card bg-white rounded-lg shadow-sm overflow-hidden">
                        <div class="relative">
                            <img src="${imageUrl}" alt="${escapeHtml(combo.name)}" class="combo-image" 
                                 onerror="this.src='../logo.png'">
                            ${combo.savings > 0 ? `<div class="savings-badge">Save ${savingsPercent}%</div>` : ''}
                            ${combo.active ? '' : '<div class="absolute top-10 left-10 bg-gray-800 text-white px-3 py-1 rounded">Inactive</div>'}
                        </div>
                        <div class="p-3">
                            <h3 class="text-base font-bold text-gray-800 mb-1">${escapeHtml(combo.name)}</h3>
                            ${combo.description ? `<p class="text-xs text-gray-600 mb-2">${escapeHtml(combo.description)}</p>` : ''}
                            
                            <div class="mb-2">
                                <p class="text-xs text-gray-500 mb-1">Includes:</p>
                                <div class="space-y-0.5">
                                    ${combo.items.slice(0, 3).map(item => `
                                        <p class="text-xs text-gray-700">• ${item.quantity}x ${escapeHtml(item.product_name)}</p>
                                    `).join('')}
                                    ${combo.items.length > 3 ? `<p class="text-xs text-gray-500">+ ${combo.items.length - 3} more items</p>` : ''}
                                </div>
                            </div>
                            
                            <div class="flex justify-between items-center mb-2 pt-2 border-t">
                                <div>
                                    <p class="text-xs text-gray-500">Regular: <span class="line-through">$${parseFloat(combo.individual_total).toFixed(2)}</span></p>
                                    <p class="text-lg font-bold text-teal-600">$${parseFloat(combo.combo_price).toFixed(2)}</p>
                                </div>
                                <div class="text-right">
                                    <p class="text-xs text-gray-500">You save</p>
                                    <p class="text-base font-bold text-green-600">$${parseFloat(combo.savings).toFixed(2)}</p>
                                </div>
                            </div>
                            
                            <div class="flex gap-1.5">
                                <button onclick="window.location.href='edit_combo.php?id=${combo.id}'" 
                                        class="flex-1 px-2 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded text-xs font-medium">
                                    Edit
                                </button>
                                <button onclick="toggleComboStatus(${combo.id})" 
                                        class="px-2 py-1.5 bg-gray-600 hover:bg-gray-700 text-white rounded text-xs">
                                    ${combo.active ? 'Deactivate' : 'Activate'}
                                </button>
                                <button onclick="deleteCombo(${combo.id})" 
                                        class="px-2 py-1.5 bg-red-600 hover:bg-red-700 text-white rounded text-xs">
                                    Delete
                                </button>
                            </div>
                        </div>
                    </div>
                `;
            }).join('');
        }
        
        async function deleteCombo(id) {
            const result = await Swal.fire({
                title: 'Delete Combo?',
                text: 'This action cannot be undone',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                confirmButtonText: 'Yes, delete it'
            });
            
            if (result.isConfirmed) {
                try {
                    const response = await fetch('../combo_api.php?action=delete_combo', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json'},
                        body: JSON.stringify({id: id})
                    });
                    
                    const data = await response.json();
                    
                    if (data.success) {
                        Swal.fire('Deleted!', data.message, 'success');
                        loadCombos();
                    } else {
                        Swal.fire('Error', data.message, 'error');
                    }
                } catch (error) {
                    console.error('Error deleting combo:', error);
                    Swal.fire('Error', 'Failed to delete combo', 'error');
                }
            }
        }
        
        async function toggleComboStatus(id) {
            try {
                const response = await fetch('../combo_api.php?action=toggle_combo', {
                    method: 'POST',
                    headers: {'Content-Type': 'application/json'},
                    body: JSON.stringify({id: id})
                });
                
                const data = await response.json();
                
                if (data.success) {
                    loadCombos();
                } else {
                    Swal.fire('Error', data.message, 'error');
                }
            } catch (error) {
                console.error('Error toggling combo status:', error);
                Swal.fire('Error', 'Failed to update combo status', 'error');
            }
        }
        
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Initialize
        document.addEventListener('DOMContentLoaded', () => {
            loadCombos();
        });
    </script>
</body>
</html>
