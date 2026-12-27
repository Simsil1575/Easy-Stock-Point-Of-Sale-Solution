<?php

declare(strict_types=1);

session_start();

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/receipt_printer_helper.php';

$selectedPort = trim((string) ($_GET['selected'] ?? ''));
$ports = receipt_printer_port_options($selectedPort, true);

$list = [];
foreach ($ports as $value => $label) {
    $optionValue = is_int($value) ? $label : $value;
    $optionLabel = is_int($value) ? $label : $label;
    $list[] = [
        'value' => $optionValue,
        'label' => $optionLabel,
    ];
}

echo json_encode([
    'success' => true,
    'ports' => $list,
    'selected' => $selectedPort,
], JSON_UNESCAPED_UNICODE);