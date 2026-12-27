<?php

/**
 * Load / update cash_transactions rows editable from daily reports
 * (expenses, cash back, cash in, refunds).
 */

function reportEditableCashTxKinds(): array
{
    return ['cash-out', 'cash-in', 'refund'];
}

function reportCashTxKindFromRow(array $row): string
{
    $txnType = strtolower(trim((string) ($row['type'] ?? '')));
    if ($txnType === 'refund') {
        return 'refund';
    }
    if ($txnType === 'cash-in') {
        return 'cash_in';
    }
    $description = (string) ($row['description'] ?? '');
    if (preg_match('/cash\s*back/i', $description)) {
        return 'cash_back';
    }

    return 'expense';
}

function reportCashTxDisplayAmount(array $row): float
{
    return round(abs((float) ($row['amount'] ?? 0)), 2);
}

function reportCashTxAmountForStorage(string $txnType, float $positiveAmount): float
{
    $positiveAmount = round(abs($positiveAmount), 2);
    if ($txnType === 'refund') {
        return -$positiveAmount;
    }

    return $positiveAmount;
}

function loadReportEditableCashTransaction(PDO $db, int $id): array
{
    $placeholders = implode(',', array_fill(0, count(reportEditableCashTxKinds()), '?'));
    $stmt = $db->prepare(
        "SELECT id, type, amount, description, created_at, cashier_id
         FROM cash_transactions WHERE id = ? AND type IN ({$placeholders})"
    );
    $stmt->execute(array_merge([$id], reportEditableCashTxKinds()));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        throw new Exception('Transaction not found.');
    }

    return $row;
}
