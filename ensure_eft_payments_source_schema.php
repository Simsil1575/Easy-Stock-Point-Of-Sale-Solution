<?php

/**
 * eft_payments.order_id is reused for both orders.id and credit_sales.id.
 * Add source ('order'|'credit') so reports/cash-up do not collide when IDs match.
 */

/** @var bool|null */
$GLOBALS['eft_payments_sql_use_source_column'] = null;

function eftPaymentsSqlUsesSourceColumn(?PDO $db = null): bool
{
    if ($GLOBALS['eft_payments_sql_use_source_column'] !== null) {
        return (bool) $GLOBALS['eft_payments_sql_use_source_column'];
    }
    if ($db === null) {
        return false;
    }
    ensureEftPaymentsSourceSchema($db);

    return (bool) $GLOBALS['eft_payments_sql_use_source_column'];
}

function eftPaymentsDetectSourceColumn(PDO $db): bool
{
    try {
        $table = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if (!$table) {
            return false;
        }
        foreach ($db->query('PRAGMA table_info(eft_payments)') as $col) {
            if (($col['name'] ?? '') === 'source') {
                return true;
            }
        }
    } catch (Throwable $e) {
        return false;
    }

    return false;
}

function ensureEftPaymentsSourceSchema(PDO $db): void
{
    static $done = [];

    $key = spl_object_hash($db);
    if (!empty($done[$key])) {
        return;
    }

    try {
        $table = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if (!$table) {
            $done[$key] = true;
            return;
        }

        $db->exec("CREATE TABLE IF NOT EXISTS _schema_flags (
            name TEXT PRIMARY KEY,
            applied_at TEXT NOT NULL DEFAULT (datetime('now'))
        )");

        $cols = $db->query('PRAGMA table_info(eft_payments)')->fetchAll(PDO::FETCH_ASSOC);
        $hasSource = false;
        foreach ($cols as $col) {
            if (($col['name'] ?? '') === 'source') {
                $hasSource = true;
                break;
            }
        }

        $columnJustAdded = false;
        if (!$hasSource) {
            $db->exec("ALTER TABLE eft_payments ADD COLUMN source TEXT NOT NULL DEFAULT 'order'");
            $columnJustAdded = true;
            $hasSource = true;
        }

        $backfillFlag = 'eft_payments_source_backfill';
        $backfillDone = (bool) $db->query(
            "SELECT 1 FROM _schema_flags WHERE name = " . $db->quote($backfillFlag) . " LIMIT 1"
        )->fetchColumn();

        if (!$backfillDone) {
            $needsBackfill = $columnJustAdded;
            if (!$needsBackfill) {
                $needsBackfill = (bool) $db->query(
                    "SELECT 1 FROM eft_payments WHERE source IS NULL OR TRIM(COALESCE(source, '')) = '' LIMIT 1"
                )->fetchColumn();
            }

            if ($needsBackfill) {
                $db->exec("
                    UPDATE eft_payments
                    SET source = 'credit'
                    WHERE COALESCE(source, 'order') <> 'credit'
                      AND EXISTS (
                          SELECT 1 FROM payments p
                          WHERE p.sale_id = eft_payments.order_id
                            AND p.payment_date = eft_payments.payment_date
                      )
                ");

                $db->exec("
                    UPDATE eft_payments
                    SET source = 'credit'
                    WHERE COALESCE(source, 'order') <> 'credit'
                      AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.id = eft_payments.order_id)
                      AND EXISTS (SELECT 1 FROM credit_sales cs WHERE cs.id = eft_payments.order_id)
                ");

                $db->exec("
                    UPDATE eft_payments
                    SET source = 'order'
                    WHERE COALESCE(source, '') = ''
                       OR source IS NULL
                ");
            }

            $db->prepare('INSERT OR IGNORE INTO _schema_flags (name) VALUES (?)')->execute([$backfillFlag]);
        }

        $indexFlag = 'eft_payments_report_indexes';
        $indexesDone = (bool) $db->query(
            "SELECT 1 FROM _schema_flags WHERE name = " . $db->quote($indexFlag) . " LIMIT 1"
        )->fetchColumn();
        if (!$indexesDone) {
            $db->exec('CREATE INDEX IF NOT EXISTS idx_eft_payments_order_id ON eft_payments(order_id)');
            $db->exec('CREATE INDEX IF NOT EXISTS idx_eft_payments_payment_date ON eft_payments(payment_date)');
            $db->prepare('INSERT OR IGNORE INTO _schema_flags (name) VALUES (?)')->execute([$indexFlag]);
        }
    } catch (Throwable $e) {
        // Non-fatal: SQL helpers fall back without the source column
    }

    $GLOBALS['eft_payments_sql_use_source_column'] = eftPaymentsDetectSourceColumn($db);
    $done[$key] = true;
}

/** SQL fragment: EFT row is a normal POS order payment. */
function sqlEftPaymentIsOrder(string $eftAlias = 'e'): string
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $eftAlias) ?: 'e';
    if (eftPaymentsSqlUsesSourceColumn()) {
        return "COALESCE({$alias}.source, 'order') = 'order'";
    }

    return "EXISTS (SELECT 1 FROM orders o__{$alias} WHERE o__{$alias}.id = {$alias}.order_id)";
}

/** SQL fragment: EFT row is a credit-sale / account payment. */
function sqlEftPaymentIsCredit(string $eftAlias = 'e'): string
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $eftAlias) ?: 'e';
    if (eftPaymentsSqlUsesSourceColumn()) {
        return "COALESCE({$alias}.source, 'order') = 'credit'";
    }

    return "EXISTS (SELECT 1 FROM credit_sales cs__{$alias} WHERE cs__{$alias}.id = {$alias}.order_id)
        AND NOT EXISTS (SELECT 1 FROM orders o__{$alias} WHERE o__{$alias}.id = {$alias}.order_id)";
}

/**
 * Legacy hook for report SQL fragments. Hubbly/wallet POS sales store transaction_ref "Cash Back"
 * with a matching till cash-out — they must appear in EFT totals and the daily transaction list.
 */
function sqlExcludeEftCashBackMirrorRows(string $eftAlias = 'e'): string
{
    return '1=1';
}
