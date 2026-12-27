<?php
/**
 * Recipe & Combo Management Schema Migration
 * Creates tables for recipes, recipe ingredients, combos, and combo items
 */

function ensureRecipeSchema($db) {
    try {
        // 1. Create recipes table
        $db->exec("CREATE TABLE IF NOT EXISTS recipes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            product_id INTEGER,
            description TEXT,
            yield_quantity DECIMAL(10, 2) NOT NULL DEFAULT 1,
            active INTEGER NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE SET NULL
        )");

        // 2. Create recipe_ingredients table
        $db->exec("CREATE TABLE IF NOT EXISTS recipe_ingredients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            recipe_id INTEGER NOT NULL,
            ingredient_product_id INTEGER NOT NULL,
            quantity_required DECIMAL(10, 4) NOT NULL,
            unit TEXT NOT NULL DEFAULT 'pieces',
            FOREIGN KEY (recipe_id) REFERENCES recipes(id) ON DELETE CASCADE,
            FOREIGN KEY (ingredient_product_id) REFERENCES products(id) ON DELETE CASCADE
        )");

        // 3. Create combos table
        $db->exec("CREATE TABLE IF NOT EXISTS combos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT,
            combo_price DECIMAL(10, 2) NOT NULL,
            discount_percentage DECIMAL(5, 2) DEFAULT 0,
            active INTEGER NOT NULL DEFAULT 1,
            image_url TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        // 4. Create combo_items table
        $db->exec("CREATE TABLE IF NOT EXISTS combo_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            combo_id INTEGER NOT NULL,
            product_id INTEGER NOT NULL,
            quantity INTEGER NOT NULL DEFAULT 1,
            FOREIGN KEY (combo_id) REFERENCES combos(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        )");

        // 5. Create recipe_ingredient_usage table for audit logging
        $db->exec("CREATE TABLE IF NOT EXISTS recipe_ingredient_usage (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            recipe_id INTEGER NOT NULL,
            transaction_id INTEGER,
            ingredient_product_id INTEGER NOT NULL,
            quantity_deducted DECIMAL(10, 4) NOT NULL,
            deducted_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            deducted_by TEXT,
            FOREIGN KEY (recipe_id) REFERENCES recipes(id),
            FOREIGN KEY (ingredient_product_id) REFERENCES products(id)
        )");

        // Create indexes for better performance
        $db->exec("CREATE INDEX IF NOT EXISTS idx_recipes_product_id ON recipes(product_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_recipes_active ON recipes(active)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_recipe_ingredients_recipe_id ON recipe_ingredients(recipe_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_recipe_ingredients_product_id ON recipe_ingredients(ingredient_product_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_combos_active ON combos(active)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_combo_items_combo_id ON combo_items(combo_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_combo_items_product_id ON combo_items(product_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_recipe_usage_recipe_id ON recipe_ingredient_usage(recipe_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS idx_recipe_usage_transaction_id ON recipe_ingredient_usage(transaction_id)");

        return true;
    } catch (Exception $e) {
        error_log("Recipe schema migration error: " . $e->getMessage());
        return false;
    }
}

// If this file is accessed directly, run the migration
if (basename(__FILE__) == basename($_SERVER['PHP_SELF'])) {
    try {
        $db = new PDO('sqlite:pos.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        if (ensureRecipeSchema($db)) {
            echo "Recipe & Combo schema created/verified successfully!";
        } else {
            echo "Error creating schema. Check error logs.";
        }
    } catch (PDOException $e) {
        echo "Database connection error: " . $e->getMessage();
    }
}
