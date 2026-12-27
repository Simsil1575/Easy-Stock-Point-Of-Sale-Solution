<?php
session_start();
header('Content-Type: application/json');
date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    echo json_encode(['error' => 'Not authenticated']);
    exit();
}

$cashierUsername = $_GET['cashier'] ?? '';
if ($cashierUsername === '') {
    echo json_encode(['error' => 'No cashier specified']);
    exit();
}

try {
    $db = new PDO('sqlite:../pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    require_once __DIR__ . '/../includes/cashup_last_period_helper.php';
    echo json_encode(getLastCashupPeriodEndForCashier($db, $cashierUsername));
} catch (Exception $e) {
    echo json_encode(['error' => $e->getMessage(), 'has_data' => false]);
}
