<?php
declare(strict_types=1);

/** @var string $sidebarSwitchApiBase path prefix to site root (e.g. '' or '../') */

$sidebarSwitchUsers = [];
$sidebarSwitchCanSwitch = false;
$sidebarSwitchOtherCount = 0;
$sidebarSwitchRole = '';
$sidebarSwitchCurrentUserId = 0;

if (!isset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'])) {
    return;
}

if (!isset($sidebarSwitchApiBase)) {
    $sidebarSwitchApiBase = '../';
}

$sidebarSwitchApiBase = (string) $sidebarSwitchApiBase;
$sidebarSwitchRole = strtolower((string) $_SESSION['role']);
$sidebarSwitchCurrentUserId = (int) $_SESSION['user_id'];

try {
    $userDbFile = realpath(dirname(__DIR__) . '/user.db');
    if ($userDbFile !== false) {
        $switchDb = new PDO('sqlite:' . $userDbFile);
        $switchDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $switchStmt = $switchDb->prepare(
            'SELECT id, username, role FROM users WHERE LOWER(role) = :role ORDER BY username COLLATE NOCASE ASC'
        );
        $switchStmt->execute([':role' => $sidebarSwitchRole]);
        $sidebarSwitchUsers = $switchStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
} catch (Throwable $e) {
    error_log('sidebar_user_switch user list: ' . $e->getMessage());
}

foreach ($sidebarSwitchUsers as $switchUserRow) {
    if ((int) ($switchUserRow['id'] ?? 0) !== $sidebarSwitchCurrentUserId) {
        $sidebarSwitchOtherCount++;
    }
}

$sidebarSwitchCanSwitch = $sidebarSwitchOtherCount > 0;