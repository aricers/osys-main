<?php
session_start();

// 1. SET TIMEZONE TO MANILA
date_default_timezone_set('Asia/Manila');

// 2. INCLUDE SHARED DB CONNECTION
require_once 'db_connect.php';

// Security Check: Only allow Superadmin
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role']) || $_SESSION['role'] !== 'Superadmin') {
    header("Location: login.php");
    exit();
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
    
    // Future-proof the role column by converting it from ENUM to VARCHAR to prevent truncation errors
    try {
        $pdo->exec("ALTER TABLE users MODIFY COLUMN role VARCHAR(50)");
    } catch (PDOException $e) { /* ignore */ }

    // Check and add the new payroll toggle/leeway columns to users table individually for safety
    $new_user_columns = [
        'allow_ot' => "TINYINT(1) DEFAULT 1",
        'allow_late_deduction' => "TINYINT(1) DEFAULT 1",
        'schedule_color' => "VARCHAR(7) DEFAULT '#0866FF'",
        'lunch_allowance' => "DECIMAL(10,2) DEFAULT 0.00",
        'late_leeway_mins' => "INT DEFAULT 14",
        'ot_leeway_mins' => "INT DEFAULT 15",
        'specialization' => "VARCHAR(500) DEFAULT NULL" // NEW SPECIALIZATION COLUMN
    ];
    
    foreach($new_user_columns as $col => $def) {
        try {
            $pdo->query("SELECT $col FROM users LIMIT 1");
        } catch (PDOException $e) {
            $pdo->exec("ALTER TABLE users ADD COLUMN $col $def");
        }
    }

    // Check and add the clinic schedule columns to company_settings table
    try {
        $pdo->query("SELECT start_time, end_time, slot_duration FROM company_settings LIMIT 1");
    } catch (PDOException $e) {
        $pdo->exec("ALTER TABLE company_settings ADD COLUMN start_time TIME DEFAULT '09:00:00'");
        $pdo->exec("ALTER TABLE company_settings ADD COLUMN end_time TIME DEFAULT '17:00:00'");
        $pdo->exec("ALTER TABLE company_settings ADD COLUMN slot_duration INT DEFAULT 60");
    }
    
} catch (PDOException $e) {
    // Silent fail or log
}

// Helper function to get User IP
function getUserIP() {
    if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
        return $_SERVER['HTTP_CLIENT_IP'];
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        return $_SERVER['HTTP_X_FORWARDED_FOR'];
    } else {
        return $_SERVER['REMOTE_ADDR'];
    }
}

// =================================================================================
// ROUTING LOGIC
// =================================================================================
$current_view = $_GET['view'] ?? $_POST['view'] ?? 'dashboard';

$message = '';
$msg_type = '';

// Helper function for active sidebar class
function isActive($viewName, $currentView) {
    return $viewName === $currentView ? 'active' : '';
}

// =================================================================================
// LOGIC: CONTROLLERS
// =================================================================================

// -- 1. Fetch Current User's Details & Profile Pic Logic --
$stmt_user = $pdo->prepare("SELECT username, fullname, email, schedule_color, specialization FROM users WHERE id = ?");
$stmt_user->execute([$_SESSION['user_id']]);
$user_row = $stmt_user->fetch(PDO::FETCH_ASSOC);

$display_name = !empty($user_row['fullname']) ? $user_row['fullname'] : ($_SESSION['username'] ?? 'Admin');
$my_username = $user_row['username'] ?? '';
$my_email = $user_row['email'] ?? '';
$my_schedule_color = $user_row['schedule_color'] ?? '#0866FF';
$my_specialization = $user_row['specialization'] ?? '';

// Check for existing profile picture
$profile_pic_path = '';
$profile_dir = 'images/profile/';
$userId = $_SESSION['user_id'];
$existing_files = glob($profile_dir . $userId . ".*");
if (!empty($existing_files)) {
    $profile_pic_path = $existing_files[0] . '?v=' . time();
}

// Global Pending Count for Sidebar
$pending_badge_count = 0;
try {
    $stmtP = $pdo->query("SELECT COUNT(*) FROM appointments WHERE status = 'pending' OR appointed_by IS NULL OR appointed_by = '' OR appointed_by = 'Unknown'");
    $pending_badge_count = $stmtP->fetchColumn();
} catch (PDOException $e) { /* ignore */ }

// My Schedule Count for Sidebar (Today's Load)
$my_schedule_badge_count = 0;
try {
    $todayStart = date('Y-m-d 00:00:00');
    $todayEnd = date('Y-m-d 23:59:59');
    $stmtMySch = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date BETWEEN ? AND ? AND status != 'cancelled' AND dentist_id = ?");
    $stmtMySch->execute([$todayStart, $todayEnd, $_SESSION['user_id']]);
    $my_schedule_badge_count = $stmtMySch->fetchColumn();
} catch (PDOException $e) { /* ignore */ }

