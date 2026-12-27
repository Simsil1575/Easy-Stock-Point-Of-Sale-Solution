<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/barcode_labels_lib.php';
require_once __DIR__ . '/../includes/barcode_labels_pdf_lib.php';

$pdf = blCreateBarcodePdf();

try {
    $pdo = blGetDb();
    $stmt = $pdo->query("SELECT name, barcode, price FROM products WHERE barcode IS NOT NULL AND TRIM(barcode) != '' ORDER BY name COLLATE NOCASE");
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    die('Error: ' . $e->getMessage());
}

$itemWidth = 90.0;
$itemHeight = 40.0;
$margin = 10.0;
$padding = 6.0;
$currentX = $margin;
$currentY = 40.0;

foreach ($products as $product) {
    if ($currentY + $itemHeight > $pdf->getPageHeight() - $margin) {
        $pdf->AddPage();
        $currentY = 40.0;
        $currentX = $margin;
    }
    if ($currentX + $itemWidth > $pdf->getPageWidth() - $margin) {
        $currentX = $margin;
        $currentY += $itemHeight + $margin;
        if ($currentY + $itemHeight > $pdf->getPageHeight() - $margin) {
            $pdf->AddPage();
            $currentY = 40.0;
        }
    }

    // Draw border around the label
    $pdf->Rect($currentX, $currentY, $itemWidth, $itemHeight, 'D');
    
    $contentY = $currentY + $padding;
    $contentX = $currentX + $padding;
    $contentWidth = $itemWidth - (2 * $padding);

    // Price on LEFT, barcode on RIGHT
    $barcodeValue = blSanitizeBarcodeValue((string) $product['barcode']);
    $barcodeHeight = 20;
    
    // Price on the LEFT (30% of width)
    $pdf->setFont('helvetica', 'B', 15);
    $priceWidth = $contentWidth * 0.30;
    $priceY = $contentY + ($barcodeHeight / 2) - 3; // Vertically center with barcode
    $pdf->setXY($contentX, $priceY);
    $pdf->Cell($priceWidth, 7, 'N$ ' . number_format((float) $product['price'], 2), 0, 0, 'L');
    
    // Barcode on the RIGHT (58% of width with extra margins to avoid border)
    $barcodeWidth = $contentWidth * 0.58;
    $barcodeX = $contentX + $priceWidth + 2;
    
    if (!blWriteCode128Barcode($pdf, $barcodeValue, $barcodeX, $contentY, $barcodeWidth, $barcodeHeight)) {
        $pdf->setFont('helvetica', '', 7);
        $pdf->setXY($barcodeX, $contentY);
        $pdf->Cell($barcodeWidth, 4, 'Barcode error: ' . $barcodeValue, 0, 0, 'C');
    }
    
    $contentY += $barcodeHeight + 2;
    
    // Name below price and barcode (reduce font size if too long)
    $productName = (string) $product['name'];
    $nameLength = strlen($productName);
    
    // Dynamically adjust font size based on name length
    if ($nameLength > 35) {
        $fontSize = 7;
    } elseif ($nameLength > 28) {
        $fontSize = 9;
    } else {
        $fontSize = 10;
    }
    
    $pdf->setFont('helvetica', 'B', $fontSize);
    $pdf->setXY($contentX, $contentY);
    $pdf->Cell($contentWidth, 5, $productName, 0, 0, 'L');

    $currentX += $itemWidth + $margin;
}

$pdf->Output('product_barcodes.pdf', 'D');
