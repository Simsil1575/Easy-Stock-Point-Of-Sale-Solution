<?php
/**
 * Full-page detail view for a row in cashup_records.
 * Expects: $record (assoc), $backHref, $backTitle, $businessName, $printMode (bool)
 */
if (empty($record) || !is_array($record)) {
    return;
}

$assetPrefix = $assetPrefix ?? '../';
$sidebarPath = $sidebarPath ?? 'sidebar.php';

require_once __DIR__ . '/cashup_receipt_amounts.php';
$storeTillForRecord = $storeTillForRecord ?? null;
$businessDayEftTotal = isset($businessDayEftTotal) ? $businessDayEftTotal : null;
$receiptView = buildCashupReceiptAmounts($record, $storeTillForRecord, $businessDayEftTotal);
$meta = $receiptView['meta'];
$sections = $receiptView['sections'];
$receiptPayload = $receiptView['receipt_payload'];
$hasSavedSnapshot = !empty($receiptView['has_saved_snapshot']);

$fmt = static function ($value): string {
    return 'N$ ' . number_format((float)$value, 2);
};

$cashupDate = $meta['date'] ?: ($record['cashup_date'] ?? '');
$cashierName = $meta['staff_name'] ?: ($record['cashier_name'] ?? ($record['cashier_id'] ?? 'Unknown'));
$recordId = (int)($record['id'] ?? 0);
$createdAt = $record['created_at'] ?? '';
$isIndividual = !empty($meta['is_individual_cashout']);
$createdBy = $meta['printed_by'] ?: ($record['created_by'] ?? '—');

$cashSalesExpected = (float)($receiptPayload['cash_sales_expected'] ?? 0);
$cashInTillSummary = (float)($receiptPayload['cash_in_till'] ?? $cashSalesExpected);
$cashOnHand = (float)($receiptPayload['cash_on_hand'] ?? 0);
$overShortSummary = $cashOnHand - $cashSalesExpected;
$grandTotalSummary = (float)($receiptView['grand_total'] ?? 0);
$statusClass = $overShortSummary < 0 ? 'text-red-600' : ($overShortSummary > 0 ? 'text-blue-600' : 'text-green-600');
$statusBadge = $overShortSummary < 0 ? 'bg-red-100 text-red-800' : ($overShortSummary > 0 ? 'bg-blue-100 text-blue-800' : 'bg-green-100 text-green-800');
$statusText = $overShortSummary < 0 ? 'Short' : ($overShortSummary > 0 ? 'Over' : 'Balanced');

$dailyReportsScopeNote = '';
if ($isIndividual && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $cashupDate)) {
    try {
        require_once __DIR__ . '/../business_day_helper.php';
        require_once __DIR__ . '/../cash_transactions_totals_helper.php';
        $posDb = new PDO('sqlite:' . dirname(__DIR__) . '/pos.db');
        $posDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $bd = bdLoadBusinessHoursContext(dirname(__DIR__) . '/info.db');
        $nextDay = date('Y-m-d', strtotime($cashupDate . ' +1 day'));
        $storeCashCard = computeDailyReportCashSalesDisplay(
            $posDb,
            $cashupDate,
            $nextDay,
            $bd['closing_time'],
            (bool) $bd['is_after_midnight'],
            $bd['opening_time'] ?? null
        );
        if (abs($storeCashCard - $cashSalesExpected) > 0.02) {
            $dailyReportsScopeNote = sprintf(
                'Daily Reports on %s (all staff) shows Cash Sales %s. This cash-up is for %s only — expected cash %s.',
                htmlspecialchars($cashupDate, ENT_QUOTES, 'UTF-8'),
                $fmt($storeCashCard),
                htmlspecialchars($cashierName, ENT_QUOTES, 'UTF-8'),
                $fmt($cashSalesExpected)
            );
        }
    } catch (Throwable $e) {
        $dailyReportsScopeNote = '';
    }
}

$sectionStyles = [
    'CASH' => ['icon' => 'banknote', 'color' => 'text-teal-600'],
    'CARD & CREDIT' => ['icon' => 'credit-card', 'color' => 'text-purple-600'],
    'DEDUCTIONS' => ['icon' => 'minus-circle', 'color' => 'text-orange-600'],
    'CASH BACK' => ['icon' => 'wallet', 'color' => 'text-pink-600'],
    'ADJUSTMENTS' => ['icon' => 'alert-triangle', 'color' => 'text-red-600'],
    'TOTALS' => ['icon' => 'receipt', 'color' => 'text-teal-600'],
];

