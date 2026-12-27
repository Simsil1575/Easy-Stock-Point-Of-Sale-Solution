<?php
declare(strict_types=1);

require_once __DIR__ . '/../business_day_helper.php';
$dateRangeBusinessHours = bdLoadBusinessHoursContext();
$dateRangeBusinessDate = bdDefaultSelectedDate(
    $dateRangeBusinessHours['closing_time'],
    $dateRangeBusinessHours['is_after_midnight'],
    $dateRangeBusinessHours['opening_time']
);
$dateRangeCashUpStartDate = !empty($dateRangeBusinessHours['is_after_midnight'])
    ? bdYesterdayYmd()
    : bdTodayYmd();
$dateRangeCashUpEndDate = bdTodayYmd();
$timeInputsUseBusinessHours = 1;
try {
    $dateRangePosDb = new PDO('sqlite:' . dirname(__DIR__) . '/pos.db');
    $dateRangePosDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    try {
        $dateRangePosDb->exec(
            'ALTER TABLE product_settings ADD COLUMN time_inputs_use_business_hours BOOLEAN NOT NULL DEFAULT 1'
        );
    } catch (Throwable $e) {
        // column exists
    }
    $tiRow = $dateRangePosDb->query(
        'SELECT time_inputs_use_business_hours FROM product_settings LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if ($tiRow && array_key_exists('time_inputs_use_business_hours', $tiRow)) {
        $timeInputsUseBusinessHours = (int) $tiRow['time_inputs_use_business_hours'];
    }
} catch (Throwable $e) {
    $timeInputsUseBusinessHours = 1;
}
?>
<script>
window.BUSINESS_HOURS = <?= json_encode([
    'opening' => $dateRangeBusinessHours['opening_time'],
    'closing' => $dateRangeBusinessHours['closing_time'],
    'businessDate' => $dateRangeBusinessDate,
    'isOvernight' => !empty($dateRangeBusinessHours['is_after_midnight']),
    'cashUpStartDate' => $dateRangeCashUpStartDate,
    'cashUpEndDate' => $dateRangeCashUpEndDate,
], JSON_UNESCAPED_UNICODE) ?>;
window.DISPLAY_SETTINGS = window.DISPLAY_SETTINGS || {};
window.DISPLAY_SETTINGS.timeInputsUseBusinessHours = <?= (int) $timeInputsUseBusinessHours ?>;

function drTimeInputsUseBusinessHours() {
    const ds = window.DISPLAY_SETTINGS || {};
    const v = ds.timeInputsUseBusinessHours;
    if (v === 0 || v === false || v === '0') {
        return false;
    }
    if (v === undefined || v === null) {
        return true;
    }
    return v === 1 || v === true || v === '1';
}

/** Apply opening (start) or closing (end) from Business Settings on one side of a range. */
function drApplyBusinessHoursToRangeSide(which, opts) {
    const startDateId = opts.startDateId;
    const endDateId = opts.endDateId;
    const startTimeId = opts.startTimeId;
    const endTimeId = opts.endTimeId;
    const bh = window.BUSINESS_HOURS || {};
    const opening = drNormalizeTime(bh.opening, '08:00');
    const closing = drNormalizeTime(bh.closing, '22:00');
    const isOvernight = !!bh.isOvernight;

    if (which === 'start') {
        const timeEl = startTimeId ? document.getElementById(startTimeId) : null;
        if (timeEl) {
            timeEl.value = opening;
        }
        return true;
    }

    const endDateEl = endDateId ? document.getElementById(endDateId) : null;
    const startDateEl = startDateId ? document.getElementById(startDateId) : null;
    const timeEl = endTimeId ? document.getElementById(endTimeId) : null;
    const endLabel = (endDateEl && endDateEl.value.trim())
        ? endDateEl.value.trim()
        : ((startDateEl && startDateEl.value.trim()) ? startDateEl.value.trim() : '');

    if (!isOvernight) {
        if (timeEl) {
            timeEl.value = closing;
        }
    } else if (endLabel) {
        const nextDay = drFormatDate((function () {
            const d = drParseDateString(endLabel);
            d.setDate(d.getDate() + 1);
            return d;
        })());
        if (endDateEl) {
            endDateEl.value = nextDay;
        }
        if (timeEl) {
            timeEl.value = drBusinessClosingTimeForInputs(closing);
        }
    } else if (timeEl) {
        timeEl.value = drBusinessClosingTimeForInputs(closing);
    }

    if (startDateId && endDateId && startTimeId && endTimeId) {
        drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId);
    }
    return true;
}

