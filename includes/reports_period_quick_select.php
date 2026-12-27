<?php
declare(strict_types=1);
?>
<div class="mb-4" id="standardPeriodQuickSelect">
    <label class="block text-sm font-medium text-gray-700 mb-2">Quick Select</label>
    <div class="period-selector">
        <button type="button" class="period-btn" onclick="setQuickPeriod('today', event)">Today</button>
        <button type="button" class="period-btn" onclick="setQuickPeriod('yesterday', event)">Yesterday</button>
        <button type="button" class="period-btn" onclick="setQuickPeriod('week', event)">This Week</button>
        <button type="button" class="period-btn" onclick="setQuickPeriod('month', event)">This Month</button>
        <button type="button" class="period-btn" onclick="setQuickPeriod('year', event)">This Year</button>
    </div>
</div>
<div class="mb-4 hidden" id="monthlyPeriodQuickSelect">
    <label class="block text-sm font-medium text-gray-700 mb-2">Month</label>
    <div class="period-selector">
        <button type="button" class="period-btn month-period-btn" data-month-period="this_month" onclick="drSetMonthlyQuickPeriod('this_month', 'startDate', 'endDate', 'startTime', 'endTime', event)">This month (to date)</button>
        <button type="button" class="period-btn month-period-btn" data-month-period="last_month" onclick="drSetMonthlyQuickPeriod('last_month', 'startDate', 'endDate', 'startTime', 'endTime', event)">Last month</button>
    </div>
    <label class="block text-sm font-medium text-gray-700 mb-1 mt-3">Or pick a month</label>
    <input type="month" id="reportPickMonth" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" onchange="drApplyReportPickMonth(this.value)">
</div>