// -- 2. Handle POST Requests --
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // --- SUPERADMIN ATTENDANCE ACTIONS ---
    if (isset($_POST['action']) && in_array($_POST['action'], ['time_in', 'time_out'])) {
        $action = $_POST['action'];
        $ipAllowed = true; 
        
        try {
            $stmtSettings = $pdo->query("SELECT company_allowed_ips FROM company_settings LIMIT 1");
            $allowed_ips_string = $stmtSettings->fetchColumn();

            if (!empty($allowed_ips_string)) {
                $current_ip = getUserIP();
                $allowed_ips_array = array_map('trim', explode(',', $allowed_ips_string));

                if (!in_array($current_ip, $allowed_ips_array)) {
                    $ipAllowed = false;
                }
            }
        } catch (PDOException $e) {}

        if (!$ipAllowed) {
            header("Location: ?view=dashboard&msg=ip_restriction");
            exit();
        }

        $manilaTimestamp = date('Y-m-d H:i:s');
        $today_date = date('Y-m-d');

        if ($action === 'time_in') {
            try {
                $stmt = $pdo->prepare("INSERT INTO attendance (user_id, work_date, time_in) VALUES (?, ?, ?)");
                $stmt->execute([$_SESSION['user_id'], $today_date, $manilaTimestamp]);
                header("Location: ?view=dashboard&msg=" . urlencode("Clocked in successfully!"));
                exit();
            } catch (PDOException $e) {
                header("Location: ?view=dashboard&err=" . urlencode("Already clocked in for today!"));
                exit();
            }
        }

        if ($action === 'time_out') {
            $stmt = $pdo->prepare("UPDATE attendance SET time_out = ? WHERE user_id = ? AND work_date = ?");
            $stmt->execute([$manilaTimestamp, $_SESSION['user_id'], $today_date]);
            header("Location: ?view=dashboard&msg=" . urlencode("Clocked out successfully!"));
            exit();
        }
    }

    // UPDATE PROFILE PICTURE
    if (isset($_POST['action']) && $_POST['action'] === 'update_profile_pic') {
        try {
            if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
                $upload_dir = 'images/profile/';
                if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);

                $file_ext = strtolower(pathinfo($_FILES["profile_pic"]["name"], PATHINFO_EXTENSION));
                $valid_ext = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

                if (in_array($file_ext, $valid_ext)) {
                    $old_files = glob($upload_dir . $_SESSION['user_id'] . ".*");
                    foreach ($old_files as $old_file) {
                        unlink($old_file);
                    }

                    $new_filename = $_SESSION['user_id'] . '.' . $file_ext;
                    $target_file = $upload_dir . $new_filename;
                    
                    if (move_uploaded_file($_FILES["profile_pic"]["tmp_name"], $target_file)) {
                        header("Location: " . $_SERVER['REQUEST_URI']);
                        exit();
                    }
                }
            }
        } catch (Exception $e) {
            $error = "Error uploading image.";
        }
    }

    // UPDATE MY PROFILE SETTINGS
    if (isset($_POST['action']) && $_POST['action'] === 'update_my_profile') {
        try {
            $upd_fullname = trim($_POST['my_fullname']);
            $upd_username = trim($_POST['my_username']);
            $upd_email = trim($_POST['my_email']);
            $upd_color = trim($_POST['my_schedule_color']);
            $upd_password = $_POST['my_password'];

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
                $stmt = $pdo->prepare("UPDATE users SET fullname=?, username=?, email=?, schedule_color=?, specialization=?, password=? WHERE id=?");
                $stmt->execute([$upd_fullname, $upd_username, $upd_email, $upd_color, $upd_specialization, $hashed_pw, $_SESSION['user_id']]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET fullname=?, username=?, email=?, schedule_color=?, specialization=? WHERE id=?");
                $stmt->execute([$upd_fullname, $upd_username, $upd_email, $upd_color, $upd_specialization, $_SESSION['user_id']]);
            }

            $_SESSION['username'] = $upd_username;
            $_SESSION['fullname'] = $upd_fullname;
            
            header("Location: ?view=" . urlencode($current_view) . "&msg=" . urlencode("Profile updated successfully"));
            exit();
        } catch (PDOException $e) {
            header("Location: ?view=" . urlencode($current_view) . "&err=" . urlencode("Error updating profile: " . $e->getMessage()));
            exit();
        }
    }

    // --- USER MANAGEMENT ACTIONS ---
    // A. ADD USER
    if (isset($_POST['action']) && $_POST['action'] === 'add_user') {
        try {
            if (empty(trim($_POST['username'])) || empty(trim($_POST['fullname'])) || empty(trim($_POST['email'])) || empty($_POST['password'])) {
                header("Location: ?view=users&err=" . urlencode("Username, Full Name, Email, and Password are required."));
                exit();
            }

            $access_permissions = isset($_POST['access']) ? json_encode($_POST['access']) : json_encode([]);
            $hashed_password = password_hash($_POST['password'], PASSWORD_DEFAULT);

            $allow_ot = isset($_POST['allow_ot']) ? 1 : 0;
            $allow_late_deduction = isset($_POST['allow_late_deduction']) ? 1 : 0;

            $daily_rate = !empty($_POST['daily_rate']) ? $_POST['daily_rate'] : 0.00;
            $deduction_sss = !empty($_POST['deduction_sss']) ? $_POST['deduction_sss'] : 0.00;
            $deduction_pagibig = !empty($_POST['deduction_pagibig']) ? $_POST['deduction_pagibig'] : 0.00;
            $deduction_philhealth = !empty($_POST['deduction_philhealth']) ? $_POST['deduction_philhealth'] : 0.00;
            $shift_start = !empty($_POST['shift_start']) ? $_POST['shift_start'] : null;
            $shift_end = !empty($_POST['shift_end']) ? $_POST['shift_end'] : null;

            $lunch_allowance = isset($_POST['lunch_allowance']) ? $_POST['lunch_allowance'] : 0.00;
            $late_leeway_mins = isset($_POST['late_leeway_mins']) ? $_POST['late_leeway_mins'] : 0;
            $ot_leeway_mins = isset($_POST['ot_leeway_mins']) ? $_POST['ot_leeway_mins'] : 15;

            $specializations = $_POST['specialization'] ?? [];
            if (isset($_POST['specialization_has_other'])) {
                $spec_others = trim($_POST['specialization_others'] ?? '');
                if (!empty($spec_others)) {
                    $specializations[] = $spec_others;
                }
            }
            $upd_specialization = implode(', ', $specializations);

            $sql = "INSERT INTO users (username, fullname, email, password, role, access, daily_rate, deduction_sss, deduction_pagibig, deduction_philhealth, shift_start, shift_end, allow_ot, allow_late_deduction, lunch_allowance, late_leeway_mins, ot_leeway_mins, specialization) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                trim($_POST['username']), trim($_POST['fullname']), trim($_POST['email']), $hashed_password,
                $_POST['role'], $access_permissions, $daily_rate,
                $deduction_sss, $deduction_pagibig, $deduction_philhealth,
                $shift_start, $shift_end, $allow_ot, $allow_late_deduction,
                $lunch_allowance, $late_leeway_mins, $ot_leeway_mins, $upd_specialization
            ]);
            
            header("Location: ?view=users&msg=" . urlencode("User created successfully"));
            exit();
        } catch (PDOException $e) {
            header("Location: ?view=users&err=" . urlencode("Error creating user: " . $e->getMessage()));
            exit();
        }
    }

    // B. EDIT USER
    if (isset($_POST['action']) && $_POST['action'] === 'edit_user') {
        try {
            if (empty(trim($_POST['username'])) || empty(trim($_POST['fullname'])) || empty(trim($_POST['email']))) {
                header("Location: ?view=users&err=" . urlencode("Username, Full Name, and Email are required."));
                exit();
            }

            $access_permissions = isset($_POST['access']) ? json_encode($_POST['access']) : json_encode([]);

            $allow_ot = isset($_POST['allow_ot']) ? 1 : 0;
            $allow_late_deduction = isset($_POST['allow_late_deduction']) ? 1 : 0;
            
            $daily_rate = !empty($_POST['daily_rate']) ? $_POST['daily_rate'] : 0.00;
            $deduction_sss = !empty($_POST['deduction_sss']) ? $_POST['deduction_sss'] : 0.00;
            $deduction_pagibig = !empty($_POST['deduction_pagibig']) ? $_POST['deduction_pagibig'] : 0.00;
            $deduction_philhealth = !empty($_POST['deduction_philhealth']) ? $_POST['deduction_philhealth'] : 0.00;
            $shift_start = !empty($_POST['shift_start']) ? $_POST['shift_start'] : null;
            $shift_end = !empty($_POST['shift_end']) ? $_POST['shift_end'] : null;

            $lunch_allowance = isset($_POST['lunch_allowance']) ? $_POST['lunch_allowance'] : 0.00;
            $late_leeway_mins = isset($_POST['late_leeway_mins']) ? $_POST['late_leeway_mins'] : 0;
            $ot_leeway_mins = isset($_POST['ot_leeway_mins']) ? $_POST['ot_leeway_mins'] : 15;

            $specializations = $_POST['specialization'] ?? [];
            if (isset($_POST['specialization_has_other'])) {
                $spec_others = trim($_POST['specialization_others'] ?? '');
                if (!empty($spec_others)) {
                    $specializations[] = $spec_others;
                }
            }
            $upd_specialization = implode(', ', $specializations);

            $sql = "UPDATE users SET username=?, fullname=?, email=?, role=?, access=?, daily_rate=?, deduction_sss=?, deduction_pagibig=?, deduction_philhealth=?, shift_start=?, shift_end=?, allow_ot=?, allow_late_deduction=?, lunch_allowance=?, late_leeway_mins=?, ot_leeway_mins=?, specialization=? WHERE id=?";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                trim($_POST['username']), trim($_POST['fullname']), trim($_POST['email']), $_POST['role'], $access_permissions,
                $daily_rate, $deduction_sss, $deduction_pagibig,
                $deduction_philhealth, $shift_start, $shift_end,
                $allow_ot, $allow_late_deduction, $lunch_allowance, $late_leeway_mins, $ot_leeway_mins, $upd_specialization,
                $_POST['user_id']
            ]);
            
            header("Location: ?view=users&msg=" . urlencode("User updated successfully"));
            exit();
        } catch (PDOException $e) {
            header("Location: ?view=users&err=" . urlencode("Error updating user: " . $e->getMessage()));
            exit();
        }
    }

    // C. RESET PASSWORD
    if (isset($_POST['action']) && $_POST['action'] === 'reset_password') {
        try {
            $hashed_password = password_hash($_POST['new_password'], PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $stmt->execute([$hashed_password, $_POST['user_id']]);
            
            header("Location: ?view=users&msg=" . urlencode("Password reset successfully"));
            exit();
        } catch (PDOException $e) {
            header("Location: ?view=users&err=" . urlencode("Error resetting password: " . $e->getMessage()));
            exit();
        }
    }

    // D. DELETE USER WITH PASSWORD CONFIRMATION (SECURE)
    if (isset($_POST['action']) && $_POST['action'] === 'delete_user_secure') {
        try {
            if ($_POST['user_id'] == $_SESSION['user_id']) {
                header("Location: ?view=users&err=" . urlencode("Cannot delete your own account"));
                exit();
            }

            $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $current_admin = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($current_admin && password_verify($_POST['admin_password'], $current_admin['password'])) {
                $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
                $stmt->execute([$_POST['user_id']]);
                header("Location: ?view=users&msg=" . urlencode("User deleted successfully"));
                exit();
            } else {
                header("Location: ?view=users&err=" . urlencode("Incorrect Admin Password. Deletion cancelled."));
                exit();
            }
        } catch (PDOException $e) {
            header("Location: ?view=users&err=" . urlencode("Error deleting user: " . $e->getMessage()));
            exit();
        }
    }

    // E. UPDATE COMPANY SETTINGS
    if (isset($_POST['action']) && $_POST['action'] === 'update_settings') {
        try {
            $logo_path = $_POST['current_logo'] ?? '';
            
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

            $allowed_ips = isset($_POST['company_allowed_ips']) ? trim($_POST['company_allowed_ips']) : '';
            $email_logo_url = isset($_POST['company_emaillogo']) ? trim($_POST['company_emaillogo']) : '';
            
            $start_time = isset($_POST['start_time']) ? $_POST['start_time'] : '09:00:00';
            $end_time = isset($_POST['end_time']) ? $_POST['end_time'] : '17:00:00';
            $slot_duration = isset($_POST['slot_duration']) ? (int)$_POST['slot_duration'] : 60;

            $check = $pdo->query("SELECT id FROM company_settings WHERE id = 1")->fetch();
            
            if ($check) {
                $sql = "UPDATE company_settings SET 
                        company_name=?, company_address=?, company_email=?, company_number=?, company_logo=?,
                        company_emailphp=?, company_emailpassword=?, company_allowed_ips=?, company_emaillogo=?,
                        start_time=?, end_time=?, slot_duration=?
                        WHERE id=1";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $_POST['company_name'], $_POST['company_address'], $_POST['company_email'], $_POST['company_number'], $logo_path,
                    $_POST['company_emailphp'], $_POST['company_emailpassword'], $allowed_ips, $email_logo_url,
                    $start_time, $end_time, $slot_duration
                ]);
            } else {
                $sql = "INSERT INTO company_settings (id, company_name, company_address, company_email, company_number, company_logo, company_emailphp, company_emailpassword, company_allowed_ips, company_emaillogo, start_time, end_time, slot_duration) 
                        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
                $stmt = $pdo->prepare($sql);
                $stmt->execute([
                    $_POST['company_name'], $_POST['company_address'], $_POST['company_email'], $_POST['company_number'], $logo_path,
                    $_POST['company_emailphp'], $_POST['company_emailpassword'], $allowed_ips, $email_logo_url,
                    $start_time, $end_time, $slot_duration
                ]);
            }
            
            header("Location: ?view=settings&msg=Company settings updated successfully");
            exit();
        } catch (PDOException $e) {
            header("Location: ?view=settings&err=" . urlencode("Error updating settings: " . $e->getMessage()));
            exit();
        }
    }
}

