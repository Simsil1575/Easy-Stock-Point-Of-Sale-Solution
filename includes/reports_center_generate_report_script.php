<script>
window.REPORT_PDF_POST_ACTION = window.REPORT_PDF_POST_ACTION || 'generate_report_pdf.php';

function postStandardReportPdf(range) {
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = window.REPORT_PDF_POST_ACTION;
    form.acceptCharset = 'UTF-8';
    form.style.display = 'none';

    function addField(name, value) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = name;
        input.value = value;
        form.appendChild(input);
    }

    addField('report_type', document.getElementById('reportType').value);
    addField('start_date', range.start);
    addField('end_date', range.end);

    var skipKeys = { report_source: 1, format: 1, customer_id: 1, report_type: 1 };
    var formData = new FormData(document.getElementById('reportForm'));
    var productCheckboxes = document.querySelectorAll('#productMultiList input[type="checkbox"]');
    var allProductsSelected = window.REPORT_PRODUCT_MULTI_MODE
        && productCheckboxes.length > 0
        && Array.prototype.every.call(productCheckboxes, function (cb) { return cb.checked; });

    formData.forEach(function (value, key) {
        if (!value || skipKeys[key]) {
            return;
        }
        if (allProductsSelected && (key === 'products[]' || key === 'products')) {
            return;
        }
        addField(key, value);
    });

    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
}

function restoreGenerateReportButton(btn, originalContent) {
    setTimeout(function () {
        btn.innerHTML = originalContent;
        btn.disabled = false;
    }, 1200);
}
</script>