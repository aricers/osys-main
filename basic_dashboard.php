<?php
// FETCH ATTENDANCE DATA (For Basic Dashboard)
$today_attendance = null;
$recent_attendance = [];
$stats = ['appts_today' => 0];
$locations_json = '[]';

try {
    // 1. Get Today's Status
    $stmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? AND work_date = ?");
    $stmt->execute([$_SESSION['user_id'], $today_date]);
    $today_attendance = $stmt->fetch(PDO::FETCH_ASSOC);

    // 2. Get Recent History (Last 5 records)
    $stmt = $pdo->prepare("SELECT * FROM attendance WHERE user_id = ? ORDER BY work_date DESC LIMIT 5");
    $stmt->execute([$_SESSION['user_id']]);
    $recent_attendance = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // 3. Stats
    $todayStart = date('Y-m-d 00:00:00');
    $todayEnd = date('Y-m-d 23:59:59');
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE appointment_date BETWEEN ? AND ? AND status != 'cancelled'");
    $stmt->execute([$todayStart, $todayEnd]);
    $stats['appts_today'] = $stmt->fetchColumn();
    
    // 4. Fetch Allowed Locations for Geo-Fencing
    $stmt_loc = $pdo->query("SELECT company_locations FROM company_settings LIMIT 1");
    $loc_res = $stmt_loc->fetchColumn();
    if (!empty($loc_res)) {
        $locations_json = $loc_res;
    }
} catch(PDOException $e) {
    // Silent fail if tables aren't setup properly yet
}
?>

