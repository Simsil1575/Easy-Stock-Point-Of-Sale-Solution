(function (global) {
    'use strict';

    var CREDIT_SALE_PAYMENT_VERSION = 4;

    function formatMoney(n) {
        return (parseFloat(n) || 0).toFixed(2);
    }

    function roundMoney(n) {
        return Math.round((parseFloat(n) || 0) * 100) / 100;
    }

    function interestContextFromOptions(options) {
        options = options || {};
        return {
            enabled: !!options.interestEnabled,
            rate: parseFloat(options.interestRate) || 0,
            calcInterest: typeof options.calcInterest === 'function'
                ? options.calcInterest
                : function () { return 0; }
        };
    }

    function totalWithInterest(principal, ctx) {
        var p = parseFloat(principal) || 0;
        if (!ctx || !ctx.enabled) {
            return roundMoney(p);
        }
        return roundMoney(p * (1 + ctx.rate));
    }

    function principalFromTendered(tendered, ctx) {
        var t = parseFloat(tendered) || 0;
        if (t <= 0) {
            return 0;
        }
        if (!ctx || !ctx.enabled) {
            return t;
        }
        return Math.round((t / (1 + ctx.rate)) * 100) / 100;
    }

    function interestFromTendered(tendered, ctx) {
        if (!ctx || !ctx.enabled) {
            return ctx ? ctx.calcInterest(tendered) : 0;
        }
        return ctx.calcInterest(principalFromTendered(tendered, ctx));
    }

    function elVal(id, prop) {
        var node = document.getElementById(id);
        if (!node) {
            return prop === 'checked' ? false : '';
        }
        return node[prop];
    }

    function walletOptionsHtml(providers, selected) {
        selected = selected || (providers[0] || '');
        return (providers || []).map(function (p) {
            var sel = p === selected ? ' selected' : '';
            return '<option value="' + p + '"' + sel + '>' + p + '</option>';
        }).join('');
    }

    /** Inline Lucide SVGs — same markup view-tab renders for banknote, credit-card, wallet */
    function lucideSvg(name, inner) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" data-lucide="' + name + '" class="lucide lucide-' + name + ' w-5 h-5 text-gray-600" aria-hidden="true">' + inner + '</svg>';
    }

    function methodIconSvg(type) {
        if (type === 'eft') {
            return lucideSvg('credit-card', '<rect width="20" height="14" x="2" y="5" rx="2"></rect><line x1="2" x2="22" y1="10" y2="10"></line>');
        }
        if (type === 'mixed') {
            return lucideSvg('wallet', '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"></path><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"></path>');
        }
        return lucideSvg('banknote', '<rect width="20" height="12" x="2" y="6" rx="2"></rect><circle cx="12" cy="12" r="2"></circle><path d="M6 12h.01M18 12h.01"></path>');
    }

    function methodPickerHtml(prefix) {
        prefix = prefix || 'csp';
        return '<div class="mb-3">' +
            '<label class="text-left text-sm font-medium text-gray-700 mb-2 block">Payment Method</label>' +
            '<div class="grid grid-cols-3 gap-2">' +
            '<input type="radio" name="' + prefix + '_method" id="' + prefix + '_cash" value="cash" class="hidden" checked>' +
            '<label for="' + prefix + '_cash" class="csp-method-label flex flex-col items-center justify-center gap-1.5 p-3 border-2 border-gray-300 rounded-lg cursor-pointer hover:border-teal-500 hover:bg-teal-50 text-center">' +
            methodIconSvg('cash') + '<span class="text-sm font-medium">Cash</span></label>' +
            '<input type="radio" name="' + prefix + '_method" id="' + prefix + '_eft" value="eft" class="hidden">' +
            '<label for="' + prefix + '_eft" class="csp-method-label flex flex-col items-center justify-center gap-1.5 p-3 border-2 border-gray-300 rounded-lg cursor-pointer hover:border-teal-500 hover:bg-teal-50 text-center">' +
            methodIconSvg('eft') + '<span class="text-sm font-medium">EFT</span></label>' +
            '<input type="radio" name="' + prefix + '_method" id="' + prefix + '_mixed" value="mixed" class="hidden">' +
            '<label for="' + prefix + '_mixed" class="csp-method-label flex flex-col items-center justify-center gap-1.5 p-3 border-2 border-gray-300 rounded-lg cursor-pointer hover:border-teal-500 hover:bg-teal-50 text-center">' +
            methodIconSvg('mixed') + '<span class="text-sm font-medium">Mixed</span></label>' +
            '</div></div>';
    }

    function bindMethodPicker(prefix, onChange) {
        prefix = prefix || 'csp';
        var eftFields = document.getElementById(prefix + '_eftFields');
        var mixedFields = document.getElementById(prefix + '_mixedFields');

        function sync() {
            var selected = document.querySelector('input[name="' + prefix + '_method"]:checked');
            var method = selected ? selected.value : 'cash';
            document.querySelectorAll('label[for^="' + prefix + '_"]').forEach(function (lbl) {
                if (lbl.classList.contains('csp-method-label')) {
                    lbl.classList.remove('border-teal-500', 'bg-teal-50');
                    lbl.classList.add('border-gray-300');
                }
            });
            if (selected) {
                var activeLabel = document.querySelector('label[for="' + selected.id + '"]');
                if (activeLabel) {
                    activeLabel.classList.add('border-teal-500', 'bg-teal-50');
                    activeLabel.classList.remove('border-gray-300');
                }
            }
            if (eftFields) {
                eftFields.classList.toggle('hidden', method === 'cash');
            }
            if (mixedFields) {
                mixedFields.classList.toggle('hidden', method !== 'mixed');
            }
            if (typeof onChange === 'function') {
                onChange(method);
            }
        }

        document.querySelectorAll('input[name="' + prefix + '_method"]').forEach(function (radio) {
            radio.addEventListener('change', sync);
        });
        sync();
    }

    function buildModalHtml(options) {
        var principalBalance = parseFloat(options.balance) || 0;
        var prefix = options.prefix || 'csp';
        var providers = options.walletProviders || [];
        var interestLabel = options.interestLabel || 'Interest';
        var ctx = interestContextFromOptions(options);
        var totalDue = totalWithInterest(principalBalance, ctx);
        var interestAmount = interestFromTendered(totalDue, ctx);
        var dateHtml = global.CreditPaymentDate
            ? global.CreditPaymentDate.swalDateFieldHtml(prefix + 'PaymentDate', prefix + 'PaymentDateTime')
            : '';

        var balanceHeading = ctx.enabled
            ? '<p class="text-center text-lg font-semibold text-gray-800 mb-1">Total due (incl. interest): N$' + formatMoney(totalDue) + '</p>' +
            '<p class="text-center text-sm text-gray-500 mb-4">Principal N$' + formatMoney(principalBalance) +
            ' · ' + interestLabel + ' N$' + formatMoney(interestAmount) + '</p>'
            : '<p class="text-center text-lg font-semibold text-gray-800 mb-4">Balance: N$' + formatMoney(principalBalance) + '</p>';

        var amountLabel = ctx.enabled ? 'Total to pay (incl. interest)' : 'Payment Amount';

        return '<div class="text-left">' +
            balanceHeading +
            methodPickerHtml(prefix) +
            '<div class="space-y-3">' +
            '<div>' +
            '<label class="text-sm font-medium text-gray-700 mb-1 block">' + amountLabel + '</label>' +
            '<input id="' + prefix + 'Amount" type="number" step="0.01" min="0.01" max="' + totalDue + '" value="' + formatMoney(totalDue) + '" ' +
            'class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500">' +
            '</div>' +
            '<div id="' + prefix + '_eftFields" class="hidden space-y-3">' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">Wallet Provider</label>' +
            '<select id="' + prefix + 'Wallet" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">' +
            walletOptionsHtml(providers) + '</select></div>' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">Reference <span class="text-gray-400">(optional)</span></label>' +
            '<input id="' + prefix + 'Ref" type="text" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm" placeholder="Transaction reference"></div>' +
            '</div>' +
            '<div id="' + prefix + '_mixedFields" class="hidden space-y-3">' +
            '<div class="grid grid-cols-2 gap-3">' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">Cash (N$)</label>' +
            '<input id="' + prefix + 'Cash" type="number" step="0.01" min="0" value="0" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"></div>' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">EFT (N$)</label>' +
            '<input id="' + prefix + 'Eft" type="number" step="0.01" min="0" value="0" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"></div>' +
            '</div>' +
            '<p class="text-xs text-gray-600">Tendered: <span id="' + prefix + 'MixedTotal" class="font-semibold">N$0.00</span></p>' +
            '</div>' +
            (ctx.enabled
                ? '<div class="bg-amber-50 border border-amber-200 rounded-md p-3 space-y-1">' +
                '<div class="flex justify-between items-center"><span class="text-sm font-medium text-amber-800">' + interestLabel + ' (included):</span>' +
                '<span id="' + prefix + 'Interest" class="text-sm font-bold text-amber-900">N$' + formatMoney(interestAmount) + '</span></div>' +
                '<div class="flex justify-between items-center text-xs text-amber-900/80">' +
                '<span>Principal portion:</span><span id="' + prefix + 'Principal">N$' + formatMoney(principalBalance) + '</span></div></div>'
                : '') +
            dateHtml +
            '</div></div>';
    }

    function updateMixedTotal(prefix) {
        var cash = parseFloat(elVal(prefix + 'Cash', 'value')) || 0;
        var eft = parseFloat(elVal(prefix + 'Eft', 'value')) || 0;
        var el = document.getElementById(prefix + 'MixedTotal');
        if (el) {
            el.textContent = 'N$' + formatMoney(cash + eft);
        }
    }

    function validateModal(prefix, principalBalance, calcInterest, modalOpts) {
        modalOpts = modalOpts || {};
        var ctx = interestContextFromOptions(Object.assign({}, modalOpts, { calcInterest: calcInterest }));
        var methodEl = document.querySelector('input[name="' + prefix + '_method"]:checked');
        var method = methodEl ? methodEl.value : 'cash';
        var tendered = parseFloat(elVal(prefix + 'Amount', 'value')) || 0;
        var maxTender = totalWithInterest(principalBalance, ctx);
        var paymentDate = elVal(prefix + 'PaymentDate', 'value') || '';
        var paymentTime = elVal(prefix + 'PaymentDateTime', 'value') || '';

        if (!tendered || tendered <= 0 || roundMoney(tendered) > maxTender) {
            if (global.Swal) {
                global.Swal.showValidationMessage('Enter a valid amount up to N$' + formatMoney(maxTender));
            }
            return false;
        }

        var amount = principalFromTendered(tendered, ctx);
        if (roundMoney(amount) > roundMoney(principalBalance)) {
            if (global.Swal) {
                global.Swal.showValidationMessage('Payment exceeds the outstanding balance.');
            }
            return false;
        }
        if (!paymentDate) {
            if (global.Swal) {
                global.Swal.showValidationMessage('Please select a payment date.');
            }
            return false;
        }

        var walletProvider = elVal(prefix + 'Wallet', 'value') || '';
        var transactionRef = elVal(prefix + 'Ref', 'value') || '';
        var cashAmount = 0;
        var eftAmount = 0;

        if (method === 'mixed') {
            cashAmount = parseFloat(elVal(prefix + 'Cash', 'value')) || 0;
            eftAmount = parseFloat(elVal(prefix + 'Eft', 'value')) || 0;
            if (cashAmount <= 0 || eftAmount <= 0) {
                if (global.Swal) {
                    global.Swal.showValidationMessage('Mixed payment requires both cash and EFT amounts.');
                }
                return false;
            }
            if (cashAmount + eftAmount + 0.001 < tendered) {
                if (global.Swal) {
                    global.Swal.showValidationMessage('Cash + EFT must cover the total to pay.');
                }
                return false;
            }
        }

        return {
            method: method,
            amount: amount,
            tenderedTotal: tendered,
            cashAmount: method === 'mixed' ? cashAmount : (method === 'cash' ? tendered : 0),
            eftAmount: method === 'mixed' ? eftAmount : (method === 'eft' ? tendered : 0),
            walletProvider: walletProvider,
            transactionRef: transactionRef,
            paymentDate: paymentDate,
            paymentTime: paymentTime,
            interest: interestFromTendered(tendered, ctx)
        };
    }

    function bindPaymentAmountInterestSync(prefix, ctx) {
        var amountInput = document.getElementById(prefix + 'Amount');
        var interestEl = document.getElementById(prefix + 'Interest');
        var principalEl = document.getElementById(prefix + 'Principal');
        if (!amountInput) {
            return;
        }
        var sync = function () {
            var tendered = parseFloat(amountInput.value) || 0;
            if (interestEl) {
                interestEl.textContent = 'N$' + formatMoney(interestFromTendered(tendered, ctx));
            }
            if (principalEl) {
                principalEl.textContent = 'N$' + formatMoney(principalFromTendered(tendered, ctx));
            }
        };
        amountInput.addEventListener('input', sync);
        sync();
    }

    function showPaymentSuccess(data, options) {
        options = options || {};
        var footer = options.footerHtml || (
            '<div style="display:flex;align-items:center;justify-content:center;width:100%;">' +
            '<input type="checkbox" id="printReceiptCheckbox" style="transform:scale(1.2);margin-right:8px;">' +
            '<label for="printReceiptCheckbox" style="font-size:1.05em;cursor:pointer;">Print receipt</label></div>'
        );

        return global.Swal.fire({
            icon: 'success',
            title: 'Payment Successful!',
            footer: footer,
            confirmButtonText: 'OK',
            allowOutsideClick: false
        }).then(function (result) {
            if (!result.isConfirmed) {
                return;
            }
            var printReceipt = elVal('printReceiptCheckbox', 'checked');
            if (printReceipt && data.receipt_data) {
                var receiptUrl = options.receiptUrl || 'receipt.php';
                if (typeof jQuery !== 'undefined') {
                    jQuery.ajax({
                        url: receiptUrl,
                        method: 'POST',
                        contentType: 'application/json',
                        data: JSON.stringify(data.receipt_data),
                        complete: function () {
                            window.location.reload();
                        }
                    });
                } else {
                    fetch(receiptUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(data.receipt_data)
                    }).finally(function () {
                        window.location.reload();
                    });
                }
            } else {
                window.location.reload();
            }
        });
    }

    function submitPayment(formSelector, payload, options) {
        options = options || {};
        var form = document.querySelector(formSelector);
        if (!form) {
            return Promise.reject(new Error('Payment form not found'));
        }

        form.querySelector('[name="sale_id"]').value = payload.saleId;
        form.querySelector('[name="payment_amount"]').value = payload.amount;
        form.querySelector('[name="payment_method"]').value = payload.method;
        form.querySelector('[name="cash_amount"]').value = payload.cashAmount || 0;
        form.querySelector('[name="eft_amount"]').value = payload.eftAmount || 0;
        form.querySelector('[name="wallet_provider"]').value = payload.walletProvider || '';
        form.querySelector('[name="transaction_ref"]').value = payload.transactionRef || '';
        var interestInput = form.querySelector('[name="interest_amount"]');
        if (interestInput) {
            interestInput.value = payload.interest || 0;
        }

        var submitFn = function () {
            if (global.beginFormSubmit && !global.beginFormSubmit(form)) {
                return;
            }
            var postUrl = options.postUrl || form.getAttribute('action') || window.location.pathname;
            var ajaxData = typeof jQuery !== 'undefined' ? jQuery(form).serialize() : null;

            var handleResponse = function (data) {
                if (!data.success) {
                    if (global.endFormSubmit) {
                        global.endFormSubmit(form);
                    }
                    global.Swal.fire({ icon: 'error', title: 'Payment Failed', text: data.message || 'Unknown error.' });
                    return;
                }
                if (data.open_drawer && typeof options.openCashDrawer === 'function') {
                    options.openCashDrawer();
                }
                showPaymentSuccess(data, options);
            };

            if (ajaxData !== null) {
                jQuery.ajax({
                    url: postUrl,
                    method: 'POST',
                    data: ajaxData,
                    success: function (response) {
                        var data;
                        try {
                            data = typeof response === 'string' ? JSON.parse(response) : response;
                        } catch (e) {
                            if (global.endFormSubmit) {
                                global.endFormSubmit(form);
                            }
                            global.Swal.fire({ icon: 'error', title: 'Error', text: 'Invalid server response.' });
                            return;
                        }
                        handleResponse(data);
                    },
                    error: function (xhr) {
                        if (global.endFormSubmit) {
                            global.endFormSubmit(form);
                        }
                        var message = 'Failed to process payment.';
                        try {
                            var err = JSON.parse(xhr.responseText || '{}');
                            if (err.message) {
                                message = err.message;
                            }
                        } catch (e) {}
                        global.Swal.fire({ icon: 'error', title: 'Error', text: message });
                    }
                });
            }
        };

        if (global.CreditPaymentDate && typeof global.CreditPaymentDate.runAuthorizedCreditPayment === 'function') {
            return global.CreditPaymentDate.runAuthorizedCreditPayment(formSelector, payload.paymentDate, submitFn, payload.paymentTime);
        }

        var dateEl = form.querySelector('[name="payment_date"]');
        var timeEl = form.querySelector('[name="payment_time"]');
        if (dateEl) {
            dateEl.value = payload.paymentDate;
        }
        if (timeEl) {
            timeEl.value = payload.paymentTime || '';
        }
        submitFn();
    }

    function allocatePaymentsOldestFirst(unpaidSales, totalAmount) {
        var remaining = parseFloat(totalAmount) || 0;
        var payments = [];
        (unpaidSales || []).forEach(function (sale) {
            if (remaining <= 0.001) {
                return;
            }
            var max = parseFloat(sale.amount) || 0;
            var pay = Math.min(Math.max(remaining, 0), max);
            if (pay > 0.001) {
                payments.push({
                    sale_id: parseInt(sale.sale_id, 10),
                    amount: Math.round(pay * 100) / 100
                });
                remaining -= pay;
            }
        });
        return payments;
    }

    function submitBulkPayment(formSelector, payload, options) {
        options = options || {};
        var form = document.querySelector(formSelector);
        if (!form) {
            return Promise.reject(new Error('Bulk payment form not found'));
        }

        var creditorField = form.querySelector('[name="creditor_id"]');
        if (creditorField) {
            creditorField.value = payload.creditorId;
        }
        form.querySelector('[name="bulk_payments"]').value = JSON.stringify(payload.payments || []);
        form.querySelector('[name="payment_method"]').value = payload.method;
        form.querySelector('[name="cash_amount"]').value = payload.cashAmount || 0;
        form.querySelector('[name="eft_amount"]').value = payload.eftAmount || 0;
        form.querySelector('[name="transaction_ref"]').value = payload.transactionRef || '';
        form.querySelector('[name="wallet_provider"]').value = payload.walletProvider || '';

        var postUrl = options.postUrl || ('credit-transactions.php?creditor_id=' + payload.creditorId);

        var submitFn = function () {
            if (global.beginFormSubmit && !global.beginFormSubmit(form)) {
                return;
            }
            var ajaxData = typeof jQuery !== 'undefined' ? jQuery(form).serialize() : null;
            var handleResponse = function (data) {
                if (!data.success) {
                    if (global.endFormSubmit) {
                        global.endFormSubmit(form);
                    }
                    global.Swal.fire({ icon: 'error', title: 'Payment Failed', text: data.message || 'Unknown error.' });
                    return;
                }
                if ((payload.method === 'cash' || (payload.method === 'mixed' && (payload.cashAmount || 0) > 0)) &&
                    typeof options.openCashDrawer === 'function') {
                    options.openCashDrawer();
                }
                var footer = options.footerHtml || (
                    '<div style="display:flex;align-items:center;justify-content:center;width:100%;">' +
                    '<input type="checkbox" id="printBulkReceiptCheckbox" style="transform:scale(1.2);margin-right:8px;">' +
                    '<label for="printBulkReceiptCheckbox" style="font-size:1.05em;cursor:pointer;">Print receipt</label></div>'
                );
                global.Swal.fire({
                    icon: 'success',
                    title: 'Payment Successful!',
                    html: '<p class="text-gray-600">Paid <strong>N$' + formatMoney(data.total_paid) +
                        '</strong> across <strong>' + (data.transactions_count || 0) + '</strong> transaction(s).</p>',
                    footer: footer,
                    confirmButtonText: 'OK',
                    allowOutsideClick: false
                }).then(function (result) {
                    if (!result.isConfirmed) {
                        window.location.reload();
                        return;
                    }
                    var printReceipt = elVal('printBulkReceiptCheckbox', 'checked');
                    if (printReceipt && data.receipt_data) {
                        var receiptUrl = options.receiptUrl || 'receipt.php';
                        if (typeof jQuery !== 'undefined') {
                            jQuery.ajax({
                                url: receiptUrl,
                                method: 'POST',
                                contentType: 'application/json',
                                data: JSON.stringify(data.receipt_data),
                                complete: function () {
                                    window.location.reload();
                                }
                            });
                        } else {
                            fetch(receiptUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(data.receipt_data)
                            }).finally(function () {
                                window.location.reload();
                            });
                        }
                    } else {
                        window.location.reload();
                    }
                });
            };

            if (ajaxData !== null) {
                jQuery.ajax({
                    url: postUrl,
                    method: 'POST',
                    data: ajaxData,
                    success: function (response) {
                        var data;
                        try {
                            data = typeof response === 'string' ? JSON.parse(response) : response;
                        } catch (e) {
                            if (global.endFormSubmit) {
                                global.endFormSubmit(form);
                            }
                            global.Swal.fire({ icon: 'error', title: 'Error', text: 'Invalid server response.' });
                            return;
                        }
                        handleResponse(data);
                    },
                    error: function (xhr) {
                        if (global.endFormSubmit) {
                            global.endFormSubmit(form);
                        }
                        var message = 'Failed to process payment.';
                        try {
                            var err = JSON.parse(xhr.responseText || '{}');
                            if (err.message) {
                                message = err.message;
                            }
                        } catch (e) {}
                        global.Swal.fire({ icon: 'error', title: 'Error', text: message });
                    }
                });
            }
        };

        if (global.CreditPaymentDate && typeof global.CreditPaymentDate.runAuthorizedCreditPayment === 'function') {
            return global.CreditPaymentDate.runAuthorizedCreditPayment(formSelector, payload.paymentDate, submitFn, payload.paymentTime);
        }

        var dateEl = form.querySelector('[name="payment_date"]');
        var timeEl = form.querySelector('[name="payment_time"]');
        if (dateEl) {
            dateEl.value = payload.paymentDate;
        }
        if (timeEl) {
            timeEl.value = payload.paymentTime || '';
        }
        submitFn();
    }

    function openPayAllModal(opts) {
        if (!global.Swal) {
            return;
        }
        var prefix = opts.prefix || 'csp';
        var balance = parseFloat(opts.balance) || 0;
        var calcInterest = opts.calcInterest || function () { return 0; };
        var modalBuildOpts = {
            balance: balance,
            prefix: prefix,
            walletProviders: opts.walletProviders || [],
            interestEnabled: opts.interestEnabled,
            interestRate: opts.interestRate,
            interestLabel: opts.interestLabel,
            calcInterest: calcInterest
        };
        var ctx = interestContextFromOptions(modalBuildOpts);
        var unpaidSales = opts.unpaidSales || [];

        global.Swal.fire({
            title: opts.title || 'Pay All Outstanding',
            html: buildModalHtml(modalBuildOpts),
            width: '480px',
            showCancelButton: true,
            confirmButtonText: 'Process Payment',
            cancelButtonText: 'Exit',
            confirmButtonColor: '#0d9488',
            focusConfirm: false,
            didOpen: function () {
                bindMethodPicker(prefix, function (method) {
                    if (method === 'mixed') {
                        var amt = parseFloat(elVal(prefix + 'Amount', 'value')) || totalWithInterest(balance, ctx);
                        var half = (amt / 2).toFixed(2);
                        var cashEl = document.getElementById(prefix + 'Cash');
                        var eftEl = document.getElementById(prefix + 'Eft');
                        if (cashEl && !cashEl.dataset.touched) {
                            cashEl.value = half;
                        }
                        if (eftEl && !eftEl.dataset.touched) {
                            eftEl.value = (amt - parseFloat(half)).toFixed(2);
                        }
                        updateMixedTotal(prefix);
                    }
                });

                bindPaymentAmountInterestSync(prefix, ctx);

                var amountInput = document.getElementById(prefix + 'Amount');
                if (amountInput) {
                    amountInput.addEventListener('input', function () {
                        var amt = parseFloat(this.value) || 0;
                        var methodEl = document.querySelector('input[name="' + prefix + '_method"]:checked');
                        if (methodEl && methodEl.value === 'mixed') {
                            var half = (amt / 2).toFixed(2);
                            var cashEl = document.getElementById(prefix + 'Cash');
                            var eftEl = document.getElementById(prefix + 'Eft');
                            if (cashEl && !cashEl.dataset.touched) {
                                cashEl.value = half;
                            }
                            if (eftEl && !eftEl.dataset.touched) {
                                eftEl.value = (amt - parseFloat(half)).toFixed(2);
                            }
                            updateMixedTotal(prefix);
                        }
                    });
                }

                ['Cash', 'Eft'].forEach(function (suffix) {
                    var el = document.getElementById(prefix + suffix);
                    if (el) {
                        el.addEventListener('input', function () {
                            this.dataset.touched = '1';
                            updateMixedTotal(prefix);
                        });
                    }
                });
            },
            preConfirm: function () {
                return validateModal(prefix, balance, calcInterest, modalBuildOpts);
            }
        }).then(function (result) {
            if (!result.isConfirmed || !result.value) {
                return;
            }
            var payload = result.value;
            var payments = allocatePaymentsOldestFirst(unpaidSales, payload.amount);
            if (payments.length === 0) {
                global.Swal.fire({ icon: 'error', title: 'Payment Failed', text: 'No outstanding transactions to pay.' });
                return;
            }
            submitBulkPayment(opts.formSelector || '#creditBookPayAllForm', Object.assign({}, payload, {
                creditorId: opts.creditorId,
                payments: payments
            }), opts);
        });
    }

    function initPayAllButtons(options) {
        options = options || {};
        document.querySelectorAll('.credit-pay-all-btn').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                var unpaidSales = [];
                try {
                    unpaidSales = JSON.parse(btn.getAttribute('data-unpaid') || '[]');
                } catch (err) {}
                openPayAllModal(Object.assign({}, options, {
                    creditorId: parseInt(btn.getAttribute('data-creditor-id'), 10),
                    balance: parseFloat(btn.getAttribute('data-balance')) || 0,
                    unpaidSales: unpaidSales,
                    postUrl: options.postUrlBase
                        ? options.postUrlBase + parseInt(btn.getAttribute('data-creditor-id'), 10)
                        : ('credit-transactions.php?creditor_id=' + parseInt(btn.getAttribute('data-creditor-id'), 10))
                }));
            });
        });
    }

    function openPaymentModal(opts) {
        if (!global.Swal) {
            return;
        }
        var prefix = opts.prefix || 'csp';
        var balance = parseFloat(opts.balance) || 0;
        var calcInterest = opts.calcInterest || function () { return 0; };
        var modalBuildOpts = {
            balance: balance,
            prefix: prefix,
            walletProviders: opts.walletProviders || [],
            interestEnabled: opts.interestEnabled,
            interestRate: opts.interestRate,
            interestLabel: opts.interestLabel,
            calcInterest: calcInterest
        };
        var ctx = interestContextFromOptions(modalBuildOpts);

        global.Swal.fire({
            title: opts.title || 'Make Payment',
            html: buildModalHtml(modalBuildOpts),
            width: '480px',
            showCancelButton: true,
            confirmButtonText: 'Process Payment',
            cancelButtonText: 'Exit',
            confirmButtonColor: '#0d9488',
            focusConfirm: false,
            didOpen: function () {
                bindMethodPicker(prefix, function (method) {
                    if (method === 'mixed') {
                        var amt = parseFloat(elVal(prefix + 'Amount', 'value')) || totalWithInterest(balance, ctx);
                        var half = (amt / 2).toFixed(2);
                        var cashEl = document.getElementById(prefix + 'Cash');
                        var eftEl = document.getElementById(prefix + 'Eft');
                        if (cashEl && !cashEl.dataset.touched) {
                            cashEl.value = half;
                        }
                        if (eftEl && !eftEl.dataset.touched) {
                            eftEl.value = (amt - parseFloat(half)).toFixed(2);
                        }
                        updateMixedTotal(prefix);
                    }
                });

                bindPaymentAmountInterestSync(prefix, ctx);

                var amountInput = document.getElementById(prefix + 'Amount');
                if (amountInput) {
                    amountInput.addEventListener('input', function () {
                        var amt = parseFloat(this.value) || 0;
                        var methodEl = document.querySelector('input[name="' + prefix + '_method"]:checked');
                        if (methodEl && methodEl.value === 'mixed') {
                            var half = (amt / 2).toFixed(2);
                            var cashEl = document.getElementById(prefix + 'Cash');
                            var eftEl = document.getElementById(prefix + 'Eft');
                            if (cashEl && !cashEl.dataset.touched) {
                                cashEl.value = half;
                            }
                            if (eftEl && !eftEl.dataset.touched) {
                                eftEl.value = (amt - parseFloat(half)).toFixed(2);
                            }
                            updateMixedTotal(prefix);
                        }
                    });
                }

                ['Cash', 'Eft'].forEach(function (suffix) {
                    var el = document.getElementById(prefix + suffix);
                    if (el) {
                        el.addEventListener('input', function () {
                            this.dataset.touched = '1';
                            updateMixedTotal(prefix);
                        });
                    }
                });
            },
            preConfirm: function () {
                return validateModal(prefix, balance, calcInterest, modalBuildOpts);
            }
        }).then(function (result) {
            if (result.isConfirmed && result.value) {
                var payload = result.value;
                payload.saleId = opts.saleId;
                submitPayment(opts.formSelector || '#creditSalePaymentForm', payload, opts);
            }
        });
    }

    function initPayButtons(options) {
        options = options || {};
        document.querySelectorAll('.credit-pay-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                openPaymentModal(Object.assign({}, options, {
                    saleId: btn.getAttribute('data-sale-id'),
                    balance: parseFloat(btn.getAttribute('data-balance')) || 0
                }));
            });
        });
    }

    global.CreditSalePayment = Object.assign({}, global.CreditSalePayment || {}, {
        version: CREDIT_SALE_PAYMENT_VERSION,
        formatMoney: formatMoney,
        methodPickerHtml: methodPickerHtml,
        bindMethodPicker: bindMethodPicker,
        buildModalHtml: buildModalHtml,
        validateModal: validateModal,
        allocatePaymentsOldestFirst: allocatePaymentsOldestFirst,
        openPaymentModal: openPaymentModal,
        openPayAllModal: openPayAllModal,
        submitPayment: submitPayment,
        submitBulkPayment: submitBulkPayment,
        initPayButtons: initPayButtons,
        initPayAllButtons: initPayAllButtons
    });
})(typeof window !== 'undefined' ? window : globalThis);
(function (global) {
    'use strict';

    var CREDIT_SALE_PAYMENT_VERSION = 4;

    function formatMoney(n) {
        return (parseFloat(n) || 0).toFixed(2);
    }

    function roundMoney(n) {
        return Math.round((parseFloat(n) || 0) * 100) / 100;
    }

    function interestContextFromOptions(options) {
        options = options || {};
        return {
            enabled: !!options.interestEnabled,
            rate: parseFloat(options.interestRate) || 0,
            calcInterest: typeof options.calcInterest === 'function'
                ? options.calcInterest
                : function () { return 0; }
        };
    }

    function totalWithInterest(principal, ctx) {
        var p = parseFloat(principal) || 0;
        if (!ctx || !ctx.enabled) {
            return roundMoney(p);
        }
        return roundMoney(p * (1 + ctx.rate));
    }

    function principalFromTendered(tendered, ctx) {
        var t = parseFloat(tendered) || 0;
        if (t <= 0) {
            return 0;
        }
        if (!ctx || !ctx.enabled) {
            return t;
        }
        return Math.round((t / (1 + ctx.rate)) * 100) / 100;
    }

    function interestFromTendered(tendered, ctx) {
        if (!ctx || !ctx.enabled) {
            return ctx ? ctx.calcInterest(tendered) : 0;
        }
        return ctx.calcInterest(principalFromTendered(tendered, ctx));
    }

    function elVal(id, prop) {
        var node = document.getElementById(id);
        if (!node) {
            return prop === 'checked' ? false : '';
        }
        return node[prop];
    }

    function walletOptionsHtml(providers, selected) {
        selected = selected || (providers[0] || '');
        return (providers || []).map(function (p) {
            var sel = p === selected ? ' selected' : '';
            return '<option value="' + p + '"' + sel + '>' + p + '</option>';
        }).join('');
    }

    /** Inline Lucide SVGs — same markup view-tab renders for banknote, credit-card, wallet */
    function lucideSvg(name, inner) {
        return '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" data-lucide="' + name + '" class="lucide lucide-' + name + ' w-5 h-5 text-gray-600" aria-hidden="true">' + inner + '</svg>';
    }

    function methodIconSvg(type) {
        if (type === 'eft') {
            return lucideSvg('credit-card', '<rect width="20" height="14" x="2" y="5" rx="2"></rect><line x1="2" x2="22" y1="10" y2="10"></line>');
        }
        if (type === 'mixed') {
            return lucideSvg('wallet', '<path d="M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1"></path><path d="M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4"></path>');
        }
        return lucideSvg('banknote', '<rect width="20" height="12" x="2" y="6" rx="2"></rect><circle cx="12" cy="12" r="2"></circle><path d="M6 12h.01M18 12h.01"></path>');
    }

    function methodPickerHtml(prefix) {
        prefix = prefix || 'csp';
        return '<div class="mb-3">' +
            '<label class="text-left text-sm font-medium text-gray-700 mb-2 block">Payment Method</label>' +
            '<div class="grid grid-cols-3 gap-2">' +
            '<input type="radio" name="' + prefix + '_method" id="' + prefix + '_cash" value="cash" class="hidden" checked>' +
            '<label for="' + prefix + '_cash" class="csp-method-label flex flex-col items-center justify-center gap-1.5 p-3 border-2 border-gray-300 rounded-lg cursor-pointer hover:border-teal-500 hover:bg-teal-50 text-center">' +
            methodIconSvg('cash') + '<span class="text-sm font-medium">Cash</span></label>' +
            '<input type="radio" name="' + prefix + '_method" id="' + prefix + '_eft" value="eft" class="hidden">' +
            '<label for="' + prefix + '_eft" class="csp-method-label flex flex-col items-center justify-center gap-1.5 p-3 border-2 border-gray-300 rounded-lg cursor-pointer hover:border-teal-500 hover:bg-teal-50 text-center">' +
            methodIconSvg('eft') + '<span class="text-sm font-medium">EFT</span></label>' +
            '<input type="radio" name="' + prefix + '_method" id="' + prefix + '_mixed" value="mixed" class="hidden">' +
            '<label for="' + prefix + '_mixed" class="csp-method-label flex flex-col items-center justify-center gap-1.5 p-3 border-2 border-gray-300 rounded-lg cursor-pointer hover:border-teal-500 hover:bg-teal-50 text-center">' +
            methodIconSvg('mixed') + '<span class="text-sm font-medium">Mixed</span></label>' +
            '</div></div>';
    }

    function bindMethodPicker(prefix, onChange) {
        prefix = prefix || 'csp';
        var eftFields = document.getElementById(prefix + '_eftFields');
        var mixedFields = document.getElementById(prefix + '_mixedFields');

        function sync() {
            var selected = document.querySelector('input[name="' + prefix + '_method"]:checked');
            var method = selected ? selected.value : 'cash';
            document.querySelectorAll('label[for^="' + prefix + '_"]').forEach(function (lbl) {
                if (lbl.classList.contains('csp-method-label')) {
                    lbl.classList.remove('border-teal-500', 'bg-teal-50');
                    lbl.classList.add('border-gray-300');
                }
            });
            if (selected) {
                var activeLabel = document.querySelector('label[for="' + selected.id + '"]');
                if (activeLabel) {
                    activeLabel.classList.add('border-teal-500', 'bg-teal-50');
                    activeLabel.classList.remove('border-gray-300');
                }
            }
            if (eftFields) {
                eftFields.classList.toggle('hidden', method === 'cash');
            }
            if (mixedFields) {
                mixedFields.classList.toggle('hidden', method !== 'mixed');
            }
            if (typeof onChange === 'function') {
                onChange(method);
            }
        }

        document.querySelectorAll('input[name="' + prefix + '_method"]').forEach(function (radio) {
            radio.addEventListener('change', sync);
        });
        sync();
    }

    function buildModalHtml(options) {
        var principalBalance = parseFloat(options.balance) || 0;
        var prefix = options.prefix || 'csp';
        var providers = options.walletProviders || [];
        var interestLabel = options.interestLabel || 'Interest';
        var ctx = interestContextFromOptions(options);
        var totalDue = totalWithInterest(principalBalance, ctx);
        var interestAmount = interestFromTendered(totalDue, ctx);
        var dateHtml = global.CreditPaymentDate
            ? global.CreditPaymentDate.swalDateFieldHtml(prefix + 'PaymentDate', prefix + 'PaymentDateTime')
            : '';

        var balanceHeading = ctx.enabled
            ? '<p class="text-center text-lg font-semibold text-gray-800 mb-1">Total due (incl. interest): N$' + formatMoney(totalDue) + '</p>' +
            '<p class="text-center text-sm text-gray-500 mb-4">Principal N$' + formatMoney(principalBalance) +
            ' · ' + interestLabel + ' N$' + formatMoney(interestAmount) + '</p>'
            : '<p class="text-center text-lg font-semibold text-gray-800 mb-4">Balance: N$' + formatMoney(principalBalance) + '</p>';

        var amountLabel = ctx.enabled ? 'Total to pay (incl. interest)' : 'Payment Amount';

        return '<div class="text-left">' +
            balanceHeading +
            methodPickerHtml(prefix) +
            '<div class="space-y-3">' +
            '<div>' +
            '<label class="text-sm font-medium text-gray-700 mb-1 block">' + amountLabel + '</label>' +
            '<input id="' + prefix + 'Amount" type="number" step="0.01" min="0.01" max="' + totalDue + '" value="' + formatMoney(totalDue) + '" ' +
            'class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm focus:ring-2 focus:ring-teal-500 focus:border-teal-500">' +
            '</div>' +
            '<div id="' + prefix + '_eftFields" class="hidden space-y-3">' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">Wallet Provider</label>' +
            '<select id="' + prefix + 'Wallet" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm">' +
            walletOptionsHtml(providers) + '</select></div>' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">Reference <span class="text-gray-400">(optional)</span></label>' +
            '<input id="' + prefix + 'Ref" type="text" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm" placeholder="Transaction reference"></div>' +
            '</div>' +
            '<div id="' + prefix + '_mixedFields" class="hidden space-y-3">' +
            '<div class="grid grid-cols-2 gap-3">' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">Cash (N$)</label>' +
            '<input id="' + prefix + 'Cash" type="number" step="0.01" min="0" value="0" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"></div>' +
            '<div><label class="text-sm font-medium text-gray-700 mb-1 block">EFT (N$)</label>' +
            '<input id="' + prefix + 'Eft" type="number" step="0.01" min="0" value="0" class="w-full px-3 py-2 border border-gray-300 rounded-md text-sm"></div>' +
            '</div>' +
            '<p class="text-xs text-gray-600">Tendered: <span id="' + prefix + 'MixedTotal" class="font-semibold">N$0.00</span></p>' +
            '</div>' +
            (ctx.enabled
                ? '<div class="bg-amber-50 border border-amber-200 rounded-md p-3 space-y-1">' +
                '<div class="flex justify-between items-center"><span class="text-sm font-medium text-amber-800">' + interestLabel + ' (included):</span>' +
                '<span id="' + prefix + 'Interest" class="text-sm font-bold text-amber-900">N$' + formatMoney(interestAmount) + '</span></div>' +
                '<div class="flex justify-between items-center text-xs text-amber-900/80">' +
                '<span>Principal portion:</span><span id="' + prefix + 'Principal">N$' + formatMoney(principalBalance) + '</span></div></div>'
                : '') +
            dateHtml +
            '</div></div>';
    }

    function updateMixedTotal(prefix) {
        var cash = parseFloat(elVal(prefix + 'Cash', 'value')) || 0;
        var eft = parseFloat(elVal(prefix + 'Eft', 'value')) || 0;
        var el = document.getElementById(prefix + 'MixedTotal');
        if (el) {
            el.textContent = 'N$' + formatMoney(cash + eft);
        }
    }

    function validateModal(prefix, principalBalance, calcInterest, modalOpts) {
        modalOpts = modalOpts || {};
        var ctx = interestContextFromOptions(Object.assign({}, modalOpts, { calcInterest: calcInterest }));
        var methodEl = document.querySelector('input[name="' + prefix + '_method"]:checked');
        var method = methodEl ? methodEl.value : 'cash';
        var tendered = parseFloat(elVal(prefix + 'Amount', 'value')) || 0;
        var maxTender = totalWithInterest(principalBalance, ctx);
        var paymentDate = elVal(prefix + 'PaymentDate', 'value') || '';
        var paymentTime = elVal(prefix + 'PaymentDateTime', 'value') || '';

        if (!tendered || tendered <= 0 || roundMoney(tendered) > maxTender) {
            if (global.Swal) {
                global.Swal.showValidationMessage('Enter a valid amount up to N$' + formatMoney(maxTender));
            }
            return false;
        }

        var amount = principalFromTendered(tendered, ctx);
        if (roundMoney(amount) > roundMoney(principalBalance)) {
            if (global.Swal) {
                global.Swal.showValidationMessage('Payment exceeds the outstanding balance.');
            }
            return false;
        }
        if (!paymentDate) {
            if (global.Swal) {
                global.Swal.showValidationMessage('Please select a payment date.');
            }
            return false;
        }

        var walletProvider = elVal(prefix + 'Wallet', 'value') || '';
        var transactionRef = elVal(prefix + 'Ref', 'value') || '';
        var cashAmount = 0;
        var eftAmount = 0;

        if (method === 'mixed') {
            cashAmount = parseFloat(elVal(prefix + 'Cash', 'value')) || 0;
            eftAmount = parseFloat(elVal(prefix + 'Eft', 'value')) || 0;
            if (cashAmount <= 0 || eftAmount <= 0) {
                if (global.Swal) {
                    global.Swal.showValidationMessage('Mixed payment requires both cash and EFT amounts.');
                }
                return false;
            }
            if (cashAmount + eftAmount + 0.001 < tendered) {
                if (global.Swal) {
                    global.Swal.showValidationMessage('Cash + EFT must cover the total to pay.');
                }
                return false;
            }
        }

        return {
            method: method,
            amount: amount,
            tenderedTotal: tendered,
            cashAmount: method === 'mixed' ? cashAmount : (method === 'cash' ? tendered : 0),
            eftAmount: method === 'mixed' ? eftAmount : (method === 'eft' ? tendered : 0),
            walletProvider: walletProvider,
            transactionRef: transactionRef,
            paymentDate: paymentDate,
            paymentTime: paymentTime,
            interest: interestFromTendered(tendered, ctx)
        };
    }

    function bindPaymentAmountInterestSync(prefix, ctx) {
        var amountInput = document.getElementById(prefix + 'Amount');
        var interestEl = document.getElementById(prefix + 'Interest');
        var principalEl = document.getElementById(prefix + 'Principal');
        if (!amountInput) {
            return;
        }
        var sync = function () {
            var tendered = parseFloat(amountInput.value) || 0;
            if (interestEl) {
                interestEl.textContent = 'N$' + formatMoney(interestFromTendered(tendered, ctx));
            }
            if (principalEl) {
                principalEl.textContent = 'N$' + formatMoney(principalFromTendered(tendered, ctx));
            }
        };
        amountInput.addEventListener('input', sync);
        sync();
    }

    function showPaymentSuccess(data, options) {
        options = options || {};
        var footer = options.footerHtml || (
            '<div style="display:flex;align-items:center;justify-content:center;width:100%;">' +
            '<input type="checkbox" id="printReceiptCheckbox" style="transform:scale(1.2);margin-right:8px;">' +
            '<label for="printReceiptCheckbox" style="font-size:1.05em;cursor:pointer;">Print receipt</label></div>'
        );

        return global.Swal.fire({
            icon: 'success',
            title: 'Payment Successful!',
            footer: footer,
            confirmButtonText: 'OK',
            allowOutsideClick: false
        }).then(function (result) {
            if (!result.isConfirmed) {
                return;
            }
            var printReceipt = elVal('printReceiptCheckbox', 'checked');
            if (printReceipt && data.receipt_data) {
                var receiptUrl = options.receiptUrl || 'receipt.php';
                if (typeof jQuery !== 'undefined') {
                    jQuery.ajax({
                        url: receiptUrl,
                        method: 'POST',
                        contentType: 'application/json',
                        data: JSON.stringify(data.receipt_data),
                        complete: function () {
                            window.location.reload();
                        }
                    });
                } else {
                    fetch(receiptUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(data.receipt_data)
                    }).finally(function () {
                        window.location.reload();
                    });
                }
            } else {
                window.location.reload();
            }
        });
    }

    function submitPayment(formSelector, payload, options) {
        options = options || {};
        var form = document.querySelector(formSelector);
        if (!form) {
            return Promise.reject(new Error('Payment form not found'));
        }

        form.querySelector('[name="sale_id"]').value = payload.saleId;
        form.querySelector('[name="payment_amount"]').value = payload.amount;
        form.querySelector('[name="payment_method"]').value = payload.method;
        form.querySelector('[name="cash_amount"]').value = payload.cashAmount || 0;
        form.querySelector('[name="eft_amount"]').value = payload.eftAmount || 0;
        form.querySelector('[name="wallet_provider"]').value = payload.walletProvider || '';
        form.querySelector('[name="transaction_ref"]').value = payload.transactionRef || '';
        var interestInput = form.querySelector('[name="interest_amount"]');
        if (interestInput) {
            interestInput.value = payload.interest || 0;
        }

        var submitFn = function () {
            if (global.beginFormSubmit && !global.beginFormSubmit(form)) {
                return;
            }
            var postUrl = options.postUrl || form.getAttribute('action') || window.location.pathname;
            var ajaxData = typeof jQuery !== 'undefined' ? jQuery(form).serialize() : null;

            var handleResponse = function (data) {
                if (!data.success) {
                    if (global.ModalSubmitGuard) {
                        global.ModalSubmitGuard.end(form);
                    }
                    global.Swal.fire({ icon: 'error', title: 'Payment Failed', text: data.message || 'Unknown error.' });
                    return;
                }
                if (data.open_drawer && typeof options.openCashDrawer === 'function') {
                    options.openCashDrawer();
                }
                showPaymentSuccess(data, options);
            };

            if (ajaxData !== null) {
                jQuery.ajax({
                    url: postUrl,
                    method: 'POST',
                    data: ajaxData,
                    success: function (response) {
                        var data;
                        try {
                            data = typeof response === 'string' ? JSON.parse(response) : response;
                        } catch (e) {
                            if (global.ModalSubmitGuard) {
                                global.ModalSubmitGuard.end(form);
                            }
                            global.Swal.fire({ icon: 'error', title: 'Error', text: 'Invalid server response.' });
                            return;
                        }
                        handleResponse(data);
                    },
                    error: function (xhr) {
                        if (global.ModalSubmitGuard) {
                            global.ModalSubmitGuard.end(form);
                        }
                        var message = 'Failed to process payment.';
                        try {
                            var err = JSON.parse(xhr.responseText || '{}');
                            if (err.message) {
                                message = err.message;
                            }
                        } catch (e) {}
                        global.Swal.fire({ icon: 'error', title: 'Error', text: message });
                    }
                });
            }
        };

        if (global.CreditPaymentDate && typeof global.CreditPaymentDate.runAuthorizedCreditPayment === 'function') {
            return global.CreditPaymentDate.runAuthorizedCreditPayment(formSelector, payload.paymentDate, submitFn, payload.paymentTime);
        }

        var dateEl = form.querySelector('[name="payment_date"]');
        var timeEl = form.querySelector('[name="payment_time"]');
        if (dateEl) {
            dateEl.value = payload.paymentDate;
        }
        if (timeEl) {
            timeEl.value = payload.paymentTime || '';
        }
        submitFn();
    }

    function allocatePaymentsOldestFirst(unpaidSales, totalAmount) {
        var remaining = parseFloat(totalAmount) || 0;
        var payments = [];
        (unpaidSales || []).forEach(function (sale) {
            if (remaining <= 0.001) {
                return;
            }
            var max = parseFloat(sale.amount) || 0;
            var pay = Math.min(Math.max(remaining, 0), max);
            if (pay > 0.001) {
                payments.push({
                    sale_id: parseInt(sale.sale_id, 10),
                    amount: Math.round(pay * 100) / 100
                });
                remaining -= pay;
            }
        });
        return payments;
    }

    function submitBulkPayment(formSelector, payload, options) {
        options = options || {};
        var form = document.querySelector(formSelector);
        if (!form) {
            return Promise.reject(new Error('Bulk payment form not found'));
        }

        var creditorField = form.querySelector('[name="creditor_id"]');
        if (creditorField) {
            creditorField.value = payload.creditorId;
        }
        form.querySelector('[name="bulk_payments"]').value = JSON.stringify(payload.payments || []);
        form.querySelector('[name="payment_method"]').value = payload.method;
        form.querySelector('[name="cash_amount"]').value = payload.cashAmount || 0;
        form.querySelector('[name="eft_amount"]').value = payload.eftAmount || 0;
        form.querySelector('[name="transaction_ref"]').value = payload.transactionRef || '';
        form.querySelector('[name="wallet_provider"]').value = payload.walletProvider || '';

        var postUrl = options.postUrl || ('credit-transactions.php?creditor_id=' + payload.creditorId);

        var submitFn = function () {
            if (global.beginFormSubmit && !global.beginFormSubmit(form)) {
                return;
            }
            var ajaxData = typeof jQuery !== 'undefined' ? jQuery(form).serialize() : null;
            var handleResponse = function (data) {
                if (!data.success) {
                    if (global.ModalSubmitGuard) {
                        global.ModalSubmitGuard.end(form);
                    }
                    global.Swal.fire({ icon: 'error', title: 'Payment Failed', text: data.message || 'Unknown error.' });
                    return;
                }
                if ((payload.method === 'cash' || (payload.method === 'mixed' && (payload.cashAmount || 0) > 0)) &&
                    typeof options.openCashDrawer === 'function') {
                    options.openCashDrawer();
                }
                var footer = options.footerHtml || (
                    '<div style="display:flex;align-items:center;justify-content:center;width:100%;">' +
                    '<input type="checkbox" id="printBulkReceiptCheckbox" style="transform:scale(1.2);margin-right:8px;">' +
                    '<label for="printBulkReceiptCheckbox" style="font-size:1.05em;cursor:pointer;">Print receipt</label></div>'
                );
                global.Swal.fire({
                    icon: 'success',
                    title: 'Payment Successful!',
                    html: '<p class="text-gray-600">Paid <strong>N$' + formatMoney(data.total_paid) +
                        '</strong> across <strong>' + (data.transactions_count || 0) + '</strong> transaction(s).</p>',
                    footer: footer,
                    confirmButtonText: 'OK',
                    allowOutsideClick: false
                }).then(function (result) {
                    if (!result.isConfirmed) {
                        window.location.reload();
                        return;
                    }
                    var printReceipt = elVal('printBulkReceiptCheckbox', 'checked');
                    if (printReceipt && data.receipt_data) {
                        var receiptUrl = options.receiptUrl || 'receipt.php';
                        if (typeof jQuery !== 'undefined') {
                            jQuery.ajax({
                                url: receiptUrl,
                                method: 'POST',
                                contentType: 'application/json',
                                data: JSON.stringify(data.receipt_data),
                                complete: function () {
                                    window.location.reload();
                                }
                            });
                        } else {
                            fetch(receiptUrl, {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify(data.receipt_data)
                            }).finally(function () {
                                window.location.reload();
                            });
                        }
                    } else {
                        window.location.reload();
                    }
                });
            };

            if (ajaxData !== null) {
                jQuery.ajax({
                    url: postUrl,
                    method: 'POST',
                    data: ajaxData,
                    success: function (response) {
                        var data;
                        try {
                            data = typeof response === 'string' ? JSON.parse(response) : response;
                        } catch (e) {
                            if (global.ModalSubmitGuard) {
                                global.ModalSubmitGuard.end(form);
                            }
                            global.Swal.fire({ icon: 'error', title: 'Error', text: 'Invalid server response.' });
                            return;
                        }
                        handleResponse(data);
                    },
                    error: function (xhr) {
                        if (global.ModalSubmitGuard) {
                            global.ModalSubmitGuard.end(form);
                        }
                        var message = 'Failed to process payment.';
                        try {
                            var err = JSON.parse(xhr.responseText || '{}');
                            if (err.message) {
                                message = err.message;
                            }
                        } catch (e) {}
                        global.Swal.fire({ icon: 'error', title: 'Error', text: message });
                    }
                });
            }
        };

        if (global.CreditPaymentDate && typeof global.CreditPaymentDate.runAuthorizedCreditPayment === 'function') {
            return global.CreditPaymentDate.runAuthorizedCreditPayment(formSelector, payload.paymentDate, submitFn, payload.paymentTime);
        }

        var dateEl = form.querySelector('[name="payment_date"]');
        var timeEl = form.querySelector('[name="payment_time"]');
        if (dateEl) {
            dateEl.value = payload.paymentDate;
        }
        if (timeEl) {
            timeEl.value = payload.paymentTime || '';
        }
        submitFn();
    }

    function openPayAllModal(opts) {
        if (!global.Swal) {
            return;
        }
        var prefix = opts.prefix || 'csp';
        var balance = parseFloat(opts.balance) || 0;
        var calcInterest = opts.calcInterest || function () { return 0; };
        var modalBuildOpts = {
            balance: balance,
            prefix: prefix,
            walletProviders: opts.walletProviders || [],
            interestEnabled: opts.interestEnabled,
            interestRate: opts.interestRate,
            interestLabel: opts.interestLabel,
            calcInterest: calcInterest
        };
        var ctx = interestContextFromOptions(modalBuildOpts);
        var unpaidSales = opts.unpaidSales || [];

        global.Swal.fire({
            title: opts.title || 'Pay All Outstanding',
            html: buildModalHtml(modalBuildOpts),
            width: '480px',
            showCancelButton: true,
            confirmButtonText: 'Process Payment',
            cancelButtonText: 'Exit',
            confirmButtonColor: '#0d9488',
            focusConfirm: false,
            didOpen: function () {
                bindMethodPicker(prefix, function (method) {
                    if (method === 'mixed') {
                        var amt = parseFloat(elVal(prefix + 'Amount', 'value')) || totalWithInterest(balance, ctx);
                        var half = (amt / 2).toFixed(2);
                        var cashEl = document.getElementById(prefix + 'Cash');
                        var eftEl = document.getElementById(prefix + 'Eft');
                        if (cashEl && !cashEl.dataset.touched) {
                            cashEl.value = half;
                        }
                        if (eftEl && !eftEl.dataset.touched) {
                            eftEl.value = (amt - parseFloat(half)).toFixed(2);
                        }
                        updateMixedTotal(prefix);
                    }
                });

                bindPaymentAmountInterestSync(prefix, ctx);

                var amountInput = document.getElementById(prefix + 'Amount');
                if (amountInput) {
                    amountInput.addEventListener('input', function () {
                        var amt = parseFloat(this.value) || 0;
                        var methodEl = document.querySelector('input[name="' + prefix + '_method"]:checked');
                        if (methodEl && methodEl.value === 'mixed') {
                            var half = (amt / 2).toFixed(2);
                            var cashEl = document.getElementById(prefix + 'Cash');
                            var eftEl = document.getElementById(prefix + 'Eft');
                            if (cashEl && !cashEl.dataset.touched) {
                                cashEl.value = half;
                            }
                            if (eftEl && !eftEl.dataset.touched) {
                                eftEl.value = (amt - parseFloat(half)).toFixed(2);
                            }
                            updateMixedTotal(prefix);
                        }
                    });
                }

                ['Cash', 'Eft'].forEach(function (suffix) {
                    var el = document.getElementById(prefix + suffix);
                    if (el) {
                        el.addEventListener('input', function () {
                            this.dataset.touched = '1';
                            updateMixedTotal(prefix);
                        });
                    }
                });
            },
            preConfirm: function () {
                return validateModal(prefix, balance, calcInterest, modalBuildOpts);
            }
        }).then(function (result) {
            if (!result.isConfirmed || !result.value) {
                return;
            }
            var payload = result.value;
            var payments = allocatePaymentsOldestFirst(unpaidSales, payload.amount);
            if (payments.length === 0) {
                global.Swal.fire({ icon: 'error', title: 'Payment Failed', text: 'No outstanding transactions to pay.' });
                return;
            }
            submitBulkPayment(opts.formSelector || '#creditBookPayAllForm', Object.assign({}, payload, {
                creditorId: opts.creditorId,
                payments: payments
            }), opts);
        });
    }

    function initPayAllButtons(options) {
        options = options || {};
        document.querySelectorAll('.credit-pay-all-btn').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                var unpaidSales = [];
                try {
                    unpaidSales = JSON.parse(btn.getAttribute('data-unpaid') || '[]');
                } catch (err) {}
                openPayAllModal(Object.assign({}, options, {
                    creditorId: parseInt(btn.getAttribute('data-creditor-id'), 10),
                    balance: parseFloat(btn.getAttribute('data-balance')) || 0,
                    unpaidSales: unpaidSales,
                    postUrl: options.postUrlBase
                        ? options.postUrlBase + parseInt(btn.getAttribute('data-creditor-id'), 10)
                        : ('credit-transactions.php?creditor_id=' + parseInt(btn.getAttribute('data-creditor-id'), 10))
                }));
            });
        });
    }

    function openPaymentModal(opts) {
        if (!global.Swal) {
            return;
        }
        var prefix = opts.prefix || 'csp';
        var balance = parseFloat(opts.balance) || 0;
        var calcInterest = opts.calcInterest || function () { return 0; };
        var modalBuildOpts = {
            balance: balance,
            prefix: prefix,
            walletProviders: opts.walletProviders || [],
            interestEnabled: opts.interestEnabled,
            interestRate: opts.interestRate,
            interestLabel: opts.interestLabel,
            calcInterest: calcInterest
        };
        var ctx = interestContextFromOptions(modalBuildOpts);

        global.Swal.fire({
            title: opts.title || 'Make Payment',
            html: buildModalHtml(modalBuildOpts),
            width: '480px',
            showCancelButton: true,
            confirmButtonText: 'Process Payment',
            cancelButtonText: 'Exit',
            confirmButtonColor: '#0d9488',
            focusConfirm: false,
            didOpen: function () {
                bindMethodPicker(prefix, function (method) {
                    if (method === 'mixed') {
                        var amt = parseFloat(elVal(prefix + 'Amount', 'value')) || totalWithInterest(balance, ctx);
                        var half = (amt / 2).toFixed(2);
                        var cashEl = document.getElementById(prefix + 'Cash');
                        var eftEl = document.getElementById(prefix + 'Eft');
                        if (cashEl && !cashEl.dataset.touched) {
                            cashEl.value = half;
                        }
                        if (eftEl && !eftEl.dataset.touched) {
                            eftEl.value = (amt - parseFloat(half)).toFixed(2);
                        }
                        updateMixedTotal(prefix);
                    }
                });

                bindPaymentAmountInterestSync(prefix, ctx);

                var amountInput = document.getElementById(prefix + 'Amount');
                if (amountInput) {
                    amountInput.addEventListener('input', function () {
                        var amt = parseFloat(this.value) || 0;
                        var methodEl = document.querySelector('input[name="' + prefix + '_method"]:checked');
                        if (methodEl && methodEl.value === 'mixed') {
                            var half = (amt / 2).toFixed(2);
                            var cashEl = document.getElementById(prefix + 'Cash');
                            var eftEl = document.getElementById(prefix + 'Eft');
                            if (cashEl && !cashEl.dataset.touched) {
                                cashEl.value = half;
                            }
                            if (eftEl && !eftEl.dataset.touched) {
                                eftEl.value = (amt - parseFloat(half)).toFixed(2);
                            }
                            updateMixedTotal(prefix);
                        }
                    });
                }

                ['Cash', 'Eft'].forEach(function (suffix) {
                    var el = document.getElementById(prefix + suffix);
                    if (el) {
                        el.addEventListener('input', function () {
                            this.dataset.touched = '1';
                            updateMixedTotal(prefix);
                        });
                    }
                });
            },
            preConfirm: function () {
                return validateModal(prefix, balance, calcInterest, modalBuildOpts);
            }
        }).then(function (result) {
            if (result.isConfirmed && result.value) {
                var payload = result.value;
                payload.saleId = opts.saleId;
                submitPayment(opts.formSelector || '#creditSalePaymentForm', payload, opts);
            }
        });
    }

    function initPayButtons(options) {
        options = options || {};
        document.querySelectorAll('.credit-pay-btn').forEach(function (btn) {
            btn.addEventListener('click', function () {
                openPaymentModal(Object.assign({}, options, {
                    saleId: btn.getAttribute('data-sale-id'),
                    balance: parseFloat(btn.getAttribute('data-balance')) || 0
                }));
            });
        });
    }

    global.CreditSalePayment = Object.assign({}, global.CreditSalePayment || {}, {
        version: CREDIT_SALE_PAYMENT_VERSION,
        formatMoney: formatMoney,
        methodPickerHtml: methodPickerHtml,
        bindMethodPicker: bindMethodPicker,
        buildModalHtml: buildModalHtml,
        validateModal: validateModal,
        allocatePaymentsOldestFirst: allocatePaymentsOldestFirst,
        openPaymentModal: openPaymentModal,
        openPayAllModal: openPayAllModal,
        submitPayment: submitPayment,
        submitBulkPayment: submitBulkPayment,
        initPayButtons: initPayButtons,
        initPayAllButtons: initPayAllButtons
    });
})(typeof window !== 'undefined' ? window : globalThis);
