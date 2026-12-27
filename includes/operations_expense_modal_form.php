<?php
/**
 * Multi-line expense form for operations centers.
 *
 * Expects optional $expenseChargeUsers (array), $defaultExpenseCashier (string).
 */
$expenseChargeUsers = $expenseChargeUsers ?? [];
$defaultExpenseCashier = $defaultExpenseCashier ?? (string) ($_SESSION['username'] ?? '');
$showExpenseChargeUser = !empty($expenseChargeUsers);
?>
<form id="expenseForm" onsubmit="processExpense(event)">
    <?php if ($showExpenseChargeUser): ?>
    <div class="mb-4">
        <label class="block text-sm font-medium text-gray-700 mb-1">Charge expense to</label>
        <select id="expenseCashierId" name="cashier_id" required
            class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
            <option value="">Select user...</option>
            <?php foreach ($expenseChargeUsers as $user): ?>
            <option value="<?= htmlspecialchars($user['username']) ?>"<?= ($user['username'] === $defaultExpenseCashier) ? ' selected' : '' ?>>
                <?= htmlspecialchars($user['username']) ?> (<?= ucfirst($user['role']) ?>)
            </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php endif; ?>
    <div class="mb-4 grid grid-cols-2 gap-3">
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Date of expense</label>
            <input type="date" id="expenseDate" name="date" required
                value="<?= date('Y-m-d') ?>"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
        </div>
        <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Time of expense</label>
            <input type="time" id="expenseTime" name="time" required
                value="<?= date('H:i') ?>"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
        </div>
    </div>
    <div class="mb-2 flex items-center justify-between gap-2">
        <label class="block text-sm font-medium text-gray-700">Expense lines</label>
        <button type="button" id="expenseAddLineBtn" onclick="addExpenseLineRow()"
            class="text-sm font-medium text-teal-700 hover:text-teal-900 inline-flex items-center gap-1">
            <i class="fas fa-plus-circle"></i> Add line
        </button>
    </div>
    <p class="text-xs text-gray-500 mb-2">Add one or more expenses (same date, time<?= $showExpenseChargeUser ? ', and charge-to user' : '' ?>).</p>
    <div id="expenseLinesContainer" class="space-y-2 mb-4 max-h-56 overflow-y-auto pr-1"></div>
    <template id="expenseLineRowTemplate">
        <div class="expense-line-row grid grid-cols-12 gap-2 items-start border border-gray-100 rounded-lg p-2 bg-gray-50">
            <div class="col-span-7">
                <input type="text" data-field="description" required
                    placeholder="Description"
                    class="expense-line-desc w-full px-2 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
            </div>
            <div class="col-span-4">
                <input type="number" data-field="amount" step="0.01" min="0.01" required
                    placeholder="0.00"
                    class="expense-line-amt w-full px-2 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
            </div>
            <div class="col-span-1 flex justify-end">
                <button type="button" class="expense-line-remove text-gray-400 hover:text-red-600 p-2" title="Remove line" onclick="removeExpenseLineRow(this)">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>
    </template>
    <div class="flex justify-between items-center text-sm text-gray-600 mb-4 px-1">
        <span>Total</span>
        <span id="expenseLinesTotal" class="font-semibold text-gray-800">N$ 0.00</span>
    </div>
    <div class="flex gap-3 mt-2">
        <button type="button" onclick="closeModal('expenseModal')" class="flex-1 px-4 py-3 bg-gray-100 text-gray-700 rounded-lg font-medium hover:bg-gray-200 transition-colors">
            Cancel
        </button>
        <button type="submit" id="expenseFormSubmitBtn" class="flex-1 px-4 py-3 bg-red-600 text-white rounded-lg font-medium hover:bg-red-700 transition-colors flex items-center justify-center gap-2 disabled:opacity-60 disabled:cursor-not-allowed">
            <i class="fas fa-check"></i>
            Record Expense(s)
        </button>
    </div>
</form>