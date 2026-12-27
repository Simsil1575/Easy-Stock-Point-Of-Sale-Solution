<?php
declare(strict_types=1);
/** @var array $reportData */
$cashOutTotal = (float) ($reportData['summary']['cash_out_total'] ?? 0);
$cashInTotal = (float) ($reportData['summary']['cash_in_total'] ?? 0);
$salesGross = round(
    (float) ($reportData['summary']['cash_total'] ?? 0)
    + (float) ($reportData['summary']['card_total'] ?? 0)
    + (float) ($reportData['summary']['credit_total'] ?? 0),
    2
);
$grandNet = round(
    (float) ($reportData['summary']['adjusted_grand_total'] ?? ($salesGross + $cashInTotal - $cashOutTotal)),
    2
);
?>
        <div class="summary-cards">
            <div class="summary-card">
                <div class="label">Total Orders</div>
                <div class="value"><?= (int) ($reportData['summary']['total_orders'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Cash Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['cash_total'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Card Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['card_total'] ?? 0) ?></div>
            </div>
            <div class="summary-card">
                <div class="label">Credit Sales</div>
                <div class="value">N$<?= formatCurrency($reportData['summary']['credit_total'] ?? 0) ?></div>
            </div>
            <div class="summary-card negative">
                <div class="label">Cash Out</div>
                <div class="value">N$<?= formatCurrency($cashOutTotal) ?></div>
            </div>
            <div class="summary-card positive">
                <div class="label">Grand Total</div>
                <div class="value">N$<?= formatCurrency($grandNet) ?></div>
            </div>
        </div>
