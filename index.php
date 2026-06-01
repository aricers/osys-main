<?php
// Enable Error Reporting for Debugging (Disable in production)
error_reporting(E_ALL);
ini_set('display_errors', 1);

ob_start(); // Start output buffering
session_start();

// --- DATABASE CONNECTION SETUP ---
// Variables are initialized as empty to enforce .env usage
$db_host = '';
$db_user = '';
$db_pass = '';
$db_name = '';

// 1. Strictly load variables from .env file
if (file_exists('.env')) {
    $lines = file('.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue; // Skip comments
        
        // Make sure the line contains an equals sign before splitting
        if (strpos($line, '=') !== false) {
            list($name, $value) = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);
            $value = trim($value, "\"'");

            if ($name == 'DB_HOST') $db_host = $value;
            if ($name == 'DB_USER') $db_user = $value;
            if ($name == 'DB_PASS') $db_pass = $value;
            if ($name == 'DB_NAME') $db_name = $value;
        }
    }
} else {
    die("<div style='padding:20px; color:red; font-family:sans-serif;'>
            <h3>Configuration Error</h3>
            <p>The <b>.env</b> file is missing. Please create one in the root directory to configure the database connection.</p>
         </div>");
}

// 2. Connect to Database
try {
    if (empty($db_host) || empty($db_name) || empty($db_user)) {
        throw new Exception("Database credentials in .env are empty or incomplete.");
    }
    
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Exception $e) {
    die("<div style='padding:20px; color:red; font-family:sans-serif;'>
            <h3>Database Connection Failed</h3>
            <p>Could not connect to database: <b>$db_name</b> on <b>$db_host</b></p>
            <p>Error: " . $e->getMessage() . "</p>
            <p>Please check your .env file credentials.</p>
         </div>");
}
// ---------------------------------

// --- FETCH COMPANY SETTINGS ---
$company_settings = [
    'company_name' => '', 'company_logo' => ''
];
try {
    $stmt_settings = $pdo->query("SELECT company_name, company_logo FROM company_settings WHERE id = 1");
    $settings = $stmt_settings->fetch(PDO::FETCH_ASSOC);
    if ($settings) {
        $company_settings = array_merge($company_settings, $settings);
    }
} catch (PDOException $e) {
    // Table might not be created yet, silently ignore
}

$c_name = htmlspecialchars($company_settings['company_name'] ?: 'Kai Dental');
$c_logo = htmlspecialchars(!empty($company_settings['company_logo']) ? $company_settings['company_logo'] : 'images/logo.png');

// Determine the dynamic base folder path (e.g., /KaiDental/ or /foldername/)
$base_path = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/';

// --- PWA CACHE BUSTING & DYNAMIC ICON LOGIC ---
$icon_192_path = __DIR__ . '/images/logo-192.png';
$icon_512_path = __DIR__ . '/images/logo-512.png';

// If the server successfully created logo-192.png, use it. Otherwise, safely fallback to the main uploaded logo!
$icon_192_url = file_exists($icon_192_path) ? $base_path . 'images/logo-192.png?v=' . filemtime($icon_192_path) : $base_path . $c_logo . '?v=' . time();
$icon_512_url = file_exists($icon_512_path) ? $base_path . 'images/logo-512.png?v=' . filemtime($icon_512_path) : $base_path . $c_logo . '?v=' . time();

// This grabs the exact timestamp the logo was updated. If you change the logo, this number changes.
$actual_logo_path = file_exists($icon_192_path) ? $icon_192_path : __DIR__ . '/' . $c_logo;
$icon_version = file_exists($actual_logo_path) ? filemtime($actual_logo_path) : time();

// --- AUTO-GENERATE PWA FILES (MANIFEST & SERVICE WORKER) ---
$manifest_file = __DIR__ . '/manifest.json';
$sw_file = __DIR__ . '/sw.js';

// 1. Generate or update manifest.json if logo was updated or it's older than 1 day
$manifest_needs_update = true;
if (file_exists($manifest_file)) {
    $manifest_mtime = filemtime($manifest_file);
    if ((time() - $manifest_mtime < 86400) && ($manifest_mtime >= $icon_version)) {
        $manifest_needs_update = false;
    }
}

if ($manifest_needs_update) {
    $manifest_data = [
        "name" => html_entity_decode($c_name),
        "short_name" => html_entity_decode($c_name),
        "description" => "Dental Clinic Management System",
        "start_url" => $base_path . "index.php",
        "display" => "standalone",
        "background_color" => "#f4f7f6",
        "theme_color" => "#06bfb9",
        "orientation" => "portrait",
        "icons" => [
            [
                // Use the dynamic URL which has the safety fallback built in
                "src" => $icon_192_url,
                "sizes" => "192x192",
                "type" => "image/png",
                "purpose" => "any maskable"
            ],
            [
                "src" => $icon_512_url,
                "sizes" => "512x512",
                "type" => "image/png",
                "purpose" => "any maskable"
            ]
        ]
    ];
    @file_put_contents($manifest_file, json_encode($manifest_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

// 2. Generate sw.js if the logo updated, creating a completely new Service Worker Cache
$sw_needs_update = true;
if (file_exists($sw_file)) {
    if (filemtime($sw_file) >= $icon_version) {
        $sw_needs_update = false;
    }
}

if ($sw_needs_update) {
    $sw_content = <<<EOT
// Use the icon version to force a hard cache reset whenever the logo changes!
const CACHE_NAME = 'kai-dental-v{$icon_version}';

// Static assets to cache immediately on install
const urlsToCache = [
  '{$base_path}',
  '{$base_path}index.php',
  '{$base_path}manifest.json?v={$icon_version}',
  '{$icon_192_url}',
  '{$icon_512_url}',
  '{$base_path}{$c_logo}?v={$icon_version}',
  '{$base_path}images/logo.ico?v={$icon_version}'
];

// Install Event - Cache Static Assets
self.addEventListener('install', event => {
  event.waitUntil(
    caches.open(CACHE_NAME)
      .then(cache => {
        console.log('Opened cache v{$icon_version}');
        return Promise.allSettled(urlsToCache.map(url => cache.add(url)));
      })
  );
  self.skipWaiting();
});

// Activate Event - Clean up old caches
self.addEventListener('activate', event => {
  const cacheWhitelist = [CACHE_NAME];
  event.waitUntil(
    caches.keys().then(cacheNames => {
      return Promise.all(
        cacheNames.map(cacheName => {
          if (cacheWhitelist.indexOf(cacheName) === -1) {
            return caches.delete(cacheName);
          }
        })
      );
    })
  );
  self.clients.claim();
});

// Fetch Event - Network First Strategy (Best for dynamic PHP apps)
self.addEventListener('fetch', event => {
  if (event.request.method !== 'GET') return;

  event.respondWith(
    fetch(event.request)
      .then(response => {
        if (response && response.status === 200 && response.type === 'basic') {
          const responseClone = response.clone();
          caches.open(CACHE_NAME).then(cache => {
            cache.put(event.request, responseClone);
          });
        }
        return response;
      })
      .catch(() => {
        return caches.match(event.request);
      })
  );
});
EOT;
    @file_put_contents($sw_file, $sw_content);
}
// -----------------------------------------------------------

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username']);
    $password = trim($_POST['password']);

    try {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ?");
        $stmt->execute([$username]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            // Check Password using password_verify
            if (password_verify($password, $user['password'])) {
                
                // --- LOGIN SUCCESS LOGIC ---
                session_regenerate_id(true);
                
                $db_role = isset($user['role']) ? trim($user['role']) : 'Assistant';
                $db_access = isset($user['access']) ? strtolower($user['access']) : '';

                // Determine if Superadmin
                $is_superadmin = false;
                if (strcasecmp($db_role, 'Superadmin') === 0) {
                    $is_superadmin = true;
                }
                // Fallback check if access string contains 'admin'
                if (strpos($db_access, 'admin') !== false) {
                    $is_superadmin = true;
                }

                // Set Session Variables
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['username'] = $user['fullname'];
                $_SESSION['access'] = $user['access'];
                // Force role to Superadmin if detected
                $_SESSION['role'] = $is_superadmin ? 'Superadmin' : $db_role;

                session_write_close(); 

                // --- REDIRECTION LOGIC ---
                // Superadmin -> admin_dashboard.php
                // Everyone else -> staff_dashboard.php
                $target = $is_superadmin ? 'admin_dashboard' : 'staff_dashboard';
                
                header("Location: " . $target);
                exit();

            } else {
                $error = "Invalid username or password";
            }
        } else {
            $error = "Invalid username or password";
        }
    } catch (PDOException $e) {
        $error = "Database Error: " . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Login - <?php echo $c_name; ?></title>
    
    <!-- PWA & Mobile Web App Meta Tags -->
    <link rel="manifest" href="<?php echo $base_path; ?>manifest.json?v=<?php echo $icon_version; ?>">
    <meta name="theme-color" content="#06bfb9">
    
    <!-- iOS Specific PWA Tags (Now perfectly mapped to our dynamic fallback) -->
    <link rel="apple-touch-icon" href="<?php echo $icon_192_url; ?>">
    <link rel="apple-touch-icon" sizes="152x152" href="<?php echo $icon_192_url; ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?php echo $icon_192_url; ?>">
    <link rel="apple-touch-icon" sizes="167x167" href="<?php echo $icon_192_url; ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?php echo $c_name; ?>">

    <link rel="icon" type="image/x-icon" href="<?php echo $base_path; ?>images/logo.ico?v=<?php echo $icon_version; ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700&display=swap" rel="stylesheet">
    
    <!-- Load Three.js and Vanta.js for Premium 3D Animation -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r134/three.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/vanta@latest/dist/vanta.net.min.js"></script>

    <style>
        body { 
            font-family: 'Inter', sans-serif; 
            margin: 0;
            padding: 0;
            display: flex; 
            align-items: center; 
            justify-content: center; 
            height: 100vh; 
            overflow: hidden; 
            position: relative;
            /* Prevents iOS pull-to-refresh behavior in PWA mode */
            overscroll-behavior-y: none; 
        }

        /* Vanta 3D Background Container */
        #vanta-bg {
            position: absolute;
            width: 100%;
            height: 100%;
            top: 0;
            left: 0;
            z-index: 0; 
        }

        /* 3D Perspective Wrapper for interactive tilt */
        .card-3d-wrapper {
            width: 100%;
            max-width: 420px;
            perspective: 1000px;
            z-index: 1;
            /* Subtle entry animation moved to wrapper */
            animation: fadeInUP 0.8s ease-out forwards;
            opacity: 0;
            transform: translateY(20px);
        }

        /* True Glassmorphism Card Effect */
        .login-card { 
            width: 100%; 
            /* Lowered opacity from 0.95 to 0.70 to let the background blur through */
            background: rgba(255, 255, 255, 0.70); 
            border: 1px solid rgba(255, 255, 255, 0.5); /* Frosted glass border */
            border-radius: 20px; 
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.1); 
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            transition: transform 0.1s ease-out, box-shadow 0.3s ease;
            transform-style: preserve-3d;
            /* Breathing ambient glow */
            animation: breath 6s ease-in-out infinite 0.8s;
        }

        @keyframes breath {
            0%, 100% { box-shadow: 0 15px 35px rgba(0, 0, 0, 0.1), 0 0 0 rgba(6, 191, 185, 0); }
            50% { box-shadow: 0 25px 50px rgba(0, 0, 0, 0.15), 0 0 30px rgba(6, 191, 185, 0.25); }
        }

        /* Continuous Logo Float */
        @keyframes float {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-10px); }
        }
        .logo-float { animation: float 4s ease-in-out infinite; }

        /* Error Shake Animation */
        @keyframes shake {
            10%, 90% { transform: translate3d(-1px, 0, 0); }
            20%, 80% { transform: translate3d(2px, 0, 0); }
            30%, 50%, 70% { transform: translate3d(-4px, 0, 0); }
            40%, 60% { transform: translate3d(4px, 0, 0); }
        }
        .shake { animation: shake 0.6s cubic-bezier(.36,.07,.19,.97) both; }

        /* Button Loading Spinner */
        .btn-loading {
            position: relative;
            color: transparent !important;
            pointer-events: none;
        }
        .btn-loading::after {
            content: '';
            position: absolute;
            width: 1.2rem;
            height: 1.2rem;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            border: 2px solid white;
            border-radius: 50%;
            border-top-color: transparent;
            animation: spin 0.8s linear infinite;
        }
        @keyframes spin { to { transform: translate(-50%, -50%) rotate(360deg); } }

        @keyframes fadeInUP {
            to { opacity: 1; transform: translateY(0); }
        }

        /* Staggered entrance animations */
        @keyframes slideFadeIn {
            0% { opacity: 0; transform: translateY(15px); }
            100% { opacity: 1; transform: translateY(0); }
        }

        .animate-item {
            opacity: 0;
            animation: slideFadeIn 0.6s cubic-bezier(0.2, 0.8, 0.2, 1) forwards;
        }
        .delay-1 { animation-delay: 0.3s; }
        .delay-2 { animation-delay: 0.45s; }
        .delay-3 { animation-delay: 0.6s; }
        .delay-4 { animation-delay: 0.75s; }
        .delay-5 { animation-delay: 0.9s; }

        /* Footer styling */
        .osys-footer {
            margin-top: 30px;
            text-align: center;
        }
        .osys-footer img {
            height: 40px; 
            opacity: 0.7;
            margin-bottom: 5px;
            transition: opacity 0.3s;
        }
        .osys-footer img:hover {
            opacity: 1;
        }

        /* Input field smooth interactions */
        .form-control {
            background: rgba(255, 255, 255, 0.85);
            border: 1px solid rgba(0,0,0,0.1);
            transition: all 0.3s ease;
        }
        .form-control:focus {
            box-shadow: 0 5px 15px rgba(6, 191, 185, 0.15);
            border-color: #06bfb9;
            transform: translateY(-2px);
        }
        
        /* Advanced Button Animations */
        .btn-primary {
            background-color: #06bfb9;
            border-color: #06bfb9;
            transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
            position: relative;
            overflow: hidden;
            z-index: 1;
        }
        /* Shine effect on button hover */
        .btn-primary::before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 50%;
            height: 100%;
            background: linear-gradient(to right, rgba(255,255,255,0) 0%, rgba(255,255,255,0.3) 50%, rgba(255,255,255,0) 100%);
            transform: skewX(-25deg);
            z-index: -1;
            transition: all 0.7s ease;
        }
        .btn-primary:hover::before {
            left: 200%;
        }
        .btn-primary:hover {
            background-color: #05a6a0;
            border-color: #05a6a0;
            transform: translateY(-3px) scale(1.02);
            box-shadow: 0 8px 20px rgba(6, 191, 185, 0.4);
        }

        /* --- PWA Install Prompt Styling --- */
        .pwa-install-prompt {
            position: fixed;
            bottom: -150px;
            left: 50%;
            transform: translateX(-50%);
            width: 90%;
            max-width: 400px;
            background: rgba(255, 255, 255, 0.90);
            backdrop-filter: blur(15px);
            -webkit-backdrop-filter: blur(15px);
            border: 1px solid rgba(255,255,255,0.6);
            border-radius: 20px;
            padding: 20px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.15);
            z-index: 9999;
            transition: bottom 0.5s cubic-bezier(0.175, 0.885, 0.32, 1.275), opacity 0.5s ease;
            opacity: 0;
        }
        .pwa-install-prompt.show {
            bottom: 30px;
            opacity: 1;
        }
        .pwa-logo {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            object-fit: cover;
            margin-right: 15px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
        }
    </style>