<div class="row g-4">
    <div class="col-12">
        <div class="card border-0 shadow-sm bg-primary text-white p-3 stat-card">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h4 class="mb-1">Welcome back, <?php echo htmlspecialchars($user['fullname'] ?? $_SESSION['fullname'] ?? 'User'); ?></h4>
                    <p class="mb-0 opacity-75 small">
                        <i class="bi bi-clock me-1"></i> Shift: 
                        <?php 
                            echo (!empty($user['shift_start']) && !empty($user['shift_end'])) 
                                ? date('h:i A', strtotime($user['shift_start'])) . ' - ' . date('h:i A', strtotime($user['shift_end'])) 
                                : 'Not Assigned'; 
                        ?>
                        <span class="mx-2">|</span> 
                        Daily Rate: ₱<?php echo number_format($user['daily_rate'] ?? 0, 2); ?>
                    </p>
                </div>
                <div class="user-avatar ms-3" style="width: 60px; height: 60px; font-size: 1.5rem; border: 2px solid rgba(255,255,255,0.5);">
                    <?php if(!empty($profile_pic_path)): ?>
                        <img src="<?php echo htmlspecialchars($profile_pic_path); ?>" alt="Profile">
                    <?php else: ?>
                        <i class="bi bi-person-badge"></i>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- 1. ATTENDANCE WIDGET -->
    <div class="col-md-5 col-lg-4">
        <div class="card h-100 border-0 shadow-sm stat-card">
            <div class="card-body p-4 text-center">
                <h6 class="text-uppercase text-muted small fw-bold mb-3">Daily Attendance</h6>
                
                <div class="display-6 fw-bold mb-1" id="liveClock"><?php echo date('h:i A'); ?></div>
                <div class="text-muted small mb-1"><?php echo date('l, F j, Y'); ?></div>
                
                <!-- LIVE GEO-FENCING STATUS -->
                <div id="geoStatus" class="small mb-4 py-1 px-2 rounded" style="font-size: 0.85rem; background-color: #f8f9fa;">
                    <span class="text-primary"><span class="spinner-border spinner-border-sm me-1" role="status"></span>Initializing GPS...</span>
                </div>

                <?php if (!$today_attendance): ?>
                    <!-- NOT CLOCKED IN YET -->
                    <div class="status-indicator mb-3">
                        <span class="badge bg-secondary bg-opacity-10 text-secondary px-3 py-2 rounded-pill">Status: Not Started</span>
                    </div>
                    <button type="button" id="btnTimeIn" class="btn btn-primary btn-lg w-100 rounded-pill shadow-sm" data-bs-toggle="modal" data-bs-target="#timeInModal" disabled>
                        <i class="bi bi-box-arrow-in-right me-2"></i> Time In
                    </button>

                <?php elseif ($today_attendance['time_in'] && !$today_attendance['time_out']): ?>
                    <!-- CLOCKED IN, WORKING -->
                    <div class="status-indicator mb-3">
                        <span class="badge bg-success bg-opacity-10 text-success px-3 py-2 rounded-pill">
                            <span class="spinner-grow spinner-grow-sm me-1" role="status" aria-hidden="true"></span>
                            Working since <?php echo date('h:i A', strtotime($today_attendance['time_in'])); ?>
                        </span>
                    </div>
                    <button type="button" id="btnTimeOut" class="btn btn-outline-danger btn-lg w-100 rounded-pill" data-bs-toggle="modal" data-bs-target="#timeOutModal" disabled>
                        <i class="bi bi-box-arrow-right me-2"></i> Time Out
                    </button>

                <?php else: ?>
                    <!-- COMPLETED -->
                    <div class="status-indicator mb-3">
                        <span class="badge bg-primary bg-opacity-10 text-primary px-3 py-2 rounded-pill">Status: Completed</span>
                    </div>
                    <div class="p-3 bg-light rounded border">
                        <div class="d-flex justify-content-between small mb-1">
                            <span class="text-muted">In:</span>
                            <strong><?php echo date('h:i A', strtotime($today_attendance['time_in'])); ?></strong>
                        </div>
                        <div class="d-flex justify-content-between small">
                            <span class="text-muted">Out:</span>
                            <strong><?php echo date('h:i A', strtotime($today_attendance['time_out'])); ?></strong>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- 2. APPOINTMENTS WIDGET -->
    <?php if(isset($permissions) && (in_array('schedule', $permissions) || in_array('dentist_schedule', $permissions))): ?>
    <div class="col-md-7 col-lg-8">
        <div class="row g-4 h-100">
            <div class="col-md-6">
                <div class="card p-4 border-0 shadow-sm h-100 stat-card">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="text-muted m-0 small fw-bold text-uppercase">Appointments Today</h6>
                        <div class="bg-primary bg-opacity-10 text-primary rounded p-2"><i class="bi bi-calendar-check"></i></div>
                    </div>
                    <h2 class="fw-bold m-0 display-6"><?php echo $stats['appts_today']; ?></h2>
                    
                    <?php if(in_array('schedule', $permissions)): ?>
                        <a href="?view=schedule" class="btn btn-sm btn-link px-0 mt-2 text-decoration-none">View Schedule &rarr;</a>
                    <?php elseif(in_array('dentist_schedule', $permissions)): ?>
                        <a href="?view=dentist_schedule" class="btn btn-sm btn-link px-0 mt-2 text-decoration-none">View My Schedule &rarr;</a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-6">
                 <div class="card border-0 shadow-sm h-100 stat-card">
                    <div class="card-header bg-white border-0 py-3">
                        <h6 class="mb-0 small fw-bold text-uppercase text-muted">Attendance History (Last 5 Days)</h6>
                    </div>
                    <div class="card-body p-0">
                        <div class="table-responsive">
                            <table class="table table-hover mb-0 align-middle text-center small">
                                <thead class="table-light">
                                    <tr>
                                        <th>Date</th>
                                        <th>In</th>
                                        <th>Out</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($recent_attendance)): ?>
                                        <tr><td colspan="3" class="text-muted py-3">No recent records</td></tr>
                                    <?php else: ?>
                                        <?php foreach($recent_attendance as $rec): ?>
                                        <tr>
                                            <td><?php echo date('M j', strtotime($rec['work_date'])); ?></td>
                                            <td class="text-success"><?php echo date('h:i A', strtotime($rec['time_in'])); ?></td>
                                            <td class="text-danger">
                                                <?php echo $rec['time_out'] ? date('h:i A', strtotime($rec['time_out'])) : '-'; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                 </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
