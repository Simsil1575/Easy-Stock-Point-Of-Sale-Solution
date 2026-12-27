<?php
session_start();

date_default_timezone_set('Africa/Harare');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo 'Method not allowed';
    exit;
}

if (!isset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'])) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/manager_pin_helper.php';
require_once __DIR__ . '/expense_deletion_helper.php';

$role = strtolower((string) ($_SESSION['role'] ?? ''));
$defaultReturn = in_array($role, ['manager'], true) ? 'manager/expenses.php' : 'admin/expenses.php';
$returnUrl = expenseDeletionSafeReturnUrl((string) ($_POST['return_url'] ?? ''), $defaultReturn);

if (!in_array($role, ['admin', 'manager'], true)) {
    $_SESSION['error'] = 'You are not allowed to delete expenses.';
    header('Location: ' . $returnUrl);
    exit;
}

if (managerVoidPinRequiredForRole($role)) {
    $pin = trim((string) ($_POST['manager_void_pin'] ?? ''));
    if (!verifyManagerVoidPin($pin)) {
        $_SESSION['error'] = managerVoidPinIsConfigured()
            ? 'Invalid manager void PIN.'
            : 'Manager void PIN is not set. Set it under Settings.';
        header('Location: ' . $returnUrl);
        exit;
    }
}

$ids = $_POST['delete_ids'] ?? $_POST['delete_selected_ids'] ?? [];
if (!is_array($ids)) {
    $ids = [$ids];
}

$deleteSource = trim((string) ($_POST['delete_source'] ?? 'bulk'));
if ($deleteSource === '') {
    $deleteSource = 'bulk';
}

try {
    $db = new PDO('sqlite:' . __DIR__ . '/pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $result = deleteCashOutExpensesByIds(
        $db,
        $ids,
        (string) ($_SESSION['username'] ?? 'Unknown'),
        $deleteSource
    );

    if ($result['deleted'] === 0) {
        $_SESSION['error'] = 'No expense transactions were deleted (invalid or already removed).';
    } else {
        $_SESSION['success'] = sprintf(
            'Deleted %d expense transaction(s) totaling N$%s.',
            $result['deleted'],
            number_format($result['total_amount'], 2)
        );
    }
} catch (Throwable $e) {
    $_SESSION['error'] = 'Failed to delete expenses: ' . $e->getMessage();
}

header('Location: ' . $returnUrl);
exit;
