<?php
/**
 * COUNTER KIOSK DISPLAY
 * Patient-facing available schedule display for the front desk monitor.
 * No admin login required — shows available/booked slots and allows quick booking.
 */

date_default_timezone_set('Asia/Manila');

// --- DB CONNECTION ---
if (!isset($pdo)) {
    if (file_exists(__DIR__ . '/.env')) {
        $lines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) continue;
            if (strpos($line, '=') !== false) {
                list($n, $v) = explode('=', $line, 2);
                $_ENV[trim($n)] = trim($v);
            }
        }
    }
    try {
        $pdo = new PDO(
            "mysql:host=" . ($_ENV['DB_HOST'] ?? 'localhost') . ";dbname=" . ($_ENV['DB_NAME'] ?? 'db_smile') . ";charset=utf8mb4",
            $_ENV['DB_USER'] ?? 'root',
            $_ENV['DB_PASS'] ?? ''
        );
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        die("<div style='padding:20px;color:red;'>Database connection failed.</div>");
    }
}

// --- COMPANY SETTINGS ---
$cs = ['company_name' => 'Dental Clinic', 'company_logo' => '', 'start_time' => '09:00:00', 'end_time' => '17:00:00', 'slot_duration' => 30, 'lunch_start' => null, 'lunch_end' => null];
try { $row = $pdo->query("SELECT * FROM company_settings LIMIT 1")->fetch(); if ($row) $cs = array_merge($cs, $row); } catch (Exception $e) {}

$clinic_name  = $cs['company_name'];
$clinic_logo  = $cs['company_logo'];
$slot_dur     = max(15, (int)$cs['slot_duration']);
$clinic_start = $cs['start_time'];
$clinic_end   = $cs['end_time'];
$lunch_start  = !empty($cs['lunch_start']) ? $cs['lunch_start'] : null;
$lunch_end    = !empty($cs['lunch_end'])   ? $cs['lunch_end']   : null;

// --- DENTISTS ---
$dentists = [];
try { $dentists = $pdo->query("SELECT id, username, fullname, schedule_color FROM users WHERE role='dentist' OR role='Dentist' ORDER BY fullname, username")->fetchAll(); } catch (Exception $e) {}
$total_dentists = count($dentists);

// --- AJAX: GET SLOTS FOR A DATE ---
if (isset($_GET['ajax']) && $_GET['ajax'] === 'slots') {
    $date = $_GET['date'] ?? date('Y-m-d');
    $slots = buildSlots($pdo, $date, $clinic_start, $clinic_end, $slot_dur, $lunch_start, $lunch_end, $dentists, $total_dentists);
    header('Content-Type: application/json');
    echo json_encode($slots);
    exit;
}

// --- AJAX: BOOK A SLOT ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'kiosk_book') {
    header('Content-Type: application/json');
    $name  = trim($_POST['name'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $date  = $_POST['date'] ?? date('Y-m-d');
    $time  = $_POST['time'] ?? '';
    $dentist_id = !empty($_POST['dentist_id']) ? (int)$_POST['dentist_id'] : null;

    if (!$name || !$phone || !$time) { echo json_encode(['success' => false, 'error' => 'Name, phone, and time are required.']); exit; }

    // Normalise time
    if (strlen($time) === 5) $time .= ':00';
    $end_time = date('H:i:s', strtotime("+{$slot_dur} minutes", strtotime($time)));
    $full_start = $date . ' ' . $time;
    $full_end   = $date . ' ' . $end_time;

    // Conflict check
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date)=? AND status!='cancelled' AND appointment_date<? AND appointment_end_date>?");
    $stmt->execute([$date, $full_end, $full_start]);
    $booked = (int)$stmt->fetchColumn();
    $avail  = capacityAt($pdo, $date, $time, $end_time, $total_dentists, $lunch_start, $lunch_end);
    if ($booked >= $avail) { echo json_encode(['success' => false, 'error' => 'Sorry, that slot was just taken. Please choose another.']); exit; }

    // Dentist check
    $dentist_name = 'Any';
    if ($dentist_id) {
        $du = $pdo->prepare("SELECT fullname, username FROM users WHERE id=?");
        $du->execute([$dentist_id]);
        $dr = $du->fetch();
        if ($dr) $dentist_name = !empty($dr['fullname']) ? $dr['fullname'] : $dr['username'];
        // Check dentist not already booked
        $dc = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date)=? AND dentist_id=? AND status!='cancelled' AND appointment_date<? AND appointment_end_date>?");
        $dc->execute([$date, $dentist_id, $full_end, $full_start]);
        if ($dc->fetchColumn() > 0) { echo json_encode(['success' => false, 'error' => "Dr. {$dentist_name} is already booked at that time."]); exit; }
    }

    $pdo->prepare("INSERT INTO appointments (patient_name, contact_number, appointment_date, appointment_end_date, status, requested_dentist, dentist_id, appointed_by) VALUES (?,?,?,?,'pending',?,?,?)")
        ->execute([$name, $phone, $full_start, $full_end, $dentist_name, $dentist_id, 'Kiosk']);

    echo json_encode(['success' => true, 'time' => date('g:i A', strtotime($time))]);
    exit;
}

