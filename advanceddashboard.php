<?php
// =================================================================================
// SYSTEM TIMEZONE CONFIGURATION (PHILIPPINES / MANILA +8)
// =================================================================================
date_default_timezone_set('Asia/Manila');

try {
    // Force MySQL to use Manila timezone for this specific connection session
    // This ensures CURDATE() and other DB date functions align with +8 timezone
    $pdo->exec("SET time_zone = '+08:00'");
} catch (PDOException $e) {
    // Ignore if MySQL user lacks permissions, though normally it works.
}

// =================================================================================
// DASHBOARD ANALYTICS LOGIC
// =================================================================================

$whole_blocks = [];
$hourly_blocks = [];
$today_attendance = null;

$dashboard_filter = $_GET['filter'] ?? 'this_month';
$date_condition_trans = "";
$date_condition_treat = "";
$date_condition_appts = "";

if ($dashboard_filter == 'today') {
    $date_condition_trans = "DATE(transaction_date) = CURDATE()"; 
    $date_condition_treat = "DATE(visit_date) = CURDATE()"; 
    $date_condition_appts = "appointment_date = CURDATE()";
    $filter_label = "Today";
} elseif ($dashboard_filter == 'this_week') {
    $date_condition_trans = "YEARWEEK(transaction_date, 1) = YEARWEEK(CURDATE(), 1)";
    $date_condition_treat = "YEARWEEK(visit_date, 1) = YEARWEEK(CURDATE(), 1)";
    $date_condition_appts = "YEARWEEK(appointment_date, 1) = YEARWEEK(CURDATE(), 1)";
    $filter_label = "This Week";
} elseif ($dashboard_filter == 'this_year') {
    $date_condition_trans = "YEAR(transaction_date) = YEAR(CURDATE())";
    $date_condition_treat = "YEAR(visit_date) = YEAR(CURDATE())";
    $date_condition_appts = "YEAR(appointment_date) = YEAR(CURDATE())";
    $filter_label = "This Year";
} else { 
    $date_condition_trans = "YEAR(transaction_date) = YEAR(CURDATE()) AND MONTH(transaction_date) = MONTH(CURDATE())";
    $date_condition_treat = "YEAR(visit_date) = YEAR(CURDATE()) AND MONTH(visit_date) = MONTH(CURDATE())";
    $date_condition_appts = "YEAR(appointment_date) = YEAR(CURDATE()) AND MONTH(appointment_date) = MONTH(CURDATE())";
    $filter_label = "This Month";
}

try {
    $stmt_att = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND work_date = ?");
    $stmt_att->execute([$_SESSION['user_id'], date('Y-m-d')]);
    $today_attendance = $stmt_att->fetch(PDO::FETCH_ASSOC);
} catch(PDOException $e) {}

$stats = [
    'users' => $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn(),
    'dentists' => $pdo->query("SELECT COUNT(*) FROM users WHERE role='Dentist'")->fetchColumn(),
    'appts_today' => 0,
    'total_revenue' => 0
];

try {
    $stats['appts_today'] = $pdo->query("SELECT COUNT(*) FROM appointments WHERE DATE(appointment_date) = CURDATE() AND status != 'cancelled'")->fetchColumn();
} catch (PDOException $e) {}

$revenue_data = [];
$revenue_colors = [];

try {
    $pm_stmt = $pdo->query("SELECT name, color FROM payment_methods");
    while ($pm = $pm_stmt->fetch(PDO::FETCH_ASSOC)) {
        $revenue_data[$pm['name']] = 0;
        $revenue_colors[$pm['name']] = $pm['color'] ?? '#6c757d';
    }

    $stmt_rev = $pdo->query("SELECT payment_method, SUM(amount) as total FROM transactions WHERE type='income' AND $date_condition_trans GROUP BY payment_method");
    
    while ($row = $stmt_rev->fetch(PDO::FETCH_ASSOC)) {
        $method = $row['payment_method'] ?: 'Other';
        if (!isset($revenue_data[$method])) {
            $revenue_data[$method] = 0;
            $revenue_colors[$method] = '#6c757d'; 
        }
        $revenue_data[$method] += (float)$row['total'];
        $stats['total_revenue'] += (float)$row['total'];
    }
} catch (PDOException $e) {
    $revenue_data = ['Cash' => 0, 'GCash' => 0, 'Bank Transfer' => 0];
    $revenue_colors = ['Cash' => '#198754', 'GCash' => '#0d6efd', 'Bank Transfer' => '#6f42c1'];
}

