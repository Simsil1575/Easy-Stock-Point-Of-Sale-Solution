<?php
session_start();

// Set timezone to Central Africa Time (CAT)
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header("Location: ./");
    exit();
}

$userRole = strtolower($_SESSION['role']);
$isHubblyPos = (defined('HUBBLY_POS') && HUBBLY_POS) || $userRole === 'hubbly';
if ($userRole === 'waitress') {
    header('Location: waitress/home');
    exit();
}
if ($userRole === 'hubbly' && !(defined('HUBBLY_POS') && HUBBLY_POS)) {
    header('Location: hubbly/cashier-center');
    exit();
}

// Check activation status with expiration
require_once 'activation_helper.php';
$activationCheck = checkActivationStatus();
if ($activationCheck['status'] === 'not_activated' || $activationCheck['status'] === 'expired') {
    header('Location: settings');
    exit();
}

// Database connections
try {
    $db = new PDO('sqlite:pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $userDb = new PDO('sqlite:user.db');
    $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $infoDb = new PDO('sqlite:info.db');
    $infoDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Get business info
$businessInfo = [];
try {
    $businessInfo = $infoDb->query("SELECT * FROM business_info LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Default values
}

// Get all creditors for credit operations
$creditors = [];
try {
    $creditorsQuery = $db->query("SELECT id, name FROM creditors WHERE active = 1 ORDER BY name");
    $creditors = $creditorsQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Empty array
}

// Get products for tips-as-inventory (e.g. tips as drinks)
$productsForTips = [];
try {
    $productsForTips = $db->query("SELECT id, name, price, quantity FROM products ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Empty array
}

require_once __DIR__ . '/ui_cards_helper.php';
require_once __DIR__ . '/business_day_helper.php';
require_once __DIR__ . '/includes/cashier_cashup_settings_helper.php';
$cashierCashupRequireOnHand = loadCashierCashupRequireOnHand($db);
$enableCashbackSection = 1;
try {
    $db->exec('ALTER TABLE product_settings ADD COLUMN enable_cashback_section BOOLEAN NOT NULL DEFAULT 1');
} catch (PDOException $e) {
    // exists
}
try {
    $cbSetting = $db->query('SELECT enable_cashback_section FROM product_settings LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($cbSetting !== false) {
        $enableCashbackSection = (int) ($cbSetting['enable_cashback_section'] ?? 1);
    }
} catch (PDOException $e) {
    $enableCashbackSection = 1;
}
$menuBusinessHours = bdLoadBusinessHoursContext();
$menuOpeningTime = htmlspecialchars(bdTimeForHtmlInput($menuBusinessHours['opening_time'] ?? null, '08:00'), ENT_QUOTES, 'UTF-8');
$menuClosingTime = htmlspecialchars(bdTimeForHtmlInput($menuBusinessHours['closing_time'] ?? null, '22:00'), ENT_QUOTES, 'UTF-8');
require_once __DIR__ . '/includes/cashup_load_report_dates.php';
$uiCardsState = uiCardsInitPageState($infoDb, 'cashier_menu', (string) $_SESSION['user_id'], false, (string) $_SESSION['role']);
extract($uiCardsState);
$uiCardsApiUrl = 'ui_cards_api.php';
$uiCardsPosConfirmUrl = 'js/pos-confirm.js';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/includes/pwa_single_instance_script.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cashier Operations - POS System</title>
    <script src="navigation.js?v=bc2" async></script>
    <link href="src/output.css" rel="stylesheet">
    <link rel="icon" href="favicon.ico" type="image/png">
    <link rel="stylesheet" href="src/font-awesome/css/all.min.css">
    <script src="sweetalert2@11.js"></script>
    <!-- Unified printing & QZ routing -->
    <script src="receipt.php?js=true"></script>
    <script src="terminal.js"></script>
    <script src="js/expense_submit.js"></script>
    <script>
        window.OPS_BATCH = {
            expenseUrl: 'process_expense.php',
            cashbackUrl: 'process_cashback.php',
            defaultCashier: <?= json_encode($_SESSION['username'] ?? '', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            reloadOnCashBack: true
        };
    </script>
    <script src="js/form_submit_busy.js"></script>
    <script src="js/batch_transactions.js?v=cashback-shared-dt-2"></script>
    
    <style>
        .fade-in {
            animation: fadeIn 0.5s;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        
        * {
            -webkit-user-select: none;
            -moz-user-select: none;
            -ms-user-select: none;
            user-select: none;
        }
        
        input, select, textarea {
            -webkit-user-select: text;
            -moz-user-select: text;
            -ms-user-select: text;
            user-select: text;
        }
        
        /* Custom scrollbar */
        .custom-scrollbar {
            scrollbar-width: thin;
            scrollbar-color: rgb(133, 133, 133) #E5E7EB;
        }

        .custom-scrollbar::-webkit-scrollbar {
            width: 4px;
        }

        .custom-scrollbar::-webkit-scrollbar-track {
            background: #E5E7EB;
            border-radius: 2px;
        }

        .custom-scrollbar::-webkit-scrollbar-thumb {
            background-color: #14b8a6;
            border-radius: 2px;
        }
        
        /* Operation card styles */
        .operation-card {
            transition: all 0.3s ease;
            cursor: pointer;
        }
        
        .operation-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            background: white !important;
        }
        
        .operation-card:active {
            transform: scale(0.98);
        }
        
        /* Modal styles */
        .modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 9999;
            display: flex;
            align-items: center;
            justify-content: center;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s ease;
        }
        
        .modal-overlay.active {
            opacity: 1;
            visibility: visible;
        }
        
        .modal-content {
            background: white;
            border-radius: 1rem;
            max-width: 500px;
            width: 90%;
            max-height: 90vh;
            overflow-y: auto;
            transform: scale(0.9);
            transition: all 0.3s ease;
        }
        .modal-content.modal-content--wide {
            max-width: 640px;
        }
        
        .modal-overlay.active .modal-content {
            transform: scale(1);
        }
        
        /* SweetAlert2 must stack above .modal-overlay (z-index 9999) */
        .swal2-container {
            z-index: 20000 !important;
        }
        
        /* Mobile hamburger menu styles */
        .hamburger {
            position: relative;
            width: 30px;
            height: 24px;
            cursor: pointer;
            z-index: 10000;
        }

        .hamburger span {
            display: block;
            position: absolute;
            height: 3px;
            width: 100%;
            background: rgb(0, 0, 0);
            border-radius: 2px;
            opacity: 1;
            left: 0;
            transform: rotate(0deg);
            transition: .25s ease-in-out;
        }

        .hamburger span:nth-child(1) { top: 0px; }
        .hamburger span:nth-child(2) { top: 10px; }
        .hamburger span:nth-child(3) { top: 20px; }

        .hamburger.open span:nth-child(1) {
            top: 10px;
            transform: rotate(135deg);
        }

        .hamburger.open span:nth-child(2) {
            opacity: 0;
            left: -60px;
        }

        .hamburger.open span:nth-child(3) {
            top: 10px;
            transform: rotate(-135deg);
        }

        /* Mobile sidebar overlay */
        .mobile-overlay {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            z-index: 80;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s ease;
        }

        .mobile-overlay.active {
            opacity: 1;
            visibility: visible;
        }

        /* Ensure sidebar is above overlay on mobile */
        @media (max-width: 1023px) {
            #sidebar {
                z-index: 10000 !important;
            }
        }

        @media (min-width: 1024px) {
            .hamburger {
                display: none;
            }
            .mobile-overlay {
                display: none;
            }
        }

        /* Mobile responsive adjustments */
        @media (max-width: 1023px) {
            .content {
                margin-left: 0 !important;
            }
            
            main {
                padding: 1rem;
            }
        }
        
        /* Loading spinner */
        .spinner {
            width: 20px;
            height: 20px;
            border: 2px solid #f3f3f3;
            border-top: 2px solid #14b8a6;
            border-radius: 50%;
            animation: spin 1s linear infinite;
        }
        
        @keyframes spin {
            0% { transform: rotate(0deg); }
            100% { transform: rotate(360deg); }
        }
    </style>
</head>
<body class="bg-gray-100">
    <div class="flex min-h-screen">
        <!-- Sidebar -->
        <?php
        if ($isHubblyPos) {
            include __DIR__ . '/hubbly/sidebar.php';
        } else {
            include 'sidebar.php';
        }
        ?>
        
        <!-- Mobile Overlay -->
        <div id="mobileOverlay" class="mobile-overlay lg:hidden" onclick="closeSidebar()"></div>
        
        <!-- Main Content -->
        <div class="content flex-1 lg:ml-64">
            <!-- Mobile Header -->
            <div class="lg:hidden bg-white shadow-sm p-4 flex items-center justify-between sticky top-0 z-50">
                <div class="hamburger" onclick="toggleSidebar()">
                    <span></span>
                    <span></span>
                    <span></span>
                </div>
                <h1 class="text-lg font-semibold text-gray-800">Cashier Operations</h1>
                <div class="w-8"></div>
            </div>
            
            <main class="p-4 lg:p-6">
                <!-- Page Header -->
                <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
                    <div class="min-w-0 flex-1">
                        <h1 class="text-2xl lg:text-3xl font-bold text-gray-800 mb-2">Cashier Operations Center</h1>
                        <p class="text-gray-600">Quick access to all cashier functions and operations</p>
                    </div>
                    <?php $operationsSearchInclude = 'field'; include __DIR__ . '/includes/operations_center_search.php'; ?>
                </div>
                
                <!-- All Operations in One Container -->
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6<?= $uiCardsCustomizeMode ? ' ui-cards-customize-mode' : '' ?>">
                    <?php
                    ob_start();
                    $operationsSearchInclude = 'chips';
                    include __DIR__ . '/includes/operations_center_search.php';
                    $uiCardsToolbarLeftHtml = ob_get_clean();
                    include __DIR__ . '/includes/ui_cards_toolbar.php';
                    unset($uiCardsToolbarLeftHtml);
                    ?>
                    <div id="operationsGrid" class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                        
                        <!-- Tabs -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="tabs" onclick="window.location.href='credit-tabs'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-indigo-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-clipboard-list text-indigo-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-indigo-100 text-indigo-700 px-2 py-1 rounded-full">Tabs</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Tabs</h3>
                            <p class="text-sm text-gray-500">Open and manage customer tabs</p>
                        </div>

                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="laybye" onclick="window.location.href='laybye'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-violet-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-calendar-check text-violet-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-violet-100 text-violet-700 px-2 py-1 rounded-full">Lay-bye</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Lay-byes</h3>
                            <p class="text-sm text-gray-500">Plans, deposits, and payments</p>
                        </div>
                        
                        <!-- Quotations -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="quotations" onclick="window.location.href='quotations'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-file-lines text-blue-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-blue-100 text-blue-700 px-2 py-1 rounded-full">Sales</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Quotations</h3>
                            <p class="text-sm text-gray-500">Create, send and convert customer quotes</p>
                        </div>

                        <!-- Invoices -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="invoices" onclick="window.location.href='invoices'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-emerald-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-file-invoice-dollar text-emerald-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-emerald-100 text-emerald-700 px-2 py-1 rounded-full">Sales</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Invoices</h3>
                            <p class="text-sm text-gray-500">Issue invoices, record payments, track balances</p>
                        </div>

                        <!-- Medical Aid -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="medical_aid" onclick="window.location.href='medical_aid'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-sky-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-notes-medical text-sky-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-sky-100 text-sky-700 px-2 py-1 rounded-full">Medical</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Medical Aid</h3>
                            <p class="text-sm text-gray-500">Manage patients, medical aid accounts, and claims</p>
                        </div>
                        
                        <!-- Credit Book -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="credit_book" onclick="window.location.href='credit-book'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-book text-yellow-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-yellow-100 text-yellow-700 px-2 py-1 rounded-full">Credit</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Credit Book</h3>
                            <p class="text-sm text-gray-500">View and manage credit accounts</p>
                        </div>
                        
                        <!-- Cash In/Out -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="cash" onclick="window.location.href='cash'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-money-bill-wave text-green-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-green-100 text-green-700 px-2 py-1 rounded-full">Cash</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Cash In/Out</h3>
                            <p class="text-sm text-gray-500">Record cash in and cash out</p>
                        </div>
                        
                        <!-- Add Expenses -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="expense" onclick="openOperationModal('expense', 'Add Expense', 'Record business expense (cash out)')">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-file-invoice text-red-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-red-100 text-red-700 px-2 py-1 rounded-full">Expenses</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Add Expenses</h3>
                            <p class="text-sm text-gray-500">Record business expenses and costs</p>
                        </div>
                        
                        <!-- Process Cash Back -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="cash_back" onclick="handleCashBack()">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-hand-holding-usd text-green-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-green-100 text-green-700 px-2 py-1 rounded-full">Cash</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Process Cash Back</h3>
                            <p class="text-sm text-gray-500">Give cash back to customers</p>
                        </div>
                        
                        <!-- Cash Up -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="cash_up" onclick="openCashUpModal()">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-teal-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-cash-register text-teal-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-teal-100 text-teal-700 px-2 py-1 rounded-full">Cash</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Cash Up</h3>
                            <p class="text-sm text-gray-500">End of day cash reconciliation</p>
                        </div>
                        
                        <!-- Add Damages -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="damages" onclick="window.location.href='damaged_goods.php'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-exclamation-triangle text-orange-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-orange-100 text-orange-700 px-2 py-1 rounded-full">Inventory</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Add Damages</h3>
                            <p class="text-sm text-gray-500">Record damaged or spoiled goods</p>
                        </div>
                        
                        <!-- Create Creditor Account -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="create_creditor" onclick="window.location.href='credit-book.php'">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-user-plus text-blue-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-blue-100 text-blue-700 px-2 py-1 rounded-full">Credit</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Create Creditor Account</h3>
                            <p class="text-sm text-gray-500">Set up new credit customer account</p>
                        </div>
                        
                        <!-- Add Credit -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="add_credit" onclick="openOperationModal('addCredit', 'Add Credit', 'Add credit sale (system balance)')">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-book text-yellow-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-yellow-100 text-yellow-700 px-2 py-1 rounded-full">Credit</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Add Credit</h3>
                            <p class="text-sm text-gray-500">Add credit sale (system balance) for a creditor</p>
                        </div>
                        
                        <!-- Add Credit Returns (Record Payment) -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="credit_return" onclick="openOperationModal('credit_return', 'Record Credit Payment', 'Record payment against creditor balance')">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-undo text-purple-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-purple-100 text-purple-700 px-2 py-1 rounded-full">Credit</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Add Credit Returns</h3>
                            <p class="text-sm text-gray-500">Record payment for credit customers</p>
                        </div>
                        
                        <!-- Add Tips -->
                        <div class="operation-card ui-selectable-card bg-gray-50 rounded-xl p-5 border border-gray-200" data-card-id="tips" onclick="openOperationModal('tips', 'Add Tips', 'Record tips received')">
                            <div class="ui-card-checkbox-wrap" onclick="event.stopPropagation()"><input type="checkbox" class="ui-card-checkbox rounded border-gray-300 text-teal-600 focus:ring-teal-500" aria-label="Select card"></div>
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-pink-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-hand-holding-heart text-pink-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-pink-100 text-pink-700 px-2 py-1 rounded-full">Tips</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1">Add Tips</h3>
                            <p class="text-sm text-gray-500">Record tips and gratuities</p>
                        </div>
                        
                        <?php $operationsSearchInclude = 'empty'; include __DIR__ . '/includes/operations_center_search.php'; ?>
                    </div>
                </div>
            </main>
        </div>
    </div>
    
    <!-- Add Credit Modal (system balance sale) -->
    <div id="addCreditModal" class="modal-overlay">
        <div class="modal-content">
            <div class="p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-xl font-bold text-gray-800">Add Credit</h3>
                    <button type="button" onclick="closeModal('addCreditModal')" class="text-gray-400 hover:text-gray-600">
                        <i class="fas fa-times text-xl"></i>
                    </button>
                </div>
                <p class="text-gray-500 mb-6">Add a credit sale as &quot;System Balance&quot; (no product items). Sale date is stored as selected.</p>
                <form id="addCreditForm" onsubmit="processAddCredit(event)">
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Date of sale</label>
                        <input type="date" id="addCreditDate" name="date" required
                            value="<?= date('Y-m-d') ?>"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Creditor account</label>
                        <select id="addCreditCreditor" name="creditor_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" required>
                            <option value="">Select creditor</option>
                            <?php foreach ($creditors as $creditor): ?>
                                <option value="<?= $creditor['id'] ?>"><?= htmlspecialchars($creditor['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Amount (N$)</label>
                        <input type="number" step="0.01" min="0.01" id="addCreditAmount" name="amount" required
                            placeholder="0.00"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Due date</label>
                        <input type="date" id="addCreditDueDate" name="due_date"
                            value="<?= date('Y-m-d') ?>"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                    </div>
                    <div class="flex gap-3 mt-6">
                        <button type="button" onclick="closeModal('addCreditModal')" class="flex-1 px-4 py-3 bg-gray-100 text-gray-700 rounded-lg font-medium hover:bg-gray-200 transition-colors">
                            Cancel
                        </button>
                        <button type="submit" class="flex-1 px-4 py-3 bg-teal-600 text-white rounded-lg font-medium hover:bg-teal-700 transition-colors flex items-center justify-center gap-2">
                            <i class="fas fa-check"></i>
                            Add Credit
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Credit Payment Modal (record payment against creditor balance) -->
    <div id="credit_returnModal" class="modal-overlay">
        <div class="modal-content">
            <div class="p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-xl font-bold text-gray-800">Record Credit Payment</h3>
                    <button type="button" onclick="closeModal('credit_returnModal')" class="text-gray-400 hover:text-gray-600">
                        <i class="fas fa-times text-xl"></i>
                    </button>
                </div>
                <p class="text-gray-500 mb-6">Record a credit payment (System Balance). Choose Cash or EFT. Stored with the selected date.</p>
                <form id="creditReturnForm" onsubmit="processCreditReturn(event)">
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Date of payment</label>
                        <input type="date" id="creditReturnDate" name="date" required
                            value="<?= date('Y-m-d') ?>"
                            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Creditor account</label>
                        <select id="creditReturnCustomer" name="creditor_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" required>
                            <option value="">Select creditor</option>
                            <?php foreach ($creditors as $creditor): ?>
                                <option value="<?= $creditor['id'] ?>"><?= htmlspecialchars($creditor['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Payment method</label>
                        <select id="creditPaymentMethod" name="payment_method" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" required>
                            <option value="cash">Cash</option>
                            <option value="eft">EFT</option>
                        </select>
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Payment amount (N$)</label>
                        <input type="number" step="0.01" min="0.01" id="creditReturnAmount" name="amount" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" required placeholder="0.00">
                    </div>
                    <div class="flex gap-3 mt-6">
                        <button type="button" onclick="closeModal('credit_returnModal')" class="flex-1 px-4 py-3 bg-gray-100 text-gray-700 rounded-lg font-medium hover:bg-gray-200 transition-colors">
                            Cancel
                        </button>
                        <button type="submit" class="flex-1 px-4 py-3 bg-teal-600 text-white rounded-lg font-medium hover:bg-teal-700 transition-colors flex items-center justify-center gap-2">
                            <i class="fas fa-check"></i>
                            Record Payment
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <!-- Add Expense Modal (cash-out like cash.php) -->
    <div id="expenseModal" class="modal-overlay">
        <div class="modal-content modal-content--wide">
            <div class="p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-xl font-bold text-gray-800">Add Expense</h3>
                    <button type="button" onclick="closeModal('expenseModal')" class="text-gray-400 hover:text-gray-600">
                        <i class="fas fa-times text-xl"></i>
                    </button>
                </div>
                <p class="text-gray-500 mb-4">Record one or more expenses (cash out). Same as cash-out on the Cash page.</p>
                <?php
                $defaultExpenseCashier = (string) ($_SESSION['username'] ?? '');
                include __DIR__ . '/includes/operations_expense_modal_form.php';
                ?>
            </div>
        </div>
    </div>
    
    <!-- Tips Modal -->
    <div id="tipsModal" class="modal-overlay">
        <div class="modal-content">
            <div class="p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-xl font-bold text-gray-800">Add Tips</h3>
                    <button onclick="closeModal('tipsModal')" class="text-gray-400 hover:text-gray-600">
                        <i class="fas fa-times text-xl"></i>
                    </button>
                </div>
                <p class="text-gray-500 mb-4">Record tips as cash/card or as inventory (e.g. drinks given as tips).</p>
                
                <form id="tipsForm" onsubmit="processTips(event)">
                    <div class="grid grid-cols-2 gap-4 mb-4">
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Date</label>
                            <input type="date" id="tipDate" name="date" value="<?= date('Y-m-d') ?>"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" required>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 mb-1">Time</label>
                            <input type="time" id="tipTime" name="time" value="<?= date('H:i') ?>"
                                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" required>
                        </div>
                    </div>
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Tip type</label>
                        <select id="tipType" name="tip_type" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" onchange="toggleTipTypeFields()">
                            <option value="cash_card">Cash / Card</option>
                            <option value="inventory">Inventory (e.g. drink)</option>
                        </select>
                    </div>
                    
                    <!-- Cash/Card fields -->
                    <div id="tipCashCardFields">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Tip Amount</label>
                            <input type="number" step="0.01" id="tipAmount" name="amount" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" placeholder="0.00">
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Payment Method</label>
                            <select id="tipPaymentMethod" name="payment_method" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                                <option value="cash">Cash</option>
                                <option value="card">Card</option>
                            </select>
                        </div>
                    </div>
                    
                    <!-- Inventory fields (tips as drinks / products) -->
                    <div id="tipInventoryFields" class="hidden">
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Product</label>
                            <select id="tipProductId" name="product_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                                <option value="">Select product (e.g. drink)</option>
                                <?php foreach ($productsForTips as $p): ?>
                                    <option value="<?= (int)$p['id'] ?>" data-price="<?= htmlspecialchars($p['price']) ?>" data-qty="<?= (int)$p['quantity'] ?>"><?= htmlspecialchars($p['name']) ?> (N$<?= number_format($p['price'], 2) ?>, stock: <?= (int)$p['quantity'] ?>)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label class="block text-sm font-medium text-gray-700 mb-1">Quantity</label>
                            <input type="number" min="1" id="tipQuantity" name="quantity" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" placeholder="1" value="1">
                            <p class="text-xs text-gray-500 mt-1">Deducts from inventory</p>
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <label class="block text-sm font-medium text-gray-700 mb-1">Notes (Optional)</label>
                        <textarea id="tipNotes" name="notes" rows="2" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500"></textarea>
                    </div>
                    
                    <div class="flex gap-3 mt-6">
                        <button type="button" onclick="closeModal('tipsModal')" class="flex-1 px-4 py-3 bg-gray-100 text-gray-700 rounded-lg font-medium hover:bg-gray-200 transition-colors">
                            Cancel
                        </button>
                        <button type="submit" class="flex-1 px-4 py-3 bg-teal-600 text-white rounded-lg font-medium hover:bg-teal-700 transition-colors flex items-center justify-center gap-2">
                            <i class="fas fa-check"></i>
                            Add Tip
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <?php include __DIR__ . '/includes/cashier_cashup_multistep_modal.php'; ?>
    
    <?php include __DIR__ . '/includes/date_range_time_script.php'; ?>
    <?php include __DIR__ . '/includes/cashup_zreport_date_picker_script.php'; ?>
    <script>
        // Modal functions
        function openOperationModal(type, title, description) {
            const modalId = type + 'Modal';
            const modal = document.getElementById(modalId);
            if (modal) {
                if (type === 'tips') {
                    document.getElementById('tipType').value = 'cash_card';
                    if (typeof toggleTipTypeFields === 'function') toggleTipTypeFields();
                }
                if (type === 'expense' && typeof resetExpenseLineRows === 'function') {
                    resetExpenseLineRows();
                    if (typeof resetExpenseDateTimeFields === 'function') resetExpenseDateTimeFields();
                }
                modal.classList.add('active');
            }
        }
        
        function closeModal(modalId) {
            const modal = document.getElementById(modalId);
            if (modal) {
                modal.classList.remove('active');
            }
        }
        
        // Open cash drawer (same as cash.php / home.php flow)
        function openCashDrawer() {
            if (typeof sendToPrinter === 'function') {
                return sendToPrinter({ open_drawer_only: true, cashier_username: '<?php echo $_SESSION['username'] ?? ''; ?>' })
                    .catch(() => ({ success: false }));
            }
            return fetch('open_drawer.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ open_drawer_only: true, cashier_username: '<?php echo $_SESSION['username'] ?? ''; ?>' })
            }).then(r => r.json()).catch(() => ({ success: false }));
        }
        
        // Process Add Credit (system balance sale)
        function processAddCredit(event) {
            event.preventDefault();
            const form = event.target;
            if (typeof beginFormSubmit === 'function' && !beginFormSubmit(form)) return;
            const date = form.querySelector('[name="date"]').value;
            const creditorId = form.querySelector('[name="creditor_id"]').value;
            const amount = form.querySelector('[name="amount"]').value;
            const dueDate = form.querySelector('[name="due_date"]').value || date;
            if (!creditorId || !amount || parseFloat(amount) <= 0) {
                if (typeof endFormSubmit === 'function') endFormSubmit(form);
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please select a creditor and enter a valid amount.' });
                return;
            }
            fetch('process_credit_sale_simple.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(typeof withSubmissionId === 'function' ? withSubmissionId({ date, creditor_id: creditorId, amount: parseFloat(amount), due_date: dueDate }) : { date, creditor_id: creditorId, amount: parseFloat(amount), due_date: dueDate })
            })
            .then(r => r.json())
            .then(result => {
                if (result.success) {
                    Swal.fire({ icon: 'success', title: 'Success', text: 'Credit sale added successfully.', timer: 2000 });
                    closeModal('addCreditModal');
                    form.reset();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: result.message || 'Failed to add credit sale' });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: 'Error', text: 'An error occurred.' }))
            .finally(() => { if (typeof endFormSubmit === 'function') endFormSubmit(form); });
        }
        
        // Process Credit Payment (System Balance, Cash or EFT)
        function processCreditReturn(event) {
            event.preventDefault();
            const form = event.target;
            if (typeof beginFormSubmit === 'function' && !beginFormSubmit(form)) return;
            const date = form.querySelector('[name="date"]').value;
            const creditorId = form.querySelector('[name="creditor_id"]').value;
            const amount = form.querySelector('[name="amount"]').value;
            const paymentMethod = form.querySelector('[name="payment_method"]').value;
            if (!creditorId || !amount || parseFloat(amount) <= 0) {
                if (typeof endFormSubmit === 'function') endFormSubmit(form);
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please select a creditor and enter a valid amount.' });
                return;
            }
            const payload = typeof withSubmissionId === 'function' ? withSubmissionId({ date, creditor_id: creditorId, amount: parseFloat(amount), payment_method: paymentMethod }) : { date, creditor_id: creditorId, amount: parseFloat(amount), payment_method: paymentMethod };
            fetch('process_credit_payment.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            })
            .then(r => r.json())
            .then(result => {
                if (result.success) {
                    Swal.fire({ icon: 'success', title: 'Success', text: 'Credit payment recorded successfully.', timer: 2000 });
                    closeModal('credit_returnModal');
                    form.reset();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: result.message || 'Failed to record payment' });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: 'Error', text: 'An error occurred.' }))
            .finally(() => { if (typeof endFormSubmit === 'function') endFormSubmit(form); });
        }
        
        function toggleTipTypeFields() {
            const tipType = document.getElementById('tipType').value;
            const cashCard = document.getElementById('tipCashCardFields');
            const inventory = document.getElementById('tipInventoryFields');
            const tipAmount = document.getElementById('tipAmount');
            if (tipType === 'inventory') {
                cashCard.classList.add('hidden');
                inventory.classList.remove('hidden');
                tipAmount.removeAttribute('required');
            } else {
                cashCard.classList.remove('hidden');
                inventory.classList.add('hidden');
                tipAmount.setAttribute('required', 'required');
            }
        }
        
        // Process Tips (cash/card or inventory)
        function processTips(event) {
            event.preventDefault();
            const form = event.target;
            if (typeof beginFormSubmit === 'function' && !beginFormSubmit(form)) return;
            const tipType = document.getElementById('tipType').value;
            const formData = new FormData(form);
            const tipDate = formData.get('date') || new Date().toISOString().split('T')[0];
            const tipTime = formData.get('time') || new Date().toTimeString().slice(0, 5);
            let data = { tip_type: tipType, notes: formData.get('notes') || '', date: tipDate, time: tipTime };
            if (tipType === 'inventory') {
                const productId = formData.get('product_id');
                const quantity = parseInt(formData.get('quantity'), 10) || 1;
                if (!productId) {
                    if (typeof endFormSubmit === 'function') endFormSubmit(form);
                    Swal.fire({ icon: 'warning', title: 'Required', text: 'Please select a product.' });
                    return;
                }
                data.product_id = productId;
                data.quantity = quantity;
            } else {
                const amount = parseFloat(formData.get('amount'));
                if (!amount || amount <= 0) {
                    if (typeof endFormSubmit === 'function') endFormSubmit(form);
                    Swal.fire({ icon: 'warning', title: 'Required', text: 'Please enter a valid tip amount.' });
                    return;
                }
                data.amount = amount;
                data.payment_method = formData.get('payment_method') || 'cash';
            }
            
            const tipPayload = typeof withSubmissionId === 'function' ? withSubmissionId(data) : data;
            fetch('process_tips.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(tipPayload)
            })
            .then(response => response.json())
            .then(result => {
                if (result.success) {
                    Swal.fire({ icon: 'success', title: 'Success', text: result.message || 'Tip recorded successfully', timer: 2000 });
                    closeModal('tipsModal');
                    document.getElementById('tipsForm').reset();
                    document.getElementById('tipDate').value = new Date().toISOString().split('T')[0];
                    document.getElementById('tipTime').value = new Date().toTimeString().slice(0, 5);
                    document.getElementById('tipQuantity').value = 1;
                    toggleTipTypeFields();
                } else {
                    Swal.fire({ icon: 'error', title: 'Error', text: result.message || 'Failed to record tip' });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: 'Error', text: 'An error occurred while recording tip' }))
            .finally(() => { if (typeof endFormSubmit === 'function') endFormSubmit(form); });
        }
        
        // Close modal on outside click
        document.querySelectorAll('.modal-overlay').forEach(modal => {
            modal.addEventListener('click', function(e) {
                if (e.target === this) {
                    this.classList.remove('active');
                }
            });
        });
        
        // Close modal on escape key
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                document.querySelectorAll('.modal-overlay').forEach(modal => {
                    modal.classList.remove('active');
                });
            }
        });
        
        // ==========================================
        // CASH UP MODAL (Simple Z-Report)
        // ==========================================
        
        const cashUpCurrentCashier = <?php echo json_encode($_SESSION['username'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        function openCashUpModal() {
            resetCashUpZReportDatePickerToDefault();
            if (typeof resetCashierCashupStaffSelect === 'function') {
                resetCashierCashupStaffSelect();
            }
            if (typeof refreshCashierCashupStaffOptions === 'function') {
                refreshCashierCashupStaffOptions();
            }
            if (typeof cashierCashupResetMultistep === 'function') {
                cashierCashupResetMultistep();
            }
            document.getElementById('cashUpModal').classList.add('active');
        }
        
        function closeCashUpModal() {
            document.getElementById('cashUpModal').classList.remove('active');
        }
        
        function cashupDailyReportFromApi(data) {
            const cash = Number(data.daily_report_cash_sales ?? data.cash_sales_expected) || 0;
            const eft = Number(data.daily_report_eft_payments ?? data.total_eft_sales ?? data.card_sales_expected) || 0;
            const unpaid = Number(data.daily_report_unpaid_credit ?? data.unpaid_credit_sales) || 0;
            const revenue = Number(data.daily_report_total_revenue) || (cash + eft + unpaid);
            return { cash, eft, unpaid, revenue };
        }

        window.cashierCashupRequireOnHand = <?php echo $cashierCashupRequireOnHand ? 'true' : 'false'; ?>;
        <?php include __DIR__ . '/includes/cashier_cashup_multistep_script.php'; ?>
        <?php include __DIR__ . '/includes/cashier_cashup_staff_script.php'; ?>
        <?php include __DIR__ . '/includes/cashup_pdf_download_script.php'; ?>

        async function processCashUp(event) {
            if (event && event.preventDefault) event.preventDefault();
            const cashUpForm = document.getElementById('cashUpForm');
            const range = typeof getCashUpZReportResolvedRange === 'function'
                ? getCashUpZReportResolvedRange()
                : {
                    startDate: document.getElementById('cashUpStartDate').value,
                    startTime: document.getElementById('cashUpStartTime').value,
                    endDate: document.getElementById('cashUpEndDate').value,
                    endTime: document.getElementById('cashUpEndTime').value
                };
            const startDate = range.startDate;
            const endDate = range.endDate;
            const startTime = drNormalizeTime(range.startTime, window.BUSINESS_HOURS.opening);
            const endTime = drNormalizeTime(range.endTime, window.BUSINESS_HOURS.closing);

            const counted = typeof cashierCashupGetCountedAmounts === 'function'
                ? cashierCashupGetCountedAmounts()
                : null;
            if (!counted) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please enter cash and EFT on hand.' });
                return;
            }

            const reportBusinessDates = typeof getCashUpZReportSelectedDates === 'function'
                ? getCashUpZReportSelectedDates()
                : [];

            closeCashUpModal();
            
            if (cashUpForm && typeof beginFormSubmit === 'function' && !beginFormSubmit(cashUpForm)) {
                return;
            }

            Swal.fire({
                title: 'Generating Z-Report...',
                text: 'Please wait while we prepare your cash up report',
                allowOutsideClick: false,
                allowEscapeKey: false,
                didOpen: () => { Swal.showLoading(); }
            });
            
            try {
                const staffScope = getCashierCashupStaffSelection();
                const startTimeApi = startTime.length === 5 ? startTime : startTime.substring(0, 5);
                const endTimeApi = endTime.length === 5 ? endTime : endTime.substring(0, 5);
                if (typeof cashierCashupRefetchExpectedIfHidden === 'function') {
                    await cashierCashupRefetchExpectedIfHidden({
                        startDate: startDate,
                        endDate: endDate,
                        startTime: startTimeApi,
                        endTime: endTimeApi
                    }, staffScope);
                }
                const cashUpData = window.cashierCashupSystemData;
                if (!cashUpData || !cashUpData.success) {
                    Swal.fire({ icon: 'error', title: 'Error', text: 'Cash-up data was not loaded. Please start again.' });
                    return;
                }

                const printCounted = typeof cashierCashupGetCountedAmounts === 'function'
                    ? cashierCashupGetCountedAmounts()
                    : counted;
                const dailyReport = printCounted.daily;
                const staffName = cashUpData.cashier_name || staffScope.staffLabel;
                const tillSystem = printCounted.tillSystem;
                const businessDate = cashUpData.store_business_date || endDate;
                const cashOnHandValue = printCounted.cashOnHand;
                const overShortDisplay = printCounted.overShort;
                const cashSalesExpectedNum = dailyReport.cash;
                const eftReportTotal = printCounted.eftExpected;
                const eftOnHandValue = printCounted.eftOnHand;
                const eftOverShort = printCounted.eftOverShort;
                const reportUnpaid = dailyReport.unpaid;
                const reportRevenue = dailyReport.revenue;
                const printedBy = <?php echo json_encode($_SESSION['username'] ?? 'Cashier', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
                
                const zReportData = {
                    is_cashup_report: true,
                    print_only: true,
                    date: businessDate,
                    date_range: startDate + ' ' + (startTime.length === 5 ? startTime : startTime.substring(0, 5)) + ' — ' + endDate + ' ' + (endTime.length === 5 ? endTime : endTime.substring(0, 5)),
                    cashier_username: staffScope.cashierId,
                    cashier_name: staffName,
                    filter_cashier_name: staffName,
                    staff_name: staffName,
                    printed_by: printedBy,
                    is_individual_cashout: staffScope.isIndividualCashout,
                    
                    cash_sales_expected: cashSalesExpectedNum,
                    cash_in_till: tillSystem,
                    cash_on_hand: cashOnHandValue,
                    over_short: overShortDisplay,
                    cash_difference: overShortDisplay,
                    card_sales_expected: eftReportTotal,
                    eft_on_hand: eftOnHandValue,
                    eft_over_short: eftOverShort,
                    
                    cash_sales: cashSalesExpectedNum,
                    total_cash_sales: cashSalesExpectedNum,
                    eft_sales: eftReportTotal,
                    total_eft_sales: eftReportTotal,
                    unpaid_credit_sales: reportUnpaid,
                    credit_unpaid: reportUnpaid,
                    total_income: reportRevenue,
                    grand_total: reportRevenue,
                    
                    expected_cash: Number(cashUpData.cash_in_till) || 0,
                    open_tabs_balance: Number(cashUpData.open_tabs_balance) || 0,
                    open_tabs: Number(cashUpData.open_tabs_balance) || 0,
                    unpaid_tabs: Number(cashUpData.unpaid_tabs) || 0,
                    credit_returns: Number(cashUpData.credit_returns) || 0,
                    
                    cash_in: Number(cashUpData.cash_in) || 0,
                    cash_out: Number(cashUpData.cash_out) || 0,
                    expenses: Number(cashUpData.expenses) || 0,
                    total_expense: Number(cashUpData.expenses) || 0,
                    enable_cashback_section: <?= (int) $enableCashbackSection ?>,
                    cash_back: Number(cashUpData.cash_back_system) || 0,
                    cash_back_system: Number(cashUpData.cash_back_system) || 0,
                    cash_back_beerhouse: Number(cashUpData.cash_back_beerhouse) || 0,
                    cash_back_hubbly: Number(cashUpData.cash_back_hubbly) || 0,
                    cash_back_hansa: Number(cashUpData.cash_back_hansa) || 0,
                    cash_back_wine: Number(cashUpData.cash_back_wine) || 0,
                    cash_back_customer: Number(cashUpData.cash_back_customer) || 0,
                    tips: Number(cashUpData.tips_system) || 0,
                    tips_system: Number(cashUpData.tips_system) || 0,
                    
                    hansa_cash: Number(cashUpData.hansa_cash) || 0,
                    hansa_eft: Number(cashUpData.hansa_eft) || 0,
                    hansa_units: Number(cashUpData.hansa_units) || 0,
                    
                    voids: Number(cashUpData.voids) || 0,
                    voids_count: parseInt(cashUpData.voids_count, 10) || 0,
                    refunds: Number(cashUpData.refunds) || 0,
                    refunds_count: parseInt(cashUpData.refunds_count, 10) || 0,
                    damages: Number(cashUpData.damages) || 0,
                    total_items_sold: Number(cashUpData.total_items_sold) || 0,
                    
                    generated_at: new Date().toLocaleString('en-ZA', { 
                        timeZone: 'Africa/Harare',
                        year: 'numeric',
                        month: '2-digit',
                        day: '2-digit',
                        hour: '2-digit',
                        minute: '2-digit',
                        second: '2-digit'
                    })
                };
                
                openCashDrawer().catch(function() {});

                const skipCashVerification = !window.cashierCashupRequireOnHand;
                const pdfData = {
                    is_cashup: 'true',
                    date: businessDate,
                    business_date: businessDate,
                    date_range: zReportData.date_range,
                    cashier_username: staffScope.cashierId,
                    printed_by: printedBy,
                    daily_report_cash_sales: cashSalesExpectedNum,
                    daily_report_eft_payments: eftReportTotal,
                    daily_report_unpaid_credit: reportUnpaid,
                    daily_report_total_revenue: reportRevenue,
                    total_cash_sales: cashSalesExpectedNum,
                    eft_sales_total: eftReportTotal,
                    unpaid_credit: reportUnpaid,
                    cash_available_in_till: tillSystem,
                    cash_in_till: tillSystem,
                    expected_cash: tillSystem,
                    cash_on_hand: cashOnHandValue,
                    total_cash_in: Number(cashUpData.cash_in) || 0,
                    total_cash_out: Number(cashUpData.cash_out) || 0,
                    cumulative_cash_sales: Number(cashUpData.total_cash_sales) || 0,
                    cumulative_paid_credit: 0,
                };
                if (skipCashVerification) {
                    pdfData.skip_cash_verification = '1';
                } else {
                    pdfData.actual_cash_in_till = cashOnHandValue;
                    pdfData.cash_difference = overShortDisplay;
                    pdfData.eft_on_hand = eftOnHandValue;
                    pdfData.eft_expected = eftReportTotal;
                    pdfData.eft_over_short = eftOverShort;
                }

                // Print via unified sendToPrinter (routes to QZ when enabled)
                if (typeof sendToPrinter === 'function') {
                    const r = await sendToPrinter(zReportData);
                    if (!r || !r.success) throw new Error(r?.message || 'Printing failed');
                } else {
                    // Fallback to legacy endpoint
                    const printResponse = await fetch('print_receipt.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(zReportData)
                    });
                    const printResult = await printResponse.json();
                    if (!printResult.success) throw new Error(printResult.error || 'Printing failed');
                }

                const overShortForRecord = overShortDisplay;
                const savePayload = {
                    start_date: startDate,
                    start_time: startTime,
                    end_date: endDate,
                    end_time: endTime,
                    date: businessDate,
                    cashier_id: staffScope.cashierId,
                    cashier_name: staffName,
                    store_wide_cashup: staffScope.isStoreWide,
                    cash_sales_expected: cashSalesExpectedNum,
                    cash_on_hand: cashOnHandValue,
                    over_short: overShortForRecord,
                    card_sales_expected: eftReportTotal,
                    eft_on_hand: eftOnHandValue,
                    eft_over_short: eftOverShort,
                    unpaid_credit_sales: Number(cashUpData.unpaid_credit_sales) || 0,
                    open_tabs_balance: Number(cashUpData.open_tabs_balance) || 0,
                    unpaid_tabs: Number(cashUpData.unpaid_tabs) || 0,
                    credit_returns: Number(cashUpData.credit_returns) || 0,
                    expenses: Number(cashUpData.expenses) || 0,
                    cash_back: Number(cashUpData.cash_back_system) || 0,
                    tips: Number(cashUpData.tips_system) || 0,
                    hubbly: Number(cashUpData.cash_back_hubbly) || 0,
                    beerhouse: Number(cashUpData.cash_back_beerhouse) || 0,
                    voids: Number(cashUpData.voids) || 0,
                    refunds: Number(cashUpData.refunds) || 0,
                    total_items_sold: Number(cashUpData.total_items_sold) || 0,
                    receipt_snapshot: {
                        date: endDate,
                        date_range: zReportData.date_range,
                        staff_name: staffName,
                        printed_by: zReportData.cashier_username,
                        generated_at: zReportData.generated_at,
                            is_individual_cashout: staffScope.isIndividualCashout,
                            report_business_dates: reportBusinessDates,
                            staff_name: staffName,
                            cash_sales_expected: cashSalesExpectedNum,
                            cash_in_till: tillSystem,
                        cash_on_hand: cashOnHandValue,
                        cash_in: Number(cashUpData.cash_in) || 0,
                        cash_out: Number(cashUpData.cash_out) || 0,
                        total_cash_sales: Number(cashUpData.total_cash_sales) || 0,
                        credit_cash_payments: Number(cashUpData.credit_cash_payments) || 0,
                        card_sales_expected: eftReportTotal,
                        eft_on_hand: eftOnHandValue,
                        eft_over_short: eftOverShort,
                        unpaid_credit_sales: Number(cashUpData.unpaid_credit_sales) || 0,
                        open_tabs_balance: Number(cashUpData.open_tabs_balance) || 0,
                        unpaid_tabs: Number(cashUpData.unpaid_tabs) || 0,
                        credit_returns: Number(cashUpData.credit_returns) || 0,
                        expenses: Number(cashUpData.expenses) || 0,
                        tips: Number(cashUpData.tips_system) || 0,
                        voids: Number(cashUpData.voids) || 0,
                        voids_count: parseInt(cashUpData.voids_count, 10) || 0,
                        refunds: Number(cashUpData.refunds) || 0,
                        refunds_count: parseInt(cashUpData.refunds_count, 10) || 0,
                        damages: Number(cashUpData.damages) || 0,
                        total_items_sold: Number(cashUpData.total_items_sold) || 0,
                        grand_total: Number(zReportData.total_income) || 0,
                        cash_difference: overShortDisplay
                    }
                };
                try {
                    const saveResponse = await fetch('save_cashup.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(savePayload)
                    });
                    const saveResult = await saveResponse.json();
                    if (!saveResult || !saveResult.success) {
                        console.warn('Cash-up save failed:', saveResult?.error || 'Unknown error');
                    }
                } catch (saveErr) {
                    console.warn('Cash-up save error:', saveErr);
                }

                Swal.close();
                await window.showCashupCompleteWithPdfModal({
                    pdfData: pdfData,
                    logoutUrl: 'logout.php',
                    summaryHtml: `
                        <div class="text-left">
                            <p class="mb-2"><strong>Period:</strong> ${startDate} ${startTime} — ${endDate} ${endTime}</p>
                            <p class="mb-2"><strong>Total Sales:</strong> N$ ${zReportData.total_income.toFixed(2)}</p>
                            <p class="mb-2"><strong>Cash:</strong> N$ ${zReportData.cash_sales.toFixed(2)}</p>
                            <p class="mb-2"><strong>Card:</strong> N$ ${zReportData.eft_sales.toFixed(2)}</p>
                        </div>
                        <p class="mt-2 text-sm text-gray-700">Z-Report receipt has been sent to the printer.</p>
                    `,
                });
                
            } catch (error) {
                console.error('Cash Up Error:', error);
                Swal.fire({
                    icon: 'error',
                    title: 'Error',
                    text: 'An error occurred while processing cash up: ' + error.message
                });
            } finally {
                if (cashUpForm && typeof endFormSubmit === 'function') {
                    endFormSubmit(cashUpForm);
                }
            }
        }
    </script>
    <?php $operationsSearchInclude = 'script'; include __DIR__ . '/includes/operations_center_search.php'; ?>
</body>
</html>
