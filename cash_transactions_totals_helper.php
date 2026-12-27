<?php
/**
 * Shared cash transaction totals for till balance and withdrawals.
 *
 * Only manual cash-in / cash-out belong in Cash Management.
 * Exchange differences are already reflected in order totals when products change.
 */

require_once __DIR__ . '/ensure_eft_payments_source_schema.php';

function cashWithdrawalsSumExpr(): string
{
    return "CASE
        WHEN type = 'cash-out' THEN amount
        WHEN type = 'refund' THEN ABS(amount)
        ELSE 0
    END";
}

function cashWithdrawalsSumSql(): string
{
    return 'COALESCE(SUM(' . cashWithdrawalsSumExpr() . '), 0)';
}

function sumCashWithdrawalsFromQuery(PDO $db, string $whereSql, callable $bindFn): float
{
    $stmt = $db->prepare('SELECT ' . cashWithdrawalsSumSql() . ' FROM cash_transactions WHERE ' . $whereSql);
    $bindFn($stmt);
    $stmt->execute();
    return (float) $stmt->fetchColumn();
}

/**
 * Normalize stored amounts for display.
 * Refunds are stored signed; cash-out is stored positive.
 */
/** Build created_at from cash form POST (transaction_date + transaction_time). */
function parseCashTransactionCreatedAt(array $post, string $fallbackDate): string
{
    $transactionDate = trim((string) ($post['transaction_date'] ?? $post['date'] ?? $fallbackDate));
    $transactionTime = trim((string) ($post['transaction_time'] ?? ''));

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $transactionDate)) {
        $transactionDate = $fallbackDate;
    }

    if (preg_match('/^\d{1,2}:\d{2}$/', $transactionTime)) {
        $transactionTime .= ':00';
    } elseif (!preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $transactionTime)) {
        $transactionTime = date('H:i:s');
    }

    return $transactionDate . ' ' . $transactionTime;
}

/**
 * Username stored when the cash-in/out row was created (cashier_id column).
 */
function cashTransactionRecordedBy(array $transaction): string
{
    $by = trim((string) ($transaction['cashier_id'] ?? ''));
    return $by !== '' ? $by : '—';
}

function cashTransactionDisplayMeta(array $transaction): array
{
    $type = (string) ($transaction['type'] ?? '');
    $amount = (float) ($transaction['amount'] ?? 0);

    if ($type === 'cash-in') {
        return [
            'amount' => abs($amount),
            'direction' => 'in',
        ];
    }

    return [
        'amount' => abs($amount),
        'direction' => 'out',
    ];
}

/** Cash Management only tracks manual cash-in/out (not exchange difference rows). */
function isCashManagementTransaction(array $transaction): bool
{
    $type = (string) ($transaction['type'] ?? '');
    return in_array($type, ['cash-in', 'cash-out', 'refund'], true);
}

function cashManagementTypesSql(string $typeColumn = 'type'): string
{
    return "{$typeColumn} IN ('cash-in', 'cash-out', 'refund')";
}

/** SQL exclusions for till expenses (not tips or cash back). */
function cashExpenseDescriptionExclusionSql(string $descriptionColumn = 'description'): string
{
    return "(
        {$descriptionColumn} NOT LIKE '%Tips%'
        AND {$descriptionColumn} NOT LIKE '%Cash Back%'
        AND {$descriptionColumn} NOT LIKE '%tip%'
        AND {$descriptionColumn} NOT LIKE '%cash back%'
    )";
}

/** Legacy cash-up auto surplus/shortage rows — hide from Cash Management and till cash-in sums. */
function sqlExcludeCashUpVarianceAdjustments(string $descriptionColumn = 'description'): string
{
    $col = preg_replace('/[^a-zA-Z0-9_.]/', '', $descriptionColumn) ?: 'description';

    return "(
        {$col} NOT LIKE '%Cash surplus recorded%'
        AND {$col} NOT LIKE '%Cash shortage recorded%'
    )";
}

function cashReportOutflowWhereSql(string $descriptionColumn = 'description'): string
{
    $exclude = cashExpenseDescriptionExclusionSql($descriptionColumn);

    return "(
        (type = 'cash-out' AND {$exclude})
        OR type = 'refund'
    )";
}

/** Whether a daily-report row represents cash leaving the till. */
function reportsIsOutflowRow(array $row): bool
{
    $st = strtolower(trim((string) ($row['sale_type'] ?? '')));
    if (in_array($st, ['expense', 'refund', 'cash_back'], true)) {
        return true;
    }

    $products = (string) ($row['products'] ?? '');
    return stripos($products, 'Refund for Order #') !== false;
}

/** Sale types on daily reports that map to a single cash_transactions row (editable in reports). */
function reportsEditableCashMovementTypes(): array
{
    return ['expense', 'cash_back', 'cash_in', 'refund'];
}

function reportsIsEditableCashMovementRow(array $row): bool
{
    $st = strtolower(trim((string) ($row['sale_type'] ?? '')));

    return in_array($st, reportsEditableCashMovementTypes(), true);
}

function reportsCashMovementTransactionId(array $row): int
{
    if (!reportsIsEditableCashMovementRow($row)) {
        return (int) ($row['cash_transaction_id'] ?? 0);
    }

    return (int) ($row['cash_transaction_id'] ?? $row['id'] ?? 0);
}

function reportsCashMovementEditTitle(string $saleType): string
{
    switch (strtolower(trim($saleType))) {
        case 'cash_back':
            return 'cash back';
        case 'cash_in':
            return 'cash in';
        case 'refund':
            return 'refund';
        default:
            return 'expense';
    }
}

/** Whether a daily-report row represents cash deposited into the till. */
function reportsIsInflowRow(array $row): bool
{
    return strtolower(trim((string) ($row['sale_type'] ?? ''))) === 'cash_in';
}

/** Signed amount for report tables (outflows are negative). */
function reportsDisplayTotal(array $row): float
{
    if (strtolower(trim((string) ($row['sale_type'] ?? ''))) === 'exchange') {
        return round((float) ($row['exchange_difference'] ?? $row['difference'] ?? 0), 2);
    }

    $total = (float) ($row['total'] ?? 0);

    return reportsIsOutflowRow($row) ? -abs($total) : $total;
}

/** Summary card category for exchange rows (informational; avoids double-counting order lines). */
function reportsExchangeTxnCategory(): string
{
    return 'exchange';
}

/** Sum reportable expenses (cash-out, excluding tips/cash back) for a date WHERE clause. */
function sumCashReportExpensesForWhere(PDO $db, string $whereSql): float
{
    $exclude = cashExpenseDescriptionExclusionSql('description');
    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-out'
              AND {$exclude}
              AND ({$whereSql})
        ");
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Sum cash-back withdrawals for a date WHERE clause. */
function sumCashReportCashBackForWhere(PDO $db, string $whereSql): float
{
    $cashBackWhere = cashBackDescriptionSql('description');
    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-out'
              AND {$cashBackWhere}
              AND ({$whereSql})
        ");
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Expenses, refunds, and cash back — amounts to subtract from gross cash sales. */
function sumCashTillDeductionsForWhere(PDO $db, string $whereSql): float
{
    return sumCashReportOutflowsForWhere($db, $whereSql)
        + sumCashReportCashBackForWhere($db, $whereSql);
}

/** Cash leaving the till for cash-up / fetch_report_data (matches cash.php). */
function sumCashTillWithdrawalsForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): float {
    require_once __DIR__ . '/business_day_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $exclude = sqlExcludeCashUpVarianceAdjustments('description');
    $sql = '
        SELECT ' . cashWithdrawalsSumSql() . "
        FROM cash_transactions
        WHERE ({$where}) AND {$exclude}
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Sum till deductions for a single business day (reports pages). */
function sumCashTillDeductionsReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    return sumExpenseReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight, $cashierUsername, $cashierUserId)
        + sumCashBackReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight, $cashierUsername, $cashierUserId);
}