// Fetch Company Settings
$company_settings = [
    'company_name' => '', 'company_address' => '', 'company_email' => '', 'company_number' => '', 'company_logo' => '',
    'company_emailphp' => '', 'company_emailpassword' => '', 'company_allowed_ips' => '', 'company_emaillogo' => '',
    'start_time' => '09:00:00', 'end_time' => '17:00:00', 'slot_duration' => 60
];

try {
    $stmt = $pdo->query("SELECT * FROM company_settings WHERE id = 1");
    $settings = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($settings) {
        $company_settings = array_merge($company_settings, $settings);
    }
} catch (PDOException $e) { /* ignore */ }

?>

<!DOCTYPE html>
<html lang="en" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars($company_settings['company_name'] ?: 'Kai Dental'); ?> - Admin Portal</title>
    <link rel="icon" type="image/x-icon" href="images/logo.ico">
    
    <!-- Bootstrap 5.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    
    <!-- Cropper.js CSS -->
    <link href="https://cdn.jsdelivr.net/npm/cropperjs@1.5.13/dist/cropper.min.css" rel="stylesheet">
    
    <!-- Chart.js for Maximized Analytics -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        :root { 
            --sidebar-width: 280px; 
            --bs-body-font-family: 'Inter', sans-serif;
        }
        
        body { 
            background-color: var(--bs-body-bg); 
            transition: background-color 0.3s ease, color 0.3s ease;
        }

        /* Sidebar Styling */
        #sidebar-wrapper {
            width: var(--sidebar-width);
            position: fixed;
            top: 0;
            bottom: 0;
            left: 0;
            z-index: 1000;
            transition: all 0.3s;
            border-right: 1px solid var(--bs-border-color);
            background-color: var(--bs-tertiary-bg);
            display: flex;
            flex-direction: column;
        }

        .sidebar-heading {
            padding: 1.5rem;
            font-size: 1.15rem;
            font-weight: 700;
            color: var(--bs-primary);
            display: flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
        }

        .sidebar-heading span {
            white-space: normal;
            word-wrap: break-word;
            line-height: 1.2;
        }

        #sidebar-wrapper .list-group {
            flex: 1 1 auto;
            overflow-y: auto;
            min-height: 0;
            -webkit-overflow-scrolling: touch;
            overscroll-behavior: contain;
        }
        
        #sidebar-wrapper .list-group::-webkit-scrollbar { width: 5px; }
        #sidebar-wrapper .list-group::-webkit-scrollbar-track { background: transparent; }
        #sidebar-wrapper .list-group::-webkit-scrollbar-thumb { background: rgba(150, 150, 150, 0.3); border-radius: 10px; }
        #sidebar-wrapper .list-group:hover::-webkit-scrollbar-thumb { background: rgba(150, 150, 150, 0.6); }

        .list-group-item {
            border: none;
            padding: 0.8rem 1.5rem;
            font-size: 0.95rem;
            background: transparent;
            color: var(--bs-body-color);
            border-left: 4px solid transparent;
        }

        .list-group-item:hover { background-color: var(--bs-secondary-bg); }

        .list-group-item.active {
            background-color: var(--bs-primary-bg-subtle);
            color: var(--bs-primary);
            font-weight: 600;
            border-left: 4px solid var(--bs-primary);
        }

        .list-group-item i { margin-right: 10px; font-size: 1.1rem; }

        #page-content-wrapper {
            margin-left: var(--sidebar-width);
            width: calc(100% - var(--sidebar-width));
            transition: all 0.3s;
        }

        .top-navbar {
            padding: 1rem 1.5rem;
            border-bottom: 1px solid var(--bs-border-color);
            background-color: var(--bs-body-bg);
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .user-avatar {
            width: 40px;
            height: 40px;
            background-color: var(--bs-primary);
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            font-weight: 600;
            overflow: hidden;
        }
        
        .user-avatar img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }

        .status-dot {
            height: 10px;
            width: 10px;
            border-radius: 50%;
            display: inline-block;
            margin-right: 8px;
        }

        .chart-container {
            position: relative;
            height: 300px;
            width: 100%;
        }

        .stat-card { transition: transform 0.2s; border: none; box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075); }
        .stat-card:hover { transform: translateY(-3px); }

        /* ========================================================= */
        /* ADDED FLOATING HELP BUTTON CSS                            */
        /* ========================================================= */
        .help-btn {
            position: fixed;
            bottom: 30px;
            right: 30px;
            background-color: #0866FF; /* Facebook Blue */
            color: white !important;
            padding: 12px 24px;
            border-radius: 50px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 8px;
            z-index: 1050; /* Ensure it stays above everything */
            text-decoration: none;
            transition: all 0.3s ease;
        }

        .help-btn:hover {
            background-color: #0056e0;
            transform: translateY(-3px);
            box-shadow: 0 6px 16px rgba(0,0,0,0.2);
        }

        /* Sidebar Overlay for Mobile/Tablet */
        #sidebar-overlay {
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(0,0,0,0.4);
            z-index: 999;
            display: none;
            transition: opacity 0.3s;
        }

        /* ========================================================= */
        /* GLOBAL LOADER OVERLAY CSS                                 */
        /* ========================================================= */
        #global-loader {
            position: fixed;
            top: 0;
            left: 0;
            width: 100vw;
            height: 100vh;
            z-index: 99999;
            background-color: var(--bs-body-bg);
            display: flex;
            justify-content: center;
            align-items: center;
            transition: opacity 0.4s ease, visibility 0.4s ease;
        }
        #global-loader.hidden {
            opacity: 0;
            visibility: hidden;
        }

        /* Responsive Breakpoints updated for tablets and mobile */
        @media (max-width: 1399.98px) {
            #sidebar-wrapper { margin-left: calc(var(--sidebar-width) * -1); }
            #page-content-wrapper { margin-left: 0; width: 100%; }
            #wrapper.toggled #sidebar-wrapper { margin-left: 0; }
            #wrapper.toggled #sidebar-overlay { display: block; }
            
            .top-navbar { padding: 0.75rem 1rem; }
            
            /* Responsive adjustment for Help Button on mobile */
            .help-btn {
                bottom: 20px;
                right: 20px;
                padding: 10px 18px;
                font-size: 14px;
            }
            .help-btn i {
                font-size: 16px;
            }
        }
    </style>
