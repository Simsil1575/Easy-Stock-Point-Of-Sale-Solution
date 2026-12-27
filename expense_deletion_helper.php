<?php

/**
 * Audit trail and deletion for cash-out expense rows (cash_transactions.type = 'cash-out').
 */
function ensureDeletedExpensesSchema(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS deleted_expenses (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cash_transaction_id INTEGER NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        description TEXT,
        original_created_at DATETIME,
        charged_cashier_id TEXT,
        terminal_mac TEXT,
        terminal_name TEXT,
        deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deleted_by TEXT NOT NULL,
        delete_source TEXT NOT NULL DEFAULT 'manual'
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_deleted_expenses_deleted_at ON deleted_expenses(deleted_at)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_deleted_expenses_txn ON deleted_expenses(cash_transaction_id)');
}

/**
 * @param list<int|string> $ids
 * @return array{deleted: int, total_amount: float, ids: list<int>}
 */
function deleteCashOutExpensesByIds(PDO $db, array $ids, string $deletedBy, string $deleteSource = 'manual'): array
{
    ensureDeletedExpensesSchema($db);

    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function ($id) {
        return $id > 0;
    })));
    if ($ids === []) {
        return ['deleted' => 0, 'total_amount' => 0.0, 'ids' => []];
    }

    $deletedBy = trim($deletedBy) !== '' ? trim($deletedBy) : 'Unknown';
    $deleteSource = trim($deleteSource) !== '' ? trim($deleteSource) : 'manual';

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $select = $db->prepare("SELECT * FROM cash_transactions WHERE id IN ($placeholders) AND type = 'cash-out'");
    $select->execute($ids);
    $rows = $select->fetchAll(PDO::FETCH_ASSOC);
    if ($rows === []) {
        return ['deleted' => 0, 'total_amount' => 0.0, 'ids' => []];
    }

    $insert = $db->prepare("INSERT INTO deleted_expenses (
        cash_transaction_id, amount, description, original_created_at,
        charged_cashier_id, terminal_mac, terminal_name, deleted_at, deleted_by, delete_source
    ) VALUES (?, ?, ?, ?, ?, ?, ?, datetime('now'), ?, ?)");

    $db->beginTransaction();
    try {
        $totalAmount = 0.0;
        $deletedIds = [];
        foreach ($rows as $row) {
            $txnId = (int) ($row['id'] ?? 0);
            if ($txnId <= 0) {
                continue;
            }
            $amount = (float) ($row['amount'] ?? 0);
            $insert->execute([
                $txnId,
                $amount,
                $row['description'] ?? null,
                $row['created_at'] ?? null,
                $row['cashier_id'] ?? null,
                $row['terminal_mac'] ?? null,
                $row['terminal_name'] ?? null,
                $deletedBy,
                $deleteSource,
            ]);
            $totalAmount += $amount;
            $deletedIds[] = $txnId;
        }

        if ($deletedIds === []) {
            $db->rollBack();
            return ['deleted' => 0, 'total_amount' => 0.0, 'ids' => []];
        }

        $delPlaceholders = implode(',', array_fill(0, count($deletedIds), '?'));
        $delete = $db->prepare("DELETE FROM cash_transactions WHERE id IN ($delPlaceholders) AND type = 'cash-out'");
        $delete->execute($deletedIds);

        $db->commit();

        return [
            'deleted' => count($deletedIds),
            'total_amount' => $totalAmount,
            'ids' => $deletedIds,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

function expenseDeletionSafeReturnUrl(string $url, string $fallback = 'admin/expenses.php'): string
{
    $url = trim($url);
    if ($url === '' || str_contains($url, '..') || preg_match('#^[a-z]+:#i', $url)) {
        return $fallback;
    }
    if ($url[0] === '/') {
        return ltrim($url, '/');
    }
    return $url;
}
