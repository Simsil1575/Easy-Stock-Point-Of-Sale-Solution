<?php

require_once __DIR__ . '/cashier_helper.php';

const CASHIER_POS_ACCOUNT_PERMISSION_COLUMNS = [
    'cashier_allow_credit_account_payments' => 1,
    'cashier_allow_laybye_payments' => 1,
    'cashier_allow_medical_aid_payments' => 1,
];

/** Require manager void PIN for credit on account / add to tab (and new accounts) on the POS. */
const CASHIER_POS_CREATE_ACCOUNT_PIN_COLUMNS = [
    'cashier_require_pin_create_credit_account' => 0,
    'cashier_require_pin_create_tab_account' => 0,
];

function ensure_cashier_pos_account_permission_columns(PDO $db): void
{
    foreach (CASHIER_POS_ACCOUNT_PERMISSION_COLUMNS as $column => $default) {
        try {
            $db->exec("ALTER TABLE product_settings ADD COLUMN {$column} BOOLEAN NOT NULL DEFAULT {$default}");
        } catch (PDOException $e) {
            // Column already exists
        }
    }
}

function ensure_cashier_allow_credit_account_payments_column(PDO $db): void
{
    ensure_cashier_pos_account_permission_columns($db);
}

function ensure_cashier_pos_create_account_pin_columns(PDO $db): void
{
    foreach (CASHIER_POS_CREATE_ACCOUNT_PIN_COLUMNS as $column => $default) {
        try {
            $db->exec("ALTER TABLE product_settings ADD COLUMN {$column} BOOLEAN NOT NULL DEFAULT {$default}");
        } catch (PDOException $e) {
            // Column already exists
        }
    }
}

function cashier_pos_create_account_pin_enabled(PDO $db, string $column): bool
{
    if (!array_key_exists($column, CASHIER_POS_CREATE_ACCOUNT_PIN_COLUMNS)) {
        return false;
    }
    ensure_cashier_pos_create_account_pin_columns($db);
    try {
        $row = $db->query("SELECT {$column} FROM product_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $default = (int) CASHIER_POS_CREATE_ACCOUNT_PIN_COLUMNS[$column];
        return (int) ($row[$column] ?? $default) === 1;
    } catch (PDOException $e) {
        return false;
    }
}

function pos_create_account_requires_manager_pin_for_session(PDO $db, string $column): bool
{
    if (!array_key_exists($column, CASHIER_POS_CREATE_ACCOUNT_PIN_COLUMNS)) {
        return false;
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
    if (in_array($role, ['manager', 'admin'], true)) {
        return false;
    }
    return cashier_pos_create_account_pin_enabled($db, $column);
}

function cashier_session_requires_pin_create_credit_account(PDO $db): bool
{
    return pos_create_account_requires_manager_pin_for_session($db, 'cashier_require_pin_create_credit_account');
}

function cashier_session_requires_pin_create_tab_account(PDO $db): bool
{
    return pos_create_account_requires_manager_pin_for_session($db, 'cashier_require_pin_create_tab_account');
}

/**
 * Enforce manager PIN for create-account API when the setting is on (JSON response).
 *
 * @param array<string, mixed> $data Decoded request body
 */
function enforce_cashier_create_account_manager_pin(PDO $db, string $column, array $data): void
{
    if (!pos_create_account_requires_manager_pin_for_session($db, $column)) {
        return;
    }
    require_once __DIR__ . '/manager_pin_helper.php';
    $pin = trim((string) ($data['manager_pin'] ?? ''));
    $err = managerVoidPinErrorMessage($pin);
    if ($err !== null) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => $err]);
        exit;
    }
}

function cashier_pos_account_permission_enabled(PDO $db, string $column): bool
{
    if (!array_key_exists($column, CASHIER_POS_ACCOUNT_PERMISSION_COLUMNS)) {
        return true;
    }
    ensure_cashier_pos_account_permission_columns($db);
    try {
        $row = $db->query("SELECT {$column} FROM product_settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $default = (int) CASHIER_POS_ACCOUNT_PERMISSION_COLUMNS[$column];
        return (int) ($row[$column] ?? $default) === 1;
    } catch (PDOException $e) {
        return (int) CASHIER_POS_ACCOUNT_PERMISSION_COLUMNS[$column] === 1;
    }
}

function cashier_allow_credit_account_payments_enabled(PDO $db): bool
{
    return cashier_pos_account_permission_enabled($db, 'cashier_allow_credit_account_payments');
}

function cashier_allow_laybye_payments_enabled(PDO $db): bool
{
    return cashier_pos_account_permission_enabled($db, 'cashier_allow_laybye_payments');
}

function cashier_allow_medical_aid_payments_enabled(PDO $db): bool
{
    return cashier_pos_account_permission_enabled($db, 'cashier_allow_medical_aid_payments');
}

function cashier_session_may_use_pos_account_option(PDO $db, string $column): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
    if (in_array($role, ['admin', 'manager'], true)) {
        return true;
    }
    if ($role === 'cashier') {
        return cashier_pos_account_permission_enabled($db, $column);
    }

    return true;
}

function cashier_session_may_use_credit_account(PDO $db): bool
{
    return cashier_session_may_use_pos_account_option($db, 'cashier_allow_credit_account_payments');
}

function cashier_session_may_use_laybye(PDO $db): bool
{
    return cashier_session_may_use_pos_account_option($db, 'cashier_allow_laybye_payments');
}

function cashier_session_may_use_medical_aid(PDO $db): bool
{
    return cashier_session_may_use_pos_account_option($db, 'cashier_allow_medical_aid_payments');
}

function require_cashier_credit_account_allowed(PDO $db): void
{
    if (!cashier_session_may_use_credit_account($db)) {
        denyApiForbidden('Credit account payments are disabled for cashiers');
    }
}

function require_cashier_laybye_allowed(PDO $db): void
{
    if (!cashier_session_may_use_laybye($db)) {
        denyApiForbidden('Lay-bye payments are disabled for cashiers');
    }
}

function require_cashier_medical_aid_allowed(PDO $db): void
{
    if (!cashier_session_may_use_medical_aid($db)) {
        denyApiForbidden('Medical aid payments are disabled for cashiers');
    }
}
