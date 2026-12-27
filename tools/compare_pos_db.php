<?php
$root = dirname(__DIR__);
foreach (['admin/pos.db' => $root . '/admin/pos.db', 'root/pos.db' => $root . '/pos.db'] as $label => $path) {
    echo "=== $label ($path) ===\n";
    try {
        $db = new PDO('sqlite:' . $path);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $n = (int) $db->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
        echo "OK tables: $n\n";
    } catch (Throwable $e) {
        echo "FAIL: " . $e->getMessage() . "\n";
    }
}