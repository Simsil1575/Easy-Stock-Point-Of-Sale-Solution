<?php
/**
 * Business-day SQL helpers.
 *
 * Overnight closing (e.g. 03:00): one labeled business day D is opening on D (e.g. 08:00)
 * through just before closing on D+1 (e.g. 02:59). Early-morning sales before closing belong to D, not D+1.
 * When opening is a morning time (before noon), sales from closing until opening on calendar D
 * (e.g. 02:00–08:00) also belong to business day D — same window as cash-up bdCashupDatetimeRangeForDate().
 *
 * Daytime closing (e.g. 22:00): business day is the calendar date (00:00–23:59).
 *
 * Opening/closing times are read from business_info via bdLoadBusinessHoursContext().
 */
declare(strict_types=1);

require_once __DIR__ . '/trusted_time_helper.php';

/** Calendar "today" / "now" using NTP-corrected clock (not Windows system time). */
function bdTodayYmd(): string
{
    return app_date('Y-m-d');
}

function bdYesterdayYmd(): string
{
    return app_now()->modify('-1 day')->format('Y-m-d');
}

function bdTomorrowYmd(): string
{
    return app_now()->modify('+1 day')->format('Y-m-d');
}

function bdCurrentHi(): string
{
    return app_date('H:i');
}

function bdEscapeSqlTime(string $time): string
{
    $time = trim($time);
    if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time)) {
        [$hour, $minute] = array_map('intval', explode(':', $time, 2));

        return sprintf('%02d:%02d', max(0, min(23, $hour)), max(0, min(59, $minute)));
    }

    return '00:00';
}

/** opening_time / closing_time from business_info for HTML &lt;input type="time"&gt; */
function bdTimeForHtmlInput(?string $time, string $fallback = '08:00'): string
{
    if ($time === null || trim($time) === '') {
        return bdEscapeSqlTime($fallback);
    }

    return bdEscapeSqlTime($time);
}

function bdIsOvernightClosing(string $closingTime): bool
{
    return (int) substr(bdEscapeSqlTime($closingTime), 0, 2) < 12;
}

/**
 * After overnight close, sales before the store opens (e.g. 02:00–08:00) belong to today's business date.
 * Only when opening is a morning time (before noon) and closing is earlier than opening on the clock.
 */
function bdOvernightMorningRolloverApplies(string $closingTime, ?string $openingTime = null): bool
{
    $closingTime = bdEscapeSqlTime($closingTime);
    $openingTime = bdResolveOpeningTimeForOvernight($closingTime, $openingTime);
    $openHour = (int) substr($openingTime, 0, 2);

    return $openHour < 12 && $closingTime < $openingTime;
}

/** Opening time for overnight business-day SQL (from settings when omitted). */
function bdResolveOpeningTimeForOvernight(string $closingTime, ?string $openingTime = null): string
{
    if ($openingTime !== null && trim($openingTime) !== '') {
        return bdEscapeSqlTime($openingTime);
    }

    return bdEscapeSqlTime(bdLoadBusinessHoursContext()['opening_time']);
}

function bdBusinessDateCaseSql(
    string $dateField,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): string {
    $closingTime = bdEscapeSqlTime($closingTime);

    if (!$isOvernightClosing) {
        return "date($dateField)";
    }

    $openingTime = bdResolveOpeningTimeForOvernight($closingTime, $openingTime);
    $morningRollover = bdOvernightMorningRolloverApplies($closingTime, $openingTime);
    $morningRolloverCase = $morningRollover
        ? "        WHEN strftime('%H:%M', $dateField) >= '$closingTime' AND strftime('%H:%M', $dateField) < '$openingTime'
        THEN date($dateField)
"
        : '';

    return "CASE
        WHEN strftime('%H:%M', $dateField) < '$closingTime'
        THEN date(datetime($dateField, '-1 day'))
        WHEN strftime('%H:%M', $dateField) >= '$openingTime'
        THEN date($dateField)
{$morningRolloverCase}        ELSE date(datetime($dateField, '-1 day'))
    END";
}

/**
 * Single-day filter for prepared statements. Always references :selectedDate and :nextDay
 * so callers can bind both safely with SQLite PDO.
 */
