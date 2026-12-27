<?php
declare(strict_types=1);
/** @var array<int, string> $categories */
/** @var array<int, array{name: string, category: string}> $reportProducts */
?>
                    <div id="categoryFilter" class="mb-4 hidden">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 items-end">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Category (Optional)</label>
                                <select id="categoryId" name="category" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" onchange="onReportCategoryChanged()">
                                    <option value="">All Categories</option>
                                    <?php foreach ($categories as $categoryOption): ?>
                                        <option value="<?= htmlspecialchars($categoryOption) ?>"><?= htmlspecialchars($categoryOption) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div id="reportProductColumn">
                                <div id="productSingleWrap">
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Product (Optional)</label>
                                    <select id="productId" name="product" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                                        <option value="">All Products</option>
                                        <?php foreach ($reportProducts as $prod): ?>
                                            <option value="<?= htmlspecialchars($prod['name']) ?>" data-category="<?= htmlspecialchars($prod['category']) ?>"><?= htmlspecialchars($prod['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div id="productMultiSearchWrap" class="hidden relative overflow-visible">
                                    <label class="block text-sm font-medium text-gray-700 mb-1" for="productMultiSearch">Products (Optional)</label>
                                    <div class="relative z-20">
                                        <div id="productMultiDropdown" class="hidden absolute left-0 right-0 bottom-full mb-1 z-[200] rounded-lg border border-gray-200 bg-white shadow-xl" role="listbox">
                                            <p class="text-xs text-gray-500 px-3 pt-2 pb-1 border-b border-gray-100 rounded-t-lg">Tick products to include. None selected = all products.</p>
                                            <div id="productMultiList" class="max-h-52 overflow-y-auto p-2 space-y-0.5"></div>
                                            <div class="flex flex-wrap gap-x-2 gap-y-1 px-3 py-2 border-t border-gray-100 text-xs bg-gray-50 rounded-b-lg">
                                                <button type="button" class="text-teal-700 hover:underline" tabindex="-1" onclick="selectAllVisibleReportProducts(true)">Select visible</button>
                                                <span class="text-gray-300">|</span>
                                                <button type="button" class="text-teal-700 hover:underline" tabindex="-1" onclick="selectAllVisibleReportProducts(false)">Clear visible</button>
                                                <span class="text-gray-300">|</span>
                                                <button type="button" class="text-teal-700 hover:underline" tabindex="-1" onclick="clearAllReportProducts()">Clear all</button>
                                            </div>
                                        </div>
                                        <input type="text" id="productMultiSearch" placeholder="Click to search products…" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="productMultiDropdown"
                                            class="relative z-10 w-full px-3 py-2 pr-9 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500 text-sm cursor-pointer bg-white"
                                            onclick="openReportProductDropdown()"
                                            onfocus="openReportProductDropdown()"
                                            oninput="filterReportProductMultiList()">
                                        <span class="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 text-xs z-20">
                                            <i class="fas fa-chevron-up"></i>
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>