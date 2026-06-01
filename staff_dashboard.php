<?php
session_start();
ob_start(); // ADDED: Buffer output to allow downstream modules (like schedule) to clear output and send AJAX JSON headers cleanly

// 1. SET TIMEZONE TO MANILA
date_default_timezone_set('Asia/Manila');

// 2. INCLUDE SHARED DB CONNECTION
require_once 'db_connect.php';

// Force MySQL to use Manila Timezone for all session queries (NOW(), CURRENT_TIMESTAMP, etc.)
if (isset($pdo)) {
    $pdo->exec("SET time_zone = '+08:00'");
}

// --- SECURITY CHECK (STAFF ONLY) ---
if (!isset($_SESSION['user_id'])) {
    header("Location: login");
    exit();
}
// If Superadmin lands here, redirect to Admin Dashboard
if (isset($_SESSION['role']) && $_SESSION['role'] === 'Superadmin') {
    header("Location: admin");
    exit();
}

// Helper function for active sidebar class
function isActive($viewName, $currentView) {
    return $viewName === $currentView ? 'active' : '';
}

// Helper function to get User IP
function getUserIP() {
    // Check for shared internet/proxies
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        return $_SERVER['REMOTE_ADDR'];
    }
}

// --- AUTOMATIC TABLE CREATION FOR ATTENDANCE & NEW COLUMNS ---
try {
    $checkTable = $pdo->query("SHOW TABLES LIKE 'attendance'");
    if ($checkTable->rowCount() == 0) {
        $sql = "CREATE TABLE attendance (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            work_date DATE NOT NULL,
            time_in TIME,
            time_out TIME,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_attendance (user_id, work_date)
        )";
        $pdo->exec($sql);
    }

    // Check and add the schedule color, specialization, and personal detail columns to users table individually for safety
    $new_user_columns = [
        'schedule_color' => "VARCHAR(7) DEFAULT '#0866FF'",
        'specialization' => "VARCHAR(500) DEFAULT NULL", // NEW SPECIALIZATION COLUMN
        'birthdate' => "DATE DEFAULT NULL",              // NEW BIRTHDATE COLUMN
        'address' => "TEXT DEFAULT NULL",                // NEW ADDRESS COLUMN
        'emergency_person' => "VARCHAR(255) DEFAULT NULL",// NEW EMERGENCY PERSON COLUMN
        'emergency_contact' => "VARCHAR(50) DEFAULT NULL", // NEW EMERGENCY CONTACT COLUMN
        'contact_number' => "VARCHAR(50) DEFAULT NULL"    // NEW CONTACT NUMBER COLUMN
    ];
    
    foreach($new_user_columns as $col => $def) {
        try {
            $pdo->query("SELECT $col FROM users LIMIT 1");
        } catch (PDOException $e) {
            $pdo->exec("ALTER TABLE users ADD COLUMN $col $def");
        }
    }
    
    // Check and add lunch_start and lunch_end to company_settings
    $checkCol = $pdo->query("SHOW COLUMNS FROM company_settings LIKE 'lunch_start'");
    if ($checkCol !== false && $checkCol->rowCount() === 0) {
        try {
            $pdo->exec("ALTER TABLE company_settings ADD COLUMN lunch_start TIME DEFAULT NULL");
            $pdo->exec("ALTER TABLE company_settings ADD COLUMN lunch_end TIME DEFAULT NULL");
        } catch (PDOException $e) {}
    }

    // Check and add visit_types to company_settings (NEW UPDATE)
    $checkColVT = $pdo->query("SHOW COLUMNS FROM company_settings LIKE 'visit_types'");
    if ($checkColVT !== false && $checkColVT->rowCount() === 0) {
        try {
            $pdo->exec("ALTER TABLE company_settings ADD COLUMN visit_types VARCHAR(255) DEFAULT 'Walk-in,Insurance'");
        } catch (PDOException $e) {}
    }

    // Check and add storage_limit to company_settings
    $checkColSL = $pdo->query("SHOW COLUMNS FROM company_settings LIKE 'storage_limit'");
    if ($checkColSL !== false && $checkColSL->rowCount() === 0) {
        try {
            $pdo->exec("ALTER TABLE company_settings ADD COLUMN storage_limit INT DEFAULT 15");
        } catch (PDOException $e) {}
    }
} catch (PDOException $e) {
    // Silent fail or log
}

// --- GET USER DETAILS & PERMISSIONS ---
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$_SESSION['user_id']]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

// Variables for Profile Modal
$my_username = $user['username'] ?? '';
$my_email = $user['email'] ?? '';
$my_schedule_color = $user['schedule_color'] ?? '#0866FF';
$my_specialization = $user['specialization'] ?? '';
$my_role = $user['role'] ?? 'Assistant';

// New Variables for Profile Modal
$my_birthdate = $user['birthdate'] ?? '';
$my_contact_number = $user['contact_number'] ?? '';
$my_address = $user['address'] ?? '';
$my_emergency_person = $user['emergency_person'] ?? '';
$my_emergency_contact = $user['emergency_contact'] ?? '';

// Parse Access Permissions (JSON)
$permissions = [];
if (!empty($user['access'])) {
    $permissions = json_decode($user['access'], true);
    if (!is_array($permissions)) {
        $permissions = [];
    }
}

// Fallback logic for legacy users who might not have any dashboard checked
if (!in_array('advanced_dashboard', $permissions) && !in_array('basic_dashboard', $permissions)) {
    $permissions[] = 'basic_dashboard'; 
}

// --- PROFILE PICTURE LOGIC ---
$profile_pic_path = '';
$profile_dir = 'images/profile/';
$userId = $_SESSION['user_id'];
// Look for any file matching the ID with common image extensions
$existing_files = glob($profile_dir . $userId . ".*");
if (!empty($existing_files)) {
    // Add a timestamp query param to bust browser cache when image updates
    $profile_pic_path = $existing_files[0] . '?v=' . time();
}

// --- FETCH COMPANY SETTINGS ---
$company_settings = [
    'company_name' => '', 'company_address' => '', 'company_email' => '', 'company_number' => '', 'company_logo' => '',
    'company_emailphp' => '', 'company_emailpassword' => '', 'company_allowed_ips' => '', 'company_emaillogo' => '',
    'start_time' => '09:00:00', 'end_time' => '17:00:00', 'slot_duration' => 60,
    'lunch_start' => '', 'lunch_end' => '', 'visit_types' => 'Walk-in,Insurance',
    'google_client_id' => '', 'google_client_secret' => '', 'google_refresh_token' => '', 'google_folder_id' => '',
    'storage_limit' => 15
];
try {
    $stmt_settings = $pdo->query("SELECT * FROM company_settings WHERE id = 1");
    $settings = $stmt_settings->fetch(PDO::FETCH_ASSOC);
    if ($settings) {
        $company_settings = array_merge($company_settings, $settings);
    }
} catch (PDOException $e) {
    // Table might not be created yet, silently ignore
}

// =================================================================================
// VIEW ROUTER & PERMISSIONS FALLBACK
// =================================================================================
// Determine Current View
$current_view = isset($_GET['view']) ? $_GET['view'] : '';

// Resolve specific landing view if not explicitly set
if (empty($current_view) || $current_view === 'dashboard') {
    if (in_array('advanced_dashboard', $permissions)) {
        $current_view = 'advanced_dashboard';
    } elseif (in_array('basic_dashboard', $permissions)) {
        $current_view = 'basic_dashboard';
    } else {
        $current_view = 'basic_dashboard'; // Ultra-fallback
    }
}

// Baseline generic fallback to ensure they don't get stuck on white screen
$fallback_view = in_array('basic_dashboard', $permissions) ? 'basic_dashboard' : (in_array('advanced_dashboard', $permissions) ? 'advanced_dashboard' : 'profile');

// Restrict View Access based on permissions (Routing them back to fallback if they tamper with URL)
if ($current_view === 'advanced_dashboard' && !in_array('advanced_dashboard', $permissions)) $current_view = $fallback_view;
if ($current_view === 'basic_dashboard' && !in_array('basic_dashboard', $permissions)) $current_view = $fallback_view;
if ($current_view === 'schedule' && !in_array('schedule', $permissions)) $current_view = $fallback_view;
// FIXED: Check both 'viewschedule' and 'schedule_view' to support legacy database permission arrays
if ($current_view === 'viewschedule' && !in_array('viewschedule', $permissions) && !in_array('schedule_view', $permissions)) $current_view = $fallback_view; 
if ($current_view === 'dentist_schedule' && !in_array('dentist_schedule', $permissions)) $current_view = $fallback_view;
if ($current_view === 'dentist_control' && !in_array('dentist_control', $permissions)) $current_view = $fallback_view;
if ($current_view === 'accounting' && !in_array('accounting', $permissions)) $current_view = $fallback_view;
if ($current_view === 'patients' && !in_array('patients', $permissions)) $current_view = $fallback_view;
if ($current_view === 'patient_view' && !in_array('patient_view', $permissions)) $current_view = $fallback_view;
if ($current_view === 'inventory' && !in_array('inventory', $permissions)) $current_view = $fallback_view;
if ($current_view === 'certificate' && !in_array('certificate', $permissions)) $current_view = $fallback_view;
if ($current_view === 'process_certificate' && !in_array('process_certificate', $permissions)) $current_view = $fallback_view;
if ($current_view === 'users' && !in_array('users', $permissions)) $current_view = $fallback_view;
if ($current_view === 'attendance' && !in_array('attendance', $permissions)) $current_view = $fallback_view;
if ($current_view === 'payroll' && !in_array('payroll', $permissions)) $current_view = $fallback_view;
if ($current_view === 'commissions' && !in_array('commissions', $permissions)) $current_view = $fallback_view;
if ($current_view === 'settings' && !in_array('settings', $permissions)) $current_view = $fallback_view;

// Flags for Sidebar Headers
$has_clinical =
    in_array('schedule', $permissions) ||
    in_array('viewschedule', $permissions) || 
    in_array('schedule_view', $permissions) || // Support old DB keys
    in_array('dentist_schedule', $permissions) ||
    in_array('dentist_control', $permissions) ||
    in_array('patients', $permissions) ||
    in_array('patient_view', $permissions) ||
    in_array('certificate', $permissions) ||
    in_array('process_certificate', $permissions);

$has_management =
    in_array('users', $permissions) ||
    in_array('attendance', $permissions) ||
    in_array('payroll', $permissions) ||
    in_array('commissions', $permissions) ||
    in_array('inventory', $permissions) ||
    in_array('accounting', $permissions) ||
    in_array('settings', $permissions);


// =================================================================================
// LOGIC: CONTROLLERS & GLOBAL DATA
// =================================================================================

$cal_mode = isset($_GET['mode']) ? $_GET['mode'] : 'month';
$date_param = isset($_GET['date']) ? $_GET['date'] : date('Y-m-d');
$timestamp = strtotime($date_param);
$today_date = date('Y-m-d'); // Uses Manila date due to timezone set at top
$msg = '';

// -- Fetch Appointment Counts Globally (For Sidebar & Notifications) --
$pending_badge_count = 0;
if (in_array('schedule', $permissions)) {
    try {
        $stmtP = $pdo->query("SELECT COUNT(*) FROM appointments WHERE status = 'pending' OR appointed_by IS NULL OR appointed_by = '' OR appointed_by = 'Unknown'");
        $pending_badge_count = $stmtP->fetchColumn();
    } catch (PDOException $e) { /* ignore */ }
}

// NEW: My Schedule Count for Sidebar (Upcoming Load)
$my_schedule_badge_count = 0;
$my_appts_tracker = "0_0"; // NEW: Composite tracker (count + max_id) for rock-solid notifications
if (in_array('dentist_schedule', $permissions)) {
    try {
        $todayStart = date('Y-m-d 00:00:00');
        // Fetch ALL upcoming appointments (today and future) for the sidebar badge
        $stmtMySch = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date >= ? AND status != 'cancelled' AND dentist_id = ?");
        $stmtMySch->execute([$todayStart, $_SESSION['user_id']]);
        $my_schedule_badge_count = $stmtMySch->fetchColumn();

        // Tracker for notifications (all appointments ever assigned to this user, including future dates + max ID)
        $stmtAllMySch = $pdo->prepare("SELECT CONCAT(COUNT(*), '_', IFNULL(MAX(id), 0)) FROM appointments WHERE dentist_id = ?");
        $stmtAllMySch->execute([$_SESSION['user_id']]);
        $my_appts_tracker = $stmtAllMySch->fetchColumn();

    } catch (PDOException $e) { /* ignore */ }
}