function drParseDateString(dateStr) {
    const parts = (dateStr || '').split('-');
    if (parts.length !== 3) {
        return new Date();
    }
    return new Date(parseInt(parts[0], 10), parseInt(parts[1], 10) - 1, parseInt(parts[2], 10));
}

function drBusinessDateString() {
    return window.BUSINESS_HOURS.businessDate || drFormatDate(new Date());
}

/** Calendar today (local), not UTC ISO. */
function drCalendarTodayString() {
    return drFormatDate(new Date());
}

/** Local wall-clock time HH:mm (not UTC). */
function drLocalTimeNowString() {
    const now = new Date();
    return String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
}

/** Current local date and time for datetime inputs. */
function drLocalDateTimeNow() {
    return {
        date: drCalendarTodayString(),
        time: drLocalTimeNowString(),
    };
}

/** Start date for cash-up / Z-report: previous day when closing crosses midnight. */
function drDefaultCashUpStartDate() {
    if (window.BUSINESS_HOURS && window.BUSINESS_HOURS.cashUpStartDate) {
        return window.BUSINESS_HOURS.cashUpStartDate;
    }
    if (window.BUSINESS_HOURS && window.BUSINESS_HOURS.isOvernight) {
        const d = new Date();
        d.setDate(d.getDate() - 1);
        return drFormatDate(d);
    }
    return drCalendarTodayString();
}

function drDefaultCashUpEndDate() {
    if (window.BUSINESS_HOURS && window.BUSINESS_HOURS.cashUpEndDate) {
        return window.BUSINESS_HOURS.cashUpEndDate;
    }
    return drCalendarTodayString();
}

/** Latest allowed cash-up end date: next calendar day when the store closes after midnight. */
function drCashUpEndDateMaxString() {
    const bh = window.BUSINESS_HOURS || {};
    if (bh.isOvernight) {
        const d = new Date();
        d.setDate(d.getDate() + 1);
        return drFormatDate(d);
    }
    return drCalendarTodayString();
}

function drApplyCashUpDateInputMax(startDateId, endDateId) {
    const bh = window.BUSINESS_HOURS || {};
    const maxEnd = drCashUpEndDateMaxString();
    const maxStart = bh.isOvernight ? maxEnd : drCalendarTodayString();
    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    if (endDateEl) {
        endDateEl.max = maxEnd;
    }
    if (startDateEl) {
        startDateEl.max = maxStart;
    }
}

/** Closing time as shown on date/time inputs (matches Business Settings, e.g. 02:00). */
function drBusinessClosingTimeForInputs(closingHm) {
    return drNormalizeTime(closingHm, '22:00');
}

/** Start/end date+time for one store business day (used by cash-up date pickers). */
function drStoreBusinessDayBounds(businessDate) {
    const bh = window.BUSINESS_HOURS || {};
    const labelDate = (businessDate || '').trim();
    if (!labelDate) {
        return null;
    }
    const closing = drNormalizeTime(bh.closing, '22:00');
    const opening = drNormalizeTime(bh.opening, '08:00');
    if (!bh.isOvernight) {
        return {
            startDate: labelDate,
            startTime: opening,
            endDate: labelDate,
            endTime: closing
        };
    }
    const d = drParseDateString(labelDate);
    d.setDate(d.getDate() + 1);
    const nextDay = drFormatDate(d);
    const endHm = drBusinessClosingTimeForInputs(closing);
    return {
        startDate: labelDate,
        startTime: opening,
        endDate: nextDay,
        endTime: endHm
    };
}

/** Matches bdOvernightMorningRolloverApplies() in business_day_helper.php */
function drOvernightMorningRolloverApplies(opening, closing) {
    opening = drNormalizeTime(opening, '08:00');
    closing = drNormalizeTime(closing, '02:00');
    const openHour = parseInt(opening.split(':')[0], 10);
    return openHour < 12 && closing < opening;
}

