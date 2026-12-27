<?php

declare(strict_types=1);

session_start();
date_default_timezone_set('Africa/Harare');
header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$request = json_decode((string) file_get_contents('php://input'), true);
$receipt = [];
if (is_array($request)) {
    $receipt = is_array($request['receipt'] ?? null) ? $request['receipt'] : $request;
}

if (empty($receipt['is_cashup_report']) && empty($receipt['is_cashup_master_report'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Not a cash up receipt']);
    exit;
}

require_once __DIR__ . '/includes/cashup_email_helper.php';

try {
    $result = sendCashupReceiptEmail($receipt, (string) $_SESSION['username']);
} catch (Throwable $e) {
    error_log('send_cashup_email: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Email sending failed: ' . $e->getMessage()]);
    exit;
}

if (empty($result['success']) && empty($result['skipped'])) {
    http_response_code(500);
}

echo json_encode($result);