// --- NEW: FETCH STORAGE LIMIT ---
$total_storage_bytes = 0;
try {
    // Assuming file_size is recorded as numeric value in bytes
    $stmt_storage = $pdo->query("SELECT SUM(file_size) as total_bytes FROM patient_files");
    $storage_result = $stmt_storage->fetch(PDO::FETCH_ASSOC);
    if ($storage_result && $storage_result['total_bytes']) {
        $total_storage_bytes = (float)$storage_result['total_bytes'];
    }
} catch (PDOException $e) { /* ignore if table doesn't exist yet */ }

// Calculate Storage Usage
$total_storage_gb = $total_storage_bytes / 1024 / 1024 / 1024; // Convert bytes to KB, then MB, then GB
$storage_limit_gb = (float)($company_settings['storage_limit'] ?? 15);
if ($storage_limit_gb <= 0) $storage_limit_gb = 15; // Prevent divide by zero error
$storage_percent = ($total_storage_gb / $storage_limit_gb) * 100;
if ($storage_percent > 100) $storage_percent = 100;

// --- NEW: LIGHTWEIGHT GLOBAL AJAX POLLING ENDPOINT ---
// If the background JS requests this, quickly return JSON and exit to save server resources.
if (isset($_GET['_global_poll'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode([
        'pendingAppts' => (int)$pending_badge_count,
        'myApptsBadge' => (int)$my_schedule_badge_count,
        'myApptsTracker' => $my_appts_tracker // Highly reliable composite string
    ]);
    exit();
}

// -- 1. Handle POST Actions --
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['ajax'])) {
    
    $action = $_POST['action'] ?? '';

    // --- LOCK / UNLOCK SYSTEM SETTINGS ---
    if ($action === 'unlock_system') {
        if (isset($_POST['unlock_pwd']) && $_POST['unlock_pwd'] === '&00gl3Chr0m3') {
            $_SESSION['sys_unlocked'] = true;
            header("Location: staff_dashboard?view=settings&msg=Advanced settings unlocked successfully.");
        } else {
            header("Location: staff_dashboard?view=settings&err=Incorrect password. Settings remain locked.");
        }
        exit();
    }

    if ($action === 'lock_system') {
        unset($_SESSION['sys_unlocked']);
        header("Location: staff_dashboard?view=settings&msg=Advanced settings locked.");
        exit();
    }

    // --- UPDATE MY PROFILE (NAME, EMAIL, PASSWORD, SCHEDULE COLOR, SPECIALIZATION, PERSONAL DETAILS) ---
    if ($action === 'update_profile') {
        try {
            $upd_fullname = trim($_POST['my_fullname']);
            $upd_username = trim($_POST['my_username']);
            $upd_email = trim($_POST['my_email']);
            $upd_color = trim($_POST['my_schedule_color']);
            $upd_password = $_POST['my_password'];
            
            // New Personal Details
            $upd_birthdate = !empty($_POST['my_birthdate']) ? $_POST['my_birthdate'] : null;
            $upd_contact_number = trim($_POST['my_contact_number'] ?? '');
            $upd_address = trim($_POST['my_address'] ?? '');
            $upd_emergency_person = trim($_POST['my_emergency_person'] ?? '');
            $upd_emergency_contact = trim($_POST['my_emergency_contact'] ?? '');

            // Process Specializations (if Dentist)
            $specializations = $_POST['specialization'] ?? [];
            if (isset($_POST['specialization_has_other'])) {
                $spec_others = trim($_POST['specialization_others'] ?? '');
                if (!empty($spec_others)) {
                    $specializations[] = $spec_others;
                }
            }
            $upd_specialization = implode(', ', $specializations);

            if (!empty($upd_password)) {
                $hashed_pw = password_hash($upd_password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET fullname=?, username=?, email=?, schedule_color=?, specialization=?, birthdate=?, address=?, emergency_person=?, emergency_contact=?, contact_number=?, password=? WHERE id=?");
                $stmt->execute([$upd_fullname, $upd_username, $upd_email, $upd_color, $upd_specialization, $upd_birthdate, $upd_address, $upd_emergency_person, $upd_emergency_contact, $upd_contact_number, $hashed_pw, $_SESSION['user_id']]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET fullname=?, username=?, email=?, schedule_color=?, specialization=?, birthdate=?, address=?, emergency_person=?, emergency_contact=?, contact_number=? WHERE id=?");
                $stmt->execute([$upd_fullname, $upd_username, $upd_email, $upd_color, $upd_specialization, $upd_birthdate, $upd_address, $upd_emergency_person, $upd_emergency_contact, $upd_contact_number, $_SESSION['user_id']]);
            }

            // Update session details
            $_SESSION['username'] = $upd_username;
            $_SESSION['fullname'] = $upd_fullname;
            
            header("Location: staff_dashboard?view=$current_view&mode=$cal_mode&date=$date_param&msg=profile_updated");
            exit();
        } catch (PDOException $e) {
            $msg = '<div class="alert alert-danger alert-dismissible fade show">Error updating profile: ' . $e->getMessage() . '<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
        }
    }

    // --- UPDATE PROFILE PICTURE ---
    if ($action === 'update_profile_pic') {
        try {
            if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = 'images/profile/';
                if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);

                $file_ext = strtolower(pathinfo($_FILES["profile_pic"]["name"], PATHINFO_EXTENSION));
                $valid_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

                if (in_array($file_ext, $valid_ext)) {
                    // 1. Delete old profile pics for this ID to avoid duplicates
                    $old_files = glob($upload_dir . $_SESSION['user_id'] . ".*");
                    foreach ($old_files as $old_file) {
                        unlink($old_file);
                    }

                    // 2. Save new file with ID as filename
                    $new_filename = $_SESSION['user_id'] . '.' . $file_ext;
                    $target_file = $upload_dir . $new_filename;
                    
                    if (move_uploaded_file($_FILES["profile_pic"]["tmp_name"], $target_file)) {
                        // Success - Redirect to refresh
                        header("Location: " . $_SERVER['REQUEST_URI']);
                        exit();
                    }
                }
            }
        } catch (Exception $e) {
            // Handle error silently or add message logic
        }
    }

    // --- UPDATE COMPANY SETTINGS (IF GRANTED ACCESS) ---
    if ($action === 'update_settings' && in_array('settings', $permissions)) {
        try {
            // First fetch the current DB settings so we have fallbacks for the disabled config fields
            $check = $pdo->query("SELECT * FROM company_settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC) ?: [];

            $logo_path = $_POST['current_logo'] ?? ($check['company_logo'] ?? '');
            
            if (isset($_FILES['company_logo']) && $_FILES['company_logo']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = 'images/';
                if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
                
                $file_ext = strtolower(pathinfo($_FILES["company_logo"]["name"], PATHINFO_EXTENSION));
                $valid_ext = ['jpg', 'jpeg', 'png', 'gif'];
                
                if (in_array($file_ext, $valid_ext)) {
                    $new_filename = 'company_logo_' . time() . '.' . $file_ext;
                    $target_file = $upload_dir . $new_filename;
                    
                    if (move_uploaded_file($_FILES["company_logo"]["tmp_name"], $target_file)) {
                        $logo_path = $target_file;
                        
                        // --- AUTO-GENERATE PWA ICONS
                        $icon_192 = $upload_dir . 'logo-192.png';
                        $icon_512 = $upload_dir . 'logo-512.png';
                        
                        if (file_exists($icon_192)) @unlink($icon_192);
                        if (file_exists($icon_512)) @unlink($icon_512);
                        
                        @copy($target_file, $icon_192);
                        @copy($target_file, $icon_512);
                    }
                }
            }

            // Support both locked/unlocked state updates. Fallback to existing $check DB values if $_POST is missing.
            $allowed_ips = isset($_POST['company_allowed_ips']) ? $_POST['company_allowed_ips'] : ($check['company_allowed_ips'] ?? '');
            $email_logo_url = isset($_POST['company_emaillogo']) ? $_POST['company_emaillogo'] : ($check['company_emaillogo'] ?? '');
            $company_emailphp = isset($_POST['company_emailphp']) ? $_POST['company_emailphp'] : ($check['company_emailphp'] ?? '');
            $company_emailpassword = isset($_POST['company_emailpassword']) ? $_POST['company_emailpassword'] : ($check['company_emailpassword'] ?? '');
            
            $start_time = isset($_POST['start_time']) ? $_POST['start_time'] : '09:00:00';
            $end_time = isset($_POST['end_time']) ? $_POST['end_time'] : '17:00:00';
            $slot_duration = isset($_POST['slot_duration']) ? (int)$_POST['slot_duration'] : 60;
            
            // New Lunch Break Data
            $lunch_start = !empty($_POST['lunch_start']) ? $_POST['lunch_start'] : null;
            $lunch_end = !empty($_POST['lunch_end']) ? $_POST['lunch_end'] : null;

            // Visit Types Data
            $visit_types = isset($_POST['visit_types']) && is_array($_POST['visit_types']) ? implode(',', $_POST['visit_types']) : '';

            // Google Drive API Keys & Limit
            $google_client_id = isset($_POST['google_client_id']) ? trim($_POST['google_client_id']) : ($check['google_client_id'] ?? null);
            $google_client_secret = isset($_POST['google_client_secret']) ? trim($_POST['google_client_secret']) : ($check['google_client_secret'] ?? null);
            $google_refresh_token = isset($_POST['google_refresh_token']) ? trim($_POST['google_refresh_token']) : ($check['google_refresh_token'] ?? null);
            $google_folder_id = isset($_POST['google_folder_id']) ? trim($_POST['google_folder_id']) : ($check['google_folder_id'] ?? null);
            $storage_limit = isset($_POST['storage_limit']) ? (int)$_POST['storage_limit'] : ($check['storage_limit'] ?? 15);

            if (!empty($check)) {
                $sql = "UPDATE company_settings SET 
                        company_name=?, company_address=?, company_email=?, company_number=?, company_logo=?,
                        company_emailphp=?, company_emailpassword=?, company_allowed_ips=?, company_emaillogo=?,
                        start_time=?, end_time=?, slot_duration=?, lunch_start=?, lunch_end=?,
                        google_client_id=?, google_client_secret=?, google_refresh_token=?, google_folder_id=?,
                        visit_types=?, storage_limit=?
                        WHERE id=1";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $_POST['company_name'], $_POST['company_address'], $_POST['company_email'], $_POST['company_number'], $logo_path,
                    $company_emailphp, $company_emailpassword, $allowed_ips, $email_logo_url,
                    $start_time, $end_time, $slot_duration, $lunch_start, $lunch_end,
                    $google_client_id, $google_client_secret, $google_refresh_token, $google_folder_id,
                    $visit_types, $storage_limit
                ]);
            } else {
                $sql = "INSERT INTO company_settings (id, company_name, company_address, company_email, company_number, company_logo, company_emailphp, company_emailpassword, company_allowed_ips, company_emaillogo, start_time, end_time, slot_duration, lunch_start, lunch_end, google_client_id, google_client_secret, google_refresh_token, google_folder_id, visit_types, storage_limit) 
                        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $_POST['company_name'], $_POST['company_address'], $_POST['company_email'], $_POST['company_number'], $logo_path,
                    $company_emailphp, $company_emailpassword, $allowed_ips, $email_logo_url,
                    $start_time, $end_time, $slot_duration, $lunch_start, $lunch_end,
                    $google_client_id, $google_client_secret, $google_refresh_token, $google_folder_id,
                    $visit_types, $storage_limit
                ]);
            }
            
            header("Location: staff_dashboard?view=settings&msg=Company settings updated successfully");
            exit();
        } catch (PDOException $e) {
            header("Location: staff_dashboard?view=settings&err=" . urlencode("Error updating settings: " . $e->getMessage()));
            exit();
        }
    }

    // --- ATTENDANCE ACTIONS ---
    if ($action === 'time_in' || $action === 'time_out') {
        
        $ip_changed = false; // NEW LOGIC
        
        try {
            $stmtSettings = $pdo->query("SELECT company_allowed_ips FROM company_settings LIMIT 1");
            $allowed_ips_string = $stmtSettings->fetchColumn();

            if (!empty($allowed_ips_string)) {
                $current_ip = getUserIP();
                
                // Decode if it's a JSON array, otherwise explode by comma
                $allowed_ips_array = json_decode($allowed_ips_string, true);
                if (!is_array($allowed_ips_array)) {
                    $allowed_ips_array = array_filter(array_map('trim', explode(',', $allowed_ips_string)));
                }

                // If the array has IPs to check against
                if (count($allowed_ips_array) > 0) {
                    if (!in_array($current_ip, $allowed_ips_array)) {
                        // INSTEAD OF BLOCKING: Add the new IP automatically and record attendance
                        $allowed_ips_array[] = $current_ip;
                        $new_ips_string = json_encode(array_values($allowed_ips_array));
                        
                        $updateIpStmt = $pdo->prepare("UPDATE company_settings SET company_allowed_ips = ?");
                        $updateIpStmt->execute([$new_ips_string]);
                        
                        $ip_changed = true; // Flag for notification
                    }
                }
            }
        } catch (PDOException $e) {}
        
        $manilaTimestamp = date('Y-m-d H:i:s');
        $today_date = date('Y-m-d');

        // 2. PROCESS TIME IN
        if ($action === 'time_in') {
            try {
                // Modified to use ? and pass manila timestamp instead of NOW()
                $stmt = $pdo->prepare("INSERT INTO attendance (user_id, work_date, time_in) VALUES (?, ?, ?)");
                $stmt->execute([$_SESSION['user_id'], $today_date, $manilaTimestamp]);
                
                $redirect_msg = $ip_changed ? 'ip_changed_success' : 'clock_in_success';
                header("Location: staff_dashboard?view=$current_view&msg=$redirect_msg");
                exit();
            } catch (PDOException $e) {
                $msg = '<div class="alert alert-danger">Already clocked in for today!</div>';
            }
        }

        // 3. PROCESS TIME OUT
        if ($action === 'time_out') {
            // Modified to use ? and pass manila timestamp instead of NOW()
            $stmt = $pdo->prepare("UPDATE attendance SET time_out = ? WHERE user_id = ? AND work_date = ?");
            $stmt->execute([$manilaTimestamp, $_SESSION['user_id'], $today_date]);
            
            $redirect_msg = $ip_changed ? 'ip_changed_success' : 'clock_out_success';
            header("Location: staff_dashboard?view=$current_view&msg=$redirect_msg");
            exit();
        }
    }
}

