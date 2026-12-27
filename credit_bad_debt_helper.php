<?php
declare(strict_types=1);

require_once __DIR__ . '/void_transaction_helper.php';
require_once __DIR__ . '/trusted_time_helper.php';

/**
 * Write off all outstanding credit sales for one creditor (bad debt).
 *
 * @return array{sales_written_off: int, amount_written_off: float, creditor_name: string, creditor_deleted: bool}
 */
function writeOffCreditorBadDebt(PDO $db, int $creditorId, string $performedBy, ?string $reason = null): array
{
    ensureVoidTransactionsExtendedSchema($db);

    $creditorStmt = $db->prepare('SELECT id, name FROM creditors WHERE id = ? LIMIT 1');
    $creditorStmt->execute([$creditorId]);
    $creditor = $creditorStmt->fetch(PDO::FETCH_ASSOC);
    if (!$creditor) {
        throw new InvalidArgumentException('Creditor not found');
    }

    $salesStmt = $db->prepare("
        SELECT id, total_amount, paid_amount, payment_status, cashier_id
        FROM credit_sales
        WHERE creditor_id = ?
          AND payment_status NOT IN ('paid', 'eft', 'paid_mixed', 'written_off')
          AND (total_amount - paid_amount) > 0.001
        ORDER BY id ASC
    ");
    $salesStmt->execute([$creditorId]);
    $sales = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

    if ($sales === []) {
        return [
            'sales_written_off' => 0,
            'amount_written_off' => 0.0,
            'creditor_name' => (string) $creditor['name'],
            'creditor_deleted' => false,
        ];
    }

    $itemsStmt = $db->prepare('SELECT product_name, quantity, price FROM credit_sale_items WHERE sale_id = ? ORDER BY id');
    $voidStmt = $db->prepare("
        INSERT INTO void_transactions (
            order_id, credit_sale_id, total, cash_received, items, payment_method,
            transaction_ref, wallet_provider, eft_amount, cashier_id, voided_at, void_source, creditor_name,
            terminal_mac, terminal_name
        ) VALUES (
            NULL, :credit_sale_id, :total, 0, :items, 'credit',
            :transaction_ref, NULL, NULL, :cashier_id, :voided_at, 'bad_debt', :creditor_name,
            NULL, NULL
        )
    ");
    $updateSale = $db->prepare("
        UPDATE credit_sales
        SET paid_amount = total_amount, payment_status = 'written_off'
        WHERE id = ?
    ");

    $db->beginTransaction();
    try {
        $count = 0;
        $amount = 0.0;
        $note = trim((string) ($reason ?? ''));
        $voidedAt = app_date('Y-m-d H:i:s');

        foreach ($sales as $sale) {
            $saleId = (int) $sale['id'];
            $remaining = round((float) $sale['total_amount'] - (float) $sale['paid_amount'], 2);
            if ($remaining <= 0.001) {
                continue;
            }

            $itemsStmt->execute([$saleId]);
            $rows = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
            $itemsPayload = [];
            foreach ($rows as $row) {
                $itemsPayload[] = [
                    'name' => $row['product_name'],
                    'quantity' => (float) $row['quantity'],
                    'price' => (float) $row['price'],
                ];
            }
            if ($note !== '') {
                $itemsPayload[] = [
                    'name' => 'Bad debt write-off: ' . $note,
                    'quantity' => 1,
                    'price' => 0.0,
                ];
            }

            $voidStmt->execute([
                ':credit_sale_id' => $saleId,
                ':total' => $remaining,
                ':items' => json_encode($itemsPayload),
                ':transaction_ref' => $note !== '' ? substr($note, 0, 120) : null,
                ':cashier_id' => $performedBy !== '' ? $performedBy : ((string) ($sale['cashier_id'] ?? 'Unknown')),
                ':voided_at' => $voidedAt,
                ':creditor_name' => $creditor['name'],
            ]);

            $updateSale->execute([$saleId]);
            $count++;
            $amount += $remaining;
        }

        $creditorDeleted = false;
        if ($count > 0) {
            $balanceStmt = $db->prepare('
                SELECT COALESCE(SUM(total_amount - paid_amount), 0)
                FROM credit_sales
                WHERE creditor_id = ?
            ');
            $balanceStmt->execute([$creditorId]);
            $remainingBalance = (float) $balanceStmt->fetchColumn();
            if ($remainingBalance <= 0.001) {
                $deleteCreditor = $db->prepare('DELETE FROM creditors WHERE id = ?');
                $deleteCreditor->execute([$creditorId]);
                $creditorDeleted = $deleteCreditor->rowCount() > 0;
            }
        }

        $db->commit();

        return [
            'sales_written_off' => $count,
            'amount_written_off' => round($amount, 2),
            'creditor_name' => (string) $creditor['name'],
            'creditor_deleted' => $creditorDeleted,
        ];
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/**
 * @param list<int> $creditorIds
 * @return array{processed: int, sales_written_off: int, amount_written_off: float, accounts_deleted: int, creditors: list<array<string, mixed>>, errors: list<string>}
 */
function bulkWriteOffCreditorsBadDebt(PDO $db, array $creditorIds, string $performedBy, ?string $reason = null): array
{
    $processed = 0;
    $salesTotal = 0;
    $amountTotal = 0.0;
    $accountsDeleted = 0;
    $creditorRows = [];
    $errors = [];

    foreach ($creditorIds as $rawId) {
        $creditorId = (int) $rawId;
        if ($creditorId <= 0) {
            continue;
        }
        try {
            $row = writeOffCreditorBadDebt($db, $creditorId, $performedBy, $reason);
            if ($row['sales_written_off'] > 0) {
                $processed++;
                $salesTotal += (int) $row['sales_written_off'];
                $amountTotal += (float) $row['amount_written_off'];
                if (!empty($row['creditor_deleted'])) {
                    $accountsDeleted++;
                }
                $creditorRows[] = $row;
            }
        } catch (Throwable $e) {
            $errors[] = 'Creditor #' . $creditorId . ': ' . $e->getMessage();
        }
    }

    return [
        'processed' => $processed,
        'sales_written_off' => $salesTotal,
        'amount_written_off' => round($amountTotal, 2),
        'accounts_deleted' => $accountsDeleted,
        'creditors' => $creditorRows,
        'errors' => $errors,
    ];
}
