(function (global) {
    'use strict';

    var INVALID_BORDER = ['border-rose-500', 'focus:border-rose-500', 'focus:ring-rose-500'];
    var VALID_FOCUS = ['focus:ring-teal-500', 'focus:border-teal-500'];

    function inventoryNotify(message, type) {
        type = type || 'error';
        if (typeof global.showToast === 'function') {
            global.showToast(message, type);
            return;
        }
        if (typeof global.Swal !== 'undefined' && typeof global.Swal.fire === 'function') {
            global.Swal.fire({
                icon: type === 'success' ? 'success' : (type === 'error' ? 'error' : 'info'),
                title: type === 'error' ? 'Error' : (type === 'success' ? 'Success' : 'Notice'),
                text: message
            });
            return;
        }
        alert(message);
    }

    function inventoryValidateProductPrices(sellingPrice, costPrice) {
        const price = parseFloat(sellingPrice);
        if (isNaN(price) || price < 0) {
            return { ok: false, message: 'Enter a valid selling price' };
        }
        if (costPrice === '' || costPrice === null || costPrice === undefined) {
            return { ok: true };
        }
        const cost = parseFloat(costPrice);
        if (isNaN(cost)) {
            return { ok: false, message: 'Enter a valid cost' };
        }
        if (cost > price) {
            return { ok: false, message: 'Cost cannot be greater than selling price' };
        }
        return { ok: true };
    }

    function inventoryGetPriceInputs(form) {
        if (!form) {
            return { priceEl: null, costEl: null };
        }
        return {
            priceEl: form.querySelector('[name="price"], #price'),
            costEl: form.querySelector('[name="buying_price"], #buying_price')
        };
    }

    function inventorySetPriceFieldState(input, invalid, message) {
        if (!input) {
            return;
        }
        if (invalid) {
            input.classList.add.apply(input.classList, INVALID_BORDER);
            input.classList.remove.apply(input.classList, VALID_FOCUS);
            input.setCustomValidity(message || 'Invalid price');
            input.setAttribute('aria-invalid', 'true');
        } else {
            input.classList.remove.apply(input.classList, INVALID_BORDER);
            input.classList.add.apply(input.classList, VALID_FOCUS);
            input.setCustomValidity('');
            input.removeAttribute('aria-invalid');
        }
    }

    function inventoryEnsurePriceErrorEl(form) {
        let err = form.querySelector('.inventory-price-error');
        if (err) {
            return err;
        }
        const priceEl = form.querySelector('[name="price"], #price');
        const row = priceEl && priceEl.closest('.grid');
        if (!row) {
            return null;
        }
        err = document.createElement('p');
        err.className = 'inventory-price-error text-sm text-rose-600 mt-1';
        err.setAttribute('role', 'alert');
        err.hidden = true;
        row.insertAdjacentElement('afterend', err);
        return err;
    }

    function inventorySyncBuyingPriceMax(priceEl, costEl) {
        if (!costEl) {
            return;
        }
        const price = parseFloat(priceEl && priceEl.value);
        if (!isNaN(price) && price >= 0) {
            costEl.max = String(price);
        } else {
            costEl.removeAttribute('max');
        }
    }

    function inventoryValidatePriceInputs(form, options) {
        options = options || {};
        const inputs = inventoryGetPriceInputs(form);
        const priceEl = inputs.priceEl;
        const costEl = inputs.costEl;
        if (!priceEl) {
            return { ok: true };
        }

        const check = inventoryValidateProductPrices(priceEl.value, costEl ? costEl.value : '');
        const invalid = !check.ok;
        const message = invalid ? check.message : '';

        inventorySetPriceFieldState(priceEl, invalid, message);
        inventorySetPriceFieldState(costEl, invalid, message);

        const errEl = inventoryEnsurePriceErrorEl(form);
        if (errEl) {
            errEl.hidden = !invalid;
            errEl.textContent = message;
        }

        if (invalid && options.focus === true) {
            const focusEl = costEl && parseFloat(costEl.value) > parseFloat(priceEl.value) ? costEl : priceEl;
            if (focusEl) {
                focusEl.focus();
                if (typeof focusEl.select === 'function') {
                    focusEl.select();
                }
            }
        }

        return check;
    }

    function inventoryBindProductPriceInputs(form) {
        if (!form || form.dataset.priceInputsBound === '1') {
            return;
        }
        form.dataset.priceInputsBound = '1';

        const inputs = inventoryGetPriceInputs(form);
        const priceEl = inputs.priceEl;
        const costEl = inputs.costEl;
        if (!priceEl) {
            return;
        }

        const validateLive = function () {
            inventorySyncBuyingPriceMax(priceEl, costEl);
            inventoryValidatePriceInputs(form, { focus: false });
        };

        priceEl.addEventListener('input', validateLive);
        priceEl.addEventListener('blur', validateLive);
        if (costEl) {
            costEl.addEventListener('input', validateLive);
            costEl.addEventListener('blur', validateLive);
        }

        inventorySyncBuyingPriceMax(priceEl, costEl);
        if (priceEl.value !== '' || (costEl && costEl.value !== '')) {
            inventoryValidatePriceInputs(form, { focus: false });
        }
    }

    function inventoryGetRowPriceValues(row, editingCell, editingValue) {
        const readCell = function (idx) {
            const cell = row.children[idx];
            if (!cell) {
                return '';
            }
            const input = cell.querySelector('input');
            return (input ? input.value : cell.textContent).trim();
        };

        let price = readCell(2);
        let cost = readCell(3);
        if (editingCell && editingCell.cellIndex === 2) {
            price = editingValue;
        }
        if (editingCell && editingCell.cellIndex === 3) {
            cost = editingValue;
        }
        return { price: price, cost: cost };
    }

    function inventoryBindProductPriceForm(form) {
        if (!form || form.dataset.priceValidationBound === '1') {
            return;
        }
        form.dataset.priceValidationBound = '1';

        inventoryBindProductPriceInputs(form);

        form.addEventListener('submit', function (e) {
            const check = inventoryValidatePriceInputs(form, { focus: true });
            if (!check.ok) {
                e.preventDefault();
                e.stopPropagation();
            }
        });
    }

    global.inventoryNotify = inventoryNotify;
    global.inventoryValidateProductPrices = inventoryValidateProductPrices;
    global.inventoryValidatePriceInputs = inventoryValidatePriceInputs;
    global.inventoryGetRowPriceValues = inventoryGetRowPriceValues;
    global.inventoryBindProductPriceInputs = inventoryBindProductPriceInputs;
    global.inventoryBindProductPriceForm = inventoryBindProductPriceForm;

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('form').forEach(function (form) {
            if (form.querySelector('[name="price"]') && form.querySelector('[name="buying_price"]')) {
                inventoryBindProductPriceForm(form);
            }
        });
    });
})(window);
