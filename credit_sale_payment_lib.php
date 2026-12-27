<?php
/**
 * Shared credit sale payment helpers (cash, EFT, mixed).
 */
require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/inc/credit_sale_payment_status.php';
require_once __DIR__ . '/ensure_eft_payments_source_schema.php';

function credit_sale_wallet_providers(): array
{
    return [
        'Account(Swipe)',
        'E-wallet',
        'BlueWallet',
        'PayPulse',
        'Bank Transfer',
        'Standard Bank',
        'First National Bank',
        'Bank Windhoek',
        'Nedbank',
    ];
}

function credit_sale_normalize_payment_method(string $method): string
{
    $method = strtolower(trim($method));
    return in_array($method, ['cash', 'eft', 'mixed'], true) ? $method : 'cash';
}

/**
 * Apply a payment to one credit sale. Caller must manage transaction boundaries.
 *
 * @return float Interest amount created for this payment
 */
function apply_credit_sale_payment(
    PDO $db,
    int $saleId,
    float $paymentAmount,
    string $method,
    array $eftOpts = [],
    ?array $interestSettings = null,
    ?string $paymentTimestamp = null,
    ?string $cashierId = null
): float {
    require_once __DIR__ . '/credit_interest_helper.php';

    if ($interestSettings === null) {
        $interestSettings = loadCreditInterestSettings($db);
    }

    $method = credit_sale_normalize_payment_method($method);
    $paymentAmount = round($paymentAmount, 2);
    if ($paymentAmount <= 0) {
        return 0.0;
    }

    $interestAmount = calculateCreditInterestAmount($paymentAmount, $interestSettings);
    $paymentTimestamp = $paymentTimestamp ?: app_date('Y-m-d H:i:s');
    $cashierId = $cashierId ?? '';
    if ($cashierId === '' && isset($_SESSION['username']) && (string) $_SESSION['username'] !== '') {
        $cashierId = (string) $_SESSION['username'];
    }

    $stmt = $db->prepare('UPDATE credit_sales SET paid_amount = paid_amount + ? WHERE id = ?');
    $stmt->execute([$paymentAmount, $saleId]);

    if ($cashierId !== '') {
        $stmt = $db->prepare('INSERT INTO payments (sale_id, amount, payment_date, cashier_id) VALUES (?, ?, ?, ?)');
        $stmt->execute([$saleId, $paymentAmount, $paymentTimestamp, $cashierId]);
    } else {
        $stmt = $db->prepare('INSERT INTO payments (sale_id, amount, payment_date) VALUES (?, ?, ?)');
        $stmt->execute([$saleId, $paymentAmount, $paymentTimestamp]);
    }

    $eftAmount = 0.0;
    if ($method === 'eft') {
        $eftAmount = $paymentAmount;
    } elseif ($method === 'mixed') {
        $eftAmount = round((float)($eftOpts['eft_amount'] ?? 0), 2);
        if ($eftAmount < 0) {
            $eftAmount = 0.0;
        }
        if ($eftAmount > $paymentAmount) {
            $eftAmount = $paymentAmount;
        }
    }

    if ($eftAmount > 0) {
        ensureEftPaymentsSourceSchema($db);
        $eftStmt = $db->prepare('INSERT INTO eft_payments (order_id, transaction_ref, wallet_provider, amount, payment_date, cashier_id, source) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $eftStmt->execute([
            $saleId,
            $eftOpts['transaction_ref'] ?? '',
            $eftOpts['wallet_provider'] ?? '',
            $eftAmount,
            $paymentTimestamp,
            $cashierId !== '' ? $cashierId : null,
            'credit',
        ]);
    }

    $paymentStatus = resolve_credit_sale_payment_status($db, $saleId);
    $db->prepare('UPDATE credit_sales SET payment_status = ? WHERE id = ?')->execute([$paymentStatus, $saleId]);

    if ($interestAmount > 0) {
        $saleRow = $db->prepare('SELECT creditor_id FROM credit_sales WHERE id = ?');
        $saleRow->execute([$saleId]);
        $creditorIdForInterest = (int)$saleRow->fetchColumn();
        $interestMethod = $method === 'eft' ? 'eft' : 'paid';
        recordCreditInterestSale(
            $db,
            $creditorIdForInterest,
            $interestAmount,
            $interestSettings,
            $interestMethod,
            $eftOpts
        );
    }

    return $interestAmount;
}

