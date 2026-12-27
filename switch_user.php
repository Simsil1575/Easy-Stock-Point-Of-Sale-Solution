<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!isset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Not logged in']);
    exit;
}

$payload = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$targetUserId = (int) ($payload['user_id'] ?? 0);
$passwordPlain = (string) ($payload['password'] ?? '');

if ($targetUserId <= 0 || $passwordPlain === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Select a user and enter their password']);
    exit;
}

$currentRole = strtolower((string) $_SESSION['role']);
$oldUsername = (string) $_SESSION['username'];

try {
    $userDbFile = realpath(__DIR__ . '/user.db');
    if ($userDbFile === false) {
        throw new RuntimeException('User database not found');
    }
    $userDb = new PDO('sqlite:' . $userDbFile);
    $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $userDb->prepare('SELECT id, username, password_hash, role FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $targetUserId]);
    $targetUser = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$targetUser) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'User not found']);
        exit;
    }

    if (strtolower((string) $targetUser['role']) !== $currentRole) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'You can only switch to another ' . $currentRole . ' account']);
        exit;
    }

    $passwordHash = md5($passwordPlain);
    if (!hash_equals((string) $targetUser['password_hash'], $passwordHash)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Incorrect password']);
        exit;
    }

    if ((int) $targetUser['id'] === (int) $_SESSION['user_id']) {
        echo json_encode([
            'ok' => true,
            'username' => $targetUser['username'],
            'role' => $targetUser['role'],
            'unchanged' => true,
        ]);
        exit;
    }

    $posDbFile = realpath(__DIR__ . '/pos.db');
    if ($posDbFile !== false) {
        $posDb = new PDO('sqlite:' . $posDbFile);
        $posDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $logStmt = $posDb->prepare('INSERT INTO user_log (user_id, action_type) VALUES (:username, :action)');
        if ($oldUsername !== '') {
            $logStmt->execute([':username' => $oldUsername, ':action' => 'logout']);
        }
        $logStmt->execute([':username' => $targetUser['username'], ':action' => 'login']);
    }

    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $targetUser['id'];
    $_SESSION['username'] = (string) $targetUser['username'];
    $_SESSION['role'] = (string) $targetUser['role'];

    if (function_exists('app_refresh_trusted_offset_if_needed')) {
        app_refresh_trusted_offset_if_needed(true);
    }

    echo json_encode([
        'ok' => true,
        'username' => $targetUser['username'],
        'role' => $targetUser['role'],
    ]);
} catch (Throwable $e) {
    error_log('switch_user failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not switch user. Please try again.']);
}