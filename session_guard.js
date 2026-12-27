(function () {
  'use strict';

  var STORAGE_KEY = 'pos_browser_session';

  function normalizePath(pathname) {
    var path = (pathname || '/').replace(/\\/g, '/');
    path = path.replace(/\/+$/, '');
    return path === '' ? '/' : path;
  }

  function isPublicPage() {
    var path = normalizePath(window.location.pathname).toLowerCase();
    var parts = path.split('/').filter(Boolean);
    var base = parts[parts.length - 1] || '';
    if (path === '/' || base === 'index.php' || base === 'index') {
      return true;
    }
    if (base === 'logout.php' || base === 'logout') {
      return true;
    }
    if (parts[0] === 'resetpass') {
      return true;
    }
    return false;
  }

  function getAppBaseUrl() {
    var src = '';
    if (document.currentScript && document.currentScript.src) {
      src = document.currentScript.src;
    }
    if (!src) {
      var nodes = document.getElementsByTagName('script');
      for (var i = 0; i < nodes.length; i++) {
        var file = nodes[i].src || '';
        if (file.indexOf('session_guard.js') !== -1 || file.indexOf('navigation.js') !== -1) {
          src = file;
          if (file.indexOf('session_guard.js') !== -1) {
            break;
          }
        }
      }
    }
    if (src) {
      return src.replace(/\/[^/]+$/, '/');
    }
    var origin = window.location.origin || (window.location.protocol + '//' + window.location.host);
    return origin + '/';
  }

  function clearLoggedInFlag() {
    try {
      sessionStorage.removeItem(STORAGE_KEY);
    } catch (_) {}
  }

  function markLoggedIn() {
    try {
      sessionStorage.setItem(STORAGE_KEY, '1');
    } catch (_) {}
  }

  function hasLoggedInFlag() {
    try {
      return sessionStorage.getItem(STORAGE_KEY) === '1';
    } catch (_) {
      return false;
    }
  }

  function stripLoggedInParam() {
    try {
      var params = new URLSearchParams(window.location.search);
      if (params.get('logged_in') !== '1') {
        return;
      }
      params.delete('logged_in');
      var query = params.toString();
      var nextUrl = window.location.pathname + (query ? '?' + query : '') + window.location.hash;
      history.replaceState({}, '', nextUrl);
    } catch (_) {}
  }

  function redirectToLogout() {
    window.location.replace(getAppBaseUrl() + 'logout.php?reason=browser_closed');
  }

  if (isPublicPage()) {
    clearLoggedInFlag();
    return;
  }

  var params = new URLSearchParams(window.location.search);
  if (params.get('logged_in') === '1') {
    markLoggedIn();
    stripLoggedInParam();
    return;
  }

  if (!hasLoggedInFlag()) {
    redirectToLogout();
    return;
  }

  markLoggedIn();
})();
