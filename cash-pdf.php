<?php
// cash_pdf.php - Generate PDF cash-up report using FPDF

// Buffer output so PHP notices/warnings never corrupt the binary PDF download.
ob_start();
ini_set('display_errors', '0');

require __DIR__ . '/fpdf/fpdf.php';

class CashupPDF extends FPDF {
    // Page header
    function Header() {
        // Logo (if you have one)
        // $this->Image('logo.png', 10, 6, 30);
        
        // Title
        $this->SetFont('Arial', 'B', 16);
        $this->Cell(0, 10, 'Daily Cash-up Report', 0, 1, 'C');
        
        // Date
        $this->SetFont('Arial', '', 12);
        $this->Cell(0, 10, 'Date: ' . $_POST['date'], 0, 1, 'C');
        $this->Ln(5);
    }

    // Page footer
    function Footer() {
        $this->SetY(-15);
        $this->SetFont('Arial', 'I', 8);
        $this->Cell(0, 10, 'Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
    }
}

// Get data from POST request
if (isset($_POST['is_cashup']) && $_POST['is_cashup'] === 'true') {
    // Create new PDF instance
    $pdf = new CashupPDF();
    $pdf->AliasNbPages();
    $pdf->AddPage();
    
    // Set font
    $pdf->SetFont('Arial', '', 12);
    
    // Add cashier information
    $pdf->SetFont('Arial', 'B', 12);
    $cashierPosted = trim((string) ($_POST['cashier_username'] ?? ''));
    $cashierLabel = ($cashierPosted === '' || strtolower($cashierPosted) === 'all') ? 'All Staff' : $cashierPosted;
    $pdf->Cell(0, 10, 'Staff: ' . $cashierLabel, 0, 1);
    $printedBy = trim((string) ($_POST['printed_by'] ?? ''));
    if ($printedBy !== '' && strtolower($printedBy) !== strtolower($cashierPosted)) {
        $pdf->SetFont('Arial', '', 11);
        $pdf->Cell(0, 8, 'Printed by: ' . $printedBy, 0, 1);
        $pdf->SetFont('Arial', 'B', 12);
    }
    $pdf->Ln(10);
    
    // =====================
    // Totals aligned with admin/reports.php (same business day + cashier logic)
    // =====================
    $cashDisplay = 0.0;
    $eftDisplay = 0.0;
    $unpaidDisplay = 0.0;
    $totalIncome = 0.0;
    $totalExpense = 0.0;
    $cashSales = 0.0;
    $creditUnpaid = 0.0;
    $creditCash = 0.0;
    $creditEft = 0.0;
    $eftSales = 0.0;
    $netAmount = 0.0;

    try {
        require_once __DIR__ . '/business_day_helper.php';
        require_once __DIR__ . '/cash_transactions_totals_helper.php';
        require_once __DIR__ . '/includes/sales_report_cashier_filter.php';

        $bdCtx = bdLoadBusinessHoursContext(__DIR__ . '/info.db');
        $closingTime = $bdCtx['closing_time'];
        $isAfterMidnight = (bool) $bdCtx['is_after_midnight'];

        $selectedDate = trim((string) ($_POST['business_date'] ?? $_POST['date'] ?? ''));
        if ($selectedDate === '') {
            $selectedDate = bdDefaultSelectedDate($closingTime, $isAfterMidnight, $bdCtx['opening_time'] ?? null);
        }
        $nextDay = date('Y-m-d', strtotime($selectedDate . ' +1 day'));

        $db = new PDO('sqlite:' . __DIR__ . '/pos.db');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $cashierUsername = trim((string) ($_POST['cashier_username'] ?? ''));
        $cashierUserId = '';
        if ($cashierUsername !== '' && strtolower($cashierUsername) !== 'all') {
            try {
                $userDb = new PDO('sqlite:' . __DIR__ . '/user.db');
                $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $cashierCtx = salesReportResolveCashierContext($userDb, $cashierUsername);
                $cashierUserId = (string) ($cashierCtx['user_id'] ?? '');
            } catch (Throwable $e) {
                $cashierUserId = '';
            }
        }

        $individualCashier = $cashierUsername !== '' && strtolower($cashierUsername) !== 'all' && $cashierUserId !== '';

        $hasPostedDailyReport = isset($_POST['daily_report_cash_sales'], $_POST['daily_report_eft_payments']);
        if ($hasPostedDailyReport) {
            $cashDisplay = (float) $_POST['daily_report_cash_sales'];
            $eftDisplay = (float) $_POST['daily_report_eft_payments'];
            $unpaidDisplay = (float) ($_POST['daily_report_unpaid_credit'] ?? $_POST['unpaid_credit'] ?? 0);
        } elseif ($individualCashier) {
            $cashDisplay = computeDailyReportCashSalesDisplayForCashier(
                $db,
                $selectedDate,
                $nextDay,
                $closingTime,
                $isAfterMidnight,
                $cashierUsername,
                $cashierUserId
            );
            $eftDisplay = computeDailyReportEftPaymentsDisplayForCashier(
                $db,
                $selectedDate,
                $nextDay,
                $closingTime,
                $isAfterMidnight,
                $cashierUsername,
                $cashierUserId
            );
        } else {
            $cashDisplay = computeDailyReportCashSalesDisplay($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
            $eftDisplay = computeDailyReportEftPaymentsDisplay($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
        }

        if (!$hasPostedDailyReport) {
            $bdWhereCreated = bdSingleDayWhereSql('created_at', ':selectedDate', ':nextDay', $closingTime, $isAfterMidnight);
            $creditSalesQuery = $db->prepare("
                SELECT COALESCE(SUM(CASE
                    WHEN payment_status = 'unpaid' THEN total_amount - paid_amount
                    WHEN payment_status = 'partial' THEN total_amount - paid_amount
                    ELSE 0
                END), 0) AS total_unpaid
                FROM credit_sales
                WHERE ({$bdWhereCreated})
            ");
            bdBindSingleDayParams($creditSalesQuery, $selectedDate, $nextDay);
            $creditSalesQuery->execute();
            $unpaidDisplay = (float) ($creditSalesQuery->fetchColumn() ?: 0);
        }

        $totalExpense = sumExpenseReportTotal($db, $selectedDate, $nextDay, $closingTime, $isAfterMidnight);
        $totalIncome = round($cashDisplay + $eftDisplay + $unpaidDisplay, 2);
        $cashSales = $cashDisplay;
        $eftSales = $eftDisplay;
        $creditUnpaid = $unpaidDisplay;

        $periodLabel = trim((string) ($_POST['date_range'] ?? ''));
        if ($periodLabel !== '') {
            $pdf->SetFont('Arial', '', 11);
            $pdf->Cell(0, 8, 'Period: ' . $periodLabel, 0, 1, 'C');
            $pdf->Ln(2);
        }

        $pdf->SetFont('Arial', 'B', 14);
        $pdf->Cell(0, 10, 'Summary', 0, 1, 'C');
        $pdf->Ln(5);
        $pdf->SetFont('Arial', '', 12);

        $pdf->Cell(80, 10, 'Cash Sales:', 0, 0, 'L');
        $pdf->Cell(50, 10, 'N$' . number_format($cashDisplay, 2), 0, 1, 'R');

        $pdf->Cell(80, 10, 'EFT Payments:', 0, 0, 'L');
        $pdf->Cell(50, 10, 'N$' . number_format($eftDisplay, 2), 0, 1, 'R');

        $pdf->Cell(80, 10, 'Unpaid Credit:', 0, 0, 'L');
        $pdf->Cell(50, 10, 'N$' . number_format($unpaidDisplay, 2), 0, 1, 'R');

        $pdf->Ln(3);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->Line($pdf->GetX() + 10, $pdf->GetY(), $pdf->GetX() + 130, $pdf->GetY());
        $pdf->Ln(5);

        $pdf->SetFont('Arial', 'B', 12);
        $pdf->Cell(80, 10, 'Total Revenue:', 0, 0, 'L');
        $pdf->Cell(50, 10, 'N$' . number_format($totalIncome, 2), 0, 1, 'R');

        $pdf->Cell(80, 10, 'Total Expenses:', 0, 0, 'L');
        $pdf->Cell(50, 10, 'N$' . number_format($totalExpense, 2), 0, 1, 'R');

        $expectedCash = floatval($_POST['expected_cash'] ?? $_POST['cash_available_in_till'] ?? $_POST['cash_in_till'] ?? 0);
        if ($expectedCash > 0) {
            $pdf->Ln(5);
            $pdf->SetFont('Arial', 'B', 12);
            $pdf->Cell(80, 10, 'Expected Cash in Till:', 0, 0, 'L');
            $pdf->Cell(50, 10, 'N$' . number_format($expectedCash, 2), 0, 1, 'R');
        }

        $showCashVerification = empty($_POST['skip_cash_verification'])
            && isset($_POST['actual_cash_in_till'])
            && $_POST['actual_cash_in_till'] !== '';

        if ($showCashVerification) {
            $cashOnHand = floatval($_POST['cash_on_hand'] ?? $_POST['actual_cash_in_till'] ?? 0);
            $actualCash = floatval($_POST['actual_cash_in_till']);
            $difference = floatval($_POST['cash_difference'] ?? ($actualCash - $expectedCash));

            $pdf->Ln(3);
            $pdf->Cell(80, 10, 'Cash on Hand:', 0, 0, 'L');
            $pdf->Cell(50, 10, 'N$' . number_format($cashOnHand, 2), 0, 1, 'R');
            $pdf->Cell(80, 10, 'Actual Cash in Till:', 0, 0, 'L');
            $pdf->Cell(50, 10, 'N$' . number_format($actualCash, 2), 0, 1, 'R');
            $pdf->Cell(80, 10, ($difference >= 0 ? 'Surplus:' : 'Shortage:'), 0, 0, 'L');
            if ($difference != 0) {
                $pdf->SetTextColor($difference > 0 ? 0 : 255, 0, 0);
            }
            $pdf->Cell(50, 10, 'N$' . number_format(abs($difference), 2), 0, 1, 'R');
            $pdf->SetTextColor(0, 0, 0);

            if (isset($_POST['eft_on_hand']) && $_POST['eft_on_hand'] !== '') {
                $eftExpected = floatval($_POST['eft_expected'] ?? $_POST['eft_sales_total'] ?? 0);
                $eftOnHand = floatval($_POST['eft_on_hand']);
                $eftDifference = floatval($_POST['eft_over_short'] ?? ($eftOnHand - $eftExpected));
                $pdf->Ln(3);
                $pdf->Cell(80, 10, 'EFT Expected:', 0, 0, 'L');
                $pdf->Cell(50, 10, 'N$' . number_format($eftExpected, 2), 0, 1, 'R');
                $pdf->Cell(80, 10, 'EFT on Hand:', 0, 0, 'L');
                $pdf->Cell(50, 10, 'N$' . number_format($eftOnHand, 2), 0, 1, 'R');
                $pdf->Cell(80, 10, ($eftDifference >= 0 ? 'EFT Surplus:' : 'EFT Shortage:'), 0, 0, 'L');
                if ($eftDifference != 0) {
                    $pdf->SetTextColor($eftDifference > 0 ? 0 : 255, 0, 0);
                }
                $pdf->Cell(50, 10, 'N$' . number_format(abs($eftDifference), 2), 0, 1, 'R');
                $pdf->SetTextColor(0, 0, 0);
            }
        }

        $netAmount = $totalIncome - $totalExpense;
        $pdf->Ln(10);
    } catch (Exception $e) {
        error_log('cash-pdf.php: ' . $e->getMessage());
        $pdf->Ln(10);
        $pdf->SetFont('Arial', '', 12);
        $pdf->Cell(0, 10, 'Error loading data', 0, 1, 'C');
    }
    
    $reportDate = trim((string) ($_POST['date'] ?? date('Y-m-d')));
    $filename = 'Cashup_Report_' . preg_replace('/[^0-9A-Za-z_\-]/', '_', $reportDate) . '.pdf';
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $pdf->Output('D', $filename);
    exit;
} else {
    // Return error if not a cashup request
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'Invalid request']);
}
?>