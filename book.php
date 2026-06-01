<?php
date_default_timezone_set('Asia/Manila');

if (!isset($pdo)) {
    function getEnvVar($key, $default = '') {
        return getenv($key) ?: ($_ENV[$key] ?? ($_SERVER[$key] ?? $default));
    }
    if (file_exists(__DIR__ . '/.env')) {
        $lines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) continue;
            if (strpos($line, '=') !== false) {
                list($name, $value) = explode('=', $line, 2);
                if (!getenv(trim($name))) putenv(sprintf('%s=%s', trim($name), trim($value)));
            }
        }
    }
    $db_host = getEnvVar('DB_HOST', 'localhost');
    $db_name = getEnvVar('DB_NAME', 'test');
    $db_user = getEnvVar('DB_USER', 'root');
    $db_pass = getEnvVar('DB_PASS', '');
    try {
        $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8mb4", $db_user, $db_pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        die("<div style='padding:20px;color:red;'>Database connection failed.</div>");
    }
}

// Migrations
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS users (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100), role ENUM('admin','staff','dentist') DEFAULT 'dentist', created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS appointments (id INT AUTO_INCREMENT PRIMARY KEY, patient_name VARCHAR(100) NOT NULL, contact_number VARCHAR(50) NOT NULL, notes TEXT, appointment_date DATETIME NOT NULL, status ENUM('pending','scheduled','cancelled','completed') DEFAULT 'pending', requested_dentist VARCHAR(100) DEFAULT 'Any', dentist_id INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS blocked_days (blocked_date DATE PRIMARY KEY, note VARCHAR(255))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS dentist_blocks (id INT AUTO_INCREMENT PRIMARY KEY, dentist_id INT, block_date DATE, start_time TIME, end_time TIME, is_whole_day TINYINT(1) DEFAULT 0)");
    try { $pdo->exec("ALTER TABLE appointments MODIFY notes TEXT"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE appointments ADD COLUMN requested_dentist VARCHAR(100) DEFAULT 'Any'"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE appointments ADD COLUMN dentist_id INT NULL"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE appointments ADD COLUMN appointment_end_date DATETIME NULL AFTER appointment_date"); } catch (Exception $e) {}
    try { $pdo->exec("ALTER TABLE appointments ADD COLUMN patient_id INT NULL AFTER id"); } catch (Exception $e) {}
} catch (PDOException $e) {}

// Company settings
$company_settings = [
    'company_name' => 'Smile Dental Group', 'company_number' => '',
    'company_address' => '', 'company_logo' => '',
    'start_time' => '09:00:00', 'end_time' => '17:00:00',
    'slot_duration' => 30, 'lunch_start' => null, 'lunch_end' => null,
    'visit_types' => 'Walk-in,Insurance'
];
try {
    $s = $pdo->query("SELECT * FROM company_settings LIMIT 1");
    if ($row = $s->fetch()) $company_settings = array_merge($company_settings, $row);
} catch (PDOException $e) {}

$company_name    = $company_settings['company_name'];
$company_logo    = $company_settings['company_logo'];
$company_number  = $company_settings['company_number'];
$company_address = $company_settings['company_address'];
$clinic_start    = $company_settings['start_time'];
$clinic_end      = $company_settings['end_time'];
$slot_duration   = max(15, (int)$company_settings['slot_duration']);
$lunch_start     = !empty($company_settings['lunch_start']) ? $company_settings['lunch_start'] : null;
$lunch_end       = !empty($company_settings['lunch_end'])   ? $company_settings['lunch_end']   : null;
$allowed_visit_types = array_filter(array_map('trim', explode(',', $company_settings['visit_types'] ?? 'Walk-in')));
if (empty($allowed_visit_types)) $allowed_visit_types = ['Walk-in'];

$total_dentists = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='dentist' OR role='Dentist'")->fetchColumn();
$dentists_list  = [];
try { $dentists_list = $pdo->query("SELECT * FROM users WHERE role='dentist' OR role='Dentist'")->fetchAll(); } catch (PDOException $e) {}

function getSlotCapacity($pdo, $date, $time_str, $slot_end, $total, $ls = null, $le = null) {
    if ($ls && $le && $time_str < $le && $slot_end > $ls) return 0;
    $s = $pdo->prepare("SELECT COUNT(*) FROM blocked_days WHERE blocked_date=?"); $s->execute([$date]);
    if ($s->fetchColumn() > 0) return 0;
    $s = $pdo->prepare("SELECT COUNT(DISTINCT dentist_id) FROM dentist_blocks WHERE block_date=? AND is_whole_day=1"); $s->execute([$date]);
    $wd = (int)$s->fetchColumn();
    $s = $pdo->prepare("SELECT COUNT(DISTINCT dentist_id) FROM dentist_blocks WHERE block_date=? AND is_whole_day=0 AND start_time<? AND end_time>?"); $s->execute([$date,$slot_end,$time_str]);
    return max(0, $total - $wd - (int)$s->fetchColumn());
}

// AJAX: patient search
if (isset($_GET['ajax_search_patient'])) {
    while(ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    $last  = trim($_GET['last_name']  ?? '');
    $first = trim($_GET['first_name'] ?? '');
    if (!$last || !$first) { echo json_encode([]); exit; }
    try {
        $s = $pdo->prepare("SELECT id, first_name, middle_name, last_name, mobile_no FROM patients WHERE last_name LIKE ? AND first_name LIKE ? ORDER BY last_name, first_name LIMIT 10");
        $s->execute(["%$last%", "%$first%"]);
        echo json_encode($s->fetchAll());
    } catch (PDOException $e) { echo json_encode([]); }
    exit;
}

// POST: book slot
$message = ''; $message_type = ''; $success_data = null; $booking_patient_type = 'new';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'book_slot') {
    $booking_patient_type = $_POST['patient_type'] ?? 'new';
    $patient_id = !empty($_POST['patient_id']) ? (int)$_POST['patient_id'] : null;
    $name       = trim($_POST['name'] ?? '');
    $phone      = trim($_POST['phone'] ?? '');
    $user_notes = trim($_POST['notes'] ?? '');
    $date       = $_POST['date'] ?? '';
    $time       = $_POST['time'] ?? '';

    $app_end       = date('H:i:s', strtotime("+$slot_duration minutes", strtotime($time)));
    $full_start    = $date . ' ' . $time;
    $full_end      = $date . ' ' . $app_end;

    $dentist_id = !empty($_POST['dentist_id']) ? (int)$_POST['dentist_id'] : null;
    $req_dentist = 'Any';
    if ($dentist_id) {
        $s = $pdo->prepare("SELECT * FROM users WHERE id=?"); $s->execute([$dentist_id]);
        $du = $s->fetch();
        if ($du) {
            $dn = !empty($du['fullname']) ? $du['fullname'] : ($du['name'] ?? ($du['username'] ?? ''));
            if ($dn) $req_dentist = "Dr. " . trim($dn);
        }
    }

    $notes = "Visit Type: " . ($_POST['visit_type'] ?? 'Walk-in') . "\n";
    if (($_POST['visit_type'] ?? '') === 'Insurance') {
        $notes .= "Insurance Name: "   . trim($_POST['insurance_name']   ?? 'N/A') . "\n";
        $notes .= "Insurance Number: " . trim($_POST['insurance_number'] ?? 'N/A') . "\n";
    }
    $svcs = $_POST['services'] ?? [];
    $notes .= "Services: " . (!empty($svcs) ? implode(", ", $svcs) : "None specified") . "\n";
    if ($user_notes) $notes .= "Patient Note: " . $user_notes;

    try {
        $cap = getSlotCapacity($pdo, $date, $time, $app_end, $total_dentists, $lunch_start, $lunch_end);
        $s = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date)=? AND status!='cancelled' AND appointment_date<? AND appointment_end_date>?");
        $s->execute([$date, $full_end, $full_start]);
        $booked = (int)$s->fetchColumn();

        $dbl = false;
        if ($dentist_id) {
            $s = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date)=? AND dentist_id=? AND status!='cancelled' AND appointment_date<? AND appointment_end_date>?");
            $s->execute([$date, $dentist_id, $full_end, $full_start]);
            if ($s->fetchColumn() > 0) $dbl = true;
        }
        $is_lunch = ($lunch_start && $lunch_end && $time < $lunch_end && $app_end > $lunch_start);

        if ($dbl) {
            $message = "Sorry! $req_dentist is already booked at this time. Please select another dentist or time.";
            $message_type = "warning";
        } elseif ($is_lunch) {
            $message = "Sorry! That time falls during the clinic's lunch break.";
            $message_type = "danger";
        } elseif ($cap <= 0) {
            $message = "Sorry! The clinic is blocked for this time slot.";
            $message_type = "danger";
        } elseif ($booked >= $cap) {
            $message = "Sorry! That slot just filled up. Please choose another time.";
            $message_type = "danger";
        } else {
            $s = $pdo->prepare("INSERT INTO appointments (patient_id, patient_name, contact_number, notes, appointment_date, appointment_end_date, status, requested_dentist, dentist_id) VALUES (?,?,?,?,?,?,'pending',?,?)");
            $s->execute([$patient_id, $name, $phone, $notes, $full_start, $full_end, $req_dentist, $dentist_id]);
            $success_data = [
                'name' => $name, 'phone' => $phone,
                'datetime' => date('F j, Y', strtotime($date)) . ' at ' . date('h:i A', strtotime($time)),
                'dentist' => $req_dentist, 'notes' => $notes,
                'patient_type' => $booking_patient_type,
            ];
        }
    } catch (PDOException $e) {
        $message = "Error processing request. Please try again.";
        $message_type = "danger";
    }
}

