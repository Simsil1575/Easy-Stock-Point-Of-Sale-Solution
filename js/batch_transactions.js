(function (global) {
    'use strict';

    var CASH_BACK_PROVIDERS = ['Hubbly', 'Hansa', 'Wine', 'Beerhouse', 'Customer'];

    function opsConfig() {
        return global.OPS_BATCH || {};
    }

    function expenseUrl() {
        return opsConfig().expenseUrl || 'process_expense.php';
    }

    function cashbackUrl() {
        return opsConfig().cashbackUrl || 'process_cashback.php';
    }

    function formatMoney(n) {
        return 'N$ ' + (Number(n) || 0).toFixed(2);
    }

    function updateExpenseLinesTotal() {
        var total = 0;
        document.querySelectorAll('#expenseLinesContainer .expense-line-amt').forEach(function (el) {
            var v = parseFloat(el.value);
            if (v > 0) total += v;
        });
        var el = document.getElementById('expenseLinesTotal');
        if (el) el.textContent = formatMoney(total);
    }

    function bindExpenseLineRow(row) {
        if (!row) return;
        row.querySelectorAll('.expense-line-amt').forEach(function (input) {
            input.addEventListener('input', updateExpenseLinesTotal);
        });
        var removeBtn = row.querySelector('.expense-line-remove');
        if (removeBtn) {
            var container = document.getElementById('expenseLinesContainer');
            removeBtn.style.visibility = (container && container.children.length > 1) ? 'visible' : 'hidden';
        }
    }

    function refreshExpenseLineRemoveButtons() {
        var container = document.getElementById('expenseLinesContainer');
        if (!container) return;
        var rows = container.querySelectorAll('.expense-line-row');
        rows.forEach(function (row) {
            var btn = row.querySelector('.expense-line-remove');
            if (btn) btn.style.visibility = rows.length > 1 ? 'visible' : 'hidden';
        });
    }

    function addExpenseLineRow() {
        var tpl = document.getElementById('expenseLineRowTemplate');
        var container = document.getElementById('expenseLinesContainer');
        if (!tpl || !container) return;
        var row = tpl.content.firstElementChild.cloneNode(true);
        container.appendChild(row);
        bindExpenseLineRow(row);
        refreshExpenseLineRemoveButtons();
        updateExpenseLinesTotal();
        var desc = row.querySelector('.expense-line-desc');
        if (desc) desc.focus();
    }

    function removeExpenseLineRow(btn) {
        var container = document.getElementById('expenseLinesContainer');
        if (!container || !btn) return;
        var row = btn.closest('.expense-line-row');
        if (!row) return;
        if (container.children.length <= 1) return;
        row.remove();
        refreshExpenseLineRemoveButtons();
        updateExpenseLinesTotal();
    }

    function resetExpenseLineRows() {
        var container = document.getElementById('expenseLinesContainer');
        if (!container) return;
        container.innerHTML = '';
        addExpenseLineRow();
    }

    function collectExpenseLines() {
        var lines = [];
        document.querySelectorAll('#expenseLinesContainer .expense-line-row').forEach(function (row, index) {
            var description = (row.querySelector('.expense-line-desc') || {}).value || '';
            var amount = parseFloat((row.querySelector('.expense-line-amt') || {}).value || '');
            description = description.trim();
            if (description === '' && (!amount || amount <= 0)) return;
            lines.push({ description: description, amount: amount, _row: index + 1 });
        });
        return lines;
    }

    function attachTerminalRequired(payload) {
        var body = Object.assign({}, payload);
        if (typeof attachTerminalToPayload === 'function') {
            return attachTerminalToPayload(body).then(function (enriched) {
                if (!enriched || !enriched.terminal_mac) {
                    throw new Error(
                        'Terminal not identified on this device. Open Settings, register this POS (terminal name), refresh the page, then try again.'
                    );
                }
                return enriched;
            });
        }
        if (typeof getTerminalInfo === 'function') {
            return getTerminalInfo().then(function (info) {
                if (!info || !info.mac) {
                    throw new Error(
                        'Terminal not identified on this device. Open Settings, register this POS (terminal name), refresh the page, then try again.'
                    );
                }
                body.terminal_mac = info.mac;
                if (info.name) {
                    body.terminal_name = info.name;
                }
                return body;
            });
        }
        return Promise.reject(new Error(
            'Terminal tracking is not loaded. Refresh the page or open cash back from Admin Operations / Home POS.'
        ));
    }

    function postExpensePayload(data) {
        if (typeof postExpense === 'function') {
            return postExpense(expenseUrl(), data);
        }
        return attachTerminalRequired(data).then(function (payload) {
            return fetch(expenseUrl(), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            }).then(function (r) { return r.json(); });
        });
    }

    function mergeExpenseReceiptResponse(result) {
        if (!result) {
            return null;
        }
        var receipt = result.receipt_data || null;
        if (receipt && receipt.is_expense_batch) {
            return receipt;
        }
        var items = result.items || [];
        if (items.length <= 1) {
            if (!receipt && items[0] && items[0].receipt_data) {
                receipt = items[0].receipt_data;
            }
            return receipt;
        }
        if (receipt && receipt.expense_lines && receipt.expense_lines.length) {
            receipt.is_expense_batch = true;
            return receipt;
        }
        var lines = [];
        var total = 0;
        var base = null;
        items.forEach(function (it) {
            var r = it.receipt_data || {};
            if (!base && (r.cashier_username || r.created_at)) {
                base = r;
            }
            var amt = parseFloat(it.amount || r.amount || 0) || 0;
            if (amt <= 0) {
                return;
            }
            total += amt;
            lines.push({
                description: (it.description || r.description || 'Expense').trim(),
                amount: amt,
                cash_transaction_id: it.transaction_id || r.cash_transaction_id || null
            });
        });
        if (!lines.length) {
            return receipt;
        }
        return {
            is_expense_receipt: true,
            is_expense_batch: true,
            print_single_slip: true,
            print_only: true,
            cash_transaction_type: 'cash-out',
            amount: Math.round(total * 100) / 100,
            total: Math.round(total * 100) / 100,
            expense_lines: lines,
            line_count: lines.length,
            description: 'Expenses (' + lines.length + ' lines)',
            is_refund: false,
            is_expense_copy: false,
            cashier_username: (base && base.cashier_username) || '',
            created_at: (base && base.created_at) || null,
            payment_method: 'cash'
        };
    }

    function printExpenseReceipts(result) {
        if (typeof handleCashTransactionReceiptCompleted !== 'function') {
            return Promise.resolve();
        }
        var receipt = mergeExpenseReceiptResponse(result);
        if (!receipt) {
            return Promise.resolve();
        }
        return handleCashTransactionReceiptCompleted({
            receipt_data: receipt,
            print_single_receipt: !!(result && result.print_single_receipt) || !!receipt.is_expense_batch
        });
    }

    function processExpense(event) {
        event.preventDefault();
        var form = event.target;
        if (typeof beginFormSubmit === 'function' && !beginFormSubmit(form)) {
            return;
        }
        var cfg = opsConfig();
        var cashierEl = document.getElementById('expenseCashierId');
        var cashierId = cashierEl ? cashierEl.value : '';
        if (cashierEl && !cashierId) {
            if (typeof ModalSubmitGuard !== 'undefined') ModalSubmitGuard.end(form);
            Swal.fire({ icon: 'warning', title: 'Required', text: 'Select the user to charge this expense to.' });
            return;
        }

        var lines = collectExpenseLines();
        if (!lines.length) {
            if (typeof ModalSubmitGuard !== 'undefined') ModalSubmitGuard.end(form);
            Swal.fire({ icon: 'warning', title: 'Required', text: 'Add at least one expense line.' });
            return;
        }

        for (var i = 0; i < lines.length; i++) {
            var line = lines[i];
            if (!line.description) {
                if (typeof ModalSubmitGuard !== 'undefined') ModalSubmitGuard.end(form);
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Enter description on row ' + line._row + '.' });
                return;
            }
            if (!line.amount || line.amount <= 0) {
                if (typeof ModalSubmitGuard !== 'undefined') ModalSubmitGuard.end(form);
                Swal.fire({ icon: 'warning', title: 'Required', text: 'Enter a valid amount on row ' + line._row + '.' });
                return;
            }
        }

        var payload = {
            date: document.getElementById('expenseDate').value,
            time: document.getElementById('expenseTime').value,
            items: lines.map(function (l) { return { description: l.description, amount: l.amount }; })
        };
        if (cashierId) payload.cashier_id = cashierId;

        postExpensePayload(payload)
            .then(function (result) {
                if (!result || !result.success) {
                    if (typeof ModalSubmitGuard !== 'undefined') ModalSubmitGuard.end(form);
                    Swal.fire({ icon: 'error', title: 'Error', text: (result && result.message) || 'Failed to record expense' });
                    return;
                }
                return printExpenseReceipts(result).then(function () {
                    var openDrawer = (typeof openCashDrawer === 'function')
                        ? openCashDrawer
                        : (typeof openCashDrawerShared === 'function'
                            ? function () { return openCashDrawerShared(cfg.defaultCashier || ''); }
                            : function () { return Promise.resolve(); });
                    return openDrawer().catch(function () {});
                }).then(function () {
                    var count = result.count || (result.items ? result.items.length : 1);
                    Swal.fire({
                        icon: 'success',
                        title: 'Success',
                        text: result.message || (count > 1 ? 'Expenses recorded.' : 'Expense recorded.'),
                        timer: 2000
                    });
                    closeModal('expenseModal');
                    if (form) form.reset();
                    if (typeof resetExpenseDateTimeFields === 'function') {
                        resetExpenseDateTimeFields();
                    }
                    if (cashierEl && cfg.defaultCashier) {
                        cashierEl.value = cfg.defaultCashier;
                    }
                    resetExpenseLineRows();
                });
            })
            .catch(function () {
                Swal.fire({ icon: 'error', title: 'Error', text: 'An error occurred while recording expense(s).' });
            })
            .finally(function () {
                if (typeof ModalSubmitGuard !== 'undefined') ModalSubmitGuard.end(form);
            });
    }

    function cashBackProviderOptions(selected) {
        return CASH_BACK_PROVIDERS.map(function (p) {
            var sel = p === selected ? ' selected' : '';
            return '<option value="' + p + '"' + sel + '>' + p + '</option>';
        }).join('');
    }

    function cashBackRowHtml(index) {
        return (
            '<div class="cashback-line-row grid grid-cols-12 gap-2 items-center border border-gray-100 rounded-lg p-2 bg-gray-50" data-row="' + index + '">' +
            '<div class="col-span-5">' +
            '<select class="cb-provider w-full px-2 py-2 text-sm border border-gray-200 rounded-lg bg-white">' +
            cashBackProviderOptions('Hubbly') +
            '</select></div>' +
            '<div class="col-span-6 relative">' +
            '<span class="absolute left-2 top-1/2 -translate-y-1/2 text-gray-500 text-xs pointer-events-none">N$</span>' +
            '<input type="number" class="cb-amount w-full pl-8 pr-2 py-2 text-sm border border-gray-200 rounded-lg" min="0" step="0.01" placeholder="0.00">' +
            '</div>' +
            '<div class="col-span-1 flex justify-end">' +
            '<button type="button" class="cb-remove text-gray-400 hover:text-red-600 p-1" title="Remove"><i class="fas fa-times"></i></button>' +
            '</div></div>'
        );
    }

    function bindCashBackDialog() {
        var container = document.getElementById('cashBackLinesContainer');
        if (!container) return;

        function refreshRemove() {
            var rows = container.querySelectorAll('.cashback-line-row');
            rows.forEach(function (row) {
                var btn = row.querySelector('.cb-remove');
                if (btn) btn.style.visibility = rows.length > 1 ? 'visible' : 'hidden';
            });
        }

        container.addEventListener('click', function (e) {
            var btn = e.target.closest('.cb-remove');
            if (!btn) return;
            if (container.children.length <= 1) return;
            btn.closest('.cashback-line-row').remove();
            refreshRemove();
        });

        var addBtn = document.getElementById('cashBackAddLineBtn');
        if (addBtn) {
            addBtn.addEventListener('click', function () {
                container.insertAdjacentHTML('beforeend', cashBackRowHtml(container.children.length + 1));
                refreshRemove();
            });
        }

        refreshRemove();
    }

    function collectCashBackLines() {
        var sharedDate = (document.getElementById('cashBackSharedDate') || {}).value || '';
        var sharedTime = (document.getElementById('cashBackSharedTime') || {}).value || '';
        var items = [];

        document.querySelectorAll('#cashBackLinesContainer .cashback-line-row').forEach(function (row, idx) {
            var amount = parseFloat((row.querySelector('.cb-amount') || {}).value || '');
            var provider = (row.querySelector('.cb-provider') || {}).value || 'Customer';
            if (!amount || amount <= 0) return;
            items.push({
                amount: amount,
                cash_back: amount,
                wallet_provider: provider,
                transaction_date: sharedDate,
                transaction_time: sharedTime,
                _row: idx + 1
            });
        });
        return { items: items, sharedDate: sharedDate, sharedTime: sharedTime };
    }

    function mergeCashBackReceiptResponse(response) {
        if (!response) {
            return null;
        }
        var receipt = response.cash_back_receipt || null;
        if (receipt && receipt.is_cash_back_batch) {
            return receipt;
        }
        var items = response.items || [];
        if (items.length <= 1) {
            if (!receipt && items[0] && items[0].cash_back_receipt) {
                receipt = items[0].cash_back_receipt;
            }
            return receipt;
        }
        if (receipt && receipt.cash_back_lines && receipt.cash_back_lines.length) {
            receipt.is_cash_back_batch = true;
            return receipt;
        }
        var lines = [];
        var total = 0;
        var base = null;
        items.forEach(function (it) {
            var r = it.cash_back_receipt || {};
            if (!base && r.cashier_username) {
                base = r;
            }
            var amt = parseFloat(it.amount || r.amount || 0) || 0;
            if (amt <= 0) {
                return;
            }
            total += amt;
            lines.push({
                wallet_provider: it.wallet_provider || r.wallet_provider || 'Customer',
                amount: amt,
                description: r.description || ('Cash Back - ' + (it.wallet_provider || 'Customer')),
                order_id: it.order_id || r.order_id || null,
                cash_transaction_id: it.cash_transaction_id || r.cash_transaction_id || null
            });
        });
        if (!lines.length) {
            return receipt;
        }
        return {
            is_cash_back_receipt: true,
            is_cash_back_batch: true,
            print_only: true,
            print_single_slip: true,
            amount: Math.round(total * 100) / 100,
            total: Math.round(total * 100) / 100,
            payment_method: 'cash',
            cash_back_lines: lines,
            line_count: lines.length,
            transaction_date: (base && base.transaction_date) || response.transaction_date || '',
            cashier_username: (base && base.cashier_username) || '',
            wallet_provider: 'Multiple',
            description: 'Cash Back (' + lines.length + ' lines)',
            is_cash_back_copy: false
        };
    }

    function printCashBackBatch(response) {
        if (!response || typeof handleCashBackCompleted !== 'function') {
            return Promise.resolve();
        }
        var receipt = mergeCashBackReceiptResponse(response);
        if (!receipt) {
            return Promise.resolve();
        }
        return handleCashBackCompleted({
            success: true,
            cash_back_receipt: receipt,
            print_single_receipt: !!response.print_single_receipt || !!receipt.is_cash_back_batch
        }, {});
    }

    function handleCashBack() {
        var nowLocal = typeof drLocalDateTimeNow === 'function'
            ? drLocalDateTimeNow()
            : (function () {
                var now = new Date();
                return {
                    date: now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0'),
                    time: String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0')
                };
            })();
        var today = nowLocal.date;
        var currentTime = nowLocal.time;

        Swal.fire({
            title: '<h1 class="text-2xl font-bold text-gray-700 mb-2">Cash Back</h1>',
            html:
                '<p class="text-sm text-gray-500 mb-3 text-left">Record one or more cash back transactions (EFT + till cash-out).</p>' +
                '<div class="mb-3 text-left">' +
                '<span class="block text-sm font-medium text-gray-700 mb-1">Date &amp; time</span>' +
                '<div id="cashBackSharedDateTime" class="flex gap-2 items-center">' +
                '<input type="date" id="cashBackSharedDate" value="' + today + '" max="' + today + '" class="flex-1 px-3 py-2 text-sm border border-gray-200 rounded-lg">' +
                '<input type="time" id="cashBackSharedTime" value="' + currentTime + '" step="60" class="w-28 px-2 py-2 text-sm border border-gray-200 rounded-lg text-center">' +
                '</div></div>' +
                '<div class="flex justify-between items-center mb-2">' +
                '<span class="text-sm font-medium text-gray-700">Lines</span>' +
                '<button type="button" id="cashBackAddLineBtn" class="text-sm text-teal-700 font-medium"><i class="fas fa-plus-circle"></i> Add line</button></div>' +
                '<div id="cashBackLinesContainer" class="space-y-2 max-h-52 overflow-y-auto text-left">' +
                cashBackRowHtml(1) +
                '</div>',
            width: '36rem',
            showCancelButton: true,
            reverseButtons: true,
            confirmButtonText: 'Confirm',
            confirmButtonClass: 'swal2-confirm-btn bg-gray-600 hover:bg-gray-700 text-white px-6 py-2 rounded-lg',
            cancelButtonClass: 'swal2-cancel-btn bg-gray-100 hover:bg-gray-200 text-gray-700 px-6 py-2 rounded-lg',
            customClass: { popup: 'rounded-2xl shadow-xl' },
            allowOutsideClick: false,
            showLoaderOnConfirm: true,
            didOpen: function () {
                bindCashBackDialog();
            },
            preConfirm: function () {
                var collected = collectCashBackLines();
                if (!collected.items.length) {
                    Swal.showValidationMessage('Add at least one line with a valid amount');
                    return false;
                }
                if (!collected.sharedDate) {
                    Swal.showValidationMessage('Select a transaction date');
                    return false;
                }
                if (!collected.sharedTime) {
                    Swal.showValidationMessage('Select a transaction time');
                    return false;
                }

                var payload = {
                    transaction_date: collected.sharedDate,
                    transaction_time: collected.sharedTime,
                    items: collected.items.map(function (it) {
                        return {
                            cash_back: it.cash_back,
                            amount: it.amount,
                            wallet_provider: it.wallet_provider,
                            transaction_date: it.transaction_date,
                            transaction_time: it.transaction_time,
                            transaction_ref: ''
                        };
                    })
                };

                return attachTerminalRequired(payload).then(function (body) {
                    return fetch(cashbackUrl(), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json' },
                        body: JSON.stringify(body)
                    });
                })
                    .then(function (res) {
                        if (!res.ok) {
                            return res.json().then(function (data) {
                                throw new Error(data.error || data.message || 'Error processing cash back');
                            });
                        }
                        return res.json();
                    })
                    .then(function (response) {
                        if (!response || !response.success) {
                            throw new Error((response && (response.error || response.message)) || 'Error processing cash back');
                        }
                        return printCashBackBatch(response).then(function () {
                            var cfg = opsConfig();
                            var openDrawer = (typeof openCashDrawer === 'function')
                                ? openCashDrawer
                                : (typeof openCashDrawerShared === 'function'
                                    ? function () { return openCashDrawerShared(cfg.defaultCashier || ''); }
                                    : function () { return Promise.resolve(); });
                            return openDrawer().catch(function () {});
                        }).then(function () {
                            return response;
                        });
                    })
                    .catch(function (err) {
                        Swal.showValidationMessage((err && err.message) ? err.message : 'Error processing cash back');
                        return false;
                    });
            }
        }).then(function (result) {
            if (!result.isConfirmed) return;
            var response = result.value;
            if (!response || !response.success) return;
            Swal.fire({
                icon: 'success',
                title: 'Cash Back Processed',
                text: response.message || 'Cash back completed. Drawer opened and receipts printed.',
                timer: 1800,
                showConfirmButton: false
            });
            var cfgDone = opsConfig();
            if (cfgDone.reloadOnCashBack !== false) {
                setTimeout(function () { location.reload(); }, 1000);
            }
        }).catch(function (error) {
            if (error && Swal.isVisible()) {
                Swal.showValidationMessage(error.message || 'Error processing cash back');
                return;
            }
            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: (error && error.message) || 'Error processing cash back'
            });
        });
    }

    global.addExpenseLineRow = addExpenseLineRow;
    global.removeExpenseLineRow = removeExpenseLineRow;
    global.resetExpenseLineRows = resetExpenseLineRows;
    global.processExpense = processExpense;
    global.handleCashBack = handleCashBack;

    document.addEventListener('DOMContentLoaded', function () {
        if (document.getElementById('expenseLinesContainer')) {
            resetExpenseLineRows();
        }
    });
})(typeof window !== 'undefined' ? window : globalThis);
