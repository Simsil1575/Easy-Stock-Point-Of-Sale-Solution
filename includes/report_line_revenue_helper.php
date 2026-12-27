<?php

/**
 * Revenue for one POS order_items row.
 * `price` is usually line total (qty × unit); older rows may store unit price only.
 *
 * @param array<string, mixed> $row
 */
function reportOrderItemLineRevenue(array $row, ?float $catalogUnitPrice = null): float
{
    $qty = (float) ($row['quantity'] ?? 0);
    $price = (float) ($row['price'] ?? 0);
    if ($qty <= 0) {
        return 0.0;
    }
    if ($qty <= 1) {
        return round($price, 2);
    }

    $catalog = $catalogUnitPrice;
    if ($catalog === null || $catalog <= 0) {
        return round($price, 2);
    }

    if ($price >= ($catalog * $qty) * 0.95) {
        return round($price, 2);
    }
    if ($price <= $catalog * 1.05) {
        return round($price * $qty, 2);
    }

    return round($price, 2);
}

/**
 * Credit sale lines store unit price in `price`.
 *
 * @param array<string, mixed> $row
 */
function reportCreditItemLineRevenue(array $row): float
{
    $qty = (float) ($row['quantity'] ?? 0);
    $price = (float) ($row['price'] ?? 0);

    return round($qty * $price, 2);
}

/**
 * SQLite expression for order_items line revenue (requires products alias `p` on product name).
 */
function reportSqlOrderItemLineRevenue(string $oiAlias = 'oi', string $catalogPriceSql = 'COALESCE(p.price, 0)'): string
{
    $q = preg_replace('/[^a-zA-Z0-9_]/', '', $oiAlias) ?: 'oi';

    return "CASE
        WHEN CAST({$q}.quantity AS REAL) <= 1 THEN CAST({$q}.price AS REAL)
        WHEN CAST({$q}.price AS REAL) >= ({$catalogPriceSql} * CAST({$q}.quantity AS REAL)) * 0.95
             AND ({$catalogPriceSql} > 0) THEN CAST({$q}.price AS REAL)
        WHEN ({$catalogPriceSql} > 0) AND CAST({$q}.price AS REAL) <= ({$catalogPriceSql} * 1.05)
            THEN CAST({$q}.price AS REAL) * CAST({$q}.quantity AS REAL)
        ELSE CAST({$q}.price AS REAL)
    END";
}

function reportSqlCreditItemLineRevenue(string $csiAlias = 'csi'): string
{
    $q = preg_replace('/[^a-zA-Z0-9_]/', '', $csiAlias) ?: 'csi';

    return "CAST({$q}.price AS REAL) * CAST({$q}.quantity AS REAL)";
}
