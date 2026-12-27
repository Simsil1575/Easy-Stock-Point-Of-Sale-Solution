<?php

declare(strict_types=1);

function ensureProductDiscountSchema(PDO $db): void
{
    $columns = $db->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC);
    $names = array_column($columns, 'name');

    $migrations = [
        'discount' => 'ALTER TABLE products ADD COLUMN discount REAL DEFAULT 0',
        'discount_type' => "ALTER TABLE products ADD COLUMN discount_type TEXT NOT NULL DEFAULT ''",
        'discount_bundle_qty' => 'ALTER TABLE products ADD COLUMN discount_bundle_qty INTEGER DEFAULT NULL',
        'discount_bundle_price' => 'ALTER TABLE products ADD COLUMN discount_bundle_price REAL DEFAULT NULL',
        'discount_fixed_amount' => 'ALTER TABLE products ADD COLUMN discount_fixed_amount REAL DEFAULT NULL',
        'discount_start' => 'ALTER TABLE products ADD COLUMN discount_start TEXT DEFAULT NULL',
        'discount_end' => 'ALTER TABLE products ADD COLUMN discount_end TEXT DEFAULT NULL',
        'discount_qty_limit' => 'ALTER TABLE products ADD COLUMN discount_qty_limit INTEGER DEFAULT NULL',
        'discount_qty_sold' => 'ALTER TABLE products ADD COLUMN discount_qty_sold INTEGER DEFAULT 0',
    ];

    foreach ($migrations as $column => $sql) {
        if (!in_array($column, $names, true)) {
            $db->exec($sql);
        }
    }
}

/** @deprecated Use ensureProductDiscountSchema() */
function ensureProductDiscountDealColumns(PDO $db): void
{
    ensureProductDiscountSchema($db);
}

function productDiscountType(array $product): string
{
    $type = strtolower(trim((string) ($product['discount_type'] ?? '')));
    if ($type === 'multibuy') {
        return 'multibuy';
    }
    if ($type === 'fixed') {
        return 'fixed';
    }
    if ($type === 'percent' || ((float) ($product['discount'] ?? 0) > 0)) {
        return 'percent';
    }

    return '';
}

function productDiscountUnitPrice(float $listPrice, array $product): float
{
    $type = productDiscountType($product);
    if ($type === 'fixed') {
        $off = (float) ($product['discount_fixed_amount'] ?? 0);

        return max(0.0, $listPrice - $off);
    }
    if ($type === 'percent') {
        return max(0.0, $listPrice * (1 - ((float) ($product['discount'] ?? 0)) / 100));
    }

    return $listPrice;
}

function productDiscountQtyLimitReached(array $product): bool
{
    $limit = $product['discount_qty_limit'] ?? null;
    if ($limit === null || $limit === '' || (int) $limit <= 0) {
        return false;
    }

    return (int) ($product['discount_qty_sold'] ?? 0) >= (int) $limit;
}

function productDiscountDatesActive(array $product): bool
{
    $start = trim((string) ($product['discount_start'] ?? ''));
    $end = trim((string) ($product['discount_end'] ?? ''));
    if ($start === '' && $end === '') {
        return true;
    }

    $today = date('Y-m-d');
    if ($start !== '' && date('Y-m-d', strtotime($start)) > $today) {
        return false;
    }
    if ($end !== '' && date('Y-m-d', strtotime($end)) < $today) {
        return false;
    }

    return true;
}

function productDiscountIsScheduled(array $product): bool
{
    if (!productHasConfiguredDeal($product)) {
        return false;
    }
    $start = trim((string) ($product['discount_start'] ?? ''));
    if ($start === '') {
        return false;
    }

    return date('Y-m-d', strtotime($start)) > date('Y-m-d');
}

function productDiscountIsExpired(array $product): bool
{
    if (!productHasConfiguredDeal($product)) {
        return false;
    }
    $end = trim((string) ($product['discount_end'] ?? ''));
    if ($end === '') {
        return false;
    }

    return date('Y-m-d', strtotime($end)) < date('Y-m-d');
}

function productDiscountDateRangeLabel(array $product): string
{
    $start = trim((string) ($product['discount_start'] ?? ''));
    $end = trim((string) ($product['discount_end'] ?? ''));
    if ($start === '' && $end === '') {
        return 'No date limit';
    }
    if ($start !== '' && $end !== '') {
        return date('d M Y', strtotime($start)) . ' → ' . date('d M Y', strtotime($end));
    }
    if ($start !== '') {
        return 'From ' . date('d M Y', strtotime($start));
    }

    return 'Until ' . date('d M Y', strtotime($end));
}

