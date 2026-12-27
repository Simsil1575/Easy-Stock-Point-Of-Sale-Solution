<?php
require_once __DIR__ . '/cashup_business_day_helper.php';

/**
 * Build Z-report line amounts (same labels/order as receipt.php is_cashup_report block).
 *
 * @param array $record cashup_records row
 * @return array{meta: array, sections: list<array{title: string, lines: list<array{label: string, amount: float, emphasis?: bool}>>>, grand_total: float}
 */
/**
 * Display / list metrics for one cashup_records row (saved snapshot when present).
 *
 * @return array{
 *   cash_in_till: float,
 *   cash_sales_expected: float,
 *   cash_on_hand: float,
 *   over_short: float,
 *   total_sales: float,
 *   has_saved_snapshot: bool,
 *   receipt_payload: array,
 *   date_range: string
 * }
 */
function cashupPeriodDisplayLabel(array $record, array $listMetrics): string
{
    $label = trim((string) ($listMetrics['date_range'] ?? ''));
    if ($label === '') {
        $label = cashupResolvePeriodLabel([
            'cashup_date' => (string) ($record['cashup_date'] ?? ''),
            'date' => (string) ($record['cashup_date'] ?? ''),
        ], dirname(__DIR__) . '/info.db');
    }
    if ($label === '') {
        $label = (string) ($record['cashup_date'] ?? '');
    }

    return cashupNormalizePeriodLabelForReceipt($label);
}

/**
 * Datetime window for the period shown on a cash-up record (snapshot range, or that row's business day).
 *
 * @return array{start: string, end: string}|null
 */
function cashupParseDisplayedPeriodBounds(string $label): ?array
{
    $label = trim($label);
    if ($label === '') {
        return null;
    }

    $dateTime = '(\d{4}-\d{2}-\d{2})\s+(\d{1,2}:\d{2})(?::(\d{2}))?';
    $sep = '(?:—|–|−|-|\s+to\s+)';
    if (!preg_match('/^' . $dateTime . '\s*' . $sep . '\s*' . $dateTime . '$/u', $label, $m)) {
        return null;
    }

    $formatBound = static function (string $date, string $hm, string $seconds, bool $isEnd): string {
        $parts = explode(':', $hm);
        $clock = sprintf('%02d:%02d', (int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0));
        $sec = $seconds !== '' ? sprintf('%02d', (int) $seconds) : ($isEnd ? '59' : '00');

        return $date . ' ' . $clock . ':' . $sec;
    };

    return [
        'start' => $formatBound($m[1], $m[2], (string) ($m[3] ?? ''), false),
        'end' => $formatBound($m[4], $m[5], (string) ($m[6] ?? ''), true),
    ];
}

function cashupRecordDatetimeWindow(array $record, string $periodLabel): ?array
{
    $parsed = cashupParseDisplayedPeriodBounds($periodLabel);
    if ($parsed !== null) {
        return $parsed;
    }

    $businessDate = substr(trim((string) ($record['cashup_date'] ?? '')), 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $businessDate)) {
        return null;
    }

    $infoDbPath = dirname(__DIR__) . '/info.db';
    $bd = bdLoadBusinessHoursContext($infoDbPath);
    $range = bdCashupDatetimeRangeForDate(
        $businessDate,
        $bd['closing_time'],
        (bool) $bd['is_after_midnight'],
        $bd['opening_time'] ?? null
    );

    return [
        'start' => (string) $range['start_datetime'],
        'end' => (string) $range['end_datetime'],
    ];
}

function cashupLookupCashierNumericId(string $cashierId): ?int
{
    if ($cashierId === '' || strcasecmp($cashierId, 'all') === 0) {
        return null;
    }
    if (is_numeric($cashierId)) {
        return (int) $cashierId;
    }

    static $cache = [];
    if (array_key_exists($cashierId, $cache)) {
        return $cache[$cashierId];
    }

    try {
        $userDb = new PDO('sqlite:' . dirname(__DIR__) . '/user.db');
        $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $userDb->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$cashierId]);
        $id = $stmt->fetchColumn();
        $cache[$cashierId] = ($id === false || $id === null || $id === '') ? null : (int) $id;
    } catch (Throwable $e) {
        $cache[$cashierId] = null;
    }

    return $cache[$cashierId];
}

