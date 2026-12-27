<?php
session_start();

date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    header('Location: ../');
    exit();
}

require_once 'activation_helper.php';
require_once __DIR__ . '/pos_reset_helper.php';

$settingsSection = isset($_GET['s']) && is_string($_GET['s']) ? preg_replace('/[^a-z]/', '', $_GET['s']) : '';
$settingsSectionAllowed = ['display', 'account', 'activation'];
if (!in_array($settingsSection, $settingsSectionAllowed, true)) {
    $settingsSection = '';
}
$settingsSectionTitles = [
    'display' => 'Display settings',
    'account' => 'Account & profile',
    'activation' => 'Software activation',
];

$show_all_products = 0;
$show_all_products_checked = '';
try {
    $pdo = new PDO('sqlite:pos.db');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("CREATE TABLE IF NOT EXISTS product_settings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        show_all_products BOOLEAN NOT NULL DEFAULT 0,
        hide_available_quantity BOOLEAN NOT NULL DEFAULT 0,
        default_print_receipt BOOLEAN NOT NULL DEFAULT 0
    )");
    $rowExists = (int) $pdo->query('SELECT COUNT(*) FROM product_settings WHERE id = 1')->fetchColumn();
    if ($rowExists === 0) {
        $pdo->exec('INSERT INTO product_settings (id, show_all_products, hide_available_quantity, default_print_receipt) VALUES (1, 0, 0, 0)');
    }
    $setting = $pdo->query('SELECT show_all_products FROM product_settings WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
    $show_all_products = (int) ($setting['show_all_products'] ?? 0);
    $show_all_products_checked = $show_all_products ? 'checked' : '';
} catch (PDOException $e) {
    error_log('settings.php: ' . $e->getMessage());
}

$cashierUsername = '';
$cashierEmail = '';
try {
    $userPdo = new PDO('sqlite:user.db');
    $userPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $userStmt = $userPdo->prepare("SELECT username, email FROM users WHERE role = 'cashier'");
    $userStmt->execute();
    $cashierUser = $userStmt->fetch(PDO::FETCH_ASSOC);
    if ($cashierUser) {
        $cashierUsername = (string) ($cashierUser['username'] ?? '');
        $cashierEmail = (string) ($cashierUser['email'] ?? '');
    }
} catch (PDOException $e) {
    error_log('settings.php user: ' . $e->getMessage());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_account'])) {
    $settingsSection = 'account';
    try {
        $userPdo = new PDO('sqlite:user.db');
        $userPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $userPdo->prepare("SELECT id, password_hash, email FROM users WHERE role = 'cashier'");
        $stmt->execute();
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user && md5($_POST['current_password'] ?? '') === $user['password_hash']) {
            $updates = [];
            $params = [];
            if (!empty($_POST['new_username'])) {
                $updates[] = 'username = ?';
                $params[] = $_POST['new_username'];
            }
            if (!empty($_POST['new_password'])) {
                $updates[] = 'password_hash = ?';
                $params[] = md5($_POST['new_password']);
            }
            if (!empty($_POST['email'])) {
                $updates[] = 'email = ?';
                $params[] = $_POST['email'];
            }
            if ($updates !== []) {
                $params[] = $user['id'];
                $sql = 'UPDATE users SET ' . implode(', ', $updates) . ' WHERE id = ?';
                $userPdo->prepare($sql)->execute($params);
                $_SESSION['settings_flash_success'] = 'Account details updated successfully.';
                header('Location: settings?s=account');
                exit();
            }
            $_SESSION['settings_flash_error'] = 'Nothing to update.';
            header('Location: settings?s=account');
            exit();
        }
        $_SESSION['settings_flash_error'] = 'Current password is incorrect.';
        header('Location: settings?s=account');
        exit();
    } catch (PDOException $e) {
        $_SESSION['settings_flash_error'] = 'Error updating account: ' . $e->getMessage();
        header('Location: settings?s=account');
        exit();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_all'])) {
    try {
        $db = new PDO('sqlite:pos.db');
        $db->exec('PRAGMA foreign_keys = OFF');
        posDbResetAllTransactions($db);
        $db->exec('PRAGMA foreign_keys = ON');
        $_SESSION['settings_flash_success'] = 'All records have been deleted successfully.';
    } catch (PDOException $e) {
        $_SESSION['settings_flash_error'] = 'Error: ' . $e->getMessage();
    }
    header('Location: settings');
    exit();
}

$settingsFlashSuccess = $_SESSION['settings_flash_success'] ?? '';
$settingsFlashError = $_SESSION['settings_flash_error'] ?? '';
unset($_SESSION['settings_flash_success'], $_SESSION['settings_flash_error']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings</title>
    <script src="navigation.js?v=bc2" async></script>
    <link href="src/output.css" rel="stylesheet">
    <link rel="stylesheet" href="src/font-awesome/css/all.min.css">
    <link rel="icon" href="favicon.ico" type="image/png">
    <style>
        #sidebar { z-index: 10000 !important; }
        .content { margin-left: 250px; }
        .fade-in { animation: fadeIn 0.5s; }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(-10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        .settings-menu-card { transition: all 0.3s ease; }
        .settings-menu-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1), 0 8px 10px -6px rgba(0, 0, 0, 0.1);
            background: white !important;
        }
        .settings-display-card {
            background: white;
            border-radius: 0.75rem;
            box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);
            border: 1px solid #f3f4f6;
            padding: 1.5rem;
            margin-bottom: 1.5rem;
        }
        .settings-card-intro {
            margin-bottom: 1rem;
            padding-bottom: 1rem;
            border-bottom: 1px solid #f3f4f6;
        }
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
            left: 0;
            transition: .25s ease-in-out;
        }
        .hamburger span:nth-child(1) { top: 0; }
        .hamburger span:nth-child(2) { top: 10px; }
        .hamburger span:nth-child(3) { top: 20px; }
        .hamburger.open span:nth-child(1) { top: 10px; transform: rotate(135deg); }
        .hamburger.open span:nth-child(2) { opacity: 0; left: -60px; }
        .hamburger.open span:nth-child(3) { top: 10px; transform: rotate(-135deg); }
        .mobile-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 80;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s ease;
        }
        .mobile-overlay.active { opacity: 1; visibility: visible; }
        @media (max-width: 1023px) {
            .content { margin-left: 0 !important; width: 100%; max-width: 100vw; overflow-x: hidden; }
            .hamburger { display: block; }
        }
        @media (min-width: 1024px) {
            .hamburger { display: none; }
            .mobile-overlay { display: none; }
        }
    </style>