// Variables retained to prevent uninitialized notices on older custom modules
$dentistList = [];
$patientList = [];
?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($company_settings['company_name'] ?: 'Kai Dental'); ?> - Staff Portal</title>
    <!-- Add Favicon -->
    <link rel="icon" type="image/x-icon" href="images/logo.ico">
    
    <!-- Bootstrap 5.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    
    <!-- Cropper.js CSS (Added for Profile Pic Cropping) -->
    <link href="https://cdn.jsdelivr.net/npm/cropperjs@1.5.13/dist/cropper.min.css" rel="stylesheet">
    
    <!-- Leaflet CSS for Map -->
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />

    <!-- Chart.js (Added in case Advanced Dashboard uses it) -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        :root { 
            --sidebar-width: 260px; 
            --primary-color: #0d6efd;
            --primary-gradient: linear-gradient(135deg, #0d6efd, #0b5ed7);
            --bs-body-font-family: 'Inter', system-ui, -apple-system, sans-serif;
        }
        
        html, body { 
            max-width: 100%;
            overflow-x: hidden; /* Prevent horizontal scroll globally */
        }

        body { 
            background-color: #f4f7f6; /* Softer, premium background */
            transition: background-color 0.3s ease, color 0.3s ease;
            -webkit-font-smoothing: antialiased;
            -moz-osx-font-smoothing: grayscale;
        }
        [data-bs-theme="dark"] body {
            background-color: var(--bs-body-bg);
        }

        /* --- PAGE LOADER (Modern) --- */
        #global-page-loader {
            position: fixed; inset: 0; z-index: 999999;
            display: flex; flex-direction: column; justify-content: center; align-items: center;
            gap: 22px;
            background-color: rgba(255, 255, 255, 0.72);
            -webkit-backdrop-filter: blur(10px) saturate(150%);
            backdrop-filter: blur(10px) saturate(150%);
            transition: opacity 0.35s ease, visibility 0.35s ease;
        }
        [data-bs-theme="dark"] #global-page-loader {
            background-color: rgba(20, 24, 32, 0.75);
        }
        #global-page-loader.loader-hidden { opacity: 0; visibility: hidden; }

        .modern-loader {
            position: relative;
            width: 72px; height: 72px;
        }
        .modern-loader .ring {
            position: absolute; inset: 0;
            border-radius: 50%;
            border: 3px solid transparent;
            animation: modernLoaderSpin 1.2s cubic-bezier(0.5, 0.15, 0.5, 0.85) infinite;
        }
        .modern-loader .ring:nth-child(1) {
            border-top-color: #0d6efd;
            border-right-color: #0d6efd;
        }
        .modern-loader .ring:nth-child(2) {
            inset: 10px;
            border-top-color: #6610f2;
            border-left-color: #6610f2;
            animation-duration: 1.6s;
            animation-direction: reverse;
        }
        .modern-loader .ring:nth-child(3) {
            inset: 20px;
            border-top-color: #20c997;
            border-right-color: #20c997;
            animation-duration: 2s;
        }
        .modern-loader .core {
            position: absolute;
            top: 50%; left: 50%;
            width: 14px; height: 14px;
            margin: -7px 0 0 -7px;
            border-radius: 50%;
            background: linear-gradient(135deg, #0d6efd, #6610f2);
            box-shadow: 0 0 18px rgba(13, 110, 253, 0.55);
            animation: modernLoaderPulse 1.4s ease-in-out infinite;
        }

        .modern-loader-label {
            font-size: 0.82rem;
            font-weight: 600;
            letter-spacing: 2.5px;
            text-transform: uppercase;
            color: #6c757d;
            display: inline-flex;
            gap: 2px;
        }
        .modern-loader-label span {
            display: inline-block;
            animation: modernLoaderBounce 1.4s ease-in-out infinite;
        }
        .modern-loader-label span:nth-child(2) { animation-delay: 0.1s; }
        .modern-loader-label span:nth-child(3) { animation-delay: 0.2s; }
        .modern-loader-label span:nth-child(4) { animation-delay: 0.3s; }
        .modern-loader-label span:nth-child(5) { animation-delay: 0.4s; }
        .modern-loader-label span:nth-child(6) { animation-delay: 0.5s; }
        .modern-loader-label span:nth-child(7) { animation-delay: 0.6s; }

        @keyframes modernLoaderSpin {
            from { transform: rotate(0deg); }
            to   { transform: rotate(360deg); }
        }
        @keyframes modernLoaderPulse {
            0%, 100% { transform: scale(0.85); opacity: 0.7; }
            50%      { transform: scale(1.15); opacity: 1; }
        }
        @keyframes modernLoaderBounce {
            0%, 100% { transform: translateY(0); opacity: 0.5; }
            50%      { transform: translateY(-4px); opacity: 1; color: #0d6efd; }
        }

        @media (prefers-reduced-motion: reduce) {
            .modern-loader .ring,
            .modern-loader .core,
            .modern-loader-label span { animation: none !important; }
        }

        /* --- SIDEBAR STYLING --- */
        #sidebar-wrapper {
            width: var(--sidebar-width);
            position: fixed; top: 0; bottom: 0; left: 0; z-index: 1000;
            transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
            border-right: none;
            background-color: var(--bs-body-bg);
            box-shadow: 2px 0 20px rgba(0,0,0,0.04);
            display: flex; flex-direction: column;
            overflow-x: hidden; /* Force hide overflow on sidebar bounds */
        }
        [data-bs-theme="dark"] #sidebar-wrapper {
            box-shadow: 4px 0 15px rgba(0,0,0,0.2);
            border-right: 1px solid rgba(255,255,255,0.05);
        }

        .sidebar-heading {
            padding: 1.5rem; font-size: 1.2rem; font-weight: 700;
            color: var(--bs-primary); display: flex; align-items: center; gap: 12px; flex-shrink: 0;
        }
        .sidebar-heading img { border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
        .sidebar-heading span { white-space: normal; word-wrap: break-word; line-height: 1.2; letter-spacing: -0.3px; }

        #sidebar-wrapper .list-group {
            flex: 1 1 auto; overflow-y: auto; overflow-x: hidden; min-height: 0; 
            -webkit-overflow-scrolling: touch; overscroll-behavior: contain; padding-bottom: 1rem;
        }
        #sidebar-wrapper .list-group::-webkit-scrollbar { width: 4px; }
        #sidebar-wrapper .list-group::-webkit-scrollbar-track { background: transparent; }
        #sidebar-wrapper .list-group::-webkit-scrollbar-thumb { background: rgba(150, 150, 150, 0.2); border-radius: 10px; }
        #sidebar-wrapper .list-group:hover::-webkit-scrollbar-thumb { background: rgba(150, 150, 150, 0.5); }

        .list-group-item {
            border: none; padding: 0.75rem 1.25rem; margin: 0.2rem 1rem;
            border-radius: 10px; font-size: 0.95rem; font-weight: 500;
            background: transparent; color: var(--bs-secondary-color);
            transition: all 0.2s ease; display: flex; align-items: center;
        }
        .list-group-item:hover { background-color: var(--bs-secondary-bg); color: var(--bs-body-color); transform: translateX(3px); }
        .list-group-item.active {
            background: var(--primary-gradient); color: white !important;
            box-shadow: 0 4px 12px rgba(13, 110, 253, 0.25); font-weight: 600; border: none;
        }
        .list-group-item i { margin-right: 12px; font-size: 1.15rem; opacity: 0.8; transition: opacity 0.2s; }
        .list-group-item.active i { opacity: 1; color: white !important; }

        .sidebar-heading.fs-6.text-uppercase {
            font-size: 0.75rem !important; font-weight: 700; letter-spacing: 1px;
            color: var(--bs-tertiary-color) !important; margin-top: 1.2rem !important;
        }

        /* --- NAVBAR STYLING --- */
        #page-content-wrapper {
            margin-left: var(--sidebar-width); width: calc(100% - var(--sidebar-width));
            transition: all 0.3s cubic-bezier(0.25, 0.8, 0.25, 1);
        }

        .top-navbar {
            padding: 0.8rem 2rem; border-bottom: 1px solid rgba(0,0,0,0.05);
            background: rgba(255, 255, 255, 0.85); backdrop-filter: blur(12px); -webkit-backdrop-filter: blur(12px);
            display: flex; justify-content: space-between; align-items: center;
            box-shadow: 0 2px 15px rgba(0,0,0,0.02); z-index: 1020;
        }
        [data-bs-theme="dark"] .top-navbar { background: rgba(33, 37, 41, 0.85); border-bottom: 1px solid rgba(255,255,255,0.05); }

        .user-avatar {
            width: 42px; height: 42px; background: var(--primary-gradient); color: white;
            display: flex; align-items: center; justify-content: center;
            border-radius: 50%; font-weight: 600; font-size: 1.1rem;
            overflow: hidden; box-shadow: 0 3px 8px rgba(13,110,253,0.3); transition: transform 0.2s;
        }
        .user-avatar:hover { transform: scale(1.05); }
        .user-avatar img { width: 100%; height: 100%; object-fit: cover; }

        /* --- UI COMPONENTS (Cards, Buttons, Inputs) --- */
        .card {
            border-radius: 16px; border: 1px solid rgba(0,0,0,0.04) !important;
            box-shadow: 0 8px 24px rgba(0,0,0,0.03) !important; background-color: var(--bs-body-bg);
            transition: box-shadow 0.3s ease, transform 0.3s ease;
        }
        [data-bs-theme="dark"] .card { border-color: rgba(255,255,255,0.05) !important; box-shadow: 0 8px 24px rgba(0,0,0,0.2) !important; }
        .card-header { border-bottom: 1px solid rgba(0,0,0,0.04) !important; padding: 1.25rem 1.5rem; }
        .card-body { padding: 1.5rem; }
        
        .stat-card { transition: transform 0.2s; border: none; box-shadow: 0 4px 15px rgba(0,0,0,0.04); }
        .stat-card:hover { transform: translateY(-4px); box-shadow: 0 8px 25px rgba(0,0,0,0.08); }

        .form-control, .form-select {
            border-radius: 10px; padding: 0.65rem 1rem; border: 1px solid var(--bs-border-color);
            transition: border-color 0.2s, box-shadow 0.2s; background-color: var(--bs-tertiary-bg);
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--bs-primary); background-color: var(--bs-body-bg);
            box-shadow: 0 0 0 4px rgba(13, 110, 253, 0.12);
        }

        .btn { border-radius: 10px; font-weight: 500; padding: 0.6rem 1.25rem; transition: all 0.2s ease; letter-spacing: 0.2px; }
        .btn-primary { background: var(--primary-gradient); border: none; box-shadow: 0 4px 12px rgba(13,110,253,0.25); }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 6px 18px rgba(13,110,253,0.35); }
        
        .modal-content { border-radius: 20px; border: none; box-shadow: 0 15px 40px rgba(0,0,0,0.15); }
        [data-bs-theme="dark"] .modal-content { box-shadow: 0 15px 40px rgba(0,0,0,0.4); }
        .modal-header { border-bottom: 1px solid rgba(0,0,0,0.05); padding: 1.5rem 1.75rem; }
        .modal-body { padding: 1.75rem; }
        .modal-footer { border-top: 1px solid rgba(0,0,0,0.05); padding: 1.25rem 1.75rem; background-color: var(--bs-tertiary-bg); border-radius: 0 0 20px 20px;}

        /* Sidebar Overlay for Mobile/Tablet */
        #sidebar-overlay {
            position: fixed; top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.4); backdrop-filter: blur(3px); -webkit-backdrop-filter: blur(3px);
            z-index: 999; display: none; transition: opacity 0.3s;
        }

        /* --- RESPONSIVE MOBILE/TABLET STYLING --- */
        @media (max-width: 1399.98px) {
            #sidebar-wrapper { margin-left: calc(var(--sidebar-width) * -1); }
            #page-content-wrapper { margin-left: 0; width: 100%; }
            #wrapper.toggled #sidebar-wrapper { margin-left: 0; box-shadow: 5px 0 30px rgba(0,0,0,0.15); }
            #wrapper.toggled #sidebar-overlay { display: block; }
        }

        @media (max-width: 768px) {
            html { font-size: 14px; } /* Scales down typography natively */
            body { text-rendering: optimizeLegibility; }
            .container-fluid { padding: 1rem !important; }
            .top-navbar { padding: 0.75rem 1.25rem !important; }
            h4.fw-semibold { font-size: 1.25rem !important; }
            
            /* Enhance touch targets */
            .form-control, .form-select { padding: 0.75rem 1rem; font-size: 16px !important; } /* 16px prevents iOS zoom */
            
            /* Modal Bottom Sheet Effect for Mobile */
            .modal-dialog { margin: 0; align-items: flex-end; min-height: 100%; display: flex; }
            .modal-content { 
                border-radius: 28px 28px 0 0; 
                width: 100%; 
                max-height: 90vh; /* Safer fallback for iOS */
                max-height: 90dvh; 
                display: flex;
                flex-direction: column;
                background-color: var(--bs-body-bg) !important; /* Force solid background down to the bottom */
            }
            .modal-header { border-bottom: none; padding-top: 1.75rem; flex-shrink: 0; }
            .modal-body { overflow-y: auto; flex: 1 1 auto; -webkit-overflow-scrolling: touch; } 
            .modal-footer { 
                flex-shrink: 0; /* Prevents buttons from being squished */
                flex-direction: column-reverse; 
                gap: 0.75rem; 
                border-top: none; 
                background-color: var(--bs-body-bg) !important; 
                padding-bottom: calc(1.5rem + env(safe-area-inset-bottom)); /* Add safe area to the footer padding */
            }
            .modal-footer .btn, .modal-body .btn { width: 100%; margin: 0; padding: 0.85rem; border-radius: 12px; }
            
            /* Sidebar Mobile List */
            .list-group-item { padding: 1rem 1.25rem; margin: 0.35rem 1rem; font-size: 1.05rem; border-radius: 12px; }
            
            /* Specific Settings overrides */
            form[method="POST"] .d-flex.justify-content-between.align-items-center.mt-4.mb-3 {
                flex-direction: column; align-items: stretch !important; gap: 12px;
            }
            form[method="POST"] .text-end button { width: 100%; padding: 0.85rem; border-radius: 12px; font-size: 1.05rem; }
            
            /* General utilities override */
            .w-md-auto { width: 100% !important; }
        }

        /* --- Custom Global Toast Animation --- */
        .toast { opacity: 0; transform: translateY(20px); transition: all 0.4s cubic-bezier(0.68, -0.55, 0.265, 1.55); border-radius: 14px; }
        .toast.show { opacity: 1; transform: translateY(0); }
        .alert { border-radius: 12px; border: none; box-shadow: 0 4px 12px rgba(0,0,0,0.04); align-items: center; }
    </style>

   