/** Sum refunds for a date WHERE clause. */
function sumCashReportRefundsForWhere(PDO $db, string $whereSql): float
{
    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(ABS(amount)), 0)
            FROM cash_transactions
            WHERE type = 'refund'
              AND ({$whereSql})
        ");
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Sum expenses and refunds for a date WHERE clause. */
function sumCashReportOutflowsForWhere(PDO $db, string $whereSql): float
{
    $outflowWhere = cashReportOutflowWhereSql('description');
    try {
        $stmt = $db->prepare('
            SELECT COALESCE(SUM(' . cashWithdrawalsSumExpr() . '), 0)
            FROM cash_transactions
            WHERE ' . $outflowWhere . '
              AND (' . $whereSql . ')
        ');
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Prepared statement for outflow totals using business-day bind params (:date, :nextDay). */
function prepareCashReportOutflowsSumStatement(PDO $db, string $bdWhereCreated): PDOStatement
{
    $outflowWhere = cashReportOutflowWhereSql('description');

    return $db->prepare('
        SELECT COALESCE(SUM(' . cashWithdrawalsSumExpr() . '), 0)
        FROM cash_transactions
        WHERE ' . $outflowWhere . '
          AND (' . $bdWhereCreated . ')
    ');
}

function cashBackDescriptionSql(string $descriptionColumn = 'description'): string
{
    return "(
        {$descriptionColumn} LIKE '%Cash Back%'
        OR {$descriptionColumn} LIKE '%cash back%'
    )";
}

/** Wallet providers recorded on standalone EFT cash-back (matches cash-up breakdown). */
function cashBackEftWalletProviderKeys(): array
{
    return ['hubbly', 'hansa', 'wine', 'beerhouse', 'beerhaus'];
}

function cashBackEftWalletDescriptionSql(string $descriptionColumn = 'description'): string
{
    $parts = [];
    foreach (cashBackEftWalletProviderKeys() as $key) {
        $parts[] = "LOWER({$descriptionColumn}) LIKE '%" . str_replace("'", "''", $key) . "%'";
    }

    return '(' . implode(' OR ', $parts) . ')';
}

/** SQL: cash-back lines tied to an EFT wallet (Hubbly, Hansa, Wine, Beerhouse). */
function sqlCashBackIsEftWallet(string $descriptionColumn = 'description'): string
{
  $cashBack = cashBackDescriptionSql($descriptionColumn);
  $wallets = cashBackEftWalletDescriptionSql($descriptionColumn);

  return "({$cashBack} AND {$wallets})";
}

function cashBackEftWalletProviderFromDescription(string $description): ?string
{
    $lower = strtolower(trim($description));
    if ($lower === '' || (strpos($lower, 'cash back') === false && strpos($lower, 'cashback') === false)) {
        return null;
    }
    foreach (cashBackEftWalletProviderKeys() as $key) {
        if (strpos($lower, $key) !== false) {
            if ($key === 'beerhaus') {
                return 'Beerhouse';
            }

            return ucfirst($key);
        }
    }

    return null;
}

function cashBackRowIsEftWallet(array $row): bool
{
    if (strtolower(trim((string) ($row['sale_type'] ?? ''))) !== 'cash_back') {
        return false;
    }
    $description = (string) ($row['products'] ?? $row['description'] ?? '');
    if (trim((string) ($row['provider_name'] ?? '')) !== '') {
        return cashBackEftWalletProviderFromDescription('Cash Back - ' . $row['provider_name']) !== null;
    }

    return cashBackEftWalletProviderFromDescription($description) !== null;
}

/** Sum EFT-wallet cash back for a business day (Hubbly/Hansa/Wine/Beerhouse). */
function sumEftWalletCashBackReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $eftWalletCashBack = sqlCashBackIsEftWallet('description');
    $sql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-out'
          AND {$eftWalletCashBack}
          AND ({$where}){$cashierSql}
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Resolve terminal label for cash_transactions rows shown on daily reports. */
function cashReportApplyTerminalFields(PDO $db, array $row): array
{
    require_once __DIR__ . '/terminal_helper.php';

    $description = (string) ($row['products'] ?? $row['description'] ?? '');
    $enriched = enrichReportTerminalFields(
        $db,
        isset($row['terminal_mac']) ? (string) $row['terminal_mac'] : null,
        isset($row['terminal_name']) ? (string) $row['terminal_name'] : null,
        [
            'description' => $description,
            'cashier_id' => (string) ($row['cashier_id'] ?? ''),
            'created_at' => (string) ($row['created_at'] ?? ''),
            'amount' => (float) ($row['total'] ?? 0),
        ]
    );
    $row['terminal_mac'] = $enriched['terminal_mac'];
    $row['terminal_name'] = $enriched['terminal_name'];

    return $row;
}

function fetchCashBackReportRows(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    require_once __DIR__ . '/business_day_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashBackWhere = cashBackDescriptionSql('description');
    $sql = "
        SELECT id, type, amount, description, cashier_id, created_at, terminal_name, terminal_mac
        FROM cash_transactions
        WHERE type = 'cash-out'
          AND {$cashBackWhere}
          AND ({$where})
        ORDER BY created_at DESC
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $description = trim((string) ($row['description'] ?? ''));
        $walletProvider = cashBackEftWalletProviderFromDescription($description);
        $out[] = cashReportApplyTerminalFields($db, [
            'id' => (int) ($row['id'] ?? 0),
            'cash_transaction_id' => (int) ($row['id'] ?? 0),
            'total' => abs((float) ($row['amount'] ?? 0)),
            'tips' => 0,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'payment_date' => null,
            'products' => $description !== '' ? $description : 'Cash Back',
            'sale_type' => 'cash_back',
            'payment_status' => 'paid',
            'provider_name' => $walletProvider,
            'creditor_name' => null,
            'cashier_id' => $row['cashier_id'] ?? null,
            'tab_name' => null,
            'tab_cashier_id' => null,
            'laybye_id' => null,
            'laybye_reference' => null,
            'laybye_payment_kind' => null,
            'laybye_creditor_name' => null,
            'terminal_name' => $row['terminal_name'] ?? null,
            'terminal_mac' => $row['terminal_mac'] ?? null,
        ]);
    }

    return $out;
}

function fetchExchangeReportRows(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/exchange_receipt_helper.php';

    if (!exchangesTableExists($db)) {
        return [];
    }

    $where = bdSingleDayWhereSql('e.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $sql = "
        SELECT
            e.id,
            e.order_id,
            e.new_order_id,
            e.return_total,
            e.exchange_total,
            e.difference,
            e.reason,
            e.cashier_id,
            e.created_at,
            e.terminal_name,
            e.terminal_mac,
            (
                SELECT GROUP_CONCAT(product_name || ' (x' || quantity || ')', ', ')
                FROM exchange_return_items
                WHERE exchange_id = e.id
            ) AS return_products,
            (
                SELECT GROUP_CONCAT(product_name || ' (x' || quantity || ')', ', ')
                FROM exchange_new_items
                WHERE exchange_id = e.id
            ) AS new_products
        FROM exchanges e
        WHERE ({$where})
        ORDER BY e.created_at DESC
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $exchangeId = (int) ($row['id'] ?? 0);
        $orderId = (int) ($row['order_id'] ?? 0);
        $newOrderId = isset($row['new_order_id']) ? (int) $row['new_order_id'] : 0;
        $returnProducts = trim((string) ($row['return_products'] ?? ''));
        $newProducts = trim((string) ($row['new_products'] ?? ''));
        $difference = round((float) ($row['difference'] ?? 0), 2);

        $parts = ["Exchange #{$exchangeId}"];
        if ($orderId > 0) {
            $parts[] = 'Order #' . $orderId . ($newOrderId > 0 ? ' → #' . $newOrderId : '');
        }
        if ($returnProducts !== '') {
            $parts[] = 'Returned: ' . $returnProducts;
        }
        if ($newProducts !== '') {
            $parts[] = 'For: ' . $newProducts;
        }
        $reason = trim((string) ($row['reason'] ?? ''));
        if ($reason !== '' && strcasecmp($reason, 'Product exchange') !== 0) {
            $parts[] = '(' . $reason . ')';
        }

        $out[] = cashReportApplyTerminalFields($db, [
            'id' => $exchangeId,
            'exchange_id' => $exchangeId,
            'order_id' => $orderId,
            'new_order_id' => $newOrderId > 0 ? $newOrderId : null,
            'total' => abs($difference),
            'exchange_difference' => $difference,
            'difference' => $difference,
            'tips' => 0,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'payment_date' => null,
            'products' => implode(' · ', $parts),
            'sale_type' => 'exchange',
            'payment_status' => 'paid',
            'provider_name' => null,
            'creditor_name' => null,
            'cashier_id' => $row['cashier_id'] ?? null,
            'tab_name' => null,
            'tab_cashier_id' => null,
            'laybye_id' => null,
            'laybye_reference' => null,
            'laybye_payment_kind' => null,
            'laybye_creditor_name' => null,
            'terminal_name' => $row['terminal_name'] ?? null,
            'terminal_mac' => $row['terminal_mac'] ?? null,
        ]);
    }

    return $out;
}

/**
 * Append " (exchange)" to cash/EFT order line products when the order is linked in exchanges.
 *
 * @param list<array<string, mixed>> $orderRows
 */
function reportsAnnotateExchangeOnOrderRows(PDO $db, array &$orderRows): void
{
    require_once __DIR__ . '/exchange_receipt_helper.php';
    if (!exchangesTableExists($db) || $orderRows === []) {
        return;
    }

    $orderIds = [];
    foreach ($orderRows as $row) {
        $st = strtolower(trim((string) ($row['sale_type'] ?? '')));
        if ($st !== 'cash' && $st !== 'eft') {
            continue;
        }
        $id = (int) ($row['id'] ?? 0);
        if ($id > 0) {
            $orderIds[$id] = true;
        }
    }
    if ($orderIds === []) {
        return;
    }

    $idList = array_keys($orderIds);
    /** @var array<int, int> order id => exchange id */
    $exchangeIdByOrderId = [];
    /** Orders whose product line should show "(exchange)" (replacement order when present). */
    $annotateProductsOrderIds = [];
    foreach (array_chunk($idList, 400) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '?'));
        $stmt = $db->prepare(
            "SELECT id, order_id, new_order_id FROM exchanges
             WHERE order_id IN ({$placeholders}) OR new_order_id IN ({$placeholders})"
        );
        $stmt->execute(array_merge($chunk, $chunk));
        while ($ex = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $exchangeId = (int) ($ex['id'] ?? 0);
            $originalId = (int) ($ex['order_id'] ?? 0);
            $newId = (int) ($ex['new_order_id'] ?? 0);
            if ($exchangeId <= 0) {
                continue;
            }
            if ($originalId > 0 && isset($orderIds[$originalId])) {
                $exchangeIdByOrderId[$originalId] = $exchangeId;
            }
            if ($newId > 0 && isset($orderIds[$newId])) {
                $exchangeIdByOrderId[$newId] = $exchangeId;
                $annotateProductsOrderIds[$newId] = true;
            } elseif ($originalId > 0 && isset($orderIds[$originalId])) {
                $annotateProductsOrderIds[$originalId] = true;
            }
        }
    }

    foreach ($orderRows as &$row) {
        $id = (int) ($row['id'] ?? 0);
        if (isset($exchangeIdByOrderId[$id])) {
            $row['exchange_id'] = $exchangeIdByOrderId[$id];
        }
        if (!isset($annotateProductsOrderIds[$id])) {
            continue;
        }
        $products = trim((string) ($row['products'] ?? ''));
        if ($products !== '' && stripos($products, '(exchange)') === false) {
            $row['products'] = $products . ' (exchange)';
        }
    }
    unset($row);
}