function credit_sale_build_payment_receipt_items(
    float $paymentAmount,
    float $interestAmount,
    ?array $interestSettings = null
): array {
    require_once __DIR__ . '/credit_interest_helper.php';
    if ($interestSettings === null) {
        $interestSettings = ['enabled' => false, 'rate_percent' => 0];
    }

    $items = [
        [
            'name' => 'Credit account payment',
            'quantity' => 1,
            'price' => round($paymentAmount, 2),
        ],
    ];

    if ($interestAmount > 0) {
        $items[] = [
            'name' => creditInterestProductLabel($interestSettings),
            'quantity' => 1,
            'price' => round($interestAmount, 2),
        ];
    }

    return $items;
}

function credit_sale_fetch_receipt_items(PDO $db, int $saleId, float $interestAmount = 0.0, ?array $interestSettings = null): array
{
    require_once __DIR__ . '/credit_interest_helper.php';
    if ($interestSettings === null) {
        $interestSettings = loadCreditInterestSettings($db);
    }

    $items = [];
    $saleItems = $db->prepare('SELECT product_name, quantity, price FROM credit_sale_items WHERE sale_id = ?');
    $saleItems->execute([$saleId]);
    while ($item = $saleItems->fetch(PDO::FETCH_ASSOC)) {
        $items[] = [
            'name' => $item['product_name'],
            'quantity' => $item['quantity'],
            'price' => $item['price'] * $item['quantity'],
        ];
    }

    if ($interestAmount > 0) {
        $items[] = [
            'name' => creditInterestProductLabel($interestSettings),
            'quantity' => 1,
            'price' => $interestAmount,
        ];
    }

    return $items;
}

function credit_sale_build_receipt_data(
    array $sale,
    int $saleId,
    float $paymentAmount,
    string $method,
    array $eftOpts,
    float $interestAmount,
    string $paymentTimestamp,
    string $cashierUsername
): array {
    $method = credit_sale_normalize_payment_method($method);
    $cashAmount = $method === 'eft' ? 0.0 : ($method === 'mixed'
        ? round($paymentAmount - (float)($eftOpts['eft_amount'] ?? 0), 2)
        : $paymentAmount);
    $eftAmount = $method === 'cash' ? 0.0 : ($method === 'mixed'
        ? round((float)($eftOpts['eft_amount'] ?? 0), 2)
        : $paymentAmount);

    $receipt = [
        'print_only' => true,
        'is_payment_receipt' => true,
        'creditor_id' => $sale['creditor_id'],
        'creditor_name' => $sale['creditor_name'],
        'sale_id' => $saleId,
        'total_amount' => $sale['total_amount'],
        'total' => round($paymentAmount + $interestAmount, 2),
        'interest_amount' => round($interestAmount, 2),
        'cashier_username' => $cashierUsername,
        'remaining_balance' => $sale['total_amount'] - ($sale['paid_amount'] + $paymentAmount),
        'date' => $paymentTimestamp,
        'payment_type' => $method,
        'payment_method' => $method === 'eft' ? 'e-wallet' : ($method === 'mixed' ? 'mixed' : 'cash'),
    ];

    $tenderedTotal = round($paymentAmount + $interestAmount, 2);

    if ($method === 'cash') {
        $receipt['cash_received'] = $tenderedTotal;
    } elseif ($method === 'eft') {
        $receipt['payment_amount'] = $tenderedTotal;
        $receipt['wallet_provider'] = $eftOpts['wallet_provider'] ?? '';
        $receipt['transaction_ref'] = $eftOpts['transaction_ref'] ?? '';
    } else {
        $receipt['cash_received'] = $cashAmount;
        $receipt['payment_amount'] = $eftAmount;
        $receipt['cash_amount'] = $cashAmount;
        $receipt['eft_amount'] = $eftAmount;
        $receipt['wallet_provider'] = $eftOpts['wallet_provider'] ?? '';
        $receipt['transaction_ref'] = $eftOpts['transaction_ref'] ?? '';
    }

    return $receipt;
}