/** Same window as Daily Reports / bdCashupDatetimeRangeForDate (PHP). */
function drApplyCashUpStoreBusinessDayRange(startDateId, endDateId, startTimeId, endTimeId, businessDate) {
    const bh = window.BUSINESS_HOURS || {};
    const labelDate = (businessDate || bh.businessDate || drBusinessDateString()).trim();
    if (!labelDate) {
        return false;
    }

    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    const startTimeEl = document.getElementById(startTimeId);
    const endTimeEl = document.getElementById(endTimeId);
    const closing = drNormalizeTime(bh.closing, '22:00');
    const opening = drNormalizeTime(bh.opening, '08:00');
    const isOvernight = !!bh.isOvernight;

    if (!isOvernight) {
        if (startDateEl) {
            startDateEl.value = labelDate;
        }
        if (endDateEl) {
            endDateEl.value = labelDate;
        }
        if (startTimeEl) {
            startTimeEl.value = opening;
        }
        if (endTimeEl) {
            endTimeEl.value = closing;
        }
    } else {
        const nextDay = drFormatDate((function () {
            const d = drParseDateString(labelDate);
            d.setDate(d.getDate() + 1);
            return d;
        })());
        const endHm = drBusinessClosingTimeForInputs(closing);
        if (startDateEl) {
            startDateEl.value = labelDate;
        }
        if (endDateEl) {
            endDateEl.value = nextDay;
        }
        if (startTimeEl) {
            startTimeEl.value = opening;
        }
        if (endTimeEl) {
            endTimeEl.value = endHm;
        }
    }

    if (startDateId && endDateId && startTimeId && endTimeId) {
        drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId);
    }
    return true;
}

function drCashUpRangeMatchesStoreBusinessDay(startDate, startTime, endDate, endTime) {
    const bh = window.BUSINESS_HOURS || {};
    const closing = drNormalizeTime(bh.closing, '22:00');
    const opening = drNormalizeTime(bh.opening, '08:00');
    const isOvernight = !!bh.isOvernight;
    startTime = drNormalizeTime(startTime, '00:00');
    endTime = drNormalizeTime(endTime, '23:59');

    const bounds = {
        start: startDate + ' ' + startTime + ':00',
        end: endDate + ' ' + endTime + ':59'
    };

    const candidates = [startDate, endDate];
    const prevStart = drFormatDate((function () {
        const d = drParseDateString(startDate);
        d.setDate(d.getDate() - 1);
        return d;
    })());
    const prevEnd = drFormatDate((function () {
        const d = drParseDateString(endDate);
        d.setDate(d.getDate() - 1);
        return d;
    })());
    candidates.push(prevStart, prevEnd);

    for (let i = 0; i < candidates.length; i++) {
        const labelDate = candidates[i];
        if (!labelDate) {
            continue;
        }
        let expectedStart;
        let expectedEnd;
        if (!isOvernight) {
            expectedStart = labelDate + ' 00:00:00';
            expectedEnd = labelDate + ' 23:59:59';
        } else {
            const nextDay = drFormatDate((function () {
                const d = drParseDateString(labelDate);
                d.setDate(d.getDate() + 1);
                return d;
            })());
            const endHm = drBusinessClosingTimeForInputs(closing);
            const rangeStartTime = drOvernightMorningRolloverApplies(opening, closing) ? closing : opening;
            expectedStart = labelDate + ' ' + rangeStartTime + ':00';
            expectedEnd = nextDay + ' ' + endHm + ':59';
        }
        if (bounds.start === expectedStart && bounds.end === expectedEnd) {
            return true;
        }
    }
    return false;
}

function drApplyCashUpDateDefaults(startDateId, endDateId, startTimeId, endTimeId) {
    drApplyCashUpDateInputMax(startDateId, endDateId);
    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    if (startDateEl) {
        startDateEl.value = drDefaultCashUpStartDate();
    }
    if (endDateEl) {
        endDateEl.value = drDefaultCashUpEndDate();
    }
    const businessDate = (window.BUSINESS_HOURS && window.BUSINESS_HOURS.businessDate)
        ? window.BUSINESS_HOURS.businessDate
        : drBusinessDateString();
    if (startDateId && endDateId && startTimeId && endTimeId) {
        drApplyCashUpStoreBusinessDayRange(startDateId, endDateId, startTimeId, endTimeId, businessDate);
    }
    if (startTimeId && endTimeId) {
        drApplyBusinessTimes(startTimeId, endTimeId);
    }
    drApplyCashUpDateInputMax(startDateId, endDateId);
}

function drDispatchDateChange(el) {
    if (!el) {
        return;
    }
    el.dispatchEvent(new Event('change', { bubbles: true }));
}

