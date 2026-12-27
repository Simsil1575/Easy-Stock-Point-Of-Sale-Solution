<?php
/**
 * Browser runner for tools/fix_credit_payment_cashiers.php (admin/manager only).
 * CLI: use tools/fix_credit_payment_cashiers.php instead.
 */
declare(strict_types=1);

session_start();

$allowedRoles = ['admin', 'manager'];
$role = $_SESSION['role'] ?? '';
if (! isset($_SESSION['user_id'], $_SESSION['username']) || ! in_array($role, $allowedRoles, true)) {
    header('HTTP/1.1 403 Forbidden');
    echo 'Log in as admin or manager to run this fix.';
    exit;
}

require_once __DIR__ . '/tools/fix_credit_payment_cashiers.php';

$dbPath = __DIR__ . DIRECTORY_SEPARATOR . 'pos.db';
if (! is_file($dbPath)) {
    echo 'pos.db not found.';
    exit;
}

$dryRun = ! isset($_POST['confirm_run']);
$stats = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm_run'])) {
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $stats = runFixCreditPaymentCashiers($db, false);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['dry_run'])) {
    try {
        $db = new PDO('sqlite:' . $dbPath);
        $stats = runFixCreditPaymentCashiers($db, true);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

header('Content-Type: text/html; charset=UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Fix credit payment cashiers</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 640px; margin: 2rem auto; padding: 0 1rem; }
        pre { background: #f4f4f5; padding: 1rem; overflow-x: auto; font-size: 0.85rem; }
        .warn { color: #b45309; }
        button { margin-right: 0.5rem; padding: 0.5rem 1rem; cursor: pointer; }
    </style>
</head>
<body>
    <h1>Fix credit payment cashiers</h1>
    <p class="warn">Updates <code>payments.cashier_id</code> and credit-related <code>eft_payments.cashier_id</code>
        using matching EFT rows and <code>user_log</code> logins. Back up <code>pos.db</code> first.</p>
    <p>Guesses from login history cannot be 100% accurate for old payments with no logins.</p>

    <?php if ($error): ?>
        <p style="color:#b91c1c;">Error: <?= htmlspecialchars($error) ?></p>
    <?php endif; ?>

    <?php if ($stats): ?>
        <pre><?= htmlspecialchars(formatFixStats($stats)) ?></pre>
    <?php endif; ?>

    <form method="post">
        <button type="submit" name="dry_run" value="1">Preview (dry run)</button>
        <button type="submit" name="confirm_run" value="1" onclick="return confirm('Apply fixes to pos.db?');">Apply fix</button>
    </form>
    <p><a href="javascript:history.back()">Back</a></p>
</body>
</html>