<?php
declare(strict_types=1);

/** @return array<string, mixed> */
function reportRequestInputBag(): array
{
  /** @var array<string, mixed> $post */
    $post = $_POST;
  /** @var array<string, mixed> $get */
    $get = $_GET;

    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $post !== []) {
        return $post;
    }

    return $get;
}

function reportRequestString(string $key, string $default = ''): string
{
    foreach ([$_POST, $_GET] as $bag) {
        if (!isset($bag[$key]) || is_array($bag[$key])) {
            continue;
        }
        $value = trim((string) $bag[$key]);
        if ($value !== '') {
            return $value;
        }
    }

    return $default;
}