<?php

declare(strict_types=1);

session_start();
date_default_timezone_set('Africa/Harare');

if (!isset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'])) {
    header('Location: index.php');
    exit;
}

require_once __DIR__ . '/includes/barcode_labels_lib.php';
require_once __DIR__ . '/includes/barcode_labels_pdf_lib.php';

blRequireAdminOrManager();

$db = blGetDb();
$ids = $_GET['ids'] ?? [];
if (!is_array($ids)) {
    $ids = explode(',', (string) $ids);
}
$ids = array_values(array_filter(array_map('intval', $ids), fn($id) => $id > 0));

if ($ids === []) {
    die('No products selected.');
}

$products = blGetProductsByIds($db, $ids);
$settings = blGetSettings($db);
$printOptions = blMergePrintOptions($settings, $_GET);
$labelOpts = blNormalizeLabelOptions($printOptions);
$products = array_values(array_filter($products, fn($p) => blProductPrintable($p, $printOptions)));

if ($products === []) {
    die('No printable labels for the selected products and fields.');
}

$showName = $labelOpts['show_name'];
$showBarcode = $labelOpts['show_barcode'];
$showPrice = $labelOpts['show_price'];

$pdf = blCreateBarcodePdf();

$itemWidth = 90.0;
$itemHeight = 33.0;
$margin = 10.0;
$padding = 5.0;
$currentX = $margin;
$currentY = 36.0;

foreach ($products as $product) {
    if ($currentY + $itemHeight > $pdf->getPageHeight() - $margin) {
        $pdf->AddPage();
        $currentY = 36.0;
        $currentX = $margin;
    }
    if ($currentX + $itemWidth > $pdf->getPageWidth() - $margin) {
        $currentX = $margin;
        $currentY += $itemHeight + $margin;
        if ($currentY + $itemHeight > $pdf->getPageHeight() - $margin) {
            $pdf->AddPage();
            $currentY = 36.0;
        }
    }

    // Draw border around the label
    $pdf->Rect($currentX, $currentY, $itemWidth, $itemHeight, 'D');
    
    $contentY = $currentY + $padding;
    $contentX = $currentX + $padding;
    $contentWidth = $itemWidth - (2 * $padding);

    // Render price and barcode on the same row
    $barcodeRowY = $contentY;
    
    if ($showBarcode && trim((string) $product['barcode']) !== '') {
        $barcodeValue = blSanitizeBarcodeValue((string) $product['barcode']);
        $barcodeHeight = 20;
        
        // Price on the LEFT (30%)
        if ($showPrice) {
            $pdf->setFont('times', 'B', 15);
            $priceWidth = $contentWidth * 0.30;
            $priceY = $barcodeRowY + ($barcodeHeight / 2) - 3;
            $pdf->setXY($contentX, $priceY);
            $pdf->Cell($priceWidth, 7, 'N$ ' . number_format((float) $product['price'], 2), 0, 0, 'L');
            
            // Barcode on the RIGHT (60% with margins to avoid border)
            $barcodeWidth = $contentWidth * 0.58;
            $barcodeX = $contentX + $priceWidth + 2;
        } else {
            // No price, barcode takes 90% of width (leave 5% margin on each side)
            $barcodeWidth = $contentWidth * 0.90;
            $barcodeX = $contentX + ($contentWidth * 0.05);
        }
        
        if (!blWriteCode128Barcode($pdf, $barcodeValue, $barcodeX, $barcodeRowY, $barcodeWidth, $barcodeHeight)) {
            $pdf->setFont('times', '', 7);
            $pdf->setXY($barcodeX, $barcodeRowY);
            $pdf->Cell($barcodeWidth, 4, 'Barcode error: ' . $barcodeValue, 0, 0, 'C');
        }
        
        $contentY += $barcodeHeight + 2;
    } elseif ($showPrice) {
        // Only price (no barcode)
        $pdf->setFont('times', 'B', 15);
        $pdf->setXY($contentX, $contentY);
        $pdf->Cell($contentWidth, 7, 'N$ ' . number_format((float) $product['price'], 2), 0, 0, 'C');
        $contentY += 9;
    }

    // Render name below price/barcode (reduce font size if too long)
    if ($showName) {
        $productName = (string) $product['name'];
        $nameLength = strlen($productName);
        
        // Dynamically adjust font size based on name length
        if ($nameLength > 35) {
            $fontSize = 8;
        } elseif ($nameLength > 28) {
            $fontSize = 10;
        } else {
            $fontSize = 12;
        }
        
        $pdf->setFont('times', 'B', $fontSize);
        $pdf->setXY($contentX, $contentY);
        $pdf->Cell($contentWidth, 7, $productName, 0, 0, 'L');
    }

    $currentX += $itemWidth + $margin;
}

$pdf->Output('product_barcodes.pdf', 'D');
