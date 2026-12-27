<?php

declare(strict_types=1);

require_once __DIR__ . '/cashier_cashup_settings_helper.php';

function cashupEmailText(string $value): string
{
    $converted = @iconv('UTF-8', 'windows-1252//TRANSLIT', $value);
    if ($converted === false || $converted === '') {
        $converted = preg_replace('/[^\x20-\x7E]/', ' ', $value) ?? $value;
    }

    return $converted;
}

function cashupEmailFirstAmount(array $receipt, array $keys): ?float
{
    foreach ($keys as $key) {
        if (!array_key_exists($key, $receipt) || $receipt[$key] === '' || $receipt[$key] === null) {
            continue;
        }

        return round((float) $receipt[$key], 2);
    }

    return null;
}

/**
 * @return list<array{label: string, amount: float}>
 */
function cashupEmailReportRows(array $receipt): array
{
    $definitions = [
        ['Cash sales (expected)', ['cash_sales_expected', 'total_cash_sales', 'cash_sales']],
        ['Cash in till', ['cash_in_till', 'expected_cash', 'cash_available_in_till']],
        ['Cash on hand', ['cash_on_hand', 'actual_cash_in_till']],
        ['Cash over / short', ['over_short', 'cash_difference']],
        ['Card / EFT sales (expected)', ['card_sales_expected', 'total_eft_sales', 'eft_sales']],
        ['EFT on hand', ['eft_on_hand']],
        ['EFT over / short', ['eft_over_short']],
        ['Unpaid credit', ['unpaid_credit_sales', 'credit_unpaid', 'unpaid_credit']],
        ['Open tabs', ['open_tabs_balance', 'open_tabs']],
        ['Credit returns', ['credit_returns']],
        ['Expenses', ['expenses', 'total_expense']],
        ['Tips', ['tips', 'tips_system']],
        ['Cash back', ['cash_back_system', 'cash_back']],
        ['Hubbly cash back', ['cash_back_hubbly', 'hubbly']],
        ['Hansa cash back', ['cash_back_hansa']],
        ['Wine cash back', ['cash_back_wine']],
        ['Beerhouse cash back', ['cash_back_beerhouse', 'beerhouse']],
        ['Customer cash back', ['cash_back_customer']],
        ['Voids', ['voids']],
        ['Refunds', ['refunds']],
        ['Damages', ['damages']],
        ['Total sales', ['grand_total', 'total_income', 'total_items_sold']],
    ];

    $rows = [];
    foreach ($definitions as [$label, $keys]) {
        $amount = cashupEmailFirstAmount($receipt, $keys);
        if ($amount === null) {
            continue;
        }
        $rows[] = ['label' => $label, 'amount' => $amount];
    }

    return $rows;
}

function cashupEmailPeriodLabel(array $receipt): string
{
    $period = trim((string) ($receipt['date_range'] ?? $receipt['range_label'] ?? ''));
    if ($period === '') {
        $period = trim((string) ($receipt['date'] ?? ''));
    }

    return $period !== '' ? $period : date('Y-m-d');
}

function cashupEmailStaffLabel(array $receipt): string
{
    $staff = trim((string) ($receipt['filter_cashier_name'] ?? $receipt['staff_name'] ?? $receipt['cashier_name'] ?? ''));
    if ($staff === '' || strcasecmp($staff, 'all') === 0) {
        return 'All Staff';
    }

    return $staff;
}

/**
 * @return array<string, string> email => display name
 */
function cashupEmailRecipientMap(): array
{
    $emails = [];
    try {
        $userDb = new PDO('sqlite:' . dirname(__DIR__) . '/user.db');
        $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $rows = $userDb->query('SELECT username, email FROM users')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $email = strtolower(trim((string) ($row['email'] ?? '')));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $name = trim((string) ($row['username'] ?? ''));
            $emails[$email] = $name !== '' ? $name : $email;
        }
    } catch (Throwable $e) {
        error_log('cashup email recipients: ' . $e->getMessage());
    }

    if ($emails === []) {
        $emails['info.easystockna@gmail.com'] = 'Simsil Tech Solutions';
    }

    return $emails;
}

function cashupEmailBusinessName(): string
{
    try {
        $infoDb = new PDO('sqlite:' . dirname(__DIR__) . '/info.db');
        $infoDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $name = trim((string) $infoDb->query('SELECT name FROM business_info LIMIT 1')->fetchColumn());
        if ($name !== '') {
            return $name;
        }
    } catch (Throwable $e) {
    }

    return 'POS System';
}

function cashupEmailBuildPdf(array $receipt, string $printedBy, string $businessName): string
{
    $pdf = new CashupEmailPDF();
    $pdf->AliasNbPages();
    $pdf->AddPage();
    $pdf->SetFont('Arial', 'B', 14);
    $pdf->Cell(0, 8, cashupEmailText($businessName), 0, 1, 'C');
    $pdf->SetFont('Arial', 'B', 12);
    $pdf->Cell(0, 8, 'Cash Up Report', 0, 1, 'C');
    $pdf->SetFont('Arial', '', 10);
    $pdf->Cell(0, 6, cashupEmailText('Period: ' . cashupEmailPeriodLabel($receipt)), 0, 1, 'C');
    $pdf->Cell(0, 6, cashupEmailText('Staff: ' . cashupEmailStaffLabel($receipt)), 0, 1, 'C');
    if ($printedBy !== '') {
        $pdf->Cell(0, 6, cashupEmailText('Printed by: ' . $printedBy), 0, 1, 'C');
    }
    $pdf->Cell(0, 6, cashupEmailText('Generated: ' . date('Y-m-d H:i:s')), 0, 1, 'C');
    $pdf->Ln(4);

    $pdf->SetFont('Arial', 'B', 10);
    $pdf->Cell(120, 8, 'Item', 1);
    $pdf->Cell(60, 8, 'Amount', 1, 1, 'R');
    $pdf->SetFont('Arial', '', 10);
    foreach (cashupEmailReportRows($receipt) as $row) {
        $pdf->Cell(120, 7, cashupEmailText($row['label']), 1);
        $pdf->Cell(60, 7, cashupEmailText('N$' . number_format($row['amount'], 2)), 1, 1, 'R');
    }

    return $pdf->Output('S');
}

