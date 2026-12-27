<?php
declare(strict_types=1);
/** Included in pages that already load date_range_time_script.php (drStoreBusinessDayBounds). Requires $cashUpDefaultReportDate. */
require_once __DIR__ . '/cashup_manual_range_script.php';
$jsDefaultReportDate = isset($cashUpDefaultReportDate) ? (string) $cashUpDefaultReportDate : '';
?>
<script>
const cashUpDefaultReportDate = <?= json_encode($jsDefaultReportDate, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

let cashUpStoreManualPicker = null;
if (document.getElementById('cashup_manual_range_panel')) {
    cashUpStoreManualPicker = cashUpInitManualRangePicker({
        stateKey: 'store',
        listWrapId: 'cashup_report_date_list_wrap',
        manualPanelId: 'cashup_manual_range_panel',
        checkboxSelector: '#cashUpModal .cashup_report_date_cb',
        startDateId: 'cashup_start_date',
        endDateId: 'cashup_end_date',
        startTimeId: 'cashup_start_time',
        endTimeId: 'cashup_end_time',
        hintId: 'cashup_report_selection_hint',
        onSync: function () {
            if (typeof updateCashUpRangeWarning === 'function') {
                updateCashUpRangeWarning();
            }
        }
    });
}

function cashUpReportDatesIsManualMode() {
    return cashUpStoreManualPicker && cashUpStoreManualPicker.isManual();
}

function cashUpReportDatesEnterManual() {
    if (cashUpStoreManualPicker) {
        cashUpStoreManualPicker.enterManual();
    }
}

function cashUpStorePickerStep1Ready() {
    if (cashUpReportDatesIsManualMode()) {
        return cashUpStoreManualPicker && cashUpStoreManualPicker.hasValidRange();
    }
    return getCashUpSelectedReportDates().length > 0;
}

function getCashUpStoreResolvedRange() {
    if (typeof drSyncCashUpEndDateFromRange === 'function') {
        drSyncCashUpEndDateFromRange('cashup_start_date', 'cashup_end_date', 'cashup_start_time', 'cashup_end_time');
    }
    const bh = window.BUSINESS_HOURS || {};
    const range = typeof drReadCombinedRange === 'function'
        ? drReadCombinedRange('cashup_start_date', 'cashup_end_date', 'cashup_start_time', 'cashup_end_time')
        : { start: '', end: '' };
    const startParts = (range.start || '').split('T');
    const endParts = (range.end || '').split('T');
    return {
        startDate: startParts[0] || '',
        startTime: startParts[1] || drNormalizeTime(document.getElementById('cashup_start_time')?.value, bh.opening),
        endDate: endParts[0] || '',
        endTime: endParts[1] || drNormalizeTime(document.getElementById('cashup_end_time')?.value, bh.closing)
    };
}

function getCashUpSelectedReportDates() {
    if (cashUpReportDatesIsManualMode()) {
        return [];
    }
    return Array.from(document.querySelectorAll('#cashUpModal .cashup_report_date_cb:checked'))
        .map(function (el) { return el.value; })
        .filter(Boolean)
        .sort();
}

function cashUpReportDatesSelectAll() {
    if (cashUpStoreManualPicker) {
        cashUpStoreManualPicker.exitManual();
    }
    document.querySelectorAll('#cashUpModal .cashup_report_date_cb').forEach(function (el) {
        el.checked = true;
    });
    applyCashUpSelectedReportDates();
}

function cashUpReportDatesClear() {
    if (cashUpReportDatesIsManualMode()) {
        if (cashUpStoreManualPicker) {
            cashUpStoreManualPicker.exitManual();
        }
    }
    document.querySelectorAll('#cashUpModal .cashup_report_date_cb').forEach(function (el) {
        el.checked = false;
    });
    applyCashUpSelectedReportDates();
}

function applyCashUpSelectedReportDates() {
    const dates = Array.from(document.querySelectorAll('#cashUpModal .cashup_report_date_cb:checked'))
        .map(function (el) { return el.value; })
        .filter(Boolean)
        .sort();
    if (dates.length && cashUpStoreManualPicker) {
        cashUpStoreManualPicker.exitManual();
    }
    const hint = document.getElementById('cashup_report_selection_hint');
    if (!dates.length) {
        if (hint && !cashUpReportDatesIsManualMode()) {
            hint.textContent = 'Select at least one business day, or choose Manual.';
            hint.classList.add('text-amber-700');
        }
        if (typeof updateCashUpRangeWarning === 'function') {
            updateCashUpRangeWarning();
        }
        return;
    }
    if (hint) {
        hint.classList.remove('text-amber-700');
        hint.textContent = dates.length === 1
            ? 'Totals use the same business-day window as Daily Reports for this date.'
            : ('Selected ' + dates.length + ' days: ' + dates[0] + ' through ' + dates[dates.length - 1] + ' (combined period).');
    }
    const first = drStoreBusinessDayBounds(dates[0]);
    const last = drStoreBusinessDayBounds(dates[dates.length - 1]);
    if (!first || !last) {
        if (typeof updateCashUpRangeWarning === 'function') {
            updateCashUpRangeWarning();
        }
        return;
    }
    const startDateEl = document.getElementById('cashup_start_date');
    const endDateEl = document.getElementById('cashup_end_date');
    const startTimeEl = document.getElementById('cashup_start_time');
    const endTimeEl = document.getElementById('cashup_end_time');
    if (startDateEl) startDateEl.value = first.startDate;
    if (startTimeEl) startTimeEl.value = first.startTime;
    if (endDateEl) endDateEl.value = last.endDate;
    if (endTimeEl) endTimeEl.value = last.endTime;
    if (typeof drSyncCashUpEndDateFromRange === 'function') {
        drSyncCashUpEndDateFromRange('cashup_start_date', 'cashup_end_date', 'cashup_start_time', 'cashup_end_time');
    }
    if (typeof updateCashUpRangeWarning === 'function') {
        updateCashUpRangeWarning();
    }
}

function resetCashUpReportDatePickerToDefault() {
    const defaultDate = typeof cashUpDefaultReportDate === 'string' ? cashUpDefaultReportDate : '';
    if (cashUpStoreManualPicker) {
        cashUpStoreManualPicker.exitManual();
    }
    document.querySelectorAll('#cashUpModal .cashup_report_date_cb').forEach(function (el) {
        el.checked = defaultDate !== '' && el.value === defaultDate;
    });
    applyCashUpSelectedReportDates();
}
</script>