function bdSingleDayWhereSql(
    string $dateField,
    string $selectedDateParam,
    string $nextDayParam,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): string {
    $closingTime = bdEscapeSqlTime($closingTime);

    if (!$isOvernightClosing) {
        return "(DATE($dateField) = $selectedDateParam AND ($nextDayParam = $nextDayParam OR 1=1))";
    }

    $openingTime = bdResolveOpeningTimeForOvernight($closingTime, $openingTime);
    $morningRollover = bdOvernightMorningRolloverApplies($closingTime, $openingTime);
    $morningRolloverWhere = $morningRollover
        ? " OR
        (DATE($dateField) = $selectedDateParam AND strftime('%H:%M', $dateField) >= '$closingTime' AND strftime('%H:%M', $dateField) < '$openingTime')"
        : '';

    return "(
        (DATE($dateField) = $selectedDateParam AND strftime('%H:%M', $dateField) >= '$openingTime') OR
        (DATE($dateField) = $nextDayParam AND strftime('%H:%M', $dateField) < '$closingTime'){$morningRolloverWhere}
    )";
}

function bdBindSingleDayParams(PDOStatement $stmt, string $selectedDate, string $nextDay): void
{
    $stmt->bindValue(':selectedDate', $selectedDate);
    $stmt->bindValue(':nextDay', $nextDay);
}

function bdBindSelectedDate(PDOStatement $stmt, string $selectedDate): void
{
    $stmt->bindValue(':selectedDate', $selectedDate);
}

function bdDateRangeWhereSql(
    string $dateField,
    string $startDate,
    string $endDate,
    string $closingTime,
    bool $isOvernightClosing
): string {
    if ($startDate === $endDate) {
        $nextDayStr = date('Y-m-d', strtotime($startDate . ' +1 day'));
        return bdSingleDayWhereSql($dateField, "'$startDate'", "'$nextDayStr'", $closingTime, $isOvernightClosing);
    }

    if (!$isOvernightClosing) {
        return "DATE($dateField) BETWEEN '$startDate' AND '$endDate'";
    }

    $whereClauses = [];
    $currentDate = new DateTime($startDate);
    $endDateTime = new DateTime($endDate);

    while ($currentDate <= $endDateTime) {
        $dateStr = $currentDate->format('Y-m-d');
        $nextDayStr = (clone $currentDate)->modify('+1 day')->format('Y-m-d');
        $whereClauses[] = bdSingleDayWhereSql($dateField, "'$dateStr'", "'$nextDayStr'", $closingTime, true);
        $currentDate->modify('+1 day');
    }

    return '(' . implode(') OR (', $whereClauses) . ')';
}

function bdDefaultSelectedDate(string $closingTime, bool $isOvernightClosing, ?string $openingTime = null): string
{
    $today = bdTodayYmd();
    $yesterday = bdYesterdayYmd();
    $currentTime = bdCurrentHi();
    $closingTime = bdEscapeSqlTime($closingTime);

    if (!$isOvernightClosing) {
        return $today;
    }

    $openingTime = bdResolveOpeningTimeForOvernight($closingTime, $openingTime);

    if ($currentTime < $closingTime) {
        return $yesterday;
    }
    if ($currentTime >= $openingTime) {
        return $today;
    }

    if (bdOvernightMorningRolloverApplies($closingTime, $openingTime)) {
        return $today;
    }

    return $yesterday;
}

function bdLoadBusinessHoursContext(?string $infoDbPath = null): array
{
    $openingTime = '08:00';
    $closingTime = '22:00';

    if ($infoDbPath === null) {
        $infoDbPath = __DIR__ . '/info.db';
    }

    try {
        $businessInfoDb = new PDO('sqlite:' . $infoDbPath);
        $row = $businessInfoDb->query('SELECT opening_time, closing_time FROM business_info LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (!empty($row['opening_time'])) {
            $openingTime = bdEscapeSqlTime((string) $row['opening_time']);
        }
        if (!empty($row['closing_time'])) {
            $closingTime = bdEscapeSqlTime((string) $row['closing_time']);
        }
    } catch (PDOException $e) {
        // keep defaults
    }

    $isOvernightClosing = bdIsOvernightClosing($closingTime);

    return [
        'opening_time' => $openingTime,
        'closing_time' => $closingTime,
        'is_overnight_closing' => $isOvernightClosing,
        'is_after_midnight' => $isOvernightClosing,
    ];
}

