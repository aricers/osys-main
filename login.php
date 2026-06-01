<?php
// Enable Error Reporting for Debugging (Disable in production)
error_reporting(E_ALL);
ini_set('display_errors', 1);

ob_start(); // Start output buffering
session_start();

// --- DATABASE CONNECTION SETUP ---
$db_host = 'localhost';
$db_user = 'root';
$db_pass = 'H!ghV07tag3';
$db_name = 'db_smile';

// 1. Try to load variables from .env file if it exists
if (file_exists('.env')) {
    $lines = file('.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue; // Skip comments
        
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

// 2. Connect to Database
try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    die("<div style='padding:20px; color:red; font-family:sans-serif;'>
            <h3>Database Connection Failed</h3>
            <p>Could not connect to database: <b>$db_name</b> on <b>$db_host</b></p>
            <p>Error: " . $e->getMessage() . "</p>
            <p>Please check your .env file.</p>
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
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - <?php echo $c_name; ?></title>
    <link rel="icon" type="image/x-icon" href="images/logo.ico">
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
                <img src="<?php echo $c_logo; ?>" alt="Logo" class="logo-float" style="height: 110px; max-width: 100%; object-fit: contain; margin-bottom: 15px;" onerror="this.src='images/logo.png';"> 
                <h3 class="fw-bold text-dark mb-0" style="white-space: normal; line-height: 1.2; letter-spacing: -0.5px;"><?php echo $c_name; ?></h3>
            </div>

            <?php if($error): ?>
                <div class="alert alert-danger py-2 text-center small fw-medium animate-item delay-2 shake"><?php echo $error; ?></div>
            <?php endif; ?>

            <form method="POST" id="loginForm">
                <div class="mb-3 animate-item delay-2">
                <input type="text" name="username" class="form-control py-2" required autofocus>
            </div>
            <div class="mb-4 animate-item delay-3">
                <label class="form-label text-muted small fw-medium">Password</label>
                <div class="input-group">
                    <input type="password" name="password" id="passwordInput" class="form-control py-2" required>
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

<script>
    // --- Interactive 3D Card Tilt ---
    const card = document.querySelector('.login-card');
    
    document.addEventListener('mousemove', (e) => {
        // Calculate rotation based on mouse position relative to center of screen
        let xAxis = (window.innerWidth / 2 - e.pageX) / 40;
        let yAxis = (window.innerHeight / 2 - e.pageY) / 40;
        card.style.transform = `rotateY(${xAxis}deg) rotateX(${yAxis}deg)`;
    });

    // Reset tilt when mouse leaves window
    document.addEventListener('mouseleave', () => {
        card.style.transform = `rotateY(0deg) rotateX(0deg)`;
        card.style.transition = 'transform 0.5s ease';
    });
    
    // Remove transition when moving inside for snappy response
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
        
        // Add a snappy transition to the eye icon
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
    // This replaces particles.js with a much smoother, depth-aware 3D mesh
    VANTA.NET({
        el: "#vanta-bg",
        mouseControls: true,
        touchControls: true,
        gyroControls: false,
        minHeight: 200.00,
        minWidth: 200.00,
        scale: 1.00,
        scaleMobile: 1.00,
        color: 0x06bfb9,         // Matches your primary branding color
        backgroundColor: 0xf4f7f6, // Matches your original light background
        points: 12.00,           // Number of nodes
        maxDistance: 21.00,      // Connection distance between nodes
        spacing: 16.00,          // Spread of the network
        showDots: true           // Show the connecting joints
    });
</script>

</body>
</html>