function fetchCashInReportRows(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    require_once __DIR__ . '/business_day_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $sql = "
        SELECT id, type, amount, description, cashier_id, created_at, terminal_name, terminal_mac
        FROM cash_transactions
        WHERE type = 'cash-in'
          AND ({$where})
        ORDER BY created_at DESC
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $description = trim((string) ($row['description'] ?? ''));
        $out[] = cashReportApplyTerminalFields($db, [
            'id' => (int) ($row['id'] ?? 0),
            'cash_transaction_id' => (int) ($row['id'] ?? 0),
            'total' => abs((float) ($row['amount'] ?? 0)),
            'tips' => 0,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'payment_date' => null,
            'products' => $description !== '' ? $description : 'Cash In',
            'sale_type' => 'cash_in',
            'payment_status' => 'paid',
            'provider_name' => null,
            'creditor_name' => null,
            'cashier_id' => $row['cashier_id'] ?? null,
            'tab_name' => null,
            'tab_cashier_id' => null,
            'laybye_id' => null,
            'laybye_reference' => null,
            'laybye_payment_kind' => null,
            'laybye_creditor_name' => null,
            'terminal_name' => $row['terminal_name'] ?? null,
            'terminal_mac' => $row['terminal_mac'] ?? null,
        ]);
    }

    return $out;
}

