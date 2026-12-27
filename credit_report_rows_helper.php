<?php
/**
 * Daily report rows that represent a credit account (sale, cash payment, or EFT payment on account).
 */

require_once __DIR__ . '/ensure_eft_payments_source_schema.php';

function reportsIsCreditAccountReportRow(array $row): bool
{
    $saleType = strtolower(trim((string) ($row['sale_type'] ?? '')));
    $paymentStatus = strtolower(trim((string) ($row['payment_status'] ?? '')));

    if ($saleType === 'credit') {
        return true;
    }
    if ($saleType === 'paid' && $paymentStatus === 'paid') {
        return true;
    }
    if ($saleType === 'eft' && $paymentStatus === 'eft') {
        return true;
    }

    return false;
}

/**
 * Whether the daily report row should offer edit-credit (opens underlying credit_sales record).
 */
function reportsCanEditCreditSaleRow(array $row): bool
{
    if (!empty($row['is_invoice_payment']) || !empty($row['laybye_id'])) {
        return false;
    }
    if (!reportsIsCreditAccountReportRow($row)) {
        return false;
    }

    return (int) ($row['id'] ?? 0) > 0;
}

/**
 * Daily report rows for credit sales — splits mixed payments into cash + EFT lines.
 */
function fetchCreditSaleReportRows(
    PDO $db,
    string $bdWhereCsCreated,
    string $bdWherePayment,
    string $bdWhereEftPayment,
    string $selectedDate,
    string $nextDay
): array {
    ensureEftPaymentsSourceSchema($db);
    $creditEftOnly = sqlEftPaymentIsCredit('ep');
    $creditEftOnlyPe = sqlEftPaymentIsCredit('pe');

    $sql = "
        WITH credit_products AS (
            SELECT sale_id, GROUP_CONCAT(product_name || ' (x' || quantity || ')', ', ') AS products
            FROM credit_sale_items
            GROUP BY sale_id
        ),
        payment_eft AS (
            SELECT order_id, payment_date, SUM(amount) AS eft_amount
            FROM eft_payments pe
            WHERE {$creditEftOnlyPe}
            GROUP BY order_id, payment_date
        )
        SELECT
            cs.id,
            cs.total_amount AS total,
            0 AS tips,
            cs.created_at,
            cp.products,
            'credit' AS sale_type,
            cs.payment_status,
            NULL AS credit_payment_id,
            NULL AS credit_eft_payment_id,
            NULL AS provider_name,
            cr.name AS creditor_name,
            NULL AS payment_date,
            cs.paid_amount,
            cs.cashier_id,
            NULL AS tab_name,
            NULL AS tab_cashier_id,
            NULL AS laybye_id,
            NULL AS laybye_reference,
            NULL AS laybye_payment_kind,
            NULL AS laybye_creditor_name,
            cs.terminal_name,
            cs.terminal_mac
        FROM credit_sales cs
        JOIN credit_products cp ON cp.sale_id = cs.id
        LEFT JOIN creditors cr ON cr.id = cs.creditor_id
        WHERE ({$bdWhereCsCreated}) AND cs.payment_status IN ('unpaid', 'partial')
        GROUP BY cs.id

        UNION ALL

        SELECT
            cs.id,
            (p.amount - COALESCE(pe.eft_amount, 0)) AS total,
            0 AS tips,
            p.payment_date AS created_at,
            cp.products,
            'paid' AS sale_type,
            'paid' AS payment_status,
            p.id AS credit_payment_id,
            NULL AS credit_eft_payment_id,
            NULL AS provider_name,
            cr.name AS creditor_name,
            p.payment_date,
            p.amount AS paid_amount,
            COALESCE(p.cashier_id, cs.cashier_id) AS cashier_id,
            NULL AS tab_name,
            NULL AS tab_cashier_id,
            NULL AS laybye_id,
            NULL AS laybye_reference,
            NULL AS laybye_payment_kind,
            NULL AS laybye_creditor_name,
            cs.terminal_name,
            cs.terminal_mac
        FROM payments p
        JOIN credit_sales cs ON cs.id = p.sale_id
        JOIN credit_products cp ON cp.sale_id = cs.id
        LEFT JOIN creditors cr ON cr.id = cs.creditor_id
        LEFT JOIN payment_eft pe ON pe.order_id = cs.id AND pe.payment_date = p.payment_date
        WHERE ({$bdWherePayment}) AND (p.amount - COALESCE(pe.eft_amount, 0)) > 0.009

        UNION ALL

        SELECT
            cs.id,
            ep.amount AS total,
            0 AS tips,
            ep.payment_date AS created_at,
            cp.products,
            'eft' AS sale_type,
            'eft' AS payment_status,
            NULL AS credit_payment_id,
            ep.id AS credit_eft_payment_id,
            ep.wallet_provider AS provider_name,
            cr.name AS creditor_name,
            ep.payment_date,
            ep.amount AS paid_amount,
            COALESCE(ep.cashier_id, cs.cashier_id) AS cashier_id,
            NULL AS tab_name,
            NULL AS tab_cashier_id,
            NULL AS laybye_id,
            NULL AS laybye_reference,
            NULL AS laybye_payment_kind,
            NULL AS laybye_creditor_name,
            cs.terminal_name,
            cs.terminal_mac
        FROM eft_payments ep
        JOIN credit_sales cs ON cs.id = ep.order_id
        JOIN credit_products cp ON cp.sale_id = cs.id
        LEFT JOIN creditors cr ON cr.id = cs.creditor_id
        WHERE ({$bdWhereEftPayment}) AND {$creditEftOnly}
    ";

    $stmt = $db->prepare($sql);
    $stmt->bindParam(':selectedDate', $selectedDate);
    $stmt->bindParam(':nextDay', $nextDay);
    $stmt->execute();

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}
