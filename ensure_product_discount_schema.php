<?php

/**
 * Adds discount / deal columns on `products` for older pos.db files.
 * Call ensureProductDiscountSchema($db) after opening pos.db.
 */
require_once __DIR__ . '/includes/product_discount_helper.php';