require_once dirname(__DIR__) . '/fpdf/fpdf.php';

if (!class_exists('CashupEmailPDF')) {
    class CashupEmailPDF extends FPDF
    {
        public function Footer()
        {
            $this->SetY(-15);
            $this->SetFont('Arial', 'I', 8);
            $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
        }
    }
}

function dispatchCashupReceiptEmail(array $orderData): void
{
    if (empty($orderData['is_cashup_report']) && empty($orderData['is_cashup_master_report'])) {
        return;
    }

    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } else {
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
    }

    try {
        $printedBy = trim((string) ($_SESSION['username'] ?? ''));
        if ($printedBy === '') {
            $printedBy = trim((string) ($orderData['printed_by'] ?? $orderData['cashier_username'] ?? ''));
        }
        sendCashupReceiptEmail($orderData, $printedBy);
    } catch (Throwable $e) {
        error_log('cashup email after print: ' . $e->getMessage());
    }
}

/**
 * @return array{success: bool, message: string, skipped?: bool, recipients?: list<string>}
 */
function sendCashupReceiptEmail(array $receipt, string $printedBy): array
{
    $db = new PDO('sqlite:' . dirname(__DIR__) . '/pos.db');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    if (!loadCashupEmailAfterPrint($db)) {
        return [
            'success' => true,
            'skipped' => true,
            'message' => 'Cash up email is turned off',
        ];
    }

    $recipients = cashupEmailRecipientMap();
    $businessName = cashupEmailBusinessName();
    $period = cashupEmailPeriodLabel($receipt);
    $staff = cashupEmailStaffLabel($receipt);
    $rows = cashupEmailReportRows($receipt);
    $pdfContent = cashupEmailBuildPdf($receipt, $printedBy, $businessName);
    $fileName = 'Cash_Up_Report_' . date('Y-m-d_H-i-s') . '.pdf';

    require_once dirname(__DIR__) . '/resetpass/PHPMailer/src/PHPMailer.php';
    require_once dirname(__DIR__) . '/resetpass/PHPMailer/src/SMTP.php';
    require_once dirname(__DIR__) . '/resetpass/PHPMailer/src/Exception.php';

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = 'smtp.gmail.com';
    $mail->SMTPAuth = true;
    $mail->Username = 'sourcecodedev6@gmail.com';
    $mail->Password = 'irfvlutirghpfbkl';
    $mail->SMTPSecure = 'tls';
    $mail->Port = 587;
    $mail->Timeout = 30;
    $mail->CharSet = 'UTF-8';
    $mail->setFrom('sourcecodedev6@gmail.com', 'POS System');
    foreach ($recipients as $email => $name) {
        $mail->addAddress($email, $name);
    }

    $summaryRows = '';
    $plainRows = '';
    foreach ($rows as $row) {
        $amount = 'N$' . number_format($row['amount'], 2);
        $summaryRows .= '<tr><td style="padding:8px;border-bottom:1px solid #e5e7eb;">'
            . htmlspecialchars($row['label'])
            . '</td><td style="padding:8px;border-bottom:1px solid #e5e7eb;text-align:right;">'
            . htmlspecialchars($amount)
            . '</td></tr>';
        $plainRows .= $row['label'] . ': ' . $amount . "\n";
    }

    $mail->isHTML(true);
    $mail->Subject = 'Cash Up Report - ' . $period;
    $mail->Body = '
        <div style="font-family:Arial,sans-serif;max-width:640px;margin:0 auto;">
            <h2 style="color:#0d9488;border-bottom:2px solid #0d9488;padding-bottom:10px;">Cash Up Report</h2>
            <p><strong>Business:</strong> ' . htmlspecialchars($businessName) . '</p>
            <p><strong>Period:</strong> ' . htmlspecialchars($period) . '</p>
            <p><strong>Staff:</strong> ' . htmlspecialchars($staff) . '</p>
            <p><strong>Printed by:</strong> ' . htmlspecialchars($printedBy !== '' ? $printedBy : 'Unknown') . '</p>
            <table style="width:100%;border-collapse:collapse;margin-top:16px;">' . $summaryRows . '</table>
            <p style="margin-top:20px;">The cash up receipt PDF is attached.</p>
            <p style="color:#6b7280;font-size:12px;">This is an automated message from the POS System.<br>Generated on ' . date('Y-m-d H:i:s') . '</p>
        </div>
    ';
    $mail->AltBody = "Cash Up Report\n\n"
        . "Business: $businessName\n"
        . "Period: $period\n"
        . "Staff: $staff\n"
        . "Printed by: " . ($printedBy !== '' ? $printedBy : 'Unknown') . "\n\n"
        . $plainRows
        . "\nPlease see the attached PDF.";
    $mail->addStringAttachment($pdfContent, $fileName, 'base64', 'application/pdf');

    try {
        $mail->send();
    } catch (Throwable $e) {
        $errorMessage = $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
        error_log('Cash up email failed: ' . $errorMessage);

        return [
            'success' => false,
            'message' => 'Email sending failed: ' . $errorMessage,
        ];
    }

    return [
        'success' => true,
        'message' => 'Email sent successfully',
        'recipients' => array_keys($recipients),
    ];
}
