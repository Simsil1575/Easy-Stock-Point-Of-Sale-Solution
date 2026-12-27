<?php

declare(strict_types=1);

/**
 * Offline Code 128 barcode preview image (replaces barcode.tec-it.com).
 */
$data = isset($_GET['data']) ? trim((string) $_GET['data']) : '';
if ($data === '' || strlen($data) > 128) {
    http_response_code(400);
    exit;
}

require_once __DIR__ . '/vendor/tecnickcom/tcpdf/tcpdf_barcodes_1d.php';

try {
    $barcode = new TCPDFBarcode($data, 'C128');
    $png = $barcode->getBarcodePngData(2, 60, [0, 0, 0]);
} catch (Throwable $e) {
    http_response_code(500);
    exit;
}
if ($png === false || $png === '') {
    http_response_code(500);
    exit;
}

header('Content-Type: image/png');
header('Cache-Control: public, max-age=86400');
echo $png;