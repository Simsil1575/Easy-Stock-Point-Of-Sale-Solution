<?php

/**
 * Shared cash-back accounting: till cash-out and optional synthetic order + eft_payments.
 * Description should contain "Cash Back" for cash-up / reporting queries.
 *
 * @param bool $recordEftSide When true, also inserts orders + eft_payments (card side), if eft_payments table exists.
 */
/**
 * @return array{order_id: int|null, cash_transaction_id: int|null}
 */
function recordCashBackAccounting(
    PDO $db,
    float $amount,
    string $cashierId,
    string $timestamp,
    string $description,
    bool $recordEftSide,
    string $walletProvider = 'Customer',
    string $transactionRef = '',
    ?string $terminalMac = null,
    ?string $terminalName = null
): array {
    if ($amount <= 0) {
        return ['order_id' => null, 'cash_transaction_id' => null];
    }

    try {
        $stmt = $db->prepare(
            'INSERT INTO cash_transactions (type, amount, description, cashier_id, created_at, terminal_mac, terminal_name)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'cash-out',
            $amount,
            $description,
            $cashierId,
            $timestamp,
            $terminalMac,
            $terminalName,
        ]);
    } catch (PDOException $e) {
        $stmt = $db->prepare('INSERT INTO cash_transactions (type, amount, description, cashier_id, created_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute(['cash-out', $amount, $description, $cashierId, $timestamp]);
    }
    $cashTransactionId = (int) $db->lastInsertId();

    if (!$recordEftSide) {
        return ['order_id' => null, 'cash_transaction_id' => $cashTransactionId ?: null];
    }

    $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
    if (!$eftTableExists) {
        return ['order_id' => null, 'cash_transaction_id' => $cashTransactionId ?: null];
    }

    try {
        $orderStmt = $db->prepare(
            'INSERT INTO orders (total, cash_received, created_at, cashier_id, terminal_mac, terminal_name)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $orderStmt->execute([$amount, 0, $timestamp, $cashierId, $terminalMac, $terminalName]);
    } catch (PDOException $e) {
        $orderStmt = $db->prepare('INSERT INTO orders (total, cash_received, created_at, cashier_id) VALUES (?, ?, ?, ?)');
        $orderStmt->execute([$amount, 0, $timestamp, $cashierId]);
    }
    $orderId = (int) $db->lastInsertId();

    try {
        $eftStmt = $db->prepare(
            'INSERT INTO eft_payments (order_id, transaction_ref, wallet_provider, amount, cashier_id, payment_date, terminal_mac, terminal_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $eftStmt->execute([
            $orderId,
            $transactionRef !== '' ? $transactionRef : 'Cash Back',
            $walletProvider !== '' ? $walletProvider : 'Customer',
            $amount,
            $cashierId,
            $timestamp,
            $terminalMac,
            $terminalName,
        ]);
    } catch (PDOException $e) {
        $eftStmt = $db->prepare(
            'INSERT INTO eft_payments (order_id, transaction_ref, wallet_provider, amount, cashier_id, payment_date)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $eftStmt->execute([
            $orderId,
            $transactionRef !== '' ? $transactionRef : 'Cash Back',
            $walletProvider !== '' ? $walletProvider : 'Customer',
            $amount,
            $cashierId,
            $timestamp,
        ]);
    }

    return [
        'order_id' => $orderId > 0 ? $orderId : null,
        'cash_transaction_id' => $cashTransactionId > 0 ? $cashTransactionId : null,
    ];
}

/**
 * Cash leaving the till for EFT/mixed change on an existing sale (no duplicate EFT order).
 *
 * @return int|null cash_transactions.id
 */
function recordOrderSaleCashBack(
    PDO $db,
    int $orderId,
    float $amount,
    string $cashierId,
    string $timestamp,
    ?string $walletProvider = null,
    ?string $transactionRef = null,
    ?string $terminalMac = null,
    ?string $terminalName = null
): ?int {
    if ($orderId <= 0 || $amount <= 0) {
        return null;
    }

    $description = 'Cash Back - Order #' . $orderId;
    // Only tag known cash-back providers (not payment methods like "Credit Card" / "EFT")
    $provider = trim((string) $walletProvider);
    $knownProviders = ['hubbly', 'hansa', 'wine', 'beerhouse', 'beerhaus'];
    if ($provider !== '' && in_array(strtolower($provider), $knownProviders, true)) {
        $description .= ' - ' . $provider;
    }
    $ref = trim((string) $transactionRef);
    if ($ref !== '') {
        $description .= ' (Ref: ' . $ref . ')';
    }

    try {
        $stmt = $db->prepare(
            'INSERT INTO cash_transactions (type, amount, description, cashier_id, created_at, terminal_mac, terminal_name)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            'cash-out',
            $amount,
            $description,
            $cashierId,
            $timestamp,
            $terminalMac,
            $terminalName,
        ]);

        $id = (int) $db->lastInsertId();

        return $id > 0 ? $id : null;
    } catch (PDOException $e) {
        $stmt = $db->prepare(
            'INSERT INTO cash_transactions (type, amount, description, cashier_id, created_at) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute(['cash-out', $amount, $description, $cashierId, $timestamp]);
        $id = (int) $db->lastInsertId();

        return $id > 0 ? $id : null;
    }
}

/** Remove till cash-out lines tied to a POS order cash-back. */
function deleteCashBackAccountingForOrder(PDO $db, int $orderId): void
{
    if ($orderId <= 0) {
        return;
    }

    $stmt = $db->prepare("DELETE FROM cash_transactions WHERE type = 'cash-out' AND description LIKE ?");
    $stmt->execute(['%Order #' . $orderId . '%']);
}
