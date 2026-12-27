

<?php
session_start();

// Set timezone to Central Africa Time (CAT)
date_default_timezone_set('Africa/Harare');

// Check if user is logged in
if (!isset($_SESSION['user_id']) || !isset($_SESSION['username']) || !isset($_SESSION['role'])) {
    // Redirect to login page if not logged in
    header("Location: ../");
    exit();
}
?>
<?php
// Check activation status
$pdo = new PDO('sqlite:../active.db'); // Re-establish the database connection
$activationStatus = $pdo->query("SELECT COUNT(*) FROM software_keys WHERE is_used = 1")->fetchColumn();
if ($activationStatus == 0) {
    header('Location: settings');
    exit();
}

$logsFlashSuccess = '';
$logsFlashError = '';
$isAdminUser = strtolower((string) ($_SESSION['role'] ?? '')) === 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['clear_activity_logs'])) {
    if (!$isAdminUser) {
        $_SESSION['logs_flash_error'] = 'Only administrators can clear activity logs.';
        header('Location: logs');
        exit;
    }
    if (trim((string) ($_POST['confirm_clear'] ?? '')) !== 'CLEAR') {
        $_SESSION['logs_flash_error'] = 'Confirmation text did not match. Type CLEAR to confirm.';
        header('Location: logs');
        exit;
    }
    try {
        require_once __DIR__ . '/../audit_log_helper.php';
        $posDbClear = new PDO('sqlite:../pos.db');
        $posDbClear->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        clearActivityLogDisplay($posDbClear);
        $_SESSION['logs_flash_success'] = 'Activity logs cleared. New actions will appear here; sales and stock data were not removed.';
    } catch (Throwable $e) {
        $_SESSION['logs_flash_error'] = 'Could not clear logs: ' . $e->getMessage();
    }
    header('Location: logs');
    exit;
}

