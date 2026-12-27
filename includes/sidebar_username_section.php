<?php
declare(strict_types=1);

if (!isset($_SESSION['username'], $_SESSION['role'])) {
    return;
}

$sidebarSwitchRoleLabel = htmlspecialchars(ucfirst((string) ($_SESSION['role'] ?? '')), ENT_QUOTES, 'UTF-8');
$sidebarSwitchCurrentName = htmlspecialchars((string) $_SESSION['username'], ENT_QUOTES, 'UTF-8');
$sidebarSwitchInitial = htmlspecialchars(strtoupper(substr((string) $_SESSION['username'], 0, 1)), ENT_QUOTES, 'UTF-8');
$canSwitch = !empty($sidebarSwitchCanSwitch);

if (!defined('SIDEBAR_USER_SWITCH_BTN_STYLES')) {
    define('SIDEBAR_USER_SWITCH_BTN_STYLES', true);
    ?>
    <style>
        .sidebar-switch-user-btn {
            width: 100%;
            text-align: left;
        }
        .sidebar-switch-user-btn:not(:disabled):hover {
            background-color: rgba(229, 231, 235, 0.85);
        }
        .sidebar-switch-user-btn:disabled {
            cursor: default;
        }
    </style>
    <?php
}
?>

<div id="sidebarUsernameSection" class="mt-auto border-t border-gray-200">
    <button
        type="button"
        id="sidebarSwitchUserTrigger"
        class="sidebar-switch-user-btn flex items-center space-x-2 rounded-lg p-2 -mx-2 transition-colors duration-200 focus:outline-none focus:ring-2 focus:ring-teal-500/40 <?= $canSwitch ? 'cursor-pointer' : '' ?>"
        <?= $canSwitch ? '' : 'disabled' ?>
        <?= $canSwitch ? 'onclick="openSwitchUserModal()"' : '' ?>
        title="<?= $canSwitch ? 'Switch user' : 'No other accounts to switch to' ?>"
        aria-label="<?= $canSwitch ? 'Switch user' : 'Current user' ?>"
    >
        <div class="w-8 h-8 bg-teal-100 flex items-center justify-center text-teal-600 font-medium text-sm shrink-0" id="sidebarUserAvatar">
            <?= $sidebarSwitchInitial ?>
        </div>
        <div class="flex-1 min-w-0">
            <p class="text-sm font-medium text-gray-700 truncate" id="sidebarUserDisplayName"><?= $sidebarSwitchCurrentName ?></p>
            <p class="text-xs text-gray-500" id="sidebarUserDisplayRole"><?= $sidebarSwitchRoleLabel ?></p>
        </div>
        <?php if ($canSwitch): ?>
        <span class="text-gray-400 shrink-0" aria-hidden="true">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/>
            </svg>
        </span>
        <?php endif; ?>
    </button>
</div>