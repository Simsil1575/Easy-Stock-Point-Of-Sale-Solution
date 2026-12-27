<?php
declare(strict_types=1);

/**
 * Manual date/time range for cash-up step 1. Requires $cashUpManualPanelId and field ids.
 *
 * @var string $cashUpManualPanelId
 * @var string $cashUpManualStartDateId
 * @var string $cashUpManualEndDateId
 * @var string $cashUpManualStartTimeId
 * @var string $cashUpManualEndTimeId
 * @var string $cashUpManualStartDateValue
 * @var string $cashUpManualEndDateValue
 * @var string $cashUpManualStartTimeValue
 * @var string $cashUpManualEndTimeValue
 */
if (
    empty($cashUpManualPanelId)
    || empty($cashUpManualStartDateId)
    || empty($cashUpManualEndDateId)
    || empty($cashUpManualStartTimeId)
    || empty($cashUpManualEndTimeId)
) {
    return;
}
?>
<div id="<?= htmlspecialchars($cashUpManualPanelId, ENT_QUOTES, 'UTF-8') ?>" class="hidden rounded-xl border-2 border-teal-200 bg-white p-4 mt-2">
    <p class="text-sm font-medium text-gray-800 mb-3">Custom period (start → end)</p>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1" for="<?= htmlspecialchars($cashUpManualStartDateId, ENT_QUOTES, 'UTF-8') ?>">Start date</label>
            <input type="date" id="<?= htmlspecialchars($cashUpManualStartDateId, ENT_QUOTES, 'UTF-8') ?>"
                   value="<?= htmlspecialchars($cashUpManualStartDateValue ?? '', ENT_QUOTES, 'UTF-8') ?>"
                   class="cashup-manual-date w-full px-3 py-2.5 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 bg-teal-50/50 tabular-nums">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1" for="<?= htmlspecialchars($cashUpManualStartTimeId, ENT_QUOTES, 'UTF-8') ?>">Start time</label>
            <input type="time" id="<?= htmlspecialchars($cashUpManualStartTimeId, ENT_QUOTES, 'UTF-8') ?>" step="60"
                   value="<?= htmlspecialchars($cashUpManualStartTimeValue ?? '08:00', ENT_QUOTES, 'UTF-8') ?>"
                   class="cashup-manual-time w-full px-3 py-2.5 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 bg-teal-50/50 tabular-nums">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1" for="<?= htmlspecialchars($cashUpManualEndDateId, ENT_QUOTES, 'UTF-8') ?>">End date</label>
            <input type="date" id="<?= htmlspecialchars($cashUpManualEndDateId, ENT_QUOTES, 'UTF-8') ?>"
                   value="<?= htmlspecialchars($cashUpManualEndDateValue ?? '', ENT_QUOTES, 'UTF-8') ?>"
                   class="cashup-manual-date w-full px-3 py-2.5 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 bg-teal-50/50 tabular-nums">
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1" for="<?= htmlspecialchars($cashUpManualEndTimeId, ENT_QUOTES, 'UTF-8') ?>">End time</label>
            <input type="time" id="<?= htmlspecialchars($cashUpManualEndTimeId, ENT_QUOTES, 'UTF-8') ?>" step="60"
                   value="<?= htmlspecialchars($cashUpManualEndTimeValue ?? '22:00', ENT_QUOTES, 'UTF-8') ?>"
                   class="cashup-manual-time w-full px-3 py-2.5 border-2 border-teal-100 rounded-xl focus:ring-2 focus:ring-teal-200 focus:border-teal-500 bg-teal-50/50 tabular-nums">
        </div>
    </div>
    <p class="text-xs text-gray-500 mt-2">Overnight closing may use the next calendar day for the end date (e.g. month-end).</p>
</div>