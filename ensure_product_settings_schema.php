<?php

declare(strict_types=1);

/**
 * Ensure product_settings has all columns expected by the current application code.
 * Safe to run repeatedly (ALTER failures for existing columns are ignored).
 */
function ensureProductSettingsSchema(PDO $db): void
{
    static $done = [];
    $key = spl_object_id($db);
    if (isset($done[$key])) {
        return;
    }

    $root = __DIR__;
    $loads = [
        $root . '/pole_display_settings_helper.php' => 'ensurePoleDisplaySettingsColumns',
        $root . '/includes/product_display_settings_helper.php' => 'ensureProductDisplaySettingsColumns',
        $root . '/touch_keyboard_settings_helper.php' => 'ensureTouchKeyboardSettingsColumn',
        $root . '/inactivity_settings_helper.php' => 'ensureInactivitySettingsColumns',
        $root . '/includes/role_display_settings_helper.php' => 'ensureRoleDisplaySettingsColumns',
        $root . '/credit_interest_helper.php' => 'ensureCreditInterestSchema',
        $root . '/cashier_credit_account_helper.php' => null,
        $root . '/tab_balance_helper.php' => null,
    ];

    foreach ($loads as $path => $fn) {
        if (!is_file($path)) {
            continue;
        }
        require_once $path;
        if ($fn !== null && function_exists($fn)) {
            $fn($db);
        }
    }

    if (function_exists('ensure_cashier_pos_account_permission_columns')) {
        ensure_cashier_pos_account_permission_columns($db);
    }
    if (function_exists('ensure_cashier_allow_credit_account_payments_column')) {
        ensure_cashier_allow_credit_account_payments_column($db);
    }
    if (function_exists('ensure_cashier_pos_create_account_pin_columns')) {
        ensure_cashier_pos_create_account_pin_columns($db);
    }
    if (function_exists('ensure_waitress_can_take_tab_payments_column')) {
        ensure_waitress_can_take_tab_payments_column($db);
    }
    if (function_exists('ensure_cashier_can_take_account_payments_column')) {
        ensure_cashier_can_take_account_payments_column($db);
    }

    foreach ([
        'ALTER TABLE product_settings ADD COLUMN hide_available_quantity BOOLEAN NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN skip_stock_checks BOOLEAN NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN enable_cashback_section BOOLEAN NOT NULL DEFAULT 1',
        'ALTER TABLE product_settings ADD COLUMN time_inputs_use_business_hours BOOLEAN NOT NULL DEFAULT 1',
        'ALTER TABLE product_settings ADD COLUMN use_qz_tray BOOLEAN NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN kitchen_printer_ip TEXT',
        'ALTER TABLE product_settings ADD COLUMN kitchen_printer_port INTEGER NOT NULL DEFAULT 9100',
        'ALTER TABLE product_settings ADD COLUMN kitchen_printer_enabled BOOLEAN NOT NULL DEFAULT 1',
        'ALTER TABLE product_settings ADD COLUMN receipt_paper_width_mm INTEGER NOT NULL DEFAULT 58',
        'ALTER TABLE product_settings ADD COLUMN gratuity_percent REAL NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN gratuity_default_enabled INTEGER NOT NULL DEFAULT 1',
        'ALTER TABLE product_settings ADD COLUMN gratuity_default_include_in_total INTEGER NOT NULL DEFAULT 1',
        'ALTER TABLE product_settings ADD COLUMN drawer_open_on_checkout TEXT NOT NULL DEFAULT \'on_ok\'',
        'ALTER TABLE product_settings ADD COLUMN show_reverse_transaction BOOLEAN NOT NULL DEFAULT 1',
        'ALTER TABLE product_settings ADD COLUMN admin_edit_report_amounts BOOLEAN NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN cashier_cashup_require_on_hand BOOLEAN NOT NULL DEFAULT 0',
    ] as $sql) {
        try {
            $db->exec($sql);
        } catch (PDOException $e) {
            // Column may already exist.
        }
    }

    $done[$key] = true;
}