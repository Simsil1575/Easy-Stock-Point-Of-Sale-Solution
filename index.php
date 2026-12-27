<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/userdb_fingerprint_helpers.php';
require_once __DIR__ . '/activation_helper.php';

$loginUri = strtok($_SERVER['REQUEST_URI'] ?? '/', '?') ?: '/';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['activate_software'])) {
    $submittedKey = trim((string) ($_POST['key'] ?? ''));
    $csrfToken = $_POST['csrf_token'] ?? '';
    $result = activateKey($submittedKey, $csrfToken);
    if (!empty($result['success'])) {
        header('Location: ' . $loginUri . '?activated=1');
    } else {
        $_SESSION['activation_error_message'] = (string) ($result['message'] ?? 'Activation failed.');
        header('Location: ' . $loginUri . '?activation_failed=1');
    }
    exit();
}

// If user is already logged in, redirect to appropriate home page
if ($_SERVER["REQUEST_METHOD"] == "GET" && isset($_SESSION['user_id']) && isset($_SESSION['role'])) {
    $role = strtolower($_SESSION['role']);
    if ($role === 'admin') {
        header("Location: admin/home");
        exit();
    } elseif ($role === 'manager') {
        header("Location: manager/home");
        exit();
    } elseif ($role === 'waitress') {
        header("Location: waitress/home");
        exit();
    } elseif ($role === 'hubbly') {
        header("Location: hubbly/home");
        exit();
    } else {
        header("Location: home");
        exit();
    }
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = $_POST['username'];
    $password = md5($_POST['password']); // Use MD5 hashing
    $userType = $_POST['userType'];

    try {
        // Connect to user database using absolute path
        $db_file = realpath(dirname(__FILE__) . '/user.db');
        $userDb = new PDO("sqlite:$db_file");
        $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        
        // Prepare SQL statement to prevent SQL injection
        $stmt = $userDb->prepare("SELECT id, username, password_hash, role FROM users WHERE username = :username AND role = :role");
        $stmt->execute([
            ':username' => $username,
            ':role' => $userType
        ]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            // Verify the MD5 hashed password
            if ($password === $user['password_hash']) {
                // Connect to POS database using absolute path
                $pos_db_file = realpath(dirname(__FILE__) . '/pos.db');
                $posDb = new PDO("sqlite:$pos_db_file");
                $posDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

                session_regenerate_id(true);

                // Record login in POS database
                $logStmt = $posDb->prepare("INSERT INTO user_log (user_id, action_type) VALUES (:username, 'login')");
                $logStmt->execute([':username' => $user['username']]);

                app_refresh_trusted_offset_if_needed(true);

                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['username'];
                $_SESSION['role'] = $user['role'];
                
                // Ensure session is written before redirect
                session_write_close();
                
                // Redirect based on role with absolute paths
                if ($user['role'] === 'admin') {
                    header("Location: admin/home?logged_in=1");
                } elseif ($user['role'] === 'manager') {
                    header("Location: manager/home?logged_in=1");
                } elseif ($user['role'] === 'waitress') {
                    header("Location: waitress/home?logged_in=1");
                } elseif ($user['role'] === 'hubbly') {
                    header("Location: hubbly/home?logged_in=1");
                } else {
                    header("Location: home?logged_in=1");
                }
                exit();
            } else {
                $error_message = "Invalid Password!";
                header("Location: " . strtok($_SERVER["REQUEST_URI"], '?') . "?error=" . urlencode($error_message));
                exit();
            }
        } else {
            $error_message = "Invalid Username/Password!!";
            header("Location: " . strtok($_SERVER["REQUEST_URI"], '?') . "?error=" . urlencode($error_message));
            exit();
        }
    } catch(PDOException $e) {
        $error_message = "Database error: " . $e->getMessage();
        header("Location: " . strtok($_SERVER["REQUEST_URI"], '?') . "?error=" . urlencode($error_message));
        exit();
    }
}

// Check if there are any waitress / hubbly accounts in the database
$has_waitress_accounts = false;
$has_hubbly_accounts = false;
$has_fingerprint_enrolled = false;
try {
    $db_file = realpath(dirname(__FILE__) . '/user.db');
    $userDb = new PDO("sqlite:$db_file");
    $userDb->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    
    $waitressCheckStmt = $userDb->prepare("SELECT COUNT(*) as count FROM users WHERE role = 'waitress'");
    $waitressCheckStmt->execute();
    $waitressResult = $waitressCheckStmt->fetch(PDO::FETCH_ASSOC);
    $has_waitress_accounts = ($waitressResult['count'] > 0);

    $hubblyCheckStmt = $userDb->prepare("SELECT COUNT(*) as count FROM users WHERE role = 'hubbly'");
    $hubblyCheckStmt->execute();
    $hubblyResult = $hubblyCheckStmt->fetch(PDO::FETCH_ASSOC);
    $has_hubbly_accounts = ((int) ($hubblyResult['count'] ?? 0) > 0);

    userdb_ensure_fingerprint_columns($userDb);
    $has_fingerprint_enrolled = true;
} catch (PDOException $e) {
    $has_waitress_accounts = false;
    $has_hubbly_accounts = false;
    $has_fingerprint_enrolled = true;
}

