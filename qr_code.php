<?php

declare(strict_types=1);

/**
 * Offline QR code image (replaces api.qrserver.com on login).
 */
$data = isset($_GET['data']) ? trim((string) $_GET['data']) : '';
$size = isset($_GET['size']) ? (int) $_GET['size'] : 120;
if ($data === '' || strlen($data) > 2048) {
    http_response_code(400);
    exit;
}
$size = max(80, min(512, $size));

require_once __DIR__ . '/vendor/tecnickcom/tcpdf/tcpdf_barcodes_2d.php';

try {
    $qr = new TCPDF2DBarcode($data, 'QRCODE,L');
    $module = max(2, (int) round($size / 25));
    $png = $qr->getBarcodePngData($module, $module, [0, 0, 0]);
} catch (Throwable $e) {
    http_response_code(500);
    exit;
}
if ($png === false || $png === '') {
    http_response_code(500);
    exit;
}

header('Content-Type: image/png');
header('Cache-Control: public, max-age=3600');
echo $png;