</head>
<body>

<!-- High-End 3D Vanta Background -->
<div id="vanta-bg"></div>

<div class="card-3d-wrapper mx-3">
    <div class="card login-card p-4">
        <div class="card-body px-sm-4 py-sm-3">
            
            <!-- Logo Top, Name Bottom -->
            <div class="text-center mb-4 animate-item delay-1">
                <img src="<?php echo $c_logo; ?>?v=<?php echo $icon_version; ?>" alt="Logo" class="logo-float" style="height: 110px; max-width: 100%; object-fit: contain; margin-bottom: 15px;" onerror="this.src='images/logo.png';"> 
                <h3 class="fw-bold text-dark mb-0" style="white-space: normal; line-height: 1.2; letter-spacing: -0.5px;"><?php echo $c_name; ?></h3>
            </div>

            <?php if($error): ?>
                <div class="alert alert-danger py-2 text-center small fw-medium animate-item delay-2 shake"><?php echo $error; ?></div>
            <?php endif; ?>

            <form method="POST" id="loginForm">
                <div class="mb-3 animate-item delay-2">
                <input type="text" name="username" class="form-control py-2" required autofocus placeholder="Username">
            </div>
            <div class="mb-4 animate-item delay-3">
                <div class="input-group">
                    <input type="password" name="password" id="passwordInput" class="form-control py-2" required placeholder="Password">
                    <button class="btn btn-outline-secondary" type="button" id="togglePassword" style="background: rgba(255,255,255,0.85); border-color: rgba(0,0,0,0.1); transition: all 0.3s ease;">
                        <i class="bi bi-eye" id="eyeIcon"></i>
                    </button>
                </div>
            </div>
            <div class="d-grid mt-2 animate-item delay-4">
                <button type="submit" id="loginBtn" class="btn btn-primary py-2 fw-bold rounded-3" style="font-size: 1.05rem;">Login</button>
            </div>
        </form>

        <!-- OSYS Footer -->
        <div class="osys-footer border-top pt-3 mt-4 animate-item delay-5" style="border-color: rgba(0,0,0,0.08) !important;">
            <img src="images/osys.png" alt="OSYS Logo" onerror="this.style.display='none';">
            <div class="text-muted fw-medium" style="font-size: 0.75rem;">&copy; <?php echo date('Y'); ?> osys.app</div>
        </div>
    </div>
