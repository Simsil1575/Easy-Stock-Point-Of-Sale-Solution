<?php

declare(strict_types=1);

/**
 * Skeleton UI for the cashier POS product grid (perceived faster load).
 */
function pos_product_grid_skeleton_css(): string
{
    return <<<'CSS'
    .product-skeleton-card {
        pointer-events: none;
        height: 100%;
    }
    .product-skeleton-shimmer {
        background: linear-gradient(90deg, #e5e7eb 0%, #f3f4f6 40%, #e5e7eb 80%);
        background-size: 200% 100%;
        animation: pos-product-skeleton-shimmer 1.2s ease-in-out infinite;
    }
    @keyframes pos-product-skeleton-shimmer {
        0% { background-position: 100% 0; }
        100% { background-position: -100% 0; }
    }
    #productGrid.product-grid--loading .product-item {
        display: none !important;
    }
    #productGrid:not(.product-grid--loading) .product-skeleton-card {
        display: none !important;
    }
    .product-item.product-item--hydrating {
        animation: pos-product-grid-fade-in 0.25s ease-out forwards;
    }
    @keyframes pos-product-grid-fade-in {
        from { opacity: 0; transform: scale(0.98); }
        to { opacity: 1; transform: scale(1); }
    }
    .product-image-skeleton {
        position: absolute;
        inset: 0;
        z-index: 1;
    }
    .product-image-container img.is-loaded + .product-image-skeleton,
    .product-image-container .product-image-skeleton.is-hidden {
        display: none;
    }
CSS;
}

function pos_product_grid_skeleton_card_markup(): string
{
    return <<<'HTML'
<div class="bg-white rounded-xl shadow-lg overflow-hidden product-skeleton-card select-none" aria-hidden="true" style="height: 100%;">
    <div class="w-full overflow-hidden relative" style="padding-bottom: 100%; height: 0;">
        <div class="product-skeleton-shimmer absolute inset-0"></div>
    </div>
    <div class="p-5 flex flex-col gap-3">
        <div class="h-5 rounded-md product-skeleton-shimmer w-4/5 max-w-full"></div>
        <div class="h-8 rounded-md product-skeleton-shimmer w-1/2 max-w-full"></div>
        <div class="h-4 rounded-md product-skeleton-shimmer w-2/3 max-w-full"></div>
    </div>
</div>
HTML;
}

/** @param positive-int $count */
function pos_product_grid_render_skeleton_cards(int $count = 6): void
{
    $count = max(1, min(12, $count));
    $card = pos_product_grid_skeleton_card_markup();
    for ($i = 0; $i < $count; $i++) {
        echo $card;
    }
}

function pos_product_grid_skeleton_reveal_script(): string
{
    return <<<'JS'
(function () {
    function hydrateProductImageSkeletons(root) {
        if (!root) return;
        root.querySelectorAll('.product-image-container img').forEach(function (img) {
            var container = img.closest('.product-image-container');
            if (!container || container.querySelector('.product-image-skeleton')) return;
            var sk = document.createElement('div');
            sk.className = 'product-image-skeleton product-skeleton-shimmer';
            sk.setAttribute('aria-hidden', 'true');
            if (img.complete && img.naturalWidth > 0) {
                sk.classList.add('is-hidden');
            } else {
                var hide = function () {
                    sk.classList.add('is-hidden');
                    img.classList.add('is-loaded');
                };
                img.addEventListener('load', hide, { once: true });
                img.addEventListener('error', hide, { once: true });
            }
            container.insertBefore(sk, img);
        });
    }

    function revealProductGrid() {
        var grid = document.getElementById('productGrid');
        if (!grid || !grid.classList.contains('product-grid--loading')) {
            hydrateProductImageSkeletons(grid);
            return;
        }
        grid.classList.remove('product-grid--loading');
        grid.setAttribute('aria-busy', 'false');
        grid.querySelectorAll('.product-skeleton-card').forEach(function (el) {
            el.remove();
        });
        grid.querySelectorAll('.product-item').forEach(function (el) {
            el.classList.add('product-item--hydrating');
        });
        hydrateProductImageSkeletons(grid);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', revealProductGrid);
    } else {
        revealProductGrid();
    }
})();
JS;
}