/** SQL: deal is within its optional start/end window (ignores qty limit). */
function productDiscountInActiveDateRangeSql(string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';

    return "(COALESCE({$p}discount_start, '') = '' OR date({$p}discount_start) <= date('now'))
        AND (COALESCE({$p}discount_end, '') = '' OR date({$p}discount_end) >= date('now'))";
}

function productHasConfiguredDeal(array $product): bool
{
    $type = productDiscountType($product);
    if ($type === 'multibuy') {
        return (int) ($product['discount_bundle_qty'] ?? 0) > 0
            && (float) ($product['discount_bundle_price'] ?? 0) > 0;
    }
    if ($type === 'fixed') {
        return (float) ($product['discount_fixed_amount'] ?? 0) > 0;
    }
    if ($type === 'percent') {
        return (float) ($product['discount'] ?? 0) > 0;
    }

    return false;
}

function productIsActiveDeal(array $product): bool
{
    if (!productHasConfiguredDeal($product)) {
        return false;
    }
    if (!productDiscountDatesActive($product)) {
        return false;
    }
    if (productDiscountQtyLimitReached($product)) {
        return false;
    }

    return true;
}

/**
 * @return array{label: string, line_total: float, unit_equiv: float|null}
 */
function productDiscountPricingPreview(array $product, float $listPrice, int $quantity = 1): array
{
    $quantity = max(1, $quantity);
    if (!productIsActiveDeal($product)) {
        return [
            'label' => '',
            'line_total' => $listPrice * $quantity,
            'unit_equiv' => $listPrice,
        ];
    }

    $type = productDiscountType($product);
    if ($type === 'multibuy') {
        $buyQty = (int) $product['discount_bundle_qty'];
        $bundlePrice = (float) $product['discount_bundle_price'];
        $sets = intdiv($quantity, $buyQty);
        $remainder = $quantity % $buyQty;
        $lineTotal = $sets * $bundlePrice + $remainder * $listPrice;

        return [
            'label' => $buyQty . ' for N$' . number_format($bundlePrice, 2),
            'line_total' => $lineTotal,
            'unit_equiv' => $lineTotal / $quantity,
        ];
    }

    if ($type === 'fixed') {
        $off = (float) $product['discount_fixed_amount'];
        $unit = productDiscountUnitPrice($listPrice, $product);

        return [
            'label' => 'N$' . number_format($off, 2) . ' off',
            'line_total' => $unit * $quantity,
            'unit_equiv' => $unit,
        ];
    }

    $unit = productDiscountUnitPrice($listPrice, $product);

    return [
        'label' => rtrim(rtrim(number_format((float) $product['discount'], 1), '0'), '.') . '% off',
        'line_total' => $unit * $quantity,
        'unit_equiv' => $unit,
    ];
}

function productDiscountDealSummary(array $product): string
{
    if (!productHasConfiguredDeal($product)) {
        return '';
    }

    $type = productDiscountType($product);
    if ($type === 'multibuy') {
        $buyQty = (int) ($product['discount_bundle_qty'] ?? 0);
        $bundlePrice = (float) ($product['discount_bundle_price'] ?? 0);
        if ($buyQty <= 0 || $bundlePrice <= 0) {
            return '';
        }

        return 'Buy ' . $buyQty . ' for N$' . number_format($bundlePrice, 2);
    }

    if ($type === 'fixed') {
        $off = (float) ($product['discount_fixed_amount'] ?? 0);
        if ($off <= 0) {
            return '';
        }

        return 'N$' . number_format($off, 2) . ' off each';
    }

    if ((float) ($product['discount'] ?? 0) > 0) {
        return rtrim(rtrim(number_format((float) $product['discount'], 1), '0'), '.') . '% off';
    }

    return '';
}

/** SQL fragment: product has any deal configured (before date/qty checks). */
function productDiscountConfiguredSql(string $alias = ''): string
{
    $p = $alias !== '' ? $alias . '.' : '';

    return "(
        (COALESCE({$p}discount_type, '') = 'multibuy' AND COALESCE({$p}discount_bundle_qty, 0) > 0 AND COALESCE({$p}discount_bundle_price, 0) > 0)
        OR
        (COALESCE({$p}discount_type, '') = 'fixed' AND COALESCE({$p}discount_fixed_amount, 0) > 0)
        OR
        ((COALESCE({$p}discount_type, '') = '' OR COALESCE({$p}discount_type, '') = 'percent') AND COALESCE({$p}discount, 0) > 0)
    )";
}

function productDiscountClearSqlAssignments(): string
{
    return "discount = 0, discount_start = NULL, discount_end = NULL, discount_type = '', discount_bundle_qty = NULL, discount_bundle_price = NULL, discount_fixed_amount = NULL, discount_qty_limit = NULL, discount_qty_sold = 0";
}