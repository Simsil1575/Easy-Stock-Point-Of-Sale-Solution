<?php
/**
 * Combo Management API
 * Handles CRUD operations for combos and combo items
 */

session_start();
header('Content-Type: application/json');

// Authentication check
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

// Database connection
try {
    $db = new PDO('sqlite:pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    // Ensure schema exists
    require_once 'ensure_recipe_schema.php';
    ensureRecipeSchema($db);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database connection failed']);
    exit();
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

switch ($action) {
    case 'list_combos':
        listCombos($db);
        break;
    
    case 'get_combo':
        getCombo($db, $_GET['id'] ?? null);
        break;
    
    case 'create_combo':
        createCombo($db);
        break;
    
    case 'update_combo':
        updateCombo($db);
        break;
    
    case 'delete_combo':
        deleteCombo($db, $_POST['id'] ?? null);
        break;
    
    case 'toggle_combo':
        toggleCombo($db, $_POST['id'] ?? null);
        break;
    
    case 'check_combo_match':
        checkComboMatch($db);
        break;
    
    case 'upload_image':
        uploadComboImage();
        break;
    
    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Invalid action']);
        break;
}

/**
 * List all combos
 */
function listCombos($db) {
    try {
        $search = $_GET['search'] ?? '';
        $active_only = isset($_GET['active_only']) ? (bool)$_GET['active_only'] : false;
        
        $sql = "SELECT * FROM combos WHERE 1=1";
        $params = [];
        
        if (!empty($search)) {
            $sql .= " AND (name LIKE ? OR description LIKE ?)";
            $searchTerm = "%{$search}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }
        
        if ($active_only) {
            $sql .= " AND active = 1";
        }
        
        $sql .= " ORDER BY name ASC";
        
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $combos = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Get items and calculate totals for each combo
        foreach ($combos as &$combo) {
            // Get combo items
            $itemsStmt = $db->prepare("
                SELECT ci.*, p.name as product_name, p.price, p.image_url
                FROM combo_items ci
                LEFT JOIN products p ON ci.product_id = p.id
                WHERE ci.combo_id = ?
            ");
            $itemsStmt->execute([$combo['id']]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
            
            $combo['items'] = $items;
            $combo['item_count'] = count($items);
            
            // Calculate individual items total
            $individualTotal = 0;
            foreach ($items as $item) {
                $individualTotal += ($item['price'] ?? 0) * $item['quantity'];
            }
            
            $combo['individual_total'] = $individualTotal;
            $combo['savings'] = $individualTotal - $combo['combo_price'];
            $combo['savings_percentage'] = $individualTotal > 0 ? 
                (($combo['savings'] / $individualTotal) * 100) : 0;
        }
        
        echo json_encode(['success' => true, 'combos' => $combos]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Get detailed combo information
 */
function getCombo($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Combo ID required']);
        return;
    }
    
    try {
        // Get combo info
        $stmt = $db->prepare("SELECT * FROM combos WHERE id = ?");
        $stmt->execute([$id]);
        $combo = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$combo) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Combo not found']);
            return;
        }
        
        // Get items
        $itemsStmt = $db->prepare("
            SELECT ci.*, p.name as product_name, p.price, p.image_url, p.quantity as stock_quantity
            FROM combo_items ci
            LEFT JOIN products p ON ci.product_id = p.id
            WHERE ci.combo_id = ?
            ORDER BY p.name
        ");
        $itemsStmt->execute([$id]);
        $combo['items'] = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Calculate totals
        $individualTotal = 0;
        foreach ($combo['items'] as $item) {
            $individualTotal += ($item['price'] ?? 0) * $item['quantity'];
        }
        
        $combo['individual_total'] = $individualTotal;
        $combo['savings'] = $individualTotal - $combo['combo_price'];
        $combo['savings_percentage'] = $individualTotal > 0 ? 
            (($combo['savings'] / $individualTotal) * 100) : 0;
        
        echo json_encode(['success' => true, 'combo' => $combo]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Create new combo
 */
function createCombo($db) {
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (empty($data['name'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Combo name is required']);
            return;
        }
        
        if (!isset($data['combo_price']) || $data['combo_price'] < 0) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Valid combo price is required']);
            return;
        }
        
        if (empty($data['items']) || !is_array($data['items'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'At least one product is required']);
            return;
        }
        
        $db->beginTransaction();
        
        // Insert combo
        $stmt = $db->prepare("
            INSERT INTO combos (name, description, combo_price, discount_percentage, active, image_url)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $data['name'],
            $data['description'] ?? '',
            $data['combo_price'],
            $data['discount_percentage'] ?? 0,
            $data['active'] ?? 1,
            $data['image_url'] ?? null
        ]);
        
        $comboId = $db->lastInsertId();
        
        // Insert combo items
        $itemStmt = $db->prepare("
            INSERT INTO combo_items (combo_id, product_id, quantity)
            VALUES (?, ?, ?)
        ");
        
        foreach ($data['items'] as $item) {
            if (empty($item['product_id']) || empty($item['quantity'])) {
                continue;
            }
            
            $itemStmt->execute([
                $comboId,
                $item['product_id'],
                $item['quantity']
            ]);
        }
        
        $db->commit();
        
        echo json_encode(['success' => true, 'message' => 'Combo created successfully', 'combo_id' => $comboId]);
    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Update existing combo
 */
function updateCombo($db) {
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (empty($data['id'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Combo ID is required']);
            return;
        }
        
        if (empty($data['name'])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Combo name is required']);
            return;
        }
        
        $db->beginTransaction();
        
        // Update combo
        $stmt = $db->prepare("
            UPDATE combos 
            SET name = ?, description = ?, combo_price = ?, discount_percentage = ?, 
                active = ?, image_url = ?, updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        $stmt->execute([
            $data['name'],
            $data['description'] ?? '',
            $data['combo_price'],
            $data['discount_percentage'] ?? 0,
            $data['active'] ?? 1,
            $data['image_url'] ?? null,
            $data['id']
        ]);
        
        // Delete existing items
        $deleteStmt = $db->prepare("DELETE FROM combo_items WHERE combo_id = ?");
        $deleteStmt->execute([$data['id']]);
        
        // Insert new items
        if (!empty($data['items']) && is_array($data['items'])) {
            $itemStmt = $db->prepare("
                INSERT INTO combo_items (combo_id, product_id, quantity)
                VALUES (?, ?, ?)
            ");
            
            foreach ($data['items'] as $item) {
                if (empty($item['product_id']) || empty($item['quantity'])) {
                    continue;
                }
                
                $itemStmt->execute([
                    $data['id'],
                    $item['product_id'],
                    $item['quantity']
                ]);
            }
        }
        
        $db->commit();
        
        echo json_encode(['success' => true, 'message' => 'Combo updated successfully']);
    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Delete combo
 */
function deleteCombo($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Combo ID required']);
        return;
    }
    
    try {
        $stmt = $db->prepare("DELETE FROM combos WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'message' => 'Combo deleted successfully']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Toggle combo active status
 */
function toggleCombo($db, $id) {
    if (!$id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Combo ID required']);
        return;
    }
    
    try {
        $stmt = $db->prepare("UPDATE combos SET active = NOT active WHERE id = ?");
        $stmt->execute([$id]);
        
        echo json_encode(['success' => true, 'message' => 'Combo status updated']);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Check if cart items match any combo
 */
function checkComboMatch($db) {
    try {
        $data = json_decode(file_get_contents('php://input'), true);
        
        if (empty($data['cart']) || !is_array($data['cart'])) {
            echo json_encode(['success' => true, 'matches' => []]);
            return;
        }
        
        // Get all active combos with their items
        $stmt = $db->query("
            SELECT c.*, ci.product_id, ci.quantity
            FROM combos c
            INNER JOIN combo_items ci ON c.id = ci.combo_id
            WHERE c.active = 1
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Group by combo
        $combos = [];
        foreach ($rows as $row) {
            $comboId = $row['id'];
            if (!isset($combos[$comboId])) {
                $combos[$comboId] = [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'combo_price' => $row['combo_price'],
                    'items' => []
                ];
            }
            $combos[$comboId]['items'][] = [
                'product_id' => $row['product_id'],
                'quantity' => $row['quantity']
            ];
        }
        
        // Check which combos match the cart
        $matches = [];
        foreach ($combos as $combo) {
            $isMatch = true;
            
            foreach ($combo['items'] as $requiredItem) {
                $found = false;
                foreach ($data['cart'] as $cartItem) {
                    if ($cartItem['product_id'] == $requiredItem['product_id'] && 
                        $cartItem['quantity'] >= $requiredItem['quantity']) {
                        $found = true;
                        break;
                    }
                }
                
                if (!$found) {
                    $isMatch = false;
                    break;
                }
            }
            
            if ($isMatch) {
                // Calculate savings
                $individualTotal = 0;
                foreach ($combo['items'] as $item) {
                    foreach ($data['cart'] as $cartItem) {
                        if ($cartItem['product_id'] == $item['product_id']) {
                            $individualTotal += ($cartItem['price'] ?? 0) * $item['quantity'];
                            break;
                        }
                    }
                }
                
                $combo['individual_total'] = $individualTotal;
                $combo['savings'] = $individualTotal - $combo['combo_price'];
                $matches[] = $combo;
            }
        }
        
        echo json_encode(['success' => true, 'matches' => $matches]);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}

/**
 * Upload combo image
 */
function uploadComboImage() {
    try {
        if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'No image uploaded or upload error']);
            return;
        }
        
        $allowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif'];
        $fileType = $_FILES['image']['type'];
        
        if (!in_array($fileType, $allowedTypes)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Invalid file type. Only JPG, PNG, and GIF allowed.']);
            return;
        }
        
        // Create uploads directory if it doesn't exist
        $uploadDir = 'uploads/combos/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0777, true);
        }
        
        // Generate unique filename
        $extension = pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION);
        $filename = uniqid('combo_') . '.' . $extension;
        $filepath = $uploadDir . $filename;
        
        if (move_uploaded_file($_FILES['image']['tmp_name'], $filepath)) {
            echo json_encode(['success' => true, 'image_url' => $filepath]);
        } else {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Failed to move uploaded file']);
        }
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
}
