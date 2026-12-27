<?php
session_start();
date_default_timezone_set('Africa/Harare');

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'], $_SESSION['role'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Not authenticated.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed.']);
    exit;
}

require_once __DIR__ . '/ui_cards_helper.php';
require_once __DIR__ . '/manager_pin_helper.php';

$role = strtolower((string) $_SESSION['role']);
$userId = (string) $_SESSION['user_id'];

$payload = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$scope = trim((string) ($payload['scope'] ?? ''));
$pin = trim((string) ($payload['manager_pin'] ?? ''));

if ($scope === '' || !in_array(uiBaseScope($scope), uiAllCardScopes(), true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid scope.']);
    exit;
}

try {
    $infoDb = new PDO('sqlite:' . __DIR__ . '/info.db');
    $infoDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if (!uiCanCustomizeScope($role, $scope, $infoDb, $userId)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Not allowed.']);
        exit;
    }

    if (!uiCardsCustomizeRequiresManagerPin($role)) {
        uiCardsSetCustomizeUnlocked($scope);
        echo json_encode(['ok' => true, 'message' => 'Customize mode allowed.']);
        exit;
    }

    $pinError = managerVoidPinErrorMessage($pin);
    if ($pinError !== null) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => $pinError]);
        exit;
    }

    uiCardsSetCustomizeUnlocked($scope);
    echo json_encode(['ok' => true, 'message' => 'Manager PIN accepted.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Could not unlock customize mode.']);
}