</div>
</div>

<!-- Custom PWA Install Prompt (Mobile Only) -->
<div id="pwaInstallPrompt" class="pwa-install-prompt" style="display: none;">
    <div class="d-flex align-items-center justify-content-between mb-2">
        <div class="d-flex align-items-center">
            <img src="<?php echo $icon_192_url; ?>" class="pwa-logo" onerror="this.src='<?php echo $c_logo; ?>';">
            <div>
                <h6 class="mb-0 fw-bold">Install <?php echo $c_name; ?></h6>
                <small class="text-muted" style="font-size: 0.8rem;">Add to home screen for faster access.</small>
            </div>
        </div>
        <button id="pwaCloseBtn" class="btn-close ms-2" aria-label="Close"></button>
    </div>
    
    <!-- Android Install Button -->
    <div id="pwaInstallActions" class="d-grid mt-3">
        <button id="pwaInstallBtn" class="btn btn-primary btn-sm rounded-pill fw-bold">Install App</button>
    </div>
    
    <!-- iOS Specific Instructions -->
    <div id="iosInstallInstructions" style="display: none; text-align: center; margin-top: 15px; font-size: 0.85rem;">
        <span class="text-dark">Tap <i class="bi bi-box-arrow-up text-primary fw-bold" style="font-size: 1.2rem; vertical-align: middle; margin: 0 4px;"></i> <b>Share</b> below, then select<br> <b>Add to Home Screen</b> <i class="bi bi-plus-square"></i></span>
    </div>