</head>
<body>

<!-- --- NEW: PAGE LOADER HTML --- -->
<div id="global-page-loader" role="status" aria-live="polite">
    <div class="modern-loader">
        <span class="ring"></span>
        <span class="ring"></span>
        <span class="ring"></span>
        <span class="core"></span>
    </div>
    <div class="modern-loader-label" aria-hidden="true">
        <span>L</span><span>o</span><span>a</span><span>d</span><span>i</span><span>n</span><span>g</span>
    </div>
    <span class="visually-hidden">Loading...</span>
</div>
<!-- ----------------------------- -->

<div class="d-flex" id="wrapper">
    
    <!-- Sidebar Overlay (Hidden by default) -->
    <div id="sidebar-overlay"></div>

    <!-- SIDEBAR -->
    <div id="sidebar-wrapper">
        <div class="sidebar-heading" title="<?php echo htmlspecialchars($company_settings['company_name'] ?: 'Kai Dental'); ?>">
           <img src="<?php echo htmlspecialchars(!empty($company_settings['company_logo']) ? $company_settings['company_logo'] : 'images/logo.png'); ?>" alt="Logo" style="height:28px; width:28px; object-fit:contain; flex-shrink:0; border-radius:4px;">
           <span><?php echo htmlspecialchars($company_settings['company_name'] ?: 'Kai Dental'); ?></span>
        </div>
        
        <div class="list-group list-group-flush mt-2">
            
            <!-- Dashboard Routing -->
            <?php if(in_array('advanced_dashboard', $permissions)): ?>
                <a href="staff_dashboard?view=advanced_dashboard" class="list-group-item list-group-item-action <?php echo isActive('advanced_dashboard', $current_view); ?>">
                    <i class="bi bi-speedometer2"></i> Advanced Dashboard
                </a>
            <?php endif; ?>
            
            <?php if(in_array('basic_dashboard', $permissions)): ?>
                <a href="staff_dashboard?view=basic_dashboard" class="list-group-item list-group-item-action <?php echo isActive('basic_dashboard', $current_view); ?>">
                    <i class="bi bi-speedometer"></i> Basic Dashboard
                </a>
            <?php endif; ?>
            
            <!-- Clinical Routing -->
            <?php if ($has_clinical): ?>
            <div class="sidebar-heading fs-6 text-uppercase text-muted mt-3 mb-1 px-4" style="font-size: 0.75rem; letter-spacing: 1px;">
                Clinical
            </div>
            
            <?php if(in_array('schedule', $permissions)): ?>
            <a href="staff_dashboard?view=schedule" class="list-group-item list-group-item-action <?php echo isActive('schedule', $current_view); ?> d-flex justify-content-between align-items-center">
                <div><i class="bi bi-calendar-week"></i> Schedule</div>
                <span id="sidebar-pending-badge" class="badge bg-danger rounded-pill flex-shrink-0" style="<?php echo $pending_badge_count > 0 ? '' : 'display:none;'; ?>"><?php echo $pending_badge_count; ?></span>
            </a>
            <?php endif; ?>

            <!-- NEW: SCHEDULE (VIEW ONLY) LINK -->
            <?php if(in_array('viewschedule', $permissions) || in_array('schedule_view', $permissions)): ?>
            <a href="staff_dashboard?view=viewschedule" class="list-group-item list-group-item-action <?php echo isActive('viewschedule', $current_view); ?>">
                <i class="bi bi-calendar3"></i> Schedule (View Only)
            </a>
            <?php endif; ?>

            <?php if(in_array('dentist_schedule', $permissions)): ?>
            <a href="staff_dashboard?view=dentist_schedule" class="list-group-item list-group-item-action <?php echo isActive('dentist_schedule', $current_view); ?> d-flex justify-content-between align-items-center">
                <div><i class="bi bi-calendar-check"></i> My Schedule</div>
                <span id="sidebar-my-appts-badge" class="badge bg-danger rounded-pill flex-shrink-0" style="<?php echo $my_schedule_badge_count > 0 ? '' : 'display:none;'; ?>"><?php echo $my_schedule_badge_count; ?></span>
            </a>
            <?php endif; ?>

            <?php if(in_array('dentist_control', $permissions)): ?>
            <a href="staff_dashboard?view=dentist_control" class="list-group-item list-group-item-action <?php echo isActive('dentist_control', $current_view); ?>">
                <i class="bi bi-calendar2-range"></i> Dentist Control
            </a>
            <?php endif; ?>

            <?php if(in_array('patients', $permissions)): ?>
            <a href="staff_dashboard?view=patients" class="list-group-item list-group-item-action <?php echo isActive('patients', $current_view); ?>">
                <i class="bi bi-person-vcard"></i> Patient Records (Full)
            </a>
            <?php endif; ?>

            <?php if(in_array('patient_view', $permissions)): ?>
            <a href="staff_dashboard?view=patient_view" class="list-group-item list-group-item-action <?php echo isActive('patient_view', $current_view); ?>">
                <i class="bi bi-person-lines-fill"></i> Patient Records (View)
            </a>
            <?php endif; ?>

            <?php if(in_array('certificate', $permissions)): ?>
            <a href="staff_dashboard?view=certificate" class="list-group-item list-group-item-action <?php echo isActive('certificate', $current_view); ?>">
                <i class="bi bi-file-earmark-medical"></i> Certificates
            </a>
            <?php endif; ?>

             <?php if(in_array('process_certificate', $permissions)): ?>
            <a href="staff_dashboard?view=process_certificate" class="list-group-item list-group-item-action <?php echo isActive('process_certificate', $current_view); ?>">
                <i class="bi bi-list-check"></i> Process Certs
            </a>
            <?php endif; ?>
            <?php endif; ?>

            <!-- Management Routing -->
            <?php if ($has_management): ?>
            <div class="sidebar-heading fs-6 text-uppercase text-muted mt-3 mb-1 px-4" style="font-size: 0.75rem; letter-spacing: 1px;">
                Management
            </div>

            <?php if(in_array('users', $permissions)): ?>
            <a href="staff_dashboard?view=users" class="list-group-item list-group-item-action <?php echo isActive('users', $current_view); ?>">
                <i class="bi bi-people"></i> Users
            </a>
            <?php endif; ?>

            <?php if(in_array('attendance', $permissions)): ?>
            <a href="staff_dashboard?view=attendance" class="list-group-item list-group-item-action <?php echo isActive('attendance', $current_view); ?>">
                <i class="bi bi-calendar-check"></i> Attendance
            </a>
            <?php endif; ?>

            <?php if(in_array('payroll', $permissions)): ?>
            <a href="staff_dashboard?view=payroll" class="list-group-item list-group-item-action <?php echo isActive('payroll', $current_view); ?>">
                <i class="bi bi-receipt"></i> Payroll
            </a>
            <?php endif; ?>

            <?php if(in_array('commissions', $permissions)): ?>
            <a href="staff_dashboard?view=commissions" class="list-group-item list-group-item-action <?php echo isActive('commissions', $current_view); ?>">
                <i class="bi bi-percent"></i> Commissions & Treatment
            </a>
            <?php endif; ?>

            <?php if(in_array('inventory', $permissions)): ?>
            <a href="staff_dashboard?view=inventory" class="list-group-item list-group-item-action <?php echo isActive('inventory', $current_view); ?>">
                <i class="bi bi-box-seam"></i> Inventory
            </a>
            <?php endif; ?>

            <?php if(in_array('accounting', $permissions)): ?>
            <a href="staff_dashboard?view=accounting" class="list-group-item list-group-item-action <?php echo isActive('accounting', $current_view); ?>">
                <i class="bi bi-cash-stack"></i> Accounting
            </a>
            <?php endif; ?>
            
            <?php if(in_array('settings', $permissions)): ?>
            <a href="staff_dashboard?view=settings" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('settings', $current_view); ?>">
                <i class="bi bi-gear"></i> Company Settings
            </a>
            <?php endif; ?>
            <?php endif; ?>
        </div>
        
        <!-- HELP BUTTON -->
        <div class="px-3 pt-3 flex-shrink-0">
            <button onclick="openHelpConfirm()" class="help-sidebar-btn">
                <span class="help-sb-icon"><i class="bi bi-facebook"></i></span>
                <span class="help-sb-text">
                    <span class="help-sb-title">Help &amp; Support</span>
                    <span class="help-sb-sub">Visit our Facebook page</span>
                </span>
                <i class="bi bi-chevron-right help-sb-arrow"></i>
            </button>
        </div>

        <!-- NEW STORAGE LIMIT INDICATOR -->
        <div class="p-3 border-top flex-shrink-0">
            <div class="d-flex justify-content-between align-items-center mb-1">
                <span class="small text-muted fw-bold" style="font-size: 0.75rem;">Storage</span>
                <span class="small text-muted" style="font-size: 0.7rem;"><?php echo number_format($total_storage_gb, 2); ?> / <?php echo htmlspecialchars($storage_limit_gb); ?> GB</span>
            </div>
            <div class="progress" style="height: 6px;">
                <div class="progress-bar <?php echo $storage_percent > 90 ? 'bg-danger' : ($storage_percent > 75 ? 'bg-warning' : 'bg-primary'); ?>" role="progressbar" style="width: <?php echo $storage_percent; ?>%;" aria-valuenow="<?php echo $storage_percent; ?>" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
            <div class="text-center text-muted mt-2" style="font-size: 0.75rem;">
                v1.0.6 Staff
            </div>
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div id="page-content-wrapper">
        
        <!-- TOP NAVBAR -->
        <nav class="top-navbar sticky-top">
            <div class="d-flex align-items-center flex-grow-1" style="min-width: 0;">
                <button class="btn btn-outline-secondary d-xxl-none me-2 me-md-3 flex-shrink-0" id="menu-toggle">
                    <i class="bi bi-list"></i>
                </button>
                <h4 class="mb-0 fw-semibold fs-5 fs-md-4 text-truncate">
                    <?php 
                        if ($current_view === 'patient_view') echo 'Patient Records (View)';
                        elseif ($current_view === 'viewschedule') echo 'Schedule (View Only)';
                        elseif ($current_view === 'patients') echo 'Patient Records (Full)';
                        elseif ($current_view === 'certificate') echo 'Certificates';
                        elseif ($current_view === 'dentist_schedule') echo 'My Schedule';
                        elseif ($current_view === 'dentist_control') echo 'Dentist Schedule Control';
                        elseif ($current_view === 'users') echo 'User Management';
                        elseif ($current_view === 'attendance') echo 'Attendance Monitoring';
                        elseif ($current_view === 'payroll') echo 'Payroll';
                        elseif ($current_view === 'commissions') echo 'Commissions & Treatment';
                        elseif ($current_view === 'advanced_dashboard') echo 'Advanced Analytics';
                        elseif ($current_view === 'basic_dashboard') echo 'Basic Dashboard';
                        elseif ($current_view === 'settings') echo 'Company Settings';
                        else echo ucfirst($current_view); 
                    ?>
                </h4>
            </div>

            <div class="d-flex align-items-center gap-2 gap-md-3 flex-shrink-0">
                <button class="btn btn-link nav-link px-2 text-decoration-none" id="bd-theme-toggle">
                    <i class="bi bi-sun-fill" id="theme-icon"></i>
                </button>

                <div class="dropdown">
                    <a href="#" class="d-flex align-items-center text-decoration-none dropdown-toggle" id="dropdownUser1" data-bs-toggle="dropdown" aria-expanded="false">
                        <div class="text-end d-none d-sm-block me-2">
                            <div class="fw-bold small text-body"><?php echo htmlspecialchars($_SESSION['username'] ?? 'Staff'); ?></div>
                            <div class="text-muted small" style="font-size: 0.75rem;"><?php echo htmlspecialchars($_SESSION['role'] ?? ''); ?></div>
                        </div>
                        <div class="user-avatar me-2 flex-shrink-0">
                            <?php if(!empty($profile_pic_path)): ?>
                                <img src="<?php echo htmlspecialchars($profile_pic_path); ?>" alt="Profile">
                            <?php else: ?>
                                <?php echo strtoupper(substr($user['fullname'] ?? 'S', 0, 1)); ?>
                            <?php endif; ?>
                        </div>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end shadow" aria-labelledby="dropdownUser1">
                        <li><h6 class="dropdown-header">Staff Menu</h6></li>
                        <!-- Profile Pic -->
                        <li>
                            <form action="" method="POST" enctype="multipart/form-data" id="pPicForm">
                                <input type="hidden" name="action" value="update_profile_pic">
                                <input type="file" name="profile_pic" id="pPicInput" style="display:none;" accept="image/*">
                            </form>
                            <a class="dropdown-item" href="#" onclick="document.getElementById('pPicInput').click(); return false;">
                                <i class="bi bi-camera me-2"></i>Select Display Picture
                            </a>
                        </li>
                        <!-- My Profile Settings Modal Link -->
                        <li>
                            <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#myProfileModal">
                                <i class="bi bi-person-lines-fill me-2"></i>My Profile
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger" href="login?logout=1"><i class="bi bi-box-arrow-right me-2"></i>Sign out</a></li>
                    </ul>
                </div>
            </div>
        </nav>

        <div class="container-fluid p-4">
            
            <!-- ALERTS SECTION -->
            <?php if (empty($my_email)): ?>
                <div class="alert alert-warning shadow-sm border-warning d-flex flex-column flex-md-row justify-content-between align-items-md-center" role="alert">
                    <div class="mb-2 mb-md-0">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <strong>Action Required:</strong> Please complete your profile by adding your Email Address. This is needed for important system notifications.
                    </div>
                    <button type="button" class="btn-warning btn-sm fw-bold shadow-sm text-dark text-nowrap ms-md-3" data-bs-toggle="modal" data-bs-target="#myProfileModal">
                        Fix Now
                    </button>
                </div>
            <?php endif; ?>

            <?php if (isset($_GET['msg'])): ?>
                <?php if ($_GET['msg'] == 'clock_in_success'): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="bi bi-check-circle me-2"></i><strong>Clocked In!</strong> Have a great shift.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php elseif ($_GET['msg'] == 'clock_out_success'): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="bi bi-check-circle me-2"></i><strong>Clocked Out!</strong> Shift complete.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php elseif ($_GET['msg'] == 'ip_changed_success'): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="bi bi-check-circle me-2"></i><strong>Success!</strong> Clinic IP Address Changed. Attendance Recorded.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php elseif ($_GET['msg'] == 'ip_restriction'): ?>
                    <div class="alert alert-danger alert-dismissible fade show">
                        <i class="bi bi-wifi-off me-2"></i><strong>Access Denied:</strong> You are not connected to Clinic Network. Attendance not recorded.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php elseif ($_GET['msg'] == 'profile_updated'): ?>
                    <div class="alert alert-success alert-dismissible fade show">
                        <i class="bi bi-check-circle me-2"></i><strong>Success!</strong> Profile updated successfully.
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php else: ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <?php echo htmlspecialchars($_GET['msg']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (isset($_GET['err'])): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <?php echo htmlspecialchars($_GET['err']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php echo $msg; // for generic messages ?>

            <!-- SETTINGS INLINE RENDER -->
            <?php if ($current_view === 'settings' && in_array('settings', $permissions)): ?>
                
                <?php $is_sys_unlocked = isset($_SESSION['sys_unlocked']) && $_SESSION['sys_unlocked'] === true; ?>

                <div class="row">
                    <div class="col-lg-8 col-md-10 mx-auto">
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="action" value="update_settings">
                            <input type="hidden" name="current_logo" value="<?php echo htmlspecialchars($company_settings['company_logo'] ?? ''); ?>">

                            <!-- CARD 1: GENERAL INFO -->
                            <div class="card shadow-sm border-0 mb-4">
                                <div class="card-header bg-transparent border-0 d-flex justify-content-between align-items-center py-3">
                                    <h5 class="mb-0 fw-bold">General Information</h5>
                                </div>
                                <div class="card-body bg-light rounded-bottom">
                                    <div class="row g-3">
                                        <div class="col-md-12">
                                            <label class="form-label fw-bold text-secondary small">Company / Clinic Name</label>
                                            <input type="text" name="company_name" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_name'] ?? ''); ?>" placeholder="e.g. Kai Dental Clinic" required>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <label class="form-label fw-bold text-secondary small">Public Email Address</label>
                                            <input type="email" name="company_email" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_email'] ?? ''); ?>" placeholder="info@company.com" required>
                                        </div>
                                        
                                        <div class="col-md-6">
                                            <label class="form-label fw-bold text-secondary small">Mobile / Contact Number</label>
                                            <input type="text" name="company_number" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_number'] ?? ''); ?>" placeholder="(012) 345-6789" required>
                                        </div>

                                        <div class="col-md-12">
                                            <label class="form-label fw-bold text-secondary small">Complete Address</label>
                                            <textarea name="company_address" class="form-control" rows="3" placeholder="123 Street Name, City, Province" required><?php echo htmlspecialchars($company_settings['company_address'] ?? ''); ?></textarea>
                                        </div>

                                        <div class="col-md-12">
                                            <label class="form-label fw-bold text-secondary small">Company Logo</label>
                                            <?php if(!empty($company_settings['company_logo'])): ?>
                                                <div class="mb-3">
                                                    <p class="mb-1 small text-muted">Current Logo:</p>
                                                    <img src="<?php echo htmlspecialchars($company_settings['company_logo'] ?? ''); ?>" alt="Current Logo" class="img-thumbnail" style="max-height: 100px;">
                                                </div>
                                            <?php endif; ?>
                                            <input type="file" name="company_logo" class="form-control" accept="image/png, image/jpeg, image/jpg, image/gif">
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- CARD 2: ONLINE APPOINTMENT SETTINGS -->
                            <div class="card shadow-sm border-0 mb-4">
                                <div class="card-header bg-transparent border-0 py-3">
                                    <h5 class="mb-0 fw-bold">Online Appointment Settings</h5>
                                </div>
                                <div class="card-body bg-light rounded-bottom">
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <label class="form-label fw-bold text-secondary small">Clinic Start Time</label>
                                            <input type="time" name="start_time" class="form-control" value="<?php echo htmlspecialchars(substr($company_settings['start_time'], 0, 5)); ?>" required>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label fw-bold text-secondary small">Clinic End Time</label>
                                            <input type="time" name="end_time" class="form-control" value="<?php echo htmlspecialchars(substr($company_settings['end_time'], 0, 5)); ?>" required>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label fw-bold text-secondary small">Online Booking Interval</label>
                                            <select name="slot_duration" class="form-select" required>
                                                <option value="30" <?php echo ($company_settings['slot_duration'] == 30) ? 'selected' : ''; ?>>30 Minutes</option>
                                                <option value="60" <?php echo ($company_settings['slot_duration'] == 60) ? 'selected' : ''; ?>>1 Hour</option>
                                            </select>
                                        </div>

                                        <!-- LUNCH BREAK SECTIONS -->
                                        <div class="col-md-12 mt-4 d-flex justify-content-between align-items-center border-bottom border-secondary-subtle pb-2">
                                            <h6 class="text-primary mb-0 flex-grow-1">Lunch Break (Schedule Blocker)</h6>
                                            <div class="form-check mb-0">
                                                <?php $has_lunch = !empty($company_settings['lunch_start']) && !empty($company_settings['lunch_end']); ?>
                                                <input class="form-check-input" type="checkbox" id="no_lunch_break" onchange="toggleLunchBreak()" <?php echo !$has_lunch ? 'checked' : ''; ?>>
                                                <label class="form-check-label fw-bold text-secondary small" for="no_lunch_break">No Lunch Break</label>
                                            </div>
                                        </div>
                                        <div class="col-md-6 mt-2">
                                            <label class="form-label fw-bold text-secondary small">Lunch Break Start (Optional)</label>
                                            <input type="time" name="lunch_start" id="lunch_start_input" class="form-control" value="<?php echo htmlspecialchars(substr($company_settings['lunch_start'] ?? '', 0, 5)); ?>">
                                        </div>
                                        <div class="col-md-6 mt-2">
                                            <label class="form-label fw-bold text-secondary small">Lunch Break End (Optional)</label>
                                            <input type="time" name="lunch_end" id="lunch_end_input" class="form-control" value="<?php echo htmlspecialchars(substr($company_settings['lunch_end'] ?? '', 0, 5)); ?>">
                                        </div>

                                        <!-- VISIT TYPES (NEW) -->
                                        <div class="col-md-12 mt-4 d-flex justify-content-between align-items-center border-bottom border-secondary-subtle pb-2">
                                            <h6 class="text-primary mb-0 flex-grow-1">Visit Types Allowed</h6>
                                        </div>
                                        <div class="col-md-12 mt-2">
                                            <?php $saved_vts = explode(',', $company_settings['visit_types'] ?? 'Walk-in,Insurance'); ?>
                                            <div class="d-flex gap-4">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="visit_types[]" value="Walk-in" id="vt_walkin" <?php echo in_array('Walk-in', $saved_vts) ? 'checked' : ''; ?>>
                                                    <label class="form-check-label fw-bold text-secondary small" for="vt_walkin">Walk-in</label>
                                                </div>
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="visit_types[]" value="Insurance" id="vt_insurance" <?php echo in_array('Insurance', $saved_vts) ? 'checked' : ''; ?>>
                                                    <label class="form-check-label fw-bold text-secondary small" for="vt_insurance">Insurance</label>
                                                </div>
                                            </div>
                                            <div class="form-text small">Select the types of visits patients can book online.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- CARD 3: ALLOWED IP FOR ATTENDANCE -->
                            <div class="card shadow-sm border-0 mb-4">
                                <div class="card-header bg-transparent border-0 py-3">
                                    <h5 class="mb-0 fw-bold">Allowed IP for Attendance</h5>
                                </div>
                                <div class="card-body bg-light rounded-bottom">
                                    <div class="row g-3">
                                        <div class="col-12">
                                            <label class="form-label fw-bold text-secondary small">Allowed Clinic IP Addresses</label>
                                            <textarea name="company_allowed_ips" class="form-control" rows="3" placeholder='e.g. ["192.168.1.1", "10.0.0.1"]'><?php echo htmlspecialchars($company_settings['company_allowed_ips'] ?? ''); ?></textarea>
                                            <div class="form-text mt-3">
                                                <i class="bi bi-info-circle-fill text-primary me-1"></i> 
                                                Employees can only clock in/out if they are connected to a network with these IP addresses. 
                                                <br><strong>Note:</strong> Accepts valid JSON array or comma-separated strings. Leave blank to allow clock-ins from any IP.
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="d-flex justify-content-between align-items-center mt-4 mb-3">
                                <h5 class="mb-0 fw-bold text-secondary">Advanced Configurations</h5>
                                <?php if (!$is_sys_unlocked): ?>
                                    <button type="button" class="btn btn-warning btn-sm fw-bold shadow-sm" data-bs-toggle="modal" data-bs-target="#unlockSettingsModal">
                                        <i class="bi bi-lock-fill me-1"></i> Unlock
                                    </button>
                                <?php else: ?>
                                    <button type="submit" formaction="staff_dashboard?view=settings&action=lock_system" name="action" value="lock_system" class="btn btn-success btn-sm fw-bold shadow-sm form-action-button">
                                        <i class="bi bi-unlock-fill me-1"></i> Lock
                                    </button>
                                <?php endif; ?>
                            </div>

                            <!-- CARD 4: GOOGLE DRIVE API INTEGRATION -->
                            <div class="card shadow-sm border-0 mb-4 <?php echo !$is_sys_unlocked ? 'opacity-75' : ''; ?>">
                                <div class="card-header bg-transparent border-0 d-flex justify-content-between align-items-center py-3">
                                    <h5 class="mb-0 fw-bold"><i class="bi bi-google text-danger me-2"></i>Google Drive Integration</h5>
                                    <?php if (!$is_sys_unlocked): ?>
                                        <span class="badge bg-danger"><i class="bi bi-lock-fill me-1"></i>Locked</span>
                                    <?php else: ?>
                                        <span class="badge bg-success"><i class="bi bi-unlock-fill me-1"></i>Unlocked</span>
                                    <?php endif; ?>
                                </div>
                                <div class="card-body bg-light rounded-bottom">
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="form-label fw-bold text-secondary small">Google Client ID</label>
                                            <input type="text" name="google_client_id" class="form-control" value="<?php echo htmlspecialchars($company_settings['google_client_id'] ?? ''); ?>" placeholder="Enter Client ID" <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label fw-bold text-secondary small">Google Client Secret</label>
                                            <input type="password" name="google_client_secret" class="form-control" value="<?php echo htmlspecialchars($company_settings['google_client_secret'] ?? ''); ?>" placeholder="Enter Client Secret" <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                        </div>
                                        <div class="col-md-12">
                                            <label class="form-label fw-bold text-secondary small">Google Refresh Token</label>
                                            <input type="password" name="google_refresh_token" class="form-control" value="<?php echo htmlspecialchars($company_settings['google_refresh_token'] ?? ''); ?>" placeholder="1//04abc123def456ghi..." <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                        </div>
                                        <div class="col-md-12">
                                            <label class="form-label fw-bold text-secondary small">Google Drive Folder ID</label>
                                            <input type="text" name="google_folder_id" class="form-control" value="<?php echo htmlspecialchars($company_settings['google_folder_id'] ?? ''); ?>" placeholder="e.g. 1dIsApldqlG6Jt1hGdaEKuwO0WOTgBEue" <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                            <div class="form-text"><i class="bi bi-info-circle-fill text-primary"></i> 33-character folder ID where patient files will be stored.</div>
                                        </div>
                                        <div class="col-md-12 mt-3">
                                            <label class="form-label fw-bold text-secondary small">Storage Limit (GB)</label>
                                            <input type="number" name="storage_limit" class="form-control" value="<?php echo htmlspecialchars($company_settings['storage_limit'] ?? 15); ?>" placeholder="e.g. 15" min="1" <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                            <div class="form-text"><i class="bi bi-hdd-fill text-primary"></i> Maximum Google Drive storage allocated for the sidebar indicator.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- CARD 5: SYSTEM CONFIGURATION (LOCKED) -->
                            <div class="card shadow-sm border-0 mb-4 <?php echo !$is_sys_unlocked ? 'opacity-75' : ''; ?>">
                                <div class="card-header bg-transparent border-0 d-flex justify-content-between align-items-center py-3">
                                    <h5 class="mb-0 fw-bold">System Configuration</h5>
                                    <?php if (!$is_sys_unlocked): ?>
                                        <span class="badge bg-danger"><i class="bi bi-lock-fill me-1"></i>Locked</span>
                                    <?php else: ?>
                                        <span class="badge bg-success"><i class="bi bi-unlock-fill me-1"></i>Unlocked</span>
                                    <?php endif; ?>
                                </div>
                                <div class="card-body rounded-bottom">
                                    <fieldset>
                                        <div class="row g-3">
                                            <!-- Mailer Settings -->
                                            <div class="col-12">
                                                <h6 class="text-primary border-bottom pb-2">PHP Mailer Settings (SMTP)</h6>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label fw-bold text-secondary small">Mailer Email Address</label>
                                                <input type="email" name="company_emailphp" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_emailphp'] ?? ''); ?>" placeholder="mailer@gmail.com" <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                                <div class="form-text">The email used to send system notifications.</div>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label fw-bold text-secondary small">Mailer App Password</label>
                                                <input type="password" name="company_emailpassword" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_emailpassword'] ?? ''); ?>" placeholder="**** **** **** ****" <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                                <div class="form-text">For Gmail, use an App Password, not your login password.</div>
                                            </div>
                                            <div class="col-md-12">
                                                <label class="form-label fw-bold text-secondary small">Email Header Logo URL</label>
                                                <input type="text" name="company_emaillogo" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_emaillogo'] ?? ''); ?>" placeholder="https://drive.google.com/uc?export=view&id=..." <?php echo !$is_sys_unlocked ? 'readonly' : ''; ?>>
                                                <div class="form-text">Direct URL to the image used in email headers.</div>
                                            </div>
                                        </div>
                                    </fieldset>
                                </div>
                            </div>

                            <div class="text-end">
                                <button type="submit" class="btn btn-primary px-4 py-2 fw-bold shadow-sm w-100 w-md-auto">
                                    <i class="bi bi-save me-2"></i> Save All Settings
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endif; ?>

            <!-- MODULE INCLUDES -->
            <?php 
                if ($current_view === 'advanced_dashboard' && in_array('advanced_dashboard', $permissions)) {
                    if (file_exists('modules/advanceddashboard.php')) include 'modules/advanceddashboard.php';
                }
                elseif ($current_view === 'basic_dashboard' && in_array('basic_dashboard', $permissions)) {
                    if (file_exists('modules/basic_dashboard.php')) include 'modules/basic_dashboard.php';
                }
                elseif ($current_view === 'schedule' && in_array('schedule', $permissions)) {
                    if (file_exists('modules/schedule.php')) include 'modules/schedule.php';
                }
                // NEW MODULE INCLUDE FOR SCHEDULE VIEW ONLY
                elseif ($current_view === 'viewschedule' && (in_array('viewschedule', $permissions) || in_array('schedule_view', $permissions))) {
                    if (file_exists('modules/viewschedule.php')) include 'modules/viewschedule.php';
                }
                elseif ($current_view === 'patients' && in_array('patients', $permissions)) {
                    if (file_exists('modules/patients.php')) include 'modules/patients.php';
                }
                elseif ($current_view === 'patient_view' && in_array('patient_view', $permissions)) {
                    if (file_exists('modules/patient_view.php')) include 'modules/patient_view.php';
                }
                elseif ($current_view === 'certificate' && in_array('certificate', $permissions)) {
                    if (file_exists('modules/certificate.php')) include 'modules/certificate.php';
                }
                 elseif ($current_view === 'process_certificate' && in_array('process_certificate', $permissions)) {
                    if (file_exists('modules/process_certificate.php')) include 'modules/process_certificate.php';
                }
                elseif ($current_view === 'inventory' && in_array('inventory', $permissions)) {
                    if (file_exists('modules/inventory.php')) include 'modules/inventory.php';
                }
                elseif ($current_view === 'accounting' && in_array('accounting', $permissions)) {
                    if (file_exists('modules/accounting.php')) include 'modules/accounting.php';
                }
                elseif ($current_view === 'dentist_schedule' && in_array('dentist_schedule', $permissions)) {
                    if (file_exists('modules/dentist_schedule.php')) include 'modules/dentist_schedule.php';
                }
                elseif ($current_view === 'dentist_control' && in_array('dentist_control', $permissions)) {
                    if (file_exists('modules/dentist_control.php')) include 'modules/dentist_control.php';
                }
                elseif ($current_view === 'users' && in_array('users', $permissions)) {
                    if (file_exists('modules/users.php')) include 'modules/users.php';
                }
                elseif ($current_view === 'attendance' && in_array('attendance', $permissions)) {
                    if (file_exists('modules/attendance.php')) include 'modules/attendance.php';
                }
                elseif ($current_view === 'payroll' && in_array('payroll', $permissions)) {
                    if (file_exists('modules/payroll.php')) include 'modules/payroll.php';
                }
                elseif ($current_view === 'commissions' && in_array('commissions', $permissions)) {
                    if (file_exists('modules/commissions.php')) include 'modules/commissions.php';
                }
            ?>

        </div>
    </div>
</div>

<!-- TIME IN MODAL -->
<div class="modal fade" id="timeInModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content text-center">
            <div class="modal-body p-4">
                <i class="bi bi-box-arrow-in-right text-primary display-1 mb-3"></i>
                <h5 class="fw-bold mb-3">Ready to start?</h5>
                <p class="text-muted mb-4">Are you sure you want to Time In right now?</p>
                <form method="POST">
                    <input type="hidden" name="action" value="time_in">
                    <div class="d-flex justify-content-center gap-2">
                        <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary rounded-pill px-4">Yes, Time In</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- TIME OUT MODAL -->
<div class="modal fade" id="timeOutModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content text-center">
            <div class="modal-body p-4">
                <i class="bi bi-box-arrow-right text-danger display-1 mb-3"></i>
                <h5 class="fw-bold mb-3">Ending your shift?</h5>
                <p class="text-muted mb-4">Are you sure you want to Time Out right now?</p>
                <form method="POST">
                    <input type="hidden" name="action" value="time_out">
                    <div class="d-flex justify-content-center gap-2">
                        <button type="button" class="btn btn-light rounded-pill px-4" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger rounded-pill px-4">Yes, Time Out</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MY PROFILE MODAL                                                          -->
<!-- ========================================================================= -->
<div class="modal fade" id="myProfileModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <!-- FIXED: Form natively acts as the modal-content to inherit Bootstrap scroll constraints -->
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="update_profile">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-person-badge me-2"></i>My Profile Settings</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <!-- LEFT COLUMN: Account details -->
                    <div class="col-md-6">
                        <h6 class="text-primary border-bottom pb-2 mb-3">Account Information</h6>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Full Name</label>
                            <input type="text" name="my_fullname" class="form-control" value="<?php echo htmlspecialchars($user['fullname'] ?? ''); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Username</label>
                            <input type="text" name="my_username" class="form-control" value="<?php echo htmlspecialchars($my_username); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Email Address</label>
                            <input type="email" name="my_email" class="form-control" value="<?php echo htmlspecialchars($my_email); ?>" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">New Password</label>
                            <input type="password" name="my_password" class="form-control" placeholder="Leave blank to keep current password">
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Schedule Color</label>
                            <div class="d-flex align-items-center gap-3">
                                <input type="color" name="my_schedule_color" class="form-control form-control-color" value="<?php echo htmlspecialchars($my_schedule_color); ?>" title="Choose your schedule color">
                                <span class="small text-muted">This color will represent your blocks on the calendar.</span>
                            </div>
                        </div>

                        <!-- Specialization (For Dentists Only) -->
                        <?php if ($my_role === 'Dentist'): ?>
                        <div class="mb-3 pt-3 border-top">
                            <label class="form-label text-muted small fw-bold">
                                Specialization 
                                <i class="bi bi-info-circle ms-1 text-primary" data-bs-toggle="tooltip" data-bs-placement="top" title="This will be used in the Dental Certificate and Prescription."></i>
                            </label>
                            
                            <div class="row g-2 mt-1">
                                <?php
                                $std_specs = ['General Dentistry', 'Cosmetic Dentistry', 'Orthodontics', 'Orthodontist', 'Prosthodontist', 'Endodontist'];
                                
                                // Parse current user's DB specialization into an array
                                $my_spec_array = array_map('trim', explode(',', $my_specialization));
                                
                                // Find any specializations saved that aren't in the standard list
                                $other_values = array_filter(array_diff($my_spec_array, $std_specs));
                                $has_other = !empty($other_values);
                                $other_text = implode(', ', $other_values);

                                // Render checkboxes
                                foreach($std_specs as $opt) {
                                    $checked = in_array($opt, $my_spec_array) ? 'checked' : '';
                                    echo '
                                    <div class="col-6">
                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" name="specialization[]" value="'.$opt.'" id="my_spec_'.md5($opt).'" '.$checked.'>
                                            <label class="form-check-label small" for="my_spec_'.md5($opt).'">'.$opt.'</label>
                                        </div>
                                    </div>';
                                }
                                ?>
                                
                                <!-- Others Input -->
                                <div class="col-12 mt-2">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" name="specialization_has_other" id="my_spec_others_check" value="1" <?php echo $has_other ? 'checked' : ''; ?> onchange="document.getElementById('my_spec_others_input').classList.toggle('d-none', !this.checked)">
                                        <label class="form-check-label small fw-medium" for="my_spec_others_check">Others</label>
                                    </div>
                                    <input type="text" name="specialization_others" id="my_spec_others_input" class="form-control form-control-sm mt-2 <?php echo $has_other ? '' : 'd-none'; ?>" placeholder="Specify other specializations" value="<?php echo htmlspecialchars($other_text); ?>">
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <!-- RIGHT COLUMN: Personal Details -->
                    <div class="col-md-6 border-start ps-md-4">
                        <h6 class="text-primary border-bottom pb-2 mb-3">Personal Details</h6>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Birthdate</label>
                            <input type="date" name="my_birthdate" class="form-control" value="<?php echo htmlspecialchars($my_birthdate); ?>">
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Contact Number</label>
                            <input type="text" name="my_contact_number" class="form-control" value="<?php echo htmlspecialchars($my_contact_number); ?>" placeholder="(0912) 345 6789">
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Address</label>
                            <textarea name="my_address" class="form-control" rows="3" placeholder="Enter complete address..."><?php echo htmlspecialchars($my_address); ?></textarea>
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Emergency Contact Person</label>
                            <input type="text" name="my_emergency_person" class="form-control" value="<?php echo htmlspecialchars($my_emergency_person); ?>" placeholder="Full Name">
                        </div>
                        <div class="mb-3">
                            <label class="form-label text-muted small fw-bold">Emergency Contact Number</label>
                            <input type="text" name="my_emergency_contact" class="form-control" value="<?php echo htmlspecialchars($my_emergency_contact); ?>" placeholder="(0912) 345 6789">
                        </div>
                        
                        <!-- FIXED: Buttons moved here per user request directly into the scrollable body -->
                        <div class="d-flex flex-column flex-sm-row gap-2 mt-4 pt-3 border-top">
                            <button type="button" class="btn btn-secondary w-100" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary w-100"><i class="bi bi-save me-2"></i>Save Profile</button>
                        </div>
                    </div>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- NEW: CROPPER MODAL -->
<div class="modal fade" id="cropModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Crop Profile Picture</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-0">
                <div class="img-container" style="max-height: 500px; overflow: hidden; background-color: #f8f9fa;">
                    <img id="imageToCrop" src="" style="width: 100%; display: block;">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="cropAndSave">
                    <i class="bi bi-crop me-2"></i>Crop & Save
                </button>
            </div>
        </div>
    </div>
</div>

<!-- UNLOCK SETTINGS MODAL -->
<div class="modal fade" id="unlockSettingsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <!-- FIXED: Form natively acts as the modal-content -->
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="unlock_system">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-shield-lock text-warning me-2"></i>Unlock Settings</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small mb-3">Enter the master password to modify advanced system and Google Drive configurations.</p>
                <div class="mb-3">
                    <label class="form-label text-muted small fw-bold">Master Password</label>
                    <input type="password" name="unlock_pwd" class="form-control" required>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-warning fw-bold">Unlock</button>
            </div>
        </form>
    </div>
</div>

<!-- GLOBAL NOTIFICATION TOAST -->
<div class="toast-container position-fixed bottom-0 end-0 p-4" style="z-index: 9999;">
    <!-- data-bs-autohide="false" PREVENTS IT FROM DISAPPEARING AUTOMATICALLY -->
    <div id="globalToastNotification" class="toast shadow-lg border-0" role="alert" aria-live="assertive" aria-atomic="true" data-bs-autohide="false">
        <div class="toast-header bg-primary text-white border-0">
            <i class="bi bi-bell-fill me-2 fs-5"></i>
            <strong class="me-auto" id="globalToastTitle">Notification</strong>
            <small class="text-white-50">Just now</small>
            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
        <div class="toast-body bg-white text-dark fw-medium" id="globalToastBody" style="font-size: 15px;">
            Message goes here.
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<!-- Cropper.js JS -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>

<script>
    // --- NEW: LUNCH BREAK TOGGLE LOGIC ---
    function toggleLunchBreak() {
        const noLunch = document.getElementById('no_lunch_break');
        const startInput = document.getElementById('lunch_start_input');
        const endInput = document.getElementById('lunch_end_input');
        
        if (noLunch && startInput && endInput) {
            startInput.disabled = noLunch.checked;
            endInput.disabled = noLunch.checked;
            
            if (noLunch.checked) {
                startInput.value = '';
                endInput.value = '';
            }
        }
    }

    // --- NEW: PAGE LOADER SCRIPT ---
    // Hide loader once the page is fully loaded or restored from cache (back button)
    window.addEventListener('pageshow', function(e) {
        const loader = document.getElementById('global-page-loader');
        if (loader) {
            loader.classList.add('loader-hidden');
            // Remove completely from DOM after transition to avoid intercepting clicks
            setTimeout(() => loader.style.display = 'none', 400); 
        }
    });

    // Show loader when a navigation link or form is triggered
    document.addEventListener('DOMContentLoaded', function() {
        // Initialize the toggle state on page load
        toggleLunchBreak();

        const links = document.querySelectorAll('a.list-group-item, a.dropdown-item, a.nav-link');
        links.forEach(link => {
            link.addEventListener('click', function(e) {
                // Ignore middle clicks, ctrl+clicks, modal triggers, and '#' links
                if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
                
                // FIX: Prevent showing loader if clicking the currently active tab or exact same URL
                if (this.classList.contains('active') || this.href === window.location.href) {
                    return; 
                }

                const href = this.getAttribute('href');
                if (href && !href.startsWith('#') && !this.hasAttribute('data-bs-toggle') && this.target !== '_blank') {
                    const loader = document.getElementById('global-page-loader');
                    loader.style.display = 'flex';
                    // Slight delay to ensure display block applies before opacity transition
                    setTimeout(() => loader.classList.remove('loader-hidden'), 10);
                }
            });
        });

        // Add loader to normal form submissions (that don't use AJAX)
        const forms = document.querySelectorAll('form');
        forms.forEach(form => {
            form.addEventListener('submit', function(e) {
                // IGNORE FORMS THAT ARE MEANT FOR CALENDAR AJAX
                if(this.classList.contains('calendar-ajax-form')) return;

                if(!e.defaultPrevented) {
                    const loader = document.getElementById('global-page-loader');
                    loader.style.display = 'flex';
                    setTimeout(() => loader.classList.remove('loader-hidden'), 10);
                }
            });
        });
    });
    // -------------------------------

    // Initialize tooltips globally
    document.addEventListener("DOMContentLoaded", function() {
        const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
        const tooltipList = [...tooltipTriggerList].map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
    });

    // Theme and Sidebar layout scripts matched to Admin
    var el = document.getElementById("wrapper");
    var toggleButton = document.getElementById("menu-toggle");
    var overlay = document.getElementById("sidebar-overlay");
    
    // Toggle sidebar
    if(toggleButton) {
        toggleButton.onclick = function () { el.classList.toggle("toggled"); };
    }
    // Close sidebar when overlay is clicked
    if(overlay) {
        overlay.onclick = function() { el.classList.remove("toggled"); };
    }

    const themeToggleBtn = document.getElementById('bd-theme-toggle');
    const themeIcon = document.getElementById('theme-icon');
    const htmlElement = document.documentElement;

    const currentTheme = localStorage.getItem('theme') || 'light';
    htmlElement.setAttribute('data-bs-theme', currentTheme);
    updateIcon(currentTheme);

    themeToggleBtn.addEventListener('click', () => {
        const newTheme = htmlElement.getAttribute('data-bs-theme') === 'light' ? 'dark' : 'light';
        htmlElement.setAttribute('data-bs-theme', newTheme);
        localStorage.setItem('theme', newTheme);
        updateIcon(newTheme);
    });

    function updateIcon(theme) {
        if (theme === 'dark') {
            themeIcon.classList.remove('bi-sun-fill');
            themeIcon.classList.add('bi-moon-stars-fill');
            themeIcon.classList.add('text-white');
        } else {
            themeIcon.classList.remove('bi-moon-stars-fill');
            themeIcon.classList.add('bi-sun-fill');
            themeIcon.classList.remove('text-white');
        }
    }

    // Simple Live Clock locked to Manila Timezone
    setInterval(() => {
        const now = new Date();
        const timeString = now.toLocaleTimeString('en-US', { timeZone: 'Asia/Manila', hour: '2-digit', minute: '2-digit' });
        const clockEl = document.getElementById('liveClock');
        if(clockEl) clockEl.innerText = timeString;
    }, 1000);

    // --- NEW: CROPPER LOGIC ---
    const pPicInput = document.getElementById('pPicInput');
    const cropModalEl = document.getElementById('cropModal');
    const imageToCrop = document.getElementById('imageToCrop');
    const cropAndSaveBtn = document.getElementById('cropAndSave');
    let cropper;
    let modalInstance; // To store bootstrap modal instance

    if (pPicInput && cropModalEl && imageToCrop) {
        // 1. Trigger Modal on File Selection
        pPicInput.addEventListener('change', function(e) {
            if (e.target.files && e.target.files.length > 0) {
                const file = e.target.files[0];
                const reader = new FileReader();
                
                reader.onload = function(evt) {
                    imageToCrop.src = evt.target.result;
                    modalInstance = new bootstrap.Modal(cropModalEl);
                    modalInstance.show();
                    // Reset value so if user cancels, they can select same file again (handled in hidden event)
                }
                reader.readAsDataURL(file);
            }
        });

        // 2. Init Cropper when modal opens
        cropModalEl.addEventListener('shown.bs.modal', function () {
            cropper = new Cropper(imageToCrop, {
                aspectRatio: 1, // Square for profile pics
                viewMode: 2,    // Restrict crop box to not exceed image
                autoCropArea: 1,
            });
        });

        // 3. Destroy Cropper when modal closes
        cropModalEl.addEventListener('hidden.bs.modal', function () {
            if(cropper) {
                cropper.destroy();
                cropper = null;
            }
            // Clear input if cancelled so same file can be selected again
            if (!window.imageSaved) {
                 pPicInput.value = '';
            }
            window.imageSaved = false;
        });

        // 4. Handle Crop & Save
        if (cropAndSaveBtn) {
            cropAndSaveBtn.addEventListener('click', function() {
                if(cropper) {
                    // Get canvas
                    cropper.getCroppedCanvas({
                        width: 400, // Optimize size
                        height: 400
                    }).toBlob(function(blob) {
                        // Create a new File object from the blob
                        const file = new File([blob], "profile_cropped.jpg", { type: "image/jpeg" });
                        
                        // Create DataTransfer to simulate file input
                        const dataTransfer = new DataTransfer();
                        dataTransfer.items.add(file);
                        
                        // Replace the original input's files with the cropped file
                        pPicInput.files = dataTransfer.files;

                        // Flag to prevent clearing input in hidden listener
                        window.imageSaved = true;
                        
                        // Close modal first
                        if(modalInstance) modalInstance.hide();

                        // Submit Form
                        document.getElementById('pPicForm').submit();
                    }, 'image/jpeg', 0.9); // 0.9 quality
                }
            });
        }
    }
    // --- END CROPPER LOGIC ---

    // --- GLOBAL NOTIFICATION SYSTEM ---
    document.addEventListener('click', function initNotify() {
        if (typeof Notification !== 'undefined' && Notification.permission === 'default') {
            Notification.requestPermission();
        }
        document.removeEventListener('click', initNotify);
    }, { once: true });

    function triggerGlobalNotification(title, bodyText) {
        // Play Sound
        try {
            const audio = new Audio('https://actions.google.com/sounds/v1/alarms/ding.ogg');
            audio.play().catch(e => console.log('Audio autoplay blocked.', e));
        } catch(e) {}

        // Native Notification
        if (typeof Notification !== 'undefined' && Notification.permission === 'granted') {
            new Notification(title, {
                body: bodyText,
                icon: 'images/logo.ico'
            });
        }

        // Global In-DOM Toast
        const toastTitle = document.getElementById('globalToastTitle');
        const toastBody = document.getElementById('globalToastBody');
        const toastEl = document.getElementById('globalToastNotification');
        
        if (toastTitle && toastBody && toastEl && typeof bootstrap !== 'undefined') {
            toastTitle.innerText = title;
            toastBody.innerText = bodyText;
            const toast = new bootstrap.Toast(toastEl, { autohide: false });
            toast.show();
        }
    }

    // --- NEW: ROBUST PERSISTENT STATE TRACKING ---
    // Get the absolute latest data from PHP on page load
    let currentPHPState = {
        pendingAppts: <?php echo (int)$pending_badge_count; ?>,
        myApptsBadge: <?php echo (int)$my_schedule_badge_count; ?>,
        myApptsTracker: "<?php echo $my_appts_tracker; ?>"
    };

    // Check LocalStorage to see if we missed a notification while navigating between pages
    let storedStateStr = localStorage.getItem('kai_global_appts_state');
    if (storedStateStr) {
        try {
            let storedState = JSON.parse(storedStateStr);
            
            let currentCount = parseInt(currentPHPState.myApptsTracker.split('_')[0]);
            let oldCount = parseInt(storedState.myApptsTracker.split('_')[0]);
            let currentMaxId = parseInt(currentPHPState.myApptsTracker.split('_')[1]);
            let oldMaxId = parseInt(storedState.myApptsTracker.split('_')[1]);

            // Instantly trigger notification if database increased while we were reloading
            if (currentMaxId > oldMaxId || currentCount > oldCount) {
                triggerGlobalNotification("New Appointment Assigned!", "A schedule has been added to your calendar. It may be scheduled for today or a future date.");
            } else if (currentPHPState.pendingAppts > storedState.pendingAppts) {
                triggerGlobalNotification("New Pending Request!", "A new appointment request is waiting for approval.");
            }
        } catch(e) {}
    }

    // Save fresh state to LocalStorage
    localStorage.setItem('kai_global_appts_state', JSON.stringify(currentPHPState));
    let globalAppts = currentPHPState;

    // Poll every 10 seconds silently while sitting on the page
    setInterval(async () => {
        try {
            let url = window.location.href;
            let sep = url.includes('?') ? '&' : '?';
            let fetchUrl = url + sep + '_global_poll=1&t=' + Date.now();

            let res = await fetch(fetchUrl);
            if (!res.ok) return;
            
            let newData = await res.json();
            
            let newCount = parseInt(newData.myApptsTracker.split('_')[0]);
            let oldCount = parseInt(globalAppts.myApptsTracker.split('_')[0]);
            let newMaxId = parseInt(newData.myApptsTracker.split('_')[1]);
            let oldMaxId = parseInt(globalAppts.myApptsTracker.split('_')[1]);

            // Detect if a new assignment happened for any date, or a pending was generated
            if (newMaxId > oldMaxId || newCount > oldCount) {
                triggerGlobalNotification("New Appointment Assigned!", "A schedule has been added to your calendar. It may be scheduled for today or a future date.");
            } else if (newData.pendingAppts > globalAppts.pendingAppts) {
                triggerGlobalNotification("New Pending Request!", "A new appointment request is waiting for approval.");
            }
            
            // Update UI sidebar badges instantly
            let pendingBadge = document.getElementById('sidebar-pending-badge');
            if (pendingBadge) {
                pendingBadge.textContent = newData.pendingAppts;
                pendingBadge.style.display = newData.pendingAppts > 0 ? 'inline-block' : 'none';
            }

            let myApptsBadge = document.getElementById('sidebar-my-appts-badge');
            if (myApptsBadge) {
                myApptsBadge.textContent = newData.myApptsBadge;
                myApptsBadge.style.display = newData.myApptsBadge > 0 ? 'inline-block' : 'none';
            }

            // Sync state
            globalAppts = newData;
            localStorage.setItem('kai_global_appts_state', JSON.stringify(newData));
            
        } catch(err) {
            // Silently ignore network failures during background polling
        }
    }, 10000);

</script>

<!-- ===== HELP SUPPORT ===== -->
<style>
    /* Sidebar Help Button */
    .help-sidebar-btn {
        width: 100%;
        background: rgba(24, 119, 242, 0.07);
        border: 1px solid rgba(24, 119, 242, 0.18);
        border-radius: 12px;
        padding: 0.65rem 0.9rem;
        display: flex;
        align-items: center;
        gap: 10px;
        cursor: pointer;
        transition: background 0.18s ease, border-color 0.18s ease;
        text-align: left;
        outline: none;
    }
    .help-sidebar-btn:hover {
        background: rgba(24, 119, 242, 0.13);
        border-color: rgba(24, 119, 242, 0.35);
    }
    .help-sb-icon {
        width: 32px;
        height: 32px;
        border-radius: 8px;
        background: #1877f2;
        color: #fff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1rem;
        flex-shrink: 0;
    }
    .help-sb-text {
        flex: 1;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 1px;
    }
    .help-sb-title {
        font-size: 0.82rem;
        font-weight: 700;
        color: #1877f2;
        line-height: 1.2;
    }
    .help-sb-sub {
        font-size: 0.72rem;
        color: var(--bs-secondary-color);
        line-height: 1.2;
    }
    .help-sb-arrow {
        font-size: 0.75rem;
        color: rgba(24, 119, 242, 0.5);
        flex-shrink: 0;
    }
    [data-bs-theme="dark"] .help-sidebar-btn {
        background: rgba(24, 119, 242, 0.1);
        border-color: rgba(24, 119, 242, 0.25);
    }
    [data-bs-theme="dark"] .help-sidebar-btn:hover {
        background: rgba(24, 119, 242, 0.18);
    }

    /* Help Modal */
    #helpConfirmModal .hm-content {
        border-radius: 20px;
        overflow: hidden;
        background: var(--bs-body-bg);
        box-shadow: 0 20px 60px rgba(0,0,0,0.18);
        width: 100%;
        max-width: 400px;
        margin: auto;
        position: relative;
        z-index: 2;
    }
    #helpConfirmModal .hm-header {
        background: #1877f2;
        padding: 1.5rem 1.5rem 1.2rem;
        display: flex;
        align-items: center;
        gap: 12px;
        color: #fff;
    }
    #helpConfirmModal .hm-header-icon {
        width: 44px;
        height: 44px;
        border-radius: 10px;
        background: rgba(255,255,255,0.2);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.4rem;
        flex-shrink: 0;
    }
    #helpConfirmModal .hm-header-text strong {
        display: block;
        font-size: 0.95rem;
        font-weight: 700;
    }
    #helpConfirmModal .hm-header-text span {
        font-size: 0.8rem;
        opacity: 0.85;
    }
    #helpConfirmModal .hm-body {
        padding: 1.4rem 1.5rem 0.5rem;
        text-align: center;
    }
    #helpConfirmModal .hm-notice {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #fff8e1;
        border: 1px solid #ffe082;
        border-radius: 8px;
        padding: 0.5rem 0.9rem;
        font-size: 0.8rem;
        color: #7a5c00;
        font-weight: 500;
        margin-bottom: 1rem;
    }
    [data-bs-theme="dark"] #helpConfirmModal .hm-notice {
        background: rgba(255,193,7,0.1);
        border-color: rgba(255,193,7,0.3);
        color: #ffc107;
    }
    #helpConfirmModal .hm-body p {
        font-size: 0.9rem;
        color: var(--bs-secondary-color);
        margin: 0 0 1.2rem;
    }
    #helpConfirmModal .hm-footer {
        display: flex;
        gap: 0.65rem;
        padding: 0 1.5rem 1.5rem;
    }
    #helpConfirmModal .hm-btn-no {
        flex: 1;
        padding: 0.7rem;
        border-radius: 10px;
        border: 1.5px solid var(--bs-border-color);
        background: transparent;
        color: var(--bs-body-color);
        font-size: 0.88rem;
        font-weight: 600;
        cursor: pointer;
        transition: background 0.15s;
    }
    #helpConfirmModal .hm-btn-no:hover { background: var(--bs-secondary-bg); }
    #helpConfirmModal .hm-btn-yes {
        flex: 2;
        padding: 0.7rem;
        border-radius: 10px;
        border: none;
        background: #1877f2;
        color: #fff;
        font-size: 0.88rem;
        font-weight: 700;
        cursor: pointer;
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        transition: background 0.15s;
    }
    #helpConfirmModal .hm-btn-yes:hover { background: #1464d1; }

    @media (max-width: 576px) {
        #helpConfirmModal .hm-content {
            border-radius: 20px 20px 0 0;
            position: fixed;
            bottom: 0; left: 0; right: 0;
            max-width: 100%;
        }
        #helpConfirmModal .hm-footer { flex-direction: column-reverse; }
    }