/** Sum cash-in deposits for a business day. */
/** Cash-in totals grouped by description for income statement detail. */
function fetchCashInBreakdownForWhere(PDO $db, string $whereSql): array
{
    try {
        $stmt = $db->prepare("
            SELECT COALESCE(NULLIF(TRIM(description), ''), 'Other Income') AS label,
                   COALESCE(SUM(amount), 0) AS total
            FROM cash_transactions
            WHERE type = 'cash-in' AND ({$whereSql})
            GROUP BY label
            ORDER BY label
        ");
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/** Opening balance is till float — not sales revenue. */
function openingBalanceCashInWhereSql(string $descriptionColumn = 'description'): string
{
    return "LOWER(TRIM({$descriptionColumn})) = 'opening balance'";
}

function sumOpeningBalanceCashInForWhere(PDO $db, string $whereSql): float
{
    $obWhere = openingBalanceCashInWhereSql('description');

    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-in'
              AND ({$whereSql})
              AND ({$obWhere})
        ");
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

function sumOpeningBalanceCashInReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): float {
    require_once __DIR__ . '/business_day_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);

    try {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-in'
              AND ({$where})
              AND (" . openingBalanceCashInWhereSql('description') . ")
        ");
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Cash-in that counts toward revenue cards (excludes opening balance). */
function sumCashInRevenueReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): float {
    return sumCashInReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight)
        - sumOpeningBalanceCashInReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
}

function sumCashInReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): float {
    require_once __DIR__ . '/business_day_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $sql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-in'
          AND ({$where})
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

function fetchExpenseReportRows(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): array {
    require_once __DIR__ . '/business_day_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $outflowWhere = cashReportOutflowWhereSql('description');
    $sql = "
        SELECT id, type, amount, description, cashier_id, created_at, terminal_name, terminal_mac
        FROM cash_transactions
        WHERE {$outflowWhere}
          AND ({$where})
        ORDER BY created_at DESC
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $row) {
        $txnType = (string) ($row['type'] ?? 'cash-out');
        $isRefund = $txnType === 'refund';
        $description = trim((string) ($row['description'] ?? ''));
        $out[] = cashReportApplyTerminalFields($db, [
            'id' => (int) ($row['id'] ?? 0),
            'cash_transaction_id' => (int) ($row['id'] ?? 0),
            'total' => abs((float) ($row['amount'] ?? 0)),
            'tips' => 0,
            'created_at' => (string) ($row['created_at'] ?? ''),
            'payment_date' => null,
            'products' => $description !== '' ? $description : ($isRefund ? 'Refund' : 'Expense'),
            'sale_type' => $isRefund ? 'refund' : 'expense',
            'payment_status' => 'paid',
            'provider_name' => null,
            'creditor_name' => null,
            'cashier_id' => $row['cashier_id'] ?? null,
            'tab_name' => null,
            'tab_cashier_id' => null,
            'laybye_id' => null,
            'laybye_reference' => null,
            'laybye_payment_kind' => null,
            'laybye_creditor_name' => null,
            'terminal_name' => $row['terminal_name'] ?? null,
            'terminal_mac' => $row['terminal_mac'] ?? null,
        ]);
    }

    return $out;
}

/** Sum cash-up expenses in a datetime window (excludes tips, cash back, till variance rows). */
function sumCashUpExpensesForDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $exclude = cashExpenseDescriptionExclusionSql('description');
    $variance = sqlExcludeCashUpVarianceAdjustments('description');
    $cashierSuffix = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $sql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-out'
          AND {$exclude}
          AND {$variance}
          AND (datetime(created_at) >= datetime(:startDatetime) AND datetime(created_at) <= datetime(:endDatetime))
          {$cashierSuffix}
    ";

    try {
        $stmt = $db->prepare($sql);
        $stmt->bindValue(':startDatetime', $startDatetime);
        $stmt->bindValue(':endDatetime', $endDatetime);
        $stmt->execute();

        return round((float) $stmt->fetchColumn(), 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Sum till expenses for a business day (excludes tips and cash back). */
function sumExpenseReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $outflowWhere = cashReportOutflowWhereSql('description');
    $sql = "
        SELECT COALESCE(SUM(" . cashWithdrawalsSumExpr() . "), 0)
        FROM cash_transactions
        WHERE {$outflowWhere}
          AND ({$where}){$cashierSql}
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();
        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Sum cash-back withdrawals for a business day (POS change, etc.). */
function sumCashBackReportTotal(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $cashBackWhere = cashBackDescriptionSql('description');
    $sql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-out'
          AND {$cashBackWhere}
          AND ({$where}){$cashierSql}
    ";

    try {
        $stmt = $db->prepare($sql);
        bdBindSingleDayParams($stmt, $selectedDate, $nextDay);
        $stmt->execute();
        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/**
 * SQL: cash portion of an order after EFT (capped at zero — EFT overpay is not cash back).
 */
function sqlOrderCashPortion(string $orderAlias = 'o'): string
{
    $alias = preg_replace('/[^a-zA-Z0-9_]/', '', $orderAlias) ?: 'o';
    $orderEftOnly = sqlEftPaymentIsOrder('ep');

    return "MAX(0, {$alias}.total - COALESCE((SELECT SUM(amount) FROM eft_payments ep WHERE ep.order_id = {$alias}.id AND {$orderEftOnly}), 0))";
}

/** SQL: cash portion when EFT sum is already joined (e.g. order_splits CTE). */
function sqlOrderCashPortionFromEftSum(string $totalExpr = 'o.total', string $eftSumExpr = 'os.eft_sum'): string
{
    return 'MAX(0, (' . $totalExpr . ') - COALESCE(' . $eftSumExpr . ', 0))';
}

/**
 * Exclude credit-account EFT rows from POS order EFT totals.
 * Uses eft_payments.source so order_id collisions with credit_sales.id are safe.
 */
function sqlExcludeEftPaymentsForCreditSales(string $eftAlias = 'e'): string
{
    return sqlEftPaymentIsOrder($eftAlias);
}

/**
 * Cash collected from credit account payments on a business day (excludes portions settled via EFT).
 * Matches admin/reports.php paid-credit cash handling, including paid_mixed.
 */
function sumCreditCashPaymentsForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $closingTime,
    bool $isAfterMidnight
): float {
    require_once __DIR__ . '/business_day_helper.php';

    $nextDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
    $bdWherePayment = bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWhereEPayment = bdSingleDayWhereSql('e.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);

    $paidCreditQuery = $db->prepare("
        SELECT COALESCE(SUM(p.amount), 0)
        FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE ({$bdWherePayment}) AND cs.payment_status IN ('paid', 'partial', 'eft', 'paid_mixed')
    ");
    bdBindSingleDayParams($paidCreditQuery, $selectedDate, $nextDay);
    $paidCreditQuery->execute();
    $paidCreditAmount = (float) $paidCreditQuery->fetchColumn();

    $eftCreditSalesTotal = 0.0;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            ensureEftPaymentsSourceSchema($db);
            $creditEftOnly = sqlEftPaymentIsCredit('e');
            $eftCreditSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$bdWhereEPayment}) AND {$creditEftOnly}
            ");
            bdBindSingleDayParams($eftCreditSalesQuery, $selectedDate, $nextDay);
            $eftCreditSalesQuery->execute();
            $eftCreditSalesTotal = (float) $eftCreditSalesQuery->fetchColumn();
        }
    } catch (Throwable $e) {
        $eftCreditSalesTotal = 0.0;
    }

    return round(max(0.0, $paidCreditAmount - $eftCreditSalesTotal), 2);
}

/**
 * sumCreditCashPaymentsForBusinessDay for a calendar/business-day date range (admin home card AJAX).
 */
function sumCreditCashPaymentsForDateRange(
    PDO $db,
    string $startDate,
    string $endDate,
    string $closingTime,
    bool $isAfterMidnight
): float {
    if ($startDate === $endDate) {
        return sumCreditCashPaymentsForBusinessDay($db, $startDate, $closingTime, $isAfterMidnight);
    }

    $total = 0.0;
    $current = new DateTime($startDate);
    $end = new DateTime($endDate);
    while ($current <= $end) {
        $total += sumCreditCashPaymentsForBusinessDay(
            $db,
            $current->format('Y-m-d'),
            $closingTime,
            $isAfterMidnight
        );
        $current->modify('+1 day');
    }

    return round($total, 2);
}

/**
 * EFT totals for a date range — same components as admin/reports.php (order + credit + invoice EFT).
 */
function sumTotalEftPaymentsForDateRange(
    PDO $db,
    string $startDate,
    string $endDate,
    string $closingTime,
    bool $isAfterMidnight
): float {
    $total = 0.0;
    $current = new DateTime($startDate);
    $end = new DateTime($endDate);
    while ($current <= $end) {
        $day = $current->format('Y-m-d');
        $eft = computeEftSalesForBusinessDay($db, $day, $closingTime, $isAfterMidnight);
        $total += (float) ($eft['total'] ?? 0);
        $current->modify('+1 day');
    }

    return round($total, 2);
}

/**
 * Cash Available in Till for one business day — same logic as admin/cash.php (store-wide, no cashier filter).
 *
 * @return array{cash_in: float, cash_sales: float, credit_payments: float, cash_out: float, total: float, business_date: string}
 */
function computeCashAvailableInTillForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $closingTime,
    bool $isAfterMidnight,
    bool $excludeCashUpVariance = false
): array {
    require_once __DIR__ . '/business_day_helper.php';

    $nextDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
    $bdWhereCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $varianceSql = $excludeCashUpVariance ? ' AND ' . sqlExcludeCashUpVarianceAdjustments('description') : '';

    $eftTableExists = false;
    try {
        $checkEftTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'");
        $eftTableExists = ($checkEftTable->fetchColumn() !== false);
    } catch (Throwable $e) {
        $eftTableExists = false;
    }

    $cashInQuery = $db->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type='cash-in' AND ($bdWhereCreated){$varianceSql}
    ");
    bdBindSingleDayParams($cashInQuery, $selectedDate, $nextDay);
    $cashInQuery->execute();
    $totalCashIn = (float) $cashInQuery->fetchColumn();

    if ($eftTableExists) {
        $orderCashPortionSql = sqlOrderCashPortion('o');
        $cashSalesQuery = $db->prepare("
            SELECT COALESCE(SUM({$orderCashPortionSql}), 0)
            FROM orders o
            WHERE ($bdWhereOCreated)
        ");
    } else {
        $cashSalesQuery = $db->prepare("
            SELECT COALESCE(SUM(total), 0)
            FROM orders
            WHERE ($bdWhereCreated)
        ");
    }
    bdBindSingleDayParams($cashSalesQuery, $selectedDate, $nextDay);
    $cashSalesQuery->execute();
    $totalCashSales = (float) $cashSalesQuery->fetchColumn();

    $totalCreditPayments = sumCreditCashPaymentsForBusinessDay($db, $selectedDate, $closingTime, $isAfterMidnight);

    $cashOutQuery = $db->prepare('
        SELECT ' . cashWithdrawalsSumSql() . '
        FROM cash_transactions
        WHERE (' . $bdWhereCreated . ')' . $varianceSql . '
    ');
    bdBindSingleDayParams($cashOutQuery, $selectedDate, $nextDay);
    $cashOutQuery->execute();
    $totalCashOut = (float) $cashOutQuery->fetchColumn();

    $cashInTill = $totalCashIn + $totalCashSales + $totalCreditPayments - $totalCashOut;

    return [
        'cash_in' => $totalCashIn,
        'cash_sales' => $totalCashSales,
        'credit_payments' => $totalCreditPayments,
        'cash_out' => $totalCashOut,
        'total' => round($cashInTill, 2),
        'business_date' => $selectedDate,
    ];
}

/** Sum cash leaving the till for a business day (cash-out + refunds, incl. cash back). */
function sumAllCashWithdrawalsForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $closingTime,
    bool $isAfterMidnight,
    bool $excludeCashUpVariance = false
): float {
    require_once __DIR__ . '/business_day_helper.php';

    $nextDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
    $bdWhereCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $varianceSql = $excludeCashUpVariance ? ' AND ' . sqlExcludeCashUpVarianceAdjustments('description') : '';

    $cashOutQuery = $db->prepare('
        SELECT ' . cashWithdrawalsSumSql() . '
        FROM cash_transactions
        WHERE (' . $bdWhereCreated . ')' . $varianceSql . '
    ');
    bdBindSingleDayParams($cashOutQuery, $selectedDate, $nextDay);
    $cashOutQuery->execute();

    return round((float) $cashOutQuery->fetchColumn(), 2);
}

/**
 * EFT/card totals for one business day — same components as admin/reports.php daily EFT card.
 *
 * @return array{order_eft: float, credit_eft: float, invoice_eft: float, total: float}
 */
function computeEftSalesForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = '',
    string $terminalKey = ''
): array {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/invoice_transactions_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
    require_once __DIR__ . '/terminal_helper.php';

    $nextDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
    $bd = bdReportSqlFragments($closingTime, $isAfterMidnight);
    $cashierOrders = salesReportCashierSqlSuffix($db, 'o.cashier_id', $cashierUsername, $cashierUserId);
    $cashierCs = salesReportCashierSqlSuffix($db, 'cs.cashier_id', $cashierUsername, $cashierUserId);
    $terminalOrders = salesReportTerminalKeySqlSuffix($db, 'o.terminal_mac', $terminalKey);
    $terminalCs = salesReportTerminalKeySqlSuffix($db, 'cs.terminal_mac', $terminalKey);

    $orderEft = 0.0;
    $creditEft = 0.0;

    try {
        $checkEftTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'");
        if ($checkEftTable && $checkEftTable->fetchColumn()) {
            ensureEftPaymentsSourceSchema($db);
            $excludeCreditEft = sqlExcludeEftPaymentsForCreditSales('e');
            $excludeCashBackMirror = sqlExcludeEftCashBackMirrorRows('e');
            $creditEftOnly = sqlEftPaymentIsCredit('e');
            $orderStmt = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                INNER JOIN orders o ON e.order_id = o.id
                WHERE ({$bd['where_e_payment']}) AND {$excludeCreditEft} AND {$excludeCashBackMirror}{$cashierOrders}{$terminalOrders}
            ");
            bdBindSingleDayParams($orderStmt, $selectedDate, $nextDay);
            $orderStmt->execute();
            $orderEft = (float) $orderStmt->fetchColumn();

            $creditStmt = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                INNER JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$bd['where_e_payment']}) AND {$creditEftOnly}{$cashierCs}{$terminalCs}
            ");
            bdBindSingleDayParams($creditStmt, $selectedDate, $nextDay);
            $creditStmt->execute();
            $creditEft = (float) $creditStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $orderEft = 0.0;
        $creditEft = 0.0;
    }

    $invoiceEft = 0.0;
    if ($cashierUsername === '' && $terminalKey === '') {
        $invoiceEft = sumInvoiceEftPayments($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    } elseif ($cashierUsername !== '' && $terminalKey === '') {
        $dayRange = bdCashupDatetimeRangeForDate($selectedDate, $closingTime, $isAfterMidnight);
        $invoiceEft = sumInvoiceEftPaymentsInRange(
            $db,
            $dayRange['start_datetime'],
            $dayRange['end_datetime'],
            $cashierUsername,
            $cashierUserId !== '' ? (int) $cashierUserId : null
        );
    }
    $total = round($orderEft + $creditEft + $invoiceEft, 2);

    return [
        'order_eft' => round($orderEft, 2),
        'credit_eft' => round($creditEft, 2),
        'invoice_eft' => round($invoiceEft, 2),
        'total' => $total,
    ];
}

/**
 * Cash Sales card on admin/reports.php (till-oriented, not raw order cash only).
 */
function computeDailyReportCashSalesDisplay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    ?string $openingTime = null
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/invoice_transactions_helper.php';
    require_once __DIR__ . '/tips_report_helper.php';
    eftPaymentsSqlUsesSourceColumn($db);

    if ($openingTime === null) {
        $openingTime = bdLoadBusinessHoursContext()['opening_time'];
    }

    // Match admin/reports.php $bdWhere* fragments (orders use opening time; EFT payment_date does not).
    $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight, $openingTime);
    $bdWherePayment = bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWhereEPayment = bdSingleDayWhereSql('e.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);

    $orderCashPortionSql = sqlOrderCashPortion('o');
    $cashSalesQuery = $db->prepare("
        SELECT COALESCE(SUM({$orderCashPortionSql}), 0)
        FROM orders o
        WHERE ({$bdWhereOCreated})
    ");
    bdBindSingleDayParams($cashSalesQuery, $selectedDate, $nextDay);
    $cashSalesQuery->execute();
    $cashSalesTotal = (float) $cashSalesQuery->fetchColumn();

    $paidCreditQuery = $db->prepare("
        SELECT COALESCE(SUM(p.amount), 0)
        FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE ({$bdWherePayment}) AND cs.payment_status IN ('paid', 'partial', 'eft', 'paid_mixed')
    ");
    bdBindSingleDayParams($paidCreditQuery, $selectedDate, $nextDay);
    $paidCreditQuery->execute();
    $paidCreditAmount = (float) $paidCreditQuery->fetchColumn();

    $invoiceCashPayments = sumInvoiceCashPayments($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $cashInRevenueTotal = sumCashInRevenueReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $dailyTipReport = fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $tipCashTotal = (float) ($dailyTipReport['totals']['cash'] ?? 0);

    $eftCreditSalesTotal = 0.0;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            ensureEftPaymentsSourceSchema($db);
            // admin/reports.php does not filter sqlEftPaymentIsCredit() here.
            $eftCreditSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$bdWhereEPayment})
            ");
            bdBindSingleDayParams($eftCreditSalesQuery, $selectedDate, $nextDay);
            $eftCreditSalesQuery->execute();
            $eftCreditSalesTotal = (float) $eftCreditSalesQuery->fetchColumn();
        }
    } catch (Throwable $e) {
        $eftCreditSalesTotal = 0.0;
    }

    $cashTillDeductions = sumCashTillDeductionsReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);

    return round(
        $cashSalesTotal
        + $paidCreditAmount
        + $invoiceCashPayments
        + $cashInRevenueTotal
        + $tipCashTotal
        - $eftCreditSalesTotal
        - $cashTillDeductions,
        2
    );
}

/**
 * EFT Payments card on admin/reports.php (order + credit + invoice EFT, incl. EFT tips).
 */
function computeDailyReportEftPaymentsDisplay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/invoice_transactions_helper.php';
    require_once __DIR__ . '/tips_report_helper.php';

    $bdWhereEPayment = bdSingleDayWhereSql('e.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);

    $orderEft = 0.0;
    $creditEft = 0.0;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            ensureEftPaymentsSourceSchema($db);
            $excludeCreditEftFromOrders = sqlExcludeEftPaymentsForCreditSales('e');
            $eftSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                JOIN orders o ON e.order_id = o.id
                WHERE ({$bdWhereEPayment}) AND {$excludeCreditEftFromOrders}
            ");
            bdBindSingleDayParams($eftSalesQuery, $selectedDate, $nextDay);
            $eftSalesQuery->execute();
            $orderEft = (float) $eftSalesQuery->fetchColumn();

            $eftCreditSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$bdWhereEPayment})
            ");
            bdBindSingleDayParams($eftCreditSalesQuery, $selectedDate, $nextDay);
            $eftCreditSalesQuery->execute();
            $creditEft = (float) $eftCreditSalesQuery->fetchColumn();
        }
    } catch (Throwable $e) {
        $orderEft = 0.0;
        $creditEft = 0.0;
    }

    $invoiceEftPayments = sumInvoiceEftPayments($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $dailyTipReport = fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $tipEftTotal = (float) ($dailyTipReport['totals']['eft'] ?? 0);

    return round($orderEft + $creditEft + $invoiceEftPayments + $tipEftTotal, 2);
}

