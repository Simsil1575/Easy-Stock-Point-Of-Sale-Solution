<?php
declare(strict_types=1);
/** @var string $cropperToolbarExtraClass Extra classes on #cropperToolbar (e.g. bulk modal layout). */
$cropperToolbarExtraClass = isset($cropperToolbarExtraClass) ? trim($cropperToolbarExtraClass) : 'mt-2';
?>
<div id="cropperToolbar" class="hidden inline-flex flex-wrap items-center gap-2 <?= htmlspecialchars($cropperToolbarExtraClass, ENT_QUOTES, 'UTF-8') ?>">
    <button type="button" id="resetCropBtn" disabled
        title="Reset cropper"
        aria-label="Reset cropper"
        class="inline-flex shrink-0 items-center gap-1.5 px-3 py-1.5 text-sm border border-gray-300 rounded-md text-gray-700 hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
        </svg>
        Reset
    </button>
    <div id="cropperZoomWrap" class="hidden flex items-center gap-1 shrink-0">
        <button type="button" id="cropperZoomOutBtn" disabled
                title="Zoom out"
                aria-label="Zoom out"
                class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-gray-300 text-gray-700 text-lg leading-none hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">
            −
        </button>
        <input type="range" id="cropperZoomSlider" min="10" max="300" value="100" disabled
               class="w-32 sm:w-36 h-2 accent-teal-600 cursor-pointer disabled:opacity-50 disabled:cursor-not-allowed"
               aria-label="Zoom image in cropper">
        <button type="button" id="cropperZoomInBtn" disabled
                title="Zoom in"
                aria-label="Zoom in"
                class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-md border border-gray-300 text-gray-700 text-lg leading-none hover:bg-gray-50 disabled:opacity-50 disabled:cursor-not-allowed">
            +
        </button>
    </div>
</div>