// --- LIVE GEO-FENCING VALIDATOR LOGIC ---
(function() {
    function initGeoCheck() {
        const statusEl = document.getElementById('geoStatus');
        const timeInBtn = document.getElementById('btnTimeIn');
        const timeOutBtn = document.getElementById('btnTimeOut');
        
        // Abort if buttons/status are not present on screen (e.g. attendance completed)
        if (!statusEl || (!timeInBtn && !timeOutBtn)) return;

        // Parse DB locations
        const locations = <?php echo empty($locations_json) ? '[]' : $locations_json; ?>;

        // If settings are blank, allow bypass
        if (!locations || locations.length === 0) {
            statusEl.innerHTML = '<span class="text-muted fw-bold"><i class="bi bi-unlock-fill me-1"></i> Geo-Location Disabled by Admin</span>';
            if (timeInBtn) timeInBtn.disabled = false;
            if (timeOutBtn) timeOutBtn.disabled = false;
            return;
        }

        // Haversine formula logic to get distance in meters
        function getDistance(lat1, lon1, lat2, lon2) {
            const R = 6371e3; // Earth radius in meters
            const φ1 = lat1 * Math.PI/180; 
            const φ2 = lat2 * Math.PI/180;
            const Δφ = (lat2-lat1) * Math.PI/180;
            const Δλ = (lon2-lon1) * Math.PI/180;
            const a = Math.sin(Δφ/2) * Math.sin(Δφ/2) + Math.cos(φ1) * Math.cos(φ2) * Math.sin(Δλ/2) * Math.sin(Δλ/2);
            const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1-a));
            return R * c; 
        }

        // Attempt GPS tracking
        if (navigator.geolocation) {
            statusEl.innerHTML = '<span class="text-primary"><span class="spinner-border spinner-border-sm me-2" role="status"></span>Scanning GPS Location...</span>';
            
            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const userLat = position.coords.latitude;
                    const userLng = position.coords.longitude;
                    
                    let isWithin = false;
                    let minDistance = Infinity;

                    // Check all clinic locations saved in the database
                    locations.forEach(loc => {
                        if (!loc.lat || !loc.lng) return;
                        const dist = getDistance(userLat, userLng, parseFloat(loc.lat), parseFloat(loc.lng));
                        if (dist < minDistance) minDistance = dist;
                        if (dist <= parseFloat(loc.radius || 100)) {
                            isWithin = true;
                        }
                    });

                    if (isWithin) {
                        statusEl.innerHTML = '<span class="text-success fw-bold"><i class="bi bi-geo-alt-fill me-1"></i> Within Clinic Radius</span>';
                        if (timeInBtn) timeInBtn.disabled = false;
                        if (timeOutBtn) timeOutBtn.disabled = false;
                    } else {
                        const distFormatted = Math.round(minDistance);
                        statusEl.innerHTML = `<span class="text-danger fw-bold"><i class="bi bi-exclamation-triangle-fill me-1"></i> Out of range (${distFormatted}m away)</span>`;
                        if (timeInBtn) timeInBtn.innerHTML = '<i class="bi bi-lock me-2"></i> Too far to Time In';
                        if (timeOutBtn) timeOutBtn.innerHTML = '<i class="bi bi-lock me-2"></i> Too far to Time Out';
                    }
                },
                (error) => {
                    // Enhanced Error Handling for Mobile Devices
                    let errMsg = "GPS Access Denied";
                    let instruction = "Please allow location tracking in your browser.";

                    if(error.code === 1) { // PERMISSION_DENIED
                        errMsg = "Location Permission Denied";
                        instruction = "Your device or browser blocked GPS access. Please go to your settings, allow Location for this site, and tap Retry.";
                    } else if(error.code === 2) { // POSITION_UNAVAILABLE
                        errMsg = "Location Signal Unavailable";
                        instruction = "We couldn't reach the GPS satellites. Please ensure your device's location services are turned on.";
                    } else if(error.code === 3) { // TIMEOUT
                        errMsg = "GPS Timeout";
                        instruction = "It took too long to find your location. Please try again.";
                    }

                    // Replace the standard status box with an actionable, highly-visible alert box
                    statusEl.innerHTML = `
                        <div class="bg-danger bg-opacity-10 border border-danger border-opacity-25 rounded p-3 text-start mt-2 mb-3 shadow-sm">
                            <div class="text-danger fw-bold mb-1"><i class="bi bi-exclamation-octagon-fill me-1"></i> ${errMsg}</div>
                            <div class="text-dark small mb-3" style="line-height: 1.3;">${instruction}</div>
                            <button type="button" class="btn btn-sm btn-danger w-100 rounded-pill fw-medium shadow-sm" onclick="window.location.reload()">
                                <i class="bi bi-arrow-clockwise me-1"></i> Retry GPS Scan
                            </button>
                        </div>
                    `;
                    
                    // Keep buttons disabled
                    if (timeInBtn) timeInBtn.innerHTML = '<i class="bi bi-lock me-2"></i> GPS Required';
                    if (timeOutBtn) timeOutBtn.innerHTML = '<i class="bi bi-lock me-2"></i> GPS Required';
                },
                { enableHighAccuracy: true, maximumAge: 0, timeout: 10000 }
            );
        } else {
            statusEl.innerHTML = `
                <div class="bg-danger bg-opacity-10 border border-danger border-opacity-25 rounded p-2 text-start mt-2 mb-3 shadow-sm">
                    <div class="text-danger fw-bold small"><i class="bi bi-x-circle-fill me-1"></i> Browser Unsupported</div>
                    <div class="text-dark mt-1" style="font-size: 0.75rem; line-height: 1.2;">Your browser does not support GPS location tracking.</div>
                </div>
            `;
        }
    }

    // Run on mount
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initGeoCheck);
    } else {
        initGeoCheck();
    }
})();
</script>