/** Cash Sales card on admin/reports.php for one cashier — same formula as store, cashier-filtered. */
function computeDailyReportCashSalesDisplayForCashier(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername,
    string $cashierUserId
): float {
    $gross = computeSalesReportGrossCashSalesForBusinessDay(
        $db,
        $selectedDate,
        $nextDay,
        $closingTime,
        $isAfterMidnight,
        $cashierUsername,
        $cashierUserId
    );
    $tillDeductions = sumCashTillDeductionsReportTotal(
        $db,
        $selectedDate,
        $nextDay,
        $closingTime,
        $isAfterMidnight,
        $cashierUsername,
        $cashierUserId
    );

    return round($gross - $tillDeductions, 2);
}

/** EFT Payments card on admin/reports.php for one cashier. */
function computeDailyReportEftPaymentsDisplayForCashier(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername,
    string $cashierUserId
): float {
    require_once __DIR__ . '/tips_report_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $eft = computeEftSalesForBusinessDay(
        $db,
        $selectedDate,
        $closingTime,
        $isAfterMidnight,
        $cashierUsername,
        $cashierUserId
    );
    $dailyTipReport = fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $tipEftTotal = 0.0;
    foreach ($dailyTipReport['rows'] as $row) {
        if (!salesReportCashierRowMatches((string) ($row['cashier_id'] ?? ''), $cashierUsername, $cashierUserId)) {
            continue;
        }
        if (strtolower((string) ($row['sale_type'] ?? '')) !== 'tip_eft') {
            continue;
        }
        $tipEftTotal += (float) ($row['total'] ?? 0);
    }

    return round((float) ($eft['total'] ?? 0) + $tipEftTotal, 2);
}