$top_procedures = [];
try {
    $stmt_proc = $pdo->query("SELECT procedure_name as service, COUNT(*) as p_count FROM treatment_records WHERE $date_condition_treat GROUP BY procedure_name ORDER BY p_count DESC LIMIT 5");
    $top_procedures = $stmt_proc->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { }

$list_working = [];
$list_ended = [];
$list_inactive = [];

try {
    $today_date = date('Y-m-d');
    $sql_status = "
        SELECT u.id, u.fullname, u.role, u.shift_start, u.shift_end,
               a.time_in, a.time_out, a.is_half_day
        FROM users u
        LEFT JOIN attendance a ON u.id = a.user_id AND a.work_date = :today
        WHERE u.role != 'Superadmin' 
        ORDER BY u.fullname ASC
    ";
    
    $stmt_status = $pdo->prepare($sql_status);
    $stmt_status->execute(['today' => $today_date]);
    $emp_status_data = $stmt_status->fetchAll(PDO::FETCH_ASSOC);

    foreach ($emp_status_data as $emp) {
        if (!empty($emp['time_in']) && empty($emp['time_out'])) {
            $list_working[] = $emp;
        } elseif (!empty($emp['time_in']) && !empty($emp['time_out'])) {
            $list_ended[] = $emp;
        } else {
            $list_inactive[] = $emp;
        }
    }
} catch (PDOException $e) { /* ignore */ }

try {
    $stmt_whole = $pdo->query("SELECT db.*, u.fullname, u.username FROM dentist_blocks db JOIN users u ON db.dentist_id = u.id WHERE db.is_whole_day = 1 AND db.block_date >= CURDATE() ORDER BY db.block_date ASC");
    $whole_blocks = $stmt_whole->fetchAll(PDO::FETCH_ASSOC);

    $stmt_hourly = $pdo->query("SELECT db.*, u.fullname, u.username FROM dentist_blocks db JOIN users u ON db.dentist_id = u.id WHERE db.is_whole_day = 0 AND db.block_date >= CURDATE() ORDER BY db.block_date ASC, db.start_time ASC");
    $hourly_blocks = $stmt_hourly->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) { /* ignore */ }
?>

<!-- =================================================================================
  DASHBOARD HTML VIEW
================================================================================== -->

<style>
    /* Styles for the hidden chart feature */
    .sensitive-chart {
        transition: all 0.3s ease;
    }
    .chart-hidden {
        filter: blur(8px) !important;
        opacity: 0.6 !important;
        user-select: none !important;
        pointer-events: none !important;
    }
</style>

<!-- FILTER BAR & SETTINGS -->
<div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center mb-4 gap-2">
    <h5 class="fw-bold mb-0 text-secondary">Dashboard Data: <span class="text-primary"><?php echo $filter_label; ?></span></h5>
    
    <div class="d-flex align-items-center gap-2">
        <form method="GET" class="d-flex align-items-center" id="dashboardFilterForm">
            <input type="hidden" name="view" value="dashboard">
            <label class="me-2 fw-medium text-muted small whitespace-nowrap">Date Filter:</label>
            <select name="filter" class="form-select form-select-sm shadow-sm" onchange="showLoaderAndSubmit(this.form)" style="width: 150px; border-radius: 8px;">
                <option value="today" <?php echo $dashboard_filter == 'today' ? 'selected' : ''; ?>>Today</option>
                <option value="this_week" <?php echo $dashboard_filter == 'this_week' ? 'selected' : ''; ?>>This Week</option>
                <option value="this_month" <?php echo $dashboard_filter == 'this_month' ? 'selected' : ''; ?>>This Month</option>
                <option value="this_year" <?php echo $dashboard_filter == 'this_year' ? 'selected' : ''; ?>>This Year</option>
            </select>
        </form>

        <!-- EYE ICON BUTTON -->
        <button class="btn btn-sm btn-light border shadow-sm d-flex align-items-center justify-content-center" type="button" id="toggleRevenueBtn" title="Toggle Revenue Visibility" style="border-radius: 8px; height: 31px; width: 40px;">
            <i class="bi bi-eye-fill text-secondary fs-6" id="visibilityIcon"></i>
        </button>
    </div>
</div>

<!-- KEY METRICS CARDS -->
<div class="row g-3 g-md-4 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h6 class="text-muted text-uppercase small mb-1" style="font-size: 0.7rem;">Total Revenue</h6>
                    <!-- Added sensitive-money class and data-value for *** swap -->
                    <h4 class="mb-0 fw-bold text-success sensitive-money" data-value="₱<?php echo number_format($stats['total_revenue'], 2); ?>">₱<?php echo number_format($stats['total_revenue'], 2); ?></h4>
                </div>
                <div class="bg-success bg-opacity-10 p-2 p-md-3 rounded-circle text-success d-none d-sm-block">
                    <i class="bi bi-wallet2 fs-5 fs-md-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h6 class="text-muted text-uppercase small mb-1" style="font-size: 0.7rem;">Appts Today</h6>
                    <h4 class="mb-0 fw-bold text-primary"><?php echo $stats['appts_today'] ?? 0; ?></h4>
                </div>
                <div class="bg-primary bg-opacity-10 p-2 p-md-3 rounded-circle text-primary d-none d-sm-block">
                    <i class="bi bi-calendar-check fs-5 fs-md-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h6 class="text-muted text-uppercase small mb-1" style="font-size: 0.7rem;">Total Users</h6>
                    <h4 class="mb-0 fw-bold text-warning" style="color: #d39e00 !important;"><?php echo $stats['users'] ?? 0; ?></h4>
                </div>
                <div class="bg-warning bg-opacity-10 p-2 p-md-3 rounded-circle text-warning d-none d-sm-block" style="color: #d39e00 !important;">
                    <i class="bi bi-people fs-5 fs-md-4"></i>
                </div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm p-3 h-100">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h6 class="text-muted text-uppercase small mb-1" style="font-size: 0.7rem;">Active Dentists</h6>
                    <h4 class="mb-0 fw-bold text-info"><?php echo $stats['dentists'] ?? 0; ?></h4>
                </div>
                <div class="bg-info bg-opacity-10 p-2 p-md-3 rounded-circle text-info d-none d-sm-block">
                    <i class="bi bi-person-badge fs-5 fs-md-4"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- SUPERADMIN ATTENDANCE (NEW) -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <div class="card border-0 shadow-sm stat-card bg-primary text-white">
            <div class="card-body p-3 p-md-4 d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3">
                <div>
                    <h5 class="fw-bold mb-1"><i class="bi bi-person-workspace me-2"></i>My Attendance</h5>
                    <p class="mb-0 opacity-75 small">Track your own shifts and clinic presence.</p>
                </div>
                
                <div class="d-flex align-items-center gap-3 gap-md-4 w-100 w-md-auto">
                    <div class="text-end border-end pe-3 pe-md-4 border-light border-opacity-25 d-none d-sm-block">
                        <div class="fs-5 fs-md-4 fw-bold" id="liveClock"><?php echo date('h:i A'); ?></div>
                        <div class="small opacity-75" style="font-size: 0.75rem;"><?php echo date('l, F j, Y'); ?></div>
                    </div>
                    
                    <div class="flex-grow-1 flex-md-grow-0" style="min-width: 150px;">
                        <?php if (!$today_attendance): ?>
                            <form method="POST">
                                <input type="hidden" name="action" value="time_in">
                                <button type="submit" class="btn btn-light text-primary fw-bold w-100 rounded-pill shadow-sm py-2">
                                    <i class="bi bi-box-arrow-in-right me-2"></i> Time In Now
                                </button>
                            </form>
                        <?php elseif ($today_attendance['time_in'] && !$today_attendance['time_out']): ?>
                            <form method="POST">
                                <input type="hidden" name="action" value="time_out">
                                <button type="submit" class="btn btn-danger w-100 fw-bold rounded-pill shadow-sm py-2">
                                    <i class="bi bi-box-arrow-right me-2"></i> Time Out
                                </button>
                            </form>
                            <div class="text-center mt-2 small opacity-75" style="font-size:0.75rem;">
                                In since: <strong><?php echo date('h:i A', strtotime($today_attendance['time_in'])); ?></strong>
                            </div>
                        <?php else: ?>
                            <div class="bg-white bg-opacity-25 rounded-pill px-3 py-2 text-center w-100">
                                <i class="bi bi-check-circle-fill me-1"></i> Shift Completed
                                <div class="small mt-1" style="font-size:0.7rem;">
                                    <?php echo date('h:i A', strtotime($today_attendance['time_in'])) . ' - ' . date('h:i A', strtotime($today_attendance['time_out'])); ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MAXIMIZED CHARTS ROW (NEW) -->
<div class="row g-4 mb-4">
    <!-- Revenue by Payment Method -->
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 py-3">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-cash-stack me-2 text-success"></i>Revenue by Payment Method</h6>
            </div>
            
            <div class="card-body">
                <?php if(empty($revenue_data) || array_sum($revenue_data) == 0): ?>
                    <div class="text-center text-muted py-5 mt-4">
                        <i class="bi bi-pie-chart text-muted opacity-25 display-4 mb-3 d-block"></i>
                        No revenue data recorded for this period.
                    </div>
                <?php else: ?>
                    <!-- Added sensitive-chart class here to blur the pie chart specifically -->
                    <div class="chart-container sensitive-chart">
                        <canvas id="revenueChart"></canvas>
                    </div>
                    <div class="mt-3">
                        <?php foreach($revenue_data as $method => $amount): ?>
                            <div class="d-flex justify-content-between align-items-center border-bottom pb-2 mb-2">
                                <span><span class="status-dot" style="background-color: <?php echo $revenue_colors[$method] ?? '#6c757d'; ?>;"></span><?php echo htmlspecialchars($method); ?></span>
                                <!-- Added sensitive-money class and data-value for *** swap -->
                                <span class="fw-bold sensitive-money" data-value="₱<?php echo number_format($amount, 2); ?>">₱<?php echo number_format($amount, 2); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Top Procedures -->
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-transparent border-0 py-3">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-bar-chart-steps me-2 text-primary"></i>Top Procedures Performed</h6>
            </div>
            <div class="card-body">
                <?php if(empty($top_procedures)): ?>
                    <div class="text-center text-muted py-5 mt-4">
                        <i class="bi bi-bar-chart text-muted opacity-25 display-4 mb-3 d-block"></i>
                        No procedures recorded for this period.
                    </div>
                <?php else: ?>
                    <div class="chart-container">
                        <canvas id="proceduresChart"></canvas>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- STAFF ATTENDANCE MONITOR -->
<div class="row g-4 mb-4">
    <div class="col-12">
        <h5 class="fw-bold mb-0 text-secondary">Real-time Staff Attendance Monitor (<?php echo date('F j, Y'); ?>)</h5>
    </div>

    <!-- 1. WORKING NOW -->
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-success bg-opacity-10 border-0 py-3">
                <div class="d-flex align-items-center text-success">
                    <span class="status-dot bg-success"></span>
                    <h6 class="mb-0 fw-bold">Working Now</h6>
                    <span class="badge bg-success ms-auto"><?php echo count($list_working); ?></span>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if(empty($list_working)): ?>
                    <div class="p-4 text-center text-muted small">No active staff currently.</div>
                <?php else: ?>
                    <ul class="list-group list-group-flush" style="max-height: 300px; overflow-y: auto;">
                        <?php foreach($list_working as $emp): 
                            $emp_pic = '';
                            $emp_files = glob("images/profile/{$emp['id']}.*");
                            if (!empty($emp_files)) $emp_pic = $emp_files[0] . '?v=' . time();
                        ?>
                            <li class="list-group-item d-flex align-items-center">
                                <div class="user-avatar bg-success text-white small me-3" style="width:32px;height:32px;font-size:0.8rem;">
                                    <?php if($emp_pic): ?>
                                        <img src="<?php echo htmlspecialchars($emp_pic); ?>" alt="User">
                                    <?php else: ?>
                                        <?php echo strtoupper(substr($emp['fullname'], 0, 1)); ?>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <div class="fw-bold text-dark small"><?php echo htmlspecialchars($emp['fullname']); ?></div>
                                    <div class="text-muted" style="font-size:0.75rem;">
                                        In: <?php echo date('h:i A', strtotime($emp['time_in'])); ?>
                                    </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- 2. END OF SHIFT -->
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-secondary bg-opacity-10 border-0 py-3">
                <div class="d-flex align-items-center text-secondary">
                    <span class="status-dot bg-secondary"></span>
                    <h6 class="mb-0 fw-bold">End of Shift</h6>
                    <span class="badge bg-secondary ms-auto"><?php echo count($list_ended); ?></span>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if(empty($list_ended)): ?>
                    <div class="p-4 text-center text-muted small">No staff have finished shift yet.</div>
                <?php else: ?>
                    <ul class="list-group list-group-flush" style="max-height: 300px; overflow-y: auto;">
                        <?php foreach($list_ended as $emp): 
                            $emp_pic = '';
                            $emp_files = glob("images/profile/{$emp['id']}.*");
                            if (!empty($emp_files)) $emp_pic = $emp_files[0] . '?v=' . time();
                        ?>
                            <li class="list-group-item d-flex align-items-center">
                                <div class="user-avatar bg-secondary text-white small me-3" style="width:32px;height:32px;font-size:0.8rem;">
                                    <?php if($emp_pic): ?>
                                        <img src="<?php echo htmlspecialchars($emp_pic); ?>" alt="User">
                                    <?php else: ?>
                                        <?php echo strtoupper(substr($emp['fullname'], 0, 1)); ?>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <div class="fw-bold text-dark small"><?php echo htmlspecialchars($emp['fullname']); ?></div>
                                    <div class="text-muted" style="font-size:0.75rem;">
                                        Out: <?php echo date('h:i A', strtotime($emp['time_out'])); ?>
                                    </div>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- 3. NOT ACTIVE -->
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-danger bg-opacity-10 border-0 py-3">
                <div class="d-flex align-items-center text-danger">
                    <span class="status-dot bg-danger"></span>
                    <h6 class="mb-0 fw-bold">Not Yet Active</h6>
                    <span class="badge bg-danger ms-auto"><?php echo count($list_inactive); ?></span>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if(empty($list_inactive)): ?>
                    <div class="p-4 text-center text-muted small">Everyone is accounted for!</div>
                <?php else: ?>
                    <div style="max-height: 300px; overflow-y: auto;">
                        <ul class="list-group list-group-flush">
                            <?php foreach($list_inactive as $emp): 
                                $emp_pic = '';
                                $emp_files = glob("images/profile/{$emp['id']}.*");
                                if (!empty($emp_files)) $emp_pic = $emp_files[0] . '?v=' . time();
                            ?>
                                <li class="list-group-item d-flex align-items-center">
                                    <div class="user-avatar bg-light text-muted border small me-3" style="width:32px;height:32px;font-size:0.8rem;">
                                        <?php if($emp_pic): ?>
                                            <img src="<?php echo htmlspecialchars($emp_pic); ?>" alt="User">
                                        <?php else: ?>
                                            <?php echo strtoupper(substr($emp['fullname'], 0, 1)); ?>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <div class="fw-bold text-dark small"><?php echo htmlspecialchars($emp['fullname']); ?></div>
                                        <div class="text-muted" style="font-size:0.75rem;">
                                            <?php 
                                                if ($emp['shift_start'] && $emp['shift_end']) {
                                                    echo 'Shift: ' . date('h:i A', strtotime($emp['shift_start'])) . ' - ' . date('h:i A', strtotime($emp['shift_end']));
                                                } else {
                                                    echo htmlspecialchars($emp['role']); 
                                                }
                                            ?>
                                        </div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- DENTIST BLOCKS MONITOR -->
<div class="row g-4 mt-1">
    <div class="col-12">
        <h5 class="fw-bold mb-0 text-secondary">Dentist Schedule Blocks (Upcoming)</h5>
    </div>
    
    <!-- Left: Whole Day Blocks -->
    <div class="col-md-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-danger bg-opacity-10 border-0 py-3">
                <div class="d-flex align-items-center text-danger">
                    <i class="bi bi-calendar-x fs-5 me-2"></i>
                    <h6 class="mb-0 fw-bold">Whole Day Blocks</h6>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($whole_blocks)): ?>
                    <div class="p-4 text-center text-muted small">No upcoming whole day blocks.</div>
                <?php else: ?>
                    <ul class="list-group list-group-flush" style="max-height: 300px; overflow-y: auto;">
                        <?php foreach ($whole_blocks as $blk): 
                            $dName = !empty(trim($blk['fullname'])) ? trim($blk['fullname']) : trim($blk['username']);
                        ?>
                            <li class="list-group-item">
                                <div class="fw-bold text-dark"><i class="bi bi-person-badge me-2"></i>Dr. <?php echo htmlspecialchars($dName); ?></div>
                                <div class="d-flex flex-column ms-4 ps-2 border-start mt-1">
                                    <span class="text-muted small">
                                        <i class="bi bi-calendar-event me-1"></i> <?php echo date('F j, Y', strtotime($blk['block_date'])); ?>
                                    </span>
                                    <span class="text-danger small fw-medium mt-1">
                                        <i class="bi bi-info-circle me-1"></i> Reason: <?php echo htmlspecialchars($blk['reason']); ?>
                                    </span>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Right: Hourly Blocks -->
    <div class="col-md-6">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-warning bg-opacity-10 border-0 py-3">
                <div class="d-flex align-items-center text-warning" style="color: #d39e00 !important;">
                    <i class="bi bi-clock-history fs-5 me-2"></i>
                    <h6 class="mb-0 fw-bold text-dark">Specific Hours Blocks</h6>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($hourly_blocks)): ?>
                    <div class="p-4 text-center text-muted small">No upcoming hourly blocks.</div>
                <?php else: ?>
                    <ul class="list-group list-group-flush" style="max-height: 300px; overflow-y: auto;">
                        <?php foreach ($hourly_blocks as $blk): 
                            $dName = !empty(trim($blk['fullname'])) ? trim($blk['fullname']) : trim($blk['username']);
                        ?>
                            <li class="list-group-item">
                                <div class="fw-bold text-dark"><i class="bi bi-person-badge me-2"></i>Dr. <?php echo htmlspecialchars($dName); ?></div>
                                <div class="d-flex flex-column ms-4 ps-2 border-start mt-1">
                                    <span class="text-muted small">
                                        <i class="bi bi-calendar-event me-1"></i> <?php echo date('F j, Y', strtotime($blk['block_date'])); ?> 
                                        <span class="ms-2 fw-bold text-secondary">
                                            <i class="bi bi-clock me-1"></i> <?php echo date('h:i A', strtotime($blk['start_time'])) . ' - ' . date('h:i A', strtotime($blk['end_time'])); ?>
                                        </span>
                                    </span>
                                    <span class="text-danger small fw-medium mt-1">
                                        <i class="bi bi-info-circle me-1"></i> Reason: <?php echo htmlspecialchars($blk['reason']); ?>
                                    </span>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- =================================================================================
  DASHBOARD JAVASCRIPT LOGIC
