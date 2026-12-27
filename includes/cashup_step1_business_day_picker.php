<?php
declare(strict_types=1);

/** Expects $cashUpReportDates, $cashUpDefaultReportDate, $menuBusinessHours from cashup_load_report_dates.php */
if (empty($cashUpReportDates) || !isset($cashUpDefaultReportDate, $menuBusinessHours)) {
    return;
}
?>
<div>
    <div class="flex items-center justify-between gap-2 mb-2">
        <span id="cashup_report_dates_label" class="text-sm font-medium text-gray-700">Business days (same list as Daily Reports)</span>
        <div class="flex items-center gap-2 text-xs font-medium text-teal-700 shrink-0">
            <button type="button" onclick="cashUpReportDatesSelectAll()" class="hover:underline">All</button>
            <span class="text-teal-300" aria-hidden="true">|</span>
            <button type="button" onclick="cashUpReportDatesClear()" class="hover:underline">Clear</button>
            <span class="text-teal-300" aria-hidden="true">|</span>
            <button type="button" onclick="cashUpReportDatesEnterManual()" class="hover:underline">Manual</button>
        </div>
    </div>
    <div id="cashup_report_date_list_wrap" class="rounded-xl border-2 border-teal-100 bg-teal-50/40 overflow-hidden">
        <div class="flex items-center gap-3 px-3 py-2 text-[11px] font-semibold uppercase tracking-wide text-teal-800/70 border-b border-teal-100 bg-teal-50/80">
            <span class="w-4 shrink-0" aria-hidden="true"></span>
            <span class="flex-1 min-w-0">Date</span>
            <span class="text-right shrink-0 min-w-[8.5rem]">Time window</span>
        </div>
        <div class="max-h-52 overflow-y-auto divide-y divide-teal-100/80" id="cashup_report_date_list" role="group" aria-labelledby="cashup_report_dates_label">
            <?php foreach ($cashUpReportDates as $reportDate): ?>
            <?php
            $reportTimeLabel = bdCashupStoreBusinessDayTimeRangeLabel(
                $reportDate,
                $menuBusinessHours['closing_time'],
                !empty($menuBusinessHours['is_after_midnight']),
                $menuBusinessHours['opening_time']
            );
            ?>
            <label class="flex items-center gap-3 px-3 py-2.5 hover:bg-teal-50 cursor-pointer transition-colors">
                <input type="checkbox" class="cashup_report_date_cb rounded border-teal-300 text-teal-600 focus:ring-teal-500 shrink-0" value="<?= htmlspecialchars($reportDate, ENT_QUOTES, 'UTF-8') ?>" onchange="applyCashUpSelectedReportDates()">
                <span class="flex-1 min-w-0 font-medium text-gray-900 tabular-nums"><?= htmlspecialchars($reportDate, ENT_QUOTES, 'UTF-8') ?></span>
                <span class="text-xs text-gray-500 tabular-nums text-right shrink-0 min-w-[8.5rem]"><?= htmlspecialchars($reportTimeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            </label>
            <?php endforeach; ?>
        </div>
    </div>
    <p id="cashup_report_selection_hint" class="text-sm text-gray-500 mt-2">Select one or more days. Totals run from the first day’s opening through the last day’s close.</p>
    <?php
    $cashUpManualPanelId = 'cashup_manual_range_panel';
    $cashUpManualStartDateId = 'cashup_start_date';
    $cashUpManualEndDateId = 'cashup_end_date';
    $cashUpManualStartTimeId = 'cashup_start_time';
    $cashUpManualEndTimeId = 'cashup_end_time';
    $cashUpManualStartDateValue = $cashUpStartDateDefault;
    $cashUpManualEndDateValue = $cashUpEndDateDefault;
    $cashUpManualStartTimeValue = $menuOpeningTime;
    $cashUpManualEndTimeValue = $menuClosingTime;
    include __DIR__ . '/cashup_manual_range_panel.php';
    ?>
</div>