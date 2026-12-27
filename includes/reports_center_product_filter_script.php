<script>
window.REPORT_PRODUCTS = <?= json_encode($reportProducts ?? [], JSON_UNESCAPED_UNICODE) ?>;
window.REPORT_PRODUCT_MULTI_MODE = false;
window.REPORT_PRODUCT_DROPDOWN_WIRED = false;

function getSelectedReportProductNames() {
    if (window.REPORT_PRODUCT_MULTI_MODE) {
        return Array.from(document.querySelectorAll('#productMultiList input[type="checkbox"]:checked'))
            .map(function (cb) { return cb.value; });
    }
    var prodEl = document.getElementById('productId');
    if (!prodEl || !prodEl.value) {
        return [];
    }
    return [prodEl.value];
}

function openReportProductDropdown() {
    if (!window.REPORT_PRODUCT_MULTI_MODE) {
        return;
    }
    var dropdown = document.getElementById('productMultiDropdown');
    var input = document.getElementById('productMultiSearch');
    if (!dropdown || !input) {
        return;
    }
    dropdown.classList.remove('hidden');
    input.setAttribute('aria-expanded', 'true');
    input.placeholder = 'Search product name…';
}

function closeReportProductDropdown() {
    var dropdown = document.getElementById('productMultiDropdown');
    var input = document.getElementById('productMultiSearch');
    if (dropdown) {
        dropdown.classList.add('hidden');
    }
    if (input) {
        input.setAttribute('aria-expanded', 'false');
        if (document.activeElement === input) {
            input.blur();
        }
    }
    updateReportProductSearchSummary();
}

function updateReportProductSearchSummary() {
    var input = document.getElementById('productMultiSearch');
    if (!input || document.activeElement === input) {
        return;
    }
    var names = getSelectedReportProductNames();
    if (names.length === 0) {
        input.value = '';
        input.placeholder = 'All products (click to filter)';
        return;
    }
    if (names.length === 1) {
        input.value = '';
        input.placeholder = names[0];
        return;
    }
    input.value = '';
    input.placeholder = names.length + ' products selected (click to edit)';
}

function wireReportProductDropdownDismiss() {
    if (window.REPORT_PRODUCT_DROPDOWN_WIRED) {
        return;
    }
    window.REPORT_PRODUCT_DROPDOWN_WIRED = true;
    document.addEventListener('mousedown', function (e) {
        if (!window.REPORT_PRODUCT_MULTI_MODE) {
            return;
        }
        var wrap = document.getElementById('productMultiSearchWrap');
        if (!wrap || wrap.classList.contains('hidden')) {
            return;
        }
        if (wrap.contains(e.target)) {
            return;
        }
        closeReportProductDropdown();
    });
}

function syncReportProductOptions() {
    var catEl = document.getElementById('categoryId');
    var prodEl = document.getElementById('productId');
    if (!prodEl) {
        return;
    }
    var selectedCat = catEl ? catEl.value : '';
    var keepProduct = prodEl.value;
    prodEl.innerHTML = '<option value="">All Products</option>';
    (window.REPORT_PRODUCTS || []).forEach(function (p) {
        if (selectedCat && (p.category || '') !== selectedCat) {
            return;
        }
        var opt = document.createElement('option');
        opt.value = p.name;
        opt.textContent = p.name;
        prodEl.appendChild(opt);
    });
    if (keepProduct) {
        var has = Array.prototype.some.call(prodEl.options, function (o) { return o.value === keepProduct; });
        if (has) {
            prodEl.value = keepProduct;
        }
    }
    if (window.REPORT_PRODUCT_MULTI_MODE) {
        rebuildReportProductMultiList();
    }
}

function onReportCategoryChanged() {
    syncReportProductOptions();
}

function rebuildReportProductMultiList() {
    var list = document.getElementById('productMultiList');
    if (!list) {
        return;
    }
    var selectedCat = document.getElementById('categoryId') ? document.getElementById('categoryId').value : '';
    var kept = getSelectedReportProductNames();
    list.innerHTML = '';
    (window.REPORT_PRODUCTS || []).forEach(function (p) {
        if (selectedCat && (p.category || '') !== selectedCat) {
            return;
        }
        var label = document.createElement('label');
        label.className = 'flex items-start gap-2 text-sm py-1 px-1 rounded hover:bg-teal-50 cursor-pointer report-product-multi-row';
        label.dataset.search = (p.name || '').toLowerCase();

        var cb = document.createElement('input');
        cb.type = 'checkbox';
        cb.name = 'products[]';
        cb.value = p.name;
        cb.className = 'mt-0.5 rounded border-gray-300 text-teal-600 focus:ring-teal-500';
        cb.checked = kept.indexOf(p.name) >= 0;
        cb.addEventListener('change', function () {
            updateReportProductSearchSummary();
        });

        var span = document.createElement('span');
        span.className = 'leading-snug text-gray-800';
        span.textContent = p.name;

        label.appendChild(cb);
        label.appendChild(span);
        list.appendChild(label);
    });
    filterReportProductMultiList();
    updateReportProductSearchSummary();
}

function filterReportProductMultiList() {
    var query = (document.getElementById('productMultiSearch')?.value || '').trim().toLowerCase();
    document.querySelectorAll('#productMultiList .report-product-multi-row').forEach(function (row) {
        var hay = row.dataset.search || '';
        row.classList.toggle('hidden', query !== '' && hay.indexOf(query) === -1);
    });
}

function selectAllVisibleReportProducts(select) {
    document.querySelectorAll('#productMultiList .report-product-multi-row:not(.hidden) input[type="checkbox"]').forEach(function (cb) {
        cb.checked = !!select;
    });
    updateReportProductSearchSummary();
}

function clearAllReportProducts() {
    document.querySelectorAll('#productMultiList input[type="checkbox"]').forEach(function (cb) {
        cb.checked = false;
    });
    var search = document.getElementById('productMultiSearch');
    if (search) {
        search.value = '';
    }
    filterReportProductMultiList();
    updateReportProductSearchSummary();
}

function configureReportProductPicker(reportType) {
    var multi = reportType === 'item_sales' || reportType === 'current_stock';
    window.REPORT_PRODUCT_MULTI_MODE = multi;
    var singleWrap = document.getElementById('productSingleWrap');
    var multiSearchWrap = document.getElementById('productMultiSearchWrap');
    var prodEl = document.getElementById('productId');
    if (singleWrap) {
        singleWrap.classList.toggle('hidden', multi);
    }
    if (multiSearchWrap) {
        multiSearchWrap.classList.toggle('hidden', !multi);
    }
    closeReportProductDropdown();
    if (prodEl) {
        prodEl.disabled = multi;
        if (multi) {
            prodEl.value = '';
        }
    }
    if (multi) {
        wireReportProductDropdownDismiss();
        rebuildReportProductMultiList();
    }
}

function resetReportProductCategoryFilters() {
    var catEl = document.getElementById('categoryId');
    var prodEl = document.getElementById('productId');
    if (catEl) {
        catEl.value = '';
    }
    if (prodEl) {
        prodEl.value = '';
        prodEl.disabled = false;
    }
    clearAllReportProducts();
    closeReportProductDropdown();
    syncReportProductOptions();
}
</script>