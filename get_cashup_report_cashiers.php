<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Africa/Harare');
header('Content-Type: application/json');

$allowedRoles = ['admin', 'manager', 'cashier', 'waitress', 'hubbly'];
if (!isset($_SESSION['user_id'], $_SESSION['role'])
    || !in_array(strtolower((string) $_SESSION['role']), $allowedRoles, true)) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$input = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($input)) {
    $input = [];
}

$dates = $input['report_business_dates'] ?? $input['business_dates'] ?? [];
if (!is_array($dates)) {
    $dates = [];
}
$dates = array_values(array_filter(array_map(static function ($d) {
    $d = trim((string) $d);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
}, $dates)));

require_once __DIR__ . '/business_day_helper.php';
require_once __DIR__ . '/reports_daily_transactions_helper.php';

try {
    $db = new PDO('sqlite:' . __DIR__ . '/pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

$bd = bdLoadClosingContext(__DIR__ . '/info.db');
$closingTime = (string) ($bd['closing_time'] ?? '22:00');
$isAfterMidnight = !empty($bd['is_after_midnight']);

$reportCashiers = $dates === []
    ? []
    : fetchDailyReportDistinctCashiersForBusinessDates($db, $dates, $closingTime, $isAfterMidnight);

$role = strtolower((string) ($_SESSION['role'] ?? ''));
$sessionUser = trim((string) ($_SESSION['username'] ?? ''));
$cashierFacing = in_array($role, ['cashier', 'waitress', 'hubbly'], true);

if ($cashierFacing) {
    $selfActive = $sessionUser !== '' && in_array($sessionUser, $reportCashiers, true);
    echo json_encode([
        'success' => true,
        'cashiers' => $reportCashiers,
        'self_username' => $sessionUser,
        'self_has_activity' => $selfActive,
        'cashier_ui' => true,
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'cashiers' => $reportCashiers,
    'cashier_ui' => false,
]);