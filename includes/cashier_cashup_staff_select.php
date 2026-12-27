<?php
declare(strict_types=1);

/**
 * Cashier cash-up staff scope: All Staff + logged-in username only (no user.db).
 * Options are validated against Daily Report cashiers when business days are selected (see staff script + get_cashup_report_cashiers.php).
 */

$sessionUsername = trim((string) ($_SESSION['username'] ?? ''));
$cashierCashupStaffDefault = $cashierCashupStaffDefault ?? 'all';
?>
<div class="mb-6">
    <label for="cashierCashupStaff" class="block text-sm font-medium text-gray-700 mb-2">Staff member</label>
    <select id="cashierCashupStaff"
        data-default-value="<?= htmlspecialchars($cashierCashupStaffDefault, ENT_QUOTES, 'UTF-8') ?>"
        data-session-user="<?= htmlspecialchars($sessionUsername, ENT_QUOTES, 'UTF-8') ?>"
        class="w-full px-4 py-3 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 transition-all bg-teal-50 hover:bg-teal-100 text-gray-800">
        <option value="all"<?= strcasecmp($cashierCashupStaffDefault, 'all') === 0 ? ' selected' : '' ?>>All Staff</option>
        <?php if ($sessionUsername !== ''): ?>
        <option value="<?= htmlspecialchars($sessionUsername, ENT_QUOTES, 'UTF-8') ?>"<?= strcasecmp($cashierCashupStaffDefault, $sessionUsername) === 0 ? ' selected' : '' ?>>
            <?= htmlspecialchars($sessionUsername, ENT_QUOTES, 'UTF-8') ?>
        </option>
        <?php endif; ?>
    </select>
    <p id="cashierCashupStaffHint" class="text-xs text-gray-500 mt-2">
        Choose <strong>All Staff</strong> for store-wide totals (same as Daily Reports), or your username for an individual cash-out.
        <span id="cashierCashupStaffActivityHint" class="block mt-1 text-amber-700 hidden"></span>
    </p>
</div>