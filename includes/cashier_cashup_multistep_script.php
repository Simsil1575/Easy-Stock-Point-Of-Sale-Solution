<?php
declare(strict_types=1);

/** @var bool $cashierCashupRequireOnHand */
$cashierCashupMultistepRequireCash = !empty($cashierCashupRequireOnHand);
$cashierCashupMultistepStepCount = $cashierCashupMultistepRequireCash ? 3 : 1;
$cashierCashupMultistepSubmitFn = $cashierCashupMultistepSubmitFn ?? 'processCashUp';
?>
(function () {
    const REQUIRE_CASH = <?= $cashierCashupMultistepRequireCash ? 'true' : 'false' ?>;
    const TOTAL_STEPS = <?= (int) $cashierCashupMultistepStepCount ?>;
    const SUBMIT_FN = <?= json_encode($cashierCashupMultistepSubmitFn, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    window.cashierCashupCurrentStep = 1;
    window.cashierCashupSystemData = null;

    function physicalStepId(logicalStep) {
        if (logicalStep === 1) return 'cashier_cashup_step_1';
        if (REQUIRE_CASH && logicalStep === 2) return 'cashier_cashup_step_2';
        return 'cashier_cashup_step_eft';
    }

    function getCashierCashupDateRangeLabel() {
        const resolved = typeof getCashUpZReportResolvedRange === 'function'
            ? getCashUpZReportResolvedRange()
            : null;
        const startDate = resolved ? resolved.startDate : (document.getElementById('cashUpStartDate')?.value || '');
        const endDate = resolved ? resolved.endDate : (document.getElementById('cashUpEndDate')?.value || '');
        const stRaw = resolved ? resolved.startTime : (document.getElementById('cashUpStartTime')?.value || '');
        const etRaw = resolved ? resolved.endTime : (document.getElementById('cashUpEndTime')?.value || '');
        const st = stRaw.length === 5 ? stRaw : stRaw.substring(0, 5);
        const et = etRaw.length === 5 ? etRaw : etRaw.substring(0, 5);
        return startDate + ' ' + st + ' — ' + endDate + ' ' + et;
    }

    window.cashierCashupResetMultistep = function cashierCashupResetMultistep() {
        window.cashierCashupCurrentStep = 1;
        window.cashierCashupSystemData = null;
        const cashEl = document.getElementById('cashier_cashup_cash_on_hand');
        if (cashEl) cashEl.value = '';
        const eftEl = document.getElementById('cashier_cashup_eft_on_hand');
        if (eftEl) eftEl.value = '';
        const loadEl = document.getElementById('cashier_cashup_loading');
        if (loadEl) loadEl.classList.add('hidden');
        const stepsWrap = document.getElementById('cashier_cashup_steps_wrap');
        if (stepsWrap) stepsWrap.classList.remove('hidden');
        cashierCashupUpdateStepDisplay();
    };

    window.cashierCashupUpdateStepDisplay = function cashierCashupUpdateStepDisplay() {
        for (let i = 1; i <= TOTAL_STEPS; i++) {
            const physical = document.getElementById(physicalStepId(i));
            if (physical) physical.classList.add('hidden');
        }
        const currentPhysical = document.getElementById(physicalStepId(window.cashierCashupCurrentStep));
        if (currentPhysical) currentPhysical.classList.remove('hidden');

        for (let i = 1; i <= TOTAL_STEPS; i++) {
            const ind = document.getElementById('cashier_cashup_step_indicator_' + i);
            if (!ind) continue;
            ind.classList.remove('bg-teal-400', 'ring-2', 'ring-teal-300', 'bg-white/25', 'text-white');
            if (i <= window.cashierCashupCurrentStep) {
                ind.classList.add('bg-teal-400', 'text-white', 'ring-2', 'ring-teal-300');
            } else {
                ind.classList.add('bg-white/25', 'text-white');
            }
        }

        const prevBtn = document.getElementById('cashier_cashup_prev_btn');
        const nextBtn = document.getElementById('cashier_cashup_next_btn');
        const submitBtn = document.getElementById('cashier_cashup_submit_btn');
        if (prevBtn) prevBtn.classList.toggle('invisible', window.cashierCashupCurrentStep === 1);
        if (nextBtn) nextBtn.classList.toggle('hidden', window.cashierCashupCurrentStep === TOTAL_STEPS);
        if (submitBtn) submitBtn.classList.toggle('hidden', window.cashierCashupCurrentStep !== TOTAL_STEPS);
    };

    function cashupDailyReportFromApiLocal(data) {
        const cash = Number(data.daily_report_cash_sales ?? data.cash_sales_expected) || 0;
        const eft = Number(data.daily_report_eft_payments ?? data.total_eft_sales ?? data.card_sales_expected) || 0;
        const unpaid = Number(data.daily_report_unpaid_credit ?? data.unpaid_credit_sales) || 0;
        const revenue = Number(data.daily_report_total_revenue) || (cash + eft + unpaid);
        return { cash, eft, unpaid, revenue };
    }

    function populateCountStepsFromSystemData() {
        const data = window.cashierCashupSystemData;
        if (!data) return;
        const daily = typeof cashupDailyReportFromApi === 'function'
            ? cashupDailyReportFromApi(data)
            : cashupDailyReportFromApiLocal(data);
        const rangeLabel = getCashierCashupDateRangeLabel();
        const setText = (id, text) => { const el = document.getElementById(id); if (el) el.textContent = text; };
        setText('cashier_cashup_date_range_cash', rangeLabel);
        setText('cashier_cashup_date_range_eft', rangeLabel);
    }

    window.cashierCashupNextStep = async function cashierCashupNextStep() {
        if (window.cashierCashupCurrentStep === 1) {
            const zreportReady = typeof cashUpZReportPickerStep1Ready === 'function'
                ? cashUpZReportPickerStep1Ready()
                : (typeof getCashUpZReportSelectedDates === 'function' && getCashUpZReportSelectedDates().length > 0);
            if (!zreportReady) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please select at least one business day, or enter a manual date & time range.' });
                return;
            }
            const resolved = typeof getCashUpZReportResolvedRange === 'function'
                ? getCashUpZReportResolvedRange()
                : null;
            const startDate = resolved ? resolved.startDate : (document.getElementById('cashUpStartDate')?.value || '');
            const endDate = resolved ? resolved.endDate : (document.getElementById('cashUpEndDate')?.value || '');
            if (!startDate || !endDate) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please select at least one business day.' });
                return;
            }
            const stRaw = resolved ? resolved.startTime : (document.getElementById('cashUpStartTime')?.value || '');
            const etRaw = resolved ? resolved.endTime : (document.getElementById('cashUpEndTime')?.value || '');
            const st = (stRaw.length === 5 ? stRaw : stRaw.substring(0, 5));
            const et = (etRaw.length === 5 ? etRaw : etRaw.substring(0, 5));
            const startDt = new Date(startDate + 'T' + st);
            const endDt = new Date(endDate + 'T' + et);
            if (endDt <= startDt) {
                Swal.fire({ icon: 'warning', title: 'Invalid range', text: 'End date & time must be after start date & time.' });
                return;
            }

            const staffScope = typeof getCashierCashupStaffSelection === 'function'
                ? getCashierCashupStaffSelection()
                : { cashierId: 'all', isIndividualCashout: false, staffLabel: 'All Staff' };

            const loading = document.getElementById('cashier_cashup_loading');
            const stepsWrap = document.getElementById('cashier_cashup_steps_wrap');
            if (loading) loading.classList.remove('hidden');
            if (stepsWrap) stepsWrap.classList.add('hidden');

            try {
                const dataUrl = window.cashierCashupDataUrl || 'get_cashup_data.php';
                const response = await fetch(dataUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(typeof buildCashierCashupApiBody === 'function'
                        ? buildCashierCashupApiBody({
                            start_date: startDate,
                            start_time: st,
                            end_date: endDate,
                            end_time: et
                        }, staffScope)
                        : {
                            start_date: startDate,
                            start_time: st,
                            end_date: endDate,
                            end_time: et,
                            cashier_id: staffScope.cashierId,
                            include_expected_amounts: true,
                            store_wide_cashup: staffScope.isStoreWide,
                            report_business_dates: getCashUpZReportSelectedDates()
                        })
                });
                const data = await response.json();
                if (loading) loading.classList.add('hidden');
                if (stepsWrap) stepsWrap.classList.remove('hidden');
                if (!data.success) {
                    Swal.fire({ icon: 'error', title: 'Error', text: data.error || 'Failed to load cash up data' });
                    return;
                }
                window.cashierCashupSystemData = data;

                const daily = typeof cashupDailyReportFromApi === 'function'
                    ? cashupDailyReportFromApi(data)
                    : cashupDailyReportFromApiLocal(data);
                if (staffScope.isIndividualCashout && daily.revenue < 0.01) {
                    const useStore = await Swal.fire({
                        icon: 'warning',
                        title: 'No sales for this staff member',
                        html: 'Daily Reports show <strong>N$ 0.00</strong> for <strong>' + staffScope.staffLabel + '</strong> on the selected business day(s).<br><br>Switch to <strong>All Staff</strong> for store-wide totals, or continue.',
                        showCancelButton: true,
                        confirmButtonText: 'Switch to All Staff',
                        cancelButtonText: 'Continue anyway'
                    });
                    if (useStore.isConfirmed) {
                        const el = document.getElementById('cashierCashupStaff');
                        if (el) el.value = 'all';
                        return cashierCashupNextStep();
                    }
                }
                populateCountStepsFromSystemData();
            } catch (err) {
                if (loading) loading.classList.add('hidden');
                if (stepsWrap) stepsWrap.classList.remove('hidden');
                Swal.fire({ icon: 'error', title: 'Error', text: err.message || 'Failed to load data' });
                return;
            }
        }

        if (REQUIRE_CASH && window.cashierCashupCurrentStep === 2) {
            const cashEl = document.getElementById('cashier_cashup_cash_on_hand');
            const parsed = cashEl ? parseFloat(cashEl.value) : NaN;
            if (!cashEl || Number.isNaN(parsed) || parsed < 0) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please enter actual cash on hand.' });
                return;
            }
        }

        if (window.cashierCashupCurrentStep < TOTAL_STEPS) {
            window.cashierCashupCurrentStep++;
        }
        cashierCashupUpdateStepDisplay();
    };

    window.cashierCashupPrevStep = function cashierCashupPrevStep() {
        if (window.cashierCashupCurrentStep > 1) {
            window.cashierCashupCurrentStep--;
            if (window.cashierCashupCurrentStep === 1) {
                window.cashierCashupSystemData = null;
            }
            cashierCashupUpdateStepDisplay();
        }
    };

    window.cashierCashupRefetchExpectedIfHidden = async function cashierCashupRefetchExpectedIfHidden(range, staffScope) {
        const data = window.cashierCashupSystemData;
        if (!data || !data.expected_amounts_hidden) {
            return data;
        }
        const dataUrl = window.cashierCashupDataUrl || 'get_cashup_data.php';
        const st = (range.startTime || '').length === 5 ? range.startTime : String(range.startTime || '').substring(0, 5);
        const et = (range.endTime || '').length === 5 ? range.endTime : String(range.endTime || '').substring(0, 5);
        const base = {
            start_date: range.startDate,
            start_time: st,
            end_date: range.endDate,
            end_time: et,
            force_include_expected_amounts: true,
            include_expected_amounts: true
        };
        const body = typeof buildCashierCashupApiBody === 'function'
            ? buildCashierCashupApiBody(base, staffScope)
            : Object.assign({}, base, { cashier_id: staffScope.cashierId });
        try {
            const response = await fetch(dataUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body)
            });
            const refreshed = await response.json();
            if (refreshed && refreshed.success) {
                window.cashierCashupSystemData = refreshed;
                return refreshed;
            }
        } catch (e) {
            // Keep prior data; print may fall back to counted-only amounts.
        }
        return data;
    };

    window.cashierCashupGetCountedAmounts = function cashierCashupGetCountedAmounts() {
        const data = window.cashierCashupSystemData || {};
        const daily = typeof cashupDailyReportFromApi === 'function'
            ? cashupDailyReportFromApi(data)
            : cashupDailyReportFromApiLocal(data);
        const tillSystem = Number(data.cash_in_till ?? daily.cash) || 0;
        const eftExpected = daily.eft;

        let cashOnHand = tillSystem;
        let overShort = 0;
        let eftOnHand = eftExpected;
        let eftOverShort = 0;
        if (REQUIRE_CASH) {
            const cashEl = document.getElementById('cashier_cashup_cash_on_hand');
            cashOnHand = parseFloat(cashEl?.value) || 0;
            overShort = cashOnHand - tillSystem;
            const eftEl = document.getElementById('cashier_cashup_eft_on_hand');
            const eftParsed = parseFloat(eftEl?.value);
            if (Number.isNaN(eftParsed) || eftParsed < 0) {
                return null;
            }
            eftOnHand = eftParsed;
            eftOverShort = eftOnHand - eftExpected;
        }

        return { cashOnHand, overShort, tillSystem, eftOnHand, eftOverShort, eftExpected, daily };
    };

    window.cashierCashupHandleFormSubmit = function cashierCashupHandleFormSubmit(event) {
        event.preventDefault();
        if (window.cashierCashupCurrentStep !== TOTAL_STEPS) {
            return false;
        }
        if (REQUIRE_CASH) {
            const cashEl = document.getElementById('cashier_cashup_cash_on_hand');
            const cashParsed = cashEl ? parseFloat(cashEl.value) : NaN;
            if (!cashEl || Number.isNaN(cashParsed) || cashParsed < 0) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please enter actual cash on hand.' });
                return false;
            }
            const eftEl = document.getElementById('cashier_cashup_eft_on_hand');
            const eftParsed = eftEl ? parseFloat(eftEl.value) : NaN;
            if (!eftEl || Number.isNaN(eftParsed) || eftParsed < 0) {
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Please enter EFT on hand.' });
                return false;
            }
        }
        if (!window.cashierCashupSystemData) {
            Swal.fire({ icon: 'warning', title: 'Required', text: 'Please load report data from step 1.' });
            return false;
        }
        const fn = window[SUBMIT_FN];
        if (typeof fn === 'function') {
            fn(event);
        }
        return false;
    };

})();