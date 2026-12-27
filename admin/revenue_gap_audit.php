<?php
session_start();
date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    header('Location: ../');
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/business_day_helper.php';
$ctx = bdLoadClosingContext($root);
$closingTime = $ctx['closing_time'];
$isAfterMidnight = $ctx['is_after_midnight'];
$defaultDate = bdDefaultSelectedDate($closingTime, $isAfterMidnight);
$selectedDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($_GET['date'] ?? '')) ? $_GET['date'] : $defaultDate;

$argv = ['gap_audit_day.php', $selectedDate];
ob_start();
include $root . '/scripts/gap_audit_day.php';
$auditText = ob_get_clean();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Revenue vs product gap</title>
    <link href="../src/output.css" rel="stylesheet">
</head>
<body class="bg-gray-100 min-h-screen p-4 lg:p-8">
    <div class="max-w-4xl mx-auto">
        <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 mb-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h1 class="text-xl font-bold text-slate-900">Revenue vs product sales gap</h1>
                    <p class="text-sm text-gray-600 mt-1">Transactions that explain the difference between <strong>Total Revenue</strong> and <strong>product line totals</strong>.</p>
                </div>
                <a href="reports" class="text-sm text-teal-700 hover:underline">← Daily Report</a>
            </div>
            <form method="get" class="mt-4 flex flex-wrap items-end gap-3">
                <label class="block">
                    <span class="text-xs font-medium text-gray-500 uppercase">Business date</span>
                    <input type="date" name="date" value="<?= htmlspecialchars($selectedDate) ?>"
                           class="mt-1 block h-10 px-3 border border-gray-300 rounded-md text-sm">
                </label>
                <button type="submit" class="h-10 px-4 bg-teal-600 text-white text-sm font-medium rounded-md hover:bg-teal-700">Run audit</button>
            </form>
            <p class="text-xs text-gray-500 mt-2">Closing: <?= htmlspecialchars($closingTime) ?> · overnight <?= $isAfterMidnight ? 'yes' : 'no' ?></p>
        </div>
        <pre class="bg-slate-900 text-slate-100 text-xs sm:text-sm rounded-xl p-4 overflow-x-auto whitespace-pre-wrap font-mono leading-relaxed"><?= htmlspecialchars($auditText) ?></pre>
    </div>
</body>
</html>
