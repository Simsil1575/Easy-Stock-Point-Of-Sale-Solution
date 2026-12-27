<?php
/**
 * Tab line-item action permissions (info.db): edit, delete, flag for void.
 */

const TAB_ITEM_FEATURE_DEFS = [
    'edit' => ['label' => 'Edit quantity', 'default_allow' => 1, 'default_pin' => 1],
    'delete' => ['label' => 'Delete line', 'default_allow' => 1, 'default_pin' => 1],
    'flag' => ['label' => 'Flag for void', 'default_allow' => 1, 'default_pin' => 0],
];

function getTabItemPermissionsDb(): PDO
{
    $path = __DIR__ . DIRECTORY_SEPARATOR . 'info.db';
    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    ensureTabItemPermissionsSchema($db);

    return $db;
}

function ensureTabItemPermissionsSchema(PDO $db): void
{
    $db->exec('CREATE TABLE IF NOT EXISTS tab_item_permissions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        allow_edit BOOLEAN NOT NULL DEFAULT 1,
        allow_delete BOOLEAN NOT NULL DEFAULT 1,
        allow_flag BOOLEAN NOT NULL DEFAULT 1,
        require_pin_edit BOOLEAN NOT NULL DEFAULT 1,
        require_pin_delete BOOLEAN NOT NULL DEFAULT 1,
        require_pin_flag BOOLEAN NOT NULL DEFAULT 0
    )');

    foreach (array_keys(TAB_ITEM_FEATURE_DEFS) as $key) {
        foreach (['allow_', 'require_pin_'] as $prefix) {
            $col = $prefix . $key;
            try {
                $default = $prefix === 'allow_'
                    ? (int) TAB_ITEM_FEATURE_DEFS[$key]['default_allow']
                    : (int) TAB_ITEM_FEATURE_DEFS[$key]['default_pin'];
                $db->exec("ALTER TABLE tab_item_permissions ADD COLUMN {$col} BOOLEAN NOT NULL DEFAULT {$default}");
            } catch (PDOException $e) {
                // column exists
            }
        }
    }

    $count = (int) $db->query('SELECT COUNT(*) FROM tab_item_permissions')->fetchColumn();
    if ($count < 1) {
        $defaults = tabItemPermissionsDefaults();
        $cols = array_keys($defaults);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $db->prepare('INSERT INTO tab_item_permissions (' . implode(', ', $cols) . ') VALUES (' . $placeholders . ')');
        $stmt->execute(array_values($defaults));
    }
}

function tabItemPermissionsDefaults(): array
{
    $defaults = [];
    foreach (TAB_ITEM_FEATURE_DEFS as $key => $def) {
        $defaults['allow_' . $key] = (int) $def['default_allow'];
        $defaults['require_pin_' . $key] = (int) $def['default_pin'];
    }

    return $defaults;
}

function loadTabItemPermissions(): array
{
    $defaults = tabItemPermissionsDefaults();
    try {
        $db = getTabItemPermissionsDb();
        $row = $db->query('SELECT * FROM tab_item_permissions LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $defaults;
        }
        $out = [];
        foreach ($defaults as $col => $defaultVal) {
            $out[$col] = array_key_exists($col, $row) ? (int) $row[$col] : $defaultVal;
        }

        return $out;
    } catch (Throwable $e) {
        return $defaults;
    }
}

function saveTabItemPermissionsFromPost(array $post): void
{
    $db = getTabItemPermissionsDb();
    $values = [];
    $sets = [];
    foreach (array_keys(TAB_ITEM_FEATURE_DEFS) as $key) {
        $allowCol = 'allow_' . $key;
        $pinCol = 'require_pin_' . $key;
        $values[$allowCol] = isset($post[$allowCol]) ? 1 : 0;
        $values[$pinCol] = isset($post[$pinCol]) ? 1 : 0;
        $sets[] = "{$allowCol} = :{$allowCol}";
        $sets[] = "{$pinCol} = :{$pinCol}";
    }

    $stmt = $db->prepare('UPDATE tab_item_permissions SET ' . implode(', ', $sets) . ' WHERE id = 1');
    $stmt->execute($values);
}

function tabItemFeatureIsAllowed(string $featureKey, ?array $permissions = null): bool
{
    if (!array_key_exists($featureKey, TAB_ITEM_FEATURE_DEFS)) {
        return false;
    }
    $permissions = $permissions ?? loadTabItemPermissions();

    return !empty($permissions['allow_' . $featureKey]);
}

function tabItemFeatureRequiresManagerPin(string $featureKey, ?string $role = null): bool
{
    if (!array_key_exists($featureKey, TAB_ITEM_FEATURE_DEFS)) {
        return false;
    }

    if ($role === null) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
    } else {
        $role = strtolower(trim($role));
    }

    if (in_array($role, ['manager', 'admin'], true)) {
        return false;
    }

    $permissions = loadTabItemPermissions();

    return !empty($permissions['require_pin_' . $featureKey]);
}
