<?php

declare(strict_types=1);

/**
 * Print CASH BACK breakdown on cash-up / Z-report receipts (matches admin cash-up summary).
 *
 * @param \Mike42\Escpos\Printer $printer
 * @param array<string, mixed> $orderData
 */
function cashupPrintReceiptCashBackSection($printer, array $orderData, int $receiptWidth, callable $formatLine): void
{
    $cashBackHubbly = (float) ($orderData['cash_back_hubbly'] ?? $orderData['hubbly'] ?? 0);
    $cashBackHansa = (float) ($orderData['cash_back_hansa'] ?? 0);
    $cashBackWine = (float) ($orderData['cash_back_wine'] ?? 0);
    $cashBackBeerhouse = (float) ($orderData['cash_back_beerhouse'] ?? $orderData['beerhouse'] ?? 0);
    $cashBackCustomer = (float) ($orderData['cash_back_customer'] ?? 0);
    $cashBackTotal = (float) ($orderData['cash_back_system'] ?? $orderData['cash_back'] ?? 0);
    if ($cashBackTotal <= 0) {
        $cashBackTotal = $cashBackHubbly + $cashBackHansa + $cashBackWine + $cashBackBeerhouse + $cashBackCustomer;
    }

    $hasCashBackPayload = array_key_exists('cash_back_hubbly', $orderData)
        || array_key_exists('cash_back_hansa', $orderData)
        || array_key_exists('cash_back_wine', $orderData)
        || array_key_exists('cash_back_beerhouse', $orderData)
        || array_key_exists('cash_back_customer', $orderData)
        || array_key_exists('cash_back_system', $orderData)
        || array_key_exists('cash_back', $orderData);
    $cashBackSectionEnabled = !array_key_exists('enable_cashback_section', $orderData)
        || !empty($orderData['enable_cashback_section']);
    $showCashBackSection = $cashBackSectionEnabled && ($hasCashBackPayload || $cashBackTotal > 0.004);

    if (!$showCashBackSection) {
        return;
    }

    $printer->text(str_repeat('-', $receiptWidth) . "\n");
    $printer->setJustification(\Mike42\Escpos\Printer::JUSTIFY_CENTER);
    $printer->setEmphasis(true);
    $printer->text("CASH BACK\n");
    $printer->setEmphasis(false);
    $printer->setJustification(\Mike42\Escpos\Printer::JUSTIFY_LEFT);
    $printer->text(str_repeat('-', $receiptWidth) . "\n");
    $printer->text($formatLine('Hubbly', $cashBackHubbly));
    $printer->text($formatLine('Hansa', $cashBackHansa));
    $printer->text($formatLine('Wine', $cashBackWine));
    $printer->text($formatLine('Beerhouse', $cashBackBeerhouse));
    $printer->text($formatLine('Customer', $cashBackCustomer));
    if ($cashBackTotal > 0.004) {
        $printer->setEmphasis(true);
        $printer->text($formatLine('Total Cash Back', $cashBackTotal));
        $printer->setEmphasis(false);
    }
    $printer->text(str_repeat('-', $receiptWidth) . "\n");
}