function sumCashInRevenueReportTotalForCashier(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername,
    string $cashierUserId,
    string $terminalKey = ''
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
    require_once __DIR__ . '/terminal_helper.php';

    $where = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $terminalSql = salesReportTerminalKeySqlSuffix($db, 'terminal_mac', $terminalKey);
    $obWhere = openingBalanceCashInWhereSql('description');

    try {
        $allStmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-in'
              AND ({$where}){$cashierSql}{$terminalSql}
        ");
        bdBindSingleDayParams($allStmt, $selectedDate, $nextDay);
        $allStmt->execute();
        $all = (float) $allStmt->fetchColumn();

        $obStmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-in'
              AND ({$where}){$cashierSql}{$terminalSql}
              AND ({$obWhere})
        ");
        bdBindSingleDayParams($obStmt, $selectedDate, $nextDay);
        $obStmt->execute();
        $opening = (float) $obStmt->fetchColumn();

        return round($all - $opening, 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

function sumSalesReportTipCashForBusinessDayAndCashier(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername,
    string $cashierUserId,
    string $terminalKey = ''
): float {
    require_once __DIR__ . '/tips_report_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
    require_once __DIR__ . '/terminal_helper.php';

    $report = fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
    $sum = 0.0;
    foreach ($report['rows'] as $row) {
        if ($cashierUsername !== '' && !salesReportCashierRowMatches((string) ($row['cashier_id'] ?? ''), $cashierUsername, $cashierUserId)) {
            continue;
        }
        if ($terminalKey !== '') {
            $rowMac = trim((string) ($row['terminal_mac'] ?? ''));
            $keyMac = $terminalKey === '__unknown__' ? '' : $terminalKey;
            if ($rowMac !== $keyMac) {
                continue;
            }
        }
        $saleType = strtolower((string) ($row['sale_type'] ?? ''));
        if ($saleType !== 'tip_cash') {
            continue;
        }
        $sum += (float) ($row['total'] ?? 0);
    }

    return round($sum, 2);
}

/**
 * Gross cash sales for PDF sales reports (expenses/cash back shown separately under cash out).
 */
function computeSalesReportGrossCashSalesForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = '',
    string $terminalKey = ''
): float {
    require_once __DIR__ . '/business_day_helper.php';
    require_once __DIR__ . '/invoice_transactions_helper.php';
    require_once __DIR__ . '/tips_report_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
    require_once __DIR__ . '/terminal_helper.php';

    $bdWhereOCreated = bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWherePayment = bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $bdWhereEPayment = bdSingleDayWhereSql('e.payment_date', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
    $cashierOrders = salesReportCashierSqlSuffix($db, 'o.cashier_id', $cashierUsername, $cashierUserId);
    $cashierCs = salesReportCashierSqlSuffix($db, 'cs.cashier_id', $cashierUsername, $cashierUserId);
    $terminalOrders = salesReportTerminalKeySqlSuffix($db, 'o.terminal_mac', $terminalKey);
    $terminalCs = salesReportTerminalKeySqlSuffix($db, 'cs.terminal_mac', $terminalKey);

    $orderCashPortionSql = sqlOrderCashPortion('o');
    $cashSalesQuery = $db->prepare("
        SELECT COALESCE(SUM({$orderCashPortionSql}), 0)
        FROM orders o
        WHERE ({$bdWhereOCreated}){$cashierOrders}{$terminalOrders}
    ");
    bdBindSingleDayParams($cashSalesQuery, $selectedDate, $nextDay);
    $cashSalesQuery->execute();
    $cashSalesTotal = (float) $cashSalesQuery->fetchColumn();

    $paidCreditQuery = $db->prepare("
        SELECT COALESCE(SUM(p.amount), 0)
        FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE ({$bdWherePayment}) AND cs.payment_status IN ('paid', 'partial', 'eft', 'paid_mixed'){$cashierCs}{$terminalCs}
    ");
    bdBindSingleDayParams($paidCreditQuery, $selectedDate, $nextDay);
    $paidCreditQuery->execute();
    $paidCreditAmount = (float) $paidCreditQuery->fetchColumn();

    if ($cashierUsername === '' && $terminalKey === '') {
        $invoiceCashPayments = sumInvoiceCashPayments($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
        $cashInRevenueTotal = sumCashInRevenueReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
        $dailyTipReport = fetchDailyTipReportData($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
        $tipCashTotal = (float) ($dailyTipReport['totals']['cash'] ?? 0);
    } else {
        $invoiceCashPayments = 0.0;
        if ($cashierUsername !== '' && $terminalKey === '') {
            $dayRange = bdCashupDatetimeRangeForDate($selectedDate, $closingTime, $isAfterMidnight);
            $invoiceCashPayments = sumInvoiceCashPaymentsInRange(
                $db,
                $dayRange['start_datetime'],
                $dayRange['end_datetime'],
                $cashierUsername,
                $cashierUserId !== '' ? (int) $cashierUserId : null
            );
        }
        $cashInRevenueTotal = sumCashInRevenueReportTotalForCashier(
            $db,
            $selectedDate,
            $nextDay,
            $closingTime,
            $isAfterMidnight,
            $cashierUsername,
            $cashierUserId,
            $terminalKey
        );
        $tipCashTotal = sumSalesReportTipCashForBusinessDayAndCashier(
            $db,
            $selectedDate,
            $nextDay,
            $closingTime,
            $isAfterMidnight,
            $cashierUsername,
            $cashierUserId,
            $terminalKey
        );
    }

    $eftCreditSalesTotal = 0.0;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            ensureEftPaymentsSourceSchema($db);
            $creditEftOnly = sqlEftPaymentIsCredit('e');
            $eftCreditSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$bdWhereEPayment}) AND {$creditEftOnly}{$cashierCs}{$terminalCs}
            ");
            bdBindSingleDayParams($eftCreditSalesQuery, $selectedDate, $nextDay);
            $eftCreditSalesQuery->execute();
            $eftCreditSalesTotal = (float) $eftCreditSalesQuery->fetchColumn();
        }
    } catch (Throwable $e) {
        $eftCreditSalesTotal = 0.0;
    }

    return round(
        $cashSalesTotal
        + $paidCreditAmount
        + $invoiceCashPayments
        + $cashInRevenueTotal
        + $tipCashTotal
        - $eftCreditSalesTotal,
        2
    );
}

/** SQL filter for sales-report cash out: all cash-out except tips (includes cash back and expenses). */
function sqlSalesReportCashOutDescriptionFilter(string $descriptionColumn = 'description'): string
{
    $col = preg_replace('/[^a-zA-Z0-9_.]/', '', $descriptionColumn) ?: 'description';

    return "(
        {$col} NOT LIKE '%Tips%'
        AND {$col} NOT LIKE '%tip%'
    )";
}

/** Sum till cash out in a datetime window (expenses + cash back + refunds; tips excluded). */
function sumSalesReportCashOutForCreatedAtWhere(PDO $db, string $createdAtWhereSql, string $andSuffix = ''): float
{
    $tipFilter = sqlSalesReportCashOutDescriptionFilter('description');

    try {
        $cashOutStmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-out'
              AND ({$createdAtWhereSql})
              AND ({$tipFilter}){$andSuffix}
        ");
        $cashOutStmt->execute();
        $refundStmt = $db->prepare("
            SELECT COALESCE(SUM(ABS(amount)), 0)
            FROM cash_transactions
            WHERE type = 'refund'
              AND ({$createdAtWhereSql}){$andSuffix}
        ");
        $refundStmt->execute();

        return round((float) $cashOutStmt->fetchColumn() + (float) $refundStmt->fetchColumn(), 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

/** Till outflows for sales report cash-out column (expenses, refunds, cash back). */
function computeSalesReportCashOutForBusinessDay(
    PDO $db,
    string $selectedDate,
    string $nextDay,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    return round(
        sumCashTillDeductionsReportTotal(
            $db,
            $selectedDate,
            $nextDay,
            $closingTime,
            $isAfterMidnight,
            $cashierUsername,
            $cashierUserId
        ),
        2
    );
}

/**
 * Sum daily-report cash sales for each store business day overlapping the PDF datetime window.
 */
function sumDailyReportCashSalesDisplayForDatetimeRange(
    PDO $db,
    string $startDateTime,
    string $endDateTime,
    string $closingTime,
    bool $isOvernight,
    ?string $openingTime = null
): float {
    require_once __DIR__ . '/business_day_helper.php';

    $startDate = substr($startDateTime, 0, 10);
    $endDate = substr($endDateTime, 0, 10);
    $startTime = substr($startDateTime, 11, 5);
    $endTime = substr($endDateTime, 11, 5);

    $matchedBusinessDate = bdCashupBusinessDateForMatchingRange(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );
    if ($matchedBusinessDate !== null) {
        $nextDay = date('Y-m-d', strtotime($matchedBusinessDate . ' +1 day'));

        return computeDailyReportCashSalesDisplay($db, $matchedBusinessDate, $nextDay, $closingTime, $isOvernight);
    }

    $total = 0.0;
    $cursor = new DateTime($startDate);
    $end = new DateTime($endDate);
    while ($cursor <= $end) {
        $businessDate = $cursor->format('Y-m-d');
        $range = bdCashupDatetimeRangeForDate($businessDate, $closingTime, $isOvernight, $openingTime);
        if ($startDateTime <= $range['end_datetime'] && $endDateTime >= $range['start_datetime']) {
            $nextDay = $range['next_day'];
            $total += computeDailyReportCashSalesDisplay($db, $businessDate, $nextDay, $closingTime, $isOvernight);
        }
        $cursor->modify('+1 day');
    }

    return round($total, 2);
}

/** Datetime window filter (matches get_cashup_data.php / reports point-in-time ranges). */
function reportsDatetimeRangeWhereSql(string $dateField): string
{
    $field = preg_replace('/[^a-zA-Z0-9_.]/', '', $dateField) ?: 'created_at';

    return "(datetime({$field}) >= datetime(:startDatetime) AND datetime({$field}) <= datetime(:endDatetime))";
}

function bindReportsDatetimeRange(PDOStatement $stmt, string $startDatetime, string $endDatetime): void
{
    $stmt->bindValue(':startDatetime', $startDatetime);
    $stmt->bindValue(':endDatetime', $endDatetime);
}

function sumCashBackReportTotalInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $where = reportsDatetimeRangeWhereSql('created_at');
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $cashBackWhere = cashBackDescriptionSql('description');
    $sql = "
        SELECT COALESCE(SUM(amount), 0)
        FROM cash_transactions
        WHERE type = 'cash-out'
          AND {$cashBackWhere}
          AND ({$where}){$cashierSql}
    ";

    try {
        $stmt = $db->prepare($sql);
        bindReportsDatetimeRange($stmt, $startDatetime, $endDatetime);
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

function sumExpenseReportTotalInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $where = reportsDatetimeRangeWhereSql('created_at');
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $outflowWhere = cashReportOutflowWhereSql('description');
    $sql = "
        SELECT COALESCE(SUM(" . cashWithdrawalsSumExpr() . "), 0)
        FROM cash_transactions
        WHERE {$outflowWhere}
          AND ({$where}){$cashierSql}
    ";

    try {
        $stmt = $db->prepare($sql);
        bindReportsDatetimeRange($stmt, $startDatetime, $endDatetime);
        $stmt->execute();

        return (float) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

function sumCashTillDeductionsReportTotalInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    return round(
        sumExpenseReportTotalInDatetimeRange($db, $startDatetime, $endDatetime, $cashierUsername, $cashierUserId)
        + sumCashBackReportTotalInDatetimeRange($db, $startDatetime, $endDatetime, $cashierUsername, $cashierUserId),
        2
    );
}

function sumCashInRevenueReportTotalInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = ''
): float {
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $where = reportsDatetimeRangeWhereSql('created_at');
    $cashierSql = salesReportCashierSqlSuffix($db, 'cashier_id', $cashierUsername, $cashierUserId);
    $obWhere = openingBalanceCashInWhereSql('description');

    try {
        $allStmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-in'
              AND ({$where}){$cashierSql}
        ");
        bindReportsDatetimeRange($allStmt, $startDatetime, $endDatetime);
        $allStmt->execute();
        $all = (float) $allStmt->fetchColumn();

        $obStmt = $db->prepare("
            SELECT COALESCE(SUM(amount), 0)
            FROM cash_transactions
            WHERE type = 'cash-in'
              AND ({$where}){$cashierSql}
              AND ({$obWhere})
        ");
        bindReportsDatetimeRange($obStmt, $startDatetime, $endDatetime);
        $obStmt->execute();
        $opening = (float) $obStmt->fetchColumn();

        return round($all - $opening, 2);
    } catch (Throwable $e) {
        return 0.0;
    }
}

/**
 * @return array{cash: float, eft: float}
 */
function sumDailyReportTipTotalsInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $closingTime,
    bool $isAfterMidnight,
    string $cashierUsername = '',
    string $cashierUserId = ''
): array {
    require_once __DIR__ . '/tips_report_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $cash = 0.0;
    $eft = 0.0;
    $startTs = strtotime($startDatetime);
    $endTs = strtotime($endDatetime);
    if ($startTs === false || $endTs === false) {
        return ['cash' => 0.0, 'eft' => 0.0];
    }

    $startDate = substr($startDatetime, 0, 10);
    $endDate = substr($endDatetime, 0, 10);
    $cursor = new DateTime($startDate);
    $end = new DateTime($endDate);
    while ($cursor <= $end) {
        $businessDate = $cursor->format('Y-m-d');
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $report = fetchDailyTipReportData($db, $businessDate, $nextDay, $closingTime, $isAfterMidnight);
        foreach ($report['rows'] as $row) {
            $createdAt = (string) ($row['created_at'] ?? '');
            $rowTs = $createdAt !== '' ? strtotime($createdAt) : false;
            if ($rowTs === false || $rowTs < $startTs || $rowTs > $endTs) {
                continue;
            }
            if ($cashierUsername !== '' && !salesReportCashierRowMatches((string) ($row['cashier_id'] ?? ''), $cashierUsername, $cashierUserId)) {
                continue;
            }
            $saleType = strtolower((string) ($row['sale_type'] ?? ''));
            $amount = (float) ($row['total'] ?? 0);
            if ($saleType === 'tip_cash') {
                $cash += $amount;
            } elseif ($saleType === 'tip_eft') {
                $eft += $amount;
            }
        }
        $cursor->modify('+1 day');
    }

    return ['cash' => round($cash, 2), 'eft' => round($eft, 2)];
}

/**
 * EFT components for a datetime window (same parts as computeEftSalesForBusinessDay / admin/reports.php).
 *
 * @return array{order_eft: float, credit_eft: float, invoice_eft: float, total: float}
 */
function computeEftSalesInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = '',
    ?int $cashierNumericId = null
): array {
    require_once __DIR__ . '/invoice_transactions_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

    $rangeEp = reportsDatetimeRangeWhereSql('e.payment_date');
    $cashierOrders = salesReportCashierSqlSuffix($db, 'o.cashier_id', $cashierUsername, $cashierUserId);
    $cashierCs = salesReportCashierSqlSuffix($db, 'cs.cashier_id', $cashierUsername, $cashierUserId);

    $orderEft = 0.0;
    $creditEft = 0.0;

    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            ensureEftPaymentsSourceSchema($db);
            $excludeCreditEft = sqlExcludeEftPaymentsForCreditSales('e');
            $excludeCashBackMirror = sqlExcludeEftCashBackMirrorRows('e');
            $creditEftOnly = sqlEftPaymentIsCredit('e');
            $orderStmt = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                INNER JOIN orders o ON e.order_id = o.id
                WHERE ({$rangeEp}) AND {$excludeCreditEft} AND {$excludeCashBackMirror}{$cashierOrders}
            ");
            bindReportsDatetimeRange($orderStmt, $startDatetime, $endDatetime);
            $orderStmt->execute();
            $orderEft = (float) $orderStmt->fetchColumn();

            $creditStmt = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                INNER JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$rangeEp}) AND {$creditEftOnly}{$cashierCs}
            ");
            bindReportsDatetimeRange($creditStmt, $startDatetime, $endDatetime);
            $creditStmt->execute();
            $creditEft = (float) $creditStmt->fetchColumn();
        }
    } catch (Throwable $e) {
        $orderEft = 0.0;
        $creditEft = 0.0;
    }

    $invoiceEft = 0.0;
    if ($cashierUsername === '') {
        $invoiceEft = sumInvoiceEftPaymentsInRange($db, $startDatetime, $endDatetime, null, null);
    } else {
        $invoiceEft = sumInvoiceEftPaymentsInRange(
            $db,
            $startDatetime,
            $endDatetime,
            $cashierUsername,
            $cashierNumericId ?? ($cashierUserId !== '' ? (int) $cashierUserId : null)
        );
    }

    $total = round($orderEft + $creditEft + $invoiceEft, 2);

    return [
        'order_eft' => round($orderEft, 2),
        'credit_eft' => round($creditEft, 2),
        'invoice_eft' => round($invoiceEft, 2),
        'total' => $total,
    ];
}

/**
 * Gross cash sales for a datetime window (admin/reports.php card components before till deductions).
 */
function computeSalesReportGrossCashSalesInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = '',
    ?int $cashierNumericId = null,
    string $closingTime = '22:00',
    bool $isAfterMidnight = false
): float {
    require_once __DIR__ . '/invoice_transactions_helper.php';
    require_once __DIR__ . '/includes/sales_report_cashier_filter.php';
    eftPaymentsSqlUsesSourceColumn($db);

    $rangeOCreated = reportsDatetimeRangeWhereSql('o.created_at');
    $rangePayment = reportsDatetimeRangeWhereSql('p.payment_date');
    $rangeEPayment = reportsDatetimeRangeWhereSql('e.payment_date');
    $cashierOrders = salesReportCashierSqlSuffix($db, 'o.cashier_id', $cashierUsername, $cashierUserId);
    $cashierCs = salesReportCashierSqlSuffix($db, 'cs.cashier_id', $cashierUsername, $cashierUserId);
    $cashierPay = salesReportCashierSqlSuffix($db, 'p.cashier_id', $cashierUsername, $cashierUserId);

    $orderCashPortionSql = sqlOrderCashPortion('o');
    $cashSalesQuery = $db->prepare("
        SELECT COALESCE(SUM({$orderCashPortionSql}), 0)
        FROM orders o
        WHERE ({$rangeOCreated}){$cashierOrders}
    ");
    bindReportsDatetimeRange($cashSalesQuery, $startDatetime, $endDatetime);
    $cashSalesQuery->execute();
    $cashSalesTotal = (float) $cashSalesQuery->fetchColumn();

    $paidCreditQuery = $db->prepare("
        SELECT COALESCE(SUM(p.amount), 0)
        FROM payments p
        JOIN credit_sales cs ON p.sale_id = cs.id
        WHERE ({$rangePayment}) AND cs.payment_status IN ('paid', 'partial', 'eft', 'paid_mixed'){$cashierCs}{$cashierPay}
    ");
    bindReportsDatetimeRange($paidCreditQuery, $startDatetime, $endDatetime);
    $paidCreditQuery->execute();
    $paidCreditAmount = (float) $paidCreditQuery->fetchColumn();

    if ($cashierUsername === '') {
        $invoiceCashPayments = sumInvoiceCashPaymentsInRange($db, $startDatetime, $endDatetime, null, null);
    } else {
        $invoiceCashPayments = sumInvoiceCashPaymentsInRange(
            $db,
            $startDatetime,
            $endDatetime,
            $cashierUsername,
            $cashierNumericId ?? ($cashierUserId !== '' ? (int) $cashierUserId : null)
        );
    }

    $cashInRevenueTotal = sumCashInRevenueReportTotalInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $cashierUsername,
        $cashierUserId
    );

    $tipTotals = sumDailyReportTipTotalsInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $closingTime,
        $isAfterMidnight,
        $cashierUsername,
        $cashierUserId
    );
    $tipCashTotal = (float) ($tipTotals['cash'] ?? 0);

    $eftCreditSalesTotal = 0.0;
    try {
        $eftTableExists = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='eft_payments'")->fetchColumn();
        if ($eftTableExists) {
            ensureEftPaymentsSourceSchema($db);
            $creditEftOnly = sqlEftPaymentIsCredit('e');
            $eftCreditSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(e.amount), 0)
                FROM eft_payments e
                JOIN credit_sales cs ON e.order_id = cs.id
                WHERE ({$rangeEPayment}) AND {$creditEftOnly}{$cashierCs}
            ");
            bindReportsDatetimeRange($eftCreditSalesQuery, $startDatetime, $endDatetime);
            $eftCreditSalesQuery->execute();
            $eftCreditSalesTotal = (float) $eftCreditSalesQuery->fetchColumn();
        }
    } catch (Throwable $e) {
        $eftCreditSalesTotal = 0.0;
    }

    return round(
        $cashSalesTotal
        + $paidCreditAmount
        + $invoiceCashPayments
        + $cashInRevenueTotal
        + $tipCashTotal
        - $eftCreditSalesTotal,
        2
    );
}

