<?php
/**
 * Normalize EFT on-hand vs expected for cash-up receipts (Z-report / master report).
 */
declare(strict_types=1);

/**
 * @return array{card_sales_expected: float, eft_on_hand: float, eft_over_short: float}
 */
function cashupAlignEftOnHandToExpected(float $cardSalesExpected, ?float $eftOnHand = null): array
{
    $expected = round((float) $cardSalesExpected, 2);
    $onHand = round($eftOnHand !== null ? (float) $eftOnHand : $expected, 2);

    return [
        'card_sales_expected' => $expected,
        'eft_on_hand' => $onHand,
        'eft_over_short' => round($onHand - $expected, 2),
    ];
}
