<?php
declare(strict_types=1);
/** Requires date_range_time_script.php (drStoreBusinessDayBounds). Requires $cashUpDefaultReportDate. */
require_once __DIR__ . '/cashup_manual_range_script.php';
$jsDefaultReportDate = isset($cashUpDefaultReportDate) ? (string) $cashUpDefaultReportDate : '';
?>
<script>
const cashUpDefaultReportDate = <?= json_encode($jsDefaultReportDate, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

let cashUpZReportManualPicker = null;
if (document.getElementById('cashup_zreport_manual_range_panel')) {
    cashUpZReportManualPicker = cashUpInitManualRangePicker({
        stateKey: 'zreport',
        listWrapId: 'cashup_zreport_date_list_wrap',
        manualPanelId: 'cashup_zreport_manual_range_panel',
        checkboxSelector: '.cashup_zreport_date_cb',
        startDateId: 'cashUpStartDate',
        endDateId: 'cashUpEndDate',
        startTimeId: 'cashUpStartTime',
        endTimeId: 'cashUpEndTime',
        hintId: 'cashup_zreport_selection_hint',
        hintManualText: 'Custom date & time for the Z-Report. Pick Manual or select business days from the list.'
    });
}

function cashUpZReportDatesIsManualMode() {
    return cashUpZReportManualPicker && cashUpZReportManualPicker.isManual();
}

function cashUpZReportDatesEnterManual() {
    if (cashUpZReportManualPicker) {
        cashUpZReportManualPicker.enterManual();
    }
}

function cashUpZReportPickerStep1Ready() {
    if (cashUpZReportDatesIsManualMode()) {
        return cashUpZReportManualPicker && cashUpZReportManualPicker.hasValidRange();
    }
    return getCashUpZReportSelectedDates().length > 0;
}

function getCashUpZReportSelectedDates() {
    if (cashUpZReportDatesIsManualMode()) {
        return [];
    }
    return Array.from(document.querySelectorAll('#cashUpModal .cashup_zreport_date_cb:checked, #homeCashUpForm .cashup_zreport_date_cb:checked'))
        .map(function (el) { return el.value; })
        .filter(Boolean)
        .sort();
}

function getCashUpZReportResolvedRange() {
    const startDateId = 'cashUpStartDate';
    const endDateId = 'cashUpEndDate';
    const startTimeId = 'cashUpStartTime';
    const endTimeId = 'cashUpEndTime';
    if (typeof drSyncCashUpEndDateFromRange === 'function') {
        drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId);
    }
    const bh = window.BUSINESS_HOURS || {};
    const range = typeof drReadCombinedRange === 'function'
        ? drReadCombinedRange(startDateId, endDateId, startTimeId, endTimeId)
        : { start: '', end: '' };
    const startParts = (range.start || '').split('T');
    const endParts = (range.end || '').split('T');
    const startTimeEl = document.getElementById(startTimeId);
    const endTimeEl = document.getElementById(endTimeId);
    return {
        startDate: startParts[0] || '',
        startTime: startParts[1] || (typeof drNormalizeTime === 'function'
            ? drNormalizeTime(startTimeEl ? startTimeEl.value : '', bh.opening || '08:00')
            : '08:00'),
        endDate: endParts[0] || '',
        endTime: endParts[1] || (typeof drNormalizeTime === 'function'
            ? drNormalizeTime(endTimeEl ? endTimeEl.value : '', bh.closing || '22:00')
            : '22:00')
    };
}

function cashUpZReportDatesSelectAll() {
    if (cashUpZReportManualPicker) {
        cashUpZReportManualPicker.exitManual();
    }
    document.querySelectorAll('.cashup_zreport_date_cb').forEach(function (el) { el.checked = true; });
    applyCashUpZReportSelectedDates();
}

function cashUpZReportDatesClear() {
    if (cashUpZReportDatesIsManualMode() && cashUpZReportManualPicker) {
        cashUpZReportManualPicker.exitManual();
    }
    document.querySelectorAll('.cashup_zreport_date_cb').forEach(function (el) { el.checked = false; });
    applyCashUpZReportSelectedDates();
}

function applyCashUpZReportSelectedDates() {
    const dates = Array.from(document.querySelectorAll('#cashUpModal .cashup_zreport_date_cb:checked, #homeCashUpForm .cashup_zreport_date_cb:checked'))
        .map(function (el) { return el.value; })
        .filter(Boolean)
        .sort();
    if (dates.length && cashUpZReportManualPicker) {
        cashUpZReportManualPicker.exitManual();
    }
    const hint = document.getElementById('cashup_zreport_selection_hint');
    if (!dates.length) {
        if (hint && !cashUpZReportDatesIsManualMode()) {
            hint.textContent = 'Select at least one business day, or choose Manual.';
            hint.classList.add('text-amber-700');
        }
        if (!cashUpZReportDatesIsManualMode()) {
            ['cashUpStartDate', 'cashUpStartTime', 'cashUpEndDate', 'cashUpEndTime'].forEach(function (id) {
                const el = document.getElementById(id);
                if (el) {
                    el.value = '';
                }
            });
        }
        return;
    }
    if (hint) {
        hint.classList.remove('text-amber-700');
        hint.textContent = dates.length === 1
            ? 'Z-Report for this business day.'
            : ('Z-Report spans ' + dates.length + ' days: ' + dates[0] + ' through ' + dates[dates.length - 1] + '.');
    }
    const first = drStoreBusinessDayBounds(dates[0]);
    const last = drStoreBusinessDayBounds(dates[dates.length - 1]);
    if (!first || !last) {
        return;
    }
    const map = {
        cashUpStartDate: first.startDate,
        cashUpStartTime: first.startTime,
        cashUpEndDate: last.endDate,
        cashUpEndTime: last.endTime
    };
    Object.keys(map).forEach(function (id) {
        const el = document.getElementById(id);
        if (el) {
            el.value = map[id];
        }
    });
    if (typeof drSyncCashUpEndDateFromRange === 'function') {
        drSyncCashUpEndDateFromRange('cashUpStartDate', 'cashUpEndDate', 'cashUpStartTime', 'cashUpEndTime');
    }
    if (typeof refreshCashierCashupStaffOptions === 'function') {
        refreshCashierCashupStaffOptions();
    }
}

function resetCashUpZReportDatePickerToDefault() {
    const defaultDate = typeof cashUpDefaultReportDate === 'string' ? cashUpDefaultReportDate : '';
    if (cashUpZReportManualPicker) {
        cashUpZReportManualPicker.exitManual();
    }
    document.querySelectorAll('#cashUpModal .cashup_zreport_date_cb, #homeCashUpForm .cashup_zreport_date_cb').forEach(function (el) {
        el.checked = defaultDate !== '' && el.value === defaultDate;
    });
    applyCashUpZReportSelectedDates();
}
</script>