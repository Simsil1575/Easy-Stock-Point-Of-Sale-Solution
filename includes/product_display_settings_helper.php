<?php

/**
 * Shared product_settings flags for dashboard and stock tracking display.
 */

function ensureProductDisplaySettingsColumns(PDO $pdo): void
{
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key])) {
        return;
    }

    foreach ([
        'ALTER TABLE product_settings ADD COLUMN show_all_products BOOLEAN NOT NULL DEFAULT 0',
        'ALTER TABLE product_settings ADD COLUMN stock_tracking_group_by_product INTEGER NOT NULL DEFAULT 1',
    ] as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // Column may already exist.
        }
    }

    try {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM product_settings WHERE id = 1')->fetchColumn();
        if ($count === 0) {
            $pdo->exec(
                'INSERT INTO product_settings (id, show_all_products, stock_tracking_group_by_product, default_print_receipt)
                 VALUES (1, 0, 1, 0)'
            );
        }
    } catch (PDOException $e) {
        try {
            $count = (int) $pdo->query('SELECT COUNT(*) FROM product_settings')->fetchColumn();
            if ($count === 0) {
                $pdo->exec(
                    'INSERT INTO product_settings (show_all_products, stock_tracking_group_by_product, default_print_receipt)
                     VALUES (0, 1, 0)'
                );
            }
        } catch (PDOException $e2) {
            error_log('ensureProductDisplaySettingsColumns: ' . $e2->getMessage());
        }
    }

    $done[$key] = true;
}

/**
 * @return array{show_all_products: int, stock_tracking_group_by_product: int}
 */
function loadProductDisplaySettings(PDO $pdo): array
{
    ensureProductDisplaySettingsColumns($pdo);

    $row = $pdo->query(
        'SELECT show_all_products, stock_tracking_group_by_product FROM product_settings LIMIT 1'
    )->fetch(PDO::FETCH_ASSOC);

    return [
        'show_all_products' => (int) ($row['show_all_products'] ?? 0),
        'stock_tracking_group_by_product' => (int) ($row['stock_tracking_group_by_product'] ?? 1),
    ];
}

function stockTrackingDefaultViewFromSettings(?PDO $pdo = null): string
{
    if (!$pdo instanceof PDO) {
        try {
            $pdo = new PDO('sqlite:' . dirname(__DIR__) . '/pos.db');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (PDOException $e) {
            return 'product';
        }
    }

    $settings = loadProductDisplaySettings($pdo);

    return !empty($settings['stock_tracking_group_by_product']) ? 'product' : 'detail';
}
