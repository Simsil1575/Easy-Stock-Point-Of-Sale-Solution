<?php
/**
 * Backfill / correct cashier_id on credit account payments (payments + eft_payments).
 *
 * Problem: older rows had no cashier on payment lines, so reports used credit_sales.cashier_id
 * (who created the sale) instead of who collected the payment.
 *
 * Run from project root (dry-run first):
 *   c:\xampp\php\php.exe tools\fix_credit_payment_cashiers.php --dry-run
 *   c:\xampp\php\php.exe tools\fix_credit_payment_cashiers.php
 *
 * Or open fix_credit_payment_cashiers.php in the browser while logged in as admin/manager.
 */
declare(strict_types=1);

/**
 * @return array{dry_run: bool, payments_from_eft: int, payments_from_log: int, payments_late_reattrib: int, eft_from_payment: int, eft_from_log: int, skipped_no_source: int, samples: array<int, array<string, mixed>>}
 */
function runFixCreditPaymentCashiers(PDO $db, bool $dryRun = false, int $sampleLimit = 15): array
{
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stats = [
        'dry_run' => $dryRun,
        'payments_from_eft' => 0,
        'payments_from_log' => 0,
        'payments_late_reattrib' => 0,
        'eft_from_payment' => 0,
        'eft_from_log' => 0,
        'skipped_no_source' => 0,
        'samples' => [],
    ];

    $hasUserLog = tableExists($db, 'user_log');
    $hasEftSource = columnExists($db, 'eft_payments', 'source');
    $eftDateCol = resolveEftPaymentsDateColumn($db);
    $eftPayTimeSql = $eftDateCol !== null
        ? " AND ABS(strftime('%s', ep.{$eftDateCol}) - strftime('%s', p.payment_date)) <= 5 "
        : '';

    if (!$dryRun) {
        $db->beginTransaction();
    }

    try {
        // 1) payments.cashier_id empty → matching eft_payments on same credit sale
        if (tableExists($db, 'eft_payments')) {
        $paymentEftSql = "
            SELECT p.id AS payment_id,
                   p.sale_id,
                   p.payment_date,
                   p.cashier_id AS old_cashier,
                   ep.cashier_id AS eft_cashier
            FROM payments p
            INNER JOIN credit_sales cs ON cs.id = p.sale_id
            INNER JOIN eft_payments ep ON ep.order_id = p.sale_id
                {$eftPayTimeSql}
            WHERE (p.cashier_id IS NULL OR TRIM(CAST(p.cashier_id AS TEXT)) = '')
              AND ep.cashier_id IS NOT NULL
              AND TRIM(CAST(ep.cashier_id AS TEXT)) != ''
        ";
        if ($hasEftSource) {
            $paymentEftSql .= " AND (ep.source IS NULL OR ep.source = 'credit' OR ep.source = '') ";
        }

        foreach ($db->query($paymentEftSql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $newCashier = normalizeCashierValue($db, $row['eft_cashier']);
            if ($newCashier === null) {
                continue;
            }
            applyPaymentCashierUpdate($db, (int) $row['payment_id'], $newCashier, $dryRun, $stats, 'eft_match', $row);
        }
        }

        // 2) payments.cashier_id still empty → user_log login before payment_date
        if ($hasUserLog) {
            $paymentLogSql = "
                SELECT p.id AS payment_id, p.sale_id, p.payment_date, p.cashier_id AS old_cashier,
                       (
                           SELECT ul.user_id
                           FROM user_log ul
                           WHERE ul.action_type = 'login'
                             AND ul.action_time <= p.payment_date
                           ORDER BY ul.action_time DESC
                           LIMIT 1
                       ) AS log_user
                FROM payments p
                INNER JOIN credit_sales cs ON cs.id = p.sale_id
                WHERE (p.cashier_id IS NULL OR TRIM(CAST(p.cashier_id AS TEXT)) = '')
            ";
            foreach ($db->query($paymentLogSql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $newCashier = normalizeCashierValue($db, $row['log_user'] ?? null);
                if ($newCashier === null) {
                    $stats['skipped_no_source']++;
                    continue;
                }
                applyPaymentCashierUpdate($db, (int) $row['payment_id'], $newCashier, $dryRun, $stats, 'user_log', $row);
            }
        } else {
            $missing = (int) $db->query("
                SELECT COUNT(*) FROM payments p
                INNER JOIN credit_sales cs ON cs.id = p.sale_id
                WHERE p.cashier_id IS NULL OR TRIM(CAST(p.cashier_id AS TEXT)) = ''
            ")->fetchColumn();
            $stats['skipped_no_source'] += $missing;
        }

        // 3) Payment still attributed to sale cashier but collected well after sale → user_log if different
        if ($hasUserLog) {
            $lateSql = "
                SELECT p.id AS payment_id, p.sale_id, p.payment_date,
                       CAST(p.cashier_id AS TEXT) AS old_cashier,
                       CAST(cs.cashier_id AS TEXT) AS sale_cashier,
                       (
                           SELECT ul.user_id
                           FROM user_log ul
                           WHERE ul.action_type = 'login'
                             AND ul.action_time <= p.payment_date
                           ORDER BY ul.action_time DESC
                           LIMIT 1
                       ) AS log_user
                FROM payments p
                INNER JOIN credit_sales cs ON cs.id = p.sale_id
                WHERE TRIM(COALESCE(CAST(p.cashier_id AS TEXT), '')) != ''
                  AND TRIM(COALESCE(CAST(cs.cashier_id AS TEXT), '')) != ''
                  AND TRIM(CAST(p.cashier_id AS TEXT)) = TRIM(CAST(cs.cashier_id AS TEXT))
                  AND (strftime('%s', p.payment_date) - strftime('%s', cs.created_at)) > 120
            ";
            foreach ($db->query($lateSql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $saleCashier = normalizeCashierValue($db, $row['sale_cashier']);
                $logCashier = normalizeCashierValue($db, $row['log_user'] ?? null);
                if ($logCashier === null || $saleCashier === null || strcasecmp($logCashier, $saleCashier) === 0) {
                    continue;
                }
                if (! $dryRun) {
                    $db->prepare('UPDATE payments SET cashier_id = ? WHERE id = ?')->execute([$logCashier, (int) $row['payment_id']]);
                }
                $stats['payments_late_reattrib']++;
                pushSample($stats, $sampleLimit, [
                    'kind' => 'payment_late_reattrib',
                    'payment_id' => (int) $row['payment_id'],
                    'sale_id' => (int) $row['sale_id'],
                    'from' => $row['old_cashier'],
                    'to' => $logCashier,
                    'payment_date' => $row['payment_date'],
                ]);
            }
        }

        // 4) eft_payments on credit sales — copy from payment or user_log
        if (tableExists($db, 'eft_payments')) {
            $eftNeedCashierSql = "
                SELECT ep.id AS eft_id, ep.order_id AS sale_id, ep.cashier_id AS old_cashier
                       " . ($eftDateCol !== null ? ", ep.{$eftDateCol} AS eft_when" : ", NULL AS eft_when") . "
                FROM eft_payments ep
                INNER JOIN credit_sales cs ON cs.id = ep.order_id
                WHERE (ep.cashier_id IS NULL OR TRIM(CAST(ep.cashier_id AS TEXT)) = '')
            ";
            if ($hasEftSource) {
                $eftNeedCashierSql .= " AND (ep.source IS NULL OR ep.source = 'credit' OR ep.source = '') ";
            }

            foreach ($db->query($eftNeedCashierSql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $payCashier = findPaymentCashierForCreditSale(
                    $db,
                    (int) $row['sale_id'],
                    $row['eft_when'] ?? null
                );
                $newCashier = normalizeCashierValue($db, $payCashier);
                if ($newCashier !== null) {
                    applyEftCashierUpdate($db, (int) $row['eft_id'], $newCashier, $dryRun, $stats, 'payment_match', $row);
                    continue;
                }
                if ($hasUserLog && $eftDateCol !== null && ! empty($row['eft_when'])) {
                    $logUser = findLoginUserAtOrBefore($db, (string) $row['eft_when']);
                    $newCashier = normalizeCashierValue($db, $logUser);
                    if ($newCashier !== null) {
                        applyEftCashierUpdate($db, (int) $row['eft_id'], $newCashier, $dryRun, $stats, 'user_log', $row);
                    }
                }
            }
        }

        if (!$dryRun) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if (!$dryRun && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    return $stats;
}

function tableExists(PDO $db, string $table): bool
{
    $stmt = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1");
    $stmt->execute([$table]);
    return $stmt->fetchColumn() !== false;
}

function columnExists(PDO $db, string $table, string $column): bool
{
    $stmt = $db->query('PRAGMA table_info(' . preg_replace('/[^a-zA-Z0-9_]/', '', $table) . ')');
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (strcasecmp((string) ($row['name'] ?? ''), $column) === 0) {
            return true;
        }
    }
    return false;
}

function resolveEftPaymentsDateColumn(PDO $db): ?string
{
    if (! tableExists($db, 'eft_payments')) {
        return null;
    }
    foreach (['payment_date', 'created_at'] as $col) {
        if (columnExists($db, 'eft_payments', $col)) {
            return $col;
        }
    }
    return null;
}

function findPaymentCashierForCreditSale(PDO $db, int $saleId, ?string $nearDateTime): ?string
{
    $stmt = $db->prepare("
        SELECT cashier_id, payment_date
        FROM payments
        WHERE sale_id = ?
          AND cashier_id IS NOT NULL
          AND TRIM(CAST(cashier_id AS TEXT)) != ''
        ORDER BY payment_date DESC
    ");
    $stmt->execute([$saleId]);
    $best = null;
    $bestDelta = PHP_INT_MAX;
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if ($nearDateTime === null || trim($nearDateTime) === '') {
            return (string) $row['cashier_id'];
        }
        $delta = abs(strtotime((string) $row['payment_date']) - strtotime($nearDateTime));
        if ($delta < $bestDelta) {
            $bestDelta = $delta;
            $best = (string) $row['cashier_id'];
        }
    }

    return $best;
}

function findLoginUserAtOrBefore(PDO $db, string $when): ?string
{
    if (! tableExists($db, 'user_log')) {
        return null;
    }
    $stmt = $db->prepare("
        SELECT user_id
        FROM user_log
        WHERE action_type = 'login'
          AND action_time <= ?
        ORDER BY action_time DESC
        LIMIT 1
    ");
    $stmt->execute([$when]);
    $user = $stmt->fetchColumn();
    return is_string($user) && trim($user) !== '' ? trim($user) : null;
}

function normalizeCashierValue(PDO $db, $value): ?string
{
    if ($value === null) {
        return null;
    }
    $s = trim((string) $value);
    if ($s === '') {
        return null;
    }
    if (ctype_digit($s) && tableExists($db, 'users')) {
        $stmt = $db->prepare('SELECT username FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([(int) $s]);
        $username = $stmt->fetchColumn();
        if (is_string($username) && trim($username) !== '') {
            return trim($username);
        }
    }
    return $s;
}

/**
 * @param array<string, mixed> $stats
 * @param array<string, mixed> $row
 */
function applyPaymentCashierUpdate(PDO $db, int $paymentId, string $newCashier, bool $dryRun, array &$stats, string $kind, array $row): void
{
  if (! $dryRun) {
      $db->prepare('UPDATE payments SET cashier_id = ? WHERE id = ?')->execute([$newCashier, $paymentId]);
  }
    if ($kind === 'eft_match') {
        $stats['payments_from_eft']++;
    } else {
        $stats['payments_from_log']++;
    }
    pushSample($stats, 15, [
        'kind' => 'payment_' . $kind,
        'payment_id' => $paymentId,
        'sale_id' => (int) ($row['sale_id'] ?? 0),
        'from' => $row['old_cashier'] ?? null,
        'to' => $newCashier,
        'payment_date' => $row['payment_date'] ?? null,
    ]);
}

/**
 * @param array<string, mixed> $stats
 * @param array<string, mixed> $row
 */
function applyEftCashierUpdate(PDO $db, int $eftId, string $newCashier, bool $dryRun, array &$stats, string $kind, array $row): void
{
    if (! $dryRun) {
        $db->prepare('UPDATE eft_payments SET cashier_id = ? WHERE id = ?')->execute([$newCashier, $eftId]);
    }
    if ($kind === 'payment_match') {
        $stats['eft_from_payment']++;
    } else {
        $stats['eft_from_log']++;
    }
    pushSample($stats, 15, [
        'kind' => 'eft_' . $kind,
        'eft_id' => $eftId,
        'sale_id' => (int) ($row['sale_id'] ?? 0),
        'from' => $row['old_cashier'] ?? null,
        'to' => $newCashier,
        'payment_date' => $row['payment_date'] ?? null,
    ]);
}

/**
 * @param array<string, mixed> $stats
 * @param array<string, mixed> $sample
 */
function pushSample(array &$stats, int $limit, array $sample): void
{
    if (count($stats['samples']) >= $limit) {
        return;
    }
    $stats['samples'][] = $sample;
}

function formatFixStats(array $stats): string
{
    $lines = [
        'Dry run: ' . ($stats['dry_run'] ? 'yes' : 'no'),
        'Payments cashier set from matching EFT: ' . $stats['payments_from_eft'],
        'Payments cashier set from user_log: ' . $stats['payments_from_log'],
        'Payments re-attributed (late pay vs sale cashier): ' . $stats['payments_late_reattrib'],
        'EFT rows cashier set from payment: ' . $stats['eft_from_payment'],
        'EFT rows cashier set from user_log: ' . $stats['eft_from_log'],
        'Payments still missing source (no log): ' . $stats['skipped_no_source'],
    ];
    if ($stats['samples'] !== []) {
        $lines[] = '';
        $lines[] = 'Sample changes:';
        foreach ($stats['samples'] as $s) {
            $lines[] = '  - ' . json_encode($s, JSON_UNESCAPED_UNICODE);
        }
    }
    return implode(PHP_EOL, $lines);
}

// CLI entry
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $root = dirname(__DIR__);
    $dbPath = $root . DIRECTORY_SEPARATOR . 'pos.db';
    if (! is_file($dbPath)) {
        fwrite(STDERR, "Missing pos.db at {$dbPath}\n");
        exit(1);
    }
    $dryRun = in_array('--dry-run', $argv ?? [], true);
    $db = new PDO('sqlite:' . $dbPath);
    $stats = runFixCreditPaymentCashiers($db, $dryRun);
    echo formatFixStats($stats) . PHP_EOL;
    exit(0);
}