function drFormatDate(date) {
    const y = date.getFullYear();
    const m = String(date.getMonth() + 1).padStart(2, '0');
    const d = String(date.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
}

function drNormalizeTime(value, fallback) {
    const raw = (value || fallback || '00:00').trim();
    if (/^\d{2}:\d{2}$/.test(raw)) {
        return raw;
    }
    if (/^\d{2}:\d{2}:\d{2}$/.test(raw)) {
        return raw.substring(0, 5);
    }
    return fallback || '00:00';
}

function drApplyBusinessTimes(startTimeId, endTimeId) {
    const startEl = document.getElementById(startTimeId);
    const endEl = document.getElementById(endTimeId);
    if (startEl) {
        startEl.value = drNormalizeTime(window.BUSINESS_HOURS.opening, '08:00');
    }
    if (endEl) {
        endEl.value = drNormalizeTime(window.BUSINESS_HOURS.closing, '22:00');
    }
}

/** Opening on range start; business-day end on range end (overnight extends end date). */
function drApplyBusinessTimesForDateRange(startDateId, endDateId, startTimeId, endTimeId) {
    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    const startTimeEl = document.getElementById(startTimeId);
    const endTimeEl = document.getElementById(endTimeId);
    const bh = window.BUSINESS_HOURS || {};
    const opening = drNormalizeTime(bh.opening, '08:00');
    const closing = drNormalizeTime(bh.closing, '22:00');
    const isOvernight = !!bh.isOvernight;

    if (startTimeEl) {
        startTimeEl.value = opening;
    }

    const startDate = startDateEl ? (startDateEl.value || '').trim() : '';
    const endDate = endDateEl ? (endDateEl.value || '').trim() : '';

    if (startDate && endDate && startDate === endDate) {
        drApplyCashUpStoreBusinessDayRange(startDateId, endDateId, startTimeId, endTimeId, startDate);
        return;
    }

    if (!isOvernight) {
        if (endTimeEl) {
            endTimeEl.value = closing;
        }
        return;
    }

    const endLabel = endDate || startDate;
    if (!endLabel) {
        if (endTimeEl) {
            endTimeEl.value = drBusinessClosingTimeForInputs(closing);
        }
        return;
    }

    const nextDay = drFormatDate((function () {
        const d = drParseDateString(endLabel);
        d.setDate(d.getDate() + 1);
        return d;
    })());
    if (endDateEl) {
        endDateEl.value = nextDay;
    }
    if (endTimeEl) {
        endTimeEl.value = drBusinessClosingTimeForInputs(closing);
    }
    if (startDateId && endDateId && startTimeId && endTimeId) {
        drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId);
    }
}

function drApplyFullDayTimes(startTimeId, endTimeId) {
    if (drTimeInputsUseBusinessHours()) {
        drApplyBusinessTimes(startTimeId, endTimeId);
        return;
    }
    const startEl = document.getElementById(startTimeId);
    const endEl = document.getElementById(endTimeId);
    if (startEl) {
        startEl.value = '00:00';
    }
    if (endEl) {
        endEl.value = '23:59';
    }
}

function drSetDateRangeDefaults(startDateId, endDateId, startTimeId, endTimeId, startDate, endDate) {
    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    if (startDateEl) {
        startDateEl.value = startDate;
    }
    if (endDateEl) {
        endDateEl.value = endDate;
    }
    drApplyBusinessTimesForDateRange(startDateId, endDateId, startTimeId, endTimeId);
}

function drToggleMonthlyQuickSelect(useMonthly) {
    var standard = document.getElementById('standardPeriodQuickSelect');
    var monthly = document.getElementById('monthlyPeriodQuickSelect');
    if (standard) {
        standard.classList.toggle('hidden', !!useMonthly);
    }
    if (monthly) {
        monthly.classList.toggle('hidden', !useMonthly);
    }
}

function drSetMonthlyQuickPeriod(period, startDateId, endDateId, startTimeId, endTimeId, clickEvent) {
    var anchor = drParseDateString(drBusinessDateString());
    var startDate;
    var endDate;

    if (period === 'last_month') {
        startDate = new Date(anchor.getFullYear(), anchor.getMonth() - 1, 1);
        endDate = new Date(anchor.getFullYear(), anchor.getMonth(), 0);
    } else {
        startDate = new Date(anchor.getFullYear(), anchor.getMonth(), 1);
        endDate = anchor;
    }

    var startDateEl = document.getElementById(startDateId);
    var endDateEl = document.getElementById(endDateId);
    if (startDateEl) {
        startDateEl.value = drFormatDate(startDate);
        drDispatchDateChange(startDateEl);
    }
    if (endDateEl) {
        endDateEl.value = drFormatDate(endDate);
        drDispatchDateChange(endDateEl);
    }
    drApplyBusinessTimesForDateRange(startDateId, endDateId, startTimeId, endTimeId);

    document.querySelectorAll('.month-period-btn').forEach(function (btn) {
        btn.classList.remove('active');
    });
    var activeBtn = clickEvent && clickEvent.currentTarget
        ? clickEvent.currentTarget
        : (clickEvent && clickEvent.target ? clickEvent.target : null);
    if (activeBtn && activeBtn.classList) {
        activeBtn.classList.add('active');
    }

    var pickEl = document.getElementById('reportPickMonth');
    if (pickEl && endDate) {
        pickEl.value = drFormatDate(endDate).substring(0, 7);
    }
}