</style>

<!-- Help Confirmation Modal -->
<div id="helpConfirmModal" style="display:none; position:fixed; inset:0; z-index:10500; align-items:center; justify-content:center; padding:1.5rem;">
    <div class="hm-content">
        <div class="hm-header">
            <div class="hm-header-icon"><i class="bi bi-facebook"></i></div>
            <div class="hm-header-text">
                <strong>Help &amp; Support</strong>
                <span>Official Facebook Page</span>
            </div>
        </div>
        <div class="hm-body">
            <div class="hm-notice">
                <i class="bi bi-box-arrow-up-right"></i> You are about to leave this page
            </div>
            <p>You will be redirected to our official Facebook support page in a new tab.</p>
        </div>
        <div class="hm-footer">
            <button class="hm-btn-no" onclick="closeHelpModal()">Cancel</button>
            <button class="hm-btn-yes" onclick="openHelpLink()">
                <i class="bi bi-facebook"></i> Yes, Open Facebook
            </button>
        </div>
    </div>
</div>
<div id="helpModalBackdrop" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.45); backdrop-filter:blur(4px); -webkit-backdrop-filter:blur(4px); z-index:10400;" onclick="closeHelpModal()"></div>

<script>
    function openHelpConfirm() {
        document.getElementById('helpConfirmModal').style.display = 'flex';
        document.getElementById('helpModalBackdrop').style.display = 'block';
    }
    function closeHelpModal() {
        document.getElementById('helpConfirmModal').style.display = 'none';
        document.getElementById('helpModalBackdrop').style.display = 'none';
    }
    function openHelpLink() {
        closeHelpModal();
        window.open('https://www.facebook.com/profile.php?id=61581326152782', '_blank', 'noopener,noreferrer');
    }
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeHelpModal();
    });
</script>
<!-- ===== END HELP SUPPORT ===== -->
</body>
</html>