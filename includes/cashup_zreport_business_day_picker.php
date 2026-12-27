<?php
declare(strict_types=1);

if (empty($cashUpReportDates) || !isset($cashUpDefaultReportDate, $menuBusinessHours)) {
    return;
}
?>
<div class="mb-4">
    <div class="flex items-center justify-between gap-2 mb-2">
        <span id="cashup_zreport_dates_label" class="text-sm font-medium text-gray-700">Business days (same list as Daily Reports)</span>
        <div class="flex items-center gap-2 text-xs font-medium text-teal-700 shrink-0">
            <button type="button" onclick="cashUpZReportDatesSelectAll()" class="hover:underline">All</button>
            <span class="text-teal-300" aria-hidden="true">|</span>
            <button type="button" onclick="cashUpZReportDatesClear()" class="hover:underline">Clear</button>
            <span class="text-teal-300" aria-hidden="true">|</span>
            <button type="button" onclick="cashUpZReportDatesEnterManual()" class="hover:underline">Manual</button>
        </div>
    </div>
    <div id="cashup_zreport_date_list_wrap" class="rounded-xl border border-gray-200 bg-gray-50/80 overflow-hidden">
        <div class="flex items-center gap-3 px-3 py-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 border-b border-gray-200 bg-gray-100/80">
            <span class="w-4 shrink-0" aria-hidden="true"></span>
            <span class="flex-1 min-w-0">Date</span>
            <span class="text-right shrink-0 min-w-[8.5rem]">Time window</span>
        </div>
        <div class="max-h-48 overflow-y-auto divide-y divide-gray-100" id="cashup_zreport_date_list" role="group" aria-labelledby="cashup_zreport_dates_label">
            <?php foreach ($cashUpReportDates as $reportDate): ?>
            <?php
            $reportTimeLabel = bdCashupStoreBusinessDayTimeRangeLabel(
                $reportDate,
                $menuBusinessHours['closing_time'],
                !empty($menuBusinessHours['is_after_midnight']),
                $menuBusinessHours['opening_time']
            );
            ?>
            <label class="flex items-center gap-3 px-3 py-2.5 hover:bg-white cursor-pointer transition-colors">
                <input type="checkbox" class="cashup_zreport_date_cb rounded border-gray-300 text-teal-600 focus:ring-teal-500 shrink-0" value="<?= htmlspecialchars($reportDate, ENT_QUOTES, 'UTF-8') ?>" onchange="applyCashUpZReportSelectedDates()">
                <span class="flex-1 min-w-0 font-medium text-gray-900 tabular-nums text-sm"><?= htmlspecialchars($reportDate, ENT_QUOTES, 'UTF-8') ?></span>
                <span class="text-xs text-gray-500 tabular-nums text-right shrink-0 min-w-[8.5rem]"><?= htmlspecialchars($reportTimeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </label>
            <?php endforeach; ?>
        </div>
    </div>
    <p id="cashup_zreport_selection_hint" class="text-xs text-gray-500 mt-2">Select one or more days; the Z-Report uses the combined period.</p>
    <?php
    $cashUpManualPanelId = 'cashup_zreport_manual_range_panel';
    $cashUpManualStartDateId = 'cashUpStartDate';
    $cashUpManualEndDateId = 'cashUpEndDate';
    $cashUpManualStartTimeId = 'cashUpStartTime';
    $cashUpManualEndTimeId = 'cashUpEndTime';
    $cashUpManualStartDateValue = $cashUpStartDateDefault;
    $cashUpManualEndDateValue = $cashUpEndDateDefault;
    $cashUpManualStartTimeValue = $menuOpeningTime;
    $cashUpManualEndTimeValue = $menuClosingTime;
    include __DIR__ . '/cashup_manual_range_panel.php';
    ?>
</div>