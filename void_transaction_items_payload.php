<?php
/**
 * Decode void_transactions.items JSON (shared by void_transaction_helper and tab snapshot backfill).
 *
 * @return array{lines: list<array<string, mixed>>, order_ids: list<int>}
 */
if (!function_exists('void_transaction_decode_items_payload')) {
function void_transaction_decode_items_payload(?string $itemsField): array
{
    $empty = ['lines' => [], 'order_ids' => []];
    if ($itemsField === null || trim($itemsField) === '') {
        return $empty;
    }
    $decoded = json_decode($itemsField, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return $empty;
    }
    if (isset($decoded['lines']) && is_array($decoded['lines'])) {
        $orderIds = [];
        if (!empty($decoded['order_ids']) && is_array($decoded['order_ids'])) {
            foreach ($decoded['order_ids'] as $oid) {
                $oid = (int) $oid;
                if ($oid > 0) {
                    $orderIds[] = $oid;
                }
            }
        }

        return ['lines' => $decoded['lines'], 'order_ids' => array_values(array_unique($orderIds))];
    }
    if (isset($decoded['name']) || isset($decoded['product_name'])) {
        $decoded = [$decoded];
    }

    return ['lines' => $decoded, 'order_ids' => []];
}
}
