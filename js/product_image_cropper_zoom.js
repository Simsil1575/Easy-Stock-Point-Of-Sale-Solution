/**
 * Shared zoom slider for Cropper.js product image UIs.
 * Expects #cropperZoomWrap, #cropperZoomSlider, #cropperZoomOutBtn, #cropperZoomInBtn.
 */
(function (global) {
    'use strict';

    const SLIDER_MIN = 10;
    const SLIDER_MAX = 300;
    const SLIDER_DEFAULT = 100;
    const ZOOM_RELATIVE_STEP = 0.1;

    function getSlider() {
        return document.getElementById('cropperZoomSlider');
    }

    function getWrap() {
        return document.getElementById('cropperZoomWrap');
    }

    function getToolbar() {
        return document.getElementById('cropperToolbar');
    }

    function getZoomOutBtn() {
        return document.getElementById('cropperZoomOutBtn');
    }

    function getZoomInBtn() {
        return document.getElementById('cropperZoomInBtn');
    }

    function ratioFromSliderValue(value) {
        const n = parseInt(String(value), 10);
        if (Number.isNaN(n)) {
            return 1;
        }
        return Math.max(SLIDER_MIN, Math.min(SLIDER_MAX, n)) / 100;
    }

    function sliderValueFromRatio(ratio) {
        const r = typeof ratio === 'number' && !Number.isNaN(ratio) ? ratio : 1;
        return String(Math.round(Math.max(SLIDER_MIN, Math.min(SLIDER_MAX, r * 100))));
    }

    function create(getCropper) {
        const slider = getSlider();
        const wrap = getWrap();
        if (!slider || !wrap) {
            return null;
        }

        let controlsBound = false;

        function currentZoomRatio() {
            const cropper = typeof getCropper === 'function' ? getCropper() : null;
            if (!cropper || typeof cropper.getImageData !== 'function') {
                return null;
            }
            const data = cropper.getImageData();
            if (!data || !data.naturalWidth) {
                return null;
            }
            return data.width / data.naturalWidth;
        }

        function syncFromCropper() {
            const ratio = currentZoomRatio();
            if (ratio === null) {
                return;
            }
            slider.value = sliderValueFromRatio(ratio);
        }

        function refreshZoomButtonStates() {
            const cropper = typeof getCropper === 'function' ? getCropper() : null;
            const outBtn = getZoomOutBtn();
            const inBtn = getZoomInBtn();
            if (!cropper) {
                if (outBtn) {
                    outBtn.disabled = true;
                }
                if (inBtn) {
                    inBtn.disabled = true;
                }
                return;
            }
            const value = parseInt(String(slider.value), 10);
            const v = Number.isNaN(value) ? SLIDER_DEFAULT : value;
            if (outBtn) {
                outBtn.disabled = v <= SLIDER_MIN;
            }
            if (inBtn) {
                inBtn.disabled = v >= SLIDER_MAX;
            }
        }

        function applySliderZoom() {
            const cropper = typeof getCropper === 'function' ? getCropper() : null;
            if (!cropper || typeof cropper.zoomTo !== 'function') {
                return;
            }
            cropper.zoomTo(ratioFromSliderValue(slider.value));
            refreshZoomButtonStates();
        }

        function zoomByButton(direction) {
            const cropper = typeof getCropper === 'function' ? getCropper() : null;
            if (!cropper) {
                return;
            }
            const delta = direction < 0 ? -ZOOM_RELATIVE_STEP : ZOOM_RELATIVE_STEP;
            if (typeof cropper.zoom === 'function') {
                cropper.zoom(delta);
            } else if (typeof cropper.zoomTo === 'function') {
                const ratio = currentZoomRatio();
                const base = ratio !== null ? ratio : 1;
                const minR = SLIDER_MIN / 100;
                const maxR = SLIDER_MAX / 100;
                cropper.zoomTo(Math.max(minR, Math.min(maxR, base + delta)));
            } else {
                return;
            }
            syncFromCropper();
            refreshZoomButtonStates();
        }

        function bindControls() {
            if (controlsBound) {
                return;
            }
            controlsBound = true;
            slider.min = String(SLIDER_MIN);
            slider.max = String(SLIDER_MAX);
            slider.addEventListener('input', applySliderZoom);

            const outBtn = getZoomOutBtn();
            const inBtn = getZoomInBtn();
            if (outBtn) {
                outBtn.addEventListener('click', function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    zoomByButton(-1);
                });
            }
            if (inBtn) {
                inBtn.addEventListener('click', function (event) {
                    event.preventDefault();
                    event.stopPropagation();
                    zoomByButton(1);
                });
            }
        }

        bindControls();

        return {
            show(hasCropper) {
                const toolbar = getToolbar();
                if (toolbar) {
                    toolbar.classList.toggle('hidden', !hasCropper);
                }
                wrap.classList.toggle('hidden', !hasCropper);
                if (hasCropper) {
                    wrap.classList.add('flex');
                }
                slider.disabled = !hasCropper;
                if (!hasCropper) {
                    slider.value = String(SLIDER_DEFAULT);
                    refreshZoomButtonStates();
                    return;
                }
                syncFromCropper();
                refreshZoomButtonStates();
            },
            sync: syncFromCropper,
            onZoomEvent() {
                syncFromCropper();
                refreshZoomButtonStates();
            },
            onReset() {
                syncFromCropper();
                refreshZoomButtonStates();
            },
            cropperZoomOptions() {
                const self = this;
                return {
                    zoomable: true,
                    zoomOnTouch: true,
                    zoomOnWheel: true,
                    wheelZoomRatio: ZOOM_RELATIVE_STEP,
                    zoom() {
                        self.onZoomEvent();
                    },
                };
            },
        };
    }

    global.ProductImageCropperZoom = {
        create,
        controlsHtml() {
            return '';
        },
    };
})(typeof window !== 'undefined' ? window : this);