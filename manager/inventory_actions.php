<?php
header('Content-Type: application/json');
date_default_timezone_set('Africa/Harare'); // GMT+2

require_once __DIR__ . '/../inventory_price_helper.php';
require_once __DIR__ . '/../ensure_stock_changes_username.php';
require_once __DIR__ . '/../includes/product_price_change_lib.php';

// Database connection
try {
    $db = new PDO('sqlite:../pos.db');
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
                    // Handle image upload
                    $image_url = '';
                    if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                        $upload_dir = '../products/';
                        $image_name = uniqid() . '_' . basename($_FILES['image']['name']);
                        $image_path = $upload_dir . $image_name;
                        if (move_uploaded_file($_FILES['image']['tmp_name'], $image_path)) {
                            $image_url = $image_name;
                        }
                    }

                    $price = floatval($_POST['price']);
                    $buyingPrice = inventory_parse_optional_buying_price($_POST['buying_price'] ?? null);
                    if ($buyingPrice === null && trim((string) ($_POST['buying_price'] ?? '')) !== '') {
                        echo json_encode(['status' => 'error', 'message' => 'Invalid cost / buying price']);
                        break;
                    }
                    $priceCheck = inventory_validate_product_prices($buyingPrice, $price);
                    if (!$priceCheck['ok']) {
                        echo json_encode(['status' => 'error', 'message' => $priceCheck['error']]);
                        break;
                    }

                    $stmt = $db->prepare("INSERT INTO products (name, quantity, price, buying_price, image_url) VALUES (?, ?, ?, ?, ?)");
                    $stmt->execute([
                        $_POST['name'],
                        $_POST['quantity'],
                        $_POST['price'],
                        $_POST['buying_price'],
                        $image_url
                    ]);
                    
                    $product_id = $db->lastInsertId();
                    recordProductPriceChangesFromRows(
                        $db,
                        [],
                        [
                            'id' => (int) $product_id,
                            'name' => $_POST['name'],
                            'price' => (float) $_POST['price'],
                            'buying_price' => $buyingPrice,
                        ],
                        currentStockChangeUsername(),
                        'product_add'
                    );
                    $product = $db->query("SELECT * FROM products WHERE id = $product_id")->fetch(PDO::FETCH_ASSOC);
                    
                    echo json_encode([
                        'status' => 'success',
                        'message' => 'Product added successfully',
                        'product' => $product,
                        'refresh' => true // Add flag to indicate page should refresh
                    ]);
                } catch (PDOException $e) {
                    echo json_encode(['status' => 'error', 'message' => 'Error adding product: ' . $e->getMessage()]);
                }
                break;

            case 'edit':
                try {
                    $beforeRow = $db->query('SELECT id, name, price, buying_price FROM products WHERE id = ' . (int) $_POST['id'])->fetch(PDO::FETCH_ASSOC) ?: [];
                    $image_url = $_POST['current_image_url'];
                    // Handle image update
                    if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
                        $upload_dir = '../products/';
                        $image_name = uniqid() . '_' . basename($_FILES['image']['name']);
                        $image_path = $upload_dir . $image_name;
                        if (move_uploaded_file($_FILES['image']['tmp_name'], $image_path)) {
                            // Delete old image if it exists
                            if ($image_url && file_exists($upload_dir . $image_url)) {
                                unlink($upload_dir . $image_url);
                            }
                            $image_url = $image_name;
                        }
                    }

                    $price = floatval($_POST['price']);
                    $buyingPrice = inventory_parse_optional_buying_price($_POST['buying_price'] ?? null);
                    if ($buyingPrice === null && trim((string) ($_POST['buying_price'] ?? '')) !== '') {
                        echo json_encode(['status' => 'error', 'message' => 'Invalid cost / buying price']);
                        break;
                    }
                    $priceCheck = inventory_validate_product_prices($buyingPrice, $price);
                    if (!$priceCheck['ok']) {
                        echo json_encode(['status' => 'error', 'message' => $priceCheck['error']]);
                        break;
                    }

                    $stmt = $db->prepare("UPDATE products SET name = ?, quantity = ?, price = ?, buying_price = ?, image_url = ? WHERE id = ?");
                    $stmt->execute([
                        $_POST['name'],
                        $_POST['quantity'],
                        $_POST['price'],
                        $_POST['buying_price'],
                        $image_url,
                        $_POST['id']
                    ]);

                    recordProductPriceChangesFromRows(
                        $db,
                        $beforeRow,
                        [
                            'id' => (int) $_POST['id'],
                            'name' => $_POST['name'],
                            'price' => (float) $_POST['price'],
                            'buying_price' => $buyingPrice,
                        ],
                        currentStockChangeUsername(),
                        'inventory_form'
                    );
                    
                    $product = $db->query("SELECT * FROM products WHERE id = {$_POST['id']}")->fetch(PDO::FETCH_ASSOC);
                    
                    echo json_encode([
                        'status' => 'success',
                        'message' => 'Product updated successfully',
                        'product' => $product
                    ]);
                } catch (PDOException $e) {
                    echo json_encode(['status' => 'error', 'message' => 'Error updating product: ' . $e->getMessage()]);
                }
                break;

            case 'delete':
                try {
                    // Get product info to delete associated image
                    $product = $db->query("SELECT * FROM products WHERE id = {$_POST['id']}")->fetch(PDO::FETCH_ASSOC);

                    require_once __DIR__ . '/../product_deletion_helper.php';
                    recordDeletedProductById(
                        $db,
                        (int) $_POST['id'],
                        (string) ($_SESSION['username'] ?? 'Unknown'),
                        'inventory_actions'
                    );
                    
                    // Delete product
                    $stmt = $db->prepare("DELETE FROM products WHERE id = ?");
                    $stmt->execute([$_POST['id']]);
                    
                    // Delete associated image (protect default.png)
                    if ($product['image_url'] && file_exists('../products/' . $product['image_url'])) {
                        $imagePath = '../products/' . $product['image_url'];
                        if (basename($imagePath) !== 'default.png' && strpos($imagePath, 'default.png') === false) {
                            unlink($imagePath);
                        }
                    }
                    
                    echo json_encode(['status' => 'success', 'message' => 'Product deleted successfully']);
                } catch (PDOException $e) {
                    echo json_encode(['status' => 'error', 'message' => 'Error deleting product: ' . $e->getMessage()]);
                }
                break;

            default:
                echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
        }
    } else {
        echo json_encode(['status' => 'error', 'message' => 'No action specified']);
    }
} else {
    echo json_encode(['status' => 'error', 'message' => 'Invalid request method']);
}
