<?php

require_once __DIR__ . '/../cashier_helper.php';
require_once __DIR__ . '/../recipe_stock_helper.php';
require_once __DIR__ . '/../includes/report_credit_edit_helper.php';
requireApiSession(['admin', 'manager']);

header('Content-Type: application/json');
date_default_timezone_set('Africa/Harare');

$pdo = new PDO('sqlite:' . __DIR__ . '/../active.db');
$activationStatus = $pdo->query('SELECT COUNT(*) FROM software_keys WHERE is_used = 1')->fetchColumn();
if ((int) $activationStatus === 0) {
    echo json_encode(['success' => false, 'message' => 'Software not activated.']);
    exit;
}

$db = new PDO('sqlite:' . __DIR__ . '/../pos.db');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
require_once __DIR__ . '/../manager_pin_helper.php';

$creditId = isset($_GET['credit_id']) ? (int) $_GET['credit_id'] : 0;
$paymentId = isset($_GET['payment_id']) ? (int) $_GET['payment_id'] : 0;
$eftPaymentId = isset($_GET['eft_payment_id']) ? (int) $_GET['eft_payment_id'] : 0;
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($method === 'GET') {
        if ($creditId <= 0) {
            throw new Exception('credit_id is required.');
        }
        
        // Fetch credit sale data
        $stmt = $db->prepare('
            SELECT cs.id, cs.total_amount, cs.payment_status, cs.created_at, cs.cashier_id,
                   COALESCE(cr.name, \'\') AS creditor_name
            FROM credit_sales cs
            LEFT JOIN creditors cr ON cr.id = cs.creditor_id
            WHERE cs.id = ?
        ');
        $stmt->execute([$creditId]);
        $credit = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$credit) {
            throw new Exception('Credit sale not found.');
        }
        
        // Fetch items
        $itemsStmt = $db->prepare('
            SELECT id, product_name, quantity, price 
            FROM credit_sale_items 
            WHERE sale_id = ? 
            ORDER BY id
        ');
        $itemsStmt->execute([$creditId]);
        $rawItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        $items = [];
        foreach ($rawItems as $row) {
            $qty = (float) ($row['quantity'] ?? 0);
            $lineTotal = round((float) ($row['price'] ?? 0), 2);
            $unit = $qty > 0 ? round($lineTotal / $qty, 2) : $lineTotal;
            $items[] = [
                'id' => (int) ($row['id'] ?? 0),
                'product_name' => (string) ($row['product_name'] ?? ''),
                'quantity' => $qty,
                'unit_price' => $unit,
                'line_total' => $lineTotal,
            ];
        }
        
        // Get products list
        $productsStmt = $db->query('SELECT name, price FROM products ORDER BY name COLLATE NOCASE');
        $products = $productsStmt ? $productsStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        
        $displayAt = reportCreditEditResolveDatetime(
            $db,
            $creditId,
            $paymentId,
            $eftPaymentId,
            (string) $credit['created_at']
        );

        echo json_encode([
            'success' => true,
            'data' => [
                'credit_id' => (int) $credit['id'],
                'payment_id' => $paymentId,
                'eft_payment_id' => $eftPaymentId,
                'creditor_name' => (string) $credit['creditor_name'],
                'total_amount' => round((float) $credit['total_amount'], 2),
                'payment_status' => (string) $credit['payment_status'],
                'created_at' => $displayAt,
                'cashier_id' => (string) $credit['cashier_id'],
                'items' => $items,
                'products' => $products,
            ]
        ]);
        exit;
    }

    if ($method !== 'POST') {
        throw new Exception('Unsupported method.');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        throw new Exception('Invalid JSON body.');
    }
    
    $creditId = (int) ($body['credit_id'] ?? 0);
    $paymentId = (int) ($body['payment_id'] ?? 0);
    $eftPaymentId = (int) ($body['eft_payment_id'] ?? 0);
    if ($creditId <= 0) {
        throw new Exception('credit_id is required.');
    }

    // Check manager PIN
    if (managerVoidPinRequiredForRole()) {
        $pin = trim((string) ($body['manager_pin'] ?? ''));
        if (!verifyManagerVoidPin($pin)) {
            throw new Exception(
                managerVoidPinIsConfigured()
                    ? 'Invalid manager PIN.'
                    : 'Manager void PIN is not set. Set it under Settings.'
            );
        }
    }
    
    // Validate inputs
    $creditorName = trim((string) ($body['creditor_name'] ?? ''));
    $createdAt = trim((string) ($body['created_at'] ?? ''));
    $incomingItems = $body['items'] ?? [];
    
    if ($creditorName === '') {
        throw new Exception('Creditor name is required.');
    }
    if ($createdAt === '') {
        throw new Exception('Date is required.');
    }
    if (!is_array($incomingItems) || count($incomingItems) === 0) {
        throw new Exception('At least one line item is required.');
    }
    
    // Validate date format
    $ts = strtotime($createdAt);
    if ($ts === false) {
        throw new Exception('Invalid date format.');
    }
    $createdAtSql = date('Y-m-d H:i:s', $ts);
    
    $allowNegative = isSkipStockChecks($db);
    
    // Fetch old items for stock restoration
    $oldItemsStmt = $db->prepare('SELECT id, product_name, quantity, price FROM credit_sale_items WHERE sale_id = ?');
    $oldItemsStmt->execute([$creditId]);
    $oldItems = $oldItemsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Normalize new items
    $normalizedNew = [];
    foreach ($incomingItems as $line) {
        if (!is_array($line)) {
            continue;
        }
        $name = trim((string) ($line['product_name'] ?? ''));
        $qty = round((float) ($line['quantity'] ?? 0), 4);
        $unit = round((float) ($line['unit_price'] ?? 0), 2);
        if ($name === '' || $qty <= 0) {
            continue;
        }
        if ($unit < 0) {
            throw new Exception('Unit price cannot be negative.');
        }
        $lineTotal = round($unit * $qty, 2);
        $normalizedNew[] = [
            'id' => isset($line['id']) ? (int) $line['id'] : 0,
            'product_name' => $name,
            'quantity' => $qty,
            'unit_price' => $unit,
            'line_total' => $lineTotal,
        ];
    }
    
    if ($normalizedNew === []) {
        throw new Exception('At least one valid line item is required.');
    }
    
    $oldById = [];
    foreach ($oldItems as $row) {
        $oldById[(int) $row['id']] = $row;
    }
    
    $keptIds = [];
    foreach ($normalizedNew as $line) {
        if ($line['id'] > 0) {
            $keptIds[$line['id']] = true;
        }
    }
    
    $db->beginTransaction();
    try {
        // Remove deleted items and restore stock
        foreach ($oldItems as $row) {
            $oid = (int) $row['id'];
            if (isset($keptIds[$oid])) {
                continue;
            }
            restoreSaleLineStock($db, (string) $row['product_name'], (float) $row['quantity']);
            $db->prepare('DELETE FROM credit_sale_items WHERE id = ? AND sale_id = ?')->execute([$oid, $creditId]);
        }
        
        $stmtUpdateItem = $db->prepare('
            UPDATE credit_sale_items 
            SET product_name = :product_name, quantity = :quantity, price = :price 
            WHERE id = :id AND sale_id = :sale_id
        ');
        $stmtInsertItem = $db->prepare('
            INSERT INTO credit_sale_items (sale_id, product_name, quantity, price)
            VALUES (:sale_id, :product_name, :quantity, :price)
        ');
        
        foreach ($normalizedNew as $line) {
            $itemId = $line['id'];
            if ($itemId > 0 && isset($oldById[$itemId])) {
                $old = $oldById[$itemId];
                $oldName = (string) $old['product_name'];
                $oldQty = (float) $old['quantity'];
                $newName = $line['product_name'];
                $newQty = (float) $line['quantity'];
                
                if ($oldName !== $newName) {
                    restoreSaleLineStock($db, $oldName, $oldQty);
                    deductSaleLineStock($db, $newName, $newQty, $allowNegative);
                } elseif (abs($newQty - $oldQty) > 0.0001) {
                    $delta = $newQty - $oldQty;
                    if ($delta > 0) {
                        deductSaleLineStock($db, $newName, $delta, $allowNegative);
                    } else {
                        restoreSaleLineStock($db, $newName, -$delta);
                    }
                }
                
                $stmtUpdateItem->execute([
                    ':product_name' => $newName,
                    ':quantity' => $newQty,
                    ':price' => $line['line_total'],
                    ':id' => $itemId,
                    ':sale_id' => $creditId,
                ]);
            } else {
                deductSaleLineStock($db, $line['product_name'], (float) $line['quantity'], $allowNegative);
                $stmtInsertItem->execute([
                    ':sale_id' => $creditId,
                    ':product_name' => $line['product_name'],
                    ':quantity' => $line['quantity'],
                    ':price' => $line['line_total'],
                ]);
            }
        }
        
        // Calculate new total
        $itemsTotal = 0.0;
        foreach ($normalizedNew as $line) {
            $itemsTotal += $line['line_total'];
        }
        $itemsTotal = round($itemsTotal, 2);
        
        $creditorId = reportCreditEditCreditorIdForName($db, $creditorName);

        $stmt = $db->prepare('
            UPDATE credit_sales
            SET creditor_id = ?, total_amount = ?
            WHERE id = ?
        ');
        $stmt->execute([$creditorId, $itemsTotal, $creditId]);

        reportCreditEditApplyDatetime($db, $creditId, $paymentId, $eftPaymentId, $createdAtSql);
        
        $db->commit();
        
        echo json_encode([
            'success' => true,
            'data' => [
                'credit_id' => $creditId,
                'creditor_name' => $creditorName,
                'total_amount' => $itemsTotal,
                'created_at' => $createdAtSql,
            ]
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