// View data
$selected_date = $_GET['date'] ?? date('Y-m-d');
$today = date('Y-m-d');
if ($selected_date < $today) $selected_date = $today;

$s = $pdo->prepare("SELECT note FROM blocked_days WHERE blocked_date=?"); $s->execute([$selected_date]);
$global_block_note = $s->fetchColumn();
$is_clinic_closed  = (bool)$global_block_note;

$dentistBlocksWhole = []; $dentistBlocksHourly = [];
try {
    $s = $pdo->prepare("SELECT * FROM dentist_blocks WHERE block_date=?"); $s->execute([$selected_date]);
    while ($r = $s->fetch()) {
        if ($r['is_whole_day']) $dentistBlocksWhole[] = $r['dentist_id'];
        else $dentistBlocksHourly[] = $r;
    }
} catch (PDOException $e) {}

$loadedAppointments = [];
try {
    $s = $pdo->prepare("SELECT id, dentist_id, appointment_date, appointment_end_date FROM appointments WHERE DATE(appointment_date)=? AND status!='cancelled'");
    $s->execute([$selected_date]);
    while ($r = $s->fetch()) {
        $loadedAppointments[] = [
            'id' => $r['id'], 'dentist_id' => $r['dentist_id'],
            'start' => $r['appointment_date'],
            'end'   => !empty($r['appointment_end_date']) ? $r['appointment_end_date'] : date('Y-m-d H:i:s', strtotime("+$slot_duration minutes", strtotime($r['appointment_date'])))
        ];
    }
} catch (PDOException $e) {}

$s = $pdo->prepare("SELECT COUNT(DISTINCT dentist_id) FROM dentist_blocks WHERE block_date=? AND is_whole_day=1");
$s->execute([$selected_date]);
if ($total_dentists > 0 && (int)$s->fetchColumn() >= $total_dentists) {
    $is_clinic_closed = true;
    if (!$global_block_note) $global_block_note = "All dentists are unavailable on this date.";
}

$slots = [];
$ct = strtotime("$selected_date $clinic_start");
$et = strtotime("$selected_date $clinic_end");
if ($total_dentists > 0 && !$is_clinic_closed) {
    while ($ct < $et) {
        $ts  = date('H:i:00', $ct);
        $tse = date('H:i:00', strtotime("+$slot_duration minutes", $ct));
        $cap = getSlotCapacity($pdo, $selected_date, $ts, $tse, $total_dentists, $lunch_start, $lunch_end);
        $bc  = 0;
        foreach ($loadedAppointments as $a) {
            $as = date('H:i:s', strtotime($a['start']));
            $ae = date('H:i:s', strtotime($a['end']));
            if ($as < $tse && $ae > $ts) $bc++;
        }
        $rem = max(0, $cap - $bc);
        $il  = ($lunch_start && $lunch_end && $ts < $lunch_end && $tse > $lunch_start);
        $slots[] = [
            'value' => $ts, 'display' => date('h:i A', $ct),
            'booked_count' => $bc, 'capacity' => $cap,
            'is_full' => ($rem <= 0 && !$il), 'is_lunch' => $il,
            'is_past' => ($selected_date == $today && $ct <= time()),
            'remaining' => $rem
        ];
        $ct = strtotime("+$slot_duration minutes", $ct);
    }
}