$detailRow = static function (string $label, float $amount, bool $emphasis = false) use ($fmt): void {
    $valueClass = $emphasis ? 'text-teal-700 font-semibold' : 'text-gray-900 font-medium';
    if ($label === 'Over / Short' || $label === 'EFT Over / Short') {
        if ($amount < -0.00001) {
            $valueClass = 'text-red-600 font-semibold';
        } elseif ($amount > 0.00001) {
            $valueClass = 'text-blue-600 font-semibold';
        } else {
            $valueClass = 'text-green-600 font-semibold';
        }
    }
    $display = $fmt($amount);
    if (($label === 'Over / Short' || $label === 'EFT Over / Short') && $amount > 0.00001) {
        $display = '+' . $display;
    }
    echo '<div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3 border-b border-gray-100 last:border-0 min-w-0">';
    echo '<span class="text-sm text-gray-600 flex-shrink-0' . ($emphasis ? ' font-semibold text-gray-800' : '') . '">' . htmlspecialchars($label) . '</span>';
    echo '<span class="text-sm tabular-nums cashup-meta-value sm:text-right ' . htmlspecialchars($valueClass) . '">' . htmlspecialchars($display) . '</span>';
    echo '</div>';
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cash-Up #<?= $recordId ?> — <?= htmlspecialchars($cashierName) ?></title>
    <script src="<?= htmlspecialchars($assetPrefix) ?>navigation.js?v=bc2" async></script>
    <link rel="icon" href="<?= htmlspecialchars($assetPrefix) ?>favicon.ico" type="image/png">
    <link href="<?= htmlspecialchars($assetPrefix) ?>src/output.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= htmlspecialchars($assetPrefix) ?>src/font-awesome/css/all.min.css">
    <script src="<?= htmlspecialchars($assetPrefix) ?>src/jquery-3.6.0.min.js"></script>
    <script src="<?= htmlspecialchars($assetPrefix) ?>sweetalert2@11.js"></script>
    <script src="<?= htmlspecialchars($assetPrefix) ?>lucide.js"></script>
    <script src="<?= htmlspecialchars($assetPrefix) ?>receipt.php?js=true"></script>
    <style>
        * { box-sizing: border-box; }
        .cashup-record-view .content {
            flex: 1 1 auto;
            min-width: 0;
            width: 100%;
            max-width: 100%;
            overflow-x: hidden;
        }
        @media (max-width: 1023px) {
            .cashup-record-view .content {
                margin-left: 0 !important;
                width: 100%;
                max-width: 100%;
            }
        }
        @media (min-width: 1024px) {
            .cashup-record-view .content {
                width: calc(100vw - 16rem);
                max-width: calc(100vw - 16rem);
            }
        }
        .cashup-record-view .cashup-record-shell {
            width: 100%;
            max-width: 100%;
            margin-left: auto;
            margin-right: auto;
        }
        .cashup-record-view .cashup-meta-value {
            min-width: 0;
            word-break: break-word;
        }
        @media print {
            .no-print { display: none !important; }
            .cashup-record-view .content {
                margin-left: 0 !important;
                width: 100% !important;
                max-width: 100% !important;
            }
        }
    </style>
</head>
<body class="bg-gray-50 cashup-record-view" style="background-color:rgb(249 250 251)">
<div class="flex min-h-screen">
    <?php if (empty($printMode)): ?>
        <?php include $sidebarPath; ?>
    <?php endif; ?>
    <div class="content">
        <div id="mobileOverlay" class="fixed inset-0 bg-black/50 z-40 hidden lg:hidden no-print" onclick="closeSidebar?.()"></div>
        <div class="cashup-record-shell w-full p-4 lg:p-6">
            <div class="sticky top-0 z-30 bg-gray-50 py-4 mb-6 flex flex-wrap items-center justify-between gap-4 no-print shadow-sm">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="hamburger lg:hidden bg-[#f3f4f6] p-2 cursor-pointer" onclick="toggleSidebar?.()">
                        <span class="block w-6 h-0.5 bg-gray-700 mb-1"></span>
                        <span class="block w-6 h-0.5 bg-gray-700 mb-1"></span>
                        <span class="block w-6 h-0.5 bg-gray-700"></span>
                    </div>
                    <a href="<?= htmlspecialchars($backHref) ?>" class="inline-flex items-center px-3 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-sm font-medium flex-shrink-0" title="<?= htmlspecialchars($backTitle) ?>">
                        <i data-lucide="arrow-left" class="w-5 h-5 sm:mr-1.5"></i>
                        <span class="hidden sm:inline">Back</span>
                    </a>
                    <div class="min-w-0">
                        <h1 class="text-xl lg:text-2xl font-bold text-gray-900 truncate">Cash-Up Record #<?= $recordId ?></h1>
                        <p class="text-sm text-gray-500 truncate"><?= htmlspecialchars($cashierName) ?> · <?= htmlspecialchars($cashupDate) ?></p>
                    </div>
                </div>
                <button type="button" id="printSavedCashupBtn" class="inline-flex items-center gap-2 px-4 py-2 bg-teal-600 hover:bg-teal-700 text-white rounded-lg text-sm font-medium shadow-sm">
                    <i data-lucide="printer" class="w-4 h-4"></i>
                    Print receipt
                </button>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 mb-6">
                <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200 min-w-0">
                    <p class="text-xs text-gray-500 uppercase font-medium">Cash in till</p>
                    <p class="text-xl font-bold text-gray-800 mt-1"><?= $fmt($cashInTillSummary) ?></p>
                </div>
                <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200 min-w-0">
                    <p class="text-xs text-gray-500 uppercase font-medium">Cash on hand</p>
                    <p class="text-xl font-bold text-gray-800 mt-1"><?= $fmt($cashOnHand) ?></p>
                </div>
                <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200 min-w-0">
                    <p class="text-xs text-gray-500 uppercase font-medium">Over / short</p>
                    <p class="text-lg xl:text-xl font-bold mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 <?= $statusClass ?>">
                        <?= ($overShortSummary >= 0 ? '+' : '−') . $fmt(abs($overShortSummary)) ?>
                        <span class="ml-2 text-xs font-semibold px-2 py-0.5 rounded-full align-middle <?= $statusBadge ?>"><?= $statusText ?></span>
                    </p>
                </div>
                <div class="bg-white rounded-xl p-4 shadow-sm border border-gray-200 min-w-0">
                    <p class="text-xs text-gray-500 uppercase font-medium">Total sales</p>
                    <p class="text-xl font-bold text-teal-600 mt-1"><?= $fmt($grandTotalSummary) ?></p>
                </div>
            </div>

            <?php if ($dailyReportsScopeNote !== ''): ?>
            <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                <?= $dailyReportsScopeNote ?>
            </div>
            <?php endif; ?>

            <section class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden mb-6 w-full max-w-full">
                <div class="px-4 sm:px-5 py-3 border-b border-gray-200 bg-gray-50">
                    <h2 class="font-semibold text-gray-800 flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span class="inline-flex items-center gap-2 min-w-0">
                            <i data-lucide="file-text" class="w-4 h-4 text-gray-600 flex-shrink-0"></i>
                            <?= $isIndividual ? 'Cashout / Z-Report' : 'Z-Report' ?>
                        </span>
                        <span class="text-sm font-normal text-gray-500 break-words">— <?= htmlspecialchars($businessName) ?></span>
                    </h2>
                </div>
                <div class="px-4 sm:px-5 py-2 divide-y divide-gray-100">
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3">
                        <span class="text-sm text-gray-600 flex-shrink-0">Date</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right"><?= htmlspecialchars($cashupDate) ?></span>
                    </div>
                    <?php if (!empty($meta['date_range'])): ?>
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3">
                        <span class="text-sm text-gray-600 flex-shrink-0">Period</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right tabular-nums"><?= htmlspecialchars($meta['date_range']) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3">
                        <span class="text-sm text-gray-600 flex-shrink-0">Staff</span>
                        <span class="text-sm font-semibold text-gray-900 cashup-meta-value sm:text-right"><?= htmlspecialchars($cashierName) ?></span>
                    </div>
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3">
                        <span class="text-sm text-gray-600 flex-shrink-0">Saved by</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right"><?= htmlspecialchars($createdBy) ?></span>
                    </div>
                </div>
            </section>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 w-full max-w-full">
                <?php foreach ($sections as $section):
                    $title = $section['title'];
                    $style = $sectionStyles[$title] ?? ['icon' => 'list', 'color' => 'text-gray-600'];
                    $headingMap = [
                        'CASH' => 'Cash',
                        'CARD & CREDIT' => 'Card & Credit',
                        'DEDUCTIONS' => 'Deductions',
                        'CASH BACK' => 'Cash Back',
                        'ADJUSTMENTS' => 'Adjustments',
                        'TOTALS' => 'Totals',
                    ];
                    $heading = $headingMap[$title] ?? $title;
                ?>
                <section class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden min-w-0 <?= $title === 'TOTALS' ? 'lg:col-span-2' : '' ?>">
                    <div class="px-4 sm:px-5 py-3 border-b border-gray-200 bg-gray-50">
                        <h2 class="font-semibold text-gray-800 flex items-center gap-2">
                            <i data-lucide="<?= htmlspecialchars($style['icon']) ?>" class="w-4 h-4 <?= htmlspecialchars($style['color']) ?>"></i>
                            <?= htmlspecialchars($heading) ?>
                        </h2>
                    </div>
                    <div class="px-4 sm:px-5 py-2">
                        <?php foreach ($section['lines'] as $line): ?>
                            <?php $detailRow($line['label'], (float)$line['amount'], !empty($line['emphasis'])); ?>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endforeach; ?>
            </div>

            <section class="mt-6 bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden w-full max-w-full">
                <div class="px-4 sm:px-5 py-3 border-b border-gray-200 bg-gray-50">
                    <h2 class="font-semibold text-gray-800 flex items-center gap-2">
                        <i data-lucide="info" class="w-4 h-4 text-gray-600"></i> Record info
                    </h2>
                </div>
                <div class="px-4 sm:px-5 py-2 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-0">
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3 border-b border-gray-100 min-w-0">
                        <span class="text-sm text-gray-600">Record ID</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right">#<?= $recordId ?></span>
                    </div>
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3 border-b border-gray-100 min-w-0">
                        <span class="text-sm text-gray-600">Type</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right"><?= $isIndividual ? 'Individual cash-out' : 'All staff / combined' ?></span>
                    </div>
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3 border-b border-gray-100 min-w-0">
                        <span class="text-sm text-gray-600">Cashier ID</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right break-all"><?= htmlspecialchars((string)($record['cashier_id'] ?? '')) ?></span>
                    </div>
                    <div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-1 py-3 border-b border-gray-100 min-w-0">
                        <span class="text-sm text-gray-600">Created at</span>
                        <span class="text-sm font-medium text-gray-900 cashup-meta-value sm:text-right tabular-nums"><?= $createdAt ? htmlspecialchars(date('Y-m-d H:i', strtotime($createdAt))) : '—' ?></span>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>
<script>
const savedCashupRecord = <?= json_encode($record, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const savedCashupReceiptPayload = <?= json_encode($receiptPayload, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

document.addEventListener('DOMContentLoaded', function () {
    if (typeof lucide !== 'undefined') {
        lucide.createIcons();
    }
    document.getElementById('printSavedCashupBtn')?.addEventListener('click', printSavedCashupReceipt);
    <?php if (!empty($printMode)): ?>
    setTimeout(printSavedCashupReceipt, 400);
    <?php endif; ?>
});

async function printSavedCashupReceipt() {
    const btn = document.getElementById('printSavedCashupBtn');
    const original = btn ? btn.innerHTML : '';
    try {
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Printing…';
        }
        const d = savedCashupRecord;
        const p = savedCashupReceiptPayload || {};
        const receiptData = Object.assign({
            is_cashup_report: true,
            print_only: true,
            use_saved_cashup_snapshot: true,
            from_saved_cashup_record: true,
            cashup_date: d.cashup_date,
            end_date: p.end_date || d.cashup_date,
            date: p.date || d.cashup_date,
            date_range: p.date_range || p.range_label || <?= json_encode($meta['date_range'] ?? '', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            cashier_username: d.created_by || d.cashier_name,
            cashier_name: d.cashier_name,
            filter_cashier_name: d.cashier_name,
            staff_name: d.cashier_name,
            is_individual_cashout: !!parseInt(d.is_individual_cashout, 10),
            generated_at: p.generated_at || d.created_at || '',
            cash_sales_expected: parseFloat(p.cash_sales_expected ?? d.cash_sales_expected) || 0,
            cash_in_till: parseFloat(p.cash_in_till ?? p.cash_sales_expected ?? d.cash_sales_expected) || 0,
            cash_on_hand: parseFloat(p.cash_on_hand ?? d.cash_on_hand) || 0,
            card_sales_expected: parseFloat(p.card_sales_expected ?? d.card_sales_expected) || 0,
            eft_on_hand: parseFloat(p.eft_on_hand ?? d.eft_on_hand) || 0,
            eft_over_short: parseFloat(p.eft_over_short ?? d.eft_over_short) || 0,
            cash_difference: parseFloat(p.cash_difference ?? d.over_short) || 0,
            grand_total: parseFloat(p.grand_total ?? p.total_items_sold ?? d.total_items_sold) || 0,
            total_items_sold: parseFloat(p.total_items_sold ?? d.total_items_sold) || 0,
            expenses: parseFloat(p.expenses ?? d.expenses) || 0,
            tips: parseFloat(p.tips ?? d.tips) || 0,
            voids: parseFloat(p.voids ?? d.voids) || 0,
            refunds: parseFloat(p.refunds ?? d.refunds) || 0
        }, p);
        const printFn = typeof sendToPrinter === 'function'
            ? sendToPrinter
            : (data) => fetch('<?= htmlspecialchars($assetPrefix) ?>receipt.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data)
            }).then(r => r.json());
        const result = await printFn(receiptData);
        if (result && result.success) {
            Swal.fire({ icon: 'success', title: 'Printed', timer: 2000, showConfirmButton: false });
        } else {
            Swal.fire({ icon: 'error', title: 'Print failed', text: (result && (result.message || result.error)) || 'Unknown error' });
        }
    } catch (e) {
        Swal.fire({ icon: 'error', title: 'Print error', text: e.message });
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = original;
            if (typeof lucide !== 'undefined') lucide.createIcons();
        }
    }
}
</script>
</body>
</html>
