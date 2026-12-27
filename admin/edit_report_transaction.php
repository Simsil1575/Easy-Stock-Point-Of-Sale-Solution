<?php

require_once __DIR__ . '/../cashier_helper.php';
require_once __DIR__ . '/../recipe_stock_helper.php';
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
configureSqlitePdo($db);
require_once __DIR__ . '/../includes/report_transaction_edit_lib.php';
require_once __DIR__ . '/../manager_pin_helper.php';

$orderId = isset($_GET['order_id']) ? (int) $_GET['order_id'] : 0;
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($method === 'GET') {
        if ($orderId <= 0) {
            throw new Exception('order_id is required.');
        }
        $data = reportTransactionFetchForEdit($db, $orderId);
        echo json_encode(['success' => true, 'data' => $data]);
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
    $orderId = (int) ($body['order_id'] ?? 0);
    if ($orderId <= 0) {
        throw new Exception('order_id is required.');
    }

    // Same PIN / role rules as void/delete: admins skip; others use manager void PIN.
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

    $editor = (string) ($_SESSION['username'] ?? 'Unknown');
    $result = reportTransactionSaveEdit($db, $orderId, $body, $editor);
    echo json_encode(['success' => true, 'data' => $result]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