function drApplyReportPickMonth(value) {
    if (!value || !/^\d{4}-\d{2}$/.test(value)) {
        return;
    }
    var parts = value.split('-');
    var y = parseInt(parts[0], 10);
    var m = parseInt(parts[1], 10) - 1;
    var startDate = new Date(y, m, 1);
    var endDate = new Date(y, m + 1, 0);

    var startDateEl = document.getElementById('startDate');
    var endDateEl = document.getElementById('endDate');
    if (startDateEl) {
        startDateEl.value = drFormatDate(startDate);
        drDispatchDateChange(startDateEl);
    }
    if (endDateEl) {
        endDateEl.value = drFormatDate(endDate);
        drDispatchDateChange(endDateEl);
    }
    drApplyBusinessTimesForDateRange('startDate', 'endDate', 'startTime', 'endTime');

    document.querySelectorAll('.month-period-btn').forEach(function (btn) {
        btn.classList.remove('active');
    });
}

function drInitMonthlySalesReportPeriod() {
    drToggleMonthlyQuickSelect(true);
    drSetMonthlyQuickPeriod('this_month', 'startDate', 'endDate', 'startTime', 'endTime');
    document.querySelectorAll('.month-period-btn').forEach(function (btn) {
        btn.classList.remove('active');
    });
    var thisMonthBtn = document.querySelector('.month-period-btn[data-month-period="this_month"]');
    if (thisMonthBtn) {
        thisMonthBtn.classList.add('active');
    }
}

function drSetQuickPeriod(period, startDateId, endDateId, startTimeId, endTimeId, clickEvent) {
    const anchor = drParseDateString(drBusinessDateString());
    let startDate;
    let endDate;

    switch (period) {
        case 'today':
            startDate = new Date(anchor.getTime());
            endDate = new Date(anchor.getTime());
            break;
        case 'yesterday':
            startDate = new Date(anchor.getTime());
            startDate.setDate(startDate.getDate() - 1);
            endDate = new Date(startDate.getTime());
            break;
        case 'week':
            startDate = new Date(anchor.getTime());
            startDate.setDate(anchor.getDate() - anchor.getDay());
            endDate = new Date(anchor.getTime());
            break;
        case 'month':
            startDate = new Date(anchor.getFullYear(), anchor.getMonth(), 1);
            endDate = new Date(anchor.getTime());
            break;
        case 'year':
            startDate = new Date(anchor.getFullYear(), 0, 1);
            endDate = new Date(anchor.getTime());
            break;
        default:
            startDate = new Date(anchor.getTime());
            endDate = new Date(anchor.getTime());
    }

    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    if (startDateEl) {
        startDateEl.value = drFormatDate(startDate);
    }
    if (endDateEl) {
        endDateEl.value = drFormatDate(endDate);
    }
    drApplyBusinessTimes(startTimeId, endTimeId);

    if (startDateEl) {
        drDispatchDateChange(startDateEl);
    }
    if (endDateEl && endDateEl !== startDateEl) {
        drDispatchDateChange(endDateEl);
    }

    const quickSelectRoot = document.getElementById('standardPeriodQuickSelect');
    if (quickSelectRoot) {
        quickSelectRoot.querySelectorAll('.period-btn').forEach(function (btn) {
            btn.classList.remove('active');
        });
    }
    const activeBtn = clickEvent && clickEvent.currentTarget
        ? clickEvent.currentTarget
        : (clickEvent && clickEvent.target ? clickEvent.target : null);
    if (activeBtn && activeBtn.classList && activeBtn.classList.contains('period-btn')) {
        activeBtn.classList.add('active');
    }
}

function drCombineDateTime(dateValue, timeValue, isEnd) {
    const date = (dateValue || '').trim();
    const time = drNormalizeTime(timeValue, isEnd ? window.BUSINESS_HOURS.closing : window.BUSINESS_HOURS.opening);
    if (!date) {
        return '';
    }
    return date + 'T' + time;
}