function bdLoadClosingContext(?string $infoDbPath = null): array
{
    return bdLoadBusinessHoursContext($infoDbPath);
}

/**
 * Common SQL fragments for report pages using :selectedDate / :nextDay binds.
 *
 * @return array<string, string>
 */
function bdReportSqlFragments(string $closingTime, bool $isOvernightClosing, ?string $openingTime = null): array
{
    return [
        'case_created' => bdBusinessDateCaseSql('created_at', $closingTime, $isOvernightClosing, $openingTime),
        'case_payment' => bdBusinessDateCaseSql('payment_date', $closingTime, $isOvernightClosing, $openingTime),
        'case_o_created' => bdBusinessDateCaseSql('o.created_at', $closingTime, $isOvernightClosing, $openingTime),
        'where_created' => bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_payment' => bdSingleDayWhereSql('payment_date', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_o_created' => bdSingleDayWhereSql('o.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_p_payment' => bdSingleDayWhereSql('p.payment_date', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_e_payment' => bdSingleDayWhereSql('e.payment_date', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_cs_created' => bdSingleDayWhereSql('cs.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_t_created' => bdSingleDayWhereSql('t.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_orders_created' => bdSingleDayWhereSql('orders.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
        'where_credit_sales_created' => bdSingleDayWhereSql('credit_sales.created_at', ':selectedDate', ':nextDay', $closingTime, $isOvernightClosing, $openingTime),
    ];
}

/**
 * Datetime window used by cash-up APIs (getRangeWhere) for one labeled business date.
 *
 * @return array{start_datetime: string, end_datetime: string, range_label: string, next_day: string}
 */
function bdCashupDatetimeRangeForDate(
    string $businessDate,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): array {
    $closingTime = bdEscapeSqlTime(substr($closingTime, 0, 5));
    $ctFull = strlen($closingTime) === 5 ? $closingTime . ':00' : $closingTime;
    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));

    if (!$isOvernightClosing) {
        return [
            'start_datetime' => $businessDate . ' 00:00:00',
            'end_datetime' => $businessDate . ' 23:59:59',
            'range_label' => $businessDate . ' (business day)',
            'next_day' => $nextDay,
        ];
    }

    $openingTime = bdResolveOpeningTimeForOvernight($closingTime, $openingTime);
    $openFull = strlen($openingTime) === 5 ? $openingTime . ':00' : $openingTime;
    $closingHm = substr($ctFull, 0, 5);
    $morningRollover = bdOvernightMorningRolloverApplies($closingTime, $openingTime);
    $startFull = $morningRollover ? $ctFull : $openFull;
    $startHm = substr($startFull, 0, 5);

    return [
        'start_datetime' => $businessDate . ' ' . $startFull,
        'end_datetime' => $nextDay . ' ' . $closingHm . ':59',
        'range_label' => $businessDate . ' ' . $startHm . ' — ' . $nextDay . ' ' . $closingHm,
        'next_day' => $nextDay,
    ];
}

/** Dropdown label for cash-up store business day (matches drApplyCashUpStoreBusinessDayRange). */
function bdCashupStoreBusinessDayBracketLabel(
    string $businessDate,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): string {
    $opening = bdTimeForHtmlInput($openingTime, '08:00');
    $closing = bdTimeForHtmlInput($closingTime, '22:00');

    if (!$isOvernightClosing) {
        return sprintf('%s (%s — %s)', $businessDate, $opening, $closing);
    }

    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));

    return sprintf('%s (%s — %s %s)', $businessDate, $opening, $nextDay, $closing);
}

/** Right-column time window for cash-up day picker (matches drApplyCashUpStoreBusinessDayRange). */
function bdCashupStoreBusinessDayTimeRangeLabel(
    string $businessDate,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): string {
    $opening = bdTimeForHtmlInput($openingTime, '08:00');
    $closing = bdTimeForHtmlInput($closingTime, '22:00');

    if (!$isOvernightClosing) {
        return $opening . ' → ' . $closing;
    }

    $nextDay = date('Y-m-d', strtotime($businessDate . ' +1 day'));
    $endCalendar = date('j M', strtotime($nextDay));

    return $opening . ' → ' . $closing . ' · ' . $endCalendar;
}

function bdCashupIsFullCalendarDayRange(string $startDate, string $endDate, string $startTime, string $endTime): bool
{
    return (preg_match('/^00:00(:00)?$/i', trim($startTime)))
        && (preg_match('/^23:59(:59)?$/i', trim($endTime)))
        && (strtotime($startDate) <= strtotime($endDate));
}

function bdCashupIsSingleFullDay(string $startDate, string $endDate, string $startTime, string $endTime): bool
{
    return ($startDate === $endDate) && bdCashupIsFullCalendarDayRange($startDate, $endDate, $startTime, $endTime);
}

function bdCashupNormalizeCashupRangeTimes(string $startTime, string $endTime): array
{
    $startTime = substr(trim($startTime), 0, 5);
    $endTime = substr(trim($endTime), 0, 5);

    return [$startTime, $endTime];
}

function bdCashupRequestDatetimeBounds(
    string $startDate,
    string $startTime,
    string $endDate,
    string $endTime
): array {
    [$startTime, $endTime] = bdCashupNormalizeCashupRangeTimes($startTime, $endTime);

    return [
        'start' => $startDate . ' ' . $startTime . ':00',
        'end' => $endDate . ' ' . $endTime . ':59',
    ];
}

/**
 * Business date label when the request window exactly matches one store business day.
 */
function bdCashupBusinessDateForMatchingRange(
    string $startDate,
    string $startTime,
    string $endDate,
    string $endTime,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): ?string {
    if ($startDate === '' || $endDate === '') {
        return null;
    }

    $bounds = bdCashupRequestDatetimeBounds($startDate, $startTime, $endDate, $endTime);
    $candidates = array_unique([
        $startDate,
        $endDate,
        date('Y-m-d', strtotime($startDate . ' -1 day')),
        date('Y-m-d', strtotime($endDate . ' -1 day')),
        date('Y-m-d', strtotime($startDate . ' +1 day')),
    ]);

    foreach ($candidates as $candidate) {
        $expected = bdCashupDatetimeRangeForDate($candidate, $closingTime, $isOvernightClosing, $openingTime);
        if ($bounds['start'] === $expected['start_datetime'] && $bounds['end'] === $expected['end_datetime']) {
            return $candidate;
        }
    }

    return null;
}

/**
 * Business date labels for a cash-up / reports UI range (opening on start date → close on following day(s)).
 *
 * @return list<string>
 */
function bdCashupBusinessDatesFromUiWindow(
    string $startDate,
    string $startTime,
    string $endDate,
    string $endTime,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): array {
    if ($startDate === '' || $endDate === '') {
        return [];
    }

    [$startTime, $endTime] = bdCashupNormalizeCashupRangeTimes($startTime, $endTime);

    $single = bdCashupBusinessDateForMatchingRange(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $closingTime,
        $isOvernightClosing,
        $openingTime
    );
    if ($single !== null) {
        return [$single];
    }

    if (!$isOvernightClosing) {
        $dates = [];
        $cursor = $startDate;
        $endTs = strtotime($endDate);
        while ($cursor !== '' && strtotime($cursor) !== false && strtotime($cursor) <= $endTs) {
            $dates[] = $cursor;
            $cursor = date('Y-m-d', strtotime($cursor . ' +1 day'));
            if (count($dates) > 400) {
                break;
            }
        }

        return $dates;
    }

    $openingTime = bdResolveOpeningTimeForOvernight($closingTime, $openingTime);
    $openHm = substr(bdEscapeSqlTime($openingTime), 0, 5);
    $closeHm = substr(bdEscapeSqlTime($closingTime), 0, 5);

    if ($startTime !== $openHm) {
        return [];
    }

    $dates = [];
    $cursor = $startDate;
    $guard = 0;
    while ($guard++ < 400) {
        $nextCalendar = date('Y-m-d', strtotime($cursor . ' +1 day'));
        $dates[] = $cursor;
        if ($nextCalendar === $endDate && $endTime === $closeHm) {
            break;
        }
        if (strtotime($nextCalendar) > strtotime($endDate)) {
            break;
        }
        $cursor = $nextCalendar;
    }

    return array_values(array_unique($dates));
}

function bdCashupRangeMatchesStoreBusinessDay(
    string $startDate,
    string $startTime,
    string $endDate,
    string $endTime,
    string $closingTime,
    bool $isOvernightClosing,
    ?string $openingTime = null
): bool {
    return bdCashupBusinessDateForMatchingRange(
        $startDate,
        $startTime,
        $endDate,
        $endTime,
        $closingTime,
        $isOvernightClosing,
        $openingTime
    ) !== null;
}

function bdCashupShouldUseBusinessDayTotals(
    array $input,
    bool $isSingleFullDay,
    bool $isFullCalendarDayRange,
    ?string $startDate = null,
    ?string $startTime = null,
    ?string $endDate = null,
    ?string $endTime = null,
    ?string $closingTime = null,
    ?bool $isOvernightClosing = null,
    ?string $openingTime = null
): bool {
    if (!empty($input['record_cashup_variance'])) {
        return true;
    }

    if (!empty($input['store_wide_cashup'])) {
        return true;
    }

    if ($isSingleFullDay || $isFullCalendarDayRange) {
        return true;
    }

    if (!empty($input['use_store_business_day'])) {
        return true;
    }

    if (
        $startDate !== null
        && $startTime !== null
        && $endDate !== null
        && $endTime !== null
        && $closingTime !== null
        && $isOvernightClosing !== null
        && bdCashupRangeMatchesStoreBusinessDay(
            $startDate,
            $startTime,
            $endDate,
            $endTime,
            $closingTime,
            $isOvernightClosing,
            $openingTime
        )
    ) {
        return true;
    }

    return false;
}

/**
 * Business dates shown in Daily Reports (orders, credit sales, payments, invoice payments).
 */
function bdFetchDistinctReportDates(PDO $db, string $closingTime, bool $isAfterMidnight, ?string $openingTime = null): array
{
    $bdCaseCreated = bdBusinessDateCaseSql('created_at', $closingTime, $isAfterMidnight);
    $bdCasePayment = bdBusinessDateCaseSql('payment_date', $closingTime, $isAfterMidnight);

    $distinctDatesQuery = $db->prepare("
        SELECT DISTINCT business_date
        FROM (
            SELECT {$bdCaseCreated} AS business_date FROM orders
            UNION ALL
            SELECT {$bdCaseCreated} AS business_date FROM credit_sales
            UNION ALL
            SELECT {$bdCasePayment} AS business_date FROM payments
        )
        ORDER BY business_date DESC
    ");
    $distinctDatesQuery->execute();
    $distinctDates = $distinctDatesQuery->fetchAll(PDO::FETCH_COLUMN);

    if (function_exists('invoicePaymentsTableExists') && invoicePaymentsTableExists($db)) {
        $ipTs = invoicePaymentTimestampExpr('ip');
        $ipBdCase = bdBusinessDateCaseSql($ipTs, $closingTime, $isAfterMidnight);
        try {
            foreach ($db->query("SELECT DISTINCT {$ipBdCase} AS business_date FROM invoice_payments ip WHERE ip.payment_method != 'Credit' AND {$ipTs} IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $ipDate) {
                if ($ipDate && !in_array($ipDate, $distinctDates, true)) {
                    $distinctDates[] = $ipDate;
                }
            }
            rsort($distinctDates);
        } catch (Throwable $e) {
        }
    }

    // One trusted-time read per call (bdTodayYmd/bdYesterdayYmd each hit NTP cache otherwise).
    $today = bdTodayYmd();
    $yesterday = app_now()->modify('-1 day')->format('Y-m-d');

    if ($today !== '' && !in_array($today, $distinctDates, true)) {
        array_unshift($distinctDates, $today);
    }
    if ($yesterday !== '' && !in_array($yesterday, $distinctDates, true)) {
        array_unshift($distinctDates, $yesterday);
    }

    return $distinctDates;
}
