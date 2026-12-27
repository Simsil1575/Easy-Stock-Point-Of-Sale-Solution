/**
 * One installed PWA window per machine (pairs with manifest launch_handler).
 */
(function () {
  'use strict';

  var isStandalone =
    window.matchMedia('(display-mode: standalone)').matches ||
    window.matchMedia('(display-mode: fullscreen)').matches ||
    window.matchMedia('(display-mode: minimal-ui)').matches ||
    window.navigator.standalone === true;

  if (!isStandalone) {
    return;
  }

  var LOCK_NAME = 'easy-stock-pwa-singleton';
  var STORAGE_LOCK_KEY = 'easy-stock-pwa-leader';
  var CHANNEL_NAME = 'easy-stock-pwa-instance';
  var HEARTBEAT_MS = 2000;
  var STALE_MS = 8000;

  var bc = typeof BroadcastChannel !== 'undefined' ? new BroadcastChannel(CHANNEL_NAME) : null;

  var tabId = sessionStorage.getItem('pwaTabId');
  if (!tabId) {
    tabId =
      typeof crypto !== 'undefined' && crypto.randomUUID
        ? crypto.randomUUID()
        : String(Date.now()) + '-' + Math.random().toString(36).slice(2);
    sessionStorage.setItem('pwaTabId', tabId);
  }

  function focusPrimaryWindow() {
    if (bc) {
      bc.postMessage({ type: 'focus' });
    }
    if (navigator.serviceWorker && navigator.serviceWorker.controller) {
      navigator.serviceWorker.controller.postMessage({ type: 'FOCUS_PWA_CLIENT' });
    } else if (navigator.serviceWorker && navigator.serviceWorker.ready) {
      navigator.serviceWorker.ready.then(function (reg) {
        if (reg.active) {
          reg.active.postMessage({ type: 'FOCUS_PWA_CLIENT' });
        }
      });
    }
  }

  function showDuplicateNotice() {
    if (document.getElementById('pwa-duplicate-notice')) {
      return;
    }
    var host = document.body || document.documentElement;
    var wrap = document.createElement('div');
    wrap.id = 'pwa-duplicate-notice';
    wrap.setAttribute('role', 'alert');
    wrap.style.cssText =
      'position:fixed;inset:0;z-index:2147483647;display:flex;align-items:center;justify-content:center;background:rgba(15,23,42,0.88);padding:1.5rem;font-family:system-ui,sans-serif;';
    wrap.innerHTML =
      '<div style="max-width:22rem;background:#fff;border-radius:12px;padding:1.5rem;text-align:center;box-shadow:0 25px 50px -12px rgba(0,0,0,0.35)">' +
      '<p style="margin:0 0 0.75rem;font-size:1rem;font-weight:600;color:#111827">POS is already open</p>' +
      '<p style="margin:0 0 1rem;font-size:0.875rem;color:#4b5563;line-height:1.4">Use the existing window from the taskbar. You may close this window.</p>' +
      '<button type="button" id="pwa-duplicate-focus-btn" style="padding:0.5rem 1rem;border:0;border-radius:8px;background:#0d9488;color:#fff;font-weight:600;cursor:pointer">Focus existing window</button>' +
      '</div>';
    host.appendChild(wrap);
    wrap.querySelector('#pwa-duplicate-focus-btn').addEventListener('click', focusPrimaryWindow);
  }

  function handleDuplicate() {
    focusPrimaryWindow();
    window.setTimeout(focusPrimaryWindow, 250);
    window.setTimeout(function () {
      try {
        window.close();
      } catch (e) {
        /* ignored */
      }
    }, 400);
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', showDuplicateNotice);
    } else {
      showDuplicateNotice();
    }
  }

  if (bc) {
    bc.onmessage = function (ev) {
      if (ev.data && ev.data.type === 'focus') {
        window.focus();
      }
    };
  }

  if (navigator.locks && typeof navigator.locks.request === 'function') {
    navigator.locks.request(LOCK_NAME, { mode: 'exclusive', ifAvailable: true }, function (lock) {
      if (!lock) {
        handleDuplicate();
        return;
      }
      return new Promise(function (resolve) {
        window.addEventListener('pagehide', resolve, { once: true });
      });
    });
    return;
  }

  function readLock() {
    try {
      var raw = localStorage.getItem(STORAGE_LOCK_KEY);
      return raw ? JSON.parse(raw) : null;
    } catch (e) {
      return null;
    }
  }

  function writeLock() {
    localStorage.setItem(STORAGE_LOCK_KEY, JSON.stringify({ id: tabId, ts: Date.now() }));
  }

  function isLockStale(lock) {
    return !lock || !lock.ts || Date.now() - lock.ts > STALE_MS;
  }

  function amLeader() {
    var lock = readLock();
    if (lock && lock.id === tabId) {
      return true;
    }
    if (isLockStale(lock)) {
      writeLock();
      lock = readLock();
      return lock && lock.id === tabId;
    }
    return false;
  }

  if (!amLeader()) {
    handleDuplicate();
    return;
  }

  writeLock();
  var heartbeat = window.setInterval(function () {
    if (amLeader()) {
      writeLock();
    }
  }, HEARTBEAT_MS);

  window.addEventListener('beforeunload', function () {
    window.clearInterval(heartbeat);
    var lock = readLock();
    if (lock && lock.id === tabId) {
      localStorage.removeItem(STORAGE_LOCK_KEY);
    }
  });
})();