$softwareActivated = isActivated();
$activationCsrfToken = generateActivationCSRFToken();
$activationErrorMessage = null;
if (!empty($_SESSION['activation_error_message'])) {
    $activationErrorMessage = (string) $_SESSION['activation_error_message'];
    unset($_SESSION['activation_error_message']);
} elseif (isset($_GET['activation_error'])) {
    $activationErrorMessage = (string) $_GET['activation_error'];
}
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1.0, user-scalable=no">
    <title>Easy Stock POS - Namibian Pub & Tuckshop Management Solution</title>
    <meta name="description" content="Streamline your Namibian pub, lounge, bar, tuckshop, or festival stall with Easy Stock's Point of Sale software. Manage inventory, process sales, and boost your business performance.">
    <meta property="og:title" content="Easy Stock POS - Namibian Pub & Tuckshop Management Solution">
    <meta property="og:description" content="Streamline your Namibian pub, lounge, bar, tuckshop, or festival stall with Easy Stock's Point of Sale software. Manage inventory, process sales, and boost your business performance.">
    <meta property="og:image" content="https://example.com/tate-sebby-pos-og-image.jpg">
    <meta property="og:url" content="https://www.tatesebbypos.com">
    <link rel="icon" type="image/x-icon" href="favicon.ico">
    <meta charset="UTF-8">
    <title>POS Solution</title>
    <script src="session_guard.js?v=bc2"></script>
    <script src="navigation.js?v=bc2"></script>
    <script src="src/howler.min.js" defer></script>
    <!-- Chart.js moved to home.php and dashboard pages where it's actually used -->
    <script src="admin/inbox.js" defer></script>
    <meta name="google" content="notranslate">
    <link rel="icon" href="logo.png" type="image/png">
    <link rel="stylesheet" href="src/font-awesome/css/all.min.css">
    <script src="3.4.16"></script>
    <script type="application/ld+json">
    {
      "@context": "https://schema.org",
      "@type": "SoftwareApplication",
      "name": "Easy Stock POS",
      "applicationCategory": "BusinessApplication",
      "operatingSystem": "All",
      "offers": {
        "@type": "Offer",
        "price": "499.99",
        "priceCurrency": "NAD"
      },
      "description": "Point of Sale software for Namibian pubs, lounges, bars, tuckshops, and festival stalls."
    }
    </script>
    
    <!-- PWA Meta Tags -->
    <meta name="theme-color" content="#ffffff">
    <meta name="description" content="Point of Sale Solution">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="POS Solution">
    
    <!-- PWA Icons -->
    <link rel="icon" href="/favicon.ico" type="image/x-icon">
    <link rel="apple-touch-icon" href="/icon512_rounded.png">
    <link rel="apple-touch-icon" sizes="152x152" href="/icon512_rounded.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/icon512_rounded.png">
    <link rel="apple-touch-icon" sizes="167x167" href="/icon512_rounded.png">
    
    <!-- PWA Manifest -->
    <link rel="manifest" href="/manifest.json" type="application/manifest+json">
    <?php require_once __DIR__ . '/includes/pwa_single_instance_script.php'; ?>

    <!-- PWA Service Worker Registration and Install Prompt Script -->
    <script>
        // Global variable to store the deferred prompt
        let deferredPrompt = null;
        let isInstalled = false;

        // Detect if app is already running in standalone / installed mode
        if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true) {
            isInstalled = true;
            console.log('[PWA] App is already installed');
        }

        // Register Service Worker for all modes (browser + installed) - required for installability
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', () => {
                navigator.serviceWorker.register('/service-worker.js', { scope: '/' })
                    .then(registration => {
                        console.log('[PWA] Service Worker registered:', registration.scope);

                        // Wait for service worker to be activated
                        if (registration.installing) {
                            registration.installing.addEventListener('statechange', function() {
                                if (this.state === 'activated') {
                                    console.log('[PWA] Service Worker activated');
                                    registration.update();
                                }
                            });
                        } else if (registration.waiting) {
                            registration.waiting.postMessage({ type: 'SKIP_WAITING' });
                        } else if (registration.active) {
                            console.log('[PWA] Service Worker already active');
                            if (registration.active.state === 'activated') {
                                console.log('[PWA] Service Worker is controlling the page');
                            }
                        }

                        // Listen for updates
                        registration.addEventListener('updatefound', () => {
                            const newWorker = registration.installing;
                            if (!newWorker) return;
                            newWorker.addEventListener('statechange', () => {
                                if (newWorker.state === 'activated') {
                                    console.log('[PWA] New Service Worker activated');
                                }
                            });
                        });

                        // Periodic update check
                        setInterval(() => {
                            registration.update();
                        }, 60000);
                    })
                    .catch(error => {
                        console.error('[PWA] Service Worker registration failed:', error);
                    });
            });
        }

        // Handle beforeinstallprompt event - Android Chrome install prompt
        window.addEventListener('beforeinstallprompt', (e) => {
            console.log('[PWA] beforeinstallprompt event fired');
            // Prevent the mini-infobar from appearing (per https://web.dev/articles/customize-install#criteria)
            e.preventDefault();
            // Stash the event so it can be triggered later
            deferredPrompt = e;

            console.log('[PWA] PWA can be installed - prompt available');

            // Show custom install button using Tailwind-styled UI
            const installBtn = document.getElementById('pwaInstallButton');
            if (installBtn) {
                installBtn.classList.remove('hidden');
                installBtn.classList.add('inline-flex');
            }
        });

        // Handle app installed event
        window.addEventListener('appinstalled', () => {
            console.log('[PWA] PWA was installed');
            deferredPrompt = null;
            isInstalled = true;

            const installBtn = document.getElementById('pwaInstallButton');
            if (installBtn) {
                installBtn.classList.add('hidden');
            }
        });

        // Function to trigger install prompt programmatically for the custom button
        function installPWA() {
            if (deferredPrompt) {
                deferredPrompt.prompt();
                deferredPrompt.userChoice.then((choiceResult) => {
                    if (choiceResult.outcome === 'accepted') {
                        console.log('[PWA] User accepted the install prompt');
                    } else {
                        console.log('[PWA] User dismissed the install prompt');
                    }
                    deferredPrompt = null;

                    const installBtn = document.getElementById('pwaInstallButton');
                    if (installBtn) {
                        installBtn.classList.add('hidden');
                    }
                });
            } else {
                console.log('[PWA] Install prompt not available');
            }
        }

        // Expose install function globally for the inline button handler
        window.installPWA = installPWA;
    </script>
    
    <?php $kbAssetPrefix = ''; $kbPart = 'styles'; include __DIR__ . '/includes/kioskboard_payment.php'; ?>

    <style>
        body {
            -webkit-user-select: none; /* Safari */
            -ms-user-select: none; /* IE 10 and IE 11 */
            user-select: none; /* Standard syntax */
        }
        img {
            -webkit-user-drag: none;
            -khtml-user-drag: none;
            -moz-user-drag: none;
            -o-user-drag: none;
            user-drag: none;
        }

        /* Login: keep branding + original form width; shift left for side keyboard */
        body.pos-kb-side-active #loginPageRow {
            padding-right: var(--pos-kb-side-width, 340px);
            box-sizing: border-box;
            transition: padding-right 0.2s ease;
        }
        body.pos-kb-side-active #loginBrandSection,
        body.pos-kb-side-active #loginFormColumn {
            flex-shrink: 0;
        }
        body.pos-kb-bottom-active #loginFormColumn {
            padding-bottom: 12rem;
        }
    </style>
