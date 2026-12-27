<?php
session_start();
require_once 'cashier_helper.php';
require_once 'terminal_helper.php';
require_once __DIR__ . '/cashback_accounting_helper.php';
require_once __DIR__ . '/cashback_receipt_helper.php';

date_default_timezone_set('Africa/Harare');

header('Content-Type: application/json');

if (!validateCashierSession()) {
    echo json_encode(['success' => false, 'message' => 'Not logged in', 'error' => 'Not logged in']);
    exit();
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    echo json_encode(['success' => false, 'error' => 'Invalid input', 'message' => 'Invalid input']);
    exit();
}

$isBatch = isset($input['items']) && is_array($input['items']);
$isHomeFormat = !$isBatch && isset($input['cash_back']);

if ($isBatch) {
    if (count($input['items']) === 0) {
        echo json_encode(['success' => false, 'error' => 'Add at least one cash back line', 'message' => 'Add at least one cash back line']);
        exit();
    }
} elseif (!$isHomeFormat && !isset($input['amount'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid input', 'message' => 'Invalid input']);
    exit();
}

/**
 * Build created_at from date + optional time (HH:MM or HH:MM:SS).
 */
function buildCashBackTimestamp(?string $date, ?string $time = null): string
{
    $date = preg_replace('/[^0-9\-]/', '', (string) $date);
    if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = app_date('Y-m-d');
    }

    $time = trim((string) ($time ?? ''));
    if ($time === '' || !preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time)) {
        $time = app_date('H:i:s');
    } elseif (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
        $time .= ':00';
    }

    return $date . ' ' . $time;
}

/**
 * Normalize one cash-back line (batch item or single payload).
 *
 * @param array<string, mixed> $line
 * @param array<string, mixed> $shared
 * @return array{amount: float, wallet_provider: string, transaction_ref: string, transaction_date: string, timestamp: string, description: string}
 */
function normalizeCashBackLine(array $line, array $shared): array
{
    $amount = floatval($line['cash_back'] ?? $line['amount'] ?? 0);
    $walletProvider = trim((string) ($line['wallet_provider'] ?? $shared['wallet_provider'] ?? 'Customer'));
    if ($walletProvider === '') {
        $walletProvider = 'Customer';
    }
    $transactionRef = trim((string) ($line['transaction_ref'] ?? $shared['transaction_ref'] ?? ''));

    $transactionDate = isset($line['transaction_date'])
        ? preg_replace('/[^0-9\-]/', '', (string) $line['transaction_date'])
        : '';
    if ($transactionDate === '') {
        $transactionDate = isset($shared['transaction_date'])
            ? preg_replace('/[^0-9\-]/', '', (string) $shared['transaction_date'])
            : '';
    }

    $transactionTime = isset($line['transaction_time']) ? trim((string) $line['transaction_time']) : '';
    if ($transactionTime === '') {
        $transactionTime = isset($shared['transaction_time']) ? trim((string) $shared['transaction_time']) : '';
    }

    $customer = trim((string) ($line['customer'] ?? $shared['customer'] ?? ''));
    $notes = trim((string) ($line['notes'] ?? $shared['notes'] ?? ''));

    if ($walletProvider !== 'Customer') {
        $description = 'Cash Back - ' . $walletProvider;
    } elseif ($customer !== '') {
        $description = 'Cash Back - ' . $customer;
    } else {
        $description = 'Cash Back';
    }
    if ($notes !== '') {
        $description .= ' (' . $notes . ')';
    }

    return [
        'amount' => $amount,
        'wallet_provider' => $walletProvider,
        'transaction_ref' => $transactionRef,
        'transaction_date' => ($transactionDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $transactionDate))
            ? $transactionDate
            : app_date('Y-m-d'),
        'timestamp' => buildCashBackTimestamp($transactionDate, $transactionTime),
        'description' => $description,
    ];
}

