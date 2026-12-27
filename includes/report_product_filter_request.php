<?php
declare(strict_types=1);

require_once __DIR__ . '/report_request_input.php';

/** @return list<string> */
function reportProductFiltersFromRequest(): array
{
    foreach ([$_POST, $_GET] as $bag) {
        if (!isset($bag['products'])) {
            continue;
        }
        $raw = $bag['products'];
        if (!is_array($raw)) {
            $raw = [$raw];
        }
        $names = [];
        foreach ($raw as $value) {
            $name = trim((string) $value);
            if ($name !== '') {
                $names[] = $name;
            }
        }
        if ($names !== []) {
            return array_values(array_unique($names));
        }
    }

    foreach ([$_POST, $_GET] as $bag) {
        $single = trim((string) ($bag['product'] ?? ''));
        if ($single !== '') {
            return [$single];
        }
    }

    return [];
}

function reportProductFilterSummaryLabel(array $filters): string
{
    return implode(', ', $filters);
}