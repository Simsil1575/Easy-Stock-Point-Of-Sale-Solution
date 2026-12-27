<?php
declare(strict_types=1);

/**
 * Period end (date + time) stored on a cashup_records row.
 *
 * @return array{end_date: string, end_time: string}|null
 */
function cashupParseRecordPeriodEnd(array $record): ?array
{
    $rawNotes = trim((string) ($record['notes'] ?? ''));
    if ($rawNotes !== '') {
        $decoded = json_decode($rawNotes, true);
        if (is_array($decoded) && !empty($decoded['receipt_snapshot']) && is_array($decoded['receipt_snapshot'])) {
            $snap = $decoded['receipt_snapshot'];
            $endDate = trim((string) ($snap['end_date'] ?? ''));
            $endTime = trim((string) ($snap['end_time'] ?? ''));
            if ($endDate !== '' && $endTime !== '') {
                $time = cashupNormalizeHiTime($endTime);
                if ($time !== null) {
                    return ['end_date' => $endDate, 'end_time' => $time];
                }
            }
        }
    }

    $createdAt = trim((string) ($record['created_at'] ?? ''));
    if ($createdAt !== '') {
        try {
            $dt = new DateTime($createdAt);
            return [
                'end_date' => $dt->format('Y-m-d'),
                'end_time' => $dt->format('H:i'),
            ];
        } catch (Exception $e) {
            return null;
        }
    }

    return null;
}

function cashupNormalizeHiTime(string $time): ?string
{
    $time = trim($time);
    if ($time === '') {
        return null;
    }
    if (preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
        $h = (int) $m[1];
        $i = (int) $m[2];
        if ($h >= 0 && $h <= 23 && $i >= 0 && $i <= 59) {
            return sprintf('%02d:%02d', $h, $i);
        }
    }
    return null;
}

/**
 * Most recent saved cash-up period end for the given cashier filter (cashier_id column, usually username or "all").
 *
 * @return array{end_date: ?string, end_time: ?string, has_data: bool}
 */
function getLastCashupPeriodEndForCashier(PDO $db, string $cashierId): array
{
    $empty = ['end_date' => null, 'end_time' => null, 'has_data' => false];
    $cashierId = trim($cashierId);
    if ($cashierId === '') {
        $cashierId = 'all';
    }

    try {
        $db->query('SELECT 1 FROM cashup_records LIMIT 1');
    } catch (PDOException $e) {
        return $empty;
    }

    try {
        $stmt = $db->prepare(
            'SELECT * FROM cashup_records WHERE cashier_id = :cid ORDER BY datetime(created_at) DESC LIMIT 100'
        );
        $stmt->execute([':cid' => $cashierId]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $end = cashupParseRecordPeriodEnd($row);
            if ($end !== null) {
                return [
                    'end_date' => $end['end_date'],
                    'end_time' => $end['end_time'],
                    'has_data' => true,
                ];
            }
        }
    } catch (PDOException $e) {
        error_log('getLastCashupPeriodEndForCashier: ' . $e->getMessage());
    }

    return $empty;
}
