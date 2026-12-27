<?php
/**
 * @var array $log
 */
$source = (string) ($log['source'] ?? '');
if ($source === 'auth') {
    $sourceClass = 'bg-purple-100 text-purple-800';
} elseif ($source === 'sale') {
    $sourceClass = 'bg-teal-100 text-teal-800';
} elseif ($source === 'receiving') {
    $sourceClass = 'bg-indigo-100 text-indigo-800';
} elseif ($source === 'adjustment') {
    $sourceClass = 'bg-orange-100 text-orange-800';
} elseif ($source === 'opening_stock') {
    $sourceClass = 'bg-green-100 text-green-800';
} elseif ($source === 'closing_stock') {
    $sourceClass = 'bg-yellow-100 text-yellow-800';
} elseif ($source === 'void') {
    $sourceClass = 'bg-red-100 text-red-800';
} elseif ($source === 'product') {
    $sourceClass = 'bg-rose-100 text-rose-800';
} elseif ($source === 'expense') {
    $sourceClass = 'bg-amber-100 text-amber-800';
} else {
    $sourceClass = 'bg-blue-100 text-blue-800';
}
$action = (string) ($log['action_type'] ?? '');
$typeLabel = ucwords(str_replace('_', ' ', $source !== '' ? $source : 'activity'));
$actionLabel = ucwords(str_replace('_', ' ', $action));
$detail = (string) ($log['detail'] ?? '-');
$userLabel = (string) ($log['username'] ?: ($log['user_id'] ?? '-') ?: '-');
$amountLabel = isset($log['amount']) && $log['amount'] !== null && $log['amount'] !== ''
    ? 'N$' . number_format((float) $log['amount'], 2)
    : '';
$timeLabel = !empty($log['action_time']) ? date('M j, g:i A', strtotime((string) $log['action_time'])) : '-';
$activityTitle = trim($actionLabel . ($detail !== '-' ? ' — ' . $detail : ''));
?>
<tr class="logs-row">
    <td class="logs-cell logs-cell-time whitespace-nowrap text-gray-500" title="<?= htmlspecialchars((string) ($log['action_time'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
        <?= htmlspecialchars($timeLabel, ENT_QUOTES, 'UTF-8') ?>
    </td>
    <td class="logs-cell logs-cell-user whitespace-nowrap text-gray-700 font-medium max-w-[7rem] truncate" title="<?= htmlspecialchars($userLabel, ENT_QUOTES, 'UTF-8') ?>">
        <?= htmlspecialchars($userLabel, ENT_QUOTES, 'UTF-8') ?>
    </td>
    <td class="logs-cell logs-cell-activity min-w-0">
        <div class="flex items-center gap-1.5 min-w-0">
            <span class="logs-pill shrink-0 <?= $sourceClass ?>"><?= htmlspecialchars($typeLabel, ENT_QUOTES, 'UTF-8') ?></span>
            <span class="truncate text-gray-600" title="<?= htmlspecialchars($activityTitle, ENT_QUOTES, 'UTF-8') ?>">
                <?= htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') ?>
            </span>
        </div>
    </td>
    <td class="logs-cell logs-cell-amt whitespace-nowrap text-right text-gray-700 tabular-nums">
        <?= $amountLabel !== '' ? htmlspecialchars($amountLabel, ENT_QUOTES, 'UTF-8') : '<span class="text-gray-300">—</span>' ?>
    </td>
</tr>