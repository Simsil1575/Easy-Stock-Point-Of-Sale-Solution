<?php
session_start();
date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id'], $_SESSION['role']) || strtolower((string) $_SESSION['role']) !== 'admin') {
    header('Location: ../');
    exit();
}

$pdo = new PDO('sqlite:../active.db');
if ((int) $pdo->query('SELECT COUNT(*) FROM software_keys WHERE is_used = 1')->fetchColumn() === 0) {
    header('Location: settings');
    exit();
}

require_once __DIR__ . '/../includes/cashup_records_schema_helper.php';
require_once __DIR__ . '/../includes/cashup_records_repair_helper.php';
require_once __DIR__ . '/../ensure_eft_payments_source_schema.php';

$db = new PDO('sqlite:../pos.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
ensureCashupRecordsSchema($db);
ensureEftPaymentsSourceSchema($db);
eftPaymentsSqlUsesSourceColumn($db);

$preview = [];
$applyResult = null;
$dryRunDone = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $onlyId = isset($_POST['record_id']) ? (int) $_POST['record_id'] : null;
    if ($onlyId !== null && $onlyId <= 0) {
        $onlyId = null;
    }

    if ($action === 'preview' || $action === 'apply') {
        $applyChanges = $action === 'apply';
        $applyResult = cashupRecordsBatchRepairExpectedAmounts($db, $applyChanges, $onlyId);
        $dryRunDone = !$applyChanges;
        if ($applyChanges) {
            $_SESSION['success'] = sprintf(
                'Updated %d record(s). %d unchanged, %d skipped.',
                (int) $applyResult['updated'],
                (int) $applyResult['unchanged'],
                (int) $applyResult['skipped']
            );
        }
    }
}

if ($dryRunDone && $applyResult !== null) {
    $preview = array_values(array_filter(
        $applyResult['rows'],
        static fn (array $row): bool => in_array($row['status'] ?? '', ['would_update', 'updated'], true)
    ));
}

$totalRecords = (int) $db->query('SELECT COUNT(*) FROM cashup_records')->fetchColumn();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply' && !empty($_SESSION['success'])) {
    header('Location: cashups.php');
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fix Cash-Up Expected Amounts</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link href="../src/output.css" rel="stylesheet">
    <link rel="icon" href="../favicon.ico" type="image/png">
    <script src="../lucide.js"></script>
</head>
<body class="bg-gray-50">
<div class="flex">
    <?php include 'sidebar.php'; ?>
    <div class="content flex-1 lg:ml-64 w-full p-4 lg:p-6">
        <div class="max-w-5xl mx-auto">
            <div class="sticky top-0 z-10 bg-gray-50 py-4 mb-6 flex flex-wrap items-center gap-3">
                <a href="cashups.php" class="inline-flex items-center px-3 py-2 bg-gray-200 hover:bg-gray-300 text-gray-800 rounded-lg text-sm font-medium">
                    ← Cash-Up Records
                </a>
                <h1 class="text-xl lg:text-2xl font-bold text-gray-900">Fix expected cash &amp; EFT amounts</h1>
            </div>

            <div class="bg-white border border-gray-200 rounded-xl p-6 shadow-sm mb-6">
                <p class="text-gray-700 text-sm leading-relaxed mb-4">
                    Recomputes <strong>cash sales expected</strong> (cash in till) and <strong>EFT expected</strong> on saved cash-up rows
                    using the same formulas as <a href="reports.php" class="text-teal-700 underline">Daily Reports</a>.
                    Physical counts (cash on hand, EFT on hand) are kept; over/short is recalculated.
                </p>
                <p class="text-gray-500 text-sm mb-6">
                    Records in database: <strong><?= (int) $totalRecords ?></strong>. Preview first, then apply if the changes look correct.
                </p>

                <div class="flex flex-wrap gap-3">
                    <form method="post" class="inline">
                        <input type="hidden" name="action" value="preview">
                        <button type="submit" class="inline-flex items-center gap-2 px-5 py-2.5 bg-gray-800 hover:bg-gray-900 text-white rounded-xl font-medium text-sm">
                            <i data-lucide="search" class="w-4 h-4"></i>
                            Preview changes
                        </button>
                    </form>
                    <form method="post" class="inline" onsubmit="return confirm('Update all cash-up records that differ from Daily Reports? This cannot be undone automatically.');">
                        <input type="hidden" name="action" value="apply">
                        <button type="submit" class="inline-flex items-center gap-2 px-5 py-2.5 bg-teal-600 hover:bg-teal-700 text-white rounded-xl font-medium text-sm">
                            <i data-lucide="wrench" class="w-4 h-4"></i>
                            Apply fix to all records
                        </button>
                    </form>
                </div>

                <?php if ($applyResult !== null && $dryRunDone): ?>
                <p class="mt-4 text-sm text-gray-600">
                    Would update <strong><?= (int) $applyResult['updated'] ?></strong>,
                    unchanged <strong><?= (int) $applyResult['unchanged'] ?></strong>,
                    skipped <strong><?= (int) $applyResult['skipped'] ?></strong>.
                </p>
                <?php endif; ?>

                <?php if (!empty($applyResult['errors'])): ?>
                <ul class="mt-3 text-sm text-red-700 list-disc pl-5">
                    <?php foreach ($applyResult['errors'] as $err): ?>
                    <li><?= htmlspecialchars((string) $err, ENT_QUOTES, 'UTF-8') ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>

            <?php if ($preview !== []): ?>
            <div class="bg-white border border-gray-200 rounded-xl shadow-sm overflow-hidden">
                <div class="px-4 py-3 border-b border-gray-100 bg-gray-50 text-sm font-semibold text-gray-700">
                    Preview (<?= count($preview) ?> row<?= count($preview) === 1 ? '' : 's' ?>)
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm">
                        <thead class="bg-gray-50 text-left text-xs uppercase text-gray-500">
                        <tr>
                            <th class="px-4 py-3">ID</th>
                            <th class="px-4 py-3">Cash expected</th>
                            <th class="px-4 py-3">EFT expected</th>
                            <th class="px-4 py-3">Business dates</th>
                        </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                        <?php foreach ($preview as $row): ?>
                        <tr>
                            <td class="px-4 py-2 font-mono">#<?= (int) ($row['id'] ?? 0) ?></td>
                            <td class="px-4 py-2 tabular-nums">
                                N$<?= number_format((float) ($row['old_cash'] ?? 0), 2) ?>
                                →
                                <span class="text-teal-700 font-semibold">N$<?= number_format((float) ($row['new_cash'] ?? 0), 2) ?></span>
                            </td>
                            <td class="px-4 py-2 tabular-nums">
                                N$<?= number_format((float) ($row['old_eft'] ?? 0), 2) ?>
                                →
                                <span class="text-teal-700 font-semibold">N$<?= number_format((float) ($row['new_eft'] ?? 0), 2) ?></span>
                            </td>
                            <td class="px-4 py-2 text-gray-600 text-xs">
                                <?= htmlspecialchars(implode(', ', (array) ($row['business_dates'] ?? [])), ENT_QUOTES, 'UTF-8') ?: '—' ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php elseif ($dryRunDone): ?>
            <p class="text-sm text-green-700 bg-green-50 border border-green-200 rounded-lg px-4 py-3">
                All records already match Daily Reports formulas — nothing to change.
            </p>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
if (typeof lucide !== 'undefined') {
    lucide.createIcons();
}
</script>
</body>
</html>