================================================================================== -->
<script>
    // Live Clock 
    setInterval(() => {
        const now = new Date();
        const timeString = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        const clockEl = document.getElementById('liveClock');
        if(clockEl) clockEl.innerText = timeString;
    }, 1000);

    document.addEventListener("DOMContentLoaded", function() {
        
        // --- EYE ICON VISIBILITY TOGGLE LOGIC ---
        const toggleRevenueBtn = document.getElementById('toggleRevenueBtn');
        const visibilityIcon = document.getElementById('visibilityIcon');
        const moneyElements = document.querySelectorAll('.sensitive-money');
        const chartElements = document.querySelectorAll('.sensitive-chart');

        // Load preference from localStorage
        let isRevenueHidden = localStorage.getItem('hideDashboardRevenue') === 'true';

        // Function to apply visibility
        function applyRevenueVisibility(hidden) {
            if (hidden) {
                visibilityIcon.classList.remove('bi-eye-fill');
                visibilityIcon.classList.add('bi-eye-slash-fill');
                moneyElements.forEach(el => el.innerText = '***');
                chartElements.forEach(el => el.classList.add('chart-hidden'));
            } else {
                visibilityIcon.classList.remove('bi-eye-slash-fill');
                visibilityIcon.classList.add('bi-eye-fill');
                moneyElements.forEach(el => el.innerText = el.getAttribute('data-value'));
                chartElements.forEach(el => el.classList.remove('chart-hidden'));
            }
        }

        // Apply initial state
        applyRevenueVisibility(isRevenueHidden);

        // Listen for clicks on the Eye Button
        toggleRevenueBtn.addEventListener('click', function(e) {
            e.preventDefault();
            isRevenueHidden = !isRevenueHidden;
            localStorage.setItem('hideDashboardRevenue', isRevenueHidden);
            applyRevenueVisibility(isRevenueHidden);
        });


        // --- CHART GENERATION LOGIC ---
        // 1. Dynamic Revenue Doughnut Chart
        const revCtx = document.getElementById('revenueChart');
        if (revCtx) {
            const revLabels = <?php echo json_encode(array_keys($revenue_data)); ?>;
            const revData = <?php echo json_encode(array_values($revenue_data)); ?>;
            const revColors = <?php echo json_encode(array_values($revenue_colors)); ?>;
            
            new Chart(revCtx.getContext('2d'), {
                type: 'doughnut',
                data: {
                    labels: revLabels,
                    datasets: [{
                        data: revData,
                        backgroundColor: revColors,
                        borderWidth: 0,
                        hoverOffset: 4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '70%',
                    plugins: {
                        legend: {
                            position: 'right',
                            labels: { boxWidth: 12, font: { family: "'Inter', sans-serif" } }
                        },
                        tooltip: {
                            callbacks: {
                                label: function(context) {
                                    let label = context.label || '';
                                    if (label) { label += ': '; }
                                    if (context.parsed !== null) {
                                        label += new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' }).format(context.parsed);
                                    }
                                    return label;
                                }
                            }
                        }
                    }
                }
            });
        }

        // 2. Top Procedures Horizontal Bar Chart
        const procCtx = document.getElementById('proceduresChart');
        if (procCtx) {
            const topProceduresRaw = <?php echo json_encode($top_procedures); ?>;
            
            const procLabels = topProceduresRaw.map(p => p.service);
            const procCounts = topProceduresRaw.map(p => p.p_count);

            new Chart(procCtx.getContext('2d'), {
                type: 'bar',
                data: {
                    labels: procLabels,
                    datasets: [{
                        label: 'Times Performed',
                        data: procCounts,
                        backgroundColor: '#0d6efd',
                        borderRadius: 4,
                        barPercentage: 0.6
                    }]
                },
                options: {
                    indexAxis: 'y', // Makes it horizontal
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            callbacks: {
                                label: function(context) { return context.raw + ' procedures'; }
                            }
                        }
                    },
                    scales: {
                        x: { beginAtZero: true, grid: { color: 'rgba(0,0,0,0.05)' } },
                        y: { grid: { display: false } }
                    }
                }
            });
        }
    });
</script>