<?php

/**
 * Build receipt payload for cash back printing.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function buildCashBackReceiptData(array $params): array
{
    $amount = floatval($params['amount'] ?? 0);

    return [
        'is_cash_back_receipt' => true,
        'print_only' => true,
        'order_id' => $params['order_id'] ?? null,
        'cash_transaction_id' => $params['cash_transaction_id'] ?? null,
        'amount' => $amount,
        'total' => $amount,
        'payment_method' => 'cash',
        'wallet_provider' => $params['wallet_provider'] ?? 'Customer',
        'transaction_ref' => $params['transaction_ref'] ?? '',
        'transaction_date' => $params['transaction_date'] ?? date('Y-m-d'),
        'cashier_username' => $params['cashier_username'] ?? 'Unknown',
        'description' => $params['description'] ?? 'Cash Back',
        'is_cash_back_copy' => !empty($params['is_cash_back_copy']),
    ];
}

/**
 * Single receipt for a multi-line cash back batch (one customer + one copy).
 *
 * @param array<int, array<string, mixed>> $processed Rows from process_cashback.php
 */
function buildCashBackBatchReceiptData(array $processed, string $cashierUsername, string $transactionDate = ''): array
{
    $lines = [];
    $total = 0.0;

    foreach ($processed as $row) {
        if (!is_array($row)) {
            continue;
        }
        $receipt = is_array($row['cash_back_receipt'] ?? null) ? $row['cash_back_receipt'] : [];
        $amount = round((float) ($row['amount'] ?? $receipt['amount'] ?? 0), 2);
        if ($amount <= 0) {
            continue;
        }
        $provider = (string) ($row['wallet_provider'] ?? $receipt['wallet_provider'] ?? 'Customer');
        $lines[] = [
            'wallet_provider' => $provider,
            'amount' => $amount,
            'description' => (string) ($receipt['description'] ?? ('Cash Back' . ($provider !== 'Customer' ? ' - ' . $provider : ''))),
            'order_id' => $receipt['order_id'] ?? null,
            'cash_transaction_id' => $receipt['cash_transaction_id'] ?? null,
            'transaction_ref' => $receipt['transaction_ref'] ?? '',
        ];
        $total += $amount;
    }

    $total = round($total, 2);
    if ($transactionDate === '') {
        $transactionDate = (string) ($processed[0]['cash_back_receipt']['transaction_date'] ?? date('Y-m-d'));
    }

    return [
        'is_cash_back_receipt' => true,
        'is_cash_back_batch' => true,
        'print_single_slip' => true,
        'print_only' => true,
        'amount' => $total,
        'total' => $total,
        'payment_method' => 'cash',
        'cash_back_lines' => $lines,
        'line_count' => count($lines),
        'transaction_date' => $transactionDate,
        'cashier_username' => $cashierUsername,
        'description' => 'Cash Back (' . count($lines) . ' lines)',
        'wallet_provider' => count($lines) === 1 ? ($lines[0]['wallet_provider'] ?? 'Customer') : 'Multiple',
        'is_cash_back_copy' => false,
    ];
}
