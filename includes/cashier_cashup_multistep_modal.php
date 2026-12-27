<?php
declare(strict_types=1);

/**
 * Cashier Z-report modal: step 1 = business days + staff.
 * When cash/EFT on hand is required: step 2 = cash on hand, step 3 = EFT on hand.
 *
 * @var bool $cashierCashupRequireOnHand
 */
$cashierCashupMultistepRequireCash = !empty($cashierCashupRequireOnHand);
$cashierCashupMultistepStepCount = $cashierCashupMultistepRequireCash ? 3 : 1;
$cashierCashupMultistepFormId = $cashierCashupMultistepFormId ?? 'cashUpForm';
$cashierCashupMultistepIncludePath = $cashierCashupMultistepIncludePath ?? __DIR__;
?>
<div id="cashUpModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="cashierCashUpModalTitle">
    <div class="modal-content max-w-2xl w-full p-0 overflow-hidden">
        <div class="bg-gradient-to-r from-teal-600 to-teal-500 px-4 py-3">
            <div class="flex items-center justify-between gap-3">
                <h3 id="cashierCashUpModalTitle" class="text-base font-semibold text-white truncate">Cash Up — Z-Report</h3>
                <div class="flex items-center gap-1.5 shrink-0" id="cashier_cashup_step_indicators">
                    <?php for ($s = 1; $s <= $cashierCashupMultistepStepCount; $s++): ?>
                        <?php if ($s > 1): ?>
                            <div class="w-3 h-0.5 bg-white/30 rounded" aria-hidden="true"></div>
                        <?php endif; ?>
                        <div id="cashier_cashup_step_indicator_<?= $s ?>"
                             class="w-7 h-7 rounded-full flex items-center justify-center text-xs font-semibold <?= $s === 1 ? 'bg-teal-400 text-white ring-2 ring-teal-300' : 'bg-white/25 text-white' ?>">
                            <?= $s ?>
                        </div>
                    <?php endfor; ?>
                    <button type="button" onclick="<?= htmlspecialchars($cashierCashupMultistepCloseFn ?? 'closeCashUpModal', ENT_QUOTES) ?>()"
                            class="ml-1 p-1.5 hover:bg-white/20 rounded-lg transition-colors text-white" title="Close">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>
        </div>
        <div id="cashier_cashup_loading" class="hidden relative min-h-[12rem] flex items-center justify-center bg-white/90">
            <div class="text-center py-8">
                <div class="w-10 h-10 border-4 border-teal-500 border-t-transparent rounded-full animate-spin mx-auto mb-3"></div>
                <p class="text-gray-600 font-medium text-sm">Loading report data…</p>
            </div>
        </div>
        <form id="<?= htmlspecialchars($cashierCashupMultistepFormId, ENT_QUOTES) ?>"
              class="cashier-cashup-multistep-form"
              onsubmit="return cashierCashupHandleFormSubmit(event)">
            <div class="p-6" id="cashier_cashup_steps_wrap">
                <div id="cashier_cashup_step_1">
                    <p class="text-gray-500 text-sm mb-4">Select business day(s) for the Z-Report (same list as Daily Reports).</p>
                    <?php include $cashierCashupMultistepIncludePath . '/cashup_zreport_business_day_picker.php'; ?>
                    <?php include $cashierCashupMultistepIncludePath . '/cashier_cashup_staff_select.php'; ?>
                </div>
                <?php if ($cashierCashupMultistepRequireCash): ?>
                <div id="cashier_cashup_step_2" class="hidden">
                    <div class="bg-teal-50 border border-teal-200 rounded-lg px-4 py-2 mb-4">
                        <p class="text-sm text-teal-800"><i class="fas fa-calendar-alt mr-2"></i><span id="cashier_cashup_date_range_cash"></span></p>
                    </div>
                    <h4 class="text-lg font-semibold text-teal-700 mb-4">Enter cash on hand</h4>
                    <div class="bg-gradient-to-br from-teal-50 to-cyan-50 rounded-xl p-5">
                        <label for="cashier_cashup_cash_on_hand" class="block text-sm font-medium text-gray-700 mb-2">Actual cash on hand</label>
                        <div class="relative">
                            <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-500 font-medium">N$</span>
                            <input type="number" id="cashier_cashup_cash_on_hand" name="cash_on_hand" step="0.01" min="0"
                                   placeholder="0.00" autocomplete="off"
                                   class="w-full pl-12 pr-4 py-4 border-2 border-teal-300 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 text-xl font-semibold text-right">
                        </div>
                        <p class="text-xs text-gray-500 mt-2">Count the cash in the till before continuing.</p>
                    </div>
                </div>
                <div id="cashier_cashup_step_eft" class="hidden">
                    <div class="bg-teal-50 border border-teal-200 rounded-lg px-4 py-2 mb-4">
                        <p class="text-sm text-teal-800"><i class="fas fa-calendar-alt mr-2"></i><span id="cashier_cashup_date_range_eft"></span></p>
                    </div>
                    <h4 class="text-lg font-semibold text-blue-700 mb-4">Enter EFT on hand</h4>
                    <div class="bg-gradient-to-br from-blue-50 to-indigo-50 rounded-xl p-5">
                        <label for="cashier_cashup_eft_on_hand" class="block text-sm font-medium text-gray-700 mb-2">EFT on hand</label>
                        <div class="relative">
                            <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-500 font-medium">N$</span>
                            <input type="number" id="cashier_cashup_eft_on_hand" name="eft_on_hand" step="0.01" min="0" required
                                   placeholder="0.00" autocomplete="off"
                                   class="w-full pl-12 pr-4 py-4 border-2 border-blue-300 rounded-xl focus:ring-2 focus:ring-blue-200 focus:border-blue-500 text-xl font-semibold text-right">
                        </div>
                        <p class="text-xs text-gray-500 mt-2">Enter the total EFT/card takings you are handing in.</p>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <div class="px-6 py-4 bg-gray-50 border-t border-gray-100 flex justify-between items-center gap-3">
                <button type="button" id="cashier_cashup_prev_btn" onclick="cashierCashupPrevStep()"
                        class="invisible px-4 py-2.5 text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-100 font-medium text-sm flex items-center gap-2">
                    <i class="fas fa-arrow-left"></i> Previous
                </button>
                <div class="flex gap-2 ml-auto">
                    <button type="button" onclick="<?= htmlspecialchars($cashierCashupMultistepCloseFn ?? 'closeCashUpModal', ENT_QUOTES) ?>()"
                            class="px-4 py-2.5 text-gray-700 bg-white border border-gray-300 rounded-xl hover:bg-gray-100 font-medium text-sm">
                        Cancel
                    </button>
                    <button type="button" id="cashier_cashup_next_btn" onclick="cashierCashupNextStep()"
                            class="px-5 py-2.5 bg-teal-600 text-white rounded-xl hover:bg-teal-700 font-medium text-sm flex items-center gap-2">
                        Next <i class="fas fa-arrow-right"></i>
                    </button>
                    <button type="submit" id="cashier_cashup_submit_btn"
                            class="hidden px-5 py-2.5 bg-teal-600 text-white rounded-xl hover:bg-teal-700 font-medium text-sm flex items-center gap-2">
                        <i class="fas fa-print"></i> Generate &amp; print
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>