if (!empty($_SESSION['logs_flash_success'])) {
    $logsFlashSuccess = (string) $_SESSION['logs_flash_success'];
    unset($_SESSION['logs_flash_success']);
}
if (!empty($_SESSION['logs_flash_error'])) {
    $logsFlashError = (string) $_SESSION['logs_flash_error'];
    unset($_SESSION['logs_flash_error']);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Activity Logs</title>
    <script src="../navigation.js?v=bc2" async></script>
    <link rel="icon" href="favicon.ico" type="image/png">
    <link href="../src/output.css" rel="stylesheet">
    <link rel="stylesheet" href="../src/font-awesome/css/all.min.css">

    <style>
        .sidebar {
            position: fixed;
            height: 100%;
        }
        .content {
            margin-left: 250px; /* Adjust this value based on the width of your sidebar */
        }
        .logs-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11px;
            line-height: 1.2;
        }
        .logs-table thead th {
            padding: 4px 6px;
            text-align: left;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: #6b7280;
            background: #f9fafb;
            border-bottom: 1px solid #e5e7eb;
        }
        .logs-table thead th.logs-th-amt {
            text-align: right;
        }
        .logs-row:hover {
            background: #f9fafb;
        }
        .logs-cell {
            padding: 2px 6px;
            border-bottom: 1px solid #f3f4f6;
            vertical-align: middle;
        }
        .logs-toolbar {
            position: sticky;
            top: 0;
            z-index: 40;
            margin: 0 -0.75rem 0.5rem;
            padding: 0.5rem 0.75rem 0.375rem;
            background: rgba(249, 250, 251, 0.96);
            border-bottom: 1px solid #e5e7eb;
            backdrop-filter: blur(6px);
        }
        .logs-title {
            font-size: 0.9375rem;
            font-weight: 600;
            color: #111827;
            line-height: 1.25;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .logs-title-muted {
            font-weight: 500;
            color: #6b7280;
        }
        .logs-field {
            height: 1.75rem;
            padding: 0 0.5rem;
            font-size: 11px;
            border: 1px solid #d1d5db;
            border-radius: 0.375rem;
            background: #fff;
        }
        .logs-field:focus {
            outline: none;
            border-color: #0d9488;
            box-shadow: 0 0 0 1px #0d9488;
        }
        .logs-btn {
            height: 1.75rem;
            padding: 0 0.625rem;
            font-size: 11px;
            font-weight: 600;
            border-radius: 0.375rem;
            line-height: 1.75rem;
        }
        .logs-quick {
            display: flex;
            flex-wrap: nowrap;
            gap: 0.25rem;
            overflow-x: auto;
            padding-bottom: 2px;
            -webkit-overflow-scrolling: touch;
        }
        .logs-quick::-webkit-scrollbar {
            height: 0;
        }
        .logs-pill {
            display: inline-block;
            padding: 1px 5px;
            border-radius: 4px;
            font-size: 9px;
            font-weight: 600;
            line-height: 1.3;
            max-width: 5.5rem;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .logs-filter-chip {
            display: inline-flex;
            align-items: center;
            padding: 2px 8px;
            border-radius: 9999px;
            font-size: 10px;
            font-weight: 500;
            border: 1px solid #e5e7eb;
            background: #fff;
            color: #374151;
            text-decoration: none;
            white-space: nowrap;
        }
        .logs-filter-chip:hover {
            background: #f3f4f6;
            border-color: #d1d5db;
        }
        .logs-filter-chip.is-active {
            background: #0f766e;
            border-color: #0f766e;
            color: #fff;
        }
        .table-container {
            border-radius: 0.5rem;
            overflow: hidden;
            box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
        }
    </style>
</head>
<body style="background-color:rgb(249 250 251 / var(--tw-bg-opacity, 1))">

    <div class="flex">
        <div class="sidebar">
            <?php include 'sidebar.php'; ?>
        </div>
        <div class="content flex-1 lg:ml-64">
            <div id="mobileOverlay" class="mobile-overlay lg:hidden" onclick="closeSidebar()"></div>
            <div class="w-full px-3 py-2 lg:px-4 lg:py-3">
                <?php if ($logsFlashSuccess !== ''): ?>
                    <div class="mb-2 rounded-md border border-green-200 bg-green-50 px-3 py-2 text-xs text-green-800"><?= htmlspecialchars($logsFlashSuccess, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
                <?php if ($logsFlashError !== ''): ?>
                    <div class="mb-2 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-800"><?= htmlspecialchars($logsFlashError, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <?php
                require_once __DIR__ . '/../audit_log_helper.php';
                $logsPerPage = 40;
                $logsPage = isset($_GET['page']) ? (int) $_GET['page'] : 1;
                $logsHasPrev = false;
                $logsHasNext = false;
                $logsFilters = auditLogNormalizeListFilters($_GET);
                $logsUserOptions = [];
                $logs = [];
                try {
                    $pos_db = new PDO('sqlite:../pos.db');
                    $pos_db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    $user_db = null;
                    try {
                        $user_db = new PDO('sqlite:../user.db');
                        $user_db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                        $logsUserOptions = auditLogFetchDistinctUsernames($user_db);
                    } catch (PDOException $e) {
                    }
                    $logsResult = buildAuditLogActivityPage($pos_db, $user_db, $logsPage, $logsPerPage, $logsFilters);
                    $logs = $logsResult['logs'];
                    $logsPage = $logsResult['page'];
                    $logsHasPrev = $logsResult['has_prev'];
                    $logsHasNext = $logsResult['has_next'];
                } catch (PDOException $e) {
                    $logs = [];
                    $error = "Error fetching logs: " . $e->getMessage();
                }

                $logsChip = function (array $merge, int $page = 1) use ($logsFilters): string {
                    return auditLogBuildListQuery(array_merge($logsFilters, $merge), $page);
                };
                $logsPageUrl = function (int $page) use ($logsFilters): string {
                    return auditLogBuildListQuery($logsFilters, $page);
                };
                $logsRange = $logsFilters['range'] ?? '30d';
                $logsSource = $logsFilters['source'] ?? '';
                $logsRangeLabel = auditLogActivityRangeOptions()[$logsRange] ?? 'Last 30 days';
                $logsSourceLabel = $logsSource !== ''
                    ? (auditLogActivitySourceOptions()[$logsSource] ?? $logsSource)
                    : 'All types';
                ?>

                <?php if (!empty($error)): ?>
                    <div class="bg-red-50 border border-red-200 text-red-700 px-3 py-2 rounded-md mb-2 text-xs">
                        <?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endif; ?>

                <div class="logs-toolbar">
                    <div class="flex items-center gap-2 mb-1.5 min-w-0">
                        <a href="settings" class="inline-flex shrink-0 items-center justify-center w-7 h-7 rounded-md border border-gray-300 bg-white text-gray-600 hover:bg-gray-50" title="Back to settings">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                        </a>
                        <div class="hamburger lg:hidden bg-[#f3f4f6] p-1.5 shrink-0" onclick="toggleSidebar()">
                            <span></span><span></span><span></span>
                        </div>
                        <p class="logs-title min-w-0 flex-1">
                            Settings <span class="logs-title-muted">/ Activity logs</span>
                        </p>
                        <span class="hidden sm:inline text-[10px] text-gray-500 shrink-0"><?= (int) count($logs) ?> rows · p.<?= (int) $logsPage ?></span>
                        <?php if ($isAdminUser): ?>
                        <form id="clearLogsForm" method="POST" action="logs" class="shrink-0" onsubmit="return confirmClearActivityLogs(event);">
                            <input type="hidden" name="clear_activity_logs" value="1">
                            <input type="hidden" name="confirm_clear" id="confirm_clear_input" value="">
                            <button type="submit" class="logs-btn border border-red-200 text-red-700 bg-white hover:bg-red-50 whitespace-nowrap" title="Clear log view">
                                <i class="fas fa-trash-alt text-[10px]" aria-hidden="true"></i>
                                <span class="hidden md:inline ml-1">Clear</span>
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <form method="get" action="logs" class="flex flex-wrap items-center gap-1.5">
                        <input type="text" id="logs_q" name="q" value="<?= htmlspecialchars($logsFilters['q'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="Search…" title="Search order #, product, user, tab"
                               class="logs-field flex-1 min-w-[7rem] max-w-[14rem]">
                        <select id="logs_source" name="source" class="logs-field max-w-[7.5rem]" title="Activity type">
                            <?php foreach (auditLogActivitySourceOptions() as $optVal => $optLabel): ?>
                            <option value="<?= htmlspecialchars($optVal, ENT_QUOTES, 'UTF-8') ?>" <?= ($logsFilters['source'] ?? '') === $optVal ? 'selected' : '' ?>><?= htmlspecialchars($optLabel, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select id="logs_user" name="user" class="logs-field max-w-[6.5rem]" title="User">
                            <option value="">All users</option>
                            <?php foreach ($logsUserOptions as $uname): ?>
                            <option value="<?= htmlspecialchars($uname, ENT_QUOTES, 'UTF-8') ?>" <?= ($logsFilters['user'] ?? '') === $uname ? 'selected' : '' ?>><?= htmlspecialchars($uname, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select id="logs_range" name="range" class="logs-field max-w-[6.5rem]" title="Date range">
                            <?php foreach (auditLogActivityRangeOptions() as $optVal => $optLabel): ?>
                            <option value="<?= htmlspecialchars($optVal, ENT_QUOTES, 'UTF-8') ?>" <?= $logsRange === $optVal ? 'selected' : '' ?>><?= htmlspecialchars($optLabel, ENT_QUOTES, 'UTF-8') ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="hidden" name="page" value="1">
                        <button type="submit" class="logs-btn bg-teal-600 text-white hover:bg-teal-700">Apply</button>
                        <a href="logs" class="logs-btn border border-gray-300 text-gray-700 bg-white hover:bg-gray-50 inline-flex items-center">Reset</a>
                    </form>
                    <div class="logs-quick mt-1.5" aria-label="Quick filters">
                        <?php foreach (auditLogActivityRangeOptions() as $rangeKey => $rangeLabel): ?>
                        <a href="<?= htmlspecialchars($logsChip(['range' => $rangeKey], 1), ENT_QUOTES, 'UTF-8') ?>" class="logs-filter-chip <?= $logsRange === $rangeKey ? 'is-active' : '' ?>"><?= htmlspecialchars($rangeLabel, ENT_QUOTES, 'UTF-8') ?></a>
                        <?php endforeach; ?>
                        <span class="text-gray-300 px-0.5 self-center">|</span>
                        <?php
                        $quickTypes = [
                            '' => 'All',
                            'sale' => 'Sales',
                            'auth' => 'Logins',
                            'receiving' => 'Recv',
                            'opening_stock' => 'Open',
                            'closing_stock' => 'Close',
                            'adjustment' => 'Adj',
                            'void' => 'Void',
                        ];
                        foreach ($quickTypes as $typeKey => $typeLabel):
                        ?>
                        <a href="<?= htmlspecialchars($logsChip(['source' => $typeKey], 1), ENT_QUOTES, 'UTF-8') ?>" class="logs-filter-chip <?= $logsSource === $typeKey ? 'is-active' : '' ?>"><?= htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8') ?></a>
                        <?php endforeach; ?>
                    </div>
                    <p class="mt-1 text-[10px] text-gray-500 truncate" title="<?= htmlspecialchars($logsRangeLabel . ' · ' . $logsSourceLabel, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($logsRangeLabel, ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($logsSourceLabel, ENT_QUOTES, 'UTF-8') ?><?= ($logsFilters['user'] ?? '') !== '' ? ' · ' . htmlspecialchars($logsFilters['user'], ENT_QUOTES, 'UTF-8') : '' ?>
                    </p>
                </div>

                <div class="bg-white border border-gray-200 rounded-lg overflow-hidden shadow-sm">
                    <div class="table-container">
                        <table class="logs-table min-w-full">
                            <thead>
                                <tr>
                                    <th class="w-28">Time</th>
                                    <th class="w-24">User</th>
                                    <th>Activity</th>
                                    <th class="logs-th-amt w-20">Amt</th>
                                </tr>
                            </thead>
                            <tbody id="logsTableBody">
                                <?php if (empty($logs)): ?>
                                    <tr>
                                        <td colspan="4" class="logs-cell py-8 text-center text-gray-500 italic">No activity logs match these filters</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($logs as $log): ?>
                                        <?php include __DIR__ . '/../includes/audit_log_table_row.php'; ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>

                        <!-- Pagination Controls -->
                        <div class="px-3 py-2 bg-gray-50 border-t border-gray-200">
                            <div class="flex flex-wrap justify-between items-center gap-4">
                                <div class="flex gap-2">
                                    <?php if ($logsHasPrev): ?>
                                    <a href="<?= htmlspecialchars($logsPageUrl(1), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center px-2 py-1 border border-gray-300 text-xs font-medium rounded text-gray-700 bg-white hover:bg-gray-50" aria-label="First page">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 19l-7-7 7-7m8 14l-7-7 7-7"></path>
                                        </svg>
                                    </a>
                                    <a href="<?= htmlspecialchars($logsPageUrl($logsPage - 1), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center px-2 py-1 border border-gray-300 text-xs font-medium rounded text-gray-700 bg-white hover:bg-gray-50">
                                        <svg class="w-3 h-3 mr-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                                        </svg>
                                        Prev
                                    </a>
                                    <?php else: ?>
                                    <span class="inline-flex items-center px-2 py-1 border border-gray-200 text-xs text-gray-400 bg-gray-100 rounded cursor-not-allowed">Prev</span>
                                    <?php endif; ?>
                                </div>
                                <div class="flex items-center gap-4">
                                    <span class="text-xs text-gray-600">Page <?= (int) $logsPage ?><?= $logsHasNext ? '' : ' · end' ?></span>
                                    <form method="get" action="logs" class="flex items-center gap-2">
                                        <?php foreach ($logsFilters as $fk => $fv): ?>
                                            <?php if ($fv === '' || ($fk === 'range' && $fv === '30d')) { continue; } ?>
                                        <input type="hidden" name="<?= htmlspecialchars((string) $fk, ENT_QUOTES, 'UTF-8') ?>" value="<?= htmlspecialchars((string) $fv, ENT_QUOTES, 'UTF-8') ?>">
                                        <?php endforeach; ?>
                                        <input type="number" name="page" min="1" value="<?= (int) $logsPage ?>" class="w-16 px-2 py-1 border border-gray-300 rounded text-xs" placeholder="Page">
                                        <button type="submit" class="inline-flex items-center px-2 py-1 text-xs font-medium rounded text-white bg-teal-600 hover:bg-teal-700">Go</button>
                                    </form>
                                </div>
                                <div class="flex gap-2">
                                    <?php if ($logsHasNext): ?>
                                    <a href="<?= htmlspecialchars($logsPageUrl($logsPage + 1), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center px-2 py-1 border border-gray-300 text-xs font-medium rounded text-gray-700 bg-white hover:bg-gray-50">
                                        Next
                                        <svg class="w-3 h-3 ml-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                        </svg>
                                    </a>
                                    <?php else: ?>
                                    <span class="inline-flex items-center px-2 py-1 border border-gray-200 text-xs text-gray-400 bg-gray-100 rounded cursor-not-allowed">Next</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    function confirmClearActivityLogs(event) {
        var typed = window.prompt(
            'This hides all current activity log entries (sales and stock data stay in the system).\n\nType CLEAR to confirm:'
        );
        if (typed === null) {
            event.preventDefault();
            return false;
        }
        if (typed.trim().toUpperCase() !== 'CLEAR') {
            alert('You must type CLEAR exactly to confirm.');
            event.preventDefault();
            return false;
        }
        document.getElementById('confirm_clear_input').value = 'CLEAR';
        return true;
    }
    </script>
</body>
</html>
