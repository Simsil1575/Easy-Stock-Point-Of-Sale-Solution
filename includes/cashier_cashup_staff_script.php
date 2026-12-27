/**
 * Cashier cash-up staff scope (All Staff + self only). Report cashiers from Daily Report data per selected business days.
 */
function getCashierCashupStaffSelection() {
    const el = document.getElementById('cashierCashupStaff');
    const cashierId = (el && el.value) ? String(el.value) : 'all';
    const isStoreWide = cashierId === 'all';
    let staffLabel = 'All Staff';
    if (el && el.selectedOptions && el.selectedOptions[0]) {
        staffLabel = el.selectedOptions[0].text;
    }
    return {
        cashierId: cashierId,
        staffLabel: staffLabel,
        isStoreWide: isStoreWide,
        isIndividualCashout: !isStoreWide
    };
}

function resetCashierCashupStaffSelect() {
    const el = document.getElementById('cashierCashupStaff');
    if (!el) return;
    el.value = 'all';
    const activityHint = document.getElementById('cashierCashupStaffActivityHint');
    if (activityHint) {
        activityHint.textContent = '';
        activityHint.classList.add('hidden');
    }
}

function buildCashierCashupApiBody(base, staffScope) {
    const scope = staffScope || getCashierCashupStaffSelection();
    const body = Object.assign({}, base, {
        cashier_id: scope.cashierId,
        include_expected_amounts: true
    });
    if (scope.isStoreWide) {
        body.store_wide_cashup = true;
    }
    const reportDates = typeof getCashUpZReportSelectedDates === 'function'
        ? getCashUpZReportSelectedDates()
        : [];
    if (reportDates.length) {
        body.report_business_dates = reportDates;
    }
    return body;
}

function cashupReportCashiersApiUrl() {
    if (window.location && window.location.pathname && window.location.pathname.indexOf('/hubbly/') !== -1) {
        return '../get_cashup_report_cashiers.php';
    }
    return 'get_cashup_report_cashiers.php';
}

function rebuildCashierCashupStaffSelect(reportCashiers, selfUsername, selfHasActivity) {
    const el = document.getElementById('cashierCashupStaff');
    if (!el) return;
    const sessionUser = (el.getAttribute('data-session-user') || selfUsername || '').trim();
    const previous = el.value || 'all';
    const def = el.getAttribute('data-default-value') || sessionUser || 'all';

    el.innerHTML = '';
    const allOpt = document.createElement('option');
    allOpt.value = 'all';
    allOpt.textContent = 'All Staff';
    el.appendChild(allOpt);

    if (sessionUser !== '') {
        const selfOpt = document.createElement('option');
        selfOpt.value = sessionUser;
        selfOpt.textContent = sessionUser;
        if (!selfHasActivity && Array.isArray(reportCashiers) && reportCashiers.length > 0) {
            selfOpt.textContent = sessionUser + ' (no activity on selected days)';
        }
        el.appendChild(selfOpt);
    }

    if (previous === 'all' || (sessionUser !== '' && previous === sessionUser)) {
        el.value = previous;
    } else {
        el.value = def === 'all' || def === sessionUser ? def : 'all';
    }

    const activityHint = document.getElementById('cashierCashupStaffActivityHint');
    if (activityHint) {
        if (Array.isArray(reportCashiers) && reportCashiers.length > 0) {
            activityHint.textContent = selfHasActivity
                ? ''
                : 'You have no transactions on the selected business day(s) in Daily Reports; individual cash-out may show zero expected amounts.';
            activityHint.classList.toggle('hidden', !!selfHasActivity);
        } else {
            activityHint.textContent = '';
            activityHint.classList.add('hidden');
        }
    }
}

async function refreshCashierCashupStaffOptions() {
  const el = document.getElementById('cashierCashupStaff');
  if (!el) return;

    const dates = typeof getCashUpZReportSelectedDates === 'function'
        ? getCashUpZReportSelectedDates()
        : [];

    if (!dates.length) {
        resetCashierCashupStaffSelect();
        return;
    }

    try {
        const response = await fetch(cashupReportCashiersApiUrl(), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ report_business_dates: dates })
        });
        const data = await response.json();
        if (!data || !data.success) {
            return;
        }
        rebuildCashierCashupStaffSelect(
            data.cashiers || [],
            data.self_username || el.getAttribute('data-session-user') || '',
            !!data.self_has_activity
        );
    } catch (e) {
        console.warn('[cashier cash-up] report cashiers fetch failed', e);
    }
}

document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.cashup_zreport_date_cb').forEach(function (cb) {
        cb.addEventListener('change', function () {
            if (typeof refreshCashierCashupStaffOptions === 'function') {
                refreshCashierCashupStaffOptions();
            }
        });
    });
});