<?php
/**
 * Product cost (buying_price) vs selling price (price) validation.
 */

if (!function_exists('inventory_parse_optional_buying_price')) {
    /**
     * @param mixed $raw
     */
    function inventory_parse_optional_buying_price($raw): ?float
    {
        if ($raw === null) {
            return null;
        }
        $s = trim((string) $raw);
        if ($s === '') {
            return null;
        }
        if (!is_numeric($s)) {
            return null;
        }

        return (float) $s;
    }
}

if (!function_exists('inventory_cost_exceeds_selling_price')) {
    function inventory_cost_exceeds_selling_price(?float $buyingPrice, float $sellingPrice): bool
    {
        if ($buyingPrice === null) {
            return false;
        }

        return round($buyingPrice, 2) > round($sellingPrice, 2);
    }
}

if (!function_exists('inventory_validate_product_prices')) {
    /**
     * @return array{ok: bool, error: string|null}
     */
    function inventory_validate_product_prices(?float $buyingPrice, float $sellingPrice): array
    {
        if ($sellingPrice < 0) {
            return ['ok' => false, 'error' => 'Selling price cannot be negative'];
        }
        if ($buyingPrice !== null && $buyingPrice < 0) {
            return ['ok' => false, 'error' => 'Cost cannot be negative'];
        }
        if (inventory_cost_exceeds_selling_price($buyingPrice, $sellingPrice)) {
            return ['ok' => false, 'error' => 'Cost cannot be greater than selling price'];
        }

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('inventory_validate_inline_price_update')) {
    /**
     * @param array<string, mixed> $existingProduct
     * @return array{ok: bool, error: string|null}
     */
    function inventory_validate_inline_price_update(string $column, $newValue, array $existingProduct): array
    {
        $price = floatval($existingProduct['price'] ?? 0);
        $buyingPrice = inventory_parse_optional_buying_price($existingProduct['buying_price'] ?? null);

        if ($column === 'price') {
            if (!is_numeric($newValue)) {
                return ['ok' => false, 'error' => 'Invalid selling price'];
            }
            $price = (float) $newValue;
        } elseif ($column === 'buying_price') {
            if ($newValue === null || (is_string($newValue) && trim($newValue) === '')) {
                $buyingPrice = null;
            } elseif (is_numeric($newValue)) {
                $buyingPrice = (float) $newValue;
            } else {
                return ['ok' => false, 'error' => 'Invalid cost / buying price'];
            }
        } else {
            return ['ok' => true, 'error' => null];
        }

        return inventory_validate_product_prices($buyingPrice, $price);
    }
}