/** Sync end date forward when end time is after midnight but still on or before start (business closing). */
function drSyncCashUpEndDateFromRange(startDateId, endDateId, startTimeId, endTimeId) {
    const range = drReadCombinedRange(startDateId, endDateId, startTimeId, endTimeId);
    const endDateEl = document.getElementById(endDateId);
    const endTimeEl = document.getElementById(endTimeId);
    if (!range.end || !endDateEl) {
        return range;
    }
    const parts = range.end.split('T');
    if (parts[0]) {
        endDateEl.value = parts[0];
    }
    if (endTimeEl && parts[1]) {
        endTimeEl.value = parts[1];
    }
    return range;
}

function drReadCombinedRange(startDateId, endDateId, startTimeId, endTimeId) {
    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    const startTimeEl = document.getElementById(startTimeId);
    const endTimeEl = document.getElementById(endTimeId);

    const startDate = (startDateEl?.value || '').trim();
    let endDate = (endDateEl?.value || '').trim();
    const startTime = drNormalizeTime(startTimeEl?.value, window.BUSINESS_HOURS.opening);
    const endTime = drNormalizeTime(endTimeEl?.value, window.BUSINESS_HOURS.closing);

    if (startDate && endDate && startDate === endDate && endTime <= startTime) {
        const next = drParseDateString(endDate);
        next.setDate(next.getDate() + 1);
        endDate = drFormatDate(next);
    }

    return {
        start: startDate ? (startDate + 'T' + startTime) : '',
        end: endDate ? (endDate + 'T' + endTime) : ''
    };
}

function drBuildCashierShiftTimesUrl(cashier, startDate, endDate, apiUrl) {
    const base = apiUrl || 'get_cashier_shift_times.php';
    let url = base + '?cashier=' + encodeURIComponent(cashier);
    if (startDate) {
        url += '&start_date=' + encodeURIComponent(startDate);
    }
    if (endDate) {
        url += '&end_date=' + encodeURIComponent(endDate);
    }
    return url;
}

function drFetchCashierShiftTimes(cashier, startDate, endDate, apiUrl) {
    if (!cashier) {
        return Promise.resolve(null);
    }
    return fetch(drBuildCashierShiftTimesUrl(cashier, startDate, endDate, apiUrl))
        .then(function (response) { return response.json(); })
        .then(function (data) {
            if (data.error || !data.has_shift_data) {
                return null;
            }
            return {
                start_time: data.start_time,
                end_time: data.end_time,
                start_date: data.start_date,
                end_date: data.end_date
            };
        })
        .catch(function () { return null; });
}

function drApplyCashierShiftTimes(cashier, startDateId, endDateId, startTimeId, endTimeId, apiUrl) {
    if (!cashier) {
        drApplyBusinessTimes(startTimeId, endTimeId);
        return Promise.resolve(false);
    }
    const startDateEl = document.getElementById(startDateId);
    const endDateEl = document.getElementById(endDateId);
    const startDate = startDateEl ? startDateEl.value : '';
    const endDate = endDateEl ? endDateEl.value : startDate;
    return drFetchCashierShiftTimes(cashier, startDate, endDate, apiUrl).then(function (shift) {
        const startTimeEl = document.getElementById(startTimeId);
        const endTimeEl = document.getElementById(endTimeId);
        if (!shift) {
            drApplyBusinessTimes(startTimeId, endTimeId);
            return false;
        }
        if (shift.start_time) {
            if (startTimeEl) {
                startTimeEl.value = shift.start_time;
            }
        } else if (startTimeEl) {
            startTimeEl.value = drNormalizeTime(window.BUSINESS_HOURS.opening, '08:00');
        }
        if (shift.end_time) {
            if (endTimeEl) {
                endTimeEl.value = shift.end_time;
            }
        } else if (endTimeEl) {
            endTimeEl.value = drNormalizeTime(window.BUSINESS_HOURS.closing, '22:00');
        }
        return true;
    });
}

function drFetchLastCashupPeriodEnd(cashier, apiUrl) {
    if (!cashier) {
        return Promise.resolve(null);
    }
    const base = apiUrl || 'get_last_cashup_time.php';
    return fetch(base + '?cashier=' + encodeURIComponent(cashier))
        .then(function (response) { return response.json(); })
        .then(function (data) {
            if (data.error || !data.has_data) {
                return null;
            }
            return {
                end_date: data.end_date,
                end_time: data.end_time
            };
        })
        .catch(function () { return null; });
}

/**
 * Set start or end time from earliest (first), latest (last) sale, or last cash-up end (start only).
 * @param {'start'|'end'} which
 * @param {'earliest'|'latest'|'last_cashup'} when
 */
