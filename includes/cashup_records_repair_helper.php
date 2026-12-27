<?php
/**
 * Recompute cash-up expected cash & EFT from admin/reports.php card formulas.
 */
declare(strict_types=1);

require_once __DIR__ . '/../business_day_helper.php';
require_once __DIR__ . '/../cash_transactions_totals_helper.php';
require_once __DIR__ . '/../ensure_eft_payments_source_schema.php';
require_once __DIR__ . '/cashup_business_day_helper.php';

/**
 * @return array<string, mixed>
 */
function cashupRecordDecodeSnapshot(array $record): array
{
    $rawNotes = trim((string) ($record['notes'] ?? ''));
    if ($rawNotes === '') {
        return [];
    }
    $decoded = json_decode($rawNotes, true);
    if (!is_array($decoded) || empty($decoded['receipt_snapshot']) || !is_array($decoded['receipt_snapshot'])) {
        return [];
    }

    return $decoded['receipt_snapshot'];
}

function cashupRecordPeriodLabelForRepair(array $record, array $snapshot = []): string
{
    if ($snapshot !== []) {
        foreach (['date_range', 'range_label'] as $key) {
            $v = trim((string) ($snapshot[$key] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        $startDate = trim((string) ($snapshot['start_date'] ?? ''));
        $endDate = trim((string) ($snapshot['end_date'] ?? ''));
        $startTime = trim((string) ($snapshot['start_time'] ?? '00:00'));
        $endTime = trim((string) ($snapshot['end_time'] ?? '23:59'));
        if ($startDate !== '' && $endDate !== '') {
            return $startDate . ' ' . substr($startTime, 0, 5) . ' — ' . $endDate . ' ' . substr($endTime, 0, 5);
        }
    }

    return substr(trim((string) ($record['cashup_date'] ?? '')), 0, 10);
}

/**
 * @return array{start: string, end: string}|null
 */
function cashupRepairRecordDatetimeWindow(array $record, array $snapshot = []): ?array
{
    require_once __DIR__ . '/cashup_receipt_amounts.php';
    $label = cashupRecordPeriodLabelForRepair($record, $snapshot);

    return cashupRecordDatetimeWindow($record, $label);
}

/**
 * @return list<string>
 */
function cashupRepairInferBusinessDates(
    PDO $db,
    string $startDatetime,
    string $endDatetime,
    ?string $infoDbPath = null
): array {
    $infoDbPath = $infoDbPath ?? dirname(__DIR__) . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);
    $closingTime = $bd['closing_time'];
    $isOvernight = (bool) $bd['is_after_midnight'];
    $openingTime = $bd['opening_time'] ?? null;

    [$startDate, $startTime] = array_pad(explode(' ', trim($startDatetime), 2), 2, '00:00:00');
    [$endDate, $endTime] = array_pad(explode(' ', trim($endDatetime), 2), 2, '23:59:59');
    $startTime = substr(trim($startTime), 0, 5);
    $endTime = substr(trim($endTime), 0, 5);

    $single = bdCashupBusinessDateForMatchingRange(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );
    $fromUi = bdCashupBusinessDatesFromUiWindow(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $closingTime,
        $isOvernight,
        $openingTime
    );
    if ($fromUi !== []) {
        return $fromUi;
    }

    if ($single !== null) {
        return [$single];
    }

    return [];
}

/**
 * Recompute expected amounts for one row (does not write DB).
 *
 * @return array{
 *   cash_sales_expected: float,
 *   card_sales_expected: float,
 *   business_dates: list<string>
 * }|null
 */
function cashupRepairRecordExpectedAmounts(PDO $db, array $record, ?string $infoDbPath = null): ?array
{
    $infoDbPath = $infoDbPath ?? dirname(__DIR__) . '/info.db';
    $snapshot = cashupRecordDecodeSnapshot($record);
    $window = cashupRepairRecordDatetimeWindow($record, $snapshot);
    if ($window === null) {
        return null;
    }

    $cashierId = (string) ($record['cashier_id'] ?? 'all');
    $cashierName = (string) ($record['cashier_name'] ?? '');
    $numericId = null;
    if (!function_exists('cashupLookupCashierNumericId')) {
        require_once __DIR__ . '/cashup_receipt_amounts.php';
    }
    $numericId = cashupLookupCashierNumericId($cashierId);

    $reportBusinessDates = [];
    if (!empty($snapshot['report_business_dates']) && is_array($snapshot['report_business_dates'])) {
        foreach ($snapshot['report_business_dates'] as $d) {
            $d = trim((string) $d);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $reportBusinessDates[] = $d;
            }
        }
    }
    if (array_key_exists('is_individual_cashout', $snapshot)) {
        $isStoreWide = empty($snapshot['is_individual_cashout']);
    } else {
        $isStoreWide = empty($record['is_individual_cashout']) || (int) $record['is_individual_cashout'] !== 1;
        $cid = strtolower(trim((string) ($record['cashier_id'] ?? 'all')));
        $isStoreWide = $isStoreWide && ($cid === '' || $cid === 'all');
    }

    if ($reportBusinessDates === [] && $isStoreWide) {
        $reportBusinessDates = cashupRepairInferBusinessDates($db, $window['start'], $window['end'], $infoDbPath);
    }

    $businessDate = substr(trim((string) ($record['cashup_date'] ?? '')), 0, 10);
    if (!$isStoreWide && preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) {
        $bd = bdLoadBusinessHoursContext($infoDbPath);
        $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
        $cashUser = $cashierName !== '' ? $cashierName : $cashierId;
        $cashierUserIdStr = $numericId !== null ? (string) $numericId : '';
        $cashSalesExpected = computeDailyReportCashSalesDisplayForCashier(
            $db,
            $businessDate,
            $nextDay,
            $bd['closing_time'],
            (bool) $bd['is_after_midnight'],
            $cashUser,
            $cashierUserIdStr
        );
        $cardSalesExpected = computeDailyReportEftPaymentsDisplayForCashier(
            $db,
            $businessDate,
            $nextDay,
            $bd['closing_time'],
            (bool) $bd['is_after_midnight'],
            $cashUser,
            $cashierUserIdStr
        );

        return [
            'cash_sales_expected' => round($cashSalesExpected, 2),
            'card_sales_expected' => round($cardSalesExpected, 2),
            'business_dates' => [$businessDate],
        ];
    }

    $cashSalesExpected = 0.0;
    $cardSalesExpected = 0.0;
    $totalEft = 0.0;
    cashupApplyDailyReportExpectedAmounts(
        $db,
        $window['start'],
        $window['end'],
        $cashierId,
        $numericId,
        $cashierName,
        $cashSalesExpected,
        $cardSalesExpected,
        $totalEft,
        $infoDbPath,
        $reportBusinessDates,
        true,
        $reportBusinessDates[0] ?? null
    );

    return [
        'cash_sales_expected' => round($cashSalesExpected, 2),
        'card_sales_expected' => round($cardSalesExpected, 2),
        'business_dates' => $reportBusinessDates,
    ];
}

/**
 * @return array{updated: int, skipped: int, unchanged: int, errors: list<string>, rows: list<array<string, mixed>>}
 */
function cashupRecordsBatchRepairExpectedAmounts(
    PDO $db,
    bool $applyChanges = false,
    ?int $onlyId = null
): array {
    ensureEftPaymentsSourceSchema($db);
    eftPaymentsSqlUsesSourceColumn($db);

    $summary = [
        'updated' => 0,
        'skipped' => 0,
        'unchanged' => 0,
        'errors' => [],
        'rows' => [],
    ];

    if ($onlyId !== null && $onlyId > 0) {
        $stmt = $db->prepare('SELECT * FROM cashup_records WHERE id = :id LIMIT 1');
        $stmt->bindValue(':id', $onlyId, PDO::PARAM_INT);
        $stmt->execute();
        $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $records = $db->query('SELECT * FROM cashup_records ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
    }

    $updateStmt = $db->prepare('
        UPDATE cashup_records SET
            cash_sales_expected = :cash_sales_expected,
            card_sales_expected = :card_sales_expected,
            over_short = :over_short,
            eft_over_short = :eft_over_short,
            notes = :notes
        WHERE id = :id
    ');

    foreach ($records as $record) {
        $id = (int) ($record['id'] ?? 0);
        if ($id <= 0) {
            $summary['skipped']++;
            continue;
        }

        try {
            $recomputed = cashupRepairRecordExpectedAmounts($db, $record);
        } catch (Throwable $e) {
            $summary['errors'][] = 'ID ' . $id . ': ' . $e->getMessage();
            $summary['skipped']++;
            continue;
        }

        if ($recomputed === null) {
            $summary['skipped']++;
            $summary['rows'][] = [
                'id' => $id,
                'status' => 'skipped',
                'reason' => 'Could not resolve period',
            ];
            continue;
        }

        $oldCash = round((float) ($record['cash_sales_expected'] ?? 0), 2);
        $oldEft = round((float) ($record['card_sales_expected'] ?? 0), 2);
        $newCash = $recomputed['cash_sales_expected'];
        $newEft = $recomputed['card_sales_expected'];
        $cashOnHand = (float) ($record['cash_on_hand'] ?? 0);
        $eftOnHand = (float) ($record['eft_on_hand'] ?? 0);
        $newOverShort = round($cashOnHand - $newCash, 2);
        $newEftOverShort = round($eftOnHand - $newEft, 2);

        $changed = abs($oldCash - $newCash) > 0.009 || abs($oldEft - $newEft) > 0.009;
        $rowInfo = [
            'id' => $id,
            'status' => $changed ? ($applyChanges ? 'updated' : 'would_update') : 'unchanged',
            'old_cash' => $oldCash,
            'new_cash' => $newCash,
            'old_eft' => $oldEft,
            'new_eft' => $newEft,
            'business_dates' => $recomputed['business_dates'],
        ];
        $summary['rows'][] = $rowInfo;

        if (!$changed) {
            $summary['unchanged']++;
            continue;
        }

        if (!$applyChanges) {
            $summary['updated']++;
            continue;
        }

        $notes = (string) ($record['notes'] ?? '');
        $decoded = $notes !== '' ? json_decode($notes, true) : null;
        if (is_array($decoded) && isset($decoded['receipt_snapshot']) && is_array($decoded['receipt_snapshot'])) {
            $decoded['receipt_snapshot']['cash_sales_expected'] = $newCash;
            $decoded['receipt_snapshot']['card_sales_expected'] = $newEft;
            $decoded['receipt_snapshot']['cash_in_till'] = $newCash;
            $notes = json_encode($decoded, JSON_UNESCAPED_UNICODE);
        }

        $updateStmt->execute([
            ':cash_sales_expected' => $newCash,
            ':card_sales_expected' => $newEft,
            ':over_short' => $newOverShort,
            ':eft_over_short' => $newEftOverShort,
            ':notes' => $notes,
            ':id' => $id,
        ]);
        $summary['updated']++;
    }

    return $summary;
}