</head>
<body style="background-color:rgb(249 250 251 / var(--tw-bg-opacity, 1))">
<div class="flex">
    <?php include 'sidebar.php'; ?>
    <div class="flex-1 content lg:ml-0">
        <div id="mobileOverlay" class="mobile-overlay lg:hidden" onclick="closeSidebar()"></div>
        <div class="w-full p-4 lg:p-6">
            <div class="sticky top-0 z-50 bg-gray-50 py-4 mb-6 flex flex-wrap items-center justify-between gap-3 -mx-4 lg:-mx-6 px-4 lg:px-6 shadow-sm">
                <div class="flex items-center gap-3 min-w-0">
                    <?php if ($settingsSection !== ''): ?>
                    <a href="settings" class="inline-flex shrink-0 items-center gap-2 px-3 py-2 rounded-lg border border-gray-300 bg-white text-sm font-medium text-gray-700 hover:bg-gray-50" title="Back to settings overview">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                        Back
                    </a>
                    <?php endif; ?>
                    <div class="hamburger lg:hidden bg-[#f3f4f6] p-2 shrink-0" onclick="toggleSidebar()">
                        <span></span><span></span><span></span>
                    </div>
                    <div class="min-w-0">
                        <h1 class="text-xl lg:text-2xl xl:text-3xl font-bold mb-0 truncate">Settings</h1>
                        <?php if ($settingsSection !== '' && isset($settingsSectionTitles[$settingsSection])): ?>
                        <p class="text-sm text-gray-600 truncate"><?php echo htmlspecialchars($settingsSectionTitles[$settingsSection], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php elseif ($settingsSection === ''): ?>
                        <p class="text-sm text-gray-600 hidden sm:block">Choose a category below</p>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <?php if ($settingsFlashSuccess !== ''): ?>
            <div class="bg-teal-50 border-l-4 border-teal-500 p-4 mb-4 rounded-md fade-in">
                <p class="text-sm text-teal-700"><?php echo htmlspecialchars($settingsFlashSuccess); ?></p>
            </div>
            <?php endif; ?>
            <?php if ($settingsFlashError !== ''): ?>
            <div class="bg-red-50 border-l-4 border-red-500 p-4 mb-4 rounded-md fade-in">
                <p class="text-sm text-red-700"><?php echo htmlspecialchars($settingsFlashError); ?></p>
            </div>
            <?php endif; ?>

            <?php if ($settingsSection === ''): ?>
            <div class="mb-8">
                <div class="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                        <a href="settings?s=display" class="settings-menu-card group block bg-gray-50 rounded-xl p-5 border border-gray-200 no-underline text-inherit">
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-slate-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-desktop text-slate-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-slate-100 text-slate-700 px-2 py-1 rounded-full">POS</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1 group-hover:text-slate-900">Display settings</h3>
                            <p class="text-sm text-gray-500">Product grid and dashboard visibility</p>
                        </a>
                        <a href="settings?s=account" class="settings-menu-card group block bg-gray-50 rounded-xl p-5 border border-gray-200 no-underline text-inherit">
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-teal-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-user-shield text-teal-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-teal-100 text-teal-700 px-2 py-1 rounded-full">Profile</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1 group-hover:text-teal-900">Account &amp; profile</h3>
                            <p class="text-sm text-gray-500">Cashier username, email, and password</p>
                        </a>
                        <a href="damaged_goods" class="settings-menu-card group block bg-gray-50 rounded-xl p-5 border border-gray-200 no-underline text-inherit">
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-exclamation-triangle text-orange-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-orange-100 text-orange-700 px-2 py-1 rounded-full">Inventory</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1 group-hover:text-orange-900">Damaged stock</h3>
                            <p class="text-sm text-gray-500">Record damaged or spoiled goods</p>
                        </a>
                        <a href="settings?s=activation" class="settings-menu-card group block bg-gray-50 rounded-xl p-5 border border-gray-200 no-underline text-inherit">
                            <div class="flex items-start justify-between mb-3">
                                <div class="w-12 h-12 bg-amber-100 rounded-lg flex items-center justify-center">
                                    <i class="fas fa-key text-amber-600 text-xl"></i>
                                </div>
                                <span class="text-xs bg-amber-100 text-amber-700 px-2 py-1 rounded-full">License</span>
                            </div>
                            <h3 class="font-semibold text-gray-800 mb-1 group-hover:text-amber-900">Software activation</h3>
                            <p class="text-sm text-gray-500">Enter key and view license status</p>
                        </a>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($settingsSection === 'display'): ?>
            <div class="settings-display-card">
                <h2 class="text-lg font-bold text-gray-900 mb-1">Product grid</h2>
                <p class="settings-card-intro text-xs text-gray-600">Control which products appear on the cashier home screen.</p>
                <div class="flex items-start gap-3">
                    <input type="checkbox" name="show_all_products" id="show_all_products" class="h-5 w-5 mt-0.5 text-teal-600 border-gray-300 rounded focus:ring-teal-500" <?php echo $show_all_products_checked; ?>>
                    <div>
                        <label for="show_all_products" class="font-medium text-gray-800 cursor-pointer flex items-center gap-2">
                            <i class="fas fa-eye text-gray-500"></i>
                            Show all products on dashboard (including unavailable)
                        </label>
                        <p class="text-xs text-gray-500 mt-1">When off, only products with stock are shown.</p>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($settingsSection === 'account'): ?>
            <div class="settings-display-card">
                <h2 class="text-lg font-bold text-gray-900 mb-1">Cashier account</h2>
                <p class="settings-card-intro text-xs text-gray-600">Update your login details. Current password is required for any change.</p>
                <form action="settings?s=account" method="POST" class="space-y-6" autocomplete="off">
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="new_username" class="block text-sm font-medium text-gray-700 mb-2">New username</label>
                            <div class="relative">
                                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                    <i class="fas fa-user text-gray-400"></i>
                                </div>
                                <input type="text" name="new_username" id="new_username" value="<?php echo htmlspecialchars($cashierUsername); ?>"
                                    class="block w-full pl-10 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                        </div>
                        <div>
                            <label for="email" class="block text-sm font-medium text-gray-700 mb-2">Email</label>
                            <div class="relative">
                                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                    <i class="fas fa-envelope text-gray-400"></i>
                                </div>
                                <input type="email" name="email" id="email" value="<?php echo htmlspecialchars($cashierEmail); ?>"
                                    class="block w-full pl-10 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                        </div>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                        <div>
                            <label for="current_password" class="block text-sm font-medium text-gray-700 mb-2">Current password</label>
                            <div class="relative">
                                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                    <i class="fas fa-lock text-gray-400"></i>
                                </div>
                                <input type="password" name="current_password" id="current_password" required autocomplete="off"
                                    class="block w-full pl-10 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                        </div>
                        <div>
                            <label for="new_password" class="block text-sm font-medium text-gray-700 mb-2">New password</label>
                            <div class="relative">
                                <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                    <i class="fas fa-key text-gray-400"></i>
                                </div>
                                <input type="password" name="new_password" id="new_password" autocomplete="off"
                                    class="block w-full pl-10 px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                            </div>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-3 pt-2">
                        <button type="submit" name="update_account" value="1" class="inline-flex items-center px-5 py-2.5 text-sm font-medium rounded-lg text-white bg-teal-600 hover:bg-teal-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-teal-500">
                            <i class="fas fa-save mr-2"></i>
                            Update account
                        </button>
                        <a href="damaged_goods" class="inline-flex items-center px-5 py-2.5 text-sm font-medium rounded-lg border border-gray-300 text-gray-700 bg-white hover:bg-gray-50">
                            <i class="fas fa-file-alt mr-2"></i>
                            Damaged stock
                        </a>
                    </div>
                </form>
            </div>
            <?php endif; ?>

            <?php if ($settingsSection === 'activation'): ?>
            <div class="settings-display-card">
                <h2 class="text-lg font-bold text-gray-900 mb-1">Software activation</h2>
                <p class="settings-card-intro text-xs text-gray-600">Enter your license key or check activation status.</p>
                <form action="settings?s=activation" method="POST" class="space-y-4">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(generateActivationCSRFToken()); ?>">
                    <input type="hidden" name="activate_software" value="1">
                    <div>
                        <label for="key" class="block text-sm font-medium text-gray-700 mb-2">Activation key</label>
                        <div class="relative">
                            <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                <i class="fas fa-key text-gray-400"></i>
                            </div>
                            <input type="text" name="key" id="key" placeholder="Enter your activation key" required maxlength="64" autocomplete="off"
                                class="block w-full pl-10 pr-3 py-2.5 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-transparent">
                        </div>
                    </div>
                    <button type="submit" class="inline-flex items-center px-5 py-2.5 text-sm font-medium rounded-lg text-white bg-teal-600 hover:bg-teal-700">
                        <i class="fas fa-check-circle mr-2"></i>
                        Activate
                    </button>
                </form>

                <?php
                if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['activate_software'], $_POST['key'])) {
                    $result = activateKey(trim($_POST['key']), $_POST['csrf_token'] ?? '');
                    if ($result['success']) {
                        echo "<div class='mt-4 p-4 bg-teal-50 text-teal-800 rounded-lg border border-teal-200 fade-in'><strong>Success!</strong> " . htmlspecialchars($result['message']) . '</div>';
                    } else {
                        echo "<div class='mt-4 p-4 bg-red-50 text-red-800 rounded-lg border border-red-200 fade-in'><strong>Error!</strong> " . htmlspecialchars($result['message']) . '</div>';
                    }
                }

                $activationCheck = checkActivationStatus();
                if ($activationCheck['status'] === 'active') {
                    $expiryMessage = '';
                    if (isset($activationCheck['days_remaining'])) {
                        $days = $activationCheck['days_remaining'];
                        $expiryDate = date('M d, Y', strtotime($activationCheck['expires_at']));
                        if ($days <= 7) {
                            $expiryMessage = "<div class='mt-2 p-3 bg-yellow-50 text-yellow-800 rounded border border-yellow-200'><strong>Warning:</strong> Expires in {$days} day(s) on {$expiryDate}.</div>";
                        } else {
                            $expiryMessage = "<div class='mt-2 text-sm text-gray-600'>Valid until: {$expiryDate} ({$days} days remaining)</div>";
                        }
                    }
                    echo "<div class='mt-4 p-4 bg-teal-50 text-teal-800 rounded-lg border border-teal-200 fade-in'><strong>Your account is activated.</strong>{$expiryMessage}</div>";
                } elseif ($activationCheck['status'] === 'expired') {
                    echo "<div class='mt-4 p-4 bg-red-50 text-red-800 rounded-lg border border-red-200 fade-in'><strong>Activation expired</strong> on " . date('M d, Y', strtotime($activationCheck['expired_date'])) . '. Enter a new key.</div>';
                } else {
                    echo "<div class='mt-4 p-4 bg-amber-50 text-amber-900 rounded-lg border border-amber-200 fade-in'>
                        <p class='font-semibold'>Not activated</p>
                        <p class='text-sm mt-1'>Contact <a href='mailto:info.easystockna@gmail.com' class='text-teal-700 underline'>info.easystockna@gmail.com</a> or call 0814759498 to purchase a key.</p>
                        <div class='mt-3 flex flex-wrap gap-4 items-center text-sm'>
                            <span class='flex items-center gap-2'><img src='/props/FNB_Color.png' alt='FNB' class='h-10 w-10'> FNB eWallet</span>
                            <span class='flex items-center gap-2'><img src='/props/1677845410-33-bank-windhoek.png' alt='Bank Windhoek' class='h-10 w-10'> Bank Windhoek</span>
                            <span class='flex items-center gap-2'><img src='props/standard-bank-group-logo.png' alt='Standard Bank' class='h-10 w-10'> Standard Bank</span>
                            <span class='flex items-center gap-2'><img src='props/nedbank-logo-web.jpg' alt='Nedbank' class='h-10 w-10'> Nedbank</span>
                        </div>
                    </div>";
                }
                ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
function toggleSidebar() {
    document.getElementById('sidebar').classList.toggle('open');
    document.getElementById('mobileOverlay').classList.toggle('active');
    document.querySelector('.hamburger').classList.toggle('open');
}
function closeSidebar() {
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('mobileOverlay').classList.remove('active');
    document.querySelector('.hamburger').classList.remove('open');
}
document.addEventListener('DOMContentLoaded', function () {
    var checkbox = document.getElementById('show_all_products');
    if (!checkbox) {
        return;
    }
    checkbox.addEventListener('change', function () {
        var showAllProducts = this.checked ? 1 : 0;
        fetch('update_setting.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ show_all_products: showAllProducts })
        })
        .then(function (r) { return r.json(); })
        .then(function (data) {
            if (!data.success) {
                checkbox.checked = !checkbox.checked;
                alert('Failed to update setting. Please try again.');
            }
        })
        .catch(function () {
            checkbox.checked = !checkbox.checked;
            alert('Error updating setting. Please try again.');
        });
    });
});
</script>
</body>
</html>