function drApplySaleTimeToRange(which, when, opts) {
    const cashierSelectId = opts.cashierSelectId;
    const startDateId = opts.startDateId;
    const endDateId = opts.endDateId;
    const startTimeId = opts.startTimeId;
    const endTimeId = opts.endTimeId;
    const apiUrl = opts.apiUrl;
    const onError = typeof opts.onError === 'function' ? opts.onError : function (msg) {
        if (typeof window.alert === 'function') {
            window.alert(msg);
        }
    };

    let cashier = opts.fixedCashier || '';
    if (cashierSelectId) {
        const sel = document.getElementById(cashierSelectId);
        cashier = sel ? sel.value : '';
    }
    if (!cashier) {
        onError('Select a staff member first.');
        return Promise.resolve(false);
    }

    const dateId = which === 'start' ? startDateId : endDateId;
    const dateEl = document.getElementById(dateId);
    const dateVal = dateEl ? (dateEl.value || '').trim() : '';

    const timeId = which === 'start' ? startTimeId : endTimeId;
    const timeEl = document.getElementById(timeId);

    if (when === 'last_cashup') {
        if (which !== 'start') {
            onError('Last cash-up applies to starting time only.');
            return Promise.resolve(false);
        }
        const lastCashupUrl = opts.lastCashupApiUrl || 'get_last_cashup_time.php';
        return drFetchLastCashupPeriodEnd(cashier, lastCashupUrl).then(function (period) {
            if (!period) {
                if (opts.fallbackBusinessTimes) {
                    if (dateEl && dateVal) {
                        /* keep date */
                    }
                    if (timeEl) {
                        timeEl.value = drNormalizeTime(window.BUSINESS_HOURS.opening, '08:00');
                    }
                    return true;
                }
                onError('No previous cash-up found for this staff filter.');
                return false;
            }
            const startDateEl = document.getElementById(startDateId);
            if (startDateEl && period.end_date) {
                startDateEl.value = period.end_date;
            }
            if (timeEl && period.end_time) {
                timeEl.value = drNormalizeTime(period.end_time, period.end_time);
            }
            return true;
        });
    }

    if (!dateVal) {
        onError('Select a ' + (which === 'start' ? 'starting' : 'ending') + ' date first.');
        return Promise.resolve(false);
    }

    if (drTimeInputsUseBusinessHours()) {
        const useBusiness = (which === 'start' && when === 'earliest')
            || (which === 'end' && when === 'latest');
        if (useBusiness) {
            drApplyBusinessHoursToRangeSide(which, {
                startDateId: startDateId,
                endDateId: endDateId,
                startTimeId: startTimeId,
                endTimeId: endTimeId
            });
            return Promise.resolve(true);
        }
    }

    return drFetchCashierShiftTimes(cashier, dateVal, dateVal, apiUrl).then(function (shift) {
        if (!shift) {
            if (opts.fallbackBusinessTimes && timeEl) {
                timeEl.value = drNormalizeTime(
                    which === 'start' ? window.BUSINESS_HOURS.opening : window.BUSINESS_HOURS.closing,
                    which === 'start' ? '08:00' : '22:00'
                );
                return true;
            }
            onError('No sales found for that date' + (cashier !== 'all' ? ' and staff member.' : '.'));
            return false;
        }
        const time = when === 'earliest' ? shift.start_time : shift.end_time;
        const saleDate = when === 'earliest' ? shift.start_date : shift.end_date;
        if (!time) {
            if (opts.fallbackBusinessTimes && timeEl) {
                timeEl.value = drNormalizeTime(
                    which === 'start' ? window.BUSINESS_HOURS.opening : window.BUSINESS_HOURS.closing,
                    which === 'start' ? '08:00' : '22:00'
                );
                return true;
            }
            onError(when === 'earliest' ? 'No earliest sale found for that date.' : 'No latest sale found for that date.');
            return false;
        }
        if (saleDate && dateEl) {
            dateEl.value = saleDate;
        }
        if (timeEl) {
            timeEl.value = drNormalizeTime(time, time);
        }
        return true;
    });
}

