(function (global) {
    'use strict';

    function getBaseAmount() {
        var paymentAmountEl = document.getElementById('paymentAmount');
        return parseFloat(paymentAmountEl && (paymentAmountEl.dataset.fixedAmount || paymentAmountEl.value) || '0') || 0;
    }

    function getTipAmount() {
        var tipEl = document.getElementById('tipAmount');
        return Math.max(0, parseFloat(tipEl && tipEl.value || '0') || 0);
    }

    function getTotalDue() {
        return getBaseAmount() + getTipAmount();
    }

    function updateTotalDisplay() {
        var totalEl = document.getElementById('paymentTotalWithTip');
        var breakdownEl = document.getElementById('paymentTotalWithTipBreakdown');
        if (!totalEl) {
            return;
        }
        var base = getBaseAmount();
        var tip = getTipAmount();
        var total = base + tip;
        totalEl.textContent = 'N$' + total.toFixed(2);
        if (breakdownEl) {
            if (tip > 0.001) {
                breakdownEl.textContent = 'Balance N$' + base.toFixed(2) + ' + tip N$' + tip.toFixed(2);
                breakdownEl.classList.remove('hidden');
            } else {
                breakdownEl.textContent = '';
                breakdownEl.classList.add('hidden');
            }
        }
    }

    function onTipInput() {
        var tipEl = document.getElementById('tipAmount');
        var base = getBaseAmount();
        var oldTip = Math.max(0, parseFloat(tipEl && tipEl.dataset.prevTip || '0') || 0);
        var newTip = getTipAmount();
        var oldTotal = base + oldTip;
        var newTotal = base + newTip;

        var ctEl = document.getElementById('cashTendered');
        var selectedMethod = document.querySelector('input[name="payment_method"]:checked');
        if (ctEl && selectedMethod && selectedMethod.value === 'cash') {
            var cur = parseFloat(ctEl.value);
            if (isNaN(cur) || cur <= 0 || Math.abs(cur - oldTotal) < 0.01) {
                ctEl.value = newTotal.toFixed(2);
            }
        }

        var eftEl = document.getElementById('eftOnlyAmount');
        if (eftEl && selectedMethod && selectedMethod.value === 'eft') {
            var eftCur = parseFloat(eftEl.value);
            if ((eftEl.value || '') === '' || isNaN(eftCur) || Math.abs(eftCur - oldTotal) < 0.01) {
                eftEl.value = newTotal.toFixed(2);
            }
        }

        if (tipEl) {
            tipEl.dataset.prevTip = String(newTip);
        }
        updateTotalDisplay();
        if (typeof global.updateCashChangePreview === 'function') {
            global.updateCashChangePreview();
        }
        if (typeof global.updateEftChangePreview === 'function') {
            global.updateEftChangePreview();
        }
        if (typeof global.updateMixedPaymentPreview === 'function') {
            global.updateMixedPaymentPreview();
        }
    }

    function resetTipTracking() {
        var tipEl = document.getElementById('tipAmount');
        if (tipEl) {
            tipEl.dataset.prevTip = '0';
        }
        updateTotalDisplay();
    }

    function bindTipInput() {
        var tipEl = document.getElementById('tipAmount');
        if (!tipEl || tipEl.dataset.tipBound === '1') {
            return;
        }
        tipEl.dataset.tipBound = '1';
        tipEl.dataset.prevTip = tipEl.value || '0';
        tipEl.addEventListener('input', onTipInput);
        tipEl.addEventListener('change', onTipInput);
    }

    global.CreditTabPaymentTip = {
        getBaseAmount: getBaseAmount,
        getTipAmount: getTipAmount,
        getTotalDue: getTotalDue,
        updateTotalDisplay: updateTotalDisplay,
        resetTipTracking: resetTipTracking,
        bindTipInput: bindTipInput,
        onTipInput: onTipInput
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bindTipInput);
    } else {
        bindTipInput();
    }
})(window);
