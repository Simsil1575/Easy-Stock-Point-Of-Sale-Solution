<?php
declare(strict_types=1);

if (!isset($_SESSION['user_id'], $_SESSION['username'], $_SESSION['role'])) {
    return;
}

if (empty($sidebarSwitchCanSwitch)) {
    return;
}

if (!isset($sidebarSwitchApiBase)) {
    $sidebarSwitchApiBase = '../';
}

$sidebarSwitchRoleLabel = htmlspecialchars(ucfirst((string) ($_SESSION['role'] ?? '')), ENT_QUOTES, 'UTF-8');
$sidebarSwitchCurrentUserId = (int) $_SESSION['user_id'];
$sidebarSwitchUsers = $sidebarSwitchUsers ?? [];
$switchEndpointJson = json_encode((string) $sidebarSwitchApiBase . 'switch_user.php', JSON_UNESCAPED_SLASHES);

if (!defined('SIDEBAR_USER_SWITCH_ASSETS')) {
    define('SIDEBAR_USER_SWITCH_ASSETS', true);
    ?>
    <style>
        #switchUserModal.modal-overlay {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.5);
            z-index: 10050;
            display: flex;
            align-items: center;
            justify-content: center;
            opacity: 0;
            visibility: hidden;
            transition: all 0.3s ease;
        }
        #switchUserModal.modal-overlay.active {
            opacity: 1;
            visibility: visible;
        }
        #switchUserModal .modal-content {
            background: white;
            border-radius: 1rem;
            max-width: 420px;
            width: 90%;
            max-height: 90vh;
            overflow-y: auto;
            transform: scale(0.9);
            transition: all 0.3s ease;
        }
        #switchUserModal.modal-overlay.active .modal-content {
            transform: scale(1);
        }
    </style>
    <?php
}
?>

<div id="switchUserModal" class="modal-overlay" role="dialog" aria-modal="true" aria-labelledby="switchUserModalTitle" onclick="if (event.target === this) { closeSwitchUserModal(); }">
    <div class="modal-content">
        <div class="p-6">
            <div class="flex items-center justify-between mb-4">
                <h3 id="switchUserModalTitle" class="text-xl font-bold text-gray-800">Switch user</h3>
                <button type="button" onclick="closeSwitchUserModal()" class="text-gray-400 hover:text-gray-600" aria-label="Close">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>
            <p class="text-gray-500 text-sm mb-5">Sign in as another <?= $sidebarSwitchRoleLabel ?> on this device. Enter that user&apos;s password to continue.</p>

            <form id="switchUserForm" onsubmit="submitSwitchUser(event)" autocomplete="off">
                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1" for="switchUserSelect">User</label>
                    <select id="switchUserSelect" name="user_id" required class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500">
                        <option value="">Select user…</option>
                        <?php foreach ($sidebarSwitchUsers as $switchUserRow):
                            $uid = (int) ($switchUserRow['id'] ?? 0);
                            if ($uid === $sidebarSwitchCurrentUserId) {
                                continue;
                            }
                            $uname = htmlspecialchars((string) ($switchUserRow['username'] ?? ''), ENT_QUOTES, 'UTF-8');
                            ?>
                            <option value="<?= $uid ?>"><?= $uname ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-4">
                    <label class="block text-sm font-medium text-gray-700 mb-1" for="switchUserPassword">Password</label>
                    <input type="password" id="switchUserPassword" name="password" required autocomplete="current-password" class="w-full px-3 py-2 border border-gray-300 rounded-lg focus:ring-2 focus:ring-teal-500 focus:border-teal-500" placeholder="Enter password">
                </div>
                <p id="switchUserError" class="text-sm text-red-600 mb-4 hidden" role="alert"></p>
                <div class="flex gap-3 justify-end">
                    <button type="button" onclick="closeSwitchUserModal()" class="px-4 py-2 text-sm font-medium text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-50">Cancel</button>
                    <button type="submit" id="switchUserSubmit" class="px-4 py-2 text-sm font-medium text-white bg-teal-600 rounded-lg hover:bg-teal-700 focus:ring-2 focus:ring-teal-500 focus:ring-offset-2">Switch user</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    if (window.__sidebarSwitchUserWired) {
        return;
    }
    window.__sidebarSwitchUserWired = true;
    window.SWITCH_USER_ENDPOINT = <?= $switchEndpointJson ?>;

    window.openSwitchUserModal = function () {
        var modal = document.getElementById('switchUserModal');
        if (!modal) {
            return;
        }
        var err = document.getElementById('switchUserError');
        var pwd = document.getElementById('switchUserPassword');
        var form = document.getElementById('switchUserForm');
        if (err) {
            err.classList.add('hidden');
            err.textContent = '';
        }
        if (pwd) {
            pwd.value = '';
        }
        if (form) {
            form.reset();
        }
        modal.classList.add('active');
        setTimeout(function () {
            var sel = document.getElementById('switchUserSelect');
            if (sel && sel.options.length > 1) {
                sel.selectedIndex = 1;
            }
            if (pwd) {
                pwd.focus();
            }
        }, 100);
    };

    window.closeSwitchUserModal = function () {
        var modal = document.getElementById('switchUserModal');
        if (modal) {
            modal.classList.remove('active');
        }
    };

    window.submitSwitchUser = function (event) {
        event.preventDefault();
        var selectEl = document.getElementById('switchUserSelect');
        var pwdEl = document.getElementById('switchUserPassword');
        var errEl = document.getElementById('switchUserError');
        var submitBtn = document.getElementById('switchUserSubmit');
        if (!selectEl || !pwdEl || !submitBtn) {
            return;
        }
        if (errEl) {
            errEl.classList.add('hidden');
            errEl.textContent = '';
        }
        submitBtn.disabled = true;
        var originalLabel = submitBtn.textContent;
        submitBtn.textContent = 'Switching…';

        fetch(window.SWITCH_USER_ENDPOINT, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({
                user_id: selectEl.value,
                password: pwdEl.value
            })
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                });
            })
            .then(function (result) {
                if (!result.data || !result.data.ok) {
                    var msg = (result.data && result.data.error) ? result.data.error : 'Could not switch user';
                    if (errEl) {
                        errEl.textContent = msg;
                        errEl.classList.remove('hidden');
                    }
                    return;
                }
                if (result.data.unchanged) {
                    closeSwitchUserModal();
                    return;
                }
                window.location.reload();
            })
            .catch(function () {
                if (errEl) {
                    errEl.textContent = 'Network error. Please try again.';
                    errEl.classList.remove('hidden');
                }
            })
            .finally(function () {
                submitBtn.disabled = false;
                submitBtn.textContent = originalLabel;
            });
    };

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeSwitchUserModal();
        }
    });
})();
</script>