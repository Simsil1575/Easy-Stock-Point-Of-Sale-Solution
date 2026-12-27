<?php
declare(strict_types=1);

$cashupPdfEndpoint = 'cash-pdf.php';
if (!empty($_SERVER['SCRIPT_NAME'])) {
    $cashupPdfEndpoint = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/cash-pdf.php';
}
// Raw JS only — included inside an existing <script> block (no <script> tags here).
?>
window.CASHUP_PDF_URL = <?= json_encode($cashupPdfEndpoint, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

/**
 * Download cashier cash-up PDF without pop-up blockers (async-safe).
 */
window.downloadCashupPdfFile = async function downloadCashupPdfFile(pdfData) {
    const body = new URLSearchParams();
    Object.entries(pdfData || {}).forEach(([key, value]) => {
        if (value === undefined || value === null) {
            return;
        }
        body.append(key, String(value));
    });

    const pdfUrl = window.CASHUP_PDF_URL || 'cash-pdf.php';
    const response = await fetch(pdfUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
        body: body.toString(),
        credentials: 'same-origin',
    });

    let buffer = await response.arrayBuffer();
    let bytes = new Uint8Array(buffer);

    // Tolerate stray text (e.g. PHP startup warnings) printed before the %PDF header.
    let pdfStart = -1;
    const scanLimit = Math.min(bytes.length - 4, 4096);
    for (let i = 0; i <= scanLimit; i++) {
        if (bytes[i] === 0x25 && bytes[i + 1] === 0x50 && bytes[i + 2] === 0x44 && bytes[i + 3] === 0x46) {
            pdfStart = i;
            break;
        }
    }

    if (!response.ok || pdfStart < 0) {
        const snippet = new TextDecoder().decode(bytes.slice(0, 400)).trim();
        throw new Error(snippet || ('Cash-up PDF failed (HTTP ' + response.status + ')'));
    }
    if (pdfStart > 0) {
        buffer = buffer.slice(pdfStart);
    }

    const blob = new Blob([buffer], { type: 'application/pdf' });
    const reportDate = (pdfData && pdfData.date) ? String(pdfData.date) : 'cashup';
    const filename = 'Cashup_Report_' + reportDate + '.pdf';
    const objectUrl = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = objectUrl;
    link.download = filename;
    link.style.display = 'none';
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 120000);

    return filename;
};

/** Fallback when programmatic download is blocked (some WebViews). */
window.submitCashupPdfViaHiddenFrame = function submitCashupPdfViaHiddenFrame(pdfData) {
    let frame = document.getElementById('cashupPdfDownloadFrame');
    if (!frame) {
        frame = document.createElement('iframe');
        frame.id = 'cashupPdfDownloadFrame';
        frame.name = 'cashupPdfDownloadFrame';
        frame.setAttribute('aria-hidden', 'true');
        frame.style.cssText = 'position:absolute;width:0;height:0;border:0;opacity:0;pointer-events:none';
        document.body.appendChild(frame);
    }
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = window.CASHUP_PDF_URL || 'cash-pdf.php';
    form.target = 'cashupPdfDownloadFrame';
    Object.entries(pdfData || {}).forEach(([key, value]) => {
        if (value === undefined || value === null) {
            return;
        }
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = key;
        input.value = String(value);
        form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
};

/**
 * Success modal: Download PDF button + OK (logout only after OK). Re-opens after download attempts.
 */
window.showCashupCompleteWithPdfModal = async function showCashupCompleteWithPdfModal(opts) {
    const pdfData = opts && opts.pdfData;
    const logoutUrl = (opts && opts.logoutUrl) || 'logout.php';
    const title = (opts && opts.title) || 'Z-Report Generated!';
    const summaryHtml = (opts && opts.summaryHtml) || '';
    const footerHint = (opts && opts.footerHint)
        || 'Download your cash-up PDF, then click OK to finish and log out.';

    const showMain = async () => Swal.fire({
        icon: 'success',
        title: title,
        html: summaryHtml + '<p class="mt-4 text-sm text-gray-600">' + footerHint + '</p>',
        showDenyButton: true,
        showConfirmButton: true,
        denyButtonText: 'Download PDF',
        confirmButtonText: 'OK',
        allowOutsideClick: false,
        allowEscapeKey: false,
        reverseButtons: true,
        focusDeny: true,
    });

    for (;;) {
        const result = await showMain();
        if (result.isConfirmed) {
            window.location.href = logoutUrl;
            return;
        }
        if (!result.isDenied || !pdfData) {
            continue;
        }
        Swal.fire({
            title: 'Downloading PDF...',
            allowOutsideClick: false,
            allowEscapeKey: false,
            didOpen: () => Swal.showLoading(),
        });
        try {
            const filename = await window.downloadCashupPdfFile(pdfData);
            await Swal.fire({
                icon: 'success',
                title: 'PDF downloaded',
                text: 'Saved as ' + filename + '. Click OK when you are ready to log out.',
                timer: 3500,
                showConfirmButton: true,
                confirmButtonText: 'Continue',
            });
        } catch (err) {
            console.error('Cash-up PDF download failed:', err);
            const retry = await Swal.fire({
                icon: 'error',
                title: 'PDF download failed',
                text: (err && err.message) ? String(err.message) : 'Could not download the PDF.',
                showDenyButton: true,
                showConfirmButton: true,
                denyButtonText: 'Try hidden download',
                confirmButtonText: 'Retry',
                reverseButtons: true,
            });
            if (retry.isDenied && typeof window.submitCashupPdfViaHiddenFrame === 'function') {
                window.submitCashupPdfViaHiddenFrame(pdfData);
                await Swal.fire({
                    icon: 'info',
                    title: 'Download started',
                    text: 'If your browser blocked the file, check Downloads or allow downloads for this site.',
                    timer: 4000,
                    showConfirmButton: true,
                    confirmButtonText: 'Continue',
                });
            } else if (!retry.isConfirmed) {
                continue;
            }
        }
    }
};