// --- HELPERS ---
function capacityAt($pdo, $date, $time, $end_time, $total, $ls, $le) {
    if ($ls && $le && $time < $le && $end_time > $ls) return 0;
    $g = $pdo->prepare("SELECT COUNT(*) FROM blocked_days WHERE blocked_date=?"); $g->execute([$date]);
    if ($g->fetchColumn() > 0) return 0;
    $w = $pdo->prepare("SELECT COUNT(DISTINCT dentist_id) FROM dentist_blocks WHERE block_date=? AND is_whole_day=1"); $w->execute([$date]);
    $h = $pdo->prepare("SELECT COUNT(DISTINCT dentist_id) FROM dentist_blocks WHERE block_date=? AND is_whole_day=0 AND start_time<? AND end_time>?"); $h->execute([$date, $end_time, $time]);
    return max(0, $total - (int)$w->fetchColumn() - (int)$h->fetchColumn());
}

function buildSlots($pdo, $date, $start, $end, $dur, $ls, $le, $dentists, $total) {
    $slots  = [];
    $ts_s   = strtotime(date('Y-m-d') . ' ' . $start);
    $ts_e   = strtotime(date('Y-m-d') . ' ' . $end);
    for ($t = $ts_s; $t < $ts_e; $t += ($dur * 60)) {
        $tStr    = date('H:i:s', $t);
        $tEnd    = date('H:i:s', $t + ($dur * 60));
        $tLabel  = date('g:i A', $t);
        $tEndLbl = date('g:i A', $t + ($dur * 60));
        $capacity = capacityAt($pdo, $date, $tStr, $tEnd, $total, $ls, $le);
        if ($capacity <= 0) { $slots[] = ['time' => $tStr, 'label' => $tLabel, 'end_label' => $tEndLbl, 'status' => 'closed', 'booked' => 0, 'capacity' => 0, 'appts' => []]; continue; }

        $stmt = $pdo->prepare("SELECT a.id, a.patient_name, a.requested_dentist, a.dentist_id, a.status FROM appointments a WHERE DATE(a.appointment_date)=? AND a.status!='cancelled' AND a.appointment_date<? AND a.appointment_end_date>? ORDER BY a.appointment_date");
        $stmt->execute([$date, $date . ' ' . $tEnd, $date . ' ' . $tStr]);
        $appts = $stmt->fetchAll();
        $booked = count($appts);
        $status = $booked >= $capacity ? 'full' : ($booked > 0 ? 'partial' : 'open');
        $slots[] = ['time' => $tStr, 'label' => $tLabel, 'end_label' => $tEndLbl, 'status' => $status, 'booked' => $booked, 'capacity' => $capacity, 'appts' => $appts];
    }
    return $slots;
}