/**
 * Process unified single credit sale payment POST and emit JSON response.
 */
function process_credit_sale_single_payment_post(
    PDO $db,
    array $post,
    ?array $interestSettings,
    string $cashierUsername
): void {
    require_once __DIR__ . '/credit_interest_helper.php';
    require_once __DIR__ . '/credit_payment_date_helper.php';

    if ($interestSettings === null) {
        $interestSettings = loadCreditInterestSettings($db);
    }

    $saleId = (int)($post['sale_id'] ?? 0);
    $paymentMethod = credit_sale_normalize_payment_method((string)($post['payment_method'] ?? 'cash'));
    $paymentAmount = round((float)($post['payment_amount'] ?? 0), 2);
    $cashAmount = round((float)($post['cash_amount'] ?? 0), 2);
    $eftAmount = round((float)($post['eft_amount'] ?? 0), 2);
    $transactionRef = trim((string)($post['transaction_ref'] ?? ''));
    $walletProvider = trim((string)($post['wallet_provider'] ?? ''));
    $interestAmount = isset($post['interest_amount']) ? (float)$post['interest_amount'] : 0.0;

    if ($saleId <= 0 || $paymentAmount <= 0) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Invalid payment details.']);
        exit();
    }

    if ($paymentMethod === 'mixed') {
        if ($cashAmount + $eftAmount + 0.001 < $paymentAmount) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Cash and EFT amounts must cover the payment total.']);
            exit();
        }
        if ($eftAmount <= 0 || $cashAmount <= 0) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Mixed payment requires both cash and EFT amounts.']);
            exit();
        }
    }

    $paymentDateResult = creditPaymentResolveFromPost($post);
    if (!$paymentDateResult['ok']) {
        creditPaymentRejectJson($paymentDateResult['error']);
    }
    $paymentTimestamp = $paymentDateResult['timestamp'];

    $saleDetails = $db->prepare('
        SELECT cs.*, c.name AS creditor_name
        FROM credit_sales cs
        JOIN creditors c ON cs.creditor_id = c.id
        WHERE cs.id = ?
    ');
    $saleDetails->execute([$saleId]);
    $sale = $saleDetails->fetch(PDO::FETCH_ASSOC);
    if (!$sale) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Transaction not found.']);
        exit();
    }

    $remaining = round((float)$sale['total_amount'] - (float)$sale['paid_amount'], 2);
    if ($paymentAmount > $remaining + 0.01) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Payment amount exceeds remaining balance.']);
        exit();
    }

    if ($interestAmount == 0 && $paymentAmount > 0) {
        $interestAmount = calculateCreditInterestAmount($paymentAmount, $interestSettings);
    }

    $eftOpts = [
        'transaction_ref' => $transactionRef,
        'wallet_provider' => $walletProvider,
        'eft_amount' => $paymentMethod === 'mixed' ? $eftAmount : ($paymentMethod === 'eft' ? $paymentAmount : 0),
    ];

    $db->beginTransaction();
    try {
        apply_credit_sale_payment(
            $db,
            $saleId,
            $paymentAmount,
            $paymentMethod,
            $eftOpts,
            $interestSettings,
            $paymentTimestamp,
            $cashierUsername !== '' ? $cashierUsername : null
        );
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Failed to process payment: ' . $e->getMessage()]);
        exit();
    }

    $items = credit_sale_build_payment_receipt_items($paymentAmount, $interestAmount, $interestSettings);
    $receiptData = credit_sale_build_receipt_data(
        $sale,
        $saleId,
        $paymentAmount,
        $paymentMethod,
        $eftOpts,
        $interestAmount,
        $paymentTimestamp,
        $cashierUsername
    );
    $receiptData['items'] = $items;

    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'receipt_data' => $receiptData,
        'open_drawer' => $paymentMethod === 'cash' || ($paymentMethod === 'mixed' && $cashAmount > 0),
    ]);
    exit();
}