function cashupRecordListMetrics(array $record, ?array $storeTill = null, ?float $businessDayEftTotal = null): array
{
    $view = buildCashupReceiptAmounts($record, $storeTill, $businessDayEftTotal);
    $payload = $view['receipt_payload'];
    $storedCashExpected = (float) ($record['cash_sales_expected'] ?? 0);
    $snapshotCashExpected = (float) ($payload['cash_sales_expected'] ?? $payload['cash_in_till'] ?? 0);
    $cashSalesExpected = $storedCashExpected > 0 ? $storedCashExpected : (float) ($payload['cash_sales_expected'] ?? 0);
    $cashOnHand = (float) ($payload['cash_on_hand'] ?? $record['cash_on_hand'] ?? 0);
    $periodLabel = (string) ($view['meta']['date_range'] ?? '');
    try {
        $posDb = new PDO('sqlite:' . dirname(__DIR__) . '/pos.db');
        $posDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $window = cashupRecordDatetimeWindow($record, $periodLabel);
        if ($window !== null) {
            require_once __DIR__ . '/cashup_records_repair_helper.php';
            $recomputed = cashupRepairRecordExpectedAmounts($posDb, $record);
            if ($recomputed !== null) {
                $repairedCash = (float) $recomputed['cash_sales_expected'];
                if ($repairedCash > 0.00001 || ($storedCashExpected <= 0.00001 && $snapshotCashExpected <= 0.00001)) {
                    $cashSalesExpected = $repairedCash;
                }
            }
        }
    } catch (Throwable $e) {
        // use stored values
    }
    if ($cashSalesExpected <= 0.00001 && $snapshotCashExpected > 0) {
        $cashSalesExpected = $snapshotCashExpected;
    }
    if ($cashSalesExpected <= 0.00001 && $storedCashExpected > 0) {
        $cashSalesExpected = $storedCashExpected;
    }
    $cashInTill = $cashSalesExpected;
    $overShort = $cashOnHand - $cashSalesExpected;
    $totalSales = (float) ($view['grand_total'] ?? $record['total_items_sold'] ?? 0);

    return [
        'cash_in_till' => $cashInTill,
        'cash_sales_expected' => $cashSalesExpected,
        'cash_on_hand' => $cashOnHand,
        'over_short' => $overShort,
        'total_sales' => $totalSales,
        'has_saved_snapshot' => !empty($view['has_saved_snapshot']),
        'receipt_payload' => $payload,
        'date_range' => cashupPeriodDisplayLabel($record, [
            'date_range' => (string) ($view['meta']['date_range'] ?? ''),
        ]),
    ];
}

function cashupRecordIsStoreWide(array $record): bool
{
    if (!empty($record['is_individual_cashout']) && (int) $record['is_individual_cashout'] === 1) {
        return false;
    }
    $cashierId = strtolower(trim((string) ($record['cashier_id'] ?? 'all')));

    return $cashierId === '' || $cashierId === 'all';
}

