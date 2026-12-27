<?php
declare(strict_types=1);
/** Emits JS helper factory; requires date_range_time_script.php on the page. */
?>
<script>
function cashUpInitManualRangePicker(spec) {
    const stateKey = spec.stateKey;
    const listWrapId = spec.listWrapId;
    const manualPanelId = spec.manualPanelId;
    const checkboxSelector = spec.checkboxSelector;
    const startDateId = spec.startDateId;
    const endDateId = spec.endDateId;
    const startTimeId = spec.startTimeId;
    const endTimeId = spec.endTimeId;
    const hintId = spec.hintId;
    const hintManualText = spec.hintManualText || 'Custom date & time range. Daily Report day totals use datetime matching when no business days are selected.';
    const onSync = typeof spec.onSync === 'function' ? spec.onSync : function () {};

    if (!window.cashUpManualPickerState) {
        window.cashUpManualPickerState = {};
    }

    function isManual() {
        return !!window.cashUpManualPickerState[stateKey];
    }

    function setManual(flag) {
        window.cashUpManualPickerState[stateKey] = !!flag;
    }

    function listWrap() {
        return document.getElementById(listWrapId);
    }

    function manualPanel() {
        return document.getElementById(manualPanelId);
    }

    function syncRangeFromInputs() {
        if (typeof drSyncCashUpEndDateFromRange === 'function') {
            drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId);
        }
        onSync();
    }

    function showListUi() {
        const lw = listWrap();
        const mp = manualPanel();
        if (lw) lw.classList.remove('hidden');
        if (mp) mp.classList.add('hidden');
    }

    function showManualUi() {
        const lw = listWrap();
        const mp = manualPanel();
        if (lw) lw.classList.add('hidden');
        if (mp) mp.classList.remove('hidden');
    }

    function exitManual() {
        setManual(false);
        showListUi();
    }

    function enterManual() {
        setManual(true);
        document.querySelectorAll(checkboxSelector).forEach(function (el) {
            el.checked = false;
        });
        showManualUi();
        if (typeof drApplyCashUpDateInputMax === 'function') {
            drApplyCashUpDateInputMax(startDateId, endDateId);
        }
        const startDateEl = document.getElementById(startDateId);
        const defaultBd = typeof cashUpDefaultReportDate === 'string' ? cashUpDefaultReportDate : '';
        if (startDateEl && !startDateEl.value && defaultBd && typeof drApplyCashUpStoreBusinessDayRange === 'function') {
            drApplyCashUpStoreBusinessDayRange(startDateId, endDateId, startTimeId, endTimeId, defaultBd);
        }
        const hint = hintId ? document.getElementById(hintId) : null;
        if (hint) {
            hint.classList.remove('text-amber-700');
            hint.textContent = hintManualText;
        }
        syncRangeFromInputs();
    }

    function wireManualFields() {
        [startDateId, endDateId, startTimeId, endTimeId].forEach(function (id) {
            const el = document.getElementById(id);
            if (!el || el.dataset.cashupManualWired === '1') {
                return;
            }
            el.dataset.cashupManualWired = '1';
            el.addEventListener('change', function () {
                if (isManual()) {
                    syncRangeFromInputs();
                }
            });
        });
    }

    wireManualFields();

    return {
        isManual: isManual,
        enterManual: enterManual,
        exitManual: exitManual,
        syncRangeFromInputs: syncRangeFromInputs,
        hasValidRange: function () {
            if (typeof drSyncCashUpEndDateFromRange === 'function') {
                drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId);
            }
            const range = typeof drReadCombinedRange === 'function'
                ? drReadCombinedRange(startDateId, endDateId, startTimeId, endTimeId)
                : { start: '', end: '' };
            const startParts = (range.start || '').split('T');
            const endParts = (range.end || '').split('T');
            return !!(startParts[0] && endParts[0]);
        }
    };
}
</script>