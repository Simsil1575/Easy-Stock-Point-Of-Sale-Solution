(function () {
    const tableBody = document.getElementById('tableBody');
    if (!tableBody) {
        return;
    }

    const INVENTORY_POLL_MS = 20000;
    const qtySnapshot = new Map();
    let inventoryPollTimer = null;

    function inventoryReadQtyFromCell(cell) {
        const valueEl = cell && cell.querySelector('.inventory-qty-value');
        return (valueEl ? valueEl.textContent : (cell ? cell.textContent : '')).trim();
    }

    function inventoryReadQtyArrowState(cell) {
        const arrow = cell && cell.querySelector('.stock-move-arrow');
        if (!arrow || arrow.classList.contains('stock-move-placeholder')) {
            return null;
        }
        if (arrow.classList.contains('stock-move-up')) {
            return 'up';
        }
        if (arrow.classList.contains('stock-move-down')) {
            return 'down';
        }
        return null;
    }

    function inventoryArrowSvg(direction, animate) {
        const isUp = direction === 'up';
        const dirClass = isUp ? 'stock-move-up' : 'stock-move-down';
        const activeClass = animate ? ' stock-move-active' : '';
        const path = isUp ? 'M5 15l7-7 7 7' : 'M19 9l-7 7-7-7';
        const label = isUp ? 'Stock increased' : 'Stock decreased';
        return '<span class="stock-move-arrow ' + dirClass + activeClass + '" title="' + label + '" role="img" aria-label="' + label + '">'
            + '<svg class="stock-move-arrow-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">'
            + '<path stroke-linecap="round" stroke-linejoin="round" d="' + path + '"></path></svg></span>';
    }

    function inventoryQtyArrowHtml(direction, animate) {
        if (direction === 'up' || direction === 'down') {
            return inventoryArrowSvg(direction, !!animate);
        }
        return '<span class="stock-move-arrow stock-move-placeholder" aria-hidden="true"></span>';
    }

    function inventoryResolveQtyArrowHtml(cell, direction) {
        if (direction === 'up' || direction === 'down') {
            return {
                html: inventoryArrowSvg(direction, true),
                animate: true,
            };
        }

        const savedHtml = cell.dataset.qtyArrowHtml;
        if (savedHtml) {
            return { html: savedHtml, animate: false };
        }

        const preserved = cell.dataset.qtyArrowState;
        let arrowDirection = null;
        if (preserved === 'up' || preserved === 'down') {
            arrowDirection = preserved;
        } else {
            const live = inventoryReadQtyArrowState(cell);
            if (live === 'up' || live === 'down') {
                arrowDirection = live;
            }
        }
        if (arrowDirection) {
            return {
                html: inventoryArrowSvg(arrowDirection, true),
                animate: false,
            };
        }

        return {
            html: '<span class="stock-move-arrow stock-move-placeholder" aria-hidden="true"></span>',
            animate: false,
        };
    }

    function inventorySetQtyCellContent(cell, value, direction) {
        if (!cell) {
            return;
        }
        const qty = String(value);
        const resolved = inventoryResolveQtyArrowHtml(cell, direction);
        cell.innerHTML = '<div class="inventory-qty-cell flex items-center justify-center gap-0.5 sm:gap-1">'
            + resolved.html
            + '<span class="inventory-qty-value tabular-nums">' + qty + '</span></div>';
        delete cell.dataset.qtyArrowState;
        delete cell.dataset.qtyArrowHtml;
        const wrap = cell.querySelector('.inventory-qty-cell');
        const flash = direction === 'up' || direction === 'down';
        if (wrap && flash) {
            wrap.classList.add('stock-move-flash');
            setTimeout(function () {
                wrap.classList.remove('stock-move-flash');
            }, 900);
        }
    }

    function inventoryOpenQtyCellForEdit(cell) {
        const originalValue = inventoryReadQtyFromCell(cell);
        const arrowState = inventoryReadQtyArrowState(cell);
        const arrowEl = cell.querySelector('.stock-move-arrow:not(.stock-move-placeholder)');
        cell.dataset.originalValue = originalValue;
        cell.dataset.qtyArrowState = arrowState || '';
        cell.dataset.qtyArrowHtml = arrowEl ? arrowEl.outerHTML : '';
        const arrowHtml = arrowEl
            ? arrowEl.outerHTML
            : inventoryQtyArrowHtml(arrowState, false);
        cell.innerHTML = '<div class="inventory-qty-cell inventory-qty-cell--editing flex items-center justify-center gap-0.5 sm:gap-1">'
            + arrowHtml
            + '<input type="number" step="1" class="inventory-qty-inline-input px-1 py-0.5 border rounded text-center tabular-nums" value="'
            + originalValue.replace(/"/g, '&quot;') + '"></div>';
        const input = cell.querySelector('.inventory-qty-inline-input');
        if (input) {
            const digits = String(originalValue).replace(/\D/g, '').length || 1;
            const w = Math.min(88, Math.max(60, digits * 12 + 40));
            input.style.width = w + 'px';
            input.style.maxWidth = '6rem';
            input.style.minWidth = '3.75rem';
            input.style.flex = '0 0 auto';
            input.style.boxSizing = 'border-box';
        }
        return { input: input, originalValue: originalValue };
    }

    window.inventoryReadQtyFromCell = inventoryReadQtyFromCell;
    window.inventorySetQtyCellContent = inventorySetQtyCellContent;
    window.inventoryOpenQtyCellForEdit = inventoryOpenQtyCellForEdit;

    function applyLiveQtyMovementArrows(items, options) {
        const opts = options || {};
        const flashOnChange = opts.flashOnChange !== false;
        const hadSnapshot = qtySnapshot.size > 0;

        (items || []).forEach(function (item) {
            const id = String(item.id);
            const qty = parseInt(item.quantity, 10);
            if (isNaN(qty)) {
                return;
            }
            const prev = qtySnapshot.has(id) ? qtySnapshot.get(id) : null;
            qtySnapshot.set(id, qty);

            if (!flashOnChange || !hadSnapshot || prev === null || prev === qty) {
                return;
            }

            const row = tableBody.querySelector('tr[data-product-id="' + id + '"]');
            if (!row || !row.cells[1]) {
                return;
            }
            const direction = qty > prev ? 'up' : 'down';
            inventorySetQtyCellContent(row.cells[1], qty, direction);
        });
    }

    const INVENTORY_ROWS_MIN = 4;
    const INVENTORY_ROWS_MAX = 100;
    const INVENTORY_DEFAULT_ROW_HEIGHT = 52;
    const INVENTORY_VIEWPORT_BOTTOM_GAP = 12;

    let rowsPerPage = INVENTORY_ROWS_MIN;
    let currentPage = 1;
    let inventoryLayoutResizeTimer = null;
    let inventoryRowFitPasses = 0;
    const INVENTORY_ROW_FIT_MAX_PASSES = 5;
    let inventoryDeferRowFit = false;
    let lastMeasuredInventoryRowHeight = INVENTORY_DEFAULT_ROW_HEIGHT;
    let totalPages = 1;
    let totalItems = 0;
    let showAllMode = false;
    let isLoading = false;
    let inventoryFetchController = null;
    let inventoryLoadSeq = 0;
    let fetchTimer = null;
    const sortState = { column: 'name', direction: 'asc' };

    const sortFilter = document.getElementById('sortFilter');
    const sortFilterDesktop = document.getElementById('sortFilterDesktop');
    const SORT_STORAGE_KEY = 'inventorySort';

    function parseSortValue(value) {
        const parts = String(value || 'name:asc').split(':');
        return {
            column: parts[0] || 'name',
            direction: String(parts[1] || 'asc').toLowerCase() === 'desc' ? 'desc' : 'asc',
        };
    }

    function formatSortValue(column, direction) {
        return `${column}:${direction}`;
    }

    function syncSortFilters(value) {
        if (sortFilter) sortFilter.value = value;
        if (sortFilterDesktop) sortFilterDesktop.value = value;
    }

    function syncSortDropdownFromState() {
        if (sortState.column === 'name' || sortState.column === 'updated_at') {
            syncSortFilters(formatSortValue(sortState.column, sortState.direction));
        }
    }

    function applySortFromSelect(value) {
        const parsed = parseSortValue(value);
        sortState.column = parsed.column;
        sortState.direction = parsed.direction;
        syncSortFilters(value);
        try {
            sessionStorage.setItem(SORT_STORAGE_KEY, value);
        } catch (e) {}
        scheduleInventoryReload(1);
    }

    function loadSortPreference() {
        let value = 'name:asc';
        try {
            const saved = sessionStorage.getItem(SORT_STORAGE_KEY);
            if (saved) {
                value = saved;
            }
        } catch (e) {}
        const parsed = parseSortValue(value);
        sortState.column = parsed.column;
        sortState.direction = parsed.direction;
        syncSortFilters(value);
    }

    window.getInventorySortParams = function () {
        return {
            sort_col: sortState.column,
            sort_dir: sortState.direction.toUpperCase(),
        };
    };

    const searchInput = document.getElementById('searchInput');
    const searchInputDesktop = document.getElementById('searchInputDesktop');
    const categoryFilter = document.getElementById('categoryFilter');
    const categoryFilterDesktop = document.getElementById('categoryFilterDesktop');
    const viewAllMobile = document.getElementById('viewAllMobile');
    const viewAllDesktop = document.getElementById('viewAllDesktop');

    function syncSearchInputs(value) {
        if (searchInput) searchInput.value = value;
        if (searchInputDesktop) searchInputDesktop.value = value;
    }

    function getSearchValue() {
        return ((searchInput && searchInput.value) || (searchInputDesktop && searchInputDesktop.value) || '').trim();
    }

    function getInventoryCategoryValue() {
        if (categoryFilter && categoryFilterDesktop) {
            return categoryFilter.value || categoryFilterDesktop.value || '';
        }
        if (categoryFilter) return categoryFilter.value || '';
        if (categoryFilterDesktop) return categoryFilterDesktop.value || '';
        return '';
    }

    const INVENTORY_ROWS_PER_PAGE_KEY = 'inventoryRowsPerPage';
    const INVENTORY_RESTORE_LAYOUT_KEY = 'inventoryRestoreLayout';

    function saveCurrentPage() {
        sessionStorage.setItem('inventoryCurrentPage', String(currentPage));
        sessionStorage.setItem(INVENTORY_ROWS_PER_PAGE_KEY, String(rowsPerPage));
        sessionStorage.setItem('inventoryCategory', getInventoryCategoryValue());
    }

    function loadCurrentPage() {
        let restoredRowsPerPage = false;
        const savedPage = parseInt(sessionStorage.getItem('inventoryCurrentPage') || '1', 10);
        if (!isNaN(savedPage) && savedPage > 0) {
            currentPage = savedPage;
        }
        const restoreLayout = sessionStorage.getItem(INVENTORY_RESTORE_LAYOUT_KEY) === '1';
        if (restoreLayout) {
            try {
                sessionStorage.removeItem(INVENTORY_RESTORE_LAYOUT_KEY);
            } catch (e) {
                /* ignore */
            }
            const savedRowsPerPage = parseInt(sessionStorage.getItem(INVENTORY_ROWS_PER_PAGE_KEY) || '', 10);
            if (!isNaN(savedRowsPerPage) && savedRowsPerPage >= INVENTORY_ROWS_MIN && savedRowsPerPage <= INVENTORY_ROWS_MAX) {
                rowsPerPage = savedRowsPerPage;
                restoredRowsPerPage = true;
                inventoryDeferRowFit = true;
            }
        }
        const savedCategory = sessionStorage.getItem('inventoryCategory');
        if (savedCategory) {
            if (categoryFilter) categoryFilter.value = savedCategory;
            if (categoryFilterDesktop) categoryFilterDesktop.value = savedCategory;
        }
        const urlCategory = new URLSearchParams(window.location.search).get('category');
        if (urlCategory && urlCategory.trim()) {
            const initialCategory = urlCategory.trim();
            if (categoryFilter) categoryFilter.value = initialCategory;
            if (categoryFilterDesktop) categoryFilterDesktop.value = initialCategory;
            try { sessionStorage.setItem('inventoryCategory', initialCategory); } catch (e) {}
        }
        return restoredRowsPerPage;
    }

    function measureInventoryRowHeight() {
        const row = tableBody.querySelector('tr[data-product-id]');
        if (row) {
            const height = row.getBoundingClientRect().height;
            if (height > 0) {
                lastMeasuredInventoryRowHeight = height;
                return height;
            }
        }
        return lastMeasuredInventoryRowHeight;
    }

    function inventoryFooterChromeHeights() {
        const pagination = document.getElementById('inventoryPaginationBar');
        const logsLink = document.getElementById('inventoryLogsLink');
        if (!pagination || !logsLink) {
            return null;
        }
        const logsWrap = logsLink.parentElement;
        const logsMarginTop = logsWrap ? parseFloat(window.getComputedStyle(logsWrap).marginTop) || 0 : 0;
        return {
            pagination: pagination.getBoundingClientRect().height,
            logs: logsLink.getBoundingClientRect().height,
            logsMarginTop: logsMarginTop,
        };
    }

    function calculateInventoryRowsPerPage() {
        const pagination = document.getElementById('inventoryPaginationBar');
        const logsLink = document.getElementById('inventoryLogsLink');
        const chrome = inventoryFooterChromeHeights();

        if (!pagination || !logsLink || !chrome) {
            return window.innerWidth < 640 ? 10 : 8;
        }

        const tbodyTop = tableBody.getBoundingClientRect().top;
        const rowHeight = measureInventoryRowHeight();
        const maxLogsBottom = window.innerHeight - INVENTORY_VIEWPORT_BOTTOM_GAP;
        const fixedBelowRows = chrome.pagination + chrome.logsMarginTop + chrome.logs;

        let rows = Math.floor((maxLogsBottom - tbodyTop - fixedBelowRows) / rowHeight);
        if (!Number.isFinite(rows) || rows < INVENTORY_ROWS_MIN) {
            rows = INVENTORY_ROWS_MIN;
        }
        return Math.min(INVENTORY_ROWS_MAX, rows);
    }

    function inventoryLogsClipMargin() {
        const logsLink = document.getElementById('inventoryLogsLink');
        if (!logsLink) {
            return 0;
        }
        return logsLink.getBoundingClientRect().bottom - (window.innerHeight - INVENTORY_VIEWPORT_BOTTOM_GAP);
    }

    function inventoryListOffsetForPage(page, perPage) {
        return Math.max(0, (page - 1) * perPage);
    }

    function inventoryPageForListOffset(offset, perPage) {
        return Math.max(1, Math.floor(offset / perPage) + 1);
    }

    function enableInventoryRowFit() {
        inventoryDeferRowFit = false;
    }

    function syncInventoryRowsPerPageFromViewport(options) {
        const opts = options || {};
        if (showAllMode) {
            return false;
        }
        const nextRows = calculateInventoryRowsPerPage();
        if (nextRows === rowsPerPage) {
            return false;
        }
        const listOffset = inventoryListOffsetForPage(currentPage, rowsPerPage);
        rowsPerPage = nextRows;
        if (!opts.deferReload) {
            const targetPage = opts.resetPage ? 1 : inventoryPageForListOffset(listOffset, rowsPerPage);
            loadInventoryPage(targetPage);
        }
        return true;
    }

    function scheduleInventoryRowFit() {
        if (inventoryDeferRowFit || showAllMode || inventoryRowFitPasses >= INVENTORY_ROW_FIT_MAX_PASSES) {
            return;
        }

        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                let nextRows = calculateInventoryRowsPerPage();
                const clip = inventoryLogsClipMargin();
                if (clip > 0) {
                    const trim = Math.max(1, Math.ceil(clip / measureInventoryRowHeight()));
                    nextRows = Math.max(INVENTORY_ROWS_MIN, Math.min(nextRows, rowsPerPage - trim));
                    if (nextRows === rowsPerPage && rowsPerPage > INVENTORY_ROWS_MIN) {
                        nextRows = rowsPerPage - 1;
                    }
                }
                if (nextRows === rowsPerPage) {
                    inventoryRowFitPasses = 0;
                    return;
                }
                rowsPerPage = nextRows;
                inventoryRowFitPasses += 1;
                loadInventoryPage(currentPage, { silent: true });
            });
        });
    }

    function setPaginationControlsVisible(visible) {
        document.querySelectorAll('#firstPage, #prevPage, #nextPage, #lastPage, #firstPageDesktop, #prevPageDesktop, #nextPageDesktop, #lastPageDesktop, #pageInput, #pageInputDesktop').forEach((control) => {
            if (control) control.style.display = visible ? '' : 'none';
        });
    }

    function updatePageDisplay() {
        const pageNumberMobile = document.getElementById('pageNumber');
        const pageNumberDesktop = document.getElementById('pageNumberDesktop');
        const pageInputMobile = document.getElementById('pageInput');
        const pageInputDesktop = document.getElementById('pageInputDesktop');

        if (showAllMode) {
            if (pageNumberMobile) pageNumberMobile.textContent = `All Products (${totalItems})`;
            if (pageNumberDesktop) pageNumberDesktop.textContent = `All Products (${totalItems})`;
            setPaginationControlsVisible(false);
            return;
        }

        if (pageNumberMobile) pageNumberMobile.textContent = `Page ${currentPage} of ${totalPages}`;
        if (pageNumberDesktop) pageNumberDesktop.textContent = `Page ${currentPage} of ${totalPages}`;
        if (pageInputMobile) {
            pageInputMobile.value = currentPage;
            pageInputMobile.placeholder = `Pg (1-${totalPages})`;
        }
        if (pageInputDesktop) {
            pageInputDesktop.value = currentPage;
            pageInputDesktop.placeholder = `Page (1-${totalPages})`;
        }
        setPaginationControlsVisible(true);
    }

    function showLoadingRow() {
        tableBody.innerHTML = '<tr><td colspan="6" class="py-8 px-6 text-center text-gray-500">Loading inventory...</td></tr>';
    }

    function buildInventoryListParams(page) {
        return new URLSearchParams({
            page: String(currentPage),
            per_page: String(rowsPerPage),
            search: getSearchValue(),
            category: getInventoryCategoryValue(),
            sort_col: sortState.column,
            sort_dir: sortState.direction,
            view_all: showAllMode ? '1' : '0',
        });
    }

    function applyInventoryListPayload(data, options) {
        const opts = options || {};
        const flashOnChange = opts.flashOnChange !== false;
        tableBody.innerHTML = data.html || '<tr><td colspan="6" class="py-6 px-6 text-center text-gray-500">No products found</td></tr>';
        totalPages = data.total_pages || 1;
        totalItems = data.total || 0;
        currentPage = data.page || currentPage;
        updatePageDisplay();
        saveCurrentPage();
        applyLiveQtyMovementArrows(data.items || [], { flashOnChange: flashOnChange });
        if (!showAllMode) {
            scheduleInventoryRowFit();
        }
    }

    async function loadInventoryPage(page, options) {
        const opts = options || {};
        const silent = opts.silent === true;

        if (isLoading) {
            if (silent) {
                return;
            }
            if (inventoryFetchController) {
                try {
                    inventoryFetchController.abort();
                } catch (e) {
                    /* ignore */
                }
            }
        }

        const loadSeq = ++inventoryLoadSeq;
        const controller = new AbortController();
        inventoryFetchController = controller;

        isLoading = true;
        currentPage = Math.max(1, page || 1);
        if (!silent) {
            showLoadingRow();
        }

        const params = buildInventoryListParams(currentPage);

        try {
            const response = await fetch('inventory_list.php?' + params.toString(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                signal: controller.signal,
            });
            const data = await response.json();
            if (loadSeq !== inventoryLoadSeq) {
                return;
            }
            if (!response.ok || !data.success) {
                throw new Error(data.message || 'Failed to load inventory');
            }

            applyInventoryListPayload(data, { flashOnChange: !silent });
        } catch (error) {
            if (error && error.name === 'AbortError') {
                return;
            }
            if (loadSeq !== inventoryLoadSeq) {
                return;
            }
            console.error(error);
            if (!silent) {
                tableBody.innerHTML = '<tr><td colspan="6" class="py-6 px-6 text-center text-red-500">Failed to load inventory. Please refresh.</td></tr>';
                if (typeof showToast === 'function') {
                    showToast(error.message || 'Failed to load inventory', 'error');
                }
            }
        } finally {
            if (inventoryFetchController === controller) {
                inventoryFetchController = null;
                isLoading = false;
            }
        }
    }

    async function pollInventoryQuietly() {
        if (isLoading || document.hidden || showAllMode) {
            return;
        }
        const params = buildInventoryListParams(currentPage);
        try {
            const response = await fetch('inventory_list.php?' + params.toString(), {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                return;
            }
            let changed = false;
            (data.items || []).forEach(function (item) {
                const id = String(item.id);
                const qty = parseInt(item.quantity, 10);
                if (qtySnapshot.has(id) && qtySnapshot.get(id) !== qty) {
                    changed = true;
                }
            });
            if (!changed) {
                return;
            }
            applyInventoryListPayload(data, { flashOnChange: true });
        } catch (e) {
            /* ignore background poll errors */
        }
    }

    function startInventoryPolling() {
        if (inventoryPollTimer) {
            clearInterval(inventoryPollTimer);
        }
        inventoryPollTimer = setInterval(pollInventoryQuietly, INVENTORY_POLL_MS);
    }

    function scheduleInventoryReload(page) {
        inventoryRowFitPasses = 0;
        clearTimeout(fetchTimer);
        fetchTimer = setTimeout(() => loadInventoryPage(page || 1), 250);
    }

    window.filterRows = function () {
        if (showAllMode) {
            showAllMode = false;
            setPaginationControlsVisible(true);
        }
        scheduleInventoryReload(1);
    };

    window.showPage = function (page) {
        if (showAllMode) {
            return;
        }
        enableInventoryRowFit();
        loadInventoryPage(page);
    };

    window.sortTable = function (columnIndex, isNumeric) {
        const columns = ['name', 'quantity', 'price', 'buying_price'];
        const nextColumn = columns[columnIndex];
        if (!nextColumn) {
            return;
        }
        if (sortState.column === nextColumn) {
            sortState.direction = sortState.direction === 'asc' ? 'desc' : 'asc';
        } else {
            sortState.column = nextColumn;
            sortState.direction = isNumeric ? 'desc' : 'asc';
        }
        syncSortDropdownFromState();
        loadInventoryPage(1);
    };

    function applyInventorySearch(term, immediate) {
        syncSearchInputs(term);
        if (showAllMode) {
            showAllMode = false;
            setPaginationControlsVisible(true);
        }
        clearTimeout(fetchTimer);
        if (immediate) {
            loadInventoryPage(1);
        } else {
            scheduleInventoryReload(1);
        }
    }

    function isInventorySearchInput(el) {
        return el && el.tagName === 'INPUT' && (el.id === 'searchInput' || el.id === 'searchInputDesktop');
    }

    function getVisibleSearchInput() {
        if (searchInputDesktop && searchInputDesktop.offsetParent !== null) {
            return searchInputDesktop;
        }
        return searchInput || searchInputDesktop;
    }

    function shouldIgnoreGlobalBarcodeCapture() {
        const el = document.activeElement;
        if (!el) {
            return false;
        }
        if (isInventorySearchInput(el)) {
            return true;
        }
        if (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT') {
            return true;
        }
        if (el.isContentEditable) {
            return true;
        }
        if (el.closest && el.closest('.swal2-popup')) {
            return true;
        }
        return false;
    }

    let barcodeBuffer = '';
    let barcodeTimeout = null;
    const BARCODE_DELAY = 100;

    function resetBarcodeCapture() {
        barcodeBuffer = '';
        if (barcodeTimeout) {
            clearTimeout(barcodeTimeout);
            barcodeTimeout = null;
        }
    }

    function handleSearchInput(e) {
        applyInventorySearch(e.target.value, false);
    }

    function handleCategoryFilter(e) {
        if (showAllMode) {
            showAllMode = false;
            setPaginationControlsVisible(true);
        }
        const source = e && e.target ? e.target : (categoryFilter || categoryFilterDesktop);
        const selectedValue = source ? source.value : '';
        if (categoryFilter) categoryFilter.value = selectedValue;
        if (categoryFilterDesktop) categoryFilterDesktop.value = selectedValue;
        scheduleInventoryReload(1);
    }

    function handleViewAll() {
        showAllMode = !showAllMode;
        if (showAllMode) {
            if (categoryFilter) categoryFilter.value = '';
            if (categoryFilterDesktop) categoryFilterDesktop.value = '';
        }
        loadInventoryPage(1);
    }

    function handlePrevPage() {
        if (!showAllMode && currentPage > 1) {
            enableInventoryRowFit();
            loadInventoryPage(currentPage - 1);
        }
    }

    function handleNextPage() {
        if (!showAllMode && currentPage < totalPages) {
            enableInventoryRowFit();
            loadInventoryPage(currentPage + 1);
        }
    }

    function handleFirstPage() {
        if (!showAllMode) {
            enableInventoryRowFit();
            loadInventoryPage(1);
        }
    }

    function handleLastPage() {
        if (!showAllMode) {
            enableInventoryRowFit();
            loadInventoryPage(totalPages);
        }
    }

    function handlePageInput(inputElement) {
        const desiredPage = parseInt(inputElement.value, 10);
        if (!isNaN(desiredPage) && !showAllMode) {
            enableInventoryRowFit();
            loadInventoryPage(Math.min(Math.max(1, desiredPage), totalPages));
        }
    }

    if (searchInput) searchInput.addEventListener('input', handleSearchInput);
    if (searchInputDesktop) searchInputDesktop.addEventListener('input', handleSearchInput);

    tableBody.addEventListener('click', function (event) {
        const link = event.target.closest('a[href*="edit.php"]');
        if (link) {
            saveCurrentPage();
            try {
                sessionStorage.setItem(INVENTORY_RESTORE_LAYOUT_KEY, '1');
            } catch (e) {
                /* ignore */
            }
        }
    });

    function handleSearchEnter(event) {
        if (event.key !== 'Enter') {
            return;
        }
        clearTimeout(fetchTimer);
        loadInventoryPage(1);
    }

    if (searchInput) searchInput.addEventListener('keydown', handleSearchEnter);
    if (searchInputDesktop) searchInputDesktop.addEventListener('keydown', handleSearchEnter);

    document.addEventListener('keydown', function (event) {
        if (shouldIgnoreGlobalBarcodeCapture()) {
            return;
        }

        if (event.key === 'Enter') {
            if (barcodeBuffer.length > 0) {
                event.preventDefault();
                applyInventorySearch(barcodeBuffer, true);
                resetBarcodeCapture();
            }
            return;
        }

        if (/^[a-zA-Z0-9]$/.test(event.key)) {
            const target = getVisibleSearchInput();
            if (target && document.activeElement !== target) {
                target.focus();
                syncSearchInputs('');
            }
            if (barcodeTimeout) {
                clearTimeout(barcodeTimeout);
            }
            barcodeBuffer += event.key;
            barcodeTimeout = setTimeout(function () {
                if (barcodeBuffer.length > 0) {
                    applyInventorySearch(barcodeBuffer, true);
                }
                resetBarcodeCapture();
            }, BARCODE_DELAY);
        } else if (event.key.length === 1) {
            resetBarcodeCapture();
        }
    });
    if (categoryFilter) categoryFilter.addEventListener('change', handleCategoryFilter);
    if (categoryFilterDesktop) categoryFilterDesktop.addEventListener('change', handleCategoryFilter);
    if (sortFilter) sortFilter.addEventListener('change', (e) => applySortFromSelect(e.target.value));
    if (sortFilterDesktop) sortFilterDesktop.addEventListener('change', (e) => applySortFromSelect(e.target.value));
    if (viewAllMobile) viewAllMobile.addEventListener('click', handleViewAll);
    if (viewAllDesktop) viewAllDesktop.addEventListener('click', handleViewAll);

    ['prevPage', 'prevPageDesktop'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('click', handlePrevPage);
    });
    ['nextPage', 'nextPageDesktop'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('click', handleNextPage);
    });
    ['firstPage', 'firstPageDesktop'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('click', handleFirstPage);
    });
    ['lastPage', 'lastPageDesktop'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('click', handleLastPage);
    });
    function bindPageInput(el) {
        if (!el) {
            return;
        }
        const commitPageInput = function () {
            handlePageInput(el);
        };
        el.addEventListener('change', commitPageInput);
        el.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                commitPageInput();
            }
        });
    }
    bindPageInput(document.getElementById('pageInput'));
    bindPageInput(document.getElementById('pageInputDesktop'));

    window.addEventListener('resize', function () {
        clearTimeout(inventoryLayoutResizeTimer);
        inventoryLayoutResizeTimer = setTimeout(function () {
            enableInventoryRowFit();
            inventoryRowFitPasses = 0;
            syncInventoryRowsPerPageFromViewport({ resetPage: false });
        }, 150);
    });

    window.reloadInventoryTable = function (page) {
        loadInventoryPage(page || currentPage);
    };

    const restoredRowsPerPage = loadCurrentPage();
    loadSortPreference();
    if (!restoredRowsPerPage) {
        rowsPerPage = calculateInventoryRowsPerPage();
    }
    loadInventoryPage(currentPage);
    startInventoryPolling();
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            pollInventoryQuietly();
        }
    });
})();
