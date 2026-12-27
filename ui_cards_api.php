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

$role = strtolower((string) $_SESSION['role']);
$userId = (string) $_SESSION['user_id'];
$action = (string) ($_POST['action'] ?? '');
$scope = trim((string) ($_POST['scope'] ?? ''));
$cardIds = array_values(array_filter(array_map('strval', (array) ($_POST['card_ids'] ?? []))));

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

    $pinGate = uiCardsAssertCustomizeUnlocked($role, $scope);
    if ($pinGate !== null) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => $pinGate]);
        exit;
    }

    if ($action === 'reorder') {
        if ($cardIds === []) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'No card order provided.']);
            exit;
        }
        $count = uiSaveCardOrder($infoDb, $scope, $cardIds);
        echo json_encode(['ok' => true, 'message' => 'Card order saved.', 'count' => $count]);
        exit;
    }

    if ($action === 'reset') {
        $result = uiResetCardsToDefault($infoDb, $scope);
        echo json_encode([
            'ok' => true,
            'message' => 'Cards reset to default.',
            'order_cleared' => $result['order_cleared'],
            'hidden_cleared' => $result['hidden_cleared'],
        ]);
        exit;
    }

    if ($cardIds === []) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Select at least one card.']);
        exit;
    }

    if ($action === 'hide') {
        $count = uiHideCards($infoDb, $scope, $cardIds);
        echo json_encode(['ok' => true, 'message' => $count . ' card(s) hidden.', 'count' => $count]);
        exit;
    }
    if ($action === 'show') {
        $count = uiShowCards($infoDb, $scope, $cardIds);
        echo json_encode(['ok' => true, 'message' => $count . ' card(s) shown.', 'count' => $count]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid action.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
