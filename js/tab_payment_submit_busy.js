(function (global) {
    'use strict';

    function getSubmitButton(form) {
        if (!form) {
            return null;
        }
        return form.querySelector('button[type="submit"]') || form.querySelector('input[type="submit"]');
    }

    function isFormBusy(form) {
        return !!(form && (form.dataset.formSubmitBusy === '1' || form.dataset.paymentBusy === '1' || form.dataset.terminalSubmitting === '1'));
    }

    global.isFormBusy = isFormBusy;

    global.setFormSubmitBusy = function (form, busy, label) {
        var btn = getSubmitButton(form);
        if (!btn) {
            return;
        }
        var processingLabel = label || 'Processing…';
        if (busy) {
            if (!btn.dataset.formSubmitDefaultLabel) {
                btn.dataset.formSubmitDefaultLabel = btn.textContent.trim();
            }
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            btn.textContent = processingLabel;
        } else {
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            if (btn.dataset.formSubmitDefaultLabel) {
                btn.textContent = btn.dataset.formSubmitDefaultLabel;
            }
        }
    };

    global.resetFormSubmitState = function (form) {
        if (!form) {
            return;
        }
        delete form.dataset.formSubmitBusy;
        delete form.dataset.paymentBusy;
        delete form.dataset.terminalReady;
        delete form.dataset.terminalSubmitting;
        global.setFormSubmitBusy(form, false);
    };

    /** @returns {boolean} false if already submitting */
    global.beginFormSubmit = function (form, label) {
        if (!form) {
            return true;
        }
        if (form.dataset.terminalReady === '1') {
            return true;
        }
        if (isFormBusy(form)) {
            return false;
        }
        form.dataset.formSubmitBusy = '1';
        global.setFormSubmitBusy(form, true, label);
        return true;
    };

    global.endFormSubmit = function (form) {
        global.resetFormSubmitState(form);
    };

    global.setTabPaymentSubmitBusy = function (form, busy) {
        global.setFormSubmitBusy(form, busy, 'Processing…');
    };

    global.resetTabPaymentSubmitState = function (form) {
        global.resetFormSubmitState(form);
    };

    global.beginButtonSubmit = function (btn, label) {
        if (!btn || btn.disabled || btn.dataset.formSubmitBusy === '1') {
            return false;
        }
        btn.dataset.formSubmitBusy = '1';
        if (!btn.dataset.formSubmitDefaultLabel) {
            btn.dataset.formSubmitDefaultLabel = btn.textContent.trim();
        }
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        btn.textContent = label || 'Processing…';
        return true;
    };

    global.endButtonSubmit = function (btn) {
        if (!btn) {
            return;
        }
        delete btn.dataset.formSubmitBusy;
        btn.disabled = false;
        btn.removeAttribute('aria-busy');
        if (btn.dataset.formSubmitDefaultLabel) {
            btn.textContent = btn.dataset.formSubmitDefaultLabel;
        }
    };

    function bindSubmitButtonClickGuard(form) {
        if (!form || form.dataset.formSubmitClickBound === '1') {
            return;
        }
        var btn = getSubmitButton(form);
        if (!btn) {
            return;
        }
        form.dataset.formSubmitClickBound = '1';
        btn.addEventListener('click', function (e) {
            if (form.dataset.terminalReady === '1') {
                return;
            }
            if (isFormBusy(form)) {
                e.preventDefault();
                e.stopImmediatePropagation();
            }
        }, true);
    }

    function bindPlainForm(form) {
        if (!form || form.dataset.formSubmitGuardBound === '1') {
            return;
        }
        form.dataset.formSubmitGuardBound = '1';
        bindSubmitButtonClickGuard(form);
        form.addEventListener('submit', function (e) {
            if (form.dataset.terminalReady === '1') {
                return;
            }
            if (e.defaultPrevented) {
                return;
            }
            if (isFormBusy(form)) {
                e.preventDefault();
                return;
            }
            form.dataset.formSubmitBusy = '1';
            global.setFormSubmitBusy(form, true);
        });
    }

    /** Programmatic submit after terminal attach (skips submit listeners). */
    global.submitPaymentFormOnce = function (form) {
        if (!form) {
            return false;
        }
        if (form.dataset.terminalSubmitting === '1') {
            return false;
        }
        form.dataset.terminalSubmitting = '1';
        form.dataset.terminalReady = '1';
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
        return true;
    };

    function bindAll() {
        if (typeof document === 'undefined') {
            return;
        }
        document.querySelectorAll('form[data-prevent-double-submit]').forEach(bindPlainForm);
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bindAll);
        } else {
            bindAll();
        }
    }
})(typeof window !== 'undefined' ? window : globalThis);