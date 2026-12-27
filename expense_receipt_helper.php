<?php

/** Build created_at for a cash-out expense from date and optional time (HH:MM or HH:MM:SS). */
function buildExpenseCreatedAt(string $date, ?string $time = null): string
{
    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }

    $time = trim((string) ($time ?? ''));
    if ($time === '' || !preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time)) {
        $time = date('H:i:s');
    } elseif (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
        $time .= ':00';
    }

    return $date . ' ' . $time;
}

/**
 * Build receipt payload for expense / cash-out printing.
 *
 * @param array<string, mixed> $params
 * @return array<string, mixed>
 */
function buildExpenseReceiptData(array $params): array
{
    $amount = abs(floatval($params['amount'] ?? 0));
    $isRefund = !empty($params['is_refund']);
    $txnType = strtolower(trim((string) ($params['cash_transaction_type'] ?? 'cash-out')));
    if ($isRefund) {
        $txnType = 'refund';
    }

    return [
        'is_expense_receipt' => true,
        'print_only' => true,
        'cash_transaction_id' => $params['cash_transaction_id'] ?? null,
        'cash_transaction_type' => $txnType,
        'amount' => $amount,
        'total' => $amount,
        'description' => trim((string) ($params['description'] ?? '')) !== ''
            ? trim((string) $params['description'])
            : ($isRefund ? 'Refund' : ($txnType === 'cash-in' ? 'Cash In' : 'Expense')),
        'is_refund' => $isRefund,
        'is_expense_copy' => !empty($params['is_expense_copy']),
        'cashier_username' => $params['cashier_username'] ?? 'Unknown',
        'created_at' => $params['created_at'] ?? null,
        'payment_method' => 'cash',
    ];
}

/**
 * Insert one expense (cash-out) and return receipt payload.
 *
 * @param array{mac: ?string, name: ?string} $terminal
 * @return array{transaction_id: int, amount: float, description: string, receipt_data: array<string, mixed>}
 */
function recordExpenseCashOut(
    PDO $db,
    string $chargedCashier,
    float $amount,
    string $description,
    string $createdAt,
    array $terminal
): array {
    if ($amount <= 0) {
        throw new InvalidArgumentException('Amount must be greater than zero');
    }
    if ($description === '') {
        throw new InvalidArgumentException('Description is required');
    }

    $stmt = $db->prepare(
        'INSERT INTO cash_transactions (type, amount, description, cashier_id, created_at, terminal_mac, terminal_name)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        'cash-out',
        $amount,
        $description,
        $chargedCashier,
        $createdAt,
        $terminal['mac'] ?? null,
        $terminal['name'] ?? null,
    ]);
    $transactionId = (int) $db->lastInsertId();

    $receiptData = buildExpenseReceiptData([
        'cash_transaction_id' => $transactionId,
        'amount' => $amount,
        'description' => $description,
        'cash_transaction_type' => 'cash-out',
        'cashier_username' => $chargedCashier,
        'created_at' => $createdAt,
    ]);

    return [
        'transaction_id' => $transactionId,
        'amount' => $amount,
        'description' => $description,
        'receipt_data' => $receiptData,
    ];
}

/** Attach receipt_data to an inserted cash_transactions row (ajax responses). */
function attachCashTransactionReceipt(array $transactionRow): array
{
    $txnType = strtolower(trim((string) ($transactionRow['type'] ?? 'cash-out')));

    $transactionRow['receipt_data'] = buildExpenseReceiptData([
        'cash_transaction_id' => (int) ($transactionRow['id'] ?? 0),
        'amount' => abs(floatval($transactionRow['amount'] ?? 0)),
        'description' => $transactionRow['description'] ?? '',
        'cash_transaction_type' => $txnType,
        'is_refund' => $txnType === 'refund',
        'cashier_username' => (string) ($transactionRow['cashier_id'] ?? 'Unknown'),
        'created_at' => $transactionRow['created_at'] ?? null,
    ]);

    return $transactionRow;
}

/**
 * One expense receipt for multiple cash-out lines (same date/time batch).
 *
 * @param array<int, array<string, mixed>> $recorded
 */
function buildExpenseBatchReceiptData(array $recorded, string $cashierUsername, string $createdAt): array
{
    $lines = [];
    $total = 0.0;

    foreach ($recorded as $row) {
        if (!is_array($row)) {
            continue;
        }
        $amount = round(abs((float) ($row['amount'] ?? 0)), 2);
        if ($amount <= 0) {
            continue;
        }
        $description = trim((string) ($row['description'] ?? ''));
        if ($description === '') {
            $description = 'Expense';
        }
        $receipt = is_array($row['receipt_data'] ?? null) ? $row['receipt_data'] : [];
        $lines[] = [
            'description' => $description,
            'amount' => $amount,
            'cash_transaction_id' => $row['transaction_id'] ?? $receipt['cash_transaction_id'] ?? null,
        ];
        $total += $amount;
    }

    $total = round($total, 2);
    $lineCount = count($lines);

    return [
        'is_expense_receipt' => true,
        'is_expense_batch' => true,
        'print_single_slip' => true,
        'print_only' => true,
        'cash_transaction_type' => 'cash-out',
        'amount' => $total,
        'total' => $total,
        'expense_lines' => $lines,
        'line_count' => $lineCount,
        'description' => $lineCount === 1 ? ($lines[0]['description'] ?? 'Expense') : 'Expenses (' . $lineCount . ' lines)',
        'is_refund' => false,
        'is_expense_copy' => false,
        'cashier_username' => $cashierUsername,
        'created_at' => $createdAt !== '' ? $createdAt : null,
        'payment_method' => 'cash',
    ];
}