</head>
<body class="font-sans bg-gray-100">
    <!-- Inbox Notification Container -->
    <div id="inbox-notification" class="fixed bottom-4 right-4 z-50 hidden">
        <div class="rounded-lg bg-white p-4 shadow-lg ring-1 ring-slate-200 max-w-sm">
            <div class="flex items-start gap-3">
                <div class="flex h-8 w-8 items-center justify-center rounded-full bg-primary/10">
                    <i data-lucide="message-square" class="h-4 w-4 text-primary"></i>
                </div>
                <div class="flex-1">
                    <p class="text-sm font-medium text-slate-900">New AI Insight</p>
                    <p class="text-sm text-slate-500 inbox-message"></p>
                    <div class="mt-2 flex items-center gap-2">
                        <a href="admin/inbox" class="text-xs text-primary hover:text-primary/80">View in Inbox</a>
                        <button class="text-xs text-slate-400 hover:text-slate-500 close-notification">Dismiss</button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <main>
        <section id="hero" class="relative text-black">
            <div class="absolute inset-0 z-0">
  
            </div>
            
            <header class="relative z-80">
                <nav class="container mx-auto px-8 py-3 flex justify-between items-center">
                    <div class="flex items-center">
                        <div class="h-16 w-auto md:h-20 lg:h-24"></div>
                    </div>
                    <div class="hidden md:flex items-center space-x-4">
                        <a href="#features" class="text-sm font-medium text-gray-700 hover:text-gray-900">Features</a>
                        <a href="#pricing" class="text-sm font-medium text-gray-700 hover:text-gray-900">Pricing</a>
                        <a href="#contact" class="text-sm font-medium text-gray-700 hover:text-gray-900">Requirements</a>
                        <a href="#cta" class="text-sm font-medium text-gray-700 hover:text-gray-900">Contact</a>

                        <!-- Tailwind-styled PWA install button (shown only when installable) -->
                        <button
                            id="pwaInstallButton"
                            type="button"
                            onclick="window.installPWA()"
                            class="hidden ml-4 inline-flex items-center gap-2 rounded-full bg-teal-600 px-4 py-1.5 text-sm font-semibold text-white shadow-sm ring-1 ring-teal-500/60 hover:bg-teal-500 hover:ring-teal-400 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-teal-500 transition"
                        >
                            <svg class="h-4 w-4" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M10 3v10m0 0-3.5-3.5M10 13l3.5-3.5M4 16h12" />
                            </svg>
                            <span>Install app</span>
                        </button>
                    </div>
                    <div class="md:hidden">
                        <button id="menu-toggle" class="text-gray-700 focus:outline-none">
                            <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16m-7 6h7"></path>
                            </svg>
                        </button>
                    </div>
                </nav>
                <div id="mobile-menu" class="hidden md:hidden">
                    <a href="#features" class="block py-2 px-4 text-sm hover:bg-gray-700">Features</a>
                    <a href="#pricing" class="block py-2 px-4 text-sm hover:bg-gray-700">Pricing</a>
                    <a href="#contact" class="block py-2 px-4 text-sm hover:bg-gray-700">Requirements</a>
                    <a href="#cta" class="block py-2 px-4 text-sm hover:bg-gray-700">Contact</a>
                </div>
            </header>
<div class="container mx-auto px-2 sm:px-4 lg:px-6 relative z-10 flex justify-center py-10 sm:py-17">
    <div class="max-w-full sm:max-w-7xl mx-auto">
                    <div id="loginPageRow" class="flex flex-col md:flex-row items-center justify-center md:space-x-8">
                    <div id="loginBrandSection" class="w-full md:w-1/3 text-center md:text-left">
    <h1 class="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-bold mb-4 leading-tight text-gray-600">
        <i class="fa-solid fa-cube fa-bounce"></i>
    </h1>

    <h1 class="text-2xl sm:text-3xl md:text-4xl lg:text-5xl font-bold mb-4 leading-tight text-gray-600">
        Easy Stock Management System
    </h1>

    <p class="text-base sm:text-lg mb-8 max-w-xl text-gray-700">
        Smart Inventory Stronger Businesses! Our stock management system is designed to help small and medium-sized enterprises (SMEs) 
    </p>

    <?php
    // Get server IP address
    $serverIP = $_SERVER['SERVER_ADDR'] ?? 'localhost';
    // If SERVER_ADDR is localhost or 127.0.0.1, try to get the actual IP
    if ($serverIP === '127.0.0.1' || $serverIP === '::1' || empty($serverIP)) {
        // Try to get the actual network IP
        $hostname = gethostname();
        $serverIP = gethostbyname($hostname);
        // If still localhost, use HTTP_HOST
        if ($serverIP === '127.0.0.1' || $serverIP === $hostname) {
            $serverIP = $_SERVER['HTTP_HOST'] ?? 'localhost';
        }
    }

    // Construct the URL (use http:// if not HTTPS)
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
    $serverURL = $protocol . $serverIP;

    // Generate QR code URL using free QR code API
    $qrCodeURL = 'qr_code.php?size=120&data=' . urlencode($serverURL);
    ?>

    <div class="hidden md:flex items-center gap-4 mt-10 mb-4">
        <!-- QR + URL hidden until internet is available -->
        <div id="qrCodeSection" class="hidden flex-col items-center" aria-hidden="true">
            <img id="qrCodeImage"
                 src="<?php echo htmlspecialchars($qrCodeURL); ?>"
                 alt="QR Code - <?php echo htmlspecialchars($serverURL); ?>"
                 class="w-24 h-24 border-2 border-gray-300 rounded-lg p-1 bg-white shadow-sm"
                 loading="eager">
            <p class="text-xs text-gray-500 mt-1 break-all max-w-[120px]"><?php echo htmlspecialchars($serverURL); ?></p>
        </div>
        <span class="inline-block bg-teal-300 text-teal-900 font-semibold px-3 py-1 rounded shadow text-xs uppercase tracking-wider">
            <i class="fas fa-cube mr-1 text-teal-600"></i> Version 10
        </span>
    </div>
    <script>
    (function () {
        var section = document.getElementById('qrCodeSection');
        var img = document.getElementById('qrCodeImage');
        if (!section || !img) return;

        var qrReady = false;

        function hideQrSection() {
            section.classList.add('hidden');
            section.classList.remove('flex');
            section.setAttribute('aria-hidden', 'true');
        }

        function showQrSection() {
            if (!qrReady || !navigator.onLine) {
                hideQrSection();
                return;
            }
            section.classList.remove('hidden');
            section.classList.add('flex');
            section.setAttribute('aria-hidden', 'false');
        }

        function reloadQrImage() {
            qrReady = false;
            hideQrSection();
            if (!navigator.onLine) return;
            var base = img.getAttribute('src').split('&_t=')[0];
            img.src = base + '&_t=' + Date.now();
        }

        img.addEventListener('load', function () {
            qrReady = true;
            showQrSection();
        });
        img.addEventListener('error', function () {
            qrReady = false;
            hideQrSection();
        });

        window.addEventListener('offline', hideQrSection);
        window.addEventListener('online', reloadQrImage);

        if (!navigator.onLine) {
            hideQrSection();
        } else if (img.complete && img.naturalWidth > 0) {
            qrReady = true;
            showQrSection();
        }
    })();
    </script>