try {
    $db = new PDO('sqlite:pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    ensureTerminalSchema($db);

    $terminal = resolveOperationalTerminal($db, $input);
    if (($terminal['mac'] ?? null) === null) {
        echo json_encode([
            'success' => false,
            'error' => terminalTrackingErrorMessage(),
            'message' => terminalTrackingErrorMessage(),
        ]);
        exit();
    }

    $cashier = getCashierInfo();
    $cashierId = $cashier['username'];
    $terminalMac = $terminal['mac'] ?? null;
    $terminalName = $terminal['name'] ?? null;

    if ($isBatch) {
        $db->beginTransaction();
        $recorded = [];
        $totalAmount = 0.0;
        $batchDate = '';

        foreach ($input['items'] as $index => $rawLine) {
            if (!is_array($rawLine)) {
                throw new InvalidArgumentException('Invalid cash back line at row ' . ($index + 1));
            }
            $line = normalizeCashBackLine($rawLine, $input);
            if ($line['amount'] <= 0) {
                throw new InvalidArgumentException('Enter a valid amount on row ' . ($index + 1));
            }

            $accounting = recordCashBackAccounting(
                $db,
                $line['amount'],
                $cashierId,
                $line['timestamp'],
                $line['description'],
                true,
                $line['wallet_provider'],
                $line['transaction_ref'],
                $terminalMac,
                $terminalName
            );

            $receipt = buildCashBackReceiptData([
                'order_id' => $accounting['order_id'] ?? null,
                'cash_transaction_id' => $accounting['cash_transaction_id'] ?? null,
                'amount' => $line['amount'],
                'wallet_provider' => $line['wallet_provider'],
                'transaction_ref' => $line['transaction_ref'],
                'transaction_date' => $line['transaction_date'],
                'cashier_username' => $cashierId,
                'description' => $line['description'],
            ]);

            $totalAmount += $line['amount'];
            if ($batchDate === '') {
                $batchDate = $line['transaction_date'];
            }

            $recorded[] = [
                'amount' => $line['amount'],
                'wallet_provider' => $line['wallet_provider'],
                'order_id' => $accounting['order_id'] ?? null,
                'cash_transaction_id' => $accounting['cash_transaction_id'] ?? null,
                'cash_back_receipt' => $receipt,
            ];
        }

        $db->commit();

        $count = count($recorded);
        $combinedReceipt = $count > 1
            ? buildCashBackBatchReceiptData($recorded, $cashierId, $batchDate)
            : ($recorded[0]['cash_back_receipt'] ?? null);

        echo json_encode([
            'success' => true,
            'message' => $count === 1
                ? 'Cash back processed successfully'
                : "Recorded {$count} cash back lines (one receipt)",
            'count' => $count,
            'amount' => round($totalAmount, 2),
            'total_amount' => round($totalAmount, 2),
            'transaction_date' => $batchDate,
            'items' => $recorded,
            'cash_back_receipt' => $combinedReceipt,
            'print_single_receipt' => $count > 1,
        ]);
        exit();
    }

    // Single-line: home.php style (cash_back) or simple (amount)
    $line = normalizeCashBackLine($input, $input);
    if ($line['amount'] <= 0) {
        echo json_encode(['success' => false, 'error' => 'Amount must be greater than zero', 'message' => 'Amount must be greater than zero']);
        exit();
    }

    $db->beginTransaction();

    $accounting = recordCashBackAccounting(
        $db,
        $line['amount'],
        $cashierId,
        $line['timestamp'],
        $line['description'],
        $isHomeFormat || isset($input['wallet_provider']) || isset($input['eft_total']),
        $line['wallet_provider'],
        $line['transaction_ref'],
        $terminalMac,
        $terminalName
    );

    $db->commit();

    $cashBackReceipt = buildCashBackReceiptData([
        'order_id' => $accounting['order_id'] ?? null,
        'cash_transaction_id' => $accounting['cash_transaction_id'] ?? null,
        'amount' => $line['amount'],
        'wallet_provider' => $line['wallet_provider'],
        'transaction_ref' => $line['transaction_ref'],
        'transaction_date' => $line['transaction_date'],
        'cashier_username' => $cashierId,
        'description' => $line['description'],
    ]);

    echo json_encode([
        'success' => true,
        'message' => 'Cash back processed successfully',
        'amount' => $line['amount'],
        'cash_back_receipt' => $cashBackReceipt,
    ]);
} catch (InvalidArgumentException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode(['success' => false, 'error' => $e->getMessage(), 'message' => $e->getMessage()]);
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode([
        'success' => false,
        'error' => 'Database error: ' . $e->getMessage(),
        'message' => 'Database error: ' . $e->getMessage(),
    ]);
}
