<?php
declare(strict_types=1);

if (!function_exists('parseReportDateTime')) {
    function parseReportDateTime($input, $isEnd = false)
    {
        $input = trim(str_replace('T', ' ', urldecode((string) $input)));
        if ($input === '') {
            return date('Y-m-d') . ($isEnd ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $input)) {
            return $input . ($isEnd ? ' 23:59:59' : ' 00:00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $input)) {
            return $input . ($isEnd ? ':59' : ':00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $input)) {
            return $input;
        }

        return date('Y-m-d') . ($isEnd ? ' 23:59:59' : ' 00:00:00');
    }
}

if (!function_exists('getDateTimeWhereClause')) {
    function getDateTimeWhereClause($dateField, $startDateTime, $endDateTime)
    {
        if (empty($startDateTime) || empty($endDateTime)) {
            return '1=1';
        }

        $startDay = substr($startDateTime, 0, 10);
        $endDay = substr($endDateTime, 0, 10);
        // Overnight business hours on one calendar day (e.g. 16:00 → 05:00): end is next morning.
        if ($startDay === $endDay && strcmp($endDateTime, $startDateTime) <= 0) {
            $endDateTime = date('Y-m-d H:i:s', strtotime($endDateTime . ' +1 day'));
        }

        return "$dateField >= '$startDateTime' AND $dateField <= '$endDateTime'";
    }
}

if (!function_exists('voidTransactionTabHistorySources')) {
    /** @return list<string> */
    function voidTransactionTabHistorySources(): array
    {
        return ['deleted_tab', 'deleted_tab_item', 'voided_tab', 'voided_tab_item'];
    }
}

if (!function_exists('voidTransactionsSqlTabHistoryOnly')) {
    function voidTransactionsSqlTabHistoryOnly(): string
    {
        $sources = voidTransactionTabHistorySources();
        $quoted = array_map(
            static fn (string $s): string => "'" . str_replace("'", "''", $s) . "'",
            $sources
        );

        return '(COALESCE(void_source, \'void\') IN (' . implode(', ', $quoted) . ') OR tab_id IS NOT NULL)';
    }
}

if (!function_exists('voidTransactionsSqlExcludeTabHistory')) {
    function voidTransactionsSqlExcludeTabHistory(): string
    {
        return '(' . voidTransactionsSqlTabHistoryOnly() . ') = 0';
    }
}

if (!function_exists('voidTransactionsSqlCheckoutCancellationOnly')) {
    /** Checkout cancel / reverse from change screen (audit trail, not POS voids). */
    function voidTransactionsSqlCheckoutCancellationOnly(): string
    {
        return "COALESCE(void_source, 'void') IN ('reversed', 'cancelled')";
    }
}

if (!function_exists('voidTransactionsSqlReversedOnly')) {
    function voidTransactionsSqlReversedOnly(): string
    {
        return voidTransactionsSqlCheckoutCancellationOnly();
    }
}

if (!function_exists('voidTransactionsSqlExcludeReversed')) {
    function voidTransactionsSqlExcludeReversed(): string
    {
        return "COALESCE(void_source, 'void') NOT IN ('reversed', 'cancelled')";
    }
}

/** POS voids report / cash-up void totals (excludes tabs history and checkout reversals). */
if (!function_exists('voidTransactionsSqlPosVoidsReportScope')) {
    function voidTransactionsSqlPosVoidsReportScope(): string
    {
        return voidTransactionsSqlExcludeTabHistory() . ' AND ' . voidTransactionsSqlExcludeReversed();
    }
}

if (!function_exists('fetchVoidTransactionsForReport')) {
    /**
     * Load void_transactions for a report using business-day boundaries (matches cash-up / daily report).
     *
     * @param 'voids'|'reversed'|'tabs_history'|'all' $scope voids = POS voids (not tabs/reversals); reversed = checkout reversals; tabs_history = tab voids/deletes; all = no filter
     * @return list<array<string, mixed>>
     */
    function fetchVoidTransactionsForReport(
        PDO $db,
        string $startDate,
        string $endDate,
        string $closingTime,
        bool $isOvernightClosing,
        string $scope = 'voids'
    ): array {
        require_once __DIR__ . '/../business_day_helper.php';
        $closingTime = bdEscapeSqlTime($closingTime);
        $isOvernightClosing = $isOvernightClosing || bdIsOvernightClosing($closingTime);

        $scopeFilter = '';
        if ($scope === 'voids') {
            $scopeFilter = ' AND ' . voidTransactionsSqlPosVoidsReportScope();
        } elseif ($scope === 'reversed') {
            $scopeFilter = ' AND ' . voidTransactionsSqlExcludeTabHistory() . ' AND ' . voidTransactionsSqlReversedOnly();
        } elseif ($scope === 'tabs_history') {
            $scopeFilter = ' AND ' . voidTransactionsSqlTabHistoryOnly();
        }

        if ($startDate === $endDate) {
            $nextBusinessDay = date('Y-m-d', strtotime($startDate . ' +1 day'));
            $bdWhereVoided = bdSingleDayWhereSql(
                'voided_at',
                ':voidDay',
                ':voidNextDay',
                $closingTime,
                $isOvernightClosing
            );
            $stmt = $db->prepare("
                SELECT * FROM void_transactions
                WHERE ($bdWhereVoided)$scopeFilter
                ORDER BY voided_at DESC
            ");
            $stmt->execute([':voidDay' => $startDate, ':voidNextDay' => $nextBusinessDay]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $bdWhereVoided = bdDateRangeWhereSql(
            'voided_at',
            $startDate,
            $endDate,
            $closingTime,
            $isOvernightClosing
        );
        $stmt = $db->query("
            SELECT * FROM void_transactions
            WHERE ($bdWhereVoided)$scopeFilter
            ORDER BY voided_at DESC
        ");

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('formatReportDateRange')) {
    function formatReportDateRange($startDateTime, $endDateTime)
    {
        $startTs = strtotime($startDateTime);
        $endTs = strtotime($endDateTime);
        $startDay = date('Y-m-d', $startTs);
        $endDay = date('Y-m-d', $endTs);

        if ($startDateTime === $endDateTime) {
            return date('F j, Y g:i A', $startTs);
        }
        if ($startDay === $endDay) {
            return date('F j, Y', $startTs) . ' ' . date('g:i A', $startTs) . ' - ' . date('g:i A', $endTs);
        }

        return date('M j, Y g:i A', $startTs) . ' - ' . date('M j, Y g:i A', $endTs);
    }
}
