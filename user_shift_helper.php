<?php

require_once __DIR__ . '/business_day_helper.php';

function resolveCashierUserId(PDO $userDb, string $username): ?string
{
    try {
        $stmt = $userDb->prepare("SELECT id FROM users WHERE LOWER(username) = LOWER(:username) LIMIT 1");
        $stmt->execute([':username' => $username]);
        $id = $stmt->fetchColumn();
        return $id !== false ? (string) $id : null;
    } catch (PDOException $e) {
        return null;
    }
}

function cashierMatchesSql(string $column, bool $hasUserId): string
{
    if ($hasUserId) {
        return "(LOWER(CAST($column AS TEXT)) = LOWER(:username) OR CAST($column AS TEXT) = :user_id)";
    }
    return "LOWER(CAST($column AS TEXT)) = LOWER(:username)";
}

function getSalesTimestampTables(PDO $db): array
{
    $tables = [];
    foreach (['orders', 'credit_sales', 'medical_aid_sales'] as $table) {
        $check = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name=" . $db->quote($table));
        if ($check && $check->fetchColumn()) {
            $tables[] = $table;
        }
    }
    return $tables;
}

function queryAllStaffSaleTimestampRange(
    PDO $db,
    array $tables,
    string $startDate,
    string $endDate,
    string $closingTime,
    bool $isAfterMidnight,
    string $aggregate
): ?string {
    if (empty($tables) || empty($startDate) || empty($endDate)) {
        return null;
    }

    $whereRange = bdDateRangeWhereSql('created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
    $parts = [];
    foreach ($tables as $table) {
        $parts[] = "SELECT created_at AS ts FROM $table WHERE ($whereRange)";
    }

    $fn = strtoupper($aggregate) === 'MAX' ? 'MAX' : 'MIN';
    $sql = "SELECT $fn(ts) FROM (" . implode(' UNION ALL ', $parts) . ")";

    $stmt = $db->prepare($sql);
    $stmt->execute();
    $value = $stmt->fetchColumn();
    return $value !== false && $value !== null && $value !== '' ? (string) $value : null;
}

/**
 * Actual calendar date + clock time for a sale timestamp (for cash-up UI fields).
 *
 * @return array{date: string, time: string}|null
 */
function shiftSaleTimestampToUiParts(?string $timestamp): ?array
{
    if ($timestamp === null || $timestamp === '') {
        return null;
    }
    try {
        $dt = new DateTime($timestamp);
        return [
            'date' => $dt->format('Y-m-d'),
            'time' => $dt->format('H:i'),
        ];
    } catch (Exception $e) {
        return null;
    }
}

function shiftApplySaleTimestampToResult(array &$result, string $keyPrefix, ?string $timestamp): void
{
    $parts = shiftSaleTimestampToUiParts($timestamp);
    if ($parts === null) {
        return;
    }
    $result[$keyPrefix . '_time'] = $parts['time'];
    $result[$keyPrefix . '_date'] = $parts['date'];
    $result['has_shift_data'] = true;
}

function queryCashierSaleTimestampRange(
    PDO $db,
    array $tables,
    string $cashierUsername,
    ?string $userId,
    string $startDate,
    string $endDate,
    string $closingTime,
    bool $isAfterMidnight,
    string $aggregate
): ?string {
    if (empty($tables) || empty($startDate) || empty($endDate)) {
        return null;
    }

    $hasUserId = $userId !== null && $userId !== '';
    $whereRange = bdDateRangeWhereSql('created_at', $startDate, $endDate, $closingTime, $isAfterMidnight);
    $parts = [];
    foreach ($tables as $table) {
        $match = cashierMatchesSql('cashier_id', $hasUserId);
        $parts[] = "SELECT created_at AS ts FROM $table WHERE $match AND ($whereRange)";
    }

    $fn = strtoupper($aggregate) === 'MAX' ? 'MAX' : 'MIN';
    $sql = "SELECT $fn(ts) FROM (" . implode(' UNION ALL ', $parts) . ")";

    $params = [':username' => $cashierUsername];
    if ($hasUserId) {
        $params[':user_id'] = $userId;
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    return $value !== false && $value !== null && $value !== '' ? (string) $value : null;
}

function getAllStaffShiftTimesForDate(
    PDO $db,
    string $startDate,
    ?string $endDate = null,
    ?string $closingTime = null,
    ?bool $isAfterMidnight = null
): array {
    if (empty($startDate)) {
        return ['start_time' => null, 'end_time' => null, 'has_shift_data' => false];
    }

    if (empty($endDate)) {
        $endDate = $startDate;
    }

    $bdCtx = bdLoadBusinessHoursContext();
    $closingTime = $closingTime ?? $bdCtx['closing_time'];
    $isAfterMidnight = $isAfterMidnight ?? $bdCtx['is_after_midnight'];

    try {
        $tables = getSalesTimestampTables($db);
        if (empty($tables)) {
            return ['start_time' => null, 'end_time' => null, 'has_shift_data' => false];
        }

        $firstSale = queryAllStaffSaleTimestampRange(
            $db,
            $tables,
            $startDate,
            $endDate,
            $closingTime,
            $isAfterMidnight,
            'MIN'
        );
        $lastSale = queryAllStaffSaleTimestampRange(
            $db,
            $tables,
            $startDate,
            $endDate,
            $closingTime,
            $isAfterMidnight,
            'MAX'
        );

        $result = [
            'start_date' => null,
            'start_time' => null,
            'end_date' => null,
            'end_time' => null,
            'has_shift_data' => false,
        ];

        shiftApplySaleTimestampToResult($result, 'start', $firstSale);
        shiftApplySaleTimestampToResult($result, 'end', $lastSale);

        return $result;
    } catch (PDOException $e) {
        error_log('Error fetching all-staff sales times: ' . $e->getMessage());
        return ['start_time' => null, 'end_time' => null, 'has_shift_data' => false];
    }
}

function getAllStaffShiftTimes(PDO $db): array
{
    $bdCtx = bdLoadBusinessHoursContext();
    $businessDate = bdDefaultSelectedDate($bdCtx['closing_time'], $bdCtx['is_after_midnight']);
    $times = getAllStaffShiftTimesForDate(
        $db,
        $businessDate,
        $businessDate,
        $bdCtx['closing_time'],
        $bdCtx['is_after_midnight']
    );

    return [
        'start_date' => $times['start_date'] ?? $businessDate,
        'start_time' => $times['start_time'],
        'end_date' => $times['end_date'] ?? $businessDate,
        'end_time' => $times['end_time'],
        'has_shift_data' => $times['has_shift_data'],
    ];
}

function resolveShiftTimesForCashierRequest(
    PDO $db,
    PDO $userDb,
    string $cashierUsername,
    string $startDate = '',
    string $endDate = ''
): array {
    if (strtolower(trim($cashierUsername)) === 'all') {
        if ($startDate !== '') {
            return getAllStaffShiftTimesForDate($db, $startDate, $endDate !== '' ? $endDate : null);
        }
        return getAllStaffShiftTimes($db);
    }

    $userId = resolveCashierUserId($userDb, $cashierUsername);
    if ($startDate !== '') {
        return getCashierShiftTimesForDate($db, $cashierUsername, $startDate, $endDate !== '' ? $endDate : null, $userId);
    }
    return getCashierShiftTimes($db, $cashierUsername, $userId);
}

function getCashierShiftTimesForDate(
    PDO $db,
    string $cashierUsername,
    string $startDate,
    ?string $endDate = null,
    ?string $userId = null,
    ?string $closingTime = null,
    ?bool $isAfterMidnight = null
): array {
    if (empty($cashierUsername) || empty($startDate)) {
        return ['start_time' => null, 'end_time' => null, 'has_shift_data' => false];
    }

    if (empty($endDate)) {
        $endDate = $startDate;
    }

    $bdCtx = bdLoadBusinessHoursContext();
    $closingTime = $closingTime ?? $bdCtx['closing_time'];
    $isAfterMidnight = $isAfterMidnight ?? $bdCtx['is_after_midnight'];

    try {
        $tables = getSalesTimestampTables($db);
        if (empty($tables)) {
            return ['start_time' => null, 'end_time' => null, 'has_shift_data' => false];
        }

        $firstSale = queryCashierSaleTimestampRange(
            $db,
            $tables,
            $cashierUsername,
            $userId,
            $startDate,
            $endDate,
            $closingTime,
            $isAfterMidnight,
            'MIN'
        );
        $lastSale = queryCashierSaleTimestampRange(
            $db,
            $tables,
            $cashierUsername,
            $userId,
            $startDate,
            $endDate,
            $closingTime,
            $isAfterMidnight,
            'MAX'
        );

        $result = [
            'start_date' => null,
            'start_time' => null,
            'end_date' => null,
            'end_time' => null,
            'has_shift_data' => false,
        ];

        shiftApplySaleTimestampToResult($result, 'start', $firstSale);
        shiftApplySaleTimestampToResult($result, 'end', $lastSale);

        return $result;
    } catch (PDOException $e) {
        error_log("Error fetching cashier sales times: " . $e->getMessage());
        return [
            'start_date' => null,
            'start_time' => null,
            'end_date' => null,
            'end_time' => null,
            'has_shift_data' => false,
        ];
    }
}

function getCashierShiftTimes(PDO $db, string $cashierUsername, ?string $userId = null): array
{
    if (empty($cashierUsername)) {
        return [
            'start_date' => null,
            'start_time' => null,
            'end_date' => null,
            'end_time' => null,
            'has_shift_data' => false,
        ];
    }

    $bdCtx = bdLoadBusinessHoursContext();
    $businessDate = bdDefaultSelectedDate($bdCtx['closing_time'], $bdCtx['is_after_midnight']);
    $times = getCashierShiftTimesForDate(
        $db,
        $cashierUsername,
        $businessDate,
        $businessDate,
        $userId,
        $bdCtx['closing_time'],
        $bdCtx['is_after_midnight']
    );

    return [
        'start_date' => $times['start_date'] ?? $businessDate,
        'start_time' => $times['start_time'],
        'end_date' => $times['end_date'] ?? $businessDate,
        'end_time' => $times['end_time'],
        'has_shift_data' => $times['has_shift_data'],
    ];
}