function buildCashupReceiptAmounts(array $record, ?array $storeTill = null, ?float $businessDayEftTotal = null): array
{
    $snapshot = [];
    $rawNotes = trim((string)($record['notes'] ?? ''));
    if ($rawNotes !== '') {
        $decoded = json_decode($rawNotes, true);
        if (is_array($decoded) && !empty($decoded['receipt_snapshot']) && is_array($decoded['receipt_snapshot'])) {
            $snapshot = $decoded['receipt_snapshot'];
        }
    }

    $hasSavedSnapshot = $snapshot !== [] && (
        array_key_exists('cash_sales_expected', $snapshot)
        || array_key_exists('range_label', $snapshot)
        || array_key_exists('start_date', $snapshot)
        || array_key_exists('date_range', $snapshot)
    );

    // Read from snapshot or record, but allow storeTill/businessDayEftTotal to override below
    $cashSalesExpected = (float) ($record['cash_sales_expected'] ?? $snapshot['cash_sales_expected'] ?? 0);
    $cardSalesExpectedStored = (float) ($record['card_sales_expected'] ?? $snapshot['card_sales_expected'] ?? 0);
    try {
        require_once __DIR__ . '/cashup_records_repair_helper.php';
        $posDb = new PDO('sqlite:' . dirname(__DIR__) . '/pos.db');
        $posDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $recomputed = cashupRepairRecordExpectedAmounts($posDb, $record);
        if ($recomputed !== null) {
            $storedCash = (float) ($record['cash_sales_expected'] ?? $snapshot['cash_sales_expected'] ?? 0);
            $repairedCash = (float) $recomputed['cash_sales_expected'];
            if ($repairedCash > 0.00001 || $storedCash <= 0.00001) {
                $cashSalesExpected = $repairedCash;
            }
            $storedEft = (float) ($record['card_sales_expected'] ?? $snapshot['card_sales_expected'] ?? 0);
            $repairedEft = (float) $recomputed['card_sales_expected'];
            if ($repairedEft > 0.00001 || $storedEft <= 0.00001) {
                $cardSalesExpectedStored = $repairedEft;
            }
        }
    } catch (Throwable $e) {
        // keep stored values
    }
    $cashInTill = (float)($snapshot['cash_in_till'] ?? $snapshot['expected_cash'] ?? 0);
    if ($cashInTill <= 0.00001 && isset($record['cash_on_hand'], $record['over_short'])) {
        $cashInTill = (float)$record['cash_on_hand'] - (float)$record['over_short'];
    }
    if ($cashInTill <= 0.00001 && $cashSalesExpected > 0) {
        $cashInTill = $cashSalesExpected;
    }
    $cashInTill = $cashSalesExpected;

    $isStoreWideCashup = cashupRecordIsStoreWide($record);
    $cashOnHand = (float)($snapshot['cash_on_hand'] ?? $record['cash_on_hand'] ?? 0);
    $cashIn = (float)($snapshot['cash_in'] ?? 0);
    $cashOut = (float)($snapshot['cash_out'] ?? 0);
    $creditCash = (float)($snapshot['credit_cash_payments'] ?? $snapshot['credit_cash'] ?? 0);
    $orderCash = (float)($snapshot['total_cash_sales'] ?? $snapshot['orders_cash_sales'] ?? 0);
    $totalCashSalesOrders = (float)($snapshot['cash_sales_orders_total'] ?? ($orderCash + $creditCash));
    if ($totalCashSalesOrders <= 0.00001 && $orderCash > 0) {
        $totalCashSalesOrders = $orderCash + $creditCash;
    }
    // Individual cash-ups: "Cash Sales (Orders)" is order cash only — not orders + credit cash
    // (adding credit cash duplicated the store-wide Daily Reports total on the line item).
    $cashSalesOrdersLineAmount = $isStoreWideCashup ? $totalCashSalesOrders : $orderCash;

    $cardSalesExpected = $cardSalesExpectedStored;
    $eftOnHand = (float)($snapshot['eft_on_hand'] ?? $record['eft_on_hand'] ?? $cardSalesExpected);
    // IMPORTANT: Don't read eft_over_short from snapshot if businessDayEftTotal will recalculate it
    $eftOverShort = ($businessDayEftTotal !== null) ? 0 : (float)($snapshot['eft_over_short'] ?? $record['eft_over_short'] ?? 0);
    $unpaidCreditSales = (float)($snapshot['unpaid_credit_sales'] ?? $record['unpaid_credit_sales'] ?? 0);
    $openTabsBalance = (float)($snapshot['open_tabs_balance'] ?? $record['open_tabs_balance'] ?? 0);
    $unpaidTabs = (float)($snapshot['unpaid_tabs'] ?? $record['unpaid_tabs'] ?? 0);
    $creditReturns = (float)($snapshot['credit_returns'] ?? $record['credit_returns'] ?? 0);

    $expenses = (float)($snapshot['expenses'] ?? $record['expenses'] ?? 0);
    $tips = (float)($snapshot['tips'] ?? $snapshot['tips_system'] ?? $record['tips'] ?? 0);

    $cashBackHubbly = (float)($snapshot['cash_back_hubbly'] ?? $record['hubbly'] ?? 0);
    $cashBackHansa = (float)($snapshot['cash_back_hansa'] ?? 0);
    $cashBackWine = (float)($snapshot['cash_back_wine'] ?? 0);
    $cashBackBeerhouse = (float)($snapshot['cash_back_beerhouse'] ?? $record['beerhouse'] ?? 0);
    $cashBackCustomer = (float)($snapshot['cash_back_customer'] ?? 0);
    $cashBackTotal = (float)($snapshot['cash_back_system'] ?? $snapshot['cash_back'] ?? $record['cash_back'] ?? 0);
    if ($cashBackTotal <= 0.00001) {
        $cashBackTotal = $cashBackHubbly + $cashBackHansa + $cashBackWine + $cashBackBeerhouse + $cashBackCustomer;
    }
    // Legacy / incomplete saves: rebuild provider split from till for the cash-up period
    if ($cashBackTotal <= 0.00001) {
        $startDate = trim((string)($snapshot['start_date'] ?? $record['cashup_date'] ?? ''));
        $endDate = trim((string)($snapshot['end_date'] ?? $record['cashup_date'] ?? ''));
        $startTime = trim((string)($snapshot['start_time'] ?? '00:00'));
        $endTime = trim((string)($snapshot['end_time'] ?? '23:59'));
        if ($startDate !== '' && $endDate !== '') {
            try {
                $posDbPath = dirname(__DIR__) . '/pos.db';
                $cbDb = new PDO('sqlite:' . $posDbPath);
                $cbDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $startDt = $startDate . ' ' . (strlen($startTime) === 5 ? $startTime . ':00' : $startTime);
                $endDt = $endDate . ' ' . (strlen($endTime) === 5 ? $endTime . ':59' : $endTime);
                $sumProvider = static function (PDO $db, string $startDt, string $endDt, string $likeSql) {
                    $q = $db->prepare("
                        SELECT COALESCE(SUM(amount), 0) FROM cash_transactions
                        WHERE type = 'cash-out'
                        AND LOWER(description) LIKE '%cash back%'
                        AND ({$likeSql})
                        AND datetime(created_at) >= datetime(:s) AND datetime(created_at) <= datetime(:e)
                    ");
                    $q->execute([':s' => $startDt, ':e' => $endDt]);
                    return (float)$q->fetchColumn();
                };
                $cashBackBeerhouse = $sumProvider($cbDb, $startDt, $endDt, "LOWER(description) LIKE '%beerhouse%' OR LOWER(description) LIKE '%beerhaus%'");
                $cashBackHubbly = $sumProvider($cbDb, $startDt, $endDt, "LOWER(description) LIKE '%hubbly%'");
                $cashBackHansa = $sumProvider($cbDb, $startDt, $endDt, "LOWER(description) LIKE '%hansa%'");
                $cashBackWine = $sumProvider($cbDb, $startDt, $endDt, "LOWER(description) LIKE '%wine%'");
                $cashBackCustomer = $sumProvider(
                    $cbDb,
                    $startDt,
                    $endDt,
                    "LOWER(description) NOT LIKE '%beerhouse%' AND LOWER(description) NOT LIKE '%beerhaus%'
                     AND LOWER(description) NOT LIKE '%hubbly%' AND LOWER(description) NOT LIKE '%hansa%'
                     AND LOWER(description) NOT LIKE '%wine%'"
                );
                $cashBackTotal = $cashBackHubbly + $cashBackHansa + $cashBackWine + $cashBackBeerhouse + $cashBackCustomer;
            } catch (Throwable $e) {
                // keep zeros
            }
        }
    }
    // Legacy rows: if total cash back exists but no customer split, put remainder under Customer
    if ($cashBackCustomer <= 0.00001 && $cashBackTotal > 0.00001) {
        $knownSum = $cashBackHubbly + $cashBackHansa + $cashBackWine + $cashBackBeerhouse;
        $remainder = $cashBackTotal - $knownSum;
        if ($remainder > 0.00001) {
            $cashBackCustomer = $remainder;
        }
    }
    $showCashBackSection = true;
    if (array_key_exists('enable_cashback_section', $snapshot)) {
        $showCashBackSection = !empty($snapshot['enable_cashback_section']);
    }

    $voids = (float)($snapshot['voids'] ?? $record['voids'] ?? 0);
    $voidsCount = (int)($snapshot['voids_count'] ?? 0);
    $refunds = (float)($snapshot['refunds'] ?? $record['refunds'] ?? 0);
    $refundsCount = (int)($snapshot['refunds_count'] ?? 0);
    $damages = (float)($snapshot['damages'] ?? 0);

    $totalItemsSold = (float)($snapshot['total_items_sold'] ?? $record['total_items_sold'] ?? 0);
    $grandTotal = (float)($snapshot['grand_total'] ?? $snapshot['total_income'] ?? ($totalCashSalesOrders + $cardSalesExpected));
    if ($grandTotal <= 0.00001 && $totalItemsSold > 0) {
        $grandTotal = $totalItemsSold;
    }

    // Store-wide business-day recalc only for legacy All Staff rows (never for individual cashouts).
    if (!$hasSavedSnapshot && $storeTill !== null && $isStoreWideCashup) {
        $cashInTill = (float) ($storeTill['total'] ?? 0);
        if (isset($storeTill['reports_cash_sales'])) {
            $cashSalesExpected = (float) $storeTill['reports_cash_sales'];
        } else {
            $cashSalesExpected = $cashInTill;
        }
        $cashIn = (float) ($storeTill['cash_in'] ?? 0);
        $cashOut = (float) ($storeTill['cash_out'] ?? 0);
        $orderCash = (float) ($storeTill['cash_sales'] ?? 0);
        $creditCash = (float) ($storeTill['credit_payments'] ?? 0);
        $totalCashSalesOrders = $orderCash + $creditCash;
    }

    if (!$hasSavedSnapshot && $businessDayEftTotal !== null && $isStoreWideCashup) {
        $cardSalesExpected = (float) $businessDayEftTotal;
        if ($eftOnHand <= 0.00001 || abs($eftOnHand - (float) ($record['card_sales_expected'] ?? 0)) < 0.021) {
            $eftOnHand = $cardSalesExpected;
        }
        $eftOverShort = $eftOnHand - $cardSalesExpected;
    }

    if (!$hasSavedSnapshot && $isStoreWideCashup && ($storeTill !== null || $businessDayEftTotal !== null)) {
        $grandTotal = $totalCashSalesOrders + $cardSalesExpected;
    }

    // Same as receipt.php: Over / Short on printed Z-report
    $overShort = $cashOnHand - $cashSalesExpected;

    $voidsLabel = $voidsCount > 0 ? 'Voids (' . $voidsCount . ')' : 'Voids';
    $refundsLabel = $refundsCount > 0 ? 'Refunds (' . $refundsCount . ')' : 'Refunds';

    $cashSectionLines = [
        ['label' => 'Cash In', 'amount' => $cashIn],
        ['label' => 'Cash Out', 'amount' => $cashOut],
        ['label' => 'Cash Sales (Orders)', 'amount' => $cashSalesOrdersLineAmount],
    ];
    if (!$isStoreWideCashup && $creditCash > 0.009) {
        $cashSectionLines[] = ['label' => 'Credit payments (cash)', 'amount' => $creditCash];
    }
    $cashSectionLines = array_merge($cashSectionLines, [
                ['label' => 'Cash Sales (Expected)', 'amount' => $cashSalesExpected],
                ['label' => 'Cash in Till', 'amount' => $cashInTill],
                ['label' => 'Cash on Hand', 'amount' => $cashOnHand],
                ['label' => 'Over / Short', 'amount' => $overShort],
    ]);

    $sections = [
        [
            'title' => 'CASH',
            'lines' => $cashSectionLines,
        ],
        [
            'title' => 'CARD & CREDIT',
            'lines' => array_values(array_filter(array_merge(
                [
                    ['label' => 'Card Sales (Expected)', 'amount' => $cardSalesExpected],
                    ['label' => 'EFT on Hand', 'amount' => $eftOnHand],
                    ['label' => 'EFT Over / Short', 'amount' => $eftOverShort],
                    ['label' => 'Unpaid Credit Sales', 'amount' => $unpaidCreditSales],
                    ['label' => 'Open Tabs Balance', 'amount' => $openTabsBalance],
                ],
                $unpaidTabs > 0.00001 ? [['label' => 'Unpaid Tabs (total)', 'amount' => $unpaidTabs]] : [],
                [['label' => 'Credit Returns', 'amount' => $creditReturns]]
            ))),
        ],
        [
            'title' => 'DEDUCTIONS',
            'lines' => [
                ['label' => 'Expenses', 'amount' => $expenses],
                ['label' => 'Tips', 'amount' => $tips],
            ],
        ],
    ];

    if ($showCashBackSection) {
        $sections[] = [
            'title' => 'CASH BACK',
            'lines' => [
                ['label' => 'Hubbly', 'amount' => $cashBackHubbly],
                ['label' => 'Hansa', 'amount' => $cashBackHansa],
                ['label' => 'Wine', 'amount' => $cashBackWine],
                ['label' => 'Beerhouse', 'amount' => $cashBackBeerhouse],
                ['label' => 'Customer', 'amount' => $cashBackCustomer],
                ['label' => 'Total Cash Back', 'amount' => $cashBackTotal, 'emphasis' => true],
            ],
        ];
    }

    $sections = array_merge($sections, [
        [
            'title' => 'ADJUSTMENTS',
            'lines' => [
                ['label' => $voidsLabel, 'amount' => $voids],
                ['label' => $refundsLabel, 'amount' => $refunds],
                ['label' => 'Damages', 'amount' => $damages],
            ],
        ],
        [
            'title' => 'TOTALS',
            'lines' => [
                ['label' => 'Total Items Sold Value', 'amount' => $totalItemsSold],
                ['label' => 'TOTAL SALES', 'amount' => $grandTotal, 'emphasis' => true],
            ],
        ],
    ]);

    if ($hasSavedSnapshot) {
        $dateRangeLabel = trim((string) ($snapshot['date_range'] ?? $snapshot['range_label'] ?? ''));
        if ($dateRangeLabel === '') {
            $dateRangeLabel = cashupFormatRangeFromParts(
                (string) ($snapshot['start_date'] ?? ''),
                (string) ($snapshot['start_time'] ?? '00:00'),
                (string) ($snapshot['end_date'] ?? ''),
                (string) ($snapshot['end_time'] ?? '23:59')
            );
        }
    } else {
        $dateRangeLabel = ($isStoreWideCashup && !empty($storeTill['range_label']))
            ? (string) $storeTill['range_label']
            : trim((string) ($snapshot['date_range'] ?? $snapshot['range_label'] ?? ''));
        if ($dateRangeLabel === '') {
            $dateRangeLabel = cashupFormatRangeFromParts(
                (string) ($snapshot['start_date'] ?? ''),
                (string) ($snapshot['start_time'] ?? '00:00'),
                (string) ($snapshot['end_date'] ?? ''),
                (string) ($snapshot['end_time'] ?? '23:59')
            );
        }
    }

    if ($dateRangeLabel === '') {
        $dateRangeLabel = cashupResolvePeriodLabel(
            array_merge($snapshot, [
                'cashup_date' => (string) ($record['cashup_date'] ?? ''),
                'date' => (string) ($record['cashup_date'] ?? ''),
            ]),
            dirname(__DIR__) . '/info.db'
        );
    }

    return [
        'meta' => [
            'date' => $snapshot['date'] ?? $record['cashup_date'] ?? '',
            'date_range' => $dateRangeLabel,
            'staff_name' => $snapshot['staff_name'] ?? $snapshot['cashier_name'] ?? $record['cashier_name'] ?? '',
            'printed_by' => $snapshot['printed_by'] ?? $record['created_by'] ?? '',
            'generated_at' => $snapshot['generated_at'] ?? ($record['created_at'] ?? ''),
            'is_individual_cashout' => !empty($snapshot['is_individual_cashout']) || !empty($record['is_individual_cashout']),
        ],
        'sections' => $sections,
        'grand_total' => $grandTotal,
        'has_saved_snapshot' => $hasSavedSnapshot,
        'receipt_payload' => array_merge($snapshot, [
            'use_saved_cashup_snapshot' => $hasSavedSnapshot,
            'date_range' => $dateRangeLabel,
            'range_label' => $dateRangeLabel,
            'cash_sales_expected' => $cashSalesExpected,
            'cash_in_till' => $cashInTill,
            'cash_on_hand' => $cashOnHand,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'total_cash_sales' => $orderCash,
            'credit_cash_payments' => $creditCash,
            'card_sales_expected' => $cardSalesExpected,
            'eft_on_hand' => $eftOnHand,
            'eft_over_short' => $eftOverShort,
            'unpaid_credit_sales' => $unpaidCreditSales,
            'open_tabs_balance' => $openTabsBalance,
            'unpaid_tabs' => $unpaidTabs,
            'credit_returns' => $creditReturns,
            'expenses' => $expenses,
            'tips' => $tips,
            'enable_cashback_section' => $showCashBackSection ? 1 : 0,
            'cash_back' => $cashBackTotal,
            'cash_back_system' => $cashBackTotal,
            'cash_back_hubbly' => $cashBackHubbly,
            'cash_back_hansa' => $cashBackHansa,
            'cash_back_wine' => $cashBackWine,
            'cash_back_beerhouse' => $cashBackBeerhouse,
            'cash_back_customer' => $cashBackCustomer,
            'hubbly' => $cashBackHubbly,
            'beerhouse' => $cashBackBeerhouse,
            'voids' => $voids,
            'voids_count' => $voidsCount,
            'refunds' => $refunds,
            'refunds_count' => $refundsCount,
            'damages' => $damages,
            'total_items_sold' => $totalItemsSold,
            'grand_total' => $grandTotal,
            'total_income' => $grandTotal,
        ]),
    ];
}
