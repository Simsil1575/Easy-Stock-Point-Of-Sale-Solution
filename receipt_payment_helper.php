<?php
/**
 * Shared receipt payment helpers (mixed cash + EFT change, etc.)
 */
if (!function_exists('mixed_payment_eft_ceiling')) {
    /** Max EFT allowed when cash portion is fixed (remaining balance after cash). */
    function mixed_payment_eft_ceiling(float $amountDue, float $cash): float
    {
        return round(max(0.0, $amountDue - $cash), 2);
    }
}

if (!function_exists('mixed_payment_eft_exceeds_ceiling')) {
    function mixed_payment_eft_exceeds_ceiling(float $amountDue, float $cash, float $eft): bool
    {
        return $eft > mixed_payment_eft_ceiling($amountDue, $cash) + 0.005;
    }
}

if (!function_exists('mixed_payment_eft_for_sale')) {
    /** EFT amount applied to the sale (tendered EFT capped to remaining after cash). */
    function mixed_payment_eft_for_sale(float $amountDue, float $cash, float $eftTendered): float
    {
        $ceiling = mixed_payment_eft_ceiling($amountDue, $cash);

        return round(min($eftTendered, $ceiling), 2);
    }
}

if (!function_exists('mixed_payment_cash_change')) {
    /**
     * Cash change for mixed payment when cash + EFT tendered exceeds amount due.
     */
    function mixed_payment_cash_change(float $amountDue, float $cash, float $eft): float
    {
        return round(max(0.0, $cash + $eft - $amountDue), 2);
    }
}

if (!function_exists('receipt_mixed_payment_change')) {
    /**
     * Change to return when customer tendered more cash + EFT than amount due.
     *
     * @param array<string,mixed> $data Receipt payload (cash_amount, eft_amount, cash_received)
     */
    function receipt_mixed_payment_change(array $data, float $amountDue): float
    {
        $cash = floatval($data['cash_amount'] ?? $data['cash_received'] ?? 0);
        $eft = floatval($data['eft_amount'] ?? 0);

        return mixed_payment_cash_change($amountDue, $cash, $eft);
    }
}

if (!function_exists('receipt_payment_cash_back')) {
    /**
     * Cash change to give back (EFT overpayment or explicit cash_back on receipt payload).
     *
     * @param array<string,mixed> $data
     */
    function receipt_payment_cash_back(array $data): float
    {
        return round(floatval($data['cash_back'] ?? $data['cash_back_amount'] ?? 0), 2);
    }
}

if (!function_exists('receipt_should_open_drawer')) {
    /**
     * Whether the cash drawer should open for this receipt payload.
     *
     * @param array<string,mixed> $data
     */
    function receipt_should_open_drawer(array $data): bool
    {
        if (!empty($data['open_drawer_only']) || !empty($data['force_open_drawer'])) {
            return true;
        }

        if (!empty($data['is_cash_back_receipt']) && empty($data['is_cash_back_copy'])) {
            return true;
        }

        if (receipt_payment_cash_back($data) > 0.001) {
            return true;
        }

        $method = strtolower(trim((string) ($data['payment_method'] ?? '')));

        if ($method === 'cash') {
            return true;
        }

        if ($method === 'mixed') {
            $cash = floatval($data['cash_amount'] ?? $data['cash_received'] ?? 0);

            return $cash > 0.001;
        }

        if ($method === 'credit' || $method === 'medical_aid') {
            return false;
        }

        return false;
    }
}

if (!function_exists('receipt_should_pulse_drawer_for_print')) {
    /**
     * Whether drawer pulse should run before/during a receipt print job.
     *
     * @param array<string,mixed> $data
     */
    function receipt_should_pulse_drawer_for_print(array $data): bool
    {
        if (!empty($data['is_cash_back_copy'])) {
            return false;
        }

        // Audit copies — reprints and void receipts must not open the drawer
        if (!empty($data['is_reprint']) || !empty($data['is_void_receipt'])) {
            return false;
        }

        if (isset($data['creditor_id']) && !isset($data['is_payment_receipt'])) {
            return false;
        }

        if (!empty($data['is_cashup_report'])
            || !empty($data['is_balance_receipt'])
            || !empty($data['is_tab_balance_receipt'])) {
            return false;
        }

        return receipt_should_open_drawer($data);
    }
}

