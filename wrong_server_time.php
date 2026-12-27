<?php
declare(strict_types=1);

define('TT_SKIP_TIME_ENFORCE', true);
require_once __DIR__ . '/trusted_time_helper.php';
require_once __DIR__ . '/server_time_check.php';

$reason = isset($_GET['reason']) && $_GET['reason'] === 'unreachable' ? 'unreachable' : 'skew';
$localUnix = isset($_GET['local']) ? (int) $_GET['local'] : time();
$trustedUnix = isset($_GET['trusted']) && $_GET['trusted'] !== '' ? (int) $_GET['trusted'] : null;
$skewSeconds = isset($_GET['skew']) && $_GET['skew'] !== '' ? (int) $_GET['skew'] : null;

$localDisplay = app_format_clock_for_display($localUnix);
$trustedDisplay = $trustedUnix !== null ? app_format_clock_for_display($trustedUnix) : null;

$headline = $reason === 'unreachable'
    ? "You're Offline"
    : 'Wrong Server Time';

if ($reason === 'unreachable') {
    $detail = 'Easy Stock could not verify this computer\'s clock. Check your internet connection, then try again.';
    $icon = '📶';
} else {
    $detail = 'Easy Stock is paused until this computer\'s date and time are correct. In Windows, open Settings → Time & language → Date & time, turn on Set time automatically, then Sync now.';
    $icon = '🕐';
}

$logoCandidates = [
    '/uploads/business/logo.png',
    '/logo.png',
    '/icon-192x192.png',
    '/icons/icon-192x192.png',
];
$logoSrc = $logoCandidates[0];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Offline - Easy Stock POS</title>
    <meta http-equiv="refresh" content="45">
    <link rel="icon" href="/favicon.ico" type="image/x-icon">
    <style>
        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 0;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            background-color: #f5f5f5;
            text-align: center;
        }
        .container {
            max-width: 600px;
            padding: 20px;
            background-color: white;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
        }
        .logo {
            max-width: 200px;
            max-height: 80px;
            width: auto;
            height: auto;
            margin: 0 auto 16px;
            display: block;
        }
        h1 {
            color: #4a90e2;
            font-size: 1.5rem;
            margin: 0 0 16px;
        }
        .icon {
            font-size: 64px;
            margin-bottom: 12px;
            line-height: 1;
        }
        p {
            color: #333;
            line-height: 1.5;
            margin: 0 0 12px;
        }
        .details {
            margin: 16px 0;
            padding: 12px;
            background: #f5f5f5;
            border-radius: 4px;
            text-align: left;
            font-size: 14px;
            color: #555;
        }
        .details p {
            margin: 0 0 8px;
            font-size: 14px;
        }
        .details p:last-child {
            margin-bottom: 0;
        }
        .note {
            font-size: 13px;
            color: #777;
        }
        .btn {
            display: inline-block;
            background-color: #4a90e2;
            color: white;
            padding: 10px 20px;
            border-radius: 4px;
            text-decoration: none;
            margin-top: 20px;
            font-weight: bold;
        }
    </style>
</head>
<body>
    <div class="container">
        <img
            src="<?= htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') ?>"
            alt="Easy Stock"
            class="logo"
            onerror="this.style.display='none'; document.getElementById('fallback-icon').style.display='block';"
        >
        <div id="fallback-icon" class="icon" style="display:none;" aria-hidden="true"><?= $icon ?></div>
        <h1><?= htmlspecialchars($headline, ENT_QUOTES, 'UTF-8') ?></h1>
        <p><?= htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') ?></p>
        <div class="details">
            <p><strong>This computer:</strong> <?= htmlspecialchars($localDisplay, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if ($trustedDisplay !== null): ?>
                <p><strong>Network time:</strong> <?= htmlspecialchars($trustedDisplay, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <?php if ($skewSeconds !== null && abs($skewSeconds) > TT_MAX_CLOCK_SKEW_SECONDS): ?>
                <p><strong>Difference:</strong> <?= htmlspecialchars(sprintf('%+d seconds', $skewSeconds), ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>
        <p class="note">This page will retry automatically in a moment.</p>
        <a href="/" class="btn">Try Again</a>
    </div>
</body>
</html>
