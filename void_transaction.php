<?php
header('Content-Type: application/json');

require_once __DIR__ . '/trusted_time_helper.php';

// Start session
session_start();

require_once __DIR__ . '/void_receipt_helper.php';

// Database connection
$db = new PDO('sqlite:pos.db');

// Get the raw POST data
$json = file_get_contents('php://input');
$data = json_decode($json, true);

try {
    // Start a transaction
    $db->beginTransaction();

    // Create void_transactions table if it doesn't exist
    $db->exec("CREATE TABLE IF NOT EXISTS void_transactions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        order_id INTEGER,
        total DECIMAL(10, 2) NOT NULL,
        cash_received DECIMAL(10, 2) NOT NULL,
        items TEXT NOT NULL,
        payment_method TEXT,
        transaction_ref TEXT,
        wallet_provider TEXT,
        eft_amount DECIMAL(10, 2),
        cashier_id TEXT,
        voided_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        void_source TEXT DEFAULT 'void',
        credit_sale_id INTEGER,
        creditor_name TEXT,
        FOREIGN KEY(order_id) REFERENCES orders(id)
    )");
    try {
        $db->exec("ALTER TABLE void_transactions ADD COLUMN void_source TEXT DEFAULT 'void'");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE void_transactions ADD COLUMN credit_sale_id INTEGER NULL");
    } catch (Exception $e) {
    }
    try {
        $db->exec("ALTER TABLE void_transactions ADD COLUMN creditor_name TEXT NULL");
    } catch (Exception $e) {
    }

    // Determine cash_received based on payment method
    $cashReceived = 0;
    if (isset($data['payment_method'])) {
        if ($data['payment_method'] === 'mixed') {
            $cashReceived = isset($data['cash_amount']) ? floatval($data['cash_amount']) : 0;
        } elseif ($data['payment_method'] === 'cash') {
            $cashReceived = isset($data['cash_received']) ? floatval($data['cash_received']) : 0;
        } else {
            // EFT/e-wallet payments have no cash received
            $cashReceived = 0;
        }
    } else {
        $cashReceived = isset($data['cash_received']) ? floatval($data['cash_received']) : 0;
    }

    $voidSource = 'void';
    if (!empty($data['void_source'])) {
        $requested = strtolower(trim((string) $data['void_source']));
        if (in_array($requested, ['reversed', 'cancelled'], true)) {
            $voidSource = $requested;
        }
    }

    // Insert void transaction record
    $stmt = $db->prepare("INSERT INTO void_transactions (order_id, total, cash_received, items, payment_method, transaction_ref, wallet_provider, eft_amount, cashier_id, voided_at, void_source) VALUES (:order_id, :total, :cash_received, :items, :payment_method, :transaction_ref, :wallet_provider, :eft_amount, :cashier_id, :voided_at, :void_source)");
    $stmt->execute([
        ':order_id' => $data['order_id'] ?? null,
        ':total' => $data['total'],
        ':cash_received' => $cashReceived,
        ':items' => json_encode($data['items'] ?? []),
        ':payment_method' => $data['payment_method'] ?? 'cash',
        ':transaction_ref' => $data['transaction_ref'] ?? $data['ref'] ?? null,
        ':wallet_provider' => $data['wallet_provider'] ?? $data['provider'] ?? null,
        ':eft_amount' => isset($data['eft_amount']) ? floatval($data['eft_amount']) : null,
        ':cashier_id' => $_SESSION['username'] ?? 'Unknown',
        ':voided_at' => app_date('Y-m-d H:i:s'),
        ':void_source' => $voidSource,
    ]);

    $voidId = (int) $db->lastInsertId();

    // Commit the transaction
    $db->commit();

    $skipVoidReceipt = in_array($voidSource, ['reversed', 'cancelled'], true)
        || !empty($data['skip_void_receipt']);

    $voidReceipt = null;
    if (!$skipVoidReceipt) {
        $voidReceipt = buildVoidReceiptData([
            'void_id' => $voidId,
            'order_id' => $data['order_id'] ?? null,
            'total' => $data['total'],
            'cash_received' => $cashReceived,
            'items' => $data['items'] ?? [],
            'payment_method' => $data['payment_method'] ?? 'cash',
            'transaction_ref' => $data['transaction_ref'] ?? $data['ref'] ?? null,
            'wallet_provider' => $data['wallet_provider'] ?? $data['provider'] ?? null,
            'eft_amount' => isset($data['eft_amount']) ? floatval($data['eft_amount']) : null,
            'cash_back' => floatval($data['cash_back'] ?? $data['cash_back_amount'] ?? 0),
            'cash_back_amount' => floatval($data['cash_back_amount'] ?? $data['cash_back'] ?? 0),
            'cashier_username' => $_SESSION['username'] ?? 'Unknown',
            'void_source' => $voidSource,
        ]);
        $voidReceipt = finalizeVoidReceiptData($voidReceipt, $db);
    }

    $successMessage = 'Transaction voided successfully';
    if ($voidSource === 'cancelled') {
        $successMessage = 'Transaction cancelled successfully';
    } elseif ($voidSource === 'reversed') {
        $successMessage = 'Transaction reversed successfully';
    }

    echo json_encode([
        'success' => true,
        'message' => $successMessage,
        'void_id' => $voidId,
        'void_receipt' => $voidReceipt,
    ]);
} catch (Exception $e) {
    // Rollback the transaction in case of error
    $db->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>
