<?php
header('Content-Type: application/json');

require_once __DIR__ . '/inventory_price_helper.php';

// Database connection
try {
    $db = new PDO('sqlite:pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['action'])) {
        switch ($_POST['action']) {
            case 'add':
                try {
                    $price = floatval($_POST['price']);
                    $buyingPrice = inventory_parse_optional_buying_price($_POST['buying_price'] ?? null);
                    if ($buyingPrice === null && trim((string) ($_POST['buying_price'] ?? '')) !== '') {
                        echo json_encode(['success' => false, 'message' => 'Invalid cost / buying price']);
                        break;
                    }
                    $priceCheck = inventory_validate_product_prices($buyingPrice, $price);
                    if (!$priceCheck['ok']) {
                        echo json_encode(['success' => false, 'message' => $priceCheck['error']]);
                        break;
                    }

                    $stmt = $db->prepare("INSERT INTO products (name, quantity, price, buying_price, image_url) VALUES (?, ?, ?, ?, ?)");
                    $stmt->execute([$_POST['name'], $_POST['quantity'], $_POST['price'], $_POST['buying_price'], $_POST['image_url']]);
                    echo json_encode(['success' => true]);
                } catch (PDOException $e) {
                    echo json_encode(['success' => false, 'message' => 'Error adding product: ' . $e->getMessage()]);
                }
                break;

            case 'delete':
                try {
                    require_once __DIR__ . '/product_deletion_helper.php';
                    recordDeletedProductById(
                        $db,
                        (int) ($_POST['id'] ?? 0),
                        (string) ($_SESSION['username'] ?? 'Unknown'),
                        'inventory_actions'
                    );
                    $stmt = $db->prepare("DELETE FROM products WHERE id = ?");
                    $stmt->execute([$_POST['id']]);
                    echo json_encode(['success' => true]);
                } catch (PDOException $e) {
                    echo json_encode(['success' => false, 'message' => 'Error deleting product: ' . $e->getMessage()]);
                }
                break;

            default:
                echo json_encode(['success' => false, 'message' => 'Invalid action']);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'No action specified']);
    }
} else {
    echo json_encode(['success' => false, 'message' => 'Invalid request method']);
}
