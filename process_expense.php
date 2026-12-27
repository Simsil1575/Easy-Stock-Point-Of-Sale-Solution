<?php
session_start();
require_once 'cashier_helper.php';
require_once 'terminal_helper.php';
require_once 'expense_receipt_helper.php';

date_default_timezone_set('Africa/Harare');

header('Content-Type: application/json');

if (!validateCashierSession()) {
    echo json_encode(['success' => false, 'message' => 'Not logged in']);
    exit();
}

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    echo json_encode(['success' => false, 'message' => 'Invalid input']);
    exit();
}

$isBatch = isset($input['items']) && is_array($input['items']);
if (!$isBatch) {
    if (!isset($input['amount']) || !isset($input['description'])) {
        echo json_encode(['success' => false, 'message' => 'Invalid input']);
        exit();
    }
} elseif (count($input['items']) === 0) {
    echo json_encode(['success' => false, 'message' => 'Add at least one expense line']);
    exit();
}

/**
 * @param array<string, mixed> $request
 */
function resolveChargedCashierForExpense(array $request): string
{
    $cashier = getCashierInfo();
    $chargedCashier = $cashier['username'];

    if (!empty($request['cashier_id'])) {
        $role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
        if (in_array($role, ['admin', 'manager'], true)) {
            $userDb = new PDO('sqlite:user.db');
            $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $resolved = resolveToUsername($request['cashier_id'], $userDb);
            if ($resolved !== '' && $resolved !== 'Unknown') {
                $chargedCashier = $resolved;
            }
        }
    }

    return $chargedCashier;
}

/**
 * @param array<string, mixed> $line
 * @param array<string, mixed> $shared
 * @return array{amount: float, description: string, date: string, time: string}
 */
function normalizeExpenseLine(array $line, array $shared): array
{
    $amount = floatval($line['amount'] ?? 0);
    $description = trim((string) ($line['description'] ?? ''));

    $expenseDate = isset($line['date']) ? preg_replace('/[^0-9\-]/', '', (string) $line['date']) : '';
    if ($expenseDate === '') {
        $expenseDate = isset($shared['date']) ? preg_replace('/[^0-9\-]/', '', (string) $shared['date']) : '';
    }
    if ($expenseDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expenseDate)) {
        $expenseDate = date('Y-m-d');
    }

    $expenseTime = isset($line['time']) ? trim((string) $line['time']) : '';
    if ($expenseTime === '') {
        $expenseTime = isset($shared['time']) ? trim((string) $shared['time']) : '';
    }

    return [
        'amount' => $amount,
        'description' => $description,
        'date' => $expenseDate,
        'time' => $expenseTime,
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
            'message' => terminalTrackingErrorMessage(),
        ]);
        exit();
    }
    $chargedCashier = resolveChargedCashierForExpense($input);

    if ($isBatch) {
        $db->beginTransaction();
        $recorded = [];
        $totalAmount = 0.0;

        $batchCreatedAt = '';
        foreach ($input['items'] as $index => $rawLine) {
            if (!is_array($rawLine)) {
                throw new InvalidArgumentException('Invalid expense line at row ' . ($index + 1));
            }
            $line = normalizeExpenseLine($rawLine, $input);
            if ($line['amount'] <= 0) {
                throw new InvalidArgumentException('Enter a valid amount on row ' . ($index + 1));
            }
            if ($line['description'] === '') {
                throw new InvalidArgumentException('Enter a description on row ' . ($index + 1));
            }

            $createdAt = buildExpenseCreatedAt($line['date'], $line['time']);
            if ($batchCreatedAt === '') {
                $batchCreatedAt = $createdAt;
            }
            $row = recordExpenseCashOut($db, $chargedCashier, $line['amount'], $line['description'], $createdAt, $terminal);
            $totalAmount += $line['amount'];
            $recorded[] = [
                'transaction_id' => $row['transaction_id'],
                'amount' => $row['amount'],
                'description' => $row['description'],
                'receipt_data' => $row['receipt_data'],
            ];
        }

        $db->commit();

        $count = count($recorded);
        $combinedReceipt = $count > 1
            ? buildExpenseBatchReceiptData($recorded, $chargedCashier, $batchCreatedAt)
            : ($recorded[0]['receipt_data'] ?? null);

        $responseItems = $recorded;
        if ($count > 1) {
            $responseItems = array_map(static function (array $row): array {
                return [
                    'transaction_id' => $row['transaction_id'],
                    'amount' => $row['amount'],
                    'description' => $row['description'],
                ];
            }, $recorded);
        }

        echo json_encode([
            'success' => true,
            'message' => $count === 1 ? 'Expense recorded successfully' : "Recorded {$count} expense lines (one receipt)",
            'count' => $count,
            'total_amount' => $totalAmount,
            'items' => $responseItems,
            'receipt_data' => $combinedReceipt,
            'print_single_receipt' => $count > 1,
        ]);
        exit();
    }

    $line = normalizeExpenseLine($input, $input);
    if ($line['amount'] <= 0) {
        echo json_encode(['success' => false, 'message' => 'Amount must be greater than zero']);
        exit();
    }
    if ($line['description'] === '') {
        echo json_encode(['success' => false, 'message' => 'Description is required']);
        exit();
    }

    $createdAt = buildExpenseCreatedAt($line['date'], $line['time']);
    $row = recordExpenseCashOut($db, $chargedCashier, $line['amount'], $line['description'], $createdAt, $terminal);

    echo json_encode([
        'success' => true,
        'message' => 'Expense recorded successfully',
        'amount' => $row['amount'],
        'description' => $row['description'],
        'receipt_data' => $row['receipt_data'],
    ]);
} catch (InvalidArgumentException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
} catch (PDOException $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
}
