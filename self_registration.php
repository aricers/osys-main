<?php
/**
 * STANDALONE PATIENT SELF-REGISTRATION FORM
 * Minimal form for patients to fill out Info, History, and Consent.
 * NO TOKEN REQUIRED - Best for Clinic Tablet/Kiosk use.
 */

function getSelfRegDriveService($pdo) {
    $stmt = $pdo->query("SELECT google_client_id, google_client_secret, google_refresh_token FROM company_settings LIMIT 1");
    $keys = $stmt->fetch();
    if (!$keys || empty($keys['google_client_id']) || empty($keys['google_refresh_token'])) {
        throw new Exception("Google Drive not configured.");
    }
    require_once __DIR__ . '/vendor/autoload.php';
    $client = new \Google_Client();
    $client->setClientId($keys['google_client_id']);
    $client->setClientSecret($keys['google_client_secret']);
    $client->refreshToken($keys['google_refresh_token']);
    $client->addScope(\Google_Service_Drive::DRIVE);
    return new \Google_Service_Drive($client);
}

// 1. DETECT API CALLS
$raw_input = file_get_contents('php://input');
$json_input = json_decode($raw_input, true);
$is_api_call = isset($_REQUEST['action']) || (is_array($json_input) && isset($json_input['action']));

// 2. Load Environment Variables & App Secret
$db_host = 'localhost';
$db_name = 'db_dental'; 
$db_user = 'root';      
$db_pass = ''; 

// Locate .env file
$env_path = '';
if (file_exists('.env')) {
    $env_path = '.env';
} elseif (file_exists(__DIR__ . '/.env')) {
    $env_path = __DIR__ . '/.env';
}

if ($env_path) {
    $lines = file($env_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue; 
        if (strpos($line, '=') !== false) {
            list($name, $value) = explode('=', $line, 2);
            $name = trim($name);
            $value = trim(trim($value), "\"'"); 

            if ($name == 'DB_HOST') $db_host = $value;
            if ($name == 'DB_USER') $db_user = $value;
            if ($name == 'DB_PASS') $db_pass = $value;
            if ($name == 'DB_NAME') $db_name = $value;
        }
    }
}

// 3. Database Connection
if (!isset($pdo)) {
    try {
        $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8", $db_user, $db_pass);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

        // Auto-alter database just in case this runs first
        try { $pdo->exec("ALTER TABLE patients ADD COLUMN middle_name VARCHAR(50) NULL AFTER first_name"); } catch (PDOException $e) {}
        try { $pdo->exec("ALTER TABLE patients ADD COLUMN gender VARCHAR(20) NULL AFTER last_name"); } catch (PDOException $e) {}
        try { $pdo->exec("ALTER TABLE patients ADD COLUMN guardian_name VARCHAR(255) NULL AFTER signature"); } catch (PDOException $e) {}
        try { $pdo->exec("ALTER TABLE patients ADD COLUMN consent_date DATE NULL AFTER guardian_name"); } catch (PDOException $e) {}

    } catch (PDOException $e) {
        if ($is_api_call) {
            header('Content-Type: application/json');
            echo json_encode(['error' => "Database Connection Failed."]);
            exit;
        } else {
            die("<div style='text-align:center; padding: 50px; font-family:sans-serif;'><h2>Service Unavailable</h2><p>Could not connect to the database.</p></div>");
        }
    }
}

