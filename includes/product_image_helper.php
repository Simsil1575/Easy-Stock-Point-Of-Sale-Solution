<?php

function isDefaultProductImage(?string $imageUrl): bool
{
    if ($imageUrl === null || $imageUrl === '') {
        return true;
    }

    return $imageUrl === 'default.png'
        || strpos($imageUrl, 'default.png') !== false;
}

function productImageDisplayPath(?string $imageUrl, string $basePath = '../'): string
{
    if (isDefaultProductImage($imageUrl)) {
        return $basePath . 'props/default.png';
    }

    $imageUrl = trim((string) $imageUrl);
    if (strpos($imageUrl, '../') === 0) {
        return $imageUrl;
    }
    if (strpos($imageUrl, 'props/') === 0) {
        return $basePath . $imageUrl;
    }

    return $basePath . 'products/' . basename($imageUrl);
}

function productImageHasCustomFile(?string $imageUrl): bool
{
    return !isDefaultProductImage($imageUrl);
}

/** @var array<string, true>|null */
$GLOBALS['_product_image_existing_basenames'] = null;

/** One scandir per request instead of is_file() per product card. */
function productImageWarmFilenameCache(): void
{
    if ($GLOBALS['_product_image_existing_basenames'] !== null) {
        return;
    }

    $GLOBALS['_product_image_existing_basenames'] = [];
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'products';
    if (!is_dir($dir)) {
        return;
    }

    $entries = scandir($dir);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $GLOBALS['_product_image_existing_basenames'][strtolower($entry)] = true;
    }
}

/**
 * Relative path under htdocs when the image file exists; null = show placeholder (no HTTP request).
 */
function productImageRelativePathIfExists(?string $imageUrl): ?string
{
    if (isDefaultProductImage($imageUrl)) {
        return null;
    }

    productImageWarmFilenameCache();
    $basename = basename(trim((string) $imageUrl));
    if ($basename === '' || !isset($GLOBALS['_product_image_existing_basenames'][strtolower($basename)])) {
        return null;
    }

    return 'products/' . $basename;
}

function productImageWebSrc(?string $imageUrl, string $basePath = ''): ?string
{
    $relative = productImageRelativePathIfExists($imageUrl);
    if ($relative === null) {
        return null;
    }

    return $basePath . $relative;
}
