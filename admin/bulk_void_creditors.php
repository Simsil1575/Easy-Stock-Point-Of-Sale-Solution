<?php
declare(strict_types=1);

session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$role = strtolower((string) $_SESSION['role']);
if (!in_array($role, ['admin', 'manager'], true)) {
    echo json_encode(['success' => false, 'error' => 'Access denied']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid method']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    echo json_encode(['success' => false, 'error' => 'Invalid request']);
    exit;
}

$ids = $input['creditor_ids'] ?? [];
if (!is_array($ids) || $ids === []) {
    echo json_encode(['success' => false, 'error' => 'Select at least one creditor account']);
    exit;
}

$reason = trim((string) ($input['reason'] ?? 'Bad debt / defaulted account'));
$performedBy = (string) ($_SESSION['username'] ?? 'Unknown');

require_once __DIR__ . '/../credit_bad_debt_helper.php';

try {
    $db = new PDO('sqlite:' . __DIR__ . '/../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $result = bulkWriteOffCreditorsBadDebt($db, $ids, $performedBy, $reason);

    if ($result['sales_written_off'] === 0 && $result['errors'] === []) {
        echo json_encode([
            'success' => false,
            'error' => 'No outstanding credit sales to void on the selected account(s).',
        ]);
        exit;
    }

    echo json_encode([
        'success' => $result['errors'] === [] || $result['sales_written_off'] > 0,
        'message' => sprintf(
            'Voided %d credit sale(s) across %d account(s). Removed %d creditor account(s). Total written off: N$%s',
            $result['sales_written_off'],
            $result['processed'],
            (int) ($result['accounts_deleted'] ?? 0),
            number_format($result['amount_written_off'], 2)
        ),
        'result' => $result,
    ]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
