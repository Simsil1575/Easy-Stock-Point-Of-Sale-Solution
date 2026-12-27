<?php

/**
 * Resolve creditors.id for report credit edit (match by name, or create).
 */
function reportCreditEditCreditorIdForName(PDO $db, string $name): int
{
    $name = trim($name);
    if ($name === '') {
        throw new Exception('Creditor name is required.');
    }

    $stmt = $db->prepare('SELECT id FROM creditors WHERE TRIM(name) = ? COLLATE NOCASE LIMIT 1');
    $stmt->execute([$name]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        return (int) $id;
    }

    $ins = $db->prepare("INSERT INTO creditors (name, active, created_at) VALUES (?, 1, datetime('now'))");
    $ins->execute([$name]);

    return (int) $db->lastInsertId();
}

/**
 * Datetime shown in edit modal and stored on save for report credit rows.
 */
function reportCreditEditResolveDatetime(
    PDO $db,
    int $creditId,
    int $paymentId,
    int $eftPaymentId,
    string $creditSaleCreatedAt
): string {
    if ($paymentId > 0) {
        $stmt = $db->prepare('SELECT payment_date FROM payments WHERE id = ? AND sale_id = ? LIMIT 1');
        $stmt->execute([$paymentId, $creditId]);
        $dt = $stmt->fetchColumn();
        if ($dt !== false && trim((string) $dt) !== '') {
            return (string) $dt;
        }
    }
    if ($eftPaymentId > 0) {
        $stmt = $db->prepare('SELECT payment_date FROM eft_payments WHERE id = ? AND order_id = ? LIMIT 1');
        $stmt->execute([$eftPaymentId, $creditId]);
        $dt = $stmt->fetchColumn();
        if ($dt !== false && trim((string) $dt) !== '') {
            return (string) $dt;
        }
    }

    return $creditSaleCreatedAt;
}

/**
 * Persist edited datetime for the row type being edited (payment, EFT, or unpaid sale).
 */
function reportCreditEditApplyDatetime(
    PDO $db,
    int $creditId,
    int $paymentId,
    int $eftPaymentId,
    string $createdAtSql
): void {
    if ($paymentId > 0) {
        $stmt = $db->prepare('UPDATE payments SET payment_date = ? WHERE id = ? AND sale_id = ?');
        $stmt->execute([$createdAtSql, $paymentId, $creditId]);
        if ($stmt->rowCount() < 1) {
            throw new Exception('Credit payment record not found.');
        }

        return;
    }
    if ($eftPaymentId > 0) {
        $stmt = $db->prepare('UPDATE eft_payments SET payment_date = ? WHERE id = ? AND order_id = ?');
        $stmt->execute([$createdAtSql, $eftPaymentId, $creditId]);
        if ($stmt->rowCount() < 1) {
            throw new Exception('Credit EFT payment record not found.');
        }

        return;
    }

    $stmt = $db->prepare('UPDATE credit_sales SET created_at = ? WHERE id = ?');
    $stmt->execute([$createdAtSql, $creditId]);
}
