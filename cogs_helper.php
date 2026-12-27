<?php
/**
 * Cost of goods sold — use cost captured on the sale line when available,
 * otherwise fall back to the product catalog buying_price (never treat missing as zero).
 */
declare(strict_types=1);

function cogsLineUnitCostSql(string $itemAlias): string
{
    return "COALESCE(NULLIF({$itemAlias}.buying_price, 0), p.buying_price, 0)";
}

function sumCostOfGoodsSoldForWhere(PDO $db, string $orderWhereClause, string $creditWhereClause): float
{
    $unitCostOi = cogsLineUnitCostSql('oi');
    $unitCostCsi = cogsLineUnitCostSql('csi');

    $stmt = $db->prepare("
        SELECT
            (SELECT COALESCE(SUM(oi.quantity * {$unitCostOi}), 0)
             FROM order_items oi
             JOIN orders o ON oi.order_id = o.id
             LEFT JOIN products p ON oi.product_name = p.name
             WHERE ($orderWhereClause))
            +
            (SELECT COALESCE(SUM(csi.quantity * {$unitCostCsi}), 0)
             FROM credit_sale_items csi
             JOIN credit_sales cs ON csi.sale_id = cs.id
             LEFT JOIN products p ON csi.product_name = p.name
             WHERE ($creditWhereClause))
    ");
    $stmt->execute();

    return (float) $stmt->fetchColumn();
}

/** Net profit (financial accounting): gross profit minus cash outflows; excludes cash-in such as opening balance. */
function calculateNetProfitFromStatement(float $grossProfit, float $totalCashOut): float
{
    return $grossProfit - $totalCashOut;
}