</head>
<body>

<!-- ========================================================================= -->
<!-- GLOBAL LOADER (CENTERED)                                                  -->
<!-- ========================================================================= -->
<div id="global-loader">
    <div class="d-flex flex-column align-items-center">
        <div class="spinner-border text-primary" role="status" style="width: 3rem; height: 3rem; border-width: 0.3em;">
            <span class="visually-hidden">Loading...</span>
        </div>
        <div class="mt-3 fw-semibold text-secondary" style="letter-spacing: 1px;">Loading Module...</div>
    </div>
</div>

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
            <a href="?view=dashboard" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('dashboard', $current_view); ?>">
                <i class="bi bi-speedometer2"></i> Analytics
            </a>
            <a href="?view=users" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('users', $current_view); ?>">
                <i class="bi bi-people"></i> Users
            </a>
            
            <div class="sidebar-heading fs-6 text-uppercase text-muted mt-3 mb-1 px-4" style="font-size: 0.75rem; letter-spacing: 1px;">
                Clinical
            </div>
            
            <a href="?view=patients" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('patients', $current_view); ?>">
                <i class="bi bi-person-vcard"></i> Patient Records (Full)
            </a>
            <a href="?view=patient_view" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('patient_view', $current_view); ?>">
                <i class="bi bi-person-lines-fill"></i> Patient Records (View)
            </a>
            <a href="?view=schedule" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('schedule', $current_view); ?> d-flex justify-content-between align-items-center">
                <div><i class="bi bi-calendar-week"></i> Schedule</div>
                <?php if($pending_badge_count > 0): ?>
                    <span class="badge bg-danger rounded-pill"><?php echo $pending_badge_count; ?></span>
                <?php endif; ?>
            </a>
            <a href="?view=dentist_schedule" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('dentist_schedule', $current_view); ?> d-flex justify-content-between align-items-center">
                <div><i class="bi bi-calendar-check"></i> My Schedule</div>
                <?php if($my_schedule_badge_count > 0): ?>
                    <span class="badge bg-danger rounded-pill"><?php echo $my_schedule_badge_count; ?></span>
                <?php endif; ?>
            </a>
            <a href="?view=certificate" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('certificate', $current_view); ?>">
                <i class="bi bi-file-earmark-medical"></i> Certificates
            </a>
            <a href="?view=process_certificate" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('process_certificate', $current_view); ?>">
                <i class="bi bi-list-check"></i> Process Certs
            </a>
            

            <div class="sidebar-heading fs-6 text-uppercase text-muted mt-3 mb-1 px-4" style="font-size: 0.75rem; letter-spacing: 1px;">
                Management
            </div>

            <a href="?view=payroll" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('payroll', $current_view); ?>">
                <i class="bi bi-receipt"></i> Payroll
            </a>
            
            <a href="?view=commissions" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('commissions', $current_view); ?>">
                <i class="bi bi-percent"></i> Commissions And Treatment
            </a>

            <a href="?view=inventory" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('inventory', $current_view); ?>">
                <i class="bi bi-box-seam"></i> Inventory
            </a>
            <a href="?view=accounting" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('accounting', $current_view); ?>">
                <i class="bi bi-cash-stack"></i> Financials
            </a>
            <a href="?view=settings" class="list-group-item list-group-item-action nav-link-loader <?php echo isActive('settings', $current_view); ?>">
                <i class="bi bi-gear"></i> Company Settings
            </a>
        </div>
        
        <div class="p-3 border-top text-center text-muted small flex-shrink-0">
            v1.1.0 Admin
        </div>
    </div>

    <!-- MAIN CONTENT -->
    <div id="page-content-wrapper">
        
        <!-- TOP NAVBAR -->
        <nav class="top-navbar sticky-top">
            <div class="d-flex align-items-center flex-grow-1 min-w-0">
                <button class="btn btn-outline-secondary d-xxl-none me-2 me-md-3" id="menu-toggle">
                    <i class="bi bi-list"></i>
                </button>
                <h4 class="mb-0 fw-semibold fs-5 fs-md-4 text-truncate" style="max-width: 60vw;">
                    <?php 
                        if($current_view == 'dashboard') echo "Analytics Overview";
                        elseif($current_view == 'users') echo "User Management";
                        elseif($current_view == 'schedule') echo "Appointments";
                        elseif($current_view == 'dentist_schedule') echo "My Schedule";
                        elseif($current_view == 'patients') echo "Patient Records (Full Access)";
                        elseif($current_view == 'patient_view') echo "Patient Records (View Only)";
                        elseif($current_view == 'certificate') echo "Certificates Management";
                        elseif($current_view == 'process_certificate') echo "Process Certificates";
                        elseif($current_view == 'inventory') echo "Inventory System";
                        elseif($current_view == 'accounting') echo "Financial Reports";
                        elseif($current_view == 'payroll') echo "Payroll Management";
                        elseif($current_view == 'commissions') echo "Commissions Management"; 
                        elseif($current_view == 'settings') echo "Company Settings";
                    ?>
                </h4>
            </div>

            <div class="d-flex align-items-center gap-2 gap-md-3 flex-shrink-0">
                <button class="btn btn-link nav-link px-2 text-decoration-none" id="bd-theme-toggle">
                    <i class="bi bi-sun-fill" id="theme-icon"></i>
                </button>

                <div class="dropdown">
                    <a href="#" class="d-flex align-items-center text-decoration-none dropdown-toggle" id="dropdownUser1" data-bs-toggle="dropdown" aria-expanded="false">
                        <div class="user-avatar me-2">
                            <?php if(!empty($profile_pic_path)): ?>
                                <img src="<?php echo htmlspecialchars($profile_pic_path); ?>" alt="Profile">
                            <?php else: ?>
                                <?php echo strtoupper(substr($display_name ?? 'A', 0, 1)); ?>
                            <?php endif; ?>
                        </div>
                        <span class="d-none d-md-block text-body fw-medium">
                            <?php echo htmlspecialchars($display_name); ?>
                        </span>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end shadow" aria-labelledby="dropdownUser1">
                        <li><h6 class="dropdown-header">Signed in as Admin</h6></li>
                        
                        <!-- Change Profile Pic Section -->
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

                        <li><a class="dropdown-item nav-link-loader" href="?view=settings"><i class="bi bi-gear me-2"></i>Settings</a></li>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item text-danger nav-link-loader" href="logout.php"><i class="bi bi-box-arrow-right me-2"></i>Sign out</a></li>
                    </ul>
                </div>
            </div>
        </nav>

        <!-- PAGE CONTENT -->
        <div class="container-fluid p-3 p-md-4">

            <!-- ALERTS -->
            <?php if (isset($_GET['msg'])): ?>
                <?php if ($_GET['msg'] === 'ip_restriction'): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-wifi-off me-2"></i><strong>Access Denied:</strong> You are not connected to Clinic Network. Attendance not recorded.
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php else: ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <?php echo htmlspecialchars($_GET['msg']); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (isset($_GET['err'])): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <?php echo htmlspecialchars($_GET['err']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>

            <!-- COMPANY SETTINGS VIEW -->
            <?php if ($current_view === 'settings'): ?>
                <div class="row">
                    <div class="col-lg-8 col-md-10 mx-auto">
                        <form method="POST" enctype="multipart/form-data" onsubmit="showLoaderAndSubmit(this)">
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

                            <!-- CARD 2: CLINIC SCHEDULE -->
                            <div class="card shadow-sm border-0 mb-4">
                                <div class="card-header bg-transparent border-0 py-3">
                                    <h5 class="mb-0 fw-bold">Clinic Schedule</h5>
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
                                    </div>
                                </div>
                            </div>

                            <!-- CARD 3: SYSTEM CONFIGURATION -->
                            <div class="card shadow-sm border-0 mb-4">
                                <div class="card-header bg-transparent border-0 py-3">
                                    <h5 class="mb-0 fw-bold">System Configuration</h5>
                                </div>
                                <div class="card-body bg-light rounded-bottom">
                                    <div class="row g-3">
                                        <!-- Mailer Settings -->
                                        <div class="col-12">
                                            <h6 class="text-primary border-bottom pb-2">PHP Mailer Settings (SMTP)</h6>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label fw-bold text-secondary small">Mailer Email Address</label>
                                            <input type="email" name="company_emailphp" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_emailphp'] ?? ''); ?>" placeholder="mailer@gmail.com">
                                            <div class="form-text">The email used to send system notifications.</div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label fw-bold text-secondary small">Mailer App Password</label>
                                            <input type="password" name="company_emailpassword" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_emailpassword'] ?? ''); ?>" placeholder="**** **** **** ****">
                                            <div class="form-text">For Gmail, use an App Password, not your login password.</div>
                                        </div>
                                        <div class="col-md-12">
                                            <label class="form-label fw-bold text-secondary small">Email Header Logo URL</label>
                                            <input type="text" name="company_emaillogo" class="form-control" value="<?php echo htmlspecialchars($company_settings['company_emaillogo'] ?? ''); ?>" placeholder="https://drive.google.com/uc?export=view&id=...">
                                            <div class="form-text">Direct URL to the image used in email headers.</div>
                                        </div>

                                        <!-- Attendance Settings -->
                                        <div class="col-12 mt-3">
                                            <h6 class="text-primary border-bottom pb-2">Attendance Security</h6>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-bold text-secondary small">Allowed IP List</label>
                                            <textarea name="company_allowed_ips" class="form-control" rows="3" placeholder="192.168.1.1, 124.55.10.20"><?php echo htmlspecialchars($company_settings['company_allowed_ips'] ?? ''); ?></textarea>
                                            <div class="form-text">Enter public IP addresses separated by commas. Staff can only clock in/out from these IPs. Leave blank to allow all.</div>
                                        </div>
                                    </div>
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
                if ($current_view === 'dashboard') {
                    if (file_exists('modules/advanceddashboard.php')) include 'modules/advanceddashboard.php';
                    else echo '<div class="alert alert-warning">Module file modules/advanceddashboard.php not found.</div>';
                }
                elseif ($current_view === 'schedule' && file_exists('modules/schedule.php')) include 'modules/schedule.php';
                elseif ($current_view === 'dentist_schedule' && file_exists('modules/dentist_schedule.php')) include 'modules/dentist_schedule.php';
                elseif ($current_view === 'accounting' && file_exists('modules/accounting.php')) include 'modules/accounting.php';
                elseif ($current_view === 'patients' && file_exists('modules/patients.php')) include 'modules/patients.php';
                elseif ($current_view === 'patient_view' && file_exists('modules/patient_view.php')) include 'modules/patient_view.php';
                elseif ($current_view === 'certificate' && file_exists('modules/certificate.php')) include 'modules/certificate.php';
                elseif ($current_view === 'process_certificate' && file_exists('modules/process_certificate.php')) include 'modules/process_certificate.php';
                elseif ($current_view === 'inventory' && file_exists('modules/inventory.php')) include 'modules/inventory.php';
                elseif ($current_view === 'commissions' && file_exists('modules/commissions.php')) include 'modules/commissions.php';
                elseif ($current_view === 'users' && file_exists('modules/users.php')) include 'modules/users.php';
                elseif ($current_view === 'payroll') {
                    if (file_exists('modules/payroll.php')) include 'modules/payroll.php';
                    else echo '<div class="alert alert-warning">Module file modules/payroll.php not found.</div>';
                }
            ?>

        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MY PROFILE MODAL (NEW)                                                    -->
<!-- ========================================================================= -->
<div class="modal fade" id="myProfileModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <form method="POST" onsubmit="showLoaderAndSubmit(this)">
                <input type="hidden" name="action" value="update_my_profile">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-person-badge me-2"></i>My Profile Settings</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="mb-3">
                                <label class="form-label text-muted small fw-bold">Full Name</label>
                                <input type="text" name="my_fullname" class="form-control" value="<?php echo htmlspecialchars($display_name); ?>" required>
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
                        </div>

                        <!-- Specialization Column (For Dentists/Admins) -->
                        <div class="col-md-6 border-start">
                            <div class="mb-3 ps-md-2">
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
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-save me-2"></i>Save Profile</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- CROPPER MODAL -->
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
            <div class="modal-footer flex-column flex-sm-row">
                <button type="button" class="btn btn-secondary w-100 w-sm-auto mb-2 mb-sm-0" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary w-100 w-sm-auto" id="cropAndSave">
                    <i class="bi bi-crop me-2"></i>Crop & Save
                </button>
            </div>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- FLOATING HELP BUTTON HTML                                                 -->
<!-- ========================================================================= -->
<a href="https://www.facebook.com/people/OSYS/61581326152782/" target="_blank" class="help-btn">
    <i class="bi bi-question-circle-fill"></i> Help
</a>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<!-- Cropper.js JS -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/cropperjs/1.5.13/cropper.min.js"></script>

<!-- THEME & INTERACTIVITY SCRIPT -->
<script>
    // --- GLOBAL LOADER LOGIC ---
    window.addEventListener('load', function() {
        const loader = document.getElementById('global-loader');
        if(loader) {
            loader.classList.add('hidden');
        }
        
        const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
        const tooltipList = [...tooltipTriggerList].map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
    });

    document.querySelectorAll('.nav-link-loader').forEach(link => {
        link.addEventListener('click', function(e) {
            if (this.getAttribute('href') && !this.getAttribute('href').startsWith('#')) {
                const loader = document.getElementById('global-loader');
                if(loader) loader.classList.remove('hidden');
            }
        });
    });

    function showLoaderAndSubmit(formElement) {
        const loader = document.getElementById('global-loader');
        if(loader) loader.classList.remove('hidden');
        if(formElement) formElement.submit();
    }
    // ---------------------------

    var el = document.getElementById("wrapper");
    var toggleButton = document.getElementById("menu-toggle");
    var overlay = document.getElementById("sidebar-overlay");
    
    if(toggleButton) toggleButton.onclick = function () { el.classList.toggle("toggled"); };
    if(overlay) overlay.onclick = function() { el.classList.remove("toggled"); };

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

    // --- CROPPER LOGIC ---
    const pPicInput = document.getElementById('pPicInput');
    const cropModalEl = document.getElementById('cropModal');
    const imageToCrop = document.getElementById('imageToCrop');
    const cropAndSaveBtn = document.getElementById('cropAndSave');
    let cropper;
    let modalInstance; 

    if (pPicInput && cropModalEl && imageToCrop) {
        pPicInput.addEventListener('change', function(e) {
            if (e.target.files && e.target.files.length > 0) {
                const file = e.target.files[0];
                const reader = new FileReader();
                
                reader.onload = function(evt) {
                    imageToCrop.src = evt.target.result;
                    modalInstance = new bootstrap.Modal(cropModalEl);
                    modalInstance.show();
                }
                reader.readAsDataURL(file);
            }
        });

        cropModalEl.addEventListener('shown.bs.modal', function () {
            cropper = new Cropper(imageToCrop, {
                aspectRatio: 1, 
                viewMode: 2,    
                autoCropArea: 1,
            });
        });

        cropModalEl.addEventListener('hidden.bs.modal', function () {
            if(cropper) {
                cropper.destroy();
                cropper = null;
            }
            if (!window.imageSaved) {
                 pPicInput.value = '';
            }
            window.imageSaved = false;
        });

        if (cropAndSaveBtn) {
            cropAndSaveBtn.addEventListener('click', function() {
                if(cropper) {
                    const loader = document.getElementById('global-loader');
                    if(loader) loader.classList.remove('hidden');

                    cropper.getCroppedCanvas({
                        width: 400, 
                        height: 400
                    }).toBlob(function(blob) {
                        const file = new File([blob], "profile_cropped.jpg", { type: "image/jpeg" });
                        const dataTransfer = new DataTransfer();
                        dataTransfer.items.add(file);
                        pPicInput.files = dataTransfer.files;
                        window.imageSaved = true;
                        if(modalInstance) modalInstance.hide();
                        document.getElementById('pPicForm').submit();
                    }, 'image/jpeg', 0.9);
                }
            });
        }
    }
    // --- END CROPPER LOGIC ---
</script>
</body>
</html>