if (!function_exists('resolve_order_total_from_payment')) {
    /**
     * Amount stored on orders.total — use payment tendered for EFT/mixed overrides, else cart/due total.
     *
     * @param array<string,mixed> $payment eft_amount, cash_amount
     */
    function resolve_order_total_from_payment(float $lineItemsTotal, string $paymentMethod, array $payment = []): float
    {
        $method = strtolower(trim($paymentMethod));
        $due = round($lineItemsTotal, 2);
        if (in_array($method, ['e-wallet', 'eft'], true)) {
            $eft = round((float) ($payment['eft_amount'] ?? 0), 2);
            if ($eft > 0.001) {
                if ($due > 0.001 && $eft + 0.001 >= $due) {
                    return $due;
                }

                return $eft;
            }
        }
        if ($method === 'mixed') {
            $cash = round((float) ($payment['cash_amount'] ?? 0), 2);
            $eft = round((float) ($payment['eft_amount'] ?? 0), 2);
            $tendered = round($cash + $eft, 2);
            if ($tendered > 0.001) {
                if ($due > 0.001 && $tendered + 0.001 >= $due) {
                    return $due;
                }

                return $tendered;
            }
        }

        return $due;
    }
}

if (!function_exists('receipt_line_item_amount')) {
    /**
     * Line amount for receipt rows.
     * POS order_items and cart payloads store line total in `price`; credit_sale_items use unit price.
     *
     * @param array<string,mixed> $item
     */
    function receipt_line_item_amount(array $item, bool $priceIsLineTotal = true): float
    {
        $qty = max(0.001, floatval($item['quantity'] ?? 1));
        $price = floatval($item['price'] ?? 0);
        if ($priceIsLineTotal) {
            return round($price, 2);
        }

        return round($qty * $price, 2);
    }
}

if (!function_exists('receipt_void_items_subtotal')) {
    /**
     * @param list<array<string,mixed>> $items
     */
    function receipt_void_items_subtotal(array $items, bool $priceIsLineTotal = true): float
    {
        $sum = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sum += receipt_line_item_amount($item, $priceIsLineTotal);
        }

        return round($sum, 2);
    }
}

if (!function_exists('receipt_void_display_eft_amount')) {
    /**
     * EFT amount to show on void/refund receipts (matches sale total when DB/client EFT is wrong).
     *
     * @param array<string,mixed> $data
     */
    function receipt_void_display_eft_amount(array $data, float $itemsSubtotal): ?float
    {
        $method = strtolower(trim((string) ($data['payment_method'] ?? '')));
        $orderTotal = round(floatval($data['total'] ?? 0), 2);
        if ($orderTotal <= 0.001) {
            $orderTotal = round($itemsSubtotal, 2);
        }
        $eft = round(floatval($data['eft_amount'] ?? 0), 2);

        if ($method === 'mixed') {
            return $eft > 0.001 ? $eft : null;
        }

        if (!in_array($method, ['e-wallet', 'eft'], true)) {
            return $eft > 0.001 ? $eft : null;
        }

        if ($eft <= 0.001) {
            return $orderTotal > 0.001 ? $orderTotal : null;
        }

        if ($orderTotal > 0.001 && $eft + 0.02 < $orderTotal) {
            return $orderTotal;
        }

        return $eft;
    }
}

if (!function_exists('receipt_void_payment_method_label')) {
    function receipt_void_payment_method_label(?string $method): string
    {
        $m = strtolower(trim((string) $method));
        if ($m === 'e-wallet' || $m === 'eft') {
            return 'EFT';
        }

        return $method !== null && trim($method) !== '' ? trim($method) : 'cash';
    }
}

if (!function_exists('normalize_eft_wallet_provider')) {
    /**
     * Display/storage label for card/EFT provider (empty or legacy "Unknown" → Credit Card).
     */
    function normalize_eft_wallet_provider(?string $provider): string
    {
        $label = trim((string) $provider);
        if ($label === '' || strcasecmp($label, 'Unknown') === 0) {
            return 'Credit Card';
        }

        return $label;
    }
}