// Pre-load today's slots for initial render
$today = date('Y-m-d');
$initDate  = $today;
$initSlots = buildSlots($pdo, $initDate, $clinic_start, $clinic_end, $slot_dur, $lunch_start, $lunch_end, $dentists, $total_dentists);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo htmlspecialchars($clinic_name); ?> — Schedule Display</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
    :root {
        --open-color: #198754;
        --partial-color: #0d6efd;
        --full-color: #dc3545;
        --closed-color: #adb5bd;
    }
    body { background: #0f1117; color: #e8eaf6; font-family: 'Segoe UI', system-ui, sans-serif; min-height: 100vh; overflow-x: hidden; }

    /* Header */
    .kiosk-header { background: linear-gradient(135deg, #1a1d2e 0%, #12151f 100%); border-bottom: 1px solid rgba(255,255,255,0.08); padding: 18px 32px; }
    .clinic-logo { height: 52px; width: 52px; object-fit: cover; border-radius: 10px; }
    .clinic-name { font-size: 1.6rem; font-weight: 700; letter-spacing: -0.5px; }
    .kiosk-clock { font-size: 2.2rem; font-weight: 300; font-variant-numeric: tabular-nums; color: #a5b4fc; }
    .kiosk-date-label { font-size: 0.95rem; color: #94a3b8; }

    /* Date selector */
    .date-nav { background: #1a1d2e; border-bottom: 1px solid rgba(255,255,255,0.06); padding: 12px 32px; }
    .date-btn { background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); color: #e2e8f0; border-radius: 8px; padding: 6px 18px; font-size: 0.9rem; transition: all .15s; }
    .date-btn:hover { background: rgba(99,102,241,0.25); border-color: #6366f1; color: #fff; }
    .date-btn.active { background: rgba(99,102,241,0.3); border-color: #818cf8; color: #c7d2fe; font-weight: 600; }
    #date-picker { background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); color: #e2e8f0; border-radius: 8px; padding: 6px 12px; font-size: 0.9rem; }
    #date-picker::-webkit-calendar-picker-indicator { filter: invert(1); }

    /* Slot grid */
    .slots-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 14px; padding: 28px 32px; }

    .slot-card { border-radius: 14px; padding: 18px 16px; cursor: default; transition: transform .15s, box-shadow .15s; position: relative; overflow: hidden; }
    .slot-card.open { background: rgba(25,135,84,0.15); border: 1.5px solid rgba(25,135,84,0.5); }
    .slot-card.partial { background: rgba(13,110,253,0.12); border: 1.5px solid rgba(13,110,253,0.4); }
    .slot-card.full { background: rgba(220,53,69,0.1); border: 1.5px solid rgba(220,53,69,0.3); cursor: not-allowed; }
    .slot-card.closed { background: rgba(173,181,189,0.06); border: 1.5px solid rgba(173,181,189,0.15); cursor: not-allowed; }
    .slot-card.open:hover, .slot-card.partial:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(0,0,0,0.35); }

    .slot-time { font-size: 1.3rem; font-weight: 700; margin-bottom: 4px; }
    .slot-time-end { font-size: 0.75rem; color: #94a3b8; }
    .slot-card.open .slot-time { color: #4ade80; }
    .slot-card.partial .slot-time { color: #60a5fa; }
    .slot-card.full .slot-time { color: #f87171; }
    .slot-card.closed .slot-time { color: #6b7280; }

    .slot-badge { font-size: 0.7rem; padding: 3px 10px; border-radius: 20px; font-weight: 600; letter-spacing: 0.4px; display: inline-block; margin-bottom: 10px; }
    .open .slot-badge { background: rgba(74,222,128,0.2); color: #4ade80; }
    .partial .slot-badge { background: rgba(96,165,250,0.2); color: #60a5fa; }
    .full .slot-badge { background: rgba(248,113,113,0.2); color: #f87171; }
    .closed .slot-badge { background: rgba(107,114,128,0.15); color: #6b7280; }

    .slot-appt-list { list-style: none; padding: 0; margin: 0 0 10px; }
    .slot-appt-list li { font-size: 0.75rem; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; padding: 1px 0; }

    .btn-book { width: 100%; border-radius: 8px; font-size: 0.85rem; font-weight: 600; padding: 7px 0; margin-top: 4px; background: rgba(74,222,128,0.15); border: 1px solid rgba(74,222,128,0.4); color: #4ade80; transition: all .15s; }
    .btn-book:hover { background: rgba(74,222,128,0.3); border-color: #4ade80; color: #fff; }
    .partial .btn-book { background: rgba(96,165,250,0.15); border-color: rgba(96,165,250,0.4); color: #60a5fa; }
    .partial .btn-book:hover { background: rgba(96,165,250,0.3); border-color: #60a5fa; color: #fff; }

    /* Booking modal */
    .modal-content { background: #1e2130; border: 1px solid rgba(255,255,255,0.1); color: #e2e8f0; border-radius: 16px; }
    .modal-header { border-bottom: 1px solid rgba(255,255,255,0.08); }
    .modal-footer { border-top: 1px solid rgba(255,255,255,0.08); }
    .form-control, .form-select { background: rgba(255,255,255,0.07); border: 1px solid rgba(255,255,255,0.15); color: #e2e8f0; border-radius: 8px; }
    .form-control:focus, .form-select:focus { background: rgba(255,255,255,0.1); border-color: #818cf8; color: #fff; box-shadow: 0 0 0 3px rgba(129,140,248,0.2); }
    .form-control::placeholder { color: #64748b; }
    .form-select option { background: #1e2130; }
    .form-label { font-size: 0.82rem; color: #94a3b8; font-weight: 500; }

    /* Legend */
    .legend-dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; }

    /* Empty / loading */
    .kiosk-empty { text-align: center; padding: 60px 20px; color: #475569; }
    .kiosk-empty i { font-size: 3.5rem; display: block; margin-bottom: 16px; }

    /* Auto-refresh indicator */
    .refresh-bar { height: 3px; background: rgba(99,102,241,0.3); position: fixed; bottom: 0; left: 0; transition: width linear; }

    /* Spinner overlay */
    #loading-overlay { position: fixed; inset: 0; background: rgba(15,17,23,0.7); z-index: 9998; display: none; align-items: center; justify-content: center; }

    /* Success toast */
    .kiosk-toast { position: fixed; bottom: 24px; left: 50%; transform: translateX(-50%); background: #166534; color: #bbf7d0; border-radius: 12px; padding: 14px 28px; font-weight: 600; font-size: 1rem; z-index: 9999; opacity: 0; transition: opacity .3s; pointer-events: none; box-shadow: 0 8px 32px rgba(0,0,0,0.4); }
    .kiosk-toast.show { opacity: 1; }

    @media (max-width: 600px) {
        .kiosk-header { padding: 14px 16px; }
        .clinic-name { font-size: 1.2rem; }
        .kiosk-clock { font-size: 1.6rem; }
        .slots-grid { grid-template-columns: repeat(auto-fill, minmax(160px, 1fr)); padding: 16px; gap: 10px; }
        .date-nav { padding: 10px 16px; }
    }
</style>
</head>
<body>

<!-- HEADER -->
<div class="kiosk-header d-flex align-items-center justify-content-between flex-wrap gap-2">
    <div class="d-flex align-items-center gap-3">
        <?php if (!empty($clinic_logo) && file_exists($clinic_logo)): ?>
            <img src="<?php echo htmlspecialchars($clinic_logo); ?>" class="clinic-logo" alt="Logo">
        <?php else: ?>
            <div class="d-flex align-items-center justify-content-center rounded-3" style="width:52px;height:52px;background:rgba(99,102,241,0.2);font-size:1.6rem;">🦷</div>
        <?php endif; ?>
        <div>
            <div class="clinic-name"><?php echo htmlspecialchars($clinic_name); ?></div>
            <div class="kiosk-date-label">Available Schedule</div>
        </div>
    </div>
    <div class="text-end">
        <div class="kiosk-clock" id="live-clock">--:-- --</div>
        <div class="kiosk-date-label" id="live-date"></div>
    </div>
</div>

<!-- DATE NAVIGATION -->
<div class="date-nav d-flex align-items-center gap-2 flex-wrap">
    <button class="date-btn active" id="btn-today" onclick="selectDate('<?php echo $today; ?>', this)">Today</button>
    <button class="date-btn" id="btn-tomorrow" onclick="selectDate('<?php echo date('Y-m-d', strtotime('+1 day')); ?>', this)">Tomorrow</button>
    <input type="date" id="date-picker" value="<?php echo $today; ?>" min="<?php echo $today; ?>" onchange="selectDate(this.value, null)">
    <div class="ms-auto d-flex align-items-center gap-3 flex-wrap">
        <span class="d-flex align-items-center gap-1 small" style="color:#4ade80;"><span class="legend-dot" style="background:#4ade80;"></span> Available</span>
        <span class="d-flex align-items-center gap-1 small" style="color:#60a5fa;"><span class="legend-dot" style="background:#60a5fa;"></span> Has bookings</span>
        <span class="d-flex align-items-center gap-1 small" style="color:#f87171;"><span class="legend-dot" style="background:#f87171;"></span> Full</span>
        <span class="d-flex align-items-center gap-1 small" style="color:#6b7280;"><span class="legend-dot" style="background:#6b7280;"></span> Closed/Break</span>
    </div>
</div>

<!-- SLOTS AREA -->
<div id="slots-container">
    <?php echo buildSlotsHTML($initSlots, $dentists); ?>
</div>

<!-- LOADING OVERLAY -->
<div id="loading-overlay">
    <div class="spinner-border text-light" style="width:3rem;height:3rem;" role="status"></div>
</div>

<!-- BOOKING MODAL -->
<div class="modal fade" id="bookModal" tabindex="-1" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-1">
                <h5 class="modal-title fw-bold"><i class="bi bi-calendar-check me-2 text-success"></i>Book Appointment</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2">
                <div class="alert alert-info py-2 px-3 mb-3 rounded-3 d-flex align-items-center gap-2" style="background:rgba(96,165,250,0.12);border:1px solid rgba(96,165,250,0.3);color:#93c5fd;font-size:0.88rem;">
                    <i class="bi bi-clock-fill"></i>
                    <span id="book-slot-label">--</span>
                </div>
                <div class="mb-3">
                    <label class="form-label">Patient Name <span class="text-danger">*</span></label>
                    <input type="text" id="book-name" class="form-control" placeholder="Full name" autocomplete="off">
                </div>
                <div class="mb-3">
                    <label class="form-label">Contact Number <span class="text-danger">*</span></label>
                    <input type="tel" id="book-phone" class="form-control" placeholder="e.g. 09xx xxx xxxx" autocomplete="off">
                </div>
                <?php if (!empty($dentists)): ?>
                <div class="mb-3">
                    <label class="form-label">Preferred Dentist</label>
                    <select id="book-dentist" class="form-select">
                        <option value="">Any Available</option>
                        <?php foreach ($dentists as $d): $dn = !empty($d['fullname']) ? $d['fullname'] : $d['username']; ?>
                        <option value="<?php echo $d['id']; ?>"><?php echo htmlspecialchars($dn); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div id="book-error" class="alert alert-danger py-2 px-3 rounded-3 d-none" style="font-size:0.88rem;"></div>
            </div>
            <div class="modal-footer border-0 pt-1">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-success px-4 fw-bold" id="btn-confirm-book" onclick="submitBooking()">
                    <i class="bi bi-check-lg me-1"></i> Confirm Booking
                </button>
            </div>
        </div>
    </div>
</div>

<!-- SUCCESS TOAST -->
<div class="kiosk-toast" id="kiosk-toast"></div>

<!-- AUTO-REFRESH PROGRESS BAR -->
<div class="refresh-bar" id="refresh-bar" style="width:100%;"></div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// --- STATE ---
var currentDate = '<?php echo $today; ?>';
var pendingSlotTime = '';
var pendingSlotLabel = '';
var refreshTimer = null;
var REFRESH_INTERVAL = 30000; // 30 seconds
var refreshStart = Date.now();

// --- CLOCK ---
function updateClock() {
    const now = new Date();
    const h = now.getHours(), m = now.getMinutes(), s = now.getSeconds();
    const ampm = h >= 12 ? 'PM' : 'AM';
    const hh = h % 12 || 12;
    document.getElementById('live-clock').textContent = String(hh).padStart(2,'0') + ':' + String(m).padStart(2,'0') + ' ' + ampm;
    const days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
    const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
    document.getElementById('live-date').textContent = days[now.getDay()] + ', ' + months[now.getMonth()] + ' ' + now.getDate() + ', ' + now.getFullYear();
}
setInterval(updateClock, 1000);
updateClock();

// --- REFRESH BAR ANIMATION ---
function animateRefreshBar() {
    const bar = document.getElementById('refresh-bar');
    refreshStart = Date.now();
    bar.style.transition = 'none';
    bar.style.width = '100%';
    requestAnimationFrame(() => {
        requestAnimationFrame(() => {
            bar.style.transition = 'width ' + (REFRESH_INTERVAL / 1000) + 's linear';
            bar.style.width = '0%';
        });
    });
}

// --- DATE SELECTION ---
function selectDate(date, btnEl) {
    currentDate = date;
    document.getElementById('date-picker').value = date;
    document.querySelectorAll('.date-btn').forEach(b => b.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');
    else {
        const today = '<?php echo $today; ?>';
        const tomorrow = '<?php echo date('Y-m-d', strtotime('+1 day')); ?>';
        if (date === today) document.getElementById('btn-today').classList.add('active');
        else if (date === tomorrow) document.getElementById('btn-tomorrow').classList.add('active');
    }
    loadSlots(date, true);
}

// --- LOAD SLOTS FROM SERVER ---
async function loadSlots(date, showLoader) {
    if (showLoader) document.getElementById('loading-overlay').style.display = 'flex';
    try {
        const res = await fetch('kiosk?ajax=slots&date=' + date + '&_=' + Date.now());
        const slots = await res.json();
        document.getElementById('slots-container').innerHTML = renderSlots(slots);
    } catch(e) {
        console.error('Failed to load slots', e);
    } finally {
        if (showLoader) document.getElementById('loading-overlay').style.display = 'none';
        animateRefreshBar();
    }
}

// --- RENDER SLOTS (CLIENT-SIDE) ---
function renderSlots(slots) {
    if (!slots || slots.length === 0) {
        return '<div class="kiosk-empty"><i class="bi bi-calendar-x"></i>No time slots configured for this date.</div>';
    }
    let html = '<div class="slots-grid">';
    slots.forEach(s => {
        const statusLabel = { open: 'Available', partial: 'Has Bookings', full: 'Fully Booked', closed: 'Closed' }[s.status] || s.status;
        html += `<div class="slot-card ${s.status}">`;
        html += `<div class="slot-time">${s.label}</div>`;
        html += `<div class="slot-time-end">${s.end_label}</div>`;
        html += `<div class="slot-badge">${statusLabel}</div>`;
        if (s.appts && s.appts.length > 0) {
            html += '<ul class="slot-appt-list">';
            s.appts.forEach(a => {
                const icon = a.status === 'completed' ? '✓' : a.status === 'pending' ? '…' : '•';
                html += `<li>${icon} ${escHtml(a.patient_name)}</li>`;
            });
            html += '</ul>';
        }
        if (s.status === 'open' || s.status === 'partial') {
            html += `<button class="btn-book" onclick="openBooking('${s.time}', '${escAttr(s.label + ' – ' + s.end_label)}')"><i class="bi bi-plus-circle me-1"></i>Book This Slot</button>`;
        }
        html += '</div>';
    });
    html += '</div>';
    return html;
}

function escHtml(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
function escAttr(s) { return s.replace(/'/g, "&#39;").replace(/"/g, '&quot;'); }

// --- BOOKING ---
function openBooking(time, label) {
    pendingSlotTime = time;
    pendingSlotLabel = label;
    document.getElementById('book-slot-label').textContent = label + ' on ' + formatDate(currentDate);
    document.getElementById('book-name').value = '';
    document.getElementById('book-phone').value = '';
    if (document.getElementById('book-dentist')) document.getElementById('book-dentist').value = '';
    document.getElementById('book-error').classList.add('d-none');
    document.getElementById('btn-confirm-book').disabled = false;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('bookModal')).show();
    setTimeout(() => document.getElementById('book-name').focus(), 350);
}

async function submitBooking() {
    const name  = document.getElementById('book-name').value.trim();
    const phone = document.getElementById('book-phone').value.trim();
    const dentistEl = document.getElementById('book-dentist');
    const dentist_id = dentistEl ? dentistEl.value : '';
    const errEl = document.getElementById('book-error');

    if (!name || !phone) { errEl.textContent = 'Please fill in name and contact number.'; errEl.classList.remove('d-none'); return; }
    errEl.classList.add('d-none');

    const btn = document.getElementById('btn-confirm-book');
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Booking...';

    const fd = new FormData();
    fd.append('action', 'kiosk_book');
    fd.append('name', name);
    fd.append('phone', phone);
    fd.append('date', currentDate);
    fd.append('time', pendingSlotTime);
    if (dentist_id) fd.append('dentist_id', dentist_id);

    try {
        const res = await fetch('kiosk', { method: 'POST', body: fd });
        const data = await res.json();
        if (data.success) {
            bootstrap.Modal.getInstance(document.getElementById('bookModal')).hide();
            showToast('✓ Booked for ' + data.time + '! See you soon, ' + name + '.');
            loadSlots(currentDate, false);
        } else {
            errEl.textContent = data.error || 'Booking failed. Please try again.';
            errEl.classList.remove('d-none');
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Confirm Booking';
        }
    } catch(e) {
        errEl.textContent = 'Network error. Please try again.';
        errEl.classList.remove('d-none');
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Confirm Booking';
    }
}

// --- TOAST ---
function showToast(msg) {
    const t = document.getElementById('kiosk-toast');
    t.textContent = msg;
    t.classList.add('show');
    setTimeout(() => t.classList.remove('show'), 4000);
}

// --- DATE FORMATTER ---
function formatDate(dateStr) {
    const d = new Date(dateStr + 'T00:00:00');
    return d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
}

// --- AUTO-REFRESH ---
function startAutoRefresh() {
    clearInterval(refreshTimer);
    refreshTimer = setInterval(() => loadSlots(currentDate, false), REFRESH_INTERVAL);
    animateRefreshBar();
}

startAutoRefresh();
</script>
</body>
</html>
<?php

// Server-side slot HTML builder for initial render
function buildSlotsHTML($slots, $dentists) {
    if (empty($slots)) return '<div class="kiosk-empty"><i class="bi bi-calendar-x"></i>No time slots configured.</div>';
    $statusLabels = ['open' => 'Available', 'partial' => 'Has Bookings', 'full' => 'Fully Booked', 'closed' => 'Closed'];
    $html = '<div class="slots-grid">';
    foreach ($slots as $s) {
        $sc = htmlspecialchars($s['status']);
        $tRaw = htmlspecialchars($s['time']);
        $tLabel = htmlspecialchars($s['label']);
        $tEnd   = htmlspecialchars($s['end_label']);
        $badge  = $statusLabels[$s['status']] ?? $s['status'];
        $html  .= "<div class=\"slot-card {$sc}\"><div class=\"slot-time\">{$tLabel}</div><div class=\"slot-time-end\">{$tEnd}</div><div class=\"slot-badge\">{$badge}</div>";
        if (!empty($s['appts'])) {
            $html .= '<ul class="slot-appt-list">';
            foreach ($s['appts'] as $a) {
                $icon = $a['status'] === 'completed' ? '✓' : ($a['status'] === 'pending' ? '…' : '•');
                $html .= "<li>{$icon} " . htmlspecialchars($a['patient_name']) . "</li>";
            }
            $html .= '</ul>';
        }
        if ($s['status'] === 'open' || $s['status'] === 'partial') {
            $tAttr = htmlspecialchars($tLabel . ' – ' . $tEnd, ENT_QUOTES);
            $html .= "<button class=\"btn-book\" onclick=\"openBooking('{$tRaw}', '{$tAttr}')\"><i class=\"bi bi-plus-circle me-1\"></i>Book This Slot</button>";
        }
        $html .= '</div>';
    }
    $html .= '</div>';
    return $html;
}
?>
