<?php

if (!function_exists('salesReportResolveCashierContext')) {
    function salesReportResolveCashierContext(PDO $userDb, string $cashierId): array
    {
        if ($cashierId === '') {
            return ['username' => '', 'user_id' => ''];
        }

        $stmt = $userDb->prepare('SELECT id, username FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$cashierId]);

        return [
            'username' => $cashierId,
            'user_id' => (string) ($stmt->fetchColumn() ?: ''),
        ];
    }
}

if (!function_exists('salesReportAppendCashierSql')) {
    function salesReportAppendCashierSql(
        PDO $db,
        string $whereClause,
        string $cashierColumn,
        string $cashierUsername,
        string $cashierUserId
    ): string {
        if ($cashierUsername === '') {
            return $whereClause;
        }

        $quotedUser = $db->quote($cashierUsername);
        if ($cashierUserId !== '') {
            $quotedId = $db->quote($cashierUserId);
            return "$whereClause AND ($cashierColumn = $quotedUser OR CAST($cashierColumn AS TEXT) = $quotedId)";
        }

        return "$whereClause AND $cashierColumn = $quotedUser";
    }
}

if (!function_exists('salesReportCashierSqlSuffix')) {
    /** SQL fragment ` AND (...)` matching a cashier username/id, or empty when unfiltered. */
    function salesReportCashierSqlSuffix(
        PDO $db,
        string $cashierColumn,
        string $cashierUsername,
        string $cashierUserId
    ): string {
        if ($cashierUsername === '') {
            return '';
        }

        $clause = salesReportAppendCashierSql($db, '1=1', $cashierColumn, $cashierUsername, $cashierUserId);
        $clause = preg_replace('/^1=1 AND /', '', $clause) ?: '1=1';
        if ($clause === '1=1') {
            return '';
        }

        return ' AND (' . $clause . ')';
    }
}

if (!function_exists('salesReportCashierRowMatches')) {
    function salesReportCashierRowMatches(
        string $rowCashierValue,
        string $cashierUsername,
        string $cashierUserId
    ): bool {
        if ($cashierUsername === '') {
            return true;
        }
        if ($rowCashierValue === $cashierUsername) {
            return true;
        }

        return $cashierUserId !== '' && $rowCashierValue === $cashierUserId;
    }
}
