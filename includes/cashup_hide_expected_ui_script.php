<?php
declare(strict_types=1);
/** @var bool $cashupHideExpectedUi */
$cashupHideExpectedUi = !empty($cashupHideExpectedUi);
?>
<script>
window.CASHUP_HIDE_EXPECTED_UI = <?= $cashupHideExpectedUi ? 'true' : 'false' ?>;

function cashUpApplyHideExpectedUi() {
    if (!window.CASHUP_HIDE_EXPECTED_UI) {
        return;
    }
    document.querySelectorAll('.cashup-hide-when-expected-hidden').forEach(function (el) {
        el.classList.add('hidden');
    });
}

document.addEventListener('DOMContentLoaded', cashUpApplyHideExpectedUi);
</script>