</div>

                        <!-- Login Form Section -->
                        <div id="loginFormColumn" class="flex flex-col justify-center w-full md:w-1/2 px-2 sm:px-4 lg:px-8">
    
                    
                            <div class="mt-10 sm:mx-auto sm:w-full sm:max-w-sm bg-gray-250 rounded-xl p-2">
                    
                    
                                <?php if (!$softwareActivated): ?>
                                <?php if ($activationErrorMessage !== null && $activationErrorMessage !== ''): ?>
                                    <div id="errorAlert" class="mb-4 bg-red-600 text-white px-4 py-3 rounded-lg flex items-start gap-3" role="alert">
                                        <i class="fas fa-exclamation-triangle mt-0.5 shrink-0"></i>
                                        <span class="flex-1 break-words text-sm leading-snug"><?php echo htmlspecialchars($activationErrorMessage); ?></span>
                                        <i class="fas fa-times cursor-pointer shrink-0 mt-0.5" onclick="document.getElementById('errorAlert').style.display='none'"></i>
                                    </div>
                                <?php endif; ?>
                                <form id="activationForm" class="space-y-6" method="POST" action="<?php echo htmlspecialchars($loginUri); ?>" autocomplete="off">
                                    <input type="hidden" name="activate_software" value="1">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($activationCsrfToken); ?>">
                                    <p class="text-sm text-gray-600">Enter your activation key to use Easy Stock POS.</p>
                                    <div>
                                        <label for="activation_key" class="block text-sm/6 font-medium text-black">Activation key</label>
                                        <div class="mt-2 relative kioskboard-input-wrap">
                                            <input type="text" id="activation_key" name="key" required autocomplete="off" maxlength="64"
                                                   placeholder="Enter your activation key"
                                                   class="block w-full rounded-lg bg-gray-200 pl-10 pr-10 py-2 text-base text-black outline outline-1 -outline-offset-1 outline-gray-300 placeholder:text-gray-400 focus:outline-2 focus:-outline-offset-2 focus:outline-gray-300 transition duration-200 sm:text-sm/6">
                                            <i class="fas fa-key absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                                        </div>
                                    </div>
                                    <button type="submit"
                                            class="flex w-full items-center justify-center rounded-lg border-2 border-gray-400 bg-transparent px-4 py-2.5 text-sm/6 font-semibold text-gray-700 hover:border-gray-600 hover:text-gray-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-300 transition duration-200">
                                        <i class="fas fa-unlock-alt mr-2"></i>Activate
                                    </button>
                                </form>
                                <?php else: ?>

                                <?php if (isset($_GET['activated'])): ?>
                                    <div class="mb-4 px-4 py-3 rounded-lg border border-gray-300 bg-gray-200 text-sm text-gray-800" role="status">
                                        Software activated. You can sign in below.
                                    </div>
                                <?php endif; ?>

                                <div class="mb-8 grid grid-cols-2 sm:flex sm:justify-center gap-2 sm:gap-4 sm:space-x-0">
                                    <?php if ($has_hubbly_accounts): ?>
                                    <button id="hubblyBtn" type="button" class="user-role-btn w-full sm:w-28 px-2 sm:px-3 py-2 sm:py-1.5 flex items-center justify-between border-2 border-transparent bg-white rounded-xl shadow-md hover:shadow-lg scale-100 transition-all duration-100">
                                        <div class="flex items-center">
                                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100" class="w-5 h-5 sm:w-6 sm:h-6 mr-1 sm:mr-2 flex-shrink-0 text-gray-500" width="100%" height="100%" aria-hidden="true" fill="currentColor" stroke="currentColor">
                                              <!-- Charcoal Tray & Top Bowl -->
                                              <path d="M44,15 L56,15 L58,8 L42,8 Z" fill="currentColor" stroke="none"/>
                                              <ellipse cx="50" cy="15" rx="12" ry="3" fill="currentColor" stroke="none" opacity="0.75"/>
                                              <ellipse cx="50" cy="8" rx="8" ry="2" fill="currentColor" stroke="none"/>

                                              <!-- Upper Stem / Shaft -->
                                              <rect x="48" y="15" width="4" height="25" fill="currentColor" stroke="none" opacity="0.65"/>
                                              
                                              <!-- Decorative Stem Ornaments -->
                                              <circle cx="50" cy="22" r="4" fill="currentColor" stroke="none" opacity="0.85"/>
                                              <circle cx="50" cy="32" r="5" fill="currentColor" stroke="none" opacity="0.85"/>

                                              <!-- Heart / Base Ring Connection -->
                                              <path d="M42,40 L58,40 L55,45 L45,45 Z" fill="currentColor" stroke="none" opacity="0.75"/>

                                              <!-- Water Base (Glass Vase) -->
                                              <path d="M45,45 L55,45 L68,75 A18,18 0 0,1 32,75 Z" fill="currentColor" stroke="none" opacity="0.45"/>
                                              <!-- Water Level Inside Vase -->
                                              <path d="M35,68 Q50,66 65,68 L67,73 A18,18 0 0,1 33,73 Z" fill="currentColor" stroke="none" opacity="0.2"/>
                                              
                                              <!-- Hose Grommet / Port -->
                                              <path d="M43,42 L35,46 L37,49 L44,44 Z" fill="currentColor" stroke="none" opacity="0.85"/>

                                              <!-- Flexible Hose Pipe -->
                                              <path d="M36,48 C20,55 15,75 28,85 C38,92 52,90 60,82" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round"/>

                                              <!-- Hose Handle & Mouthpiece -->
                                              <g transform="translate(60,82) rotate(-30)">
                                                <rect x="-3" y="0" width="6" height="20" rx="2" fill="currentColor" stroke="none" opacity="0.85"/>
                                                <path d="M-1,20 L1,20 L2,25 L-2,25 Z" fill="currentColor" stroke="none"/>
                                              </g>

                                              <!-- Purge Valve -->
                                              <circle cx="56" cy="43" r="2" fill="currentColor" stroke="none" opacity="0.85"/>

                                              <!-- Rising Smoke Clouds -->
                                              <path d="M25,25 A5,5 0 0,1 35,25 A5,5 0 0,1 40,32 A4,4 0 0,1 32,35 A5,5 0 0,1 25,25 Z" fill="currentColor" stroke="none" opacity="0.2"/>
                                              <path d="M60,18 A6,6 0 0,1 72,20 A6,6 0 0,1 75,28 A5,5 0 0,1 65,30 A6,6 0 0,1 60,18 Z" fill="currentColor" stroke="none" opacity="0.15"/>
                                            </svg>
                                            <span class="text-xs font-semibold text-gray-700">Hubbly</span>
                                        </div>
                                        <div class="checkmark opacity-0 transition-opacity duration-100">
                                            <svg class="w-3 h-3 sm:w-4 sm:h-4 text-teal-500" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/>
                                            </svg>
                                        </div>
                                    </button>
                                    <?php endif; ?>
                                    <?php if ($has_waitress_accounts): ?>
                                    <button id="waitressBtn" type="button" class="user-role-btn w-full sm:w-28 px-2 sm:px-3 py-2 sm:py-1.5 flex items-center justify-between border-2 border-transparent bg-white rounded-xl shadow-md hover:shadow-lg scale-100 transition-all duration-100">
                                        <div class="flex items-center">
                                            <i class="fas fa-user-circle text-base sm:text-xl text-gray-500 mr-1 sm:mr-2"></i>
                                            <span class="text-xs font-semibold text-gray-700">Waitress</span>
                                        </div>
                                        <div class="checkmark opacity-0 transition-opacity duration-100">
                                            <svg class="w-3 h-3 sm:w-4 sm:h-4 text-teal-400" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/>
                                            </svg>
                                        </div>
                                    </button>
                                    <?php endif; ?>
                                    <button id="cashierBtn" type="button" class="user-role-btn w-full sm:w-28 px-2 sm:px-3 py-2 sm:py-1.5 flex items-center justify-between border-2 border-transparent bg-white rounded-xl shadow-md hover:shadow-lg scale-100 transition-all duration-100">
                                        <div class="flex items-center">
                                            <i class="fas fa-user-tag text-base sm:text-xl text-gray-500 mr-1 sm:mr-2"></i>
                                            <span class="text-xs font-semibold text-gray-700">Cashier</span>
                                        </div>
                                        <div class="checkmark opacity-0 transition-opacity duration-100">
                                            <svg class="w-3 h-3 sm:w-4 sm:h-4 text-teal-500" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/>
                                            </svg>
                                        </div>
                                    </button>
                                    <button id="managerBtn" type="button" class="user-role-btn w-full sm:w-28 px-2 sm:px-3 py-2 sm:py-1.5 flex items-center justify-between border-2 border-transparent bg-white rounded-xl shadow-md hover:shadow-lg scale-100 transition-all duration-100">
                                        <div class="flex items-center">
                                            <i class="fas fa-user-tie text-base sm:text-xl text-gray-600 mr-1 sm:mr-2"></i>
                                            <span class="text-xs font-semibold text-gray-700">Manager</span>
                                        </div>
                                        <div class="checkmark opacity-0 transition-opacity duration-100">
                                            <svg class="w-3 h-3 sm:w-4 sm:h-4 text-teal-700" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/>
                                            </svg>
                                        </div>
                                    </button>
                                    <button id="adminBtn" type="button" class="user-role-btn w-full sm:w-28 px-2 sm:px-3 py-2 sm:py-1.5 flex items-center justify-between border-2 border-transparent bg-white rounded-xl shadow-md hover:shadow-lg scale-100 transition-all duration-100">
                                        <div class="flex items-center">
                                            <i class="fas fa-user-shield text-base sm:text-xl text-gray-700 mr-1 sm:mr-2"></i>
                                            <span class="text-xs font-semibold text-gray-700">Admin</span>
                                        </div>
                                        <div class="checkmark opacity-0 transition-opacity duration-100">
                                            <svg class="w-3 h-3 sm:w-4 sm:h-4 text-teal-900" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/>
                                            </svg>
                                        </div>
                                    </button>
                                </div>
                                <?php if (isset($_GET['error'])): ?>
                                    <div id="errorAlert" class="mb-4 bg-red-600 text-white px-4 py-3 rounded-lg flex items-center" role="alert">
                                        <i class="fas fa-exclamation-triangle mr-3"></i>
                                        <span class="flex-1"><?php echo htmlspecialchars($_GET['error']); ?></span>
                                        <i class="fas fa-times cursor-pointer" onclick="document.getElementById('errorAlert').style.display='none'"></i>
                                    </div>
                                <?php endif; ?>
                                <form id="loginForm" class="space-y-6" method="POST" action="<?php echo htmlspecialchars(strtok($_SERVER["REQUEST_URI"], '?')); ?>" autocomplete="off">
                                    <div>
                                        <label for="username" class="block text-sm/6 font-medium text-black">Username</label>
                                        <div class="mt-2 relative kioskboard-input-wrap">
                                            <input type="text" id="username" name="username" required autocomplete="username"
                                                   data-kioskboard-placement="side"
                                                   class="block w-full rounded-lg bg-gray-200 pl-10 pr-10 py-2 text-base text-black outline outline-1 -outline-offset-1 outline-gray-300 placeholder:text-gray-400 focus:outline-2 focus:-outline-offset-2 focus:outline-gray-300 transition duration-200 sm:text-sm/6 js-kioskboard-input js-kioskboard-text">
                                            <i class="fas fa-user absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                                            <svg class="kioskboard-touch-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="M6 8h.001"/><path d="M10 8h.001"/><path d="M14 8h.001"/><path d="M18 8h.001"/><path d="M8 12h.001"/><path d="M12 12h.001"/><path d="M16 12h.001"/><path d="M7 16h10"/></svg>
                                        </div>
                                    </div>
                    
                                    <div>
                                        <div class="flex items-center justify-between">
                                            <label for="password" class="block text-sm/6 font-medium text-black">Password</label>
                                        </div>
                                        <div class="mt-2 relative kioskboard-input-wrap">
                                            <input type="password" id="password" name="password" required autocomplete="off"
                                                   data-kioskboard-placement="side"
                                                   class="block w-full rounded-lg bg-gray-200 pl-10 pr-10 py-2 text-base text-black outline outline-1 -outline-offset-1 outline-gray-300 placeholder:text-gray-400 focus:outline-2 focus:-outline-offset-2 focus:outline-gray-300 transition duration-200 sm:text-sm/6 js-kioskboard-input js-kioskboard-text">
                                            <i class="fas fa-lock absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 pointer-events-none"></i>
                                            <svg class="kioskboard-touch-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect width="20" height="16" x="2" y="4" rx="2"/><path d="M6 8h.001"/><path d="M10 8h.001"/><path d="M14 8h.001"/><path d="M18 8h.001"/><path d="M8 12h.001"/><path d="M12 12h.001"/><path d="M16 12h.001"/><path d="M7 16h10"/></svg>
                                        </div>
                                    </div>
                                    <div class="mt-4 text-left">
                                        <a href="resetpass/requestReset" class="text-sm text-gray-600 hover:text-gray-900">Forgot your password?</a>
                                    </div>
                    
                                    <input type="hidden" id="userType" name="userType" value="<?php
                                        if ($has_hubbly_accounts) echo 'hubbly';
                                        elseif ($has_waitress_accounts) echo 'waitress';
                                        else echo 'cashier';
                                    ?>">
                    
                                    <button type="submit" 
                                            class="flex w-full items-center justify-center rounded-lg border-2 border-gray-400 bg-transparent px-4 py-2.5 text-sm/6 font-semibold text-gray-700 hover:border-gray-600 hover:text-gray-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-300 transition duration-200">
                                        <i class="fas fa-sign-in-alt mr-2"></i>Sign in
                                    </button>
                    
                    
                    
                                    
                                </form>

                                    <?php if ($has_fingerprint_enrolled): ?>
                                    <div class="relative my-6">
                                        <div class="absolute inset-0 flex items-center" aria-hidden="true">
                                            <div class="w-full border-t border-gray-300"></div>
                                        </div>
                                        <div class="relative flex justify-center text-sm">
                                            <span class="bg-gray-250 px-2 text-gray-500">or</span>
                                        </div>
                                    </div>

                                    <button type="button" id="fpOpenModalBtn"
                                            class="flex w-full items-center justify-center rounded-lg border-2 border-teal-600 bg-teal-50 px-4 py-2.5 text-sm/6 font-semibold text-teal-800 hover:bg-teal-100 hover:border-teal-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-500 transition duration-200">
                                        <i class="fas fa-fingerprint mr-2"></i>Sign in with fingerprint
                                    </button>
                                    <?php endif; ?>

                                <?php if ($has_fingerprint_enrolled): ?>
                                <div id="fpLoginModal" class="fixed inset-0 z-[200] hidden flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="fpLoginModalTitle">
                                    <div id="fpLoginModalBackdrop" class="absolute inset-0 bg-black/50"></div>
                                    <div class="relative z-10 w-full max-w-md rounded-xl bg-white p-6 shadow-xl ring-1 ring-gray-200">
                                        <h3 id="fpLoginModalTitle" class="text-lg font-semibold text-gray-900">Fingerprint sign-in</h3>
                                        <div class="mt-3 rounded-lg border border-teal-100 bg-teal-50 px-3 py-2.5 text-sm text-teal-900" role="note">
                                            <p class="flex items-start gap-2">
                                                <i class="fas fa-fingerprint mt-0.5 shrink-0 text-teal-700" aria-hidden="true"></i>
                                                <span>When a reader is found, scanning <strong>starts automatically</strong>. <strong>Place your finger</strong> on the scanner and keep it flat and still until capture finishes. Entering your username first is optional but can help when several people are enrolled.</span>
                                            </p>
                                        </div>
                                        <p id="fpLoginStatus" class="mt-3 min-h-[1.25rem] text-sm"></p>
                                        <div id="fpLoginReaderRow" class="mt-4 hidden">
                                            <label for="fpLoginReaderSelect" class="block text-sm/6 font-medium text-black">Fingerprint reader</label>
                                            <p class="mt-1 text-xs text-gray-500">Only shown when more than one reader is connected. The first device is used automatically.</p>
                                            <select id="fpLoginReaderSelect" class="mt-2 block w-full rounded-lg bg-gray-200 px-3 py-2 text-sm text-black outline outline-1 -outline-offset-1 outline-gray-300 focus:outline-2 focus:-outline-offset-2 focus:outline-gray-400"></select>
                                        </div>
                                        <div class="mt-6 flex justify-end gap-2">
                                            <button type="button" id="fpLoginCloseBtn"
                                                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">
                                                Cancel
                                            </button>
                                            <button type="button" id="fpLoginStartBtn"
                                                    class="rounded-lg bg-teal-600 px-4 py-2 text-sm font-semibold text-white hover:bg-teal-500">
                                                Scan again
                                            </button>
                                        </div>
                                       
                                    </div>
                                </div>
                                <?php endif; ?>

                                <?php endif; ?>

                    </div>
                </div>
            </div>
        </section>


    

    <script>
        // Execute code as soon as possible without waiting for DOMContentLoaded
        (function() {
            const hubblyBtn = document.getElementById('hubblyBtn');
            const waitressBtn = document.getElementById('waitressBtn');
            const cashierBtn = document.getElementById('cashierBtn');
            const managerBtn = document.getElementById('managerBtn');
            const adminBtn = document.getElementById('adminBtn');
            const userType = document.getElementById('userType');
            
            const buttons = [hubblyBtn, waitressBtn, cashierBtn, managerBtn, adminBtn].filter(btn => btn !== null);

            if (!cashierBtn || !managerBtn || !adminBtn || !userType) return;

            const baseClasses = "user-role-btn w-full sm:w-28 px-2 sm:px-3 py-2 sm:py-1.5 flex items-center justify-between border-2 rounded-xl shadow-md hover:shadow-lg transition-all duration-100";
            const activeClasses = {
                hubbly: "border-teal-500 bg-teal-50 scale-105",
                waitress: "border-teal-400 bg-teal-50 scale-105",
                cashier: "border-teal-500 bg-teal-50 scale-105",
                manager: "border-teal-700 bg-teal-100 scale-105",
                admin: "border-teal-900 bg-teal-200 scale-105"
            };
            const inactiveClasses = "border-transparent bg-white scale-100";

            function selectButton(selectedBtn, role) {
                userType.value = role;
                
                buttons.forEach(btn => {
                    const checkmark = btn.querySelector('.checkmark');
                    const isActive = btn === selectedBtn;
                    
                    if ((checkmark.style.opacity === '1') !== isActive) {
                        checkmark.style.opacity = isActive ? '1' : '0';
                    }
                    
                    const shouldBeActive = isActive;
                    const isCurrentlyActive = btn.classList.contains('scale-105');
                    
                    if (shouldBeActive !== isCurrentlyActive) {
                        if (shouldBeActive) {
                            btn.className = `${baseClasses} ${activeClasses[role]}`;
                        } else {
                            btn.className = `${baseClasses} ${inactiveClasses}`;
                        }
                    }
                });
            }

            if (hubblyBtn) {
                selectButton(hubblyBtn, 'hubbly');
            } else if (waitressBtn) {
                selectButton(waitressBtn, 'waitress');
            } else {
                selectButton(cashierBtn, 'cashier');
            }

            if (hubblyBtn) {
                hubblyBtn.onclick = () => selectButton(hubblyBtn, 'hubbly');
            }
            if (waitressBtn) {
                waitressBtn.onclick = () => selectButton(waitressBtn, 'waitress');
            }
            cashierBtn.onclick = () => selectButton(cashierBtn, 'cashier');
            managerBtn.onclick = () => selectButton(managerBtn, 'manager');
            adminBtn.onclick = () => selectButton(adminBtn, 'admin');
        })();

        // Mobile menu toggle
        document.getElementById('menu-toggle')?.addEventListener('click', function() {
            document.getElementById('mobile-menu')?.classList.toggle('hidden');
        });

        // Smooth scroll for navigation links
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                e.preventDefault();
                const targetElement = document.querySelector(this.getAttribute('href'));
                if (targetElement) {
                    targetElement.scrollIntoView({
                        behavior: 'smooth'
                    });
                }
            });
        });

        // Add animation on scroll
        function reveal() {
            var reveals = document.querySelectorAll(".reveal");
            for (var i = 0; i < reveals.length; i++) {
                var windowHeight = window.innerHeight;
                var elementTop = reveals[i].getBoundingClientRect().top;
                var elementVisible = 150;
                if (elementTop < windowHeight - elementVisible) {
                    reveals[i].classList.add("active");
                } else {
                    reveals[i].classList.remove("active");
                }
            }
        }

        window.addEventListener("scroll", reveal);
        reveal(); // Call on page load


    </script>

    <?php if ($has_fingerprint_enrolled): ?>
    <script src="finger/scripts/es6-shim.js"></script>
    <script src="finger/scripts/websdk.client.bundle.min.js"></script>
    <script src="finger/scripts/fingerprint.sdk.min.js"></script>
    <script src="fingerprint_fp_raw.js?v=20260630"></script>
    <script>
        window.FP_AUTH_ENDPOINT = 'fingerprint_auth.php';
    </script>
    <script src="fingerprint_login.js?v=20260703c"></script>
    <?php endif; ?>
    <?php $kbAssetPrefix = ''; $kbPart = 'script'; include __DIR__ . '/includes/kioskboard_payment.php'; ?>
    <script>
        (function () {
            function initLoginKeypad() {
                if (!window.PosKioskBoard || window.PosKioskBoard.isMobile()) {
                    return;
                }
                window.PosKioskBoard.bindText('#loginForm #username, #loginForm #password', {
                    placement: 'side',
                    allowRealKeyboard: false
                });
            }
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', initLoginKeypad);
            } else {
                initLoginKeypad();
            }
        })();
    </script>
    <script src="admin/3.4.16" async defer></script>

</body>
</html>
