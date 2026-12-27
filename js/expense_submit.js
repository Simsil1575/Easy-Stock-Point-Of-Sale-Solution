(function (global) {
    'use strict';

    function currentExpenseTimeValue() {
        var now = new Date();
        return String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
    }

    function resetExpenseDateTimeFields(dateId, timeId) {
        var dateEl = document.getElementById(dateId || 'expenseDate');
        var timeEl = document.getElementById(timeId || 'expenseTime');
        var now = new Date();
        if (dateEl) {
            dateEl.value = now.toISOString().split('T')[0];
        }
        if (timeEl) {
            timeEl.value = currentExpenseTimeValue();
        }
    }

    function postExpense(endpoint, data) {
        var payloadPromise = (typeof attachTerminalToPayload === 'function')
            ? attachTerminalToPayload(Object.assign({}, data))
            : Promise.resolve(Object.assign({}, data));

        return payloadPromise.then(function (payload) {
            return fetch(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            }).then(function (response) {
                return response.json();
            });
        });
    }

    global.resetExpenseDateTimeFields = resetExpenseDateTimeFields;
    global.postExpense = postExpense;
})(typeof window !== 'undefined' ? window : globalThis);
