<?php
/**
 * Manager PIN prompt before destructive system settings actions.
 * Expects: $settingsDestructiveBaseUrl (string)
 */
$settingsDestructiveBaseUrl = $settingsDestructiveBaseUrl ?? 'settings?s=system';
$settingsVerifyPinUrl = $settingsVerifyPinUrl ?? '../verify_manager_pin.php';
?>
<script>
(function () {
    function openManagerPinModal(onPin, options) {
        options = options || {};
        var pinTitle = options.title || 'Manager PIN';
        var pinDescription = options.description || 'Enter the manager security PIN to continue.';
        var pinOkLabel = options.okLabel || 'Continue';
        var overlay = document.createElement('div');
        overlay.id = 'manager-void-pin-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;width:100%;height:100%;min-height:100vh;min-height:100dvh;display:flex;align-items:center;justify-content:center;z-index:99999;background:rgba(0,0,0,0.5);padding:1rem;box-sizing:border-box;overflow:auto;';
        overlay.innerHTML =
            '<div class="bg-white rounded-lg shadow-xl p-6 max-w-sm w-full" style="margin:auto;max-height:min(90vh,100%);overflow:auto">' +
            '<h3 class="text-lg font-semibold text-gray-900 mb-1"></h3>' +
            '<p class="text-sm text-gray-600 mb-4"></p>' +
            '<input type="password" id="manager-void-pin-input" class="w-full px-3 py-2 border border-gray-300 rounded-md shadow-sm focus:ring-2 focus:ring-gray-500 focus:border-gray-500 mb-4" autocomplete="off" inputmode="numeric" placeholder="PIN">' +
            '<div class="flex justify-end gap-2">' +
            '<button type="button" id="manager-void-pin-cancel" class="px-4 py-2 border border-gray-300 rounded-md text-gray-700 bg-white hover:bg-gray-50">Cancel</button>' +
            '<button type="button" id="manager-void-pin-ok" class="px-4 py-2 rounded-md text-white bg-gray-800 hover:bg-gray-900"></button>' +
            '</div></div>';
        overlay.querySelector('h3').textContent = pinTitle;
        overlay.querySelector('p').textContent = pinDescription;
        overlay.querySelector('#manager-void-pin-ok').textContent = pinOkLabel;
        document.body.appendChild(overlay);
        var input = overlay.querySelector('#manager-void-pin-input');
        var close = function () {
            if (overlay.parentNode) {
                overlay.parentNode.removeChild(overlay);
            }
        };
        overlay.querySelector('#manager-void-pin-cancel').onclick = close;
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                close();
            }
        });
        overlay.querySelector('#manager-void-pin-ok').onclick = function () {
            var pin = input.value || '';
            close();
            onPin(pin);
        };
        setTimeout(function () { input.focus(); }, 0);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                overlay.querySelector('#manager-void-pin-ok').click();
            }
        });
    }

    function verifyManagerPin(pin, onSuccess) {
        fetch(<?= json_encode($settingsVerifyPinUrl) ?>, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ manager_pin: pin })
        })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.success) {
                    onSuccess(pin);
                } else if (typeof showAlert === 'function') {
                    showAlert('error', 'Invalid PIN', (res && res.message) ? res.message : 'Invalid manager PIN.');
                }
            })
            .catch(function () {
                if (typeof showAlert === 'function') {
                    showAlert('error', 'Error', 'Could not verify manager PIN.');
                }
            });
    }

    function setManagerPinOnForm(form, pin) {
        var input = form.querySelector('input[name="manager_pin"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'manager_pin';
            form.appendChild(input);
        }
        input.value = pin;
    }

    window.settingsConfirmDestructiveWithPin = function (title, message, formOrId) {
        if (typeof showConfirm !== 'function') {
            return;
        }
        showConfirm(title, message, function () {
            openManagerPinModal(function (pin) {
                verifyManagerPin(pin, function (verifiedPin) {
                    var form = typeof formOrId === 'string'
                        ? document.getElementById(formOrId)
                        : formOrId;
                    if (!form) {
                        return;
                    }
                    setManagerPinOnForm(form, verifiedPin);
                    form.submit();
                });
            }, {
                title: 'Manager PIN',
                description: 'Enter the manager security PIN to confirm this action.',
                okLabel: 'Confirm'
            });
        });
    };

    document.querySelectorAll('.js-delete-database-backup').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var folder = btn.getAttribute('data-backup-folder') || '';
            if (!folder) {
                return;
            }
            var form = document.getElementById('delete_database_backup_form_' + folder.replace(/[^\w-]/g, '_'));
            if (!form) {
                form = document.createElement('form');
                form.id = 'delete_database_backup_form_' + folder.replace(/[^\w-]/g, '_');
                form.method = 'POST';
                form.action = <?= json_encode($settingsDestructiveBaseUrl) ?>;
                form.style.display = 'none';
                form.innerHTML =
                    '<input type="hidden" name="delete_database_backup" value="1">' +
                    '<input type="hidden" name="backup_folder" value="">';
                form.querySelector('[name=backup_folder]').value = folder;
                document.body.appendChild(form);
            }
            window.settingsConfirmDestructiveWithPin(
                'Delete backup',
                'Delete this backup permanently?',
                form
            );
        });
    });
})();
</script>
