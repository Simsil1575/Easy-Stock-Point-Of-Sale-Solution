<?php
declare(strict_types=1);
/** @var array $reportData */
/** @var string $salesPeriodBreakdownTitle */
$periodBreakdownTitle = $salesPeriodBreakdownTitle ?? 'Daily breakdown';
$periodTotalLabel = ($salesPeriodBreakdownTitle ?? '') === 'Monthly breakdown' ? 'Month total' : 'Day total';
?>
        <h3 class="section-title"><?= htmlspecialchars($periodBreakdownTitle, ENT_QUOTES, 'UTF-8') ?></h3>
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th class="text-right">Orders</th>
                    <th class="text-right">Cash sales</th>
                    <th class="text-right">Card sales</th>
                    <th class="text-right">Credit</th>
                    <th class="text-right">Cash in</th>
                    <th class="text-right">Cash out</th>
                    <th class="text-right"><?= htmlspecialchars($periodTotalLabel, ENT_QUOTES, 'UTF-8') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($reportData['daily'])): ?>
                    <?php foreach ($reportData['daily'] as $dayRow): ?>
                    <tr>
                        <td><?= date('M j, Y', strtotime($dayRow['date'])) ?></td>
                        <td class="text-right"><?= (int) ($dayRow['order_count'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($dayRow['cash_sales'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($dayRow['card_sales'] ?? 0) ?></td>
                        <td class="text-right">N$<?= formatCurrency($dayRow['credit_sales'] ?? 0) ?></td>
                        <td class="text-right text-green">N$<?= formatCurrency($dayRow['cash_in'] ?? 0) ?></td>
                        <td class="text-right text-red">N$<?= formatCurrency($dayRow['cash_out'] ?? 0) ?></td>
                        <td class="text-right font-bold">N$<?= formatCurrency($dayRow['day_total'] ?? 0) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr class="total-row">
                        <td><strong>Total</strong></td>
                        <td class="text-right"><strong><?= (int) ($reportData['summary']['total_orders'] ?? 0) ?></strong></td>
                        <td class="text-right"><strong>N$<?= formatCurrency($reportData['summary']['cash_total']) ?></strong></td>
                        <td class="text-right"><strong>N$<?= formatCurrency($reportData['summary']['card_total']) ?></strong></td>
                        <td class="text-right"><strong>N$<?= formatCurrency($reportData['summary']['credit_total']) ?></strong></td>
                        <td class="text-right text-green"><strong>N$<?= formatCurrency($reportData['summary']['cash_in_total'] ?? 0) ?></strong></td>
                        <td class="text-right text-red"><strong>N$<?= formatCurrency($reportData['summary']['cash_out_total'] ?? 0) ?></strong></td>
                        <td class="text-right"><strong>N$<?= formatCurrency($reportData['summary']['adjusted_grand_total'] ?? $reportData['summary']['grand_total']) ?></strong></td>
                    </tr>
                <?php else: ?>
                    <tr><td colspan="8" class="no-data">No data for this period</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
