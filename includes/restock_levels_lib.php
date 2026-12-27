<?php

declare(strict_types=1);

/**
 * @return array<int, array{units_sold: float, daily_avg: float}>
 */
function restockFetchSalesStats(PDO $db, int $analysisDays): array
{
    $analysisDays = max(1, min(365, $analysisDays));
    $since = (new DateTimeImmutable('now'))
        ->modify('-' . $analysisDays . ' days')
        ->format('Y-m-d H:i:s');

    $stmt = $db->prepare("
        SELECT
            p.id,
            COALESCE(s.units_sold, 0) AS units_sold
        FROM products p
        LEFT JOIN (
            SELECT LOWER(TRIM(oi.product_name)) AS pn, SUM(oi.quantity) AS units_sold
            FROM order_items oi
            INNER JOIN orders o ON o.id = oi.order_id
            WHERE o.created_at >= ?
            GROUP BY LOWER(TRIM(oi.product_name))
        ) s ON s.pn = LOWER(TRIM(p.name))
    ");
    $stmt->execute([$since]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int) $row['id'];
        $units = (float) $row['units_sold'];
        $out[$id] = [
            'units_sold' => $units,
            'daily_avg' => $units / $analysisDays,
        ];
    }
    return $out;
}

/**
 * @param array<string, mixed> $opts
 * @return array{suggested: int, reason: string, daily_avg: float}
 */
function restockSmartLevelForProduct(
    array $product,
    ?array $salesStat,
    ?float $categoryDailyMedian,
    array $opts
): array {
    $minLevel = max(0, (int) ($opts['min_level'] ?? 1));
    $leadTime = max(1, (int) ($opts['lead_time_days'] ?? 7));
    $safety = max(1.0, (float) ($opts['safety_factor'] ?? 1.5));
    $maxLevel = (int) ($opts['max_level'] ?? 0);
    $noSales = (string) ($opts['no_sales_strategy'] ?? 'buffer_on_hand');
    $bufferPct = max(0.0, min(1.0, (float) ($opts['buffer_on_hand_pct'] ?? 0.15)));

    $dailyAvg = $salesStat ? (float) $salesStat['daily_avg'] : 0.0;
    $qty = max(0, (int) ($product['quantity'] ?? 0));
    $current = max(0, (int) ($product['restock_level'] ?? 0));

    if ($dailyAvg > 0.0001) {
        $suggested = (int) ceil($dailyAvg * $leadTime * $safety);
        $reason = sprintf(
            'Sales pace: %.2f units/day × %d lead days × %.1f safety',
            $dailyAvg,
            $leadTime,
            $safety
        );
    } else {
        if ($noSales === 'category_median' && $categoryDailyMedian !== null && $categoryDailyMedian > 0) {
            $suggested = (int) ceil($categoryDailyMedian * $leadTime * $safety);
            $reason = 'No recent sales — used category median demand';
            $dailyAvg = $categoryDailyMedian;
        } elseif ($noSales === 'keep_current') {
            $suggested = $current > 0 ? $current : $minLevel;
            $reason = 'No recent sales — kept current restock level';
        } else {
            $suggested = (int) max($minLevel, ceil($qty * $bufferPct));
            if ($suggested < $minLevel) {
                $suggested = $minLevel;
            }
            $reason = sprintf('No recent sales — %.0f%% of on-hand qty (%d)', $bufferPct * 100, $qty);
        }
    }

    if ($suggested < $minLevel) {
        $suggested = $minLevel;
    }
    if ($maxLevel > 0 && $suggested > $maxLevel) {
        $suggested = $maxLevel;
        $reason .= ' (capped at max)';
    }

    return [
        'suggested' => $suggested,
        'reason' => $reason,
        'daily_avg' => $dailyAvg,
    ];
}

/**
 * @return list<array{category: string, product_count: int, low_count: int, zero_restock_count: int}>
 */
function restockListCategorySummaries(PDO $db): array
{
    $stmt = $db->query("
        SELECT
            COALESCE(NULLIF(TRIM(category), ''), 'Uncategorized') AS category,
            COUNT(*) AS product_count,
            SUM(CASE WHEN quantity <= COALESCE(restock_level, 0) AND COALESCE(restock_level, 0) > 0 THEN 1 ELSE 0 END) AS low_count,
            SUM(CASE WHEN COALESCE(restock_level, 0) = 0 THEN 1 ELSE 0 END) AS zero_restock_count
        FROM products
        GROUP BY COALESCE(NULLIF(TRIM(category), ''), 'Uncategorized')
        ORDER BY category COLLATE NOCASE
    ");
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $rows[] = [
            'category' => (string) $row['category'],
            'product_count' => (int) $row['product_count'],
            'low_count' => (int) $row['low_count'],
            'zero_restock_count' => (int) $row['zero_restock_count'],
        ];
    }
    return $rows;
}

/**
 * @return list<array<string, mixed>>
 */
function restockListProducts(PDO $db, ?string $category, string $search = ''): array
{
    $sql = "
        SELECT id, name, quantity, restock_level, category, price
        FROM products
        WHERE 1=1
    ";
    $params = [];
    if ($category !== null && $category !== '') {
        if (strcasecmp($category, 'Uncategorized') === 0) {
            $sql .= " AND (category IS NULL OR TRIM(category) = '')";
        } else {
            $sql .= ' AND LOWER(TRIM(category)) = LOWER(?)';
            $params[] = $category;
        }
    }
    $search = trim($search);
    if ($search !== '') {
        $sql .= ' AND name LIKE ? COLLATE NOCASE';
        $params[] = '%' . $search . '%';
    }
    $sql .= ' ORDER BY name COLLATE NOCASE';
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function restockSaveLevels(PDO $db, array $idToLevel): int
{
    if ($idToLevel === []) {
        return 0;
    }
    $stmt = $db->prepare('UPDATE products SET restock_level = ?, updated_at = ? WHERE id = ?');
    $now = date('Y-m-d H:i:s');
    $count = 0;
    foreach ($idToLevel as $id => $level) {
        $id = (int) $id;
        if ($id <= 0) {
            continue;
        }
        $level = max(0, (int) $level);
        $stmt->execute([$level, $now, $id]);
        $count += $stmt->rowCount();
    }
    return $count;
}

/**
 * @param list<int> $productIds
 */
function restockBulkAdjust(PDO $db, array $productIds, string $operation, $value): int
{
    $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
    if ($productIds === []) {
        return 0;
    }
    $operation = strtolower(trim($operation));
    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $sel = $db->prepare("SELECT id, restock_level FROM products WHERE id IN ($placeholders)");
    $sel->execute($productIds);
    $updates = [];
    $numeric = is_numeric($value) ? (float) $value : 0.0;
    foreach ($sel->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int) $row['id'];
        $current = max(0, (int) ($row['restock_level'] ?? 0));
        switch ($operation) {
            case 'set':
                $new = (int) round($numeric);
                break;
            case 'add':
                $new = $current + (int) round($numeric);
                break;
            case 'subtract':
                $new = $current - (int) round($numeric);
                break;
            case 'multiply':
                $new = (int) round($current * max(0, $numeric));
                break;
            default:
                throw new InvalidArgumentException('Unknown bulk operation.');
        }
        $updates[$id] = max(0, $new);
    }
    return restockSaveLevels($db, $updates);
}

/**
 * @param list<int> $productIds empty = all products
 * @param array<string, mixed> $opts
 * @return array{updated: int, preview: list<array<string, mixed>>}
 */
function restockApplySmartGenerate(PDO $db, array $productIds, array $opts, bool $previewOnly = false): array
{
    $analysisDays = max(1, min(365, (int) ($opts['analysis_days'] ?? 30)));
    $sales = restockFetchSalesStats($db, $analysisDays);

    if ($productIds === []) {
        $products = restockListProducts($db, null, '');
    } else {
        $placeholders = implode(',', array_fill(0, count($productIds), '?'));
        $stmt = $db->prepare("SELECT id, name, quantity, restock_level, category, price FROM products WHERE id IN ($placeholders) ORDER BY name");
        $stmt->execute(array_values(array_map('intval', $productIds)));
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    $categoryMedians = [];
    $byCat = [];
    foreach ($products as $p) {
        $cat = trim((string) ($p['category'] ?? ''));
        if ($cat === '') {
            $cat = 'Uncategorized';
        }
        $id = (int) $p['id'];
        $avg = $sales[$id]['daily_avg'] ?? 0.0;
        if ($avg > 0) {
            $byCat[$cat][] = $avg;
        }
    }
    foreach ($byCat as $cat => $avgs) {
        sort($avgs);
        $n = count($avgs);
        $categoryMedians[$cat] = $n % 2 === 1
            ? $avgs[(int) floor($n / 2)]
            : ($avgs[$n / 2 - 1] + $avgs[$n / 2]) / 2;
    }

    $preview = [];
    $updates = [];
    foreach ($products as $p) {
        $id = (int) $p['id'];
        $cat = trim((string) ($p['category'] ?? ''));
        if ($cat === '') {
            $cat = 'Uncategorized';
        }
        $smart = restockSmartLevelForProduct(
            $p,
            $sales[$id] ?? null,
            $categoryMedians[$cat] ?? null,
            $opts
        );
        $preview[] = [
            'id' => $id,
            'name' => $p['name'],
            'current' => (int) ($p['restock_level'] ?? 0),
            'suggested' => $smart['suggested'],
            'daily_avg' => round($smart['daily_avg'], 3),
            'reason' => $smart['reason'],
        ];
        $updates[$id] = $smart['suggested'];
    }

    $updated = 0;
    if (!$previewOnly && $updates !== []) {
        $updated = restockSaveLevels($db, $updates);
    }

    return ['updated' => $updated, 'preview' => $preview];
}