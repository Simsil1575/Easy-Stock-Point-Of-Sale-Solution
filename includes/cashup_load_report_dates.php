<?php
declare(strict_types=1);

/**
 * Sets $cashUpReportDates, $cashUpDefaultReportDate, and default hidden-range vars for cash-up UIs.
 * Requires $db (PDO pos). Reuses $menuBusinessHours when already defined.
 */
require_once __DIR__ . '/../business_day_helper.php';
require_once __DIR__ . '/../invoice_transactions_helper.php';

if (!isset($menuBusinessHours) || !is_array($menuBusinessHours)) {
    $menuBusinessHours = bdLoadBusinessHoursContext();
}

if (!isset($menuOpeningTime)) {
    $menuOpeningTime = htmlspecialchars(
        bdTimeForHtmlInput($menuBusinessHours['opening_time'] ?? null, '08:00'),
        ENT_QUOTES,
        'UTF-8'
    );
}
if (!isset($menuClosingTime)) {
    $menuClosingTime = htmlspecialchars(
        bdTimeForHtmlInput($menuBusinessHours['closing_time'] ?? null, '22:00'),
        ENT_QUOTES,
        'UTF-8'
    );
}
$cashUpDefaultReportDate = bdDefaultSelectedDate(
    $menuBusinessHours['closing_time'],
    !empty($menuBusinessHours['is_after_midnight']),
    $menuBusinessHours['opening_time']
);

$isCashUpOvernight = !empty($menuBusinessHours['is_after_midnight']);
if (!isset($cashUpStartDateDefault)) {
    $cashUpStartDateDefault = $cashUpDefaultReportDate;
}
if (!isset($cashUpEndDateDefault)) {
    $cashUpEndDateDefault = $isCashUpOvernight
        ? date('Y-m-d', strtotime($cashUpDefaultReportDate . ' +1 day'))
        : $cashUpDefaultReportDate;
}

$cashUpReportDates = bdFetchDistinctReportDates(
    $db,
    $menuBusinessHours['closing_time'],
    $isCashUpOvernight,
    $menuBusinessHours['opening_time']
);