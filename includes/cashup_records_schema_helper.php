<?php
/**
 * cashup_records schema: allow multiple saves per date/cashier (no overwrite).
 */
declare(strict_types=1);

function cashupRecordsBaseCreateSql(): string
{
    return "CREATE TABLE IF NOT EXISTS cashup_records (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        cashup_date DATE NOT NULL,
        cashier_id VARCHAR(100) DEFAULT 'all',
        cashier_name VARCHAR(255) DEFAULT 'All Staff',
        is_individual_cashout INTEGER DEFAULT 0,
        cash_sales_expected DECIMAL(10,2) DEFAULT 0.00,
        cash_on_hand DECIMAL(10,2) DEFAULT 0.00,
        over_short DECIMAL(10,2) DEFAULT 0.00,
        card_sales_expected DECIMAL(10,2) DEFAULT 0.00,
        eft_on_hand DECIMAL(10,2) DEFAULT 0.00,
        eft_over_short DECIMAL(10,2) DEFAULT 0.00,
        unpaid_credit_sales DECIMAL(10,2) DEFAULT 0.00,
        open_tabs_balance DECIMAL(10,2) DEFAULT 0.00,
        unpaid_tabs DECIMAL(10,2) DEFAULT 0.00,
        credit_returns DECIMAL(10,2) DEFAULT 0.00,
        expenses DECIMAL(10,2) DEFAULT 0.00,
        cash_back DECIMAL(10,2) DEFAULT 0.00,
        tips DECIMAL(10,2) DEFAULT 0.00,
        hubbly DECIMAL(10,2) DEFAULT 0.00,
        beerhouse DECIMAL(10,2) DEFAULT 0.00,
        voids DECIMAL(10,2) DEFAULT 0.00,
        refunds DECIMAL(10,2) DEFAULT 0.00,
        total_items_sold DECIMAL(10,2) DEFAULT 0.00,
        created_by VARCHAR(255),
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        notes TEXT
    )";
}

function cashupRecordsEnsureOptionalColumns(PDO $db): void
{
    $tableExists = $db->query(
        "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'cashup_records' LIMIT 1"
    )->fetchColumn();
    if (!$tableExists) {
        return;
    }

    $existing = [];
    foreach ($db->query('PRAGMA table_info(cashup_records)') as $col) {
        $existing[(string) $col['name']] = true;
    }

    $optional = [
        'eft_on_hand' => 'DECIMAL(10,2) DEFAULT 0.00',
        'eft_over_short' => 'DECIMAL(10,2) DEFAULT 0.00',
    ];

    foreach ($optional as $name => $definition) {
        if (!isset($existing[$name])) {
            $db->exec("ALTER TABLE cashup_records ADD COLUMN {$name} {$definition}");
        }
    }
}

function cashupRecordsEnsureIndexes(PDO $db): void
{
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cashup_date ON cashup_records(cashup_date)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cashup_cashier ON cashup_records(cashier_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_cashup_created_at ON cashup_records(created_at)');
}

function cashupRecordsHasUniqueDateCashier(PDO $db): bool
{
    $tableSql = $db->query(
        "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'cashup_records' LIMIT 1"
    )->fetchColumn();
    if (is_string($tableSql) && stripos($tableSql, 'UNIQUE(cashup_date, cashier_id)') !== false) {
        return true;
    }

    foreach ($db->query('PRAGMA index_list(cashup_records)') as $index) {
        if (empty($index['unique'])) {
            continue;
        }
        $indexName = str_replace("'", "''", (string) $index['name']);
        $cols = [];
        foreach ($db->query("PRAGMA index_info('{$indexName}')") as $part) {
            $cols[] = (string) $part['name'];
        }
        sort($cols);
        if ($cols === ['cashier_id', 'cashup_date']) {
            return true;
        }
    }

    return false;
}

function cashupRecordsMigrateDropUniqueDateCashier(PDO $db): void
{
    $cols = $db->query('PRAGMA table_info(cashup_records)')->fetchAll(PDO::FETCH_ASSOC);
    if ($cols === []) {
        return;
    }

    $colNames = array_map(static fn(array $c): string => (string) $c['name'], $cols);
    $quoted = array_map(static fn(string $n): string => '"' . str_replace('"', '""', $n) . '"', $colNames);
    $colList = implode(', ', $quoted);

    $db->exec('BEGIN IMMEDIATE');
    try {
        $db->exec('ALTER TABLE cashup_records RENAME TO cashup_records__old_unique');
        $db->exec(cashupRecordsBaseCreateSql());
        cashupRecordsEnsureOptionalColumns($db);
        $db->exec("INSERT INTO cashup_records ({$colList}) SELECT {$colList} FROM cashup_records__old_unique");
        $db->exec('DROP TABLE cashup_records__old_unique');
        cashupRecordsEnsureIndexes($db);
        $db->exec('COMMIT');
    } catch (Throwable $e) {
        $db->exec('ROLLBACK');
        throw $e;
    }
}

function ensureCashupRecordsSchema(PDO $db): void
{
    $db->exec(cashupRecordsBaseCreateSql());
    cashupRecordsEnsureOptionalColumns($db);

    if (cashupRecordsHasUniqueDateCashier($db)) {
        cashupRecordsMigrateDropUniqueDateCashier($db);
    } else {
        cashupRecordsEnsureIndexes($db);
    }
}

/**
 * @param array<int|string> $ids
 */
function deleteCashupRecordsByIds(PDO $db, array $ids): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("DELETE FROM cashup_records WHERE id IN ({$placeholders})");
    $stmt->execute($ids);

    return $stmt->rowCount();
}

/**
 * Login/user who ran the cash-up (saved as created_by).
 */
function cashupPerformedBy(array $record): string
{
    $by = trim((string) ($record['created_by'] ?? ''));
    if ($by !== '') {
        return $by;
    }
    $cashierId = trim((string) ($record['cashier_id'] ?? ''));
    if ($cashierId !== '' && strcasecmp($cashierId, 'all') !== 0) {
        return $cashierId;
    }
    $name = trim((string) ($record['cashier_name'] ?? ''));
    return $name !== '' ? $name : '—';
}

/**
 * Report scope (All Staff or selected staff member).
 */
function cashupReportScopeLabel(array $record): string
{
    $name = trim((string) ($record['cashier_name'] ?? ''));
    if ($name !== '') {
        return $name;
    }
    $cashierId = trim((string) ($record['cashier_id'] ?? ''));
    if ($cashierId !== '' && strcasecmp($cashierId, 'all') !== 0) {
        return $cashierId;
    }
    return 'All Staff';
}

function cashupShowsReportScopeSubtitle(array $record, string $performedBy): bool
{
    $scope = cashupReportScopeLabel($record);
    return strcasecmp($scope, $performedBy) !== 0;
}
