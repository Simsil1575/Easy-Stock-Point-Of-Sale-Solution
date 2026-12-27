(function (global) {
    'use strict';

    var MAC_STORAGE_KEY = 'pos_terminal_mac';
    var NAME_STORAGE_KEY = 'pos_terminal_name';
    var DEVICE_ID_KEY = 'pos_device_id';
    var macPromise = null;

    function normalizeMac(mac) {
        if (!mac || typeof mac !== 'string') {
            return null;
        }
        var cleaned = mac.toUpperCase().replace(/[^0-9A-F]/g, '');
        if (cleaned.length !== 12) {
            return null;
        }
        return cleaned.match(/.{1,2}/g).join(':');
    }

    function isValidClientTerminalMac(mac) {
        if (!mac || typeof mac !== 'string') {
            return false;
        }
        var value = mac.trim().toUpperCase();
        if (/^UUID:[0-9A-F-]{36}$/.test(value)) {
            return true;
        }
        var hex = value.replace(/[^0-9A-F]/g, '');
        return hex.length === 12;
    }

    function getFallbackDeviceId() {
        try {
            var existing = localStorage.getItem(DEVICE_ID_KEY);
            if (existing && isValidClientTerminalMac(existing)) {
                return existing;
            }
            var uuid = 'UUID:' + (crypto.randomUUID ? crypto.randomUUID() : (
                'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                    var r = Math.random() * 16 | 0;
                    var v = c === 'x' ? r : (r & 0x3 | 0x8);
                    return v.toString(16);
                })
            ));
            localStorage.setItem(DEVICE_ID_KEY, uuid);
            return uuid;
        } catch (e) {
            var uuid = 'UUID:' + (crypto.randomUUID ? crypto.randomUUID() : (
                'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
                    var r = Math.random() * 16 | 0;
                    var v = c === 'x' ? r : (r & 0x3 | 0x8);
                    return v.toString(16);
                })
            ));
            return uuid.toUpperCase();
        }
    }

    function readStoredTerminalMac() {
        try {
            var cached = sessionStorage.getItem(MAC_STORAGE_KEY) || localStorage.getItem(MAC_STORAGE_KEY) || '';
            if (cached && isValidClientTerminalMac(cached)) {
                return cached;
            }
            if (cached) {
                sessionStorage.removeItem(MAC_STORAGE_KEY);
                localStorage.removeItem(MAC_STORAGE_KEY);
            }
            var deviceId = localStorage.getItem(DEVICE_ID_KEY) || '';
            if (deviceId && isValidClientTerminalMac(deviceId)) {
                return deviceId;
            }
        } catch (e) {
            // ignore
        }
        return '';
    }

    var qzSecurityConfigured = false;

    function getReceiptAssetBase() {
        var base = (typeof window !== 'undefined' && window.TERMINAL_API_BASE) ? window.TERMINAL_API_BASE : '';
        return base + 'receipt/';
    }

    // Same certificate signing as qzreceipt.php so QZ Tray skips the Allow prompt
    function ensureQzSecurity() {
        if (qzSecurityConfigured || typeof qz === 'undefined' || !qz.security) {
            return;
        }
        var assetBase = getReceiptAssetBase();

        qz.security.setCertificatePromise(function (resolve, reject) {
            fetch(assetBase + 'digital-certificate.txt', {
                cache: 'no-store',
                headers: { 'Content-Type': 'text/plain' }
            })
                .then(function (data) {
                    data.ok ? resolve(data.text()) : reject(data.text());
                })
                .catch(function (err) {
                    reject(err);
                });
        });

        qz.security.setSignatureAlgorithm('SHA512');
        qz.security.setSignaturePromise(function (toSign) {
            return function (resolve, reject) {
                fetch(assetBase + 'assets/signing/sign-message.php?request=' + encodeURIComponent(toSign), {
                    cache: 'no-store',
                    headers: { 'Content-Type': 'text/plain' }
                })
                    .then(function (data) {
                        data.ok ? resolve(data.text()) : reject(data.text());
                    })
                    .catch(function (err) {
                        reject(err);
                    });
            };
        });

        qzSecurityConfigured = true;
    }

    function withResolveTimeout(promise, ms, fallback) {
        return Promise.race([
            Promise.resolve(promise).then(function (v) { return v; }).catch(function () { return fallback; }),
            new Promise(function (resolve) {
                setTimeout(function () { resolve(fallback); }, ms);
            })
        ]);
    }

    function connectQzIfNeeded() {
        if (typeof qz === 'undefined' || !qz.websocket) {
            return Promise.reject(new Error('QZ Tray not loaded'));
        }
        ensureQzSecurity();
        if (qz.websocket.isActive()) {
            return Promise.resolve();
        }
        return qz.websocket.connect({ retries: 2, delay: 1 });
    }

    function detectMacFromQz() {
        return connectQzIfNeeded().then(function () {
            if (qz.networking && typeof qz.networking.device === 'function') {
                return qz.networking.device();
            }
            if (qz.networking && typeof qz.networking.devices === 'function') {
                return qz.networking.devices().then(function (devices) {
                    return devices && devices.length ? devices[0] : null;
                });
            }
            return null;
        }).then(function (device) {
            if (!device) {
                return null;
            }
            var mac = device.mac || device.macAddress || null;
            return normalizeMac(mac);
        });
    }

    function detectMacFromAndroid() {
        try {
            if (typeof AndroidDevice !== 'undefined' && typeof AndroidDevice.getMacAddress === 'function') {
                var mac = AndroidDevice.getMacAddress();
                return Promise.resolve(normalizeMac(mac));
            }
        } catch (e) {
            // ignore
        }
        return Promise.resolve(null);
    }

    function getTerminalMac() {
        if (macPromise) {
            return macPromise;
        }

        macPromise = Promise.resolve()
            .then(function () {
                return readStoredTerminalMac();
            })
            .then(function (cached) {
                if (cached) {
                    return cached;
                }
                return detectMacFromAndroid();
            })
            .then(function (mac) {
                if (mac) {
                    return mac;
                }
                return withResolveTimeout(detectMacFromQz(), 2500, null);
            })
            .then(function (mac) {
                if (!mac) {
                    mac = getFallbackDeviceId();
                }
                try {
                    sessionStorage.setItem(MAC_STORAGE_KEY, mac);
                    localStorage.setItem(MAC_STORAGE_KEY, mac);
                } catch (e) {
                    // ignore
                }
                return mac;
            })
            .catch(function () {
                var fallback = getFallbackDeviceId();
                try {
                    sessionStorage.setItem(MAC_STORAGE_KEY, fallback);
                    localStorage.setItem(MAC_STORAGE_KEY, fallback);
                } catch (e) {
                    // ignore
                }
                return fallback;
            });

        return macPromise;
    }

    function getCachedTerminalName() {
        try {
            return localStorage.getItem(NAME_STORAGE_KEY) || '';
        } catch (e) {
            return '';
        }
    }

    function setCachedTerminalName(name) {
        try {
            localStorage.setItem(NAME_STORAGE_KEY, name || '');
        } catch (e) {
            // ignore
        }
    }

    function fetchTerminalNameFromServer(mac) {
        var base = (typeof window !== 'undefined' && window.TERMINAL_API_BASE) ? window.TERMINAL_API_BASE : '';
        return fetch(base + 'get_terminal_settings.php?mac=' + encodeURIComponent(mac), {
            credentials: 'same-origin'
        })
            .then(function (response) { return response.json(); })
            .then(function (data) {
                if (data && data.success && data.terminal_name) {
                    setCachedTerminalName(data.terminal_name);
                    return data.terminal_name;
                }
                return getCachedTerminalName();
            })
            .catch(function () {
                return getCachedTerminalName();
            });
    }

    function getTerminalInfo() {
        return getTerminalMac().then(function (mac) {
            var cachedName = getCachedTerminalName();
            if (cachedName) {
                return { mac: mac, name: cachedName };
            }
            return fetchTerminalNameFromServer(mac).then(function (name) {
                return { mac: mac, name: name || '' };
            });
        });
    }

    function attachTerminalToPayload(payload) {
        payload = payload || {};
        var attach = getTerminalInfo().then(function (info) {
            var mac = info.mac || '';
            if (!isValidClientTerminalMac(mac)) {
                mac = readStoredTerminalMac() || getFallbackDeviceId();
            }
            payload.terminal_mac = mac;
            payload.terminal_name = info.name || getCachedTerminalName() || '';
            return payload;
        });
        return withResolveTimeout(attach, 4000, null).then(function (result) {
            if (result) {
                return result;
            }
            var mac = readStoredTerminalMac() || getFallbackDeviceId();
            payload.terminal_mac = mac;
            payload.terminal_name = getCachedTerminalName() || '';
            return payload;
        });
    }

    function prefillPaymentFormTerminalFields(form) {
        if (!form || typeof getTerminalInfo !== 'function') {
            return Promise.resolve();
        }
        return getTerminalInfo().then(function (info) {
            var macField = form.querySelector('#terminalMacField') || form.querySelector('[name="terminal_mac"]');
            var nameField = form.querySelector('#terminalNameField') || form.querySelector('[name="terminal_name"]');
            var mac = info.mac || '';
            if (!isValidClientTerminalMac(mac)) {
                try {
                    mac = localStorage.getItem(DEVICE_ID_KEY) || '';
                } catch (e) {
                    mac = '';
                }
            }
            if (macField && mac) {
                macField.value = mac;
            }
            if (nameField) {
                nameField.value = info.name || getCachedTerminalName() || nameField.value || '';
            }
        }).catch(function () {
            return undefined;
        });
    }

    function saveTerminalSettings(name) {
        return getTerminalMac().then(function (mac) {
            var base = (typeof window !== 'undefined' && window.TERMINAL_API_BASE) ? window.TERMINAL_API_BASE : '';
            return fetch(base + 'save_terminal_settings.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({
                    terminal_mac: mac,
                    terminal_name: name
                })
            }).then(function (response) { return response.json(); })
                .then(function (data) {
                    if (data && data.success) {
                        setCachedTerminalName(name);
                    }
                    return data;
                });
        });
    }

    global.getTerminalMac = getTerminalMac;
    global.getTerminalInfo = getTerminalInfo;
    global.attachTerminalToPayload = attachTerminalToPayload;
    global.saveTerminalSettings = saveTerminalSettings;
    global.setCachedTerminalName = setCachedTerminalName;
    global.getCachedTerminalName = getCachedTerminalName;
    global.prefillPaymentFormTerminalFields = prefillPaymentFormTerminalFields;
    global.isValidClientTerminalMac = isValidClientTerminalMac;
    global.getSyncTerminalForPayment = function getSyncTerminalForPayment() {
        var mac = readStoredTerminalMac() || getFallbackDeviceId();
        return {
            mac: mac,
            name: getCachedTerminalName() || '',
        };
    };
})(typeof window !== 'undefined' ? window : globalThis);