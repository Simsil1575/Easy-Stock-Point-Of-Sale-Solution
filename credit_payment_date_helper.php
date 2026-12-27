<?php
/**
 * Payment date selection for credit tab / credit sale payments.
 * Cashiers may only record today's date without manager PIN; other dates require PIN.
 */

require_once __DIR__ . '/manager_pin_helper.php';

function creditPaymentTodayDate(): string
{
    return date('Y-m-d');
}

function creditPaymentRoleCanPickAnyDateWithoutPin(?string $role = null): bool
{
    if ($role === null) {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $role = strtolower(trim((string) ($_SESSION['role'] ?? '')));
    } else {
        $role = strtolower(trim($role));
    }

    return in_array($role, ['manager', 'admin'], true);
}

function creditPaymentParseDateInput(?string $raw): ?string
{
    $raw = trim((string) $raw);
    if ($raw === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return null;
    }
    [$year, $month, $day] = array_map('intval', explode('-', $raw));
    if (!checkdate($month, $day, $year)) {
        return null;
    }

    return $raw;
}

function creditPaymentBuildTimestamp(string $dateYmd, ?string $time = null): string
{
    if ($time !== null && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time)) {
        $timePart = strlen($time) === 5 ? $time . ':00' : $time;
    } else {
        $timePart = date('H:i:s');
    }

    return $dateYmd . ' ' . $timePart;
}

function creditPaymentRequiresPinForDate(string $paymentDateYmd, ?string $role = null): bool
{
    if (creditPaymentRoleCanPickAnyDateWithoutPin($role)) {
        return false;
    }

    return $paymentDateYmd !== creditPaymentTodayDate();
}

function creditPaymentValidateDateAuthorization(string $paymentDateYmd, ?string $managerPin, ?string $role = null): ?string
{
    if (!creditPaymentRequiresPinForDate($paymentDateYmd, $role)) {
        return null;
    }
    if (!managerVoidPinIsConfigured()) {
        return 'Manager void PIN is not set. Ask a manager to set it under Settings.';
    }
    if (!verifyManagerVoidPin(trim((string) $managerPin))) {
        return 'Invalid manager PIN. Enter manager PIN to record payment for a different date.';
    }

    return null;
}

/**
 * @return array{ok:bool,error?:string,date?:string,timestamp?:string}
 */
function creditPaymentResolveFromPost(array $post, ?string $role = null): array
{
    $today = creditPaymentTodayDate();
    $dateYmd = creditPaymentParseDateInput($post['payment_date'] ?? null) ?? $today;
    $managerPin = trim((string) ($post['manager_pin'] ?? ''));
    $error = creditPaymentValidateDateAuthorization($dateYmd, $managerPin, $role);
    if ($error !== null) {
        return ['ok' => false, 'error' => $error];
    }

    $timeRaw = trim((string) ($post['payment_time'] ?? ''));

    return [
        'ok' => true,
        'date' => $dateYmd,
        'timestamp' => creditPaymentBuildTimestamp($dateYmd, $timeRaw !== '' ? $timeRaw : null),
    ];
}

function creditPaymentRejectJson(string $message): void
{
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => $message]);
    exit();
}

function credit_payment_date_field_html(
    string $inputId = 'tabPaymentDate',
    string $pinFieldId = 'tabPaymentManagerPin',
    string $timeInputId = 'tabPaymentTime',
    bool $inModalHeader = false
): string {
    $today = htmlspecialchars(creditPaymentTodayDate(), ENT_QUOTES, 'UTF-8');
    $nowTime = htmlspecialchars(date('H:i'), ENT_QUOTES, 'UTF-8');

    if ($inModalHeader) {
        return <<<HTML
<div class="tab-payment-datetime inline-flex min-w-0 max-w-full items-center rounded border border-gray-200 bg-gray-50 text-xs sm:text-sm" title="Payment date and time">
    <input type="date" name="payment_date" id="{$inputId}" value="{$today}" required
           aria-label="Payment date"
           class="min-w-0 flex-1 border-0 bg-transparent py-0.5 pl-1.5 pr-0.5 text-gray-800 focus:ring-0 focus:outline-none">
    <span class="h-3.5 w-px shrink-0 bg-gray-200" aria-hidden="true"></span>
    <input type="time" name="payment_time" id="{$timeInputId}" value="{$nowTime}" required
           aria-label="Payment time"
           class="w-[4.5rem] shrink-0 border-0 bg-transparent py-0.5 pl-1 pr-1.5 text-gray-800 focus:ring-0 focus:outline-none">
</div>
<input type="hidden" name="manager_pin" id="{$pinFieldId}" value="">
HTML;
    }

    return <<<HTML
<div class="grid grid-cols-2 gap-3">
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1" for="{$inputId}">Payment date</label>
        <input type="date" name="payment_date" id="{$inputId}" value="{$today}" required
               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
    </div>
    <div>
        <label class="block text-sm font-medium text-gray-700 mb-1" for="{$timeInputId}">Time</label>
        <input type="time" name="payment_time" id="{$timeInputId}" value="{$nowTime}" required
               class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
    </div>
</div>
<input type="hidden" name="manager_pin" id="{$pinFieldId}" value="">
HTML;
}