/** Cash Sales summary card for a datetime window (admin/reports.php formula). */
function computeDailyReportCashSalesDisplayInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = '',
    ?int $cashierNumericId = null,
    ?string $infoDbPath = null
): float {
    $infoDbPath = $infoDbPath ?? __DIR__ . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);

    $gross = computeSalesReportGrossCashSalesInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $cashierUsername,
        $cashierUserId,
        $cashierNumericId,
        $bd['closing_time'],
        (bool) $bd['is_after_midnight']
    );
    $deductions = sumCashTillDeductionsReportTotalInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $cashierUsername,
        $cashierUserId
    );

    return round($gross - $deductions, 2);
}

/** EFT Payments summary card for a datetime window (admin/reports.php formula). */
function computeDailyReportEftPaymentsDisplayInDatetimeRange(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    string $cashierUsername = '',
    string $cashierUserId = '',
    ?int $cashierNumericId = null,
    ?string $infoDbPath = null
): float {
    $infoDbPath = $infoDbPath ?? __DIR__ . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);

    $eft = computeEftSalesInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $cashierUsername,
        $cashierUserId,
        $cashierNumericId
    );
    $tipTotals = sumDailyReportTipTotalsInDatetimeRange(
        $db,
        $startDatetime,
        $endDatetime,
        $bd['closing_time'],
        (bool) $bd['is_after_midnight'],
        $cashierUsername,
        $cashierUserId
    );

    return round((float) ($eft['total'] ?? 0) + (float) ($tipTotals['eft'] ?? 0), 2);
}
