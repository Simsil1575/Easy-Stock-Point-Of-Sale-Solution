<?php
require_once __DIR__ . '/../cashier_helper.php';
requireApiSession(['admin', 'manager']);

header('Content-Type: application/json');

try {
    $dbPath = __DIR__ . '/../pos.db';
    $db = new PDO('sqlite:' . $dbPath);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA busy_timeout = 5000');

    // Handle both GET and POST requests
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $data = json_decode(file_get_contents('php://input'), true);
        $id = $data['id'] ?? null;
    } else {
        $id = $_GET['id'] ?? null;
    }

    // Validate ID
    if (!$id || !is_numeric($id)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid Product ID']);
        exit;
    }

    $productId = (int) $id;

    $stmt = $db->prepare('SELECT image_url FROM products WHERE id = ? LIMIT 1');
    $stmt->execute([$productId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row && !empty($row['image_url'])) {
        $imagePath = __DIR__ . '/../products/' . $row['image_url'];
        if (file_exists($imagePath) && basename($imagePath) !== 'default.png' && strpos($imagePath, 'default.png') === false) {
            unlink($imagePath);
        }
    }

    require_once __DIR__ . '/../product_deletion_helper.php';
    recordDeletedProductById(
        $db,
        $productId,
        (string) ($_SESSION['username'] ?? 'Unknown'),
        'delete_api'
    );

    $stmt = $db->prepare('DELETE FROM products WHERE id = ?');
    $stmt->execute([$productId]);

    $checkStmt = $db->prepare('SELECT COUNT(*) FROM products WHERE id = ?');
    $checkStmt->execute([$productId]);
    $remaining = (int) $checkStmt->fetchColumn();

    if ($remaining === 0) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            echo json_encode(['success' => true]);
            exit;
        }
        header('Location: inventory?delete=success');
        exit;
    }

    throw new Exception('Product still exists in database');
} catch (Exception $e) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
    header('Location: inventory?delete=error');
    exit;
}