function credit_payment_date_swal_field_html(
    string $inputId = 'creditPaymentDateInput',
    string $timeInputId = 'creditPaymentTimeInput'
): string {
    $today = htmlspecialchars(creditPaymentTodayDate(), ENT_QUOTES, 'UTF-8');
    $nowTime = htmlspecialchars(date('H:i'), ENT_QUOTES, 'UTF-8');

    return <<<HTML
<div class="grid grid-cols-2 gap-3 mt-3">
    <div>
        <label class="text-left text-sm font-medium text-gray-700 mb-1 block" for="{$inputId}">Payment date</label>
        <input id="{$inputId}" type="date" value="{$today}"
            class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500 text-sm">
    </div>
    <div>
        <label class="text-left text-sm font-medium text-gray-700 mb-1 block" for="{$timeInputId}">Time</label>
        <input id="{$timeInputId}" type="time" value="{$nowTime}"
            class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500 text-sm">
    </div>
</div>
HTML;
}

function credit_payment_date_page_config(string $verifyPinUrl = 'verify_manager_pin.php'): array
{
    return [
        'today' => creditPaymentTodayDate(),
        'canPickAnyDateWithoutPin' => creditPaymentRoleCanPickAnyDateWithoutPin(),
        'managerPinConfigured' => managerVoidPinIsConfigured(),
        'verifyPinUrl' => $verifyPinUrl,
    ];
}

function credit_payment_date_scripts_html(
    string $jsPath = 'js/credit_payment_date.js',
    string $verifyPinUrl = 'verify_manager_pin.php'
): string {
    $config = json_encode(
        credit_payment_date_page_config($verifyPinUrl),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    );
    $jsPath = htmlspecialchars($jsPath, ENT_QUOTES, 'UTF-8');

    return <<<HTML
<style>
.tab-payment-datetime input[type="date"],
.tab-payment-datetime input[type="time"] { font-size: 0.8125rem; line-height: 1.25rem; }
.tab-payment-datetime input[type="date"] { width: 7.5rem; max-width: 42vw; }
.tab-payment-datetime input[type="time"] { width: 4.35rem; }
.tab-payment-datetime input::-webkit-calendar-picker-indicator { margin: 0; padding: 0; opacity: 0.5; cursor: pointer; }
</style>
<script>window.creditPaymentDateConfig = {$config};</script>
<script>
if (typeof window.promptManagerVoidPin === 'undefined') {
    window.promptManagerVoidPin = function (options) {
        var opts = options || {};
        if (typeof Swal === 'undefined') {
            return Promise.resolve({ isConfirmed: false });
        }
        return Swal.fire({
            title: opts.title || 'Manager authorization',
            text: opts.text || 'Enter manager void PIN to continue.',
            icon: 'warning',
            input: 'password',
            inputLabel: 'Manager void PIN',
            inputAttributes: { autocapitalize: 'off', autocomplete: 'off', inputmode: 'numeric' },
            showCancelButton: true,
            confirmButtonText: opts.confirmButtonText || 'Confirm',
            cancelButtonText: 'Cancel',
            confirmButtonColor: opts.confirmButtonColor || '#0f766e',
            cancelButtonColor: '#6B7280',
            focusConfirm: false
        });
    };
}
</script>
<script src="{$jsPath}"></script>
HTML;
}
