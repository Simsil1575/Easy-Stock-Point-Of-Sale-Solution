<?php

declare(strict_types=1);

/**
 * Cashier POS cash-up: optional prompt to enter counted cash and EFT on hand (over/short).
 */
function ensureCashierCashupRequireOnHandColumn(PDO $db): void
{
    static $done = [];
    $key = spl_object_id($db);
    if (isset($done[$key])) {
        return;
    }
    try {
        $db->exec(
            'ALTER TABLE product_settings ADD COLUMN cashier_cashup_require_on_hand BOOLEAN NOT NULL DEFAULT 0'
        );
    } catch (PDOException $e) {
        // Column may already exist.
    }
    $done[$key] = true;
}

function loadCashierCashupRequireOnHand(PDO $db): bool
{
    ensureCashierCashupRequireOnHandColumn($db);
    $row = $db->query(
        'SELECT cashier_cashup_require_on_hand FROM product_settings LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    return !empty($row['cashier_cashup_require_on_hand']);
}

function ensureCashupEmailAfterPrintColumn(PDO $db): void
{
    static $done = [];
    $key = spl_object_id($db);
    if (isset($done[$key])) {
        return;
    }
    try {
        $db->exec(
            'ALTER TABLE product_settings ADD COLUMN cashup_email_after_print BOOLEAN NOT NULL DEFAULT 1'
        );
    } catch (PDOException $e) {
        // Column may already exist.
    }
    $done[$key] = true;
}

function loadCashupEmailAfterPrint(PDO $db): bool
{
    ensureCashupEmailAfterPrintColumn($db);
    $row = $db->query(
        'SELECT cashup_email_after_print FROM product_settings LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);
    if (!$row || !array_key_exists('cashup_email_after_print', $row)) {
        return true;
    }

    return (int) $row['cashup_email_after_print'] === 1;
}