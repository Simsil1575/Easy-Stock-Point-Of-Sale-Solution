<?php
/**
 * Tabs History / Voids report body (included from generate_report_pdf.php).
 *
 * Expects: $reportType, $reportData, formatCurrency(), voidSourceLabel(), renderVoidLineItemsCell()
 */
require_once __DIR__ . '/../tab_restore_helper.php';
require_once __DIR__ . '/../void_transaction_helper.php';
if (!isset($db) || !($db instanceof PDO)) {
    $db = new PDO('sqlite:' . __DIR__ . '/../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
}
$isTabHistoryReport = ($reportType === 'tabs_history');
$isReversedReport = ($reportType === 'reversed_transactions');
$canRestoreTabs = $isTabHistoryReport && session_can_restore_tab_from_history();
$scriptName = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
$restoreTabApiUrl = preg_match('#/(admin|manager|hubbly|waitress)/#', $scriptName)
    ? '../restore_tab_from_void.php'
    : 'restore_tab_from_void.php';
$restoreTransactionApiUrl = preg_match('#/(admin|manager|hubbly|waitress)/#', $scriptName)
    ? '../restore_transaction_from_void.php'
    : 'restore_transaction_from_void.php';
$reportsPageUrl = preg_match('#/(admin|manager)/#', $scriptName) ? 'reports.php' : 'admin/reports.php';
$tabHistoryRestorableCount = 0;
if ($canRestoreTabs && !empty($reportData['voids'])) {
    foreach ($reportData['voids'] as $voidRow) {
        if (tab_void_entry_is_restorable($voidRow)) {
            $tabHistoryRestorableCount++;
        }
    }
}
$tabsHistoryColCount = $canRestoreTabs ? 13 : 11;
?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label"><?= $isTabHistoryReport ? 'Total entries' : ($isReversedReport ? 'Total Reversed' : 'Total Voids') ?></div>
                <div class="value"><?= $reportData['summary']['total_voids'] ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Total Amount</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></div>
            </div>
        </div>
        <?php if ($isTabHistoryReport): ?>
        <p class="tabs-history-payment-note">
            <strong>Cash in</strong> / <strong>EFT</strong> show money already collected on the tab (not the line-item total).
            <strong>Voided tab</strong> rows with no payment show 0 until paid; use the red <strong>Total</strong> for the voided value.
        </p>
        <?php endif; ?>

        <?php if ($canRestoreTabs && $tabHistoryRestorableCount > 0): ?>
        <div class="tabs-history-bulk-bar">
            <label class="tabs-history-select-all-label">
                <input type="checkbox" id="tabsHistorySelectAllRestorable" class="tabs-history-select-all">
                Select all restorable (<?= (int) $tabHistoryRestorableCount ?>)
            </label>
            <button type="button" id="tabsHistoryRestoreSelectedBtn" class="btn-restore-tab btn-restore-tab-bulk" disabled>
                Undo delete selected
            </button>
            <button type="button" id="tabsHistoryRestoreTransactionsBtn" class="btn-restore-transaction btn-restore-transaction-bulk" disabled>
                To Transactions selected
            </button>
            <span id="tabsHistorySelectedCount" class="tabs-history-selected-count">0 selected</span>
        </div>
        <?php endif; ?>
        
        <table class="voids-detail-table" id="tabsHistoryVoidsTable">
            <thead>
                <tr>
                    <?php if ($canRestoreTabs): ?>
                    <th class="tabs-history-check-col"></th>
                    <?php endif; ?>
                    <th><?= $isTabHistoryReport ? 'Entry #' : ($isReversedReport ? 'Reversed #' : 'Void #') ?></th>
                    <th>Transaction</th>
                    <th>Date/Time</th>
                    <th>Cashier</th>
                    <th>Source</th>
                    <th>Payment</th>
                    <th>EFT ref / provider</th>
                    <th class="text-right">Cash in</th>
                    <th class="text-right">EFT</th>
                    <th>Line items</th>
                    <th class="text-right">Total</th>
                    <?php if ($canRestoreTabs): ?>
                    <th>Actions</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['voids'])): ?>
                    <?php foreach ($reportData['voids'] as $void): ?>
                    <?php
                    $voidRestorable = $canRestoreTabs && tab_void_entry_is_restorable($void);
                    $voidEntryId = (int) ($void['id'] ?? 0);
                    $voidPay = void_transaction_report_payment_amounts($db, $void);
                    ?>
                    <tr data-void-entry-id="<?= $voidEntryId ?>"<?= $voidRestorable ? ' class="tabs-history-restorable-row"' : '' ?>>
                        <?php if ($canRestoreTabs): ?>
                        <td class="tabs-history-check-col">
                            <?php if ($voidRestorable): ?>
                                <input type="checkbox" class="tabs-history-row-check" value="<?= $voidEntryId ?>" data-tab-name="<?= htmlspecialchars((string) ($void['tab_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <td>#<?= htmlspecialchars((string)($void['id'] ?? '')) ?></td>
                        <td class="items-list">
                            <?php if (!empty($void['order_id'])): ?>
                                Order #<?= htmlspecialchars((string) $void['order_id']) ?>
                            <?php elseif (!empty($void['credit_sale_id'])): ?>
                                Credit #<?= htmlspecialchars((string) $void['credit_sale_id']) ?>
                                <?php if (!empty($void['creditor_name'])): ?>
                                    <br><span class="text-gray"><?= htmlspecialchars($void['creditor_name']) ?></span>
                                <?php endif; ?>
                            <?php elseif (!empty($void['tab_id'])): ?>
                                Tab #<?= htmlspecialchars((string) $void['tab_id']) ?>
                                <?php if (!empty($void['tab_name'])): ?>
                                    <br><span class="text-gray"><?= htmlspecialchars((string) $void['tab_name']) ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td><?= date('M j, Y H:i', strtotime($void['voided_at'])) ?></td>
                        <td><?= htmlspecialchars((string)($void['cashier_id'] ?? 'Unknown')) ?></td>
                        <td><?= htmlspecialchars(voidSourceLabel($void['void_source'] ?? null)) ?></td>
                        <td><?= htmlspecialchars((string)($void['payment_method'] ?? '—')) ?></td>
                        <td class="items-list">
                            <?php
                            $vref = trim((string) ($void['transaction_ref'] ?? ''));
                            $vprov = trim((string) ($void['wallet_provider'] ?? ''));
                            if ($vref === '' && $vprov === '') {
                                echo '—';
                            } else {
                                echo $vref !== '' ? htmlspecialchars($vref) : '—';
                                if ($vprov !== '') {
                                    echo '<br><span class="text-gray">' . htmlspecialchars($vprov) . '</span>';
                                }
                            }
                            ?>
                        </td>
                        <td class="text-right">
                            N$<?= formatCurrency($voidPay['cash']) ?>
                            <?php if (!empty($voidPay['unpaid_void'])): ?>
                                <br><span class="text-gray" title="Voided before any payment">unpaid void</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-right">N$<?= formatCurrency($voidPay['eft']) ?></td>
                        <td class="items-list">
                            <?php
                            $parsed = $void['line_items'] ?? [];
                            if ($parsed !== []) {
                                renderVoidLineItemsCell($parsed);
                            } elseif (!empty($void['items'])) {
                                echo '<div class="tx-items"><div class="tx-item-line">' . nl2br(htmlspecialchars((string) $void['items'], ENT_QUOTES, 'UTF-8')) . '</div></div>';
                            } else {
                                echo '—';
                            }
                            ?>
                        </td>
                        <td class="text-right text-red font-bold">N$<?= formatCurrency($void['total']) ?></td>
                        <?php if ($canRestoreTabs): ?>
                        <td>
                            <?php if ($voidRestorable): ?>
                                <div class="tabs-history-action-buttons">
                                    <button type="button" class="btn-restore-tab" data-void-id="<?= $voidEntryId ?>" data-tab-name="<?= htmlspecialchars((string) ($void['tab_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">Undo delete</button>
                                    <button type="button" class="btn-restore-transaction" data-void-id="<?= $voidEntryId ?>" data-tab-name="<?= htmlspecialchars((string) ($void['tab_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">To Transactions</button>
                                </div>
                            <?php else: ?>
                                <span class="text-gray">—</span>
                            <?php endif; ?>
                        </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td colspan="<?= $canRestoreTabs ? 11 : 10 ?>">Total</td>
                        <td class="text-right">N$<?= formatCurrency($reportData['summary']['total_amount']) ?></td>
                        <?php if ($canRestoreTabs): ?><td></td><?php endif; ?>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="<?= $tabsHistoryColCount ?>" class="no-data"><?= $isTabHistoryReport ? 'No tab history found for this period' : 'No voids found for this period' ?></td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        <?php if ($canRestoreTabs): ?>
        <style>
            .tabs-history-payment-note {
                font-size: 11px;
                color: #64748b;
                margin: 0 0 10px;
                line-height: 1.45;
            }
            .tabs-history-bulk-bar {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 12px;
                margin: 12px 0 10px;
                padding: 10px 12px;
                background: #f8fafc;
                border: 1px solid #e2e8f0;
                border-radius: 8px;
            }
            .tabs-history-select-all-label {
                font-size: 12px;
                color: #334155;
                display: inline-flex;
                align-items: center;
                gap: 6px;
                cursor: pointer;
            }
            .tabs-history-selected-count {
                font-size: 11px;
                color: #64748b;
            }
            .tabs-history-check-col {
                width: 28px;
                text-align: center;
            }
            .btn-restore-tab {
                font-size: 11px;
                padding: 4px 8px;
                border-radius: 6px;
                border: 1px solid #2563eb;
                background: #eff6ff;
                color: #1d4ed8;
                cursor: pointer;
                white-space: nowrap;
            }
            .btn-restore-tab-bulk {
                padding: 6px 12px;
                font-weight: 600;
            }
            .btn-restore-tab:hover { background: #dbeafe; }
            .btn-restore-tab:disabled { opacity: 0.6; cursor: not-allowed; }
            .tabs-history-action-buttons {
                display: flex;
                flex-wrap: wrap;
                gap: 6px;
                justify-content: flex-end;
            }
            .btn-restore-transaction {
                font-size: 11px;
                padding: 4px 8px;
                border-radius: 6px;
                border: 1px solid #059669;
                background: #ecfdf5;
                color: #047857;
                cursor: pointer;
                white-space: nowrap;
            }
            .btn-restore-transaction:hover { background: #d1fae5; }
            .btn-restore-transaction-bulk {
                padding: 6px 12px;
                font-weight: 600;
            }
            .btn-restore-transaction:disabled { opacity: 0.6; cursor: not-allowed; }
        </style>
        <script>
        (function () {
            var apiUrl = <?= json_encode($restoreTabApiUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            var transactionApiUrl = <?= json_encode($restoreTransactionApiUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
            var reportsPageUrl = <?= json_encode($reportsPageUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

            function getRowChecks() {
                return Array.prototype.slice.call(document.querySelectorAll('.tabs-history-row-check'));
            }

            function selectedVoidIds() {
                return getRowChecks().filter(function (cb) { return cb.checked; }).map(function (cb) {
                    return parseInt(cb.value, 10);
                }).filter(function (id) { return id > 0; });
            }

            function updateBulkUi() {
                var ids = selectedVoidIds();
                var countEl = document.getElementById('tabsHistorySelectedCount');
                var bulkBtn = document.getElementById('tabsHistoryRestoreSelectedBtn');
                var bulkTxnBtn = document.getElementById('tabsHistoryRestoreTransactionsBtn');
                var selectAll = document.getElementById('tabsHistorySelectAllRestorable');
                var checks = getRowChecks();
                if (countEl) {
                    countEl.textContent = ids.length + ' selected';
                }
                if (bulkBtn) {
                    bulkBtn.disabled = ids.length === 0;
                }
                if (bulkTxnBtn) {
                    bulkTxnBtn.disabled = ids.length === 0;
                }
                if (selectAll && checks.length) {
                    selectAll.checked = ids.length === checks.length;
                    selectAll.indeterminate = ids.length > 0 && ids.length < checks.length;
                }
            }

            function removeRowsForVoidIds(voidIds) {
                voidIds.forEach(function (id) {
                    var row = document.querySelector('tr[data-void-entry-id="' + id + '"]');
                    if (row) row.remove();
                });
                updateBulkUi();
            }

            function postRestore(body, url) {
                return fetch(url || apiUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify(body)
                }).then(function (r) {
                    return r.json().then(function (j) { return { httpOk: r.ok, body: j }; });
                });
            }

            function restoreTransactionOne(voidId, tabName, triggerEl) {
                if (!voidId) return;
                if (!confirm(
                    'Restore "' + (tabName || 'this sale') + '" to Transactions (Daily Report)?\n\n'
                    + 'The sale will stay on reports.php as a cash/EFT transaction. '
                    + 'It will NOT reappear as an open tab in Credit Tabs.'
                )) {
                    return;
                }
                if (triggerEl) triggerEl.disabled = true;
                postRestore({ void_id: parseInt(voidId, 10) }, transactionApiUrl)
                    .then(function (res) {
                        if (!res.httpOk || !res.body.ok) {
                            throw new Error((res.body && res.body.error) ? res.body.error : 'Restore failed');
                        }
                        removeRowsForVoidIds([parseInt(voidId, 10)]);
                        var msg = 'Transaction restored on Daily Report / Transactions.';
                        if (res.body.order_ids && res.body.order_ids.length) {
                            msg += '\nOrder #' + res.body.order_ids.join(', #');
                        }
                        if (res.body.business_date) {
                            msg += '\nBusiness date: ' + res.body.business_date;
                        }
                        alert(msg);
                        if (reportsPageUrl && window.confirm('Open Transactions (reports) now?')) {
                            window.location.href = reportsPageUrl;
                        }
                    })
                    .catch(function (err) {
                        alert(err.message || 'Restore failed');
                        if (triggerEl) triggerEl.disabled = false;
                    });
            }

            function restoreOne(voidId, tabName, triggerEl) {
                if (!voidId) return;
                if (!confirm('Restore "' + (tabName || 'this tab') + '" from history? The tab will reappear in Credit Tabs.')) {
                    return;
                }
                if (triggerEl) triggerEl.disabled = true;
                postRestore({ void_id: parseInt(voidId, 10) })
                    .then(function (res) {
                        if (!res.httpOk || !res.body.ok) {
                            throw new Error((res.body && res.body.error) ? res.body.error : 'Restore failed');
                        }
                        removeRowsForVoidIds([parseInt(voidId, 10)]);
                        var msg = 'Tab restored';
                        if (res.body.tab_name) msg += ': ' + res.body.tab_name;
                        if (res.body.tab_id) msg += ' (#' + res.body.tab_id + ')';
                        alert(msg);
                    })
                    .catch(function (err) {
                        alert(err.message || 'Restore failed');
                        if (triggerEl) triggerEl.disabled = false;
                    });
            }

            function restoreTransactionBulk(voidIds) {
                if (!voidIds.length) return;
                if (!confirm(
                    'Restore ' + voidIds.length + ' selected sale(s) to Transactions (Daily Report)?\n\n'
                    + 'Sales stay on reports.php as cash/EFT transactions. '
                    + 'They will NOT reappear as open tabs in Credit Tabs.'
                )) {
                    return;
                }
                var bulkTxnBtn = document.getElementById('tabsHistoryRestoreTransactionsBtn');
                var bulkBtn = document.getElementById('tabsHistoryRestoreSelectedBtn');
                var selectAll = document.getElementById('tabsHistorySelectAllRestorable');
                if (bulkTxnBtn) bulkTxnBtn.disabled = true;
                if (bulkBtn) bulkBtn.disabled = true;
                if (selectAll) selectAll.disabled = true;
                getRowChecks().forEach(function (cb) { cb.disabled = true; });

                postRestore({ void_ids: voidIds }, transactionApiUrl)
                    .then(function (res) {
                        var body = res.body || {};
                        var okIds = [];
                        if (body.results && body.results.length) {
                            body.results.forEach(function (row) {
                                if (row.ok) okIds.push(row.void_id);
                            });
                        } else if (body.ok && voidIds.length === 1) {
                            okIds = voidIds.slice();
                        }
                        if (okIds.length) {
                            removeRowsForVoidIds(okIds);
                        }
                        var msg = 'Restored to Transactions: ' + (body.restored != null ? body.restored : okIds.length);
                        if (body.failed) {
                            msg += '\nFailed: ' + body.failed;
                            if (body.results) {
                                body.results.filter(function (r) { return !r.ok; }).slice(0, 8).forEach(function (r) {
                                    msg += '\n• #' + r.void_id + ': ' + (r.error || 'failed');
                                });
                            }
                        }
                        if (!res.httpOk && !okIds.length) {
                            throw new Error(body.error || 'Restore failed');
                        }
                        alert(msg);
                        if (okIds.length && reportsPageUrl && window.confirm('Open Transactions (reports) now?')) {
                            window.location.href = reportsPageUrl;
                        }
                    })
                    .catch(function (err) {
                        alert(err.message || 'Restore failed');
                    })
                    .finally(function () {
                        if (selectAll) selectAll.disabled = false;
                        getRowChecks().forEach(function (cb) { cb.disabled = false; });
                        updateBulkUi();
                    });
            }

            function restoreBulk(voidIds) {
                if (!voidIds.length) return;
                if (!confirm('Restore ' + voidIds.length + ' tab(s) from history? They will reappear in Credit Tabs.')) {
                    return;
                }
                var bulkBtn = document.getElementById('tabsHistoryRestoreSelectedBtn');
                var selectAll = document.getElementById('tabsHistorySelectAllRestorable');
                if (bulkBtn) bulkBtn.disabled = true;
                if (selectAll) selectAll.disabled = true;
                getRowChecks().forEach(function (cb) { cb.disabled = true; });

                postRestore({ void_ids: voidIds })
                    .then(function (res) {
                        var body = res.body || {};
                        var okIds = [];
                        if (body.results && body.results.length) {
                            body.results.forEach(function (row) {
                                if (row.ok) okIds.push(row.void_id);
                            });
                        } else if (body.ok && voidIds.length === 1) {
                            okIds = voidIds.slice();
                        }
                        if (okIds.length) {
                            removeRowsForVoidIds(okIds);
                        }
                        var msg = 'Restored: ' + (body.restored != null ? body.restored : okIds.length);
                        if (body.failed) {
                            msg += '\nFailed: ' + body.failed;
                            if (body.results) {
                                body.results.filter(function (r) { return !r.ok; }).slice(0, 5).forEach(function (r) {
                                    msg += '\n• #' + r.void_id + ': ' + (r.error || 'failed');
                                });
                            }
                        }
                        if (!res.httpOk && !okIds.length) {
                            throw new Error(body.error || 'Restore failed');
                        }
                        alert(msg);
                    })
                    .catch(function (err) {
                        alert(err.message || 'Restore failed');
                    })
                    .finally(function () {
                        if (selectAll) selectAll.disabled = false;
                        getRowChecks().forEach(function (cb) { cb.disabled = false; });
                        updateBulkUi();
                    });
            }

            document.querySelectorAll('.btn-restore-tab:not(.btn-restore-tab-bulk)').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    restoreOne(btn.getAttribute('data-void-id'), btn.getAttribute('data-tab-name'), btn);
                });
            });

            document.querySelectorAll('.btn-restore-transaction:not(.btn-restore-transaction-bulk)').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    restoreTransactionOne(btn.getAttribute('data-void-id'), btn.getAttribute('data-tab-name'), btn);
                });
            });

            var selectAll = document.getElementById('tabsHistorySelectAllRestorable');
            if (selectAll) {
                selectAll.addEventListener('change', function () {
                    var checked = selectAll.checked;
                    getRowChecks().forEach(function (cb) { cb.checked = checked; });
                    updateBulkUi();
                });
            }

            getRowChecks().forEach(function (cb) {
                cb.addEventListener('change', updateBulkUi);
            });

            var bulkBtn = document.getElementById('tabsHistoryRestoreSelectedBtn');
            if (bulkBtn) {
                bulkBtn.addEventListener('click', function () {
                    restoreBulk(selectedVoidIds());
                });
            }

            var bulkTxnBtn = document.getElementById('tabsHistoryRestoreTransactionsBtn');
            if (bulkTxnBtn) {
                bulkTxnBtn.addEventListener('click', function () {
                    restoreTransactionBulk(selectedVoidIds());
                });
            }

            updateBulkUi();
        })();
        </script>
        <?php endif; ?>
