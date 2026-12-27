<?php
declare(strict_types=1);
/** @var array $reportData */
$summary = $reportData['summary'] ?? [];
$orderCashGross = (float) ($summary['order_cash_gross'] ?? $summary['cash_total'] ?? 0);
$orderCardGross = (float) ($summary['order_card_gross'] ?? $summary['card_total'] ?? 0);
$posOrdersCashCard = round($orderCashGross + $orderCardGross, 2);
$tillCashCard = round((float) ($summary['cash_total'] ?? 0) + (float) ($summary['card_total'] ?? 0), 2);
$creditPaymentsCash = (float) ($summary['credit_payments_cash'] ?? 0);
$creditPaymentsEft = (float) ($summary['credit_payments_eft'] ?? 0);
$creditPaymentsTotal = (float) ($summary['credit_payments_total'] ?? ($creditPaymentsCash + $creditPaymentsEft));
$showPosOrdersRow = abs($posOrdersCashCard - $tillCashCard) > 0.009
    || $creditPaymentsTotal > 0.009
    || $posOrdersCashCard > 0.009;
?>
        <h3 class="section-title">Sales breakdown</h3>
        <table>
            <tbody>
                <tr>
                    <td>Product sales</td>
                    <td class="text-right">N$<?= formatCurrency($summary['product_sales_total'] ?? 0) ?></td>
                </tr>
                <tr>
                    <td>Gratuity (on orders)</td>
                    <td class="text-right">N$<?= formatCurrency($summary['gratuity_total'] ?? 0) ?></td>
                </tr>
                <tr>
                    <td>Manual tips</td>
                    <td class="text-right">N$<?= formatCurrency($summary['manual_tips_total'] ?? 0) ?></td>
                </tr>
                <tr>
                    <td>Cash back</td>
                    <td class="text-right">N$<?= formatCurrency($summary['cash_back_total'] ?? 0) ?></td>
                </tr>
                <?php if ($showPosOrdersRow): ?>
                <tr>
                    <td>POS orders (cash &amp; card)</td>
                    <td class="text-right">N$<?= formatCurrency($posOrdersCashCard) ?></td>
                </tr>
                <?php endif; ?>
                <?php if ($creditPaymentsCash > 0.009): ?>
                <tr>
                    <td>Credit payments (cash)</td>
                    <td class="text-right">N$<?= formatCurrency($creditPaymentsCash) ?></td>
                </tr>
                <?php endif; ?>
                <?php if ($creditPaymentsEft > 0.009): ?>
                <tr>
                    <td>Credit payments (card/EFT)</td>
                    <td class="text-right">N$<?= formatCurrency($creditPaymentsEft) ?></td>
                </tr>
                <?php endif; ?>
                <tr class="total-row">
                    <td><strong>Cash &amp; card total<?= $showPosOrdersRow ? ' (till)' : '' ?></strong></td>
                    <td class="text-right"><strong>N$<?= formatCurrency($tillCashCard) ?></strong></td>
                </tr>
                <?php if (($summary['credit_total'] ?? 0) > 0): ?>
                <tr>
                    <td>Credit sales (outstanding)</td>
                    <td class="text-right">N$<?= formatCurrency($summary['credit_total']) ?></td>
                </tr>
                <?php endif; ?>
                <tr class="total-row">
                    <td><strong>Sales subtotal</strong></td>
                    <td class="text-right"><strong>N$<?= formatCurrency($summary['sales_grand_total'] ?? $summary['grand_total']) ?></strong></td>
                </tr>
                <tr>
                    <td>Cash in</td>
                    <td class="text-right text-green">+ N$<?= formatCurrency($summary['cash_in_total'] ?? 0) ?></td>
                </tr>
                <tr>
                    <td>Cash out</td>
                    <td class="text-right text-red">− N$<?= formatCurrency($summary['cash_out_total'] ?? 0) ?></td>
                </tr>
                <tr class="total-row">
                    <td><strong>Grand total (after cash in/out)</strong></td>
                    <td class="text-right"><strong>N$<?= formatCurrency($summary['adjusted_grand_total'] ?? $summary['grand_total']) ?></strong></td>
                </tr>
            </tbody>
        </table>
