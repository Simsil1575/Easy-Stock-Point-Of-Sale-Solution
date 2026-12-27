(function (global) {
    'use strict';

    function todayYmd() {
        return new Date().toISOString().split('T')[0];
    }

    function config() {
        return global.creditPaymentDateConfig || {};
    }

    function requiresPinForDate(dateYmd, cfg) {
        cfg = cfg || config();
        if (cfg.canPickAnyDateWithoutPin) {
            return false;
        }
        return dateYmd !== (cfg.today || todayYmd());
    }

    function ensureManagerPinForPaymentDate(dateYmd, cfg) {
        cfg = cfg || config();
        if (!requiresPinForDate(dateYmd, cfg)) {
            return Promise.resolve({ ok: true, managerPin: '' });
        }
        if (!cfg.managerPinConfigured) {
            return Promise.resolve({
                ok: false,
                message: 'Manager void PIN is not set. Ask a manager to set it under Settings.'
            });
        }
        var promptFn = typeof global.promptManagerVoidPin === 'function'
            ? global.promptManagerVoidPin
            : null;
        if (!promptFn) {
            return Promise.resolve({ ok: false, message: 'Manager PIN prompt is unavailable.' });
        }
        return promptFn({
            title: 'Different payment date',
            text: 'Enter manager PIN to record payment for ' + dateYmd + '.',
            confirmButtonText: 'Confirm',
            confirmButtonColor: '#0f766e'
        }).then(function (result) {
            if (!result.isConfirmed) {
                return { ok: false, cancelled: true };
            }
            var verifyUrl = cfg.verifyPinUrl || 'verify_manager_pin.php';
            return fetch(verifyUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ manager_pin: result.value || '' })
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data && data.success) {
                        return { ok: true, managerPin: result.value || '' };
                    }
                    return {
                        ok: false,
                        message: (data && data.message) ? data.message : 'Invalid manager PIN.'
                    };
                })
                .catch(function () {
                    return { ok: false, message: 'Could not verify manager PIN. Try again.' };
                });
        });
    }

    function showAuthError(message) {
        if (typeof global.Swal !== 'undefined') {
            global.Swal.fire({
                icon: 'error',
                title: 'Authorization required',
                text: message || 'Manager PIN required for this payment date.'
            });
            return;
        }
        global.alert(message || 'Manager PIN required for this payment date.');
    }

    function attachPaymentFormDateGuard(form, options) {
        if (!form || form.dataset.creditPaymentDateGuard) {
            return;
        }
        options = options || {};
        var dateInputId = options.dateInputId || 'tabPaymentDate';
        var pinInputId = options.pinInputId || 'tabPaymentManagerPin';

        form.dataset.creditPaymentDateGuard = '1';
        form.addEventListener('submit', function (e) {
            var dateEl = document.getElementById(dateInputId);
            var pinEl = document.getElementById(pinInputId);
            if (!dateEl) {
                return;
            }
            var dateYmd = dateEl.value || todayYmd();
            if (pinEl && pinEl.value) {
                return;
            }
            if (!requiresPinForDate(dateYmd)) {
                return;
            }
            e.preventDefault();
            e.stopImmediatePropagation();
            ensureManagerPinForPaymentDate(dateYmd).then(function (res) {
                if (res.ok) {
                    if (pinEl) {
                        pinEl.value = res.managerPin || '';
                    }
                    if (typeof options.onAuthorized === 'function') {
                        options.onAuthorized(res.managerPin || '');
                        return;
                    }
                    if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
                    }
                    return;
                }
                if (!res.cancelled && res.message) {
                    showAuthError(res.message);
                }
            });
        }, true);
    }

    function authorizePaymentDate(dateYmd, cfg) {
        return ensureManagerPinForPaymentDate(dateYmd, cfg).then(function (res) {
            if (res.ok) {
                return res;
            }
            if (!res.cancelled && res.message) {
                showAuthError(res.message);
            }
            return res;
        });
    }

    function currentTimeHm() {
        var now = new Date();
        return String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
    }

    function resetPaymentDateFields(dateInputId, pinInputId, timeInputId) {
        var dateEl = document.getElementById(dateInputId || 'tabPaymentDate');
        var timeEl = document.getElementById(timeInputId || 'tabPaymentTime');
        var pinEl = document.getElementById(pinInputId || 'tabPaymentManagerPin');
        var cfg = config();
        if (dateEl) {
            dateEl.value = cfg.today || todayYmd();
        }
        if (timeEl) {
            timeEl.value = currentTimeHm();
        }
        if (pinEl) {
            pinEl.value = '';
        }
    }

    function fillCreditPaymentForm(formSelector, paymentDate, managerPin, paymentTime) {
        var form = document.querySelector(formSelector);
        if (!form) {
            return;
        }
        var dateEl = form.querySelector('[name="payment_date"]');
        var timeEl = form.querySelector('[name="payment_time"]');
        var pinEl = form.querySelector('[name="manager_pin"]');
        if (dateEl) {
            dateEl.value = paymentDate || todayYmd();
        }
        if (timeEl) {
            timeEl.value = paymentTime || currentTimeHm();
        }
        if (pinEl) {
            pinEl.value = managerPin || '';
        }
    }

    function runAuthorizedCreditPayment(formSelector, paymentDate, callback, paymentTime) {
        return authorizePaymentDate(paymentDate).then(function (res) {
            if (!res.ok) {
                return;
            }
            fillCreditPaymentForm(formSelector, paymentDate, res.managerPin || '', paymentTime);
            if (typeof callback === 'function') {
                callback();
            }
        });
    }

    global.CreditPaymentDate = {
        todayYmd: todayYmd,
        requiresPinForDate: requiresPinForDate,
        ensureManagerPinForPaymentDate: ensureManagerPinForPaymentDate,
        authorizePaymentDate: authorizePaymentDate,
        attachPaymentFormDateGuard: attachPaymentFormDateGuard,
        resetPaymentDateFields: resetPaymentDateFields,
        fillCreditPaymentForm: fillCreditPaymentForm,
        runAuthorizedCreditPayment: runAuthorizedCreditPayment,
        swalDateFieldHtml: function (inputId, timeInputId) {
            inputId = inputId || 'creditPaymentDateInput';
            timeInputId = timeInputId || (inputId + 'Time');
            var today = config().today || todayYmd();
            var nowTime = currentTimeHm();
            return '<div class="grid grid-cols-2 gap-3 mt-3">' +
                '<div>' +
                '<label class="text-left text-sm font-medium text-gray-700 mb-1 block" for="' + inputId + '">Payment date</label>' +
                '<input id="' + inputId + '" type="date" value="' + today + '" ' +
                'class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500 text-sm">' +
                '</div>' +
                '<div>' +
                '<label class="text-left text-sm font-medium text-gray-700 mb-1 block" for="' + timeInputId + '">Time</label>' +
                '<input id="' + timeInputId + '" type="time" value="' + nowTime + '" ' +
                'class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500 text-sm">' +
                '</div>' +
                '</div>';
        }
    };

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.getElementById('paymentForm');
        if (form) {
            attachPaymentFormDateGuard(form);
        }
    });
})(typeof window !== 'undefined' ? window : globalThis);
