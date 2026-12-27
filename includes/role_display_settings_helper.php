<?php

declare(strict_types=1);

/**
 * Per-role display: cash-up expected amounts and daily report summary cards.
 */

function ensureRoleDisplaySettingsColumns(PDO $db): void
{
    static $done = [];
    $key = spl_object_id($db);
    if (isset($done[$key])) {
        return;
    }

    foreach ([
        'ALTER TABLE product_settings ADD COLUMN cashup_hide_expected_role_admin INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN cashup_hide_expected_role_manager INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN cashup_hide_expected_role_cashier INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN report_hide_stats_role_admin INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN report_hide_stats_role_manager INTEGER NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN report_hide_stats_role_cashier INTEGER NOT NULL DEFAULT 0',
    ] as $sql) {
        try {
            $db->exec($sql);
        } catch (PDOException $e) {
            // Column may already exist.
        }
    }

    $done[$key] = true;
}

/**
 * @return array{
 *   cashup_hide_expected_admin: int,
 *   cashup_hide_expected_manager: int,
 *   cashup_hide_expected_cashier: int,
 *   report_hide_stats_admin: int,
 *   report_hide_stats_manager: int,
 *   report_hide_stats_cashier: int
 * }
 */
function loadRoleDisplaySettings(PDO $db): array
{
    ensureRoleDisplaySettingsColumns($db);

    $row = $db->query(
        'SELECT cashup_hide_expected_role_admin, cashup_hide_expected_role_manager, cashup_hide_expected_role_cashier,
                report_hide_stats_role_admin, report_hide_stats_role_manager, report_hide_stats_role_cashier
         FROM product_settings LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    return [
        'cashup_hide_expected_admin' => (int) ($row['cashup_hide_expected_role_admin'] ?? 0),
        'cashup_hide_expected_manager' => (int) ($row['cashup_hide_expected_role_manager'] ?? 0),
        'cashup_hide_expected_cashier' => (int) ($row['cashup_hide_expected_role_cashier'] ?? 0),
        'report_hide_stats_admin' => (int) ($row['report_hide_stats_role_admin'] ?? 0),
        'report_hide_stats_manager' => (int) ($row['report_hide_stats_role_manager'] ?? 0),
        'report_hide_stats_cashier' => (int) ($row['report_hide_stats_role_cashier'] ?? 0),
    ];
}

function normalizeRoleDisplayRole(string $role): string
{
    $role = strtolower(trim($role));
    if ($role === 'default' || $role === 'hubbly') {
        return 'cashier';
    }
    if ($role === 'waitress') {
        return 'cashier';
    }
    return $role;
}

function cashupHideExpectedForRole(array $settings, string $role): bool
{
    $role = normalizeRoleDisplayRole($role);
    $map = [
        'admin' => !empty($settings['cashup_hide_expected_admin']),
        'manager' => !empty($settings['cashup_hide_expected_manager']),
        'cashier' => !empty($settings['cashup_hide_expected_cashier']),
    ];

    return $map[$role] ?? false;
}

function reportHideStatsForRole(array $settings, string $role): bool
{
    $role = normalizeRoleDisplayRole($role);
    $map = [
        'admin' => !empty($settings['report_hide_stats_admin']),
        'manager' => !empty($settings['report_hide_stats_manager']),
        'cashier' => !empty($settings['report_hide_stats_cashier']),
    ];

    return $map[$role] ?? false;
}

function cashupHideExpectedForSession(PDO $db): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $settings = loadRoleDisplaySettings($db);
    $role = (string) ($_SESSION['role'] ?? '');

    return cashupHideExpectedForRole($settings, $role);
}

function reportHideStatsForSession(PDO $db): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $settings = loadRoleDisplaySettings($db);
    $role = (string) ($_SESSION['role'] ?? '');

    return reportHideStatsForRole($settings, $role);
}