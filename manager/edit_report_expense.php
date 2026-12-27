<?php

require_once __DIR__ . '/../cashier_helper.php';
require_once __DIR__ . '/../includes/edit_report_cash_transaction_lib.php';
requireApiSession(['admin', 'manager']);

header('Content-Type: application/json');
date_default_timezone_set('Africa/Harare');

$pdo = new PDO('sqlite:' . __DIR__ . '/../active.db');
$activationStatus = $pdo->query('SELECT COUNT(*) FROM software_keys WHERE is_used = 1')->fetchColumn();
if ((int) $activationStatus === 0) {
    echo json_encode(['success' => false, 'message' => 'Software not activated.']);
    exit;
}

$db = new PDO('sqlite:' . __DIR__ . '/../pos.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require_once __DIR__ . '/../manager_pin_helper.php';

$expenseId = isset($_GET['expense_id']) ? (int) $_GET['expense_id'] : 0;
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($method === 'GET') {
        if ($expenseId <= 0) {
            throw new Exception('expense_id is required.');
        }

        $row = loadReportEditableCashTransaction($db, $expenseId);
        $rowKind = reportCashTxKindFromRow($row);

        echo json_encode([
            'success' => true,
            'data' => [
                'expense_id' => (int) $row['id'],
                'amount' => reportCashTxDisplayAmount($row),
                'description' => (string) $row['description'],
                'created_at' => (string) $row['created_at'],
                'cashier_id' => (string) $row['cashier_id'],
                'row_kind' => $rowKind,
                'transaction_type' => (string) $row['type'],
            ],
        ]);
        exit;
    }

    if ($method !== 'POST') {
        throw new Exception('Unsupported method.');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        throw new Exception('Invalid JSON body.');
    }

    $expenseId = (int) ($body['expense_id'] ?? 0);
    if ($expenseId <= 0) {
        throw new Exception('expense_id is required.');
    }

    if (managerVoidPinRequiredForRole()) {
        $pin = trim((string) ($body['manager_pin'] ?? ''));
        if (!verifyManagerVoidPin($pin)) {
            throw new Exception(
                managerVoidPinIsConfigured()
                    ? 'Invalid manager PIN.'
                    : 'Manager void PIN is not set. Set it under Settings.'
            );
        }
    }

    $existing = loadReportEditableCashTransaction($db, $expenseId);
    $txnType = (string) $existing['type'];

    $amount = round((float) ($body['amount'] ?? 0), 2);
    $description = trim((string) ($body['description'] ?? ''));
    $createdAt = trim((string) ($body['created_at'] ?? ''));
    $cashierId = trim((string) ($body['cashier_id'] ?? ''));

    if ($amount <= 0) {
        throw new Exception('Amount must be greater than zero.');
    }
    if ($description === '') {
        throw new Exception('Description is required.');
    }
    if ($createdAt === '') {
        throw new Exception('Date is required.');
    }

    $ts = strtotime($createdAt);
    if ($ts === false) {
        throw new Exception('Invalid date format.');
    }
    $createdAtSql = date('Y-m-d H:i:s', $ts);
    $storedAmount = reportCashTxAmountForStorage($txnType, $amount);

    $stmt = $db->prepare('
        UPDATE cash_transactions
        SET amount = ?, description = ?, created_at = ?, cashier_id = ?
        WHERE id = ? AND type = ?
    ');
    $stmt->execute([$storedAmount, $description, $createdAtSql, $cashierId, $expenseId, $txnType]);

    echo json_encode([
        'success' => true,
        'data' => [
            'expense_id' => $expenseId,
            'amount' => $amount,
            'description' => $description,
            'created_at' => $createdAtSql,
            'row_kind' => reportCashTxKindFromRow([
                'type' => $txnType,
                'description' => $description,
            ]),
        ],
    ]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