</div>

<script>
    // --- PWA Service Worker Registration ---
    if ('serviceWorker' in navigator) {
        window.addEventListener('load', () => {
            navigator.serviceWorker.register('<?php echo $base_path; ?>sw.js?v=<?php echo $icon_version; ?>')
                .then(registration => {
                    console.log('PWA Service Worker registered perfectly!', registration.scope);
                })
                .catch(err => {
                    console.log('PWA Service Worker registration failed: ', err);
                });
        });
    }

    // --- PWA Install Prompt Logic ---
    document.addEventListener('DOMContentLoaded', () => {
        const installPrompt = document.getElementById('pwaInstallPrompt');
        const installBtn = document.getElementById('pwaInstallBtn');
        const closeBtn = document.getElementById('pwaCloseBtn');
        const iosInstructions = document.getElementById('iosInstallInstructions');
        const installActions = document.getElementById('pwaInstallActions');

        let deferredPrompt;

        // 1. Check if the app is already installed (standalone mode)
        const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone || document.referrer.includes('android-app://');
        
        // 2. Check if the user previously dismissed the prompt
        const hasDismissed = localStorage.getItem('pwaPromptDismissed') === 'true';

        // 3. Device detection helpers
        const isIos = () => /iphone|ipad|ipod/.test(window.navigator.userAgent.toLowerCase());
        const isMobile = () => /android|webos|iphone|ipad|ipod|blackberry|iemobile|opera mini/i.test(navigator.userAgent.toLowerCase());

        const showPrompt = () => {
            if(isStandalone || hasDismissed || !isMobile()) return;
            
            installPrompt.style.display = 'block';
            // Slight delay to trigger CSS transition
            setTimeout(() => {
                installPrompt.classList.add('show');
            }, 100);
        };

        // --- ANDROID CHROME LOGIC ---
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault(); // Prevent default mini-infobar
            deferredPrompt = e; // Stash event
            
            // Wait a few seconds before showing to not overwhelm the user immediately
            setTimeout(showPrompt, 2000);
        });

        installBtn.addEventListener('click', async () => {
            if (deferredPrompt) {
                deferredPrompt.prompt();
                const { outcome } = await deferredPrompt.userChoice;
                deferredPrompt = null;
                
                // Hide popup after interaction
                installPrompt.classList.remove('show');
                setTimeout(() => installPrompt.style.display = 'none', 500);
            }
        });

        // --- IOS SAFARI LOGIC ---
        // iOS doesn't support beforeinstallprompt, so we show manual instructions instead
        if (isIos() && !isStandalone && !hasDismissed) {
            installActions.style.display = 'none'; // Hide Android button
            iosInstructions.style.display = 'block'; // Show iOS text
            
            // Wait 2 seconds before showing
            setTimeout(showPrompt, 2000);
        }

        // --- DISMISS LOGIC ---
        closeBtn.addEventListener('click', () => {
            installPrompt.classList.remove('show');
            setTimeout(() => installPrompt.style.display = 'none', 500);
            localStorage.setItem('pwaPromptDismissed', 'true'); // Don't show again
        });
    });


    // --- Interactive 3D Card Tilt ---
    const card = document.querySelector('.login-card');
    
    document.addEventListener('mousemove', (e) => {
        let xAxis = (window.innerWidth / 2 - e.pageX) / 40;
        let yAxis = (window.innerHeight / 2 - e.pageY) / 40;
        card.style.transform = `rotateY(${xAxis}deg) rotateX(${yAxis}deg)`;
    });

    document.addEventListener('mouseleave', () => {
        card.style.transform = `rotateY(0deg) rotateX(0deg)`;
        card.style.transition = 'transform 0.5s ease';
    });
    
    document.addEventListener('mouseenter', () => {
        card.style.transition = 'transform 0.1s ease-out, box-shadow 0.3s ease';
    });

    // --- Form Submit Loading Animation ---
    const loginForm = document.getElementById('loginForm');
    const loginBtn = document.getElementById('loginBtn');
    
    loginForm.addEventListener('submit', function() {
        loginBtn.classList.add('btn-loading');
    });

    // --- Password Toggle Logic ---
    const togglePassword = document.querySelector('#togglePassword');
    const password = document.querySelector('#passwordInput');
    const eyeIcon = document.querySelector('#eyeIcon');

    togglePassword.addEventListener('click', function () {
        const type = password.getAttribute('type') === 'password' ? 'text' : 'password';
        password.setAttribute('type', type);
        
        eyeIcon.style.transform = 'scale(0.3)';
        eyeIcon.style.opacity = '0';
        
        setTimeout(() => {
            eyeIcon.className = type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
            eyeIcon.style.transform = 'scale(1)';
            eyeIcon.style.opacity = '1';
            eyeIcon.style.transition = 'all 0.2s cubic-bezier(0.175, 0.885, 0.32, 1.275)';
        }, 150);
    });

    // --- Premium Vanta.js 3D Network Initialization ---
    VANTA.NET({
        el: "#vanta-bg",
        mouseControls: true,
        touchControls: true,
        gyroControls: false,
        minHeight: 200.00,
        minWidth: 200.00,
        scale: 1.00,
        scaleMobile: 1.00,
        color: 0x06bfb9,
        backgroundColor: 0xf4f7f6,
        points: 12.00,
        maxDistance: 21.00,
        spacing: 16.00,
        showDots: true
    });
</script>

</body>
</html>