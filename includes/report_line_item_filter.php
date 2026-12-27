<?php
declare(strict_types=1);

/** @param list<string>|string $product */
function reportLineItemFilterActive(string $category, array|string $product): bool
{
    $hasProduct = is_array($product) ? $product !== [] : ($product !== '' && $product !== null);

    return ($category !== '' && $category !== null) || $hasProduct;
}

/** @param array{product_name?: string, category?: string} $row @param list<string>|string $product */
function reportLineItemMatches(array $row, string $category, array|string $product): bool
{
    $name = (string) ($row['product_name'] ?? '');
    $cat = (string) ($row['category'] ?? '');
    if (is_array($product)) {
        if ($product !== [] && !in_array($name, $product, true)) {
            return false;
        }
    } elseif ($product !== '' && $name !== $product) {
        return false;
    }
    if ($category !== '' && $cat !== $category) {
        return false;
    }
    return true;
}

/** @return list<string> */
function reportNormalizeProductFilterNames(array|string $product): array
{
    if (is_array($product)) {
        return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $product)));
    }
    if ($product === '' || $product === null) {
        return [];
    }

    return [trim((string) $product)];
}

/** @param list<string> $names */
function reportProductFilterLoadTempTable(PDO $db, array $names): void
{
    static $loadedKey = null;
    $key = md5(implode("\0", $names));
    if ($loadedKey === $key) {
        return;
    }

    $db->exec('CREATE TEMP TABLE IF NOT EXISTS report_product_name_filter (name TEXT PRIMARY KEY)');
    $db->exec('DELETE FROM report_product_name_filter');
    $ins = $db->prepare('INSERT OR IGNORE INTO report_product_name_filter (name) VALUES (?)');
    $db->beginTransaction();
    try {
        foreach ($names as $name) {
            $ins->execute([$name]);
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
    $loadedKey = $key;
}

/**
 * If every product in scope is selected, treat as “all products” (no name filter).
 *
 * @param list<string> $filters
 * @return list<string>
 */
function reportCollapseProductFiltersIfAllSelected(PDO $db, array $filters, string $category, string $productWhereSql): array
{
    if ($filters === []) {
        return [];
    }

    $sql = "SELECT name FROM products WHERE {$productWhereSql}";
    if ($category !== '') {
        $sql .= ' AND category = ' . $db->quote($category);
    }
    $allNames = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
    if ($allNames === []) {
        return $filters;
    }

    $selected = array_flip($filters);
    foreach ($allNames as $name) {
        if (!isset($selected[(string) $name])) {
            return $filters;
        }
    }

    return [];
}

/** @param list<string>|string $product */
function reportProductNameSqlCondition(PDO $db, array|string $product, string $column): string
{
    $names = reportNormalizeProductFilterNames($product);
    if ($names === []) {
        return '';
    }
    if (count($names) === 1) {
        return ' AND ' . $column . ' = ' . $db->quote($names[0]);
    }

    $useTempTable = count($names) > 40;
    if ($useTempTable) {
        reportProductFilterLoadTempTable($db, $names);

        return ' AND ' . $column . ' IN (SELECT name FROM report_product_name_filter)';
    }

    $quoted = array_map(static fn ($n) => $db->quote($n), $names);

    return ' AND ' . $column . ' IN (' . implode(', ', $quoted) . ')';
}
