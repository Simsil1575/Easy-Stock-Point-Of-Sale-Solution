<?php
/**
 * Audit Log report body (included from generate_report_pdf.php).
 * Expects: $reportData with logs + summary; auditLogBadgeClass().
 */
if (!function_exists('auditLogBadgeClass')) {
    require_once __DIR__ . '/../audit_log_helper.php';
}
$auditLogs = $reportData['logs'] ?? [];
?>
<style>
    .audit-log-report-table thead th.audit-log-sortable {
        white-space: nowrap;
        vertical-align: middle;
    }
    .audit-log-th-inner {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .audit-log-sort-btns {
        display: inline-flex;
        flex-direction: column;
        line-height: 1;
        gap: 1px;
    }
    .audit-log-sort-btn {
        border: none;
        background: rgba(255, 255, 255, 0.2);
        color: #fff;
        cursor: pointer;
        font-size: 9px;
        padding: 1px 4px;
        border-radius: 2px;
        line-height: 1;
    }
    .audit-log-sort-btn:hover {
        background: rgba(255, 255, 255, 0.35);
    }
    .audit-log-sort-btn.is-active {
        background: #fff;
        color: #0d9488;
    }
</style>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Entries</div>
                <div class="value"><?= (int) ($reportData['summary']['total_entries'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Sales</div>
                <div class="value"><?= (int) ($reportData['summary']['sales'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Receiving</div>
                <div class="value"><?= (int) ($reportData['summary']['receiving'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Adjustments</div>
                <div class="value"><?= (int) ($reportData['summary']['adjustments'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Opening / Closing</div>
                <div class="value"><?= (int) (($reportData['summary']['opening_stock'] ?? 0) + ($reportData['summary']['closing_stock'] ?? 0)) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Voids / Deletes</div>
                <div class="value"><?= (int) ($reportData['summary']['voids'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Reversed Transactions</div>
                <div class="value"><?= (int) ($reportData['summary']['reversed'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Deleted Products</div>
                <div class="value"><?= (int) ($reportData['summary']['deleted_products'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Edited Transactions</div>
                <div class="value"><?= (int) ($reportData['summary']['transaction_edits'] ?? 0) ?></div>
            </div>
        </div>

        <table class="audit-log-report-table" id="auditLogReportTable">
            <thead>
                <tr>
                    <?php
                    $auditLogColumns = [
                        ['label' => 'Date/Time', 'type' => 'date'],
                        ['label' => 'User', 'type' => 'text'],
                        ['label' => 'Action', 'type' => 'text'],
                        ['label' => 'Details', 'type' => 'text'],
                        ['label' => 'Amount', 'type' => 'number'],
                    ];
                    foreach ($auditLogColumns as $colIndex => $col):
                    ?>
                    <th class="audit-log-sortable" data-col="<?= (int) $colIndex ?>" data-sort-type="<?= htmlspecialchars($col['type'], ENT_QUOTES, 'UTF-8') ?>">
                        <span class="audit-log-th-inner">
                            <span class="audit-log-th-label"><?= htmlspecialchars($col['label']) ?></span>
                            <span class="audit-log-sort-btns" aria-hidden="true">
                                <button type="button" class="audit-log-sort-btn" data-col="<?= (int) $colIndex ?>" data-dir="asc" title="Sort ascending">▲</button>
                                <button type="button" class="audit-log-sort-btn" data-col="<?= (int) $colIndex ?>" data-dir="desc" title="Sort descending">▼</button>
                            </span>
                        </span>
                    </th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody id="auditLogReportTbody">
                <?php if ($auditLogs !== []): ?>
                    <?php foreach ($auditLogs as $log): ?>
                    <?php
                    $actionTimeRaw = (string) ($log['action_time'] ?? '');
                    $actionTimeSort = $actionTimeRaw !== '' ? date('Y-m-d H:i:s', strtotime($actionTimeRaw)) : '';
                    $actionLabel = ucwords(str_replace('_', ' ', (string) ($log['action_type'] ?? '')));
                    $amountVal = isset($log['amount']) && $log['amount'] !== null && $log['amount'] !== ''
                        ? (float) $log['amount']
                        : null;
                    ?>
                    <tr>
                        <td data-sort-value="<?= htmlspecialchars($actionTimeSort, ENT_QUOTES, 'UTF-8') ?>">
                            <?= $actionTimeRaw !== '' ? date('M j, Y H:i:s', strtotime($actionTimeRaw)) : '-' ?>
                        </td>
                        <td data-sort-value="<?= htmlspecialchars(strtolower((string) ($log['username'] ?? 'Unknown')), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($log['username'] ?? 'Unknown') ?>
                        </td>
                        <td data-sort-value="<?= htmlspecialchars(strtolower($actionLabel), ENT_QUOTES, 'UTF-8') ?>">
                            <span class="badge <?= auditLogBadgeClass((string) ($log['action_type'] ?? '')) ?>">
                                <?= htmlspecialchars($actionLabel) ?>
                            </span>
                        </td>
                        <td data-sort-value="<?= htmlspecialchars(strtolower((string) ($log['detail'] ?? '')), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($log['detail'] ?? '') ?>
                        </td>
                        <td data-sort-value="<?= $amountVal !== null ? number_format($amountVal, 2, '.', '') : '' ?>">
                            <?= $amountVal !== null ? 'N$' . number_format($amountVal, 2) : '-' ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr class="audit-log-no-data-row"><td colspan="5" class="no-data">No audit log entries found for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
<script>
(function () {
    var table = document.getElementById('auditLogReportTable');
    var tbody = document.getElementById('auditLogReportTbody');
    if (!table || !tbody) return;

    function compareValues(a, b, type, dir) {
        var mult = dir === 'desc' ? -1 : 1;
        if (type === 'number') {
            var na = a === '' ? -Infinity : parseFloat(a);
            var nb = b === '' ? -Infinity : parseFloat(b);
            if (isNaN(na)) na = -Infinity;
            if (isNaN(nb)) nb = -Infinity;
            return na === nb ? 0 : (na > nb ? 1 : -1) * mult;
        }
        a = (a || '').toLowerCase();
        b = (b || '').toLowerCase();
        if (a === b) return 0;
        return (a > b ? 1 : -1) * mult;
    }

    function sortAuditLogColumn(colIndex, dir) {
        var th = table.querySelector('thead th[data-col="' + colIndex + '"]');
        var type = th ? (th.getAttribute('data-sort-type') || 'text') : 'text';
        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr')).filter(function (tr) {
            return !tr.classList.contains('audit-log-no-data-row');
        });
        if (rows.length < 2) return;

        rows.sort(function (ra, rb) {
            var ca = ra.children[colIndex];
            var cb = rb.children[colIndex];
            var va = ca ? (ca.getAttribute('data-sort-value') || ca.textContent.trim()) : '';
            var vb = cb ? (cb.getAttribute('data-sort-value') || cb.textContent.trim()) : '';
            return compareValues(va, vb, type, dir);
        });

        rows.forEach(function (row) { tbody.appendChild(row); });

        table.querySelectorAll('.audit-log-sort-btn').forEach(function (btn) {
            btn.classList.remove('is-active');
        });
        var active = table.querySelector('.audit-log-sort-btn[data-col="' + colIndex + '"][data-dir="' + dir + '"]');
        if (active) active.classList.add('is-active');
    }

    table.querySelectorAll('.audit-log-sort-btn').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            e.preventDefault();
            var col = parseInt(btn.getAttribute('data-col'), 10);
            var dir = btn.getAttribute('data-dir') || 'asc';
            if (isNaN(col)) return;
            sortAuditLogColumn(col, dir);
        });
    });
})();
</script>