// AJAX poll
if (isset($_GET['ajax_poll']) && $_GET['ajax_poll'] === '1') {
    while(ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    echo json_encode(['is_clinic_closed' => $is_clinic_closed, 'global_block_note' => $global_block_note, 'total_dentists' => $total_dentists, 'slots' => $slots, 'dentistBlocksWhole' => $dentistBlocksWhole, 'dentistBlocksHourly' => $dentistBlocksHourly, 'loadedAppointments' => $loadedAppointments]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Book — <?php echo htmlspecialchars($company_name); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --p: #0284c7; --pd: #0369a1; --pl: #e0f2fe; --pb: #bae6fd;
            --bg: #f0f9ff; --font: 'Inter', sans-serif;
        }
        *, *::before, *::after { box-sizing: border-box; }
        body { font-family: var(--font); background: var(--bg); color: #0f172a; -webkit-font-smoothing: antialiased; min-height: 100vh; }

        /* HEADER */
        .clinic-header {
            background: linear-gradient(135deg, #1e3a5f 0%, #0284c7 65%, #38bdf8 100%);
            padding: 2.25rem 1.5rem 3rem;
            text-align: center;
            position: relative;
            overflow: hidden;
        }
        .clinic-header::before, .clinic-header::after {
            content: ''; position: absolute; border-radius: 50%;
            background: rgba(255,255,255,0.06);
        }
        .clinic-header::before { width: 280px; height: 280px; top: -100px; right: -60px; }
        .clinic-header::after  { width: 180px; height: 180px; bottom: -80px; left: -40px; }
        .clinic-logo { width: 76px; height: 76px; border-radius: 22px; border: 3px solid rgba(255,255,255,0.35); object-fit: contain; background: white; padding: 6px; margin-bottom: 0.75rem; }
        .clinic-name { color: #fff; font-size: 1.65rem; font-weight: 800; letter-spacing: -0.5px; margin: 0 0 0.4rem; line-height: 1.2; }
        .clinic-tagline { color: rgba(255,255,255,0.75); font-size: 0.85rem; display: flex; align-items: center; justify-content: center; flex-wrap: wrap; gap: 0.5rem; }
        .clinic-phone-btn {
            display: inline-flex; align-items: center; gap: 6px;
            background: rgba(255,255,255,0.18); color: #fff;
            padding: 5px 14px; border-radius: 99px; font-weight: 700;
            text-decoration: none; font-size: 0.9rem; backdrop-filter: blur(4px);
            border: 1px solid rgba(255,255,255,0.25); transition: background 0.2s;
        }
        .clinic-phone-btn:hover { background: rgba(255,255,255,0.28); color: #fff; }

        /* WAVE DIVIDER */
        .header-wave { display: block; margin-top: -2px; }

        /* CONTAINER */
        .page-wrap { max-width: 520px; margin: 0 auto; padding: 0 1rem 5rem; }

        /* CARDS */
        .book-card { background: #fff; border-radius: 22px; box-shadow: 0 4px 24px rgba(0,0,0,0.07); border: 1px solid rgba(0,0,0,0.05); padding: 1.5rem; margin-top: 1.25rem; }

        /* SCREEN ANIMATION */
        .bscreen { animation: fadeUp .28s ease; }
        @keyframes fadeUp { from { opacity:0; transform:translateY(10px); } to { opacity:1; transform:translateY(0); } }

        /* SECTION LABELS */
        .slabel { font-size: 0.68rem; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--p); margin-bottom: 0.2rem; }
        .stitle { font-size: 1.2rem; font-weight: 800; color: #0f172a; margin-bottom: 1rem; }

        /* PATIENT TYPE CARDS */
        .type-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .type-card {
            border: 2px solid #e2e8f0; border-radius: 18px; padding: 1.5rem 1rem;
            text-align: center; cursor: pointer; transition: all 0.2s;
            background: #fff; display: flex; flex-direction: column; align-items: center; gap: 0.5rem;
        }
        .type-card:hover { border-color: var(--p); background: var(--pl); transform: translateY(-3px); box-shadow: 0 8px 24px rgba(2,132,199,0.15); }
        .type-card:active { transform: scale(0.97); }
        .type-icon { width: 58px; height: 58px; border-radius: 16px; display: flex; align-items: center; justify-content: center; font-size: 1.6rem; margin-bottom: 0.25rem; }
        .type-icon.green  { background: #dcfce7; color: #16a34a; }
        .type-icon.purple { background: #ede9fe; color: #7c3aed; }
        .type-title { font-weight: 800; font-size: 0.95rem; color: #0f172a; }
        .type-desc  { font-size: 0.78rem; color: #64748b; line-height: 1.35; }

        /* BACK BTN */
        .back-btn { background: none; border: none; padding: 0; display: inline-flex; align-items: center; gap: 6px; color: #64748b; font-size: 0.82rem; font-weight: 600; cursor: pointer; margin-bottom: 0.75rem; transition: color 0.2s; }
        .back-btn:hover { color: var(--p); }

        /* PATIENT SEARCH RESULTS */
        .patient-card { display: flex; align-items: center; gap: 0.875rem; padding: 0.9rem 1rem; border: 1.5px solid #e2e8f0; border-radius: 14px; margin-bottom: 0.5rem; cursor: pointer; transition: all 0.18s; }
        .patient-card:hover { border-color: var(--p); background: var(--pl); }
        .patient-card:active { transform: scale(0.98); }
        .pat-avatar { width: 44px; height: 44px; border-radius: 12px; background: var(--pl); color: var(--p); display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 1rem; flex-shrink: 0; }
        .pat-name  { font-weight: 700; font-size: 0.92rem; }
        .pat-phone { font-size: 0.78rem; color: #64748b; }

        /* SELECTED PATIENT BADGE */
        .sel-badge { display: flex; align-items: center; gap: 0.75rem; background: #f0fdf4; border: 1.5px solid #bbf7d0; border-radius: 14px; padding: 0.75rem 1rem; margin-top: 1.25rem; }
        .sel-badge-icon { width: 40px; height: 40px; border-radius: 10px; background: #16a34a; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0; }
        .sel-badge-name   { font-weight: 700; font-size: 0.88rem; color: #14532d; }
        .sel-badge-change { font-size: 0.73rem; color: #16a34a; cursor: pointer; text-decoration: underline; }

        /* DATE CAROUSEL */
        .date-scroll { display: flex; gap: 10px; overflow-x: auto; padding: 4px 2px 10px; scroll-snap-type: x mandatory; -webkit-overflow-scrolling: touch; cursor: grab; }
        .date-scroll:active { cursor: grabbing; }
        .date-scroll::-webkit-scrollbar { height: 4px; }
        .date-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 99px; }
        .date-pill { flex: 0 0 auto; width: 64px; height: 80px; border-radius: 14px; border: 1.5px solid #e2e8f0; display: flex; flex-direction: column; align-items: center; justify-content: center; text-decoration: none; color: #64748b; scroll-snap-align: start; transition: all 0.2s; background: #fff; user-select: none; }
        .date-pill.active { background: var(--p); border-color: var(--p); color: #fff; box-shadow: 0 6px 18px rgba(2,132,199,0.3); transform: scale(1.05); }
        .date-pill .dm { font-size: 0.6rem; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px; }
        .date-pill .dd { font-size: 1.4rem; font-weight: 800; line-height: 1; margin: 1px 0; }
        .date-pill .dw { font-size: 0.68rem; font-weight: 500; }
        .date-pill.more { border-style: dashed; background: #f8fafc; cursor: pointer; }
        .date-pill.more i { font-size: 1.3rem; color: var(--p); }

        /* TIME SLOTS */
        .slots-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 10px; margin-top: 1rem; }
        @media (min-width: 380px) { .slots-grid { grid-template-columns: repeat(4, 1fr); } }
        .slot-btn { border: 1.5px solid var(--pb); border-radius: 14px; padding: 12px 4px; text-align: center; cursor: pointer; transition: all 0.15s; background: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center; user-select: none; }
        .slot-btn:active { transform: scale(0.94); }
        .slot-time { color: var(--p); font-weight: 700; font-size: 0.88rem; line-height: 1; margin-bottom: 5px; }
        .slot-icons { display: flex; flex-wrap: wrap; justify-content: center; gap: 2px; color: #cbd5e1; font-size: 0.78rem; }
        .slot-open:hover { border-color: var(--p); background: var(--pl); }
        .slot-filling { border-color: #fed7aa; }
        .slot-filling .slot-time { color: #ea580c; }
        .slot-filling:hover { background: #ffedd5; border-color: #f97316; }
        .slot-full { border-color: #f1f5f9; background: #f8fafc; cursor: not-allowed; opacity: 0.6; }
        .slot-full .slot-time { color: #94a3b8; }

        /* FORM FIELDS */
        .form-control, .form-select { border-radius: 12px; border: 1.5px solid #e2e8f0; font-weight: 500; font-family: var(--font); }
        .form-control:focus, .form-select:focus { border-color: var(--p); box-shadow: 0 0 0 3px var(--pl); }
        .form-control[readonly] { background: #f8fafc; color: #475569; }
        .radio-card { border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 10px 12px; display: flex; align-items: center; cursor: pointer; transition: all 0.18s; }
        .radio-card:has(input:checked) { border-color: var(--p); background: var(--pl); }
        .services-list { max-height: 170px; overflow-y: auto; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 6px; }
        .services-list::-webkit-scrollbar { width: 4px; }
        .services-list::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 99px; }
        .service-item { padding: 7px 10px; border-radius: 8px; display: flex; align-items: center; cursor: pointer; transition: background 0.15s; }
        .service-item:hover { background: #f1f5f9; }

        /* MODAL BOTTOM SHEET */
        @media (max-width: 576px) {
            #bookingModal .modal-dialog { display: flex; align-items: flex-end; min-height: 100%; margin: 0; }
            #bookingModal .modal-content { border-radius: 24px 24px 0 0; border: none; padding-bottom: max(env(safe-area-inset-bottom), 1.5rem); max-height: 93vh; overflow-y: auto; }
        }
        .modal-handle { width: 40px; height: 4px; background: #e2e8f0; border-radius: 99px; margin: 0 auto 1rem; }

        /* CTA BUTTONS */
        .cta { width: 100%; padding: 1rem; border-radius: 16px; font-weight: 700; font-size: 0.95rem; display: flex; align-items: center; justify-content: center; gap: 0.5rem; border: none; cursor: pointer; transition: all 0.2s; font-family: var(--font); text-decoration: none; }
        .cta-primary { background: var(--p); color: #fff; box-shadow: 0 4px 16px rgba(2,132,199,0.35); }
        .cta-primary:hover { background: var(--pd); transform: translateY(-1px); color: #fff; }
        .cta-secondary { background: #f1f5f9; color: #475569; }
        .cta-secondary:hover { background: #e2e8f0; }

        /* SUMMARY CARD */
        .summary-box { background: #f8fafc; border-radius: 16px; padding: 1.25rem; border: 1px solid #e2e8f0; }
        .sum-row { display: flex; align-items: flex-start; gap: 0.75rem; padding: 0.55rem 0; border-bottom: 1px solid #f1f5f9; }
        .sum-row:last-child { border-bottom: none; }
        .sum-icon { color: var(--p); font-size: 1.05rem; margin-top: 2px; flex-shrink: 0; }
        .sum-lbl { font-size: 0.68rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: #64748b; }
        .sum-val { font-weight: 700; font-size: 0.9rem; }

        /* LOADING */
        #loadingOverlay { position: fixed; inset: 0; background: rgba(255,255,255,0.88); z-index: 9999; display: flex; flex-direction: column; align-items: center; justify-content: center; backdrop-filter: blur(4px); }

        /* NO RESULTS */
        .no-results { text-align: center; padding: 2rem 1rem; color: #64748b; }
    </style>
</head>
<body>

<div id="loadingOverlay" class="d-none">
    <div class="spinner-border text-primary mb-3" style="width:3rem;height:3rem;border-width:.3rem;"></div>
    <div id="loadingText" class="fw-bold text-dark">Loading...</div>
</div>

<!-- HEADER -->
<header class="clinic-header">
    <?php if (!empty($company_logo)): ?>
        <img src="<?php echo htmlspecialchars($company_logo); ?>" alt="Logo" class="clinic-logo">
    <?php endif; ?>
    <h1 class="clinic-name"><?php echo htmlspecialchars($company_name); ?></h1>
    <div class="clinic-tagline">
        <?php if (!empty($company_address)): ?>
            <span><i class="bi bi-geo-alt-fill me-1"></i><?php echo htmlspecialchars($company_address); ?></span>
        <?php endif; ?>
        <?php if (!empty($company_number)): ?>
            <a class="clinic-phone-btn" href="tel:<?php echo preg_replace('/[^0-9+]/', '', $company_number); ?>">
                <i class="bi bi-telephone-fill"></i><?php echo htmlspecialchars($company_number); ?>
            </a>
        <?php endif; ?>
    </div>
</header>
<svg class="header-wave" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1440 40" preserveAspectRatio="none" style="display:block;background:var(--bg);"><rect width="1440" height="40" fill="var(--bg)"/><path d="M0,40 Q360,0 720,20 Q1080,40 1440,10 L1440,40 Z" fill="#1e3a5f" opacity="0.08"/></svg>

<div class="page-wrap">

<?php if ($success_data): ?>

    <?php if ($success_data['patient_type'] === 'existing'): ?>
    <!-- EXISTING PATIENT SUCCESS -->
    <div class="book-card text-center bscreen">
        <div class="d-inline-flex align-items-center justify-content-center bg-success bg-opacity-10 text-success rounded-4 mb-3" style="width:72px;height:72px;font-size:2.2rem;">
            <i class="bi bi-calendar2-check-fill"></i>
        </div>
        <h2 class="fw-bold mb-1" style="font-size:1.3rem;">Appointment Requested!</h2>
        <p class="text-muted small mb-4">Your appointment is <strong>pending confirmation</strong>. We'll contact you at the number on file.</p>

        <div class="summary-box text-start mb-4">
            <div class="sum-row"><i class="bi bi-calendar-event sum-icon"></i><div><div class="sum-lbl">Schedule</div><div class="sum-val"><?php echo htmlspecialchars($success_data['datetime']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-person-fill sum-icon"></i><div><div class="sum-lbl">Patient</div><div class="sum-val"><?php echo htmlspecialchars($success_data['name']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-telephone-fill sum-icon"></i><div><div class="sum-lbl">Contact</div><div class="sum-val"><?php echo htmlspecialchars($success_data['phone']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-person-badge-fill sum-icon"></i><div><div class="sum-lbl">Preferred Dentist</div><div class="sum-val"><?php echo htmlspecialchars($success_data['dentist']); ?></div></div></div>
        </div>

        <?php if (!empty($company_number)): ?>
        <p class="text-muted small mb-4">Questions? Call us at <strong><?php echo htmlspecialchars($company_number); ?></strong></p>
        <?php endif; ?>

        <a href="book.php" class="cta cta-primary"><i class="bi bi-plus-circle-fill"></i> Book Another Appointment</a>
    </div>

    <?php else: ?>
    <!-- NEW PATIENT SUCCESS -->
    <div class="book-card bscreen" id="postBookingAction">
        <div class="text-center mb-3">
            <div class="d-inline-flex align-items-center justify-content-center bg-success bg-opacity-10 text-success rounded-4 mb-3" style="width:72px;height:72px;font-size:2.2rem;">
                <i class="bi bi-check-circle-fill"></i>
            </div>
            <h2 class="fw-bold mb-1" style="font-size:1.3rem;">You're booked!</h2>
            <p class="text-muted small mb-0">Appointment is <strong>pending</strong> — we'll confirm via your mobile number.</p>
        </div>

        <div class="summary-box text-start mb-4">
            <div class="sum-row"><i class="bi bi-calendar-event sum-icon"></i><div><div class="sum-lbl">Schedule</div><div class="sum-val"><?php echo htmlspecialchars($success_data['datetime']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-person-fill sum-icon"></i><div><div class="sum-lbl">Name</div><div class="sum-val"><?php echo htmlspecialchars($success_data['name']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-telephone-fill sum-icon"></i><div><div class="sum-lbl">Contact</div><div class="sum-val"><?php echo htmlspecialchars($success_data['phone']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-person-badge-fill sum-icon"></i><div><div class="sum-lbl">Preferred Dentist</div><div class="sum-val"><?php echo htmlspecialchars($success_data['dentist']); ?></div></div></div>
        </div>

        <hr class="my-3">
        <p class="fw-bold mb-1" style="font-size:0.9rem;">Would you like to register as a new patient?</p>
        <p class="text-muted small mb-3">This lets us pull up your full record on your next visit.</p>

        <div class="d-flex flex-column gap-2">
            <a href="self_registration.php" class="cta cta-primary"><i class="bi bi-person-plus-fill"></i> Yes, Register Me Now</a>
            <button onclick="showBookingInfo()" class="cta cta-secondary"><i class="bi bi-image"></i> Show My Schedule to Screenshot</button>
        </div>
    </div>

    <div class="book-card bscreen d-none" id="bookingInfoBlock">
        <div class="text-center mb-3">
            <div class="d-inline-flex align-items-center justify-content-center bg-primary bg-opacity-10 text-primary rounded-4 mb-3" style="width:72px;height:72px;font-size:2rem;">
                <i class="bi bi-calendar2-week-fill"></i>
            </div>
            <h3 class="fw-bold mb-1">Your Schedule</h3>
            <p class="text-muted small">Screenshot this as your reference.</p>
        </div>

        <div class="summary-box text-start mb-4">
            <div class="sum-row"><i class="bi bi-calendar-event sum-icon"></i><div><div class="sum-lbl">Schedule</div><div class="sum-val"><?php echo htmlspecialchars($success_data['datetime']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-person-fill sum-icon"></i><div><div class="sum-lbl">Patient Name</div><div class="sum-val"><?php echo htmlspecialchars($success_data['name']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-telephone-fill sum-icon"></i><div><div class="sum-lbl">Contact</div><div class="sum-val"><?php echo htmlspecialchars($success_data['phone']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-person-badge-fill sum-icon"></i><div><div class="sum-lbl">Preferred Dentist</div><div class="sum-val"><?php echo htmlspecialchars($success_data['dentist']); ?></div></div></div>
            <div class="sum-row"><i class="bi bi-info-circle-fill sum-icon"></i><div><div class="sum-lbl">Status</div><div class="sum-val"><span class="badge bg-warning text-dark">Pending Confirmation</span></div></div></div>
        </div>

        <?php if (!empty($company_number)): ?>
        <div class="text-center mb-4">
            <p class="text-muted small mb-1">For inquiries, call us at</p>
            <a href="tel:<?php echo preg_replace('/[^0-9+]/', '', $company_number); ?>" class="fw-bold text-primary fs-5 text-decoration-none">
                <i class="bi bi-telephone-fill me-1"></i><?php echo htmlspecialchars($company_number); ?>
            </a>
        </div>
        <?php endif; ?>

        <a href="book.php" class="cta cta-primary"><i class="bi bi-plus-circle-fill"></i> Book Another Appointment</a>
    </div>
    <?php endif; ?>

<?php else: ?>

    <?php if ($message): ?>
    <div class="alert alert-<?php echo $message_type; ?> border-0 shadow-sm rounded-4 mt-3 d-flex align-items-start gap-2">
        <i class="bi bi-exclamation-circle-fill fs-5 mt-1 flex-shrink-0"></i>
        <div><?php echo htmlspecialchars($message); ?></div>
    </div>
    <?php endif; ?>

    <!-- SCREEN: PATIENT TYPE -->
    <div id="screen-type" class="bscreen">
        <div class="book-card">
            <div class="slabel">Welcome</div>
            <div class="stitle">How would you like to book?</div>
            <div class="type-grid">
                <button class="type-card" onclick="selectType('existing')">
                    <div class="type-icon green"><i class="bi bi-person-check-fill"></i></div>
                    <div class="type-title">Existing Patient</div>
                    <div class="type-desc">I've visited this clinic before</div>
                </button>
                <button class="type-card" onclick="selectType('new')">
                    <div class="type-icon purple"><i class="bi bi-person-plus-fill"></i></div>
                    <div class="type-title">New Patient</div>
                    <div class="type-desc">First time visiting</div>
                </button>
            </div>
        </div>
    </div>

    <!-- SCREEN: PATIENT SEARCH -->
    <div id="screen-search" class="bscreen d-none">
        <div class="book-card">
            <button class="back-btn" onclick="showScreen('screen-type')"><i class="bi bi-arrow-left"></i> Back</button>
            <div class="slabel">Existing Patient</div>
            <div class="stitle">Find Your Record</div>

            <div class="mb-3">
                <label class="form-label small fw-bold text-secondary mb-1">Last Name <span class="text-danger">*</span></label>
                <input type="text" id="sLast" class="form-control" placeholder="e.g. DELA CRUZ" autocomplete="family-name" style="text-transform:uppercase" oninput="this.value=this.value.toUpperCase()">
            </div>
            <div class="mb-3">
                <label class="form-label small fw-bold text-secondary mb-1">First Name <span class="text-danger">*</span></label>
                <input type="text" id="sFirst" class="form-control" placeholder="e.g. JUAN" autocomplete="given-name" style="text-transform:uppercase" oninput="this.value=this.value.toUpperCase()">
            </div>
            <div class="mb-4">
                <label class="form-label small fw-bold text-secondary mb-1">Middle Name <span class="text-muted fw-normal">(optional)</span></label>
                <input type="text" id="sMiddle" class="form-control" placeholder="e.g. SANTOS" autocomplete="additional-name" style="text-transform:uppercase" oninput="this.value=this.value.toUpperCase()">
            </div>
            <button id="searchBtn" onclick="doSearch()" class="cta cta-primary mb-3">
                <i class="bi bi-search"></i> Search
            </button>
            <div id="searchResults"></div>
        </div>
    </div>

    <!-- SCREEN: BOOKING (DATE + TIME) -->
    <div id="screen-booking" class="bscreen d-none">

        <!-- Selected patient badge (existing only) -->
        <div id="selBadge" class="sel-badge d-none">
            <div class="sel-badge-icon"><i class="bi bi-person-check-fill"></i></div>
            <div>
                <div class="sel-badge-name" id="selBadgeName">—</div>
                <div class="sel-badge-change" onclick="changePatient()">Change patient</div>
            </div>
        </div>

        <!-- Date -->
        <div class="book-card">
            <button class="back-btn" onclick="goBackFromBooking()"><i class="bi bi-arrow-left"></i> Back</button>
            <div class="slabel">Step 1</div>
            <div class="stitle">Select Date</div>
            <div class="date-scroll" id="dateScrollContainer">
                <?php for($i=0; $i<365; $i++):
                    $d   = date('Y-m-d', strtotime("+$i days"));
                    $act = ($d === $selected_date) ? 'active' : '';
                    echo "<a href='?date=$d' class='date-pill $act' onclick='handleDateClick(event,\"$d\")'>";
                    echo "<span class='dm'>".date('M',strtotime($d))."</span>";
                    echo "<span class='dd'>".date('d',strtotime($d))."</span>";
                    echo "<span class='dw'>".date('D',strtotime($d))."</span>";
                    echo "</a>";
                endfor; ?>
                <div class="date-pill more" onclick="document.getElementById('hiddenDate').showPicker()">
                    <i class="bi bi-calendar3"></i>
                    <span class="dw mt-1">More</span>
                </div>
                <form method="GET" id="dateForm" class="d-none">
                    <input type="date" name="date" id="hiddenDate" value="<?php echo $selected_date; ?>" min="<?php echo $today; ?>" onchange="showLoading('Loading...'); document.getElementById('dateForm').submit()">
                </form>
            </div>
        </div>

        <!-- Time slots -->
        <div class="book-card">
            <div class="slabel">Step 2</div>
            <div class="d-flex justify-content-between align-items-center mb-1">
                <div class="stitle mb-0">Choose Time</div>
                <span class="text-muted small"><?php echo date('M j, Y', strtotime($selected_date)); ?></span>
            </div>

            <div id="dynamic-slots-container">
            <?php if ($total_dentists <= 0): ?>
                <div class="text-center py-4 text-muted"><i class="bi bi-exclamation-triangle fs-2 d-block mb-2"></i>No dentists configured.</div>
            <?php elseif ($is_clinic_closed): ?>
                <div class="text-center py-4"><i class="bi bi-calendar-x fs-2 d-block mb-2 text-muted"></i><div class="fw-bold mb-1">Clinic Closed</div><div class="text-muted small"><?php echo htmlspecialchars($global_block_note); ?></div></div>
            <?php elseif (empty($slots)): ?>
                <div class="text-center py-4 text-muted"><i class="bi bi-clock-history fs-2 d-block mb-2"></i>No available slots on this date.</div>
            <?php else: ?>
                <div class="slots-grid">
                <?php foreach ($slots as $slot):
                    if ($slot['is_lunch']): ?>
                        <div class="slot-btn slot-full" style="opacity:.65">
                            <span class="slot-time" style="color:#94a3b8;font-size:.8rem;"><?php echo $slot['display']; ?></span>
                            <div class="slot-icons mt-1"><i class="bi bi-cup-hot-fill" style="font-size:.7rem;color:#94a3b8;"></i></div>
                        </div>
                    <?php elseif ($slot['is_full'] || $slot['is_past']): ?>
                        <div class="slot-btn slot-full">
                            <span class="slot-time"><?php echo $slot['display']; ?></span>
                            <div class="slot-icons">
                                <?php if ($slot['capacity'] > 6) { echo "<span style='font-size:.7rem;'><i class='bi bi-person-fill'></i> {$slot['capacity']}</span>"; } else { for($i=0;$i<$slot['capacity'];$i++) echo "<i class='bi bi-person-fill'></i>"; } ?>
                            </div>
                        </div>
                    <?php else:
                        $bc = ($slot['remaining'] == 1 && $slot['capacity'] > 1) ? 'slot-filling' : 'slot-open'; ?>
                        <div class="slot-btn <?php echo $bc; ?>" onclick="openModal('<?php echo $slot['value']; ?>','<?php echo $slot['display']; ?>')">
                            <span class="slot-time"><?php echo $slot['display']; ?></span>
                            <div class="slot-icons">
                                <?php if ($slot['capacity'] > 6): ?>
                                    <div style="font-size:.7rem;color:#94a3b8;"><span><i class="bi bi-person-fill"></i> <?php echo $slot['booked_count']; ?></span><span class="ms-1"><i class="bi bi-person"></i> <?php echo $slot['remaining']; ?></span></div>
                                <?php else: for($i=0;$i<$slot['capacity'];$i++) echo $i<$slot['booked_count']?"<i class='bi bi-person-fill'></i>":"<i class='bi bi-person'></i>"; endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endforeach; ?>
                </div>
                <div class="d-flex justify-content-center gap-4 mt-3 text-muted" style="font-size:.78rem;">
                    <span><i class="bi bi-person me-1"></i> Available</span>
                    <span><i class="bi bi-person-fill me-1"></i> Booked</span>
                </div>
            <?php endif; ?>
            </div>
        </div>

    </div><!-- /screen-booking -->

<?php endif; ?>
</div><!-- /page-wrap -->

<!-- BOOKING MODAL -->
<div class="modal fade" id="bookingModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg">
            <div class="modal-body pt-3 px-4 pb-4">
                <div class="modal-handle d-md-none"></div>
                <div class="d-flex justify-content-between align-items-start mb-3">
                    <div>
                        <h5 class="fw-bold mb-1">Step 3: Your Details</h5>
                        <p class="text-muted small mb-0">
                            <i class="bi bi-calendar2-check text-primary me-1"></i>
                            <span id="mDate"><?php echo date('F j, Y', strtotime($selected_date)); ?></span> at
                            <span id="mTime" class="fw-bold text-dark">--:--</span>
                        </p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>

                <form method="POST" action="" onsubmit="return validateSubmit(event)">
                    <input type="hidden" name="action"       value="book_slot">
                    <input type="hidden" name="date"         value="<?php echo $selected_date; ?>">
                    <input type="hidden" name="time"         id="mInputTime">
                    <input type="hidden" name="patient_type" id="mPatientType" value="new">
                    <input type="hidden" name="patient_id"   id="mPatientId"   value="">

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-secondary mb-1">Preferred Dentist</label>
                        <select class="form-select" id="fDentist" name="dentist_id" onchange="document.getElementById('depFields').classList.remove('d-none')">
                            <option value="" disabled selected>— Select Dentist First —</option>
                        </select>
                        <div class="form-text" style="font-size:.73rem;">Select a dentist to unlock the form.</div>
                    </div>

                    <div id="depFields" class="d-none">
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary mb-1">Full Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" id="fName" class="form-control" placeholder="LAST, FIRST MIDDLE" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold text-secondary mb-1">Mobile Number <span class="text-danger">*</span></label>
                            <input type="tel" name="phone" id="fPhone" class="form-control" placeholder="09XX-XXX-XXXX" required>
                        </div>

                        <label class="form-label small fw-bold text-secondary mb-2">Visit Type</label>
                        <div class="row g-2 mb-3">
                            <?php
                            $csz = count($allowed_visit_types) > 1 ? '6' : '12';
                            $fvt = true;
                            foreach ($allowed_visit_types as $vt):
                                $vt = trim($vt); if (!$vt) continue;
                            ?>
                            <div class="col-<?php echo $csz; ?>">
                                <label class="radio-card w-100">
                                    <input type="radio" name="visit_type" value="<?php echo htmlspecialchars($vt); ?>" <?php echo $fvt ? 'checked' : ''; ?> onchange="toggleIns()">
                                    <span class="fw-medium small ms-2"><?php echo htmlspecialchars($vt); ?></span>
                                </label>
                            </div>
                            <?php $fvt = false; endforeach; ?>
                        </div>

                        <div id="insFields" class="d-none bg-light p-3 rounded-4 mb-3 border">
                            <div class="mb-2">
                                <label class="form-label small fw-bold text-secondary mb-1">Provider Name</label>
                                <input type="text" name="insurance_name" id="ins_name" class="form-control" placeholder="e.g. Maxicare">
                            </div>
                            <div>
                                <label class="form-label small fw-bold text-secondary mb-1">Member / Card Number</label>
                                <input type="text" name="insurance_number" id="ins_num" class="form-control" placeholder="e.g. 123456">
                            </div>
                        </div>

                        <label class="form-label small fw-bold text-secondary mb-1">Services <span class="text-danger">*</span></label>
                        <div class="services-list mb-1" id="servicesList">
                            <?php
                            $svcs = ["Consultation","Oral Prophylaxis (Cleaning)","Restoration (Pasta)","Extraction (Bunot)","Teeth Whitening","Wisdom Tooth Removal","Root Canal Therapy","Dental Implant","Dentures (Pustiso)","Adjustment of Braces","Orthodontics Dental Braces","Dental Bridges","Dental Crowns","Veneers and Laminates","X-rays"];
                            foreach ($svcs as $i => $sv):
                            ?>
                            <label class="service-item w-100">
                                <input class="form-check-input svc-cb flex-shrink-0" type="checkbox" name="services[]" value="<?php echo htmlspecialchars($sv); ?>">
                                <span class="ms-2 fw-medium text-dark small"><?php echo htmlspecialchars($sv); ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div class="text-danger d-none mb-3" id="svcError" style="font-size:.78rem;"><i class="bi bi-exclamation-circle me-1"></i>Please select at least one service.</div>

                        <div class="mb-4">
                            <label class="form-label small fw-bold text-secondary mb-1">Additional Notes <span class="text-muted fw-normal"></span></label>
                            <textarea name="notes" id="fNotes" class="form-control" rows="2" placeholder="Any special requests..."></textarea>
                        </div>

                        <button type="submit" class="cta cta-primary">
                            <i class="bi bi-calendar2-check-fill"></i> Complete Booking
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const allDentists    = <?php echo json_encode($dentists_list); ?>;
let wholeDayBlocks   = <?php echo json_encode($dentistBlocksWhole); ?>;
let hourlyBlocks     = <?php echo json_encode($dentistBlocksHourly); ?>;
let loadedAppts      = <?php echo json_encode($loadedAppointments); ?>;
const selectedDate   = "<?php echo $selected_date; ?>";
const slotDuration   = <?php echo $slot_duration; ?>;

let patientType    = null;
let selPatient     = null;
let patientResults = [];

// ---- SCREENS ----
function showScreen(id) {
    document.querySelectorAll('.bscreen').forEach(s => s.classList.add('d-none'));
    const el = document.getElementById(id);
    if (el) { el.classList.remove('d-none'); el.classList.add('bscreen'); }
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function selectType(type) {
    patientType = type;
    if (type === 'existing') {
        showScreen('screen-search');
    } else {
        selPatient = null;
        document.getElementById('selBadge').classList.add('d-none');
        document.getElementById('mPatientType').value = 'new';
        document.getElementById('mPatientId').value   = '';
        showScreen('screen-booking');
    }
}

function goBackFromBooking() {
    if (patientType === 'existing') showScreen('screen-search');
    else showScreen('screen-type');
}

function changePatient() { showScreen('screen-search'); }

// ---- PATIENT SEARCH ----
async function doSearch() {
    const last  = document.getElementById('sLast').value.trim();
    const first = document.getElementById('sFirst').value.trim();
    const mid   = document.getElementById('sMiddle').value.trim();
    const res   = document.getElementById('searchResults');
    const btn   = document.getElementById('searchBtn');

    if (!last || !first) {
        res.innerHTML = '<div class="text-danger small mt-1"><i class="bi bi-exclamation-circle me-1"></i>Last Name and First Name are required.</div>';
        return;
    }

    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Searching...';
    btn.disabled = true;
    res.innerHTML = '';

    try {
        const r = await fetch(`book.php?ajax_search_patient=1&last_name=${encodeURIComponent(last)}&first_name=${encodeURIComponent(first)}&middle_name=${encodeURIComponent(mid)}`);
        patientResults = await r.json();
        renderResults(patientResults);
    } catch(e) {
        res.innerHTML = '<div class="text-danger small">Search failed. Please try again.</div>';
    }

    btn.innerHTML = '<i class="bi bi-search"></i> Search';
    btn.disabled = false;
}

function renderResults(patients) {
    const el = document.getElementById('searchResults');
    if (!patients.length) {
        el.innerHTML = `<div class="no-results"><i class="bi bi-person-x-fill fs-2 d-block mb-2 text-muted"></i><strong>No records found</strong><br><span class="small">Check the spelling or try a different name.</span></div>`;
        return;
    }
    let html = `<div class="small fw-bold text-secondary mb-2 mt-3">${patients.length} record(s) found — tap to select:</div>`;
    patients.forEach((p, i) => {
        const full  = p.last_name + ', ' + p.first_name + (p.middle_name ? ' ' + p.middle_name : '');
        const phone = p.mobile_no || 'No contact on file';
        const init  = (p.first_name[0] || '') + (p.last_name[0] || '');
        html += `<div class="patient-card" onclick="pickPatient(${i})">
            <div class="pat-avatar">${escH(init.toUpperCase())}</div>
            <div class="flex-fill">
                <div class="pat-name">${escH(full)}</div>
                <div class="pat-phone"><i class="bi bi-telephone me-1"></i>${escH(phone)}</div>
            </div>
            <i class="bi bi-chevron-right text-muted ms-2"></i>
        </div>`;
    });
    el.innerHTML = html;
}

function pickPatient(idx) {
    selPatient = patientResults[idx];
    const full = selPatient.last_name + ', ' + selPatient.first_name + (selPatient.middle_name ? ' ' + selPatient.middle_name : '');
    document.getElementById('selBadgeName').textContent = full;
    document.getElementById('selBadge').classList.remove('d-none');
    document.getElementById('mPatientType').value = 'existing';
    document.getElementById('mPatientId').value   = selPatient.id;
    showScreen('screen-booking');
}

// ---- DATE DRAG ----
const slider = document.getElementById('dateScrollContainer');
let isDown = false, isDrag = false, startX, scrollL;
if (slider) {
    slider.addEventListener('mousedown', e => { isDown = true; isDrag = false; startX = e.pageX - slider.offsetLeft; scrollL = slider.scrollLeft; });
    slider.addEventListener('mouseleave', () => isDown = false);
    slider.addEventListener('mouseup',   () => isDown = false);
    slider.addEventListener('mousemove', e => {
        if (!isDown) return; e.preventDefault(); isDrag = true;
        slider.scrollLeft = scrollL - (e.pageX - slider.offsetLeft - startX) * 2;
    });
}
function saveState() {
    if (patientType) sessionStorage.setItem('bkType', patientType);
    if (selPatient)  sessionStorage.setItem('bkPatient', JSON.stringify(selPatient));
    else             sessionStorage.removeItem('bkPatient');
}

function handleDateClick(e, date) {
    if (isDrag) { e.preventDefault(); return; }
    saveState();
    showLoading('Loading schedule...');
}

document.addEventListener('DOMContentLoaded', () => {
    const a = document.querySelector('.date-pill.active');
    if (a) a.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });

    const hasError   = <?php echo $message ? 'true' : 'false'; ?>;
    const errorPType = '<?php echo $booking_patient_type; ?>';

    if (hasError) {
        patientType = errorPType;
        tryRestorePatient(errorPType);
        showScreen('screen-booking');
    } else {
        const savedType = sessionStorage.getItem('bkType');
        if (savedType) {
            patientType = savedType;
            tryRestorePatient(savedType);
            showScreen('screen-booking');
        }
    }
});

function tryRestorePatient(type) {
    if (type !== 'existing') return;
    try {
        const sp = sessionStorage.getItem('bkPatient');
        if (!sp) return;
        selPatient = JSON.parse(sp);
        const full = selPatient.last_name + ', ' + selPatient.first_name + (selPatient.middle_name ? ' ' + selPatient.middle_name : '');
        document.getElementById('selBadgeName').textContent = full;
        document.getElementById('selBadge').classList.remove('d-none');
        document.getElementById('mPatientType').value = 'existing';
        document.getElementById('mPatientId').value   = selPatient.id;
    } catch(e) {}
}

// ---- TIME SLOTS ----
function tMins(t) { if (!t) return 0; const p = t.split(':'); return +p[0]*60 + +p[1]; }

function openModal(tv, td) {
    document.getElementById('mInputTime').value = tv;
    document.getElementById('mTime').innerText  = td;

    const sel = document.getElementById('fDentist');
    sel.innerHTML = '<option value="" disabled>— Select Dentist First —</option><option value="Any">Any Available Dentist</option>';

    const cs = tMins(tv), ce = cs + slotDuration;
    let avail = 0, singleId = null;

    allDentists.forEach(d => {
        let blk = wholeDayBlocks.includes(d.id) || wholeDayBlocks.includes(String(d.id));
        if (!blk) for (const b of hourlyBlocks) {
            if (String(b.dentist_id) === String(d.id) && cs < tMins(b.end_time) && ce > tMins(b.start_time)) { blk = true; break; }
        }
        if (!blk) for (const a of loadedAppts) {
            if (String(a.dentist_id) === String(d.id)) {
                const as = tMins(a.start.split(' ')[1]), ae = tMins(a.end.split(' ')[1]);
                if (cs < ae && ce > as) { blk = true; break; }
            }
        }
        const n = d.fullname || d.name || d.username || 'Unknown';
        const o = document.createElement('option');
        o.value = d.id;
        if (blk) { o.text = 'Dr. ' + n + ' (Unavailable)'; o.disabled = true; o.style.color = '#adb5bd'; }
        else      { o.text = 'Dr. ' + n; avail++; singleId = d.id; }
        sel.appendChild(o);
    });

    // Reset
    document.getElementById('fNotes').value = '';
    document.querySelectorAll('.svc-cb').forEach(c => c.checked = false);
    document.getElementById('svcError').classList.add('d-none');
    const fr = document.querySelector('input[name="visit_type"]');
    if (fr) fr.checked = true;
    toggleIns();

    const fName = document.getElementById('fName'), fPhone = document.getElementById('fPhone');
    if (patientType === 'existing' && selPatient) {
        const full = selPatient.last_name + ', ' + selPatient.first_name + (selPatient.middle_name ? ' ' + selPatient.middle_name : '');
        fName.value = full.toUpperCase(); fPhone.value = selPatient.mobile_no || '';
        fName.readOnly = true; fPhone.readOnly = true;
    } else {
        fName.value = ''; fPhone.value = '';
        fName.readOnly = false; fPhone.readOnly = false;
    }

    if (avail === 1 && singleId) {
        sel.value = singleId;
        document.getElementById('depFields').classList.remove('d-none');
    } else {
        sel.querySelector('option[value=""]').selected = true;
        document.getElementById('depFields').classList.add('d-none');
    }

    new bootstrap.Modal(document.getElementById('bookingModal')).show();
}

function toggleIns() {
    const ir = document.querySelector('input[value="Insurance"]');
    const fb = document.getElementById('insFields');
    const in_ = document.getElementById('ins_name'), inu = document.getElementById('ins_num');
    if (!ir || !fb) return;
    if (ir.checked) { fb.classList.remove('d-none'); in_.required = inu.required = true; }
    else { fb.classList.add('d-none'); in_.required = inu.required = false; in_.value = inu.value = ''; }
}

function validateSubmit(e) {
    const ok = Array.from(document.querySelectorAll('.svc-cb')).some(c => c.checked);
    if (!ok) {
        e.preventDefault();
        document.getElementById('svcError').classList.remove('d-none');
        document.getElementById('servicesList').scrollTop = 0;
        return false;
    }
    document.getElementById('svcError').classList.add('d-none');
    const m = bootstrap.Modal.getInstance(document.getElementById('bookingModal'));
    if (m) m.hide();
    showLoading('Securing your slot...');
    return true;
}

function showLoading(msg) {
    document.getElementById('loadingText').innerText = msg || 'Loading...';
    document.getElementById('loadingOverlay').classList.remove('d-none');
}

function showBookingInfo() {
    document.getElementById('postBookingAction').classList.add('d-none');
    document.getElementById('bookingInfoBlock').classList.remove('d-none');
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

function escH(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

// ---- AUTO REFRESH ----
async function poll() {
    if (document.querySelector('.bi-calendar2-check-fill,.bi-check-circle-fill')) return;
    try {
        const r = await fetch(`?date=${selectedDate}&ajax_poll=1&_t=${Date.now()}`);
        if (!r.ok) return;
        const d = await r.json();
        wholeDayBlocks = d.dentistBlocksWhole  || [];
        hourlyBlocks   = d.dentistBlocksHourly || [];
        loadedAppts    = d.loadedAppointments  || [];
        renderSlots(d);
    } catch(e) {}
}

function renderSlots(d) {
    const c = document.getElementById('dynamic-slots-container'); if (!c) return;
    if (d.total_dentists <= 0) { c.innerHTML = `<div class="text-center py-4 text-muted"><i class="bi bi-exclamation-triangle fs-2 d-block mb-2"></i>No dentists configured.</div>`; return; }
    if (d.is_clinic_closed) { c.innerHTML = `<div class="text-center py-4"><i class="bi bi-calendar-x fs-2 d-block mb-2 text-muted"></i><div class="fw-bold mb-1">Clinic Closed</div><div class="text-muted small">${d.global_block_note||''}</div></div>`; return; }
    if (!d.slots || !d.slots.length) { c.innerHTML = `<div class="text-center py-4 text-muted"><i class="bi bi-clock-history fs-2 d-block mb-2"></i>No available slots.</div>`; return; }

    let h = '<div class="slots-grid">';
    d.slots.forEach(s => {
        if (s.is_lunch) {
            h += `<div class="slot-btn slot-full" style="opacity:.65"><span class="slot-time" style="color:#94a3b8;font-size:.8rem;">${s.display}</span><div class="slot-icons mt-1"><i class="bi bi-cup-hot-fill" style="font-size:.7rem;color:#94a3b8;"></i></div></div>`;
        } else if (s.is_full || s.is_past) {
            let ic = s.capacity > 6 ? `<span style="font-size:.7rem;"><i class="bi bi-person-fill"></i> ${s.capacity}</span>` : Array.from({length:s.capacity},()=>'<i class="bi bi-person-fill"></i>').join('');
            h += `<div class="slot-btn slot-full"><span class="slot-time">${s.display}</span><div class="slot-icons">${ic}</div></div>`;
        } else {
            const cls = (s.remaining == 1 && s.capacity > 1) ? 'slot-filling' : 'slot-open';
            let ic = s.capacity > 6
                ? `<div style="font-size:.7rem;color:#94a3b8;"><span><i class="bi bi-person-fill"></i> ${s.booked_count}</span><span class="ms-1"><i class="bi bi-person"></i> ${s.remaining}</span></div>`
                : Array.from({length:s.capacity},(_,i)=>i<s.booked_count?'<i class="bi bi-person-fill"></i>':'<i class="bi bi-person"></i>').join('');
            h += `<div class="slot-btn ${cls}" onclick="openModal('${s.value}','${s.display}')"><span class="slot-time">${s.display}</span><div class="slot-icons">${ic}</div></div>`;
        }
    });
    h += `</div><div class="d-flex justify-content-center gap-4 mt-3 text-muted" style="font-size:.78rem;"><span><i class="bi bi-person me-1"></i> Available</span><span><i class="bi bi-person-fill me-1"></i> Booked</span></div>`;
    if (c.innerHTML !== h) c.innerHTML = h;
}

setInterval(poll, 5000);

<?php if ($success_data): ?>
sessionStorage.removeItem('bkType');
sessionStorage.removeItem('bkPatient');
<?php endif; ?>
</script>
</body>
</html>