/** Auto-fill start/end times using per-side modes (default start=earliest, end=latest). */
function drWirePerSideSaleTimeAutoFill(opts) {
    const modes = opts.modes || { start: 'earliest', end: 'latest' };
    if (!modes.start) {
        modes.start = 'earliest';
    }
    if (!modes.end) {
        modes.end = 'latest';
    }

    const applyBoth = function (silent) {
        if (typeof opts.syncButtonActiveStates === 'function') {
            opts.syncButtonActiveStates();
        }
        if (modes.start === 'business_day' && modes.end === 'business_day') {
            const startDateEl = opts.startDateId ? document.getElementById(opts.startDateId) : null;
            const businessDate = (startDateEl && startDateEl.value)
                ? startDateEl.value
                : ((window.BUSINESS_HOURS && window.BUSINESS_HOURS.businessDate) || drBusinessDateString());
            drApplyCashUpStoreBusinessDayRange(
                opts.startDateId,
                opts.endDateId,
                opts.startTimeId,
                opts.endTimeId,
                businessDate
            );
            return Promise.resolve();
        }
        const onError = silent
            ? function () {}
            : (typeof opts.onError === 'function' ? opts.onError : function () {});
        const baseOpts = Object.assign({}, opts, {
            onError: onError,
            fallbackBusinessTimes: !!silent
        });
        return Promise.all([
            drApplySaleTimeToRange('start', modes.start, baseOpts),
            drApplySaleTimeToRange('end', modes.end, baseOpts)
        ]).then(function () {
            if (opts.startDateId && opts.endDateId && opts.startTimeId && opts.endTimeId) {
                drSyncCashUpEndDateFromRange(opts.startDateId, opts.endDateId, opts.startTimeId, opts.endTimeId);
            }
        });
    };

    const apply = function () {
        return applyBoth(true);
    };

    const notifyRangeChange = function () {
        if (typeof opts.onRangeChange === 'function') {
            opts.onRangeChange();
        }
    };

    const syncOvernightEndDate = function () {
        if (opts.startDateId && opts.endDateId && opts.startTimeId && opts.endTimeId) {
            drSyncCashUpEndDateFromRange(opts.startDateId, opts.endDateId, opts.startTimeId, opts.endTimeId);
        }
        notifyRangeChange();
    };

    const leaveBusinessDayMode = function () {
        if (modes.start === 'business_day' || modes.end === 'business_day') {
            modes.start = 'manual';
            modes.end = 'manual';
            if (typeof opts.syncButtonActiveStates === 'function') {
                opts.syncButtonActiveStates();
            }
        }
    };

    const onStartFieldChange = function () {
        if (modes.start === 'business_day' && modes.end === 'business_day') {
            apply().then(function () {
                notifyRangeChange();
            });
            return;
        }
        leaveBusinessDayMode();
        syncOvernightEndDate();
    };

    const onEndFieldChange = function () {
        leaveBusinessDayMode();
        syncOvernightEndDate();
    };

    function wireOnce(el, eventName, handler) {
        const fn = typeof handler === 'function' ? handler : apply;
        if (!el || el.dataset.drPerSideSaleWired === '1') {
            return;
        }
        el.dataset.drPerSideSaleWired = '1';
        el.addEventListener(eventName, fn);
    }

    if (opts.cashierSelectId) {
        wireOnce(document.getElementById(opts.cashierSelectId), 'change', function () {
            if (modes.start === 'business_day' && modes.end === 'business_day') {
                apply().then(function () {
                    notifyRangeChange();
                });
                return;
            }
            applyBoth(true).then(function () {
                notifyRangeChange();
            });
        });
    }

    wireOnce(document.getElementById(opts.startDateId), 'change', onStartFieldChange);
    wireOnce(document.getElementById(opts.endDateId), 'change', onEndFieldChange);
    wireOnce(document.getElementById(opts.startTimeId), 'change', onStartFieldChange);
    wireOnce(document.getElementById(opts.endTimeId), 'change', onEndFieldChange);

    apply.resetModes = function () {
        modes.start = 'business_day';
        modes.end = 'business_day';
    };
    apply.modes = modes;
    apply.applyBoth = applyBoth;

    return apply;
}

function drWireCashierShiftTimeAutoFill(opts) {
    const apply = function () {
        let cashier = opts.fixedCashier || '';
        if (opts.cashierSelectId) {
            const sel = document.getElementById(opts.cashierSelectId);
            cashier = sel ? sel.value : '';
        }
        return drApplyCashierShiftTimes(
            cashier,
            opts.startDateId,
            opts.endDateId,
            opts.startTimeId,
            opts.endTimeId,
            opts.apiUrl
        );
    };

    function wireOnce(el, eventName) {
        if (!el || el.dataset.drShiftWired === '1') {
            return;
        }
        el.dataset.drShiftWired = '1';
        el.addEventListener(eventName, apply);
    }

    if (opts.cashierSelectId) {
        wireOnce(document.getElementById(opts.cashierSelectId), 'change');
    }

    [opts.startDateId, opts.endDateId].forEach(function (dateId) {
        wireOnce(document.getElementById(dateId), 'change');
    });

    return apply;
}
</script>