// 4. API HANDLER (For Form Submission)
if ($is_api_call) {
    error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING & ~E_DEPRECATED);
    ini_set('display_errors', 0);
    header('Content-Type: application/json');
    
    $input = $json_input;
    $action = $_REQUEST['action'] ?? $input['action'] ?? '';

    try {
        if ($action === 'public_save_patient') {
            $pdo->beginTransaction();
            $p = $input['patient'];
            $h = $input['history']; // History payload
            $sigFilename = null;

            // Handle Signature — upload to Google Drive only (no local file)
            $sigFilename = null;
            $sigDriveId  = null;
            if (!empty($input['signature'])) {
                $sigData = $input['signature'];
                if (strpos($sigData, 'data:image/png;base64,') === 0) {
                    $sigData    = str_replace('data:image/png;base64,', '', $sigData);
                    $sigData    = str_replace(' ', '+', $sigData);
                    $imgContent = base64_decode($sigData);
                    $sigName    = 'sig_' . uniqid() . '.png';

                    try {
                        $driveService = getSelfRegDriveService($pdo);

                        // Get Drive folder from settings
                        $folderStmt = $pdo->query("SELECT google_folder_id FROM company_settings LIMIT 1");
                        $folderRow  = $folderStmt->fetch();
                        $folderId   = $folderRow['google_folder_id'] ?? null;

                        // Upload to Drive
                        $fileMeta = new \Google_Service_Drive_DriveFile([
                            'name'    => $sigName,
                            'parents' => $folderId ? [$folderId] : [],
                        ]);
                        $driveFile = $driveService->files->create($fileMeta, [
                            'data'       => $imgContent,
                            'mimeType'   => 'image/png',
                            'uploadType' => 'multipart',
                            'fields'     => 'id',
                        ]);
                        $sigDriveId = $driveFile->getId();

                        // Make the file publicly viewable so it can be embedded
                        $permission = new \Google_Service_Drive_Permission([
                            'type' => 'anyone',
                            'role' => 'reader',
                        ]);
                        $driveService->permissions->create($sigDriveId, $permission);

                    } catch (\Throwable $e) {
                        // Drive not configured — fall back to local save
                        $sigDir = __DIR__ . '/modules/signatures';
                        if (!is_dir($sigDir)) mkdir($sigDir, 0777, true);
                        file_put_contents($sigDir . '/' . $sigName, $imgContent);
                        $sigFilename = $sigName;
                    }
                }
            }

            // Insert Patient (Fully aligned with main system)
            $stmt = $pdo->prepare("INSERT INTO patients (first_name, middle_name, last_name, gender, dob, age, address, mobile_no, guardian_name, guardian_contact, consent_date, occupation, religion, nickname, email, referrer, prev_dentist, signature, signature_drive_id, consent_signed_at, last_visit) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([
                $p['first_name'], $p['middle_name'], $p['last_name'], $p['gender'], $p['dob'], $p['age'], $p['address'], $p['mobile'],
                $p['guardian_name'], $p['guardian_contact'], $p['consent_date'], $p['occupation'], $p['religion'], $p['nickname'], $p['email'], $p['referrer'], $p['prev_dentist'],
                $sigFilename, $sigDriveId, ($sigFilename || $sigDriveId) ? date('Y-m-d H:i:s') : null
            ]);
            $id = $pdo->lastInsertId();

            // Insert Medical History (Fully aligned with main system)
            $sqlHist = "INSERT INTO medical_history (
                patient_id, 
                q_good_health, q_under_treatment, q_treatment_details, q_serious_illness, q_serious_illness_details,
                q_taking_meds, q_meds_details, q_allergies, q_allergies_details, q_smoker, q_alcohol_drugs, q_bleeding_problems,
                has_hbp, has_low_bp, has_heart_condition, has_diabetes, has_asthma, 
                has_hepatitis, has_kidney_disease, has_stroke, has_thyroid, has_anemia,
                has_epilepsy, has_tb, has_cancer, has_arthritis, has_hiv_std, 
                has_specific_allergies, other_conditions
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            
            $stmtHist = $pdo->prepare($sqlHist);
            $stmtHist->execute([
                $id,
                $h['q_good_health']?1:0, $h['q_under_treatment']?1:0, $h['q_treatment_details'], $h['q_serious_illness']?1:0, $h['q_serious_illness_details'],
                $h['q_taking_meds']?1:0, $h['q_meds_details'], $h['q_allergies']?1:0, $h['q_allergies_details'], $h['q_smoker']?1:0, $h['q_alcohol_drugs']?1:0, $h['q_bleeding_problems']?1:0,
                $h['has_hbp']?1:0, $h['has_low_bp']?1:0, $h['has_heart_condition']?1:0, $h['has_diabetes']?1:0, $h['has_asthma']?1:0,
                $h['has_hepatitis']?1:0, $h['has_kidney_disease']?1:0, $h['has_stroke']?1:0, $h['has_thyroid']?1:0, $h['has_anemia']?1:0,
                $h['has_epilepsy']?1:0, $h['has_tb']?1:0, $h['has_cancer']?1:0, $h['has_arthritis']?1:0, $h['has_hiv_std']?1:0,
                $h['has_specific_allergies']?1:0, $h['other_conditions']
            ]);

            // Insert Blank Dental Chart
            $emptyChart = json_encode(new stdClass());
            $pdo->prepare("INSERT INTO dental_charts (patient_id, chart_data, visit_date) VALUES (?, ?, NOW())")->execute([$id, $emptyChart]);

            $pdo->commit();
            echo json_encode(['status' => 'success']);
            exit;
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>New Patient Registration</title>
    <!-- Logo Favicon -->
    <link rel="icon" type="image/x-icon" href="images/logo.ico">
    <!-- Include Bootstrap for standalone view -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.5/font/bootstrap-icons.css">
    
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap');

        :root {
            --c-primary: #2563eb;
            --c-bg: #f1f5f9;
            --c-surface: #ffffff;
            --c-border: #e2e8f0;
            --c-text: #0f172a;
            --c-muted: #64748b;
            /* Legacy alias kept for any inline references */
            --primary-color: #2563eb;
        }

        body {
            background-color: var(--c-bg);
            font-family: 'Inter', system-ui, -apple-system, sans-serif;
            -webkit-font-smoothing: antialiased;
            color: var(--c-text);
        }

        /* Enforce uppercase on text inputs */
        input[type="text"], input[type="tel"] { text-transform: uppercase; font-weight: 500; }
        input[type="text"]::placeholder, input[type="email"]::placeholder, input[type="tel"]::placeholder { text-transform: none; font-weight: 400; }
        input[type="email"] { font-weight: 500; }

        /* Signature Pad */
        canvas#signature-pad {
            background: #fff;
            cursor: crosshair;
            border: 2px dashed var(--c-border);
            border-radius: 12px;
            touch-action: none;
            width: 100%;
            height: 250px;
            box-sizing: border-box;
            transition: border 0.2s;
        }
        canvas#signature-pad:active { border-color: var(--c-primary); }

        @media (max-width: 768px) {
            canvas#signature-pad { height: 350px; }
        }

        /* Card */
        .card {
            border: none !important;
            box-shadow: 0 4px 24px rgba(0,0,0,0.06);
            border-radius: 20px !important;
            background-color: var(--c-surface);
        }

        /* Form labels */
        .form-label {
            font-family: 'Inter', sans-serif;
            font-size: 0.78rem;
            color: #64748b;
            margin-bottom: 0.4rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
        }

        /* Inputs & Selects */
        .form-control, .form-select {
            font-family: 'Inter', sans-serif;
            border-radius: 10px;
            border: 1.5px solid #e2e8f0;
            padding: 0.7rem 1rem;
            font-size: 0.95rem;
            color: var(--c-text);
            transition: border-color 0.18s, box-shadow 0.18s;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--c-primary);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
            outline: none;
        }

        .consent-text p, .consent-text li { font-size: 0.95rem; color: #475569; line-height: 1.6; }
        .consent-text ol { padding-left: 1.2rem; }

        /* Medical question rows */
        .med-question-row { border-bottom: 1px dashed var(--c-border); padding: 18px 10px; transition: 0.2s; border-radius: 12px; }
        .med-question-row:last-child { border-bottom: none; }
        .med-question-row:hover { background-color: #f1f5f9; }

        .form-check-input { width: 1.4em; height: 1.4em; margin-top: 0.15em; cursor: pointer; }
        .form-check-label { font-size: 1rem; cursor: pointer; padding-left: 0.3em; padding-top: 0.1em; font-weight: 500; color: #334155; }

        /* Validation highlights */
        .border-danger-custom { border: 2px solid #ef4444 !important; border-radius: 12px; background-color: #fef2f2 !important; }
        .invalid-feedback-custom { display: none; width: 100%; margin-top: 0.25rem; font-size: 0.875em; color: #ef4444; }
        .is-invalid ~ .invalid-feedback-custom { display: block; }

        /* Step logic */
        .step-container { display: none; animation: fadeIn 0.4s ease-in-out; }
        .step-container.active { display: block; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(15px); } to { opacity: 1; transform: translateY(0); } }
        @keyframes stepShake {
            0%,100% { transform: translateX(0); }
            15%     { transform: translateX(-10px); }
            30%     { transform: translateX(10px); }
            45%     { transform: translateX(-7px); }
            60%     { transform: translateX(7px); }
            75%     { transform: translateX(-4px); }
            90%     { transform: translateX(4px); }
        }
        .step-shake { animation: stepShake 0.45s ease-in-out; }

        /* Progress bar — slim & clean */
        .progress { height: 6px !important; background-color: var(--c-border); }
        #form-progress { background-color: var(--c-primary) !important; font-size: 0 !important; }

        /* Step indicator circles */
        .step-indicators { display: flex; align-items: center; justify-content: center; gap: 0; margin-bottom: 1rem; }
        .step-ind-item { display: flex; flex-direction: column; align-items: center; position: relative; flex: 1; max-width: 120px; }
        .step-ind-item:not(:last-child)::after {
            content: '';
            position: absolute;
            top: 16px;
            left: calc(50% + 16px);
            right: calc(-50% + 16px);
            height: 2px;
            background-color: var(--c-border);
            z-index: 0;
        }
        .step-ind-item.done:not(:last-child)::after { background-color: var(--c-primary); }
        .step-ind-circle {
            width: 32px; height: 32px;
            border-radius: 50%;
            border: 2px solid var(--c-border);
            background: var(--c-surface);
            color: var(--c-muted);
            font-family: 'Inter', sans-serif;
            font-size: 0.8rem;
            font-weight: 700;
            display: flex; align-items: center; justify-content: center;
            position: relative; z-index: 1;
            transition: all 0.25s;
        }
        .step-ind-item.active .step-ind-circle {
            background: var(--c-primary);
            border-color: var(--c-primary);
            color: #fff;
            box-shadow: 0 0 0 4px rgba(37,99,235,0.15);
        }
        .step-ind-item.done .step-ind-circle {
            background: var(--c-primary);
            border-color: var(--c-primary);
            color: #fff;
        }
        .step-ind-label {
            font-family: 'Inter', sans-serif;
            font-size: 0.68rem;
            font-weight: 600;
            color: var(--c-muted);
            margin-top: 5px;
            text-align: center;
            white-space: nowrap;
        }
        .step-ind-item.active .step-ind-label { color: var(--c-primary); }
        .step-ind-item.done .step-ind-label { color: var(--c-primary); }

        /* Section icon box */
        .section-icon-box {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 36px; height: 36px;
            border-radius: 10px;
            margin-right: 10px;
            flex-shrink: 0;
            font-size: 1rem;
        }

        /* Summary Step Styles */
        .summary-block { background: #f8fafc; border-radius: 16px; padding: 1.5rem; border: 1px solid var(--c-border); margin-bottom: 1.5rem; }
        .summary-label { font-family: 'Inter', sans-serif; font-size: 0.78rem; text-transform: uppercase; color: #64748b; font-weight: 700; letter-spacing: 0.6px; margin-bottom: 2px; }
        .summary-val { font-family: 'Inter', sans-serif; font-size: 1.05rem; color: #0f172a; font-weight: 600; margin-bottom: 1rem; word-break: break-word; }
        .summary-val.empty { color: #94a3b8; font-style: italic; font-weight: 400; }
        .summary-img { border: 2px solid var(--c-border); border-radius: 12px; background: white; padding: 5px; max-width: 100%; height: auto; }

        /* Dark Mode Compatibility */
        [data-bs-theme="dark"] body { background-color: #0f172a; }
        [data-bs-theme="dark"] .bg-white, [data-bs-theme="dark"] .bg-light, [data-bs-theme="dark"] .summary-block { background-color: #1e293b !important; border-color: #334155 !important; }
        [data-bs-theme="dark"] .text-dark { color: #f8fafc !important; }
        [data-bs-theme="dark"] .text-muted, [data-bs-theme="dark"] .summary-label { color: #94a3b8 !important; }
        [data-bs-theme="dark"] .card { background-color: #1e293b !important; border-color: #334155 !important; }
        [data-bs-theme="dark"] .form-control, [data-bs-theme="dark"] .form-select { background-color: #0f172a; color: #f8fafc; border-color: #334155; }
        [data-bs-theme="dark"] .form-control:disabled, [data-bs-theme="dark"] .form-control[readonly] { background-color: #1e293b; opacity: 1; color: #94a3b8; }
        [data-bs-theme="dark"] canvas#signature-pad { background-color: #ffffff !important; border-color: #495057 !important; }
        [data-bs-theme="dark"] .border-danger-custom { background-color: rgba(239, 68, 68, 0.1) !important; border-color: #ef4444 !important; }
    </style>
</head>
<body>

<div class="container py-4 pb-5" style="max-width: 850px;">
    
    <div id="form-container">
        <div class="text-center mb-3">
            <div class="d-inline-flex align-items-center justify-content-center mb-3" style="width:64px;height:64px;border-radius:18px;background:linear-gradient(135deg,#2563eb 0%,#1d4ed8 100%);box-shadow:0 4px 18px rgba(37,99,235,0.25);">
                <i class="bi bi-clipboard2-pulse-fill text-white" style="font-size:1.8rem;"></i>
            </div>
            <h2 class="fw-800 mb-1" style="font-family:'Inter',sans-serif;font-weight:800;color:#0f172a;font-size:1.6rem;letter-spacing:-0.5px;">Patient Registration</h2>
            <p class="mb-0" style="color:#64748b;font-size:0.9rem;font-family:'Inter',sans-serif;">Welcome! Please fill out your details securely below.</p>
        </div>

        <!-- STEP INDICATORS -->
        <div class="step-indicators mb-2 mt-4 px-2" id="step-indicator-row">
            <div class="step-ind-item active" id="ind-step-1">
                <div class="step-ind-circle">1</div>
                <div class="step-ind-label">Personal</div>
            </div>
            <div class="step-ind-item" id="ind-step-2">
                <div class="step-ind-circle">2</div>
                <div class="step-ind-label">Medical</div>
            </div>
            <div class="step-ind-item" id="ind-step-3">
                <div class="step-ind-circle">3</div>
                <div class="step-ind-label">Consent</div>
            </div>
            <div class="step-ind-item" id="ind-step-4">
                <div class="step-ind-circle">4</div>
                <div class="step-ind-label">Review</div>
            </div>
        </div>

        <!-- PROGRESS BAR -->
        <div class="progress mb-4 rounded-pill" style="height:6px;">
            <div id="form-progress" class="progress-bar rounded-pill" role="progressbar" style="width: 25%; background-color: var(--c-primary);"></div>
        </div>

        <!-- ============================================== -->
        <!-- STEP 1: PERSONAL INFO -->
        <!-- ============================================== -->
        <div class="step-container active" id="step1">
            <div class="card mb-4">
                <div class="card-body p-4 p-md-5">
                    <h4 class="fw-bold text-dark mb-4 d-flex align-items-center">
                        <span class="section-icon-box" style="background:rgba(37,99,235,0.1);color:#2563eb;"><i class="bi bi-person-vcard-fill"></i></span>
                        Personal Information
                    </h4>
                    <div class="row g-4">
                        <div class="col-md-4">
                            <label class="form-label">First Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_firstname" placeholder="John">
                            <div class="invalid-feedback">First name is required.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Middle Name</label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_middlename" placeholder="Optional">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Last Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_lastname" placeholder="Doe">
                            <div class="invalid-feedback">Last name is required.</div>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label">Nickname (Optional)</label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_nickname" placeholder="Nickname">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Sex / Gender <span class="text-danger">*</span></label>
                            <select class="form-select form-select-lg fs-6 fw-semibold" id="p_gender">
                                <option value="">Select...</option>
                                <option value="Male">Male</option>
                                <option value="Female">Female</option>
                            </select>
                            <div class="invalid-feedback">Gender is required.</div>
                        </div>

                        <div class="col-8 col-md-8">
                            <label class="form-label">Birthday <span class="text-danger">*</span></label>
                            <input type="date" class="form-control form-control-lg fs-6 fw-semibold" id="p_dob" onchange="calculateAge()">
                            <div class="invalid-feedback">Birthday is required.</div>
                        </div>
                        <div class="col-4 col-md-4">
                            <label class="form-label">Age</label>
                            <input type="number" class="form-control form-control-lg fs-6 bg-light text-center fw-bold text-primary" id="p_age" readonly tabindex="-1">
                        </div>
                        
                        <div class="col-12 col-md-6">
                            <label class="form-label">Mobile Number <span class="text-danger">*</span></label>
                            <input type="tel" class="form-control form-control-lg fs-6 fw-bold" id="p_mobile" placeholder="09XX XXX XXXX">
                            <div class="invalid-feedback">Mobile number is required.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Email Address <span class="text-danger">*</span></label>
                            <input type="email" class="form-control form-control-lg fs-6" id="p_email" placeholder="EXAMPLE@EMAIL.COM" oninput="this.value=this.value.toUpperCase()" style="text-transform:uppercase;">
                            <div class="invalid-feedback">Email is required.</div>
                        </div>

                        <div class="col-12 col-md-6">
                            <label class="form-label">Religion <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_religion" placeholder="Religion">
                            <div class="invalid-feedback">Religion is required.</div>
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Occupation (Optional)</label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_occupation" placeholder="Occupation">
                        </div>

                        <div class="col-12">
                            <label class="form-label">Complete Address <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_address" placeholder="House No., Street, Brgy, City">
                            <div class="invalid-feedback">Address is required.</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="d-flex justify-content-end mt-4">
                <button type="button" class="btn btn-primary btn-lg px-5 rounded-pill shadow-sm fw-bold w-100 w-md-auto" style="background-color: var(--primary-color);" onclick="nextStep()">Next: Medical History <i class="bi bi-arrow-right ms-2"></i></button>
            </div>
        </div>

        <!-- ============================================== -->
        <!-- STEP 2: MEDICAL HISTORY -->
        <!-- ============================================== -->
        <div class="step-container" id="step2">
            <div class="card mb-4">
                <div class="card-body p-4 p-md-5">
                    <h4 class="fw-bold text-dark mb-4 d-flex align-items-center">
                        <span class="section-icon-box" style="background:rgba(6,182,212,0.1);color:#0891b2;"><i class="bi bi-file-medical-fill"></i></span>
                        Medical &amp; Dental History
                    </h4>
                    
                    <h6 class="text-muted text-uppercase small fw-bold border-bottom pb-2 mb-3">General Questions <span class="text-danger">*</span></h6>
                    <div class="p-2 bg-light rounded-4 mb-4 border">
                        <!-- Q1 -->
                        <div class="row med-question-row align-items-center" id="row_q_health">
                            <div class="col-12 col-md-7 mb-2 mb-md-0 fw-semibold text-dark">Are you in good health? <span class="text-danger">*</span></div>
                            <div class="col-12 col-md-5">
                                <div class="d-flex gap-4">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_health" id="q_health_yes" value="1">
                                        <label class="form-check-label" for="q_health_yes">Yes</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_health" id="q_health_no" value="0">
                                        <label class="form-check-label" for="q_health_no">No</label>
                                    </div>
                                </div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_health">This question is required.</div>
                            </div>
                        </div>
                        <!-- Q2 -->
                        <div class="row med-question-row align-items-center" id="row_q_treat">
                            <div class="col-12 col-md-7 mb-2 mb-md-0 fw-semibold text-dark">Are you under medical treatment right now? <span class="text-danger">*</span></div>
                            <div class="col-12 col-md-5">
                                <div class="d-flex gap-4 mb-2">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_treat" id="q_treat_yes" value="1" onchange="toggleMedInput('q_treat_details', true)">
                                        <label class="form-check-label" for="q_treat_yes">Yes</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_treat" id="q_treat_no" value="0" onchange="toggleMedInput('q_treat_details', false)">
                                        <label class="form-check-label" for="q_treat_no">No</label>
                                    </div>
                                </div>
                                <input type="text" class="form-control" id="q_treat_details" placeholder="If yes, please specify..." disabled>
                                <div class="invalid-feedback">Please specify the treatment.</div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_treat">This question is required.</div>
                            </div>
                        </div>
                        <!-- Q3 -->
                        <div class="row med-question-row align-items-center" id="row_q_serious">
                            <div class="col-12 col-md-7 mb-2 mb-md-0 fw-semibold text-dark">Have you ever had serious illness or surgical operation? <span class="text-danger">*</span></div>
                            <div class="col-12 col-md-5">
                                <div class="d-flex gap-4 mb-2">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_serious" id="q_serious_yes" value="1" onchange="toggleMedInput('q_serious_details', true)">
                                        <label class="form-check-label" for="q_serious_yes">Yes</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_serious" id="q_serious_no" value="0" onchange="toggleMedInput('q_serious_details', false)">
                                        <label class="form-check-label" for="q_serious_no">No</label>
                                    </div>
                                </div>
                                <input type="text" class="form-control" id="q_serious_details" placeholder="If yes, please specify..." disabled>
                                <div class="invalid-feedback">Please specify the illness/surgery.</div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_serious">This question is required.</div>
                            </div>
                        </div>
                        <!-- Q4 -->
                        <div class="row med-question-row align-items-center" id="row_q_meds">
                            <div class="col-12 col-md-7 mb-2 mb-md-0 fw-semibold text-dark">Are you taking any prescription/non-prescription medication? <span class="text-danger">*</span></div>
                            <div class="col-12 col-md-5">
                                <div class="d-flex gap-4 mb-2">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_meds" id="q_meds_yes" value="1" onchange="toggleMedInput('q_meds_details', true)">
                                        <label class="form-check-label" for="q_meds_yes">Yes</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_meds" id="q_meds_no" value="0" onchange="toggleMedInput('q_meds_details', false)">
                                        <label class="form-check-label" for="q_meds_no">No</label>
                                    </div>
                                </div>
                                <input type="text" class="form-control" id="q_meds_details" placeholder="List medications..." disabled>
                                <div class="invalid-feedback">Please list the medications.</div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_meds">This question is required.</div>
                            </div>
                        </div>
                        <!-- Q5 - Q7 -->
                        <div class="row med-question-row">
                            <div class="col-12 col-md-6 mb-3" id="row_q_smoke">
                                <label class="form-label fw-semibold text-dark text-capitalize">Do you smoke? <span class="text-danger">*</span></label>
                                <div class="d-flex gap-4">
                                    <div class="form-check m-0"><input class="form-check-input" type="radio" name="q_smoke" id="q_smoke_yes" value="1"><label class="form-check-label" for="q_smoke_yes">Yes</label></div>
                                    <div class="form-check m-0"><input class="form-check-input" type="radio" name="q_smoke" id="q_smoke_no" value="0"><label class="form-check-label" for="q_smoke_no">No</label></div>
                                </div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_smoke">Required.</div>
                            </div>
                            <div class="col-12 col-md-6 mb-3" id="row_q_drugs">
                                <label class="form-label fw-semibold text-dark text-capitalize">Use alcohol/drugs? <span class="text-danger">*</span></label>
                                <div class="d-flex gap-4">
                                    <div class="form-check m-0"><input class="form-check-input" type="radio" name="q_drugs" id="q_drugs_yes" value="1"><label class="form-check-label" for="q_drugs_yes">Yes</label></div>
                                    <div class="form-check m-0"><input class="form-check-input" type="radio" name="q_drugs" id="q_drugs_no" value="0"><label class="form-check-label" for="q_drugs_no">No</label></div>
                                </div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_drugs">Required.</div>
                            </div>
                            <div class="col-12 col-md-6 mb-3 mb-md-0" id="row_q_bleed">
                                <label class="form-label fw-semibold text-dark text-capitalize">Any bleeding problems? <span class="text-danger">*</span></label>
                                <div class="d-flex gap-4">
                                    <div class="form-check m-0"><input class="form-check-input" type="radio" name="q_bleed" id="q_bleed_yes" value="1"><label class="form-check-label" for="q_bleed_yes">Yes</label></div>
                                    <div class="form-check m-0"><input class="form-check-input" type="radio" name="q_bleed" id="q_bleed_no" value="0"><label class="form-check-label" for="q_bleed_no">No</label></div>
                                </div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_bleed">Required.</div>
                            </div>
                        </div>
                        <!-- Q8 Allergies Fixed -->
                        <div class="row med-question-row align-items-center" id="row_q_allergies" style="border-bottom:none;">
                            <div class="col-12 col-md-7 mb-2 mb-md-0 fw-semibold text-dark">Any allergies (e.g. penicillin, latex)? <span class="text-danger">*</span></div>
                            <div class="col-12 col-md-5">
                                <div class="d-flex gap-4 mb-2">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_allergies" id="q_allergies_yes" value="1" onchange="toggleMedInput('q_allergies_details', true)">
                                        <label class="form-check-label" for="q_allergies_yes">Yes</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input" type="radio" name="q_allergies" id="q_allergies_no" value="0" onchange="toggleMedInput('q_allergies_details', false)">
                                        <label class="form-check-label" for="q_allergies_no">No</label>
                                    </div>
                                </div>
                                <input type="text" class="form-control" id="q_allergies_details" placeholder="Specify allergies..." disabled>
                                <div class="invalid-feedback">Please specify your allergies.</div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_allergies">This question is required.</div>
                            </div>
                        </div>
                    </div>

                    <h6 class="text-muted text-uppercase small fw-bold border-bottom pb-2 mb-3 mt-5">Medical Condition Checklist (Select all that apply)</h6>
                    <div class="p-3 p-md-4 bg-light rounded-4 mb-4 border custom-checkbox-grid">
                        <div class="row g-3">
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_heart"><label class="form-check-label" for="cond_heart">Heart Conditions</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_hbp"><label class="form-check-label" for="cond_hbp">High Blood Pressure</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_lbp"><label class="form-check-label" for="cond_lbp">Low Blood Pressure</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_diabetes"><label class="form-check-label" for="cond_diabetes">Diabetes</label></div></div>
                            
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_asthma"><label class="form-check-label" for="cond_asthma">Asthma/Resp.</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_liver"><label class="form-check-label" for="cond_liver">Hepatitis/Liver</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_kidney"><label class="form-check-label" for="cond_kidney">Kidney Disease</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_stroke"><label class="form-check-label" for="cond_stroke">Stroke</label></div></div>

                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_thyroid"><label class="form-check-label" for="cond_thyroid">Thyroid</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_anemia"><label class="form-check-label" for="cond_anemia">Anemia/Blood</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_epilepsy"><label class="form-check-label" for="cond_epilepsy">Epilepsy</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_tb"><label class="form-check-label" for="cond_tb">Tuberculosis</label></div></div>

                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_cancer"><label class="form-check-label" for="cond_cancer">Cancer/Tumor</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_arthritis"><label class="form-check-label" for="cond_arthritis">Arthritis</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_hiv"><label class="form-check-label" for="cond_hiv">HIV/AIDS/STD</label></div></div>
                            <div class="col-6 col-md-4 col-lg-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="cond_spec_allergies"><label class="form-check-label" for="cond_spec_allergies">Hay Fever</label></div></div>
                        </div>

                        <!-- PREGNANCY QUESTION (Dynamic) -->
                        <div class="row med-question-row align-items-center d-none mt-4 border-top border-2 border-danger pt-4 pb-2" id="row_q_pregnant" style="background-color: #fff5f5; border-radius: 12px; margin: 0 -10px;">
                            <div class="col-12 col-md-7 mb-2 mb-md-0 fw-bold text-danger fs-5">
                                <i class="bi bi-exclamation-circle-fill me-1"></i> Are you Pregnant? <span class="text-danger">*</span>
                            </div>
                            <div class="col-12 col-md-5">
                                <div class="d-flex gap-4 mb-2">
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input border-danger" type="radio" name="q_pregnant" id="q_pregnant_yes" value="1">
                                        <label class="form-check-label fw-bold text-danger" for="q_pregnant_yes">Yes</label>
                                    </div>
                                    <div class="form-check form-check-inline m-0">
                                        <input class="form-check-input border-danger" type="radio" name="q_pregnant" id="q_pregnant_no" value="0">
                                        <label class="form-check-label fw-bold text-danger" for="q_pregnant_no">No</label>
                                    </div>
                                </div>
                                <div class="text-danger small mt-1 d-none fw-bold" id="err_q_pregnant">Please specify if you are pregnant.</div>
                            </div>
                        </div>

                        <div class="mt-4 border-top pt-4">
                            <label class="form-label text-muted fw-bold">Other significant conditions</label>
                            <input type="text" class="form-control form-control-lg fs-6" id="cond_other" placeholder="Specify...">
                        </div>
                    </div>

                    <h6 class="text-muted text-uppercase small fw-bold border-bottom pb-2 mb-3 mt-5">Referral & Dental History</h6>
                    <div class="row g-4">
                        <div class="col-12 col-md-6">
                            <label class="form-label">Whom may we thank for referring you?</label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_referrer" placeholder="None or enter name">
                        </div>
                        <div class="col-12 col-md-6">
                            <label class="form-label">Previous Dentist</label>
                            <input type="text" class="form-control form-control-lg fs-6" id="p_prev_dentist" placeholder="None or enter name">
                        </div>
                    </div>
                </div>
            </div>
            <div class="d-flex flex-column flex-md-row justify-content-between mt-4 gap-3">
                <button type="button" class="btn btn-secondary btn-lg px-4 rounded-pill shadow-sm order-2 order-md-1 w-100 w-md-auto" onclick="prevStep()"><i class="bi bi-arrow-left me-2"></i> Back</button>
                <button type="button" class="btn btn-primary btn-lg px-5 rounded-pill shadow-sm fw-bold order-1 order-md-2 w-100 w-md-auto" style="background-color: var(--primary-color);" onclick="nextStep()">Next: Consent <i class="bi bi-arrow-right ms-2"></i></button>
            </div>
        </div>

        <!-- ============================================== -->
        <!-- STEP 3: CONSENT FORM -->
        <!-- ============================================== -->
        <div class="step-container" id="step3">
            <div class="card mb-4">
                <div class="card-body p-4 p-md-5">
                    <h4 class="fw-bold text-dark mb-4 d-flex align-items-center">
                        <span class="section-icon-box" style="background:rgba(22,163,74,0.1);color:#16a34a;"><i class="bi bi-file-earmark-check-fill"></i></span>
                        Informed Consent
                    </h4>
                    
                    <div class="consent-text mb-4 p-4 bg-light border rounded-4">
                        <p>This document serves to inform you about the nature, risks, and benefits of your dental treatment. By signing below, you acknowledge that you have been given the opportunity to discuss your treatment, ask questions, and fully understand the procedures recommended by your dentist.</p>
                        <ol class="mb-0">
                            <li class="mb-2"><strong>Treatment to be Done</strong><br>I understand that I require dental treatment, which may include cleanings, fillings, extractions, root canals, crowns, dentures, or other necessary procedures. The dentist has explained the treatment plan and alternative options.</li>
                            <li class="mb-2"><strong>Risks and Complications</strong><br>I acknowledge that all dental treatments carry potential risks, including but not limited to pain, swelling, infection, temporary or permanent numbness, allergic reactions, or the need for additional treatments. The dentist has explained these risks to me.</li>
                            <li class="mb-2"><strong>Medications & Anesthesia</strong><br>I understand that local anesthesia, pain relievers, or antibiotics may be used during or after treatment. I have disclosed any allergies or medical conditions that may affect my treatment.</li>
                            <li class="mb-2"><strong>Alternative Treatments</strong><br>The dentist has explained all possible treatment options, including the risks and benefits of each. I have chosen my plan based on this information.</li>
                            <li class="mb-2"><strong>Acknowledgement & Consent</strong><br>I have had the opportunity to ask questions and receive satisfactory answers. I understand my treatment plan, potential risks, and alternative options. I consent to the recommended treatment.</li>
                        </ol>
                    </div>

                    <!-- REQUIRED CHECKBOX -->
                    <div class="form-check mt-3 mb-5 p-4 bg-light border rounded-4 border-2" id="agree-container" style="border-color: #cbd5e1;">
                        <div class="d-flex align-items-start">
                            <input class="form-check-input ms-0 mt-1 flex-shrink-0" type="checkbox" id="c_agree" style="width: 1.8em; height: 1.8em;">
                            <label class="form-check-label ms-3 fw-bold text-dark" for="c_agree" style="font-size: 1.1rem; padding-top: 0.1rem;">
                                I have read and fully understand the Informed Consent. <span class="text-danger">*</span>
                            </label>
                        </div>
                        <div class="text-danger small d-none mt-2 fw-bold ms-5" id="agree-error">You must check this box to proceed.</div>
                    </div>

                    <!-- Signatories Section -->
                    <h5 class="fw-bold text-dark mb-3"><i class="bi bi-pen me-2 text-primary"></i>Signatories</h5>
                    <div class="row g-4 mb-4">
                        <div class="col-12 col-md-4">
                            <label class="form-label">Date</label>
                            <input type="date" class="form-control form-control-lg fs-6 bg-light text-muted fw-bold" id="c_date" readonly tabindex="-1">
                        </div>
                        <div class="col-12 col-md-4">
                            <label class="form-label">Patient / Guardian Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control form-control-lg fs-6 fw-bold" id="c_guardian_name" placeholder="Enter full name">
                            <div class="invalid-feedback">Patient/Guardian Name is required.</div>
                        </div>
                        <div class="col-12 col-md-4">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="form-label mb-0">Guardian Contact</label>
                                <div class="form-check m-0">
                                    <input class="form-check-input" type="checkbox" id="c_same_as_mobile" onchange="copyMobileToGuardian()" style="width: 1em; height: 1em;">
                                    <label class="form-check-label small text-muted" for="c_same_as_mobile" style="font-size: 0.75rem; text-transform:none; font-weight:500;">Same as my number</label>
                                </div>
                            </div>
                            <input type="tel" class="form-control form-control-lg fs-6 fw-bold" id="c_guardian_contact" placeholder="Contact Number">
                        </div>
                    </div>

                    <!-- Signature Pad -->
                    <label class="form-label d-block text-center mt-5 fw-bold fs-5 text-dark">Patient / Guardian Signature <span class="text-danger">*</span></label>
                    <div class="text-center mb-2">
                        <div class="d-inline-block position-relative w-100" id="sig-container">
                            <canvas id="signature-pad" class="w-100 shadow-sm"></canvas>
                            <button type="button" onclick="clearSignature()" class="btn btn-sm btn-light position-absolute top-0 end-0 m-3 border shadow-sm rounded-pill px-3 fw-bold"><i class="bi bi-eraser-fill text-danger me-1"></i> Clear</button>
                            <div class="small text-muted mt-2 fw-medium"><i class="bi bi-pencil me-1"></i>Please sign inside the box</div>
                            <div class="text-danger small fw-bold mt-2 d-none fs-6" id="sig-error">Signature is required.</div>
                        </div>
                    </div>

                </div>
            </div>
            <div class="d-flex flex-column flex-md-row justify-content-between mt-4 gap-3">
                <button type="button" class="btn btn-secondary btn-lg px-4 rounded-pill shadow-sm order-2 order-md-1 w-100 w-md-auto" onclick="prevStep()"><i class="bi bi-arrow-left me-2"></i> Back</button>
                <button type="button" class="btn btn-primary btn-lg px-5 rounded-pill shadow-sm fw-bold order-1 order-md-2 w-100 w-md-auto" style="background-color: var(--primary-color);" onclick="nextStep()">Review Summary <i class="bi bi-search ms-2"></i></button>
            </div>
        </div>

        <!-- ============================================== -->
        <!-- STEP 4: REVIEW & CONFIRM -->
        <!-- ============================================== -->
        <div class="step-container" id="step4">
            <div class="card mb-4">
                <div class="card-body p-4 p-md-5">
                    <div class="text-center mb-5">
                        <h3 class="fw-bold text-dark d-flex align-items-center justify-content-center">
                            <span class="section-icon-box" style="background:rgba(100,116,139,0.12);color:#475569;"><i class="bi bi-search"></i></span>
                            Review Information
                        </h3>
                        <p class="text-muted">Please double check your details before submitting.</p>
                    </div>

                    <!-- Summary: Personal Info -->
                    <h5 class="fw-bold text-dark mb-3"><i class="bi bi-1-circle-fill text-primary me-2"></i>Personal Details</h5>
                    <div class="summary-block row g-3">
                        <div class="col-6 col-md-4">
                            <div class="summary-label">Full Name</div>
                            <div class="summary-val" id="sum_name"></div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="summary-label">Date of Birth / Age</div>
                            <div class="summary-val"><span id="sum_dob"></span> (<span id="sum_age"></span> y/o)</div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="summary-label">Gender</div>
                            <div class="summary-val" id="sum_gender"></div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="summary-label">Mobile Number</div>
                            <div class="summary-val" id="sum_mobile"></div>
                        </div>
                        <div class="col-12 col-md-8">
                            <div class="summary-label">Email Address</div>
                            <div class="summary-val text-lowercase" id="sum_email"></div>
                        </div>
                        <div class="col-12">
                            <div class="summary-label">Complete Address</div>
                            <div class="summary-val" id="sum_address"></div>
                        </div>
                    </div>

                    <!-- Summary: Medical Info -->
                    <h5 class="fw-bold text-dark mb-3"><i class="bi bi-2-circle-fill text-info me-2"></i>Medical Flags</h5>
                    <div class="summary-block">
                        <div class="row g-3">
                            <div class="col-12 col-md-6">
                                <div class="summary-label">Allergies</div>
                                <div class="summary-val text-danger fw-bold" id="sum_allergies"></div>
                            </div>
                            <div class="col-12 col-md-6">
                                <div class="summary-label">Taking Medications</div>
                                <div class="summary-val text-warning text-dark fw-bold" id="sum_meds"></div>
                            </div>
                            <div class="col-12">
                                <div class="summary-label">Reported Conditions</div>
                                <div class="summary-val" id="sum_conditions"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Summary: Consent & Signature -->
                    <h5 class="fw-bold text-dark mb-3"><i class="bi bi-3-circle-fill text-success me-2"></i>Consent & Signature</h5>
                    <div class="summary-block text-center bg-white border">
                        <div class="row align-items-center">
                            <div class="col-12 col-md-6 text-md-start mb-3 mb-md-0">
                                <div class="summary-label">Agreed By</div>
                                <div class="summary-val fs-5 mb-0" id="sum_guardian"></div>
                                <div class="small text-muted mt-1" id="sum_date"></div>
                            </div>
                            <div class="col-12 col-md-6 text-md-end">
                                <img id="sum_signature" class="summary-img" alt="Digital Signature">
                            </div>
                        </div>
                    </div>

                    <!-- FINAL VERIFICATION CHECKBOX -->
                    <div class="form-check mt-5 p-4 bg-light border border-2 rounded-4" id="verify-container" style="border-color: #cbd5e1;">
                        <div class="d-flex align-items-start">
                            <input class="form-check-input ms-0 mt-1 flex-shrink-0" type="checkbox" id="c_verify_correct" style="width: 1.8em; height: 1.8em;">
                            <label class="form-check-label ms-3 fw-bold text-dark" for="c_verify_correct" style="font-size: 1.1rem; padding-top: 0.1rem;">
                                I verify that all the information provided above is true and correct to the best of my knowledge. <span class="text-danger">*</span>
                            </label>
                        </div>
                        <div class="text-danger small d-none mt-2 fw-bold ms-5 fs-6" id="verify-error">You must verify your information to submit.</div>
                    </div>

                </div>
            </div>
            
            <div class="d-flex flex-column flex-md-row justify-content-between mt-4 gap-3">
                <button type="button" class="btn btn-secondary btn-lg px-4 rounded-pill shadow-sm order-2 order-md-1 w-100 w-md-auto" onclick="prevStep()"><i class="bi bi-pencil-square me-2"></i> Edit Details</button>
                <button type="button" id="btn-submit" class="btn btn-success btn-lg px-5 rounded-pill shadow-sm fw-bold order-1 order-md-2 w-100 w-md-auto" onclick="submitForm()">
                    <i class="bi bi-send-check-fill me-2"></i> Submit Registration
                </button>
            </div>
        </div>

    </div>

    <!-- SUCCESS SCREEN (Hidden initially) -->
    <div id="success-container" class="d-none text-center py-5 my-5 bg-white rounded-4 shadow-sm border p-4">
        <i class="bi bi-check-circle-fill text-success" style="font-size: 6rem;"></i>
        <h2 class="mt-4 text-dark fw-bold">Registration Complete!</h2>
        <p class="text-muted mt-2 mb-4 fs-5">Your information has been securely saved.</p>
        <div class="alert alert-success d-inline-block px-4 py-3 shadow-sm border-0 rounded-4 fw-medium">
            <i class="bi bi-info-circle me-2"></i>This page will close automatically in <strong id="countdown-timer" class="fs-5">5</strong> seconds.
        </div>
        <div class="mt-4 text-muted small" id="manual-close-msg" style="display: none;">
            You may now safely close this tab or window.
        </div>
    </div>

</div>

<script>
    // --- Step Navigation Logic ---
    let currentStep = 1;
    const totalSteps = 4; // Increased to accommodate the new summary step

    function updateProgress() {
        const pct = Math.round((currentStep / totalSteps) * 100);
        const pb = document.getElementById('form-progress');
        pb.style.width = pct + '%';
        // Update step indicator circles
        for (let i = 1; i <= totalSteps; i++) {
            const ind = document.getElementById('ind-step-' + i);
            if (!ind) continue;
            ind.classList.remove('active', 'done');
            if (i < currentStep) ind.classList.add('done');
            else if (i === currentStep) ind.classList.add('active');
        }
    }

    function showStep(step) {
        document.querySelectorAll('.step-container').forEach((el, index) => {
            el.classList.remove('active');
            if (index + 1 === step) {
                el.classList.add('active');
            }
        });
        updateProgress();
        window.scrollTo({ top: 0, behavior: 'smooth' });

        // Auto-fill logic when landing on Step 3
        if (step === 3) {
            const age = parseInt(document.getElementById('p_age').value) || 0;
            if (age >= 18) {
                // Compile full name
                const fname = document.getElementById('p_firstname').value.trim();
                const mname = document.getElementById('p_middlename').value.trim();
                const lname = document.getElementById('p_lastname').value.trim();
                const fullName = [fname, mname, lname].filter(Boolean).join(' ');

                const mobileNo = document.getElementById('p_mobile').value;

                document.getElementById('c_guardian_name').value = fullName.toUpperCase();
                document.getElementById('c_guardian_contact').value = mobileNo;
                document.getElementById('c_same_as_mobile').checked = true;
            }

            // Important: Resize canvas to prevent layout squashing since it was hidden
            setTimeout(resizeCanvas, 50);
        }

        // Generate Summary when landing on Step 4
        if (step === 4) {
            generateSummary();
        }
    }

    function nextStep() {
        if (!validateStep(currentStep)) return;

        // Show loading state on the button that triggered this
        const btn = document.activeElement && document.activeElement.tagName === 'BUTTON'
            ? document.activeElement
            : document.querySelector('#step' + currentStep + ' button[onclick="nextStep()"]');

        const originalHtml = btn ? btn.innerHTML : '';
        if (btn) {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Loading...';
        }

        // Short delay so the user sees the loading state before the step transitions
        setTimeout(() => {
            currentStep++;
            showStep(currentStep);
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = originalHtml;
            }
        }, 450);
    }

    function prevStep() {
        currentStep--;
        showStep(currentStep);
    }

    // --- Generate Summary Data for Step 4 ---
    function generateSummary() {
        // Personal
        const fname = document.getElementById('p_firstname').value.trim();
        const mname = document.getElementById('p_middlename').value.trim();
        const lname = document.getElementById('p_lastname').value.trim();
        document.getElementById('sum_name').innerText = [fname, mname, lname].filter(Boolean).join(' ').toUpperCase() || 'N/A';
        
        document.getElementById('sum_dob').innerText = document.getElementById('p_dob').value || 'N/A';
        document.getElementById('sum_age').innerText = document.getElementById('p_age').value || '0';
        document.getElementById('sum_gender').innerText = document.getElementById('p_gender').value || 'N/A';
        document.getElementById('sum_mobile').innerText = document.getElementById('p_mobile').value || 'N/A';
        document.getElementById('sum_email').innerText = document.getElementById('p_email').value || 'N/A';
        document.getElementById('sum_address').innerText = document.getElementById('p_address').value.toUpperCase() || 'N/A';

        // Medical - Allergies & Meds
        const hasAllergy = getRadioValue('q_allergies') == '1';
        document.getElementById('sum_allergies').innerText = hasAllergy ? document.getElementById('q_allergies_details').value.toUpperCase() : 'None';
        
        const hasMeds = getRadioValue('q_meds') == '1';
        document.getElementById('sum_meds').innerText = hasMeds ? document.getElementById('q_meds_details').value.toUpperCase() : 'None';

        // Medical - Checkboxes
        let conditions = [];
        document.querySelectorAll('.custom-checkbox-grid input[type="checkbox"]:checked').forEach(cb => {
            conditions.push(cb.nextElementSibling.innerText.toUpperCase());
        });
        
        // Pregnancy
        if (document.getElementById('p_gender').value === 'Female' && getRadioValue('q_pregnant') === '1') {
            conditions.push("PREGNANT");
        }
        
        // Other conditions
        const otherCond = document.getElementById('cond_other').value.trim();
        if (otherCond) conditions.push(otherCond.toUpperCase());

        const condEl = document.getElementById('sum_conditions');
        if (conditions.length > 0) {
            condEl.innerText = conditions.join(', ');
            condEl.classList.remove('empty');
        } else {
            condEl.innerText = 'No conditions reported';
            condEl.classList.add('empty');
        }

        // Consent
        document.getElementById('sum_guardian').innerText = document.getElementById('c_guardian_name').value.toUpperCase() || 'N/A';
        document.getElementById('sum_date').innerText = "Signed: " + document.getElementById('c_date').value;
        
        // Signature Image
        document.getElementById('sum_signature').src = getStampedSignature();
    }

    function clearValidationErrors() {
        document.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        document.querySelectorAll('.border-danger-custom').forEach(el => el.classList.remove('border-danger-custom'));
        document.querySelectorAll('[id^="err_q_"]').forEach(el => el.classList.add('d-none'));
        document.getElementById('agree-error').classList.add('d-none');
        document.getElementById('sig-error').classList.add('d-none');
        document.getElementById('verify-error').classList.add('d-none');
    }

    function markInvalidRadio(name) {
        document.getElementById('row_' + name).classList.add('border-danger-custom');
        document.getElementById('err_' + name).classList.remove('d-none');
    }

    // Step-by-Step validation
    function validateStep(step) {
        clearValidationErrors();
        let isValid = true;
        let firstError = null;

        if (step === 1) {
            const requiredTexts = ['p_firstname', 'p_lastname', 'p_gender', 'p_dob', 'p_religion', 'p_mobile', 'p_address', 'p_email'];
            requiredTexts.forEach(id => {
                const el = document.getElementById(id);
                if (!el.value.trim()) {
                    el.classList.add('is-invalid');
                    isValid = false;
                    if (!firstError) firstError = el;
                }
            });
            // Extra: validate email format
            const emailEl = document.getElementById('p_email');
            if (emailEl.value.trim() && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailEl.value.trim())) {
                emailEl.classList.add('is-invalid');
                const fb = emailEl.nextElementSibling;
                if (fb && fb.classList.contains('invalid-feedback')) fb.textContent = 'Please enter a valid email address (e.g. EXAMPLE@EMAIL.COM).';
                isValid = false;
                if (!firstError) firstError = emailEl;
            }
        } 
        else if (step === 2) {
            const requiredRadios = ['q_health', 'q_treat', 'q_serious', 'q_meds', 'q_smoke', 'q_drugs', 'q_bleed', 'q_allergies'];
            
            // Add Pregnancy validation if Female
            if (document.getElementById('p_gender').value === 'Female') {
                requiredRadios.push('q_pregnant');
            }

            requiredRadios.forEach(name => {
                if (getRadioValue(name) === null) {
                    markInvalidRadio(name);
                    isValid = false;
                    if (!firstError) firstError = document.getElementById('row_' + name);
                }
            });

            if (getRadioValue('q_treat') == 1) {
                const el = document.getElementById('q_treat_details');
                if (!el.value.trim()) { el.classList.add('is-invalid'); isValid = false; if(!firstError) firstError = el; }
            }
            if (getRadioValue('q_serious') == 1) {
                const el = document.getElementById('q_serious_details');
                if (!el.value.trim()) { el.classList.add('is-invalid'); isValid = false; if(!firstError) firstError = el; }
            }
            if (getRadioValue('q_meds') == 1) {
                const el = document.getElementById('q_meds_details');
                if (!el.value.trim()) { el.classList.add('is-invalid'); isValid = false; if(!firstError) firstError = el; }
            }
            if (getRadioValue('q_allergies') == 1) {
                const el = document.getElementById('q_allergies_details');
                if (!el.value.trim()) { el.classList.add('is-invalid'); isValid = false; if(!firstError) firstError = el; }
            }
        } 
        else if (step === 3) {
            if (!document.getElementById('c_agree').checked) {
                document.getElementById('agree-container').classList.add('border-danger-custom');
                document.getElementById('agree-error').classList.remove('d-none');
                isValid = false;
                if (!firstError) firstError = document.getElementById('agree-container');
            }

            const gName = document.getElementById('c_guardian_name');
            if (!gName.value.trim()) {
                gName.classList.add('is-invalid');
                isValid = false;
                if (!firstError) firstError = gName;
            }

            if(!hasSignature) {
                document.getElementById('sig-container').classList.add('border-danger-custom', 'p-2');
                document.getElementById('sig-error').classList.remove('d-none');
                isValid = false;
                if (!firstError) firstError = document.getElementById('sig-container');
            }
        }
        else if (step === 4) {
            if (!document.getElementById('c_verify_correct').checked) {
                document.getElementById('verify-container').classList.add('border-danger-custom');
                document.getElementById('verify-error').classList.remove('d-none');
                isValid = false;
                if (!firstError) firstError = document.getElementById('verify-container');
            }
        }

        if (!isValid) {
            // Shake the active step container
            const activeStep = document.querySelector('.step-container.active');
            if (activeStep) {
                activeStep.classList.remove('step-shake');
                void activeStep.offsetWidth; // force reflow
                activeStep.classList.add('step-shake');
                activeStep.addEventListener('animationend', () => activeStep.classList.remove('step-shake'), { once: true });
            }
            if (firstError) firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        return isValid;
    }

    // --- Original Logic Extensions ---
    function copyMobileToGuardian() {
        if(document.getElementById('c_same_as_mobile').checked) {
            document.getElementById('c_guardian_contact').value = document.getElementById('p_mobile').value;
        } else {
            document.getElementById('c_guardian_contact').value = '';
        }
    }

    document.addEventListener("DOMContentLoaded", () => {
        const today = new Date().toISOString().split('T')[0];
        document.getElementById('c_date').value = today;
        
        document.querySelectorAll('input, select').forEach(el => {
            el.addEventListener('input', () => {
                el.classList.remove('is-invalid');
            });
        });

        // Dynamic Pregnancy Question toggler based on Gender
        document.getElementById('p_gender').addEventListener('change', function(e) {
            const pregRow = document.getElementById('row_q_pregnant');
            if (e.target.value === 'Female') {
                pregRow.classList.remove('d-none');
            } else {
                pregRow.classList.add('d-none');
                // Uncheck radio buttons if it's hidden to clear answers
                document.querySelectorAll('input[name="q_pregnant"]').forEach(el => el.checked = false);
            }
        });
    });

    function calculateAge() {
        const dob = document.getElementById('p_dob').value;
        if(!dob) return;
        const today = new Date();
        const birthDate = new Date(dob);
        let age = today.getFullYear() - birthDate.getFullYear();
        if (today.getMonth() < birthDate.getMonth() || (today.getMonth() === birthDate.getMonth() && today.getDate() < birthDate.getDate())) age--;
        document.getElementById('p_age').value = age;
        document.getElementById('p_dob').classList.remove('is-invalid');
    }

    function toggleMedInput(inputId, show) {
        const el = document.getElementById(inputId);
        el.disabled = !show;
        if(!show) {
            el.value = '';
            el.classList.remove('is-invalid');
        }
    }

    function getRadioValue(name) {
        const el = document.querySelector(`input[name="${name}"]:checked`);
        return el ? el.value : null; 
    }

    // --- SIGNATURE PAD ---
    const canvas = document.getElementById('signature-pad');
    const ctx = canvas.getContext('2d');
    let isDrawing = false, lastX = 0, lastY = 0;
    let hasSignature = false;

    function resizeCanvas() {
        if (canvas.offsetWidth === 0) return; 
        const ratio = Math.max(window.devicePixelRatio || 1, 1);
        canvas.width = canvas.offsetWidth * ratio;
        canvas.height = canvas.offsetHeight * ratio;
        ctx.scale(ratio, ratio);
        ctx.lineCap = 'round';
        ctx.lineWidth = 3;
        ctx.strokeStyle = '#0f172a';
    }

    window.addEventListener('resize', resizeCanvas);
    resizeCanvas(); 

    const startDrawing = (e) => {
        isDrawing = true; 
        hasSignature = true; 
        document.getElementById('sig-container').classList.remove('border-danger-custom', 'p-2');
        document.getElementById('sig-error').classList.add('d-none');
    };

    canvas.addEventListener('mousedown', (e) => { startDrawing(); [lastX, lastY] = [e.offsetX, e.offsetY]; });
    canvas.addEventListener('mousemove', (e) => { if (isDrawing) drawPath(e.offsetX, e.offsetY); });
    canvas.addEventListener('mouseup', () => isDrawing = false);
    canvas.addEventListener('mouseout', () => isDrawing = false);
    
    canvas.addEventListener('touchstart', (e) => {
        e.preventDefault();
        const touch = e.touches[0];
        const rect = canvas.getBoundingClientRect();
        startDrawing();
        [lastX, lastY] = [touch.clientX - rect.left, touch.clientY - rect.top];
    }, {passive: false});
    
    canvas.addEventListener('touchmove', (e) => {
        e.preventDefault();
        if (isDrawing) {
            const touch = e.touches[0];
            const rect = canvas.getBoundingClientRect();
            drawPath(touch.clientX - rect.left, touch.clientY - rect.top);
        }
    }, {passive: false});
    
    canvas.addEventListener('touchend', () => isDrawing = false);
    
    function drawPath(x, y) {
        ctx.beginPath(); ctx.moveTo(lastX, lastY); ctx.lineTo(x, y); ctx.stroke();
        [lastX, lastY] = [x, y];
    }
    
    function clearSignature() { 
        ctx.clearRect(0, 0, canvas.width, canvas.height); 
        hasSignature = false;
    }

    // Creates a combined image with a solid white background and a date/time stamp
    function getStampedSignature() {
        if (!hasSignature) return "";
        
        const tempCanvas = document.createElement('canvas');
        tempCanvas.width = canvas.width;
        tempCanvas.height = canvas.height;
        const tCtx = tempCanvas.getContext('2d');
        
        // 1. Fill solid white background (prevents transparent/black background issues)
        tCtx.fillStyle = "#ffffff";
        tCtx.fillRect(0, 0, tempCanvas.width, tempCanvas.height);
        
        // 2. Draw the original signature on top
        tCtx.drawImage(canvas, 0, 0);
        
        // 3. Add the digital time stamp at the bottom right
        const ratio = Math.max(window.devicePixelRatio || 1, 1);
        const now = new Date();
        const dateStr = now.toLocaleDateString();
        const timeStr = now.toLocaleTimeString();
        const timestamp = `Digitally Signed: ${dateStr} ${timeStr}`;
        
        tCtx.font = `bold ${12 * ratio}px sans-serif`;
        tCtx.fillStyle = "#64748b";
        tCtx.textAlign = "right";
        tCtx.textBaseline = "bottom";
        
        // Offset slightly from the right and bottom edges
        tCtx.fillText(timestamp, tempCanvas.width - (10 * ratio), tempCanvas.height - (10 * ratio));
        
        return tempCanvas.toDataURL();
    }

    // --- FORM SUBMISSION ---
    async function submitForm() {
        // Validate Step 4 specifically (final verify checkbox)
        if (!validateStep(4)) return;

        const btn = document.getElementById('btn-submit');
        const loader = document.getElementById('submit-loader');
        loader.style.setProperty('display', 'flex', 'important');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Submitting...';

        const payload = {
            action: 'public_save_patient',
            patient: {
                first_name: document.getElementById('p_firstname').value.toUpperCase(),
                middle_name: document.getElementById('p_middlename').value.toUpperCase(),
                last_name: document.getElementById('p_lastname').value.toUpperCase(),
                gender: document.getElementById('p_gender').value,
                dob: document.getElementById('p_dob').value,
                age: document.getElementById('p_age').value,
                address: document.getElementById('p_address').value.toUpperCase(),
                mobile: document.getElementById('p_mobile').value,
                occupation: document.getElementById('p_occupation').value.toUpperCase(),
                religion: document.getElementById('p_religion').value.toUpperCase(),
                nickname: document.getElementById('p_nickname') ? document.getElementById('p_nickname').value.toUpperCase() : '',
                email: document.getElementById('p_email').value,
                referrer: document.getElementById('p_referrer').value.toUpperCase(),
                prev_dentist: document.getElementById('p_prev_dentist').value.toUpperCase(),
                guardian_name: document.getElementById('c_guardian_name').value.toUpperCase(),
                guardian_contact: document.getElementById('c_guardian_contact').value,
                consent_date: document.getElementById('c_date').value
            },
            history: {
                q_good_health: getRadioValue('q_health'),
                q_under_treatment: getRadioValue('q_treat'),
                q_treatment_details: document.getElementById('q_treat_details').value.toUpperCase(),
                q_serious_illness: getRadioValue('q_serious'),
                q_serious_illness_details: document.getElementById('q_serious_details').value.toUpperCase(),
                q_taking_meds: getRadioValue('q_meds'),
                q_meds_details: document.getElementById('q_meds_details').value.toUpperCase(),
                q_smoker: getRadioValue('q_smoke'),
                q_alcohol_drugs: getRadioValue('q_drugs'),
                q_bleeding_problems: getRadioValue('q_bleed'),
                q_allergies: getRadioValue('q_allergies'),
                q_allergies_details: document.getElementById('q_allergies_details').value.toUpperCase(),

                // Checkboxes
                has_hbp: document.getElementById('cond_hbp').checked,
                has_low_bp: document.getElementById('cond_lbp').checked,
                has_heart_condition: document.getElementById('cond_heart').checked,
                has_diabetes: document.getElementById('cond_diabetes').checked,
                has_asthma: document.getElementById('cond_asthma').checked,
                has_hepatitis: document.getElementById('cond_liver').checked,
                has_kidney_disease: document.getElementById('cond_kidney').checked,
                has_stroke: document.getElementById('cond_stroke').checked,
                has_thyroid: document.getElementById('cond_thyroid').checked,
                has_anemia: document.getElementById('cond_anemia').checked,
                has_epilepsy: document.getElementById('cond_epilepsy').checked,
                has_tb: document.getElementById('cond_tb').checked,
                has_cancer: document.getElementById('cond_cancer').checked,
                has_arthritis: document.getElementById('cond_arthritis').checked,
                has_hiv_std: document.getElementById('cond_hiv').checked,
                has_specific_allergies: document.getElementById('cond_spec_allergies').checked,
                
                // Magic logic combining custom text and Pregnancy Condition
                other_conditions: (() => {
                    let otherText = document.getElementById('cond_other').value.toUpperCase().trim();
                    if (document.getElementById('p_gender').value === 'Female' && getRadioValue('q_pregnant') === '1') {
                        return otherText ? "PREGNANT, " + otherText : "PREGNANT";
                    }
                    return otherText;
                })()
            },
            signature: getStampedSignature() // Uses the new stamped canvas method
        };

        try {
            const res = await fetch(window.location.href.split('?')[0], { 
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            
            const result = await res.json();
            
            if (result.status === 'success') {
                loader.style.setProperty('display', 'none', 'important');
                document.getElementById('form-container').classList.add('d-none');
                document.getElementById('success-container').classList.remove('d-none');
                window.scrollTo({ top: 0, behavior: 'smooth' });
                
                // Countdown and Auto-Close Logic
                let countdown = 5;
                const counterEl = document.getElementById('countdown-timer');
                const interval = setInterval(() => {
                    countdown--;
                    counterEl.innerText = countdown;
                    if (countdown <= 0) {
                        clearInterval(interval);
                        document.getElementById('manual-close-msg').style.display = 'block';
                        window.close(); // Note: Browsers may block window.close() if tab wasn't opened by script
                    }
                }, 1000);
                
            } else {
                loader.style.setProperty('display', 'none', 'important');
                alert("Error: " + (result.error || 'Unknown server error'));
                btn.disabled = false;
                btn.innerHTML = '<i class="bi bi-send-check-fill me-2"></i> Submit Registration';
            }
        } catch (e) {
            loader.style.setProperty('display', 'none', 'important');
            alert("Connection error. Please try again.");
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-send-check-fill me-2"></i> Submit Registration';
        }
    }
    
    // Clear radio background highlights when a radio option is selected
    document.querySelectorAll('input[type=radio]').forEach(radio => {
        radio.addEventListener('change', (e) => {
            const name = e.target.name;
            const row = document.getElementById('row_' + name);
            if (row) row.classList.remove('border-danger-custom');
            const err = document.getElementById('err_' + name);
            if (err) err.classList.add('d-none');
        });
    });

    // Clear agree checkbox highlight
    document.getElementById('c_agree').addEventListener('change', (e) => {
        if(e.target.checked) {
            document.getElementById('agree-container').classList.remove('border-danger-custom');
            document.getElementById('agree-error').classList.add('d-none');
        }
    });

    // Clear verify checkbox highlight
    document.getElementById('c_verify_correct').addEventListener('change', (e) => {
        if(e.target.checked) {
            document.getElementById('verify-container').classList.remove('border-danger-custom');
            document.getElementById('verify-error').classList.add('d-none');
        }
    });

</script>

<div id="submit-loader" class="d-none" style="position:fixed;inset:0;background:rgba(255,255,255,0.92);backdrop-filter:blur(6px);z-index:9999;display:none!important;flex-direction:column;align-items:center;justify-content:center;gap:20px;">
  <div style="width:56px;height:56px;border:4px solid #e2e8f0;border-top-color:#2563eb;border-radius:50%;animation:spin 0.8s linear infinite;"></div>
  <p style="font-family:'Inter',sans-serif;font-weight:600;color:#0f172a;font-size:1rem;margin:0;">Saving your registration...</p>
  <p style="font-family:'Inter',sans-serif;color:#64748b;font-size:0.85rem;margin:0;">Please do not close this page.</p>
</div>
<style>@keyframes spin { to { transform: rotate(360deg); } }</style>

</body>
</html>