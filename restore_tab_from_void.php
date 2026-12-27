<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not logged in']);
    exit;
}

require_once __DIR__ . '/tab_restore_helper.php';

if (!session_can_restore_tab_from_history()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Only managers and admins can restore tabs']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST required']);
    exit;
}

$payload = json_decode(file_get_contents('php://input'), true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$voidIds = [];
if (!empty($payload['void_ids']) && is_array($payload['void_ids'])) {
    $voidIds = $payload['void_ids'];
} elseif (isset($payload['void_id']) || isset($payload['void_transaction_id'])) {
    $voidIds = [(int) ($payload['void_id'] ?? $payload['void_transaction_id'] ?? 0)];
}

try {
    $db = new PDO('sqlite:pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    require_once __DIR__ . '/recipe_stock_helper.php';
    configureSqlitePdo($db);

    $actor = trim((string) ($_SESSION['username'] ?? ''));

    if (count($voidIds) <= 1) {
        $voidId = (int) ($voidIds[0] ?? 0);
        if ($voidId <= 0) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid history entry']);
            exit;
        }
        $result = restore_tab_from_void_transaction($db, $voidId, $actor);
        if (!$result['ok']) {
            http_response_code(400);
        }
        echo json_encode($result);
        exit;
    }

    $result = restore_tabs_from_void_transactions_bulk($db, $voidIds, $actor);
    if (!$result['ok']) {
        http_response_code(400);
    }
    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
}
