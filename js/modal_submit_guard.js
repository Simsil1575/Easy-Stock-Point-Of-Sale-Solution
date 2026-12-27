(function (global) {
    'use strict';

    function lockSubmitButtons(form) {
        if (!form) return;
        form.querySelectorAll('[type="submit"]').forEach(function (btn) {
            if (!btn.dataset.modalSubmitPrevDisabled) {
                btn.dataset.modalSubmitPrevDisabled = btn.disabled ? '1' : '0';
            }
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
        });
    }

    function unlockSubmitButtons(form) {
        if (!form) return;
        form.querySelectorAll('[type="submit"]').forEach(function (btn) {
            var wasDisabled = btn.dataset.modalSubmitPrevDisabled === '1';
            delete btn.dataset.modalSubmitPrevDisabled;
            btn.disabled = wasDisabled;
            btn.removeAttribute('aria-busy');
        });
    }

    function lockActionButton(btn) {
        if (!btn) return;
        if (!btn.dataset.modalSubmitPrevDisabled) {
            btn.dataset.modalSubmitPrevDisabled = btn.disabled ? '1' : '0';
        }
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
    }

    function unlockActionButton(btn) {
        if (!btn) return;
        var wasDisabled = btn.dataset.modalSubmitPrevDisabled === '1';
        delete btn.dataset.modalSubmitPrevDisabled;
        btn.disabled = wasDisabled;
        btn.removeAttribute('aria-busy');
    }

    function newSubmissionId() {
        if (global.crypto && typeof global.crypto.randomUUID === 'function') {
            return global.crypto.randomUUID();
        }
        return 'sub_' + Date.now() + '_' + Math.random().toString(36).slice(2, 12);
    }

    var ModalSubmitGuard = {
        newSubmissionId: newSubmissionId,
        /** Skip the busy lock on the next submit (e.g. after async terminal attach). */
        allowResubmit: function (form) {
            if (!form) return;
            form.dataset.modalSubmitResubmit = '1';
        },
        refreshSubmissionId: function (form, fieldName) {
            if (!form) return;
            var name = fieldName || 'form_submission_id';
            var input = form.querySelector('[name="' + name + '"]');
            if (input) {
                input.value = newSubmissionId();
            }
        },
        /** @returns {boolean} false if already submitting */
        tryStart: function (form) {
            if (!form) return true;
            if (form.dataset.modalSubmitResubmit === '1') {
                delete form.dataset.modalSubmitResubmit;
                return true;
            }
            if (form.dataset.modalSubmitBusy === '1') return false;
            form.dataset.modalSubmitBusy = '1';
            lockSubmitButtons(form);
            return true;
        },
        end: function (form) {
            if (!form) return;
            delete form.dataset.modalSubmitBusy;
            unlockSubmitButtons(form);
        },
        /** For non-form modal actions (e.g. cash-up print button) */
        tryStartButton: function (btn) {
            if (!btn) return true;
            if (btn.dataset.modalSubmitBusy === '1') return false;
            btn.dataset.modalSubmitBusy = '1';
            lockActionButton(btn);
            return true;
        },
        endButton: function (btn) {
            if (!btn) return;
            delete btn.dataset.modalSubmitBusy;
            unlockActionButton(btn);
        },
        runButton: function (btn, work) {
            if (!ModalSubmitGuard.tryStartButton(btn)) return Promise.resolve();
            return Promise.resolve()
                .then(work)
                .finally(function () {
                    ModalSubmitGuard.endButton(btn);
                });
        }
    };

    function bindMarkedForms() {
        if (typeof document === 'undefined') return;
        document.querySelectorAll('form[data-prevent-double-submit]').forEach(function (form) {
            if (form.dataset.modalSubmitGuardBound === '1') {
                return;
            }
            form.dataset.modalSubmitGuardBound = '1';
            form.addEventListener('submit', function (e) {
                if (!ModalSubmitGuard.tryStart(form)) {
                    e.preventDefault();
                }
            });
        });
    }

    /** Safe helper for pages that call before cache refresh or on older builds. */
    function refreshPaymentFormSubmissionId(form, fieldName) {
        if (!form) return;
        var name = fieldName || 'form_submission_id';
        var input = form.querySelector('[name="' + name + '"]');
        if (!input) return;
        if (typeof ModalSubmitGuard.refreshSubmissionId === 'function') {
            ModalSubmitGuard.refreshSubmissionId(form, fieldName);
            return;
        }
        input.value = newSubmissionId();
    }

    ModalSubmitGuard.refreshSubmissionId = ModalSubmitGuard.refreshSubmissionId || refreshPaymentFormSubmissionId;
    global.ModalSubmitGuard = ModalSubmitGuard;
    global.refreshPaymentFormSubmissionId = refreshPaymentFormSubmissionId;

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', bindMarkedForms);
        } else {
            bindMarkedForms();
        }
    }
})(typeof window !== 'undefined' ? window : globalThis);
