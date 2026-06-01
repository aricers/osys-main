<?php
/**
 * OSYS.APP - CONTRACT DASHBOARD & SIGNING PORTAL
 * A complete Single-File PHP Application.
 */

// =====================================================================================
// 0. LOAD ENVIRONMENT VARIABLES (.env)
// =====================================================================================
// Simple custom .env loader to keep this a single-file application without requiring Composer
if (file_exists(__DIR__ . '/.env')) {
    $lines = file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue; // Skip comments
        if (strpos($line, '=') !== false) {
            list($name, $value) = explode('=', $line, 2);
            $name = trim($name);
            $value = trim(trim($value), '"\''); // Remove quotes if present
            if (!array_key_exists($name, $_SERVER) && !array_key_exists($name, $_ENV)) {
                putenv(sprintf('%s=%s', $name, $value));
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
            }
        }
    }
}

// Payment QR Code (Using lh3.googleusercontent.com to bypass strict Google Drive hotlinking rules)
$qr_code_url = $_ENV['PAYMENT_QR_CODE'] ?? 'https://lh3.googleusercontent.com/d/1OHcwolRBoFLiQCKn-lWV7n8i6MZIoMc_';

// =====================================================================================
// 1. DATABASE SETUP
// =====================================================================================
$db_host = $_ENV['DB_HOST'] ?? 'localhost';
$db_name = $_ENV['DB_NAME'] ?? 'osys_contracts';
$db_user = $_ENV['DB_USER'] ?? 'root';
$db_pass = $_ENV['DB_PASS'] ?? '';

try {
    // Create DB if not exists (Requires appropriate root permissions, otherwise skip this line)
    $pdo_init = new PDO("mysql:host=$db_host", $db_user, $db_pass);
    $pdo_init->exec("CREATE DATABASE IF NOT EXISTS `$db_name`");
    
    // Connect to actual DB
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Create the contracts table
    $pdo->exec("CREATE TABLE IF NOT EXISTS contracts (
        id VARCHAR(20) PRIMARY KEY,
        client_name VARCHAR(255),
        provider VARCHAR(255),
        contract_date DATE,
        onboarding DECIMAL(10,2),
        monthly DECIMAL(10,2),
        payment_day INT,
        status VARCHAR(50) DEFAULT 'Draft',
        client_email VARCHAR(255),
        token VARCHAR(100),
        signature_data LONGTEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");

    // Create the invoices table
    $pdo->exec("CREATE TABLE IF NOT EXISTS invoices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        contract_id VARCHAR(20),
        invoice_number VARCHAR(50),
        amount_monthly DECIMAL(10,2),
        amount_onboarding DECIMAL(10,2),
        total_amount DECIMAL(10,2),
        due_date DATE,
        status VARCHAR(50) DEFAULT 'Unpaid',
        token VARCHAR(100),
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
} catch (PDOException $e) {
    die("Database Connection Failed: " . $e->getMessage());
}

// =====================================================================================
// 2. AJAX ENDPOINTS (Backend Actions)
// =====================================================================================

// Load PHPMailer if required for email sending
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
// Note: Ensure vendor/autoload.php is in the same directory, or adjust path
if (file_exists('vendor/autoload.php')) {
    require 'vendor/autoload.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // --- ACTION: SAVE DRAFT OR COMPLETE CONTRACT ---
    if ($action === 'save_contract') {
        $id = $_POST['id'];
        $is_new = ($_POST['is_new'] === 'true');
        
        $data = [
            $id,
            $_POST['clientName'],
            $_POST['provider'],
            $_POST['date'],
            $_POST['onboarding'],
            $_POST['monthly'],
            $_POST['paymentDay'],
            $_POST['status'],
            $_POST['signatureData'], // Can be empty string
            $_POST['clientEmail']
        ];

        if ($is_new) {
            $stmt = $pdo->prepare("INSERT INTO contracts (id, client_name, provider, contract_date, onboarding, monthly, payment_day, status, signature_data, client_email) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        } else {
            // Update existing
            $stmt = $pdo->prepare("UPDATE contracts SET id=?, client_name=?, provider=?, contract_date=?, onboarding=?, monthly=?, payment_day=?, status=?, signature_data=?, client_email=? WHERE id=?");
            $data[] = $id; // For the WHERE clause
        }
        
        $stmt->execute($data);
        echo json_encode(['status' => 'success', 'msg' => "Contract $id saved successfully."]);
        exit;
    }

    // --- ACTION: SEND EMAIL TO CLIENT (CONTRACT) ---
    if ($action === 'send_email') {
        $id = $_POST['id'];
        $email = $_POST['email'];
        
        // Generate secure random token
        $token = bin2hex(random_bytes(16));
        
        // Update DB with email, token, and change status to 'Sent'
        $stmt = $pdo->prepare("UPDATE contracts SET client_email=?, token=?, status='Sent' WHERE id=?");
        $stmt->execute([$email, $token, $id]);

        // Build the signing link and logo link (Dynamically uses the current server URL)
        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
        $signing_link = $protocol . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'] . "?token=" . $token;
        // Updated to use reliable Google content endpoint
        $logo_url = "https://lh3.googleusercontent.com/d/1pBQbSNjdoM6LzrwDE6AZV2SI8qZvJiQY";

        // --- PHPMailer Logic (Adapted from your snippet) ---
        if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            $mail = new PHPMailer(true);
            try {
                // == CONFIGURE YOUR SMTP CREDENTIALS HERE ==
                $mail->isSMTP();
                $mail->Host       = $_ENV['SMTP_HOST'] ?? 'smtp.gmail.com'; 
                $mail->SMTPAuth   = true;
                $mail->Username   = $_ENV['SMTP_USER'] ?? 'help@reassist.net.au'; 
                $mail->Password   = $_ENV['SMTP_PASS'] ?? 'yruh xzvn owtr nnae';            
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                $mail->Port       = $_ENV['SMTP_PORT'] ?? 587;

                $mail->setFrom($_ENV['SMTP_USER'] ?? 'help@reassist.net.au', 'OSYS Dental Management');
                $mail->addAddress($email);

                $mail->isHTML(true);
                $mail->Subject = "Action Required: Sign Your OSYS Onboarding Agreement";
                
                $mail->Body = "
                <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
                    <div style='text-align: center; margin-bottom: 20px;'>
                        <img src='{$logo_url}' alt='osys.app' style='height: 60px; margin-bottom: 15px;' onerror=\"this.style.display='none'\">
                        <h2 style='color: #2563eb; margin-top: 0;'>OSYS Dental Management</h2>
                    </div>
                    <p>Hello,</p>
                    <p>Your Service and Onboarding Agreement is ready for your review and digital signature.</p>
                    <p>Please click the secure link below to open the contract on your mobile device or computer, review the terms, and sign at the bottom.</p>
                    <div style='text-align: center; margin: 30px 0;'>
                        <a href='{$signing_link}' style='background-color: #2563eb; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;'>Review & Sign Contract</a>
                    </div>
                    <p style='font-size: 12px; color: #64748b; text-align: center;'>If the button doesn't work, copy and paste this link into your browser:<br>{$signing_link}</p>
                </div>";

                $mail->send();
                echo json_encode(['status' => 'success', 'msg' => "Email sent successfully to $email"]);
            } catch (Exception $e) {
                // Failsafe: if email fails, revert status
                $pdo->prepare("UPDATE contracts SET status='Draft' WHERE id=?")->execute([$id]);
                echo json_encode(['status' => 'error', 'msg' => "Mailer Error: {$mail->ErrorInfo}"]);
            }
        } else {
            // SIMULATION MODE: If PHPMailer isn't installed in the environment, just succeed to show the UI flow
            echo json_encode(['status' => 'success', 'msg' => "SIMULATED: Link sent to $email (PHPMailer not loaded). Link: $signing_link"]);
        }
        exit;
    }

    // --- ACTION: CLIENT SUBMITS SIGNATURE ---
    if ($action === 'submit_signature') {
        $token = $_POST['token'];
        $signature = $_POST['signatureData'];

        $stmt = $pdo->prepare("UPDATE contracts SET signature_data=?, status='Completed' WHERE token=?");
        $stmt->execute([$signature, $token]);

        echo json_encode(['status' => 'success']);
        exit;
    }

    // --- ACTION: CREATE INVOICE ---
    if ($action === 'create_invoice') {
        $contract_id = $_POST['contract_id'];
        $due_date = $_POST['due_date'];
        $amount_monthly = $_POST['amount_monthly'];
        $amount_onboarding = $_POST['amount_onboarding'];
        $total_amount = $amount_monthly + $amount_onboarding;
        
        $inv_num = 'INV-' . strtoupper(substr(uniqid(), -6));
        $token = bin2hex(random_bytes(16));

        $stmt = $pdo->prepare("INSERT INTO invoices (contract_id, invoice_number, amount_monthly, amount_onboarding, total_amount, due_date, token) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$contract_id, $inv_num, $amount_monthly, $amount_onboarding, $total_amount, $due_date, $token]);

        echo json_encode(['status' => 'success', 'msg' => "Invoice $inv_num created successfully."]);
        exit;
    }

    // --- ACTION: SEND EMAIL TO CLIENT (INVOICE) ---
    if ($action === 'send_invoice_email') {
        $invoice_id = $_POST['invoice_id'];
        
        // Fetch Invoice & Contract Data
        $stmt = $pdo->prepare("SELECT i.*, c.client_email, c.client_name FROM invoices i JOIN contracts c ON i.contract_id = c.id WHERE i.id = ?");
        $stmt->execute([$invoice_id]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);

        if(!$inv || empty($inv['client_email'])) {
            echo json_encode(['status' => 'error', 'msg' => "Client email not found."]);
            exit;
        }

        $email = $inv['client_email'];
        $token = $inv['token'];
        $inv_num = $inv['invoice_number'];
        $amount = number_format($inv['total_amount'], 2);

        $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
        $invoice_link = $protocol . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'] . "?invoice_token=" . $token;
        $logo_url = "https://lh3.googleusercontent.com/d/1pBQbSNjdoM6LzrwDE6AZV2SI8qZvJiQY";

        if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
            $mail = new PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host       = $_ENV['SMTP_HOST'] ?? 'smtp.gmail.com'; 
                $mail->SMTPAuth   = true;
                $mail->Username   = $_ENV['SMTP_USER'] ?? 'help@reassist.net.au'; 
                $mail->Password   = $_ENV['SMTP_PASS'] ?? 'yruh xzvn owtr nnae';            
                $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                $mail->Port       = $_ENV['SMTP_PORT'] ?? 587;

                $mail->setFrom($_ENV['SMTP_USER'] ?? 'help@reassist.net.au', 'OSYS Dental Management');
                $mail->addAddress($email);

                $mail->isHTML(true);
                $mail->Subject = "New Invoice $inv_num from osys.app";
                
                $mail->Body = "
                <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
                    <div style='text-align: center; margin-bottom: 20px;'>
                        <img src='{$logo_url}' alt='osys.app' style='height: 60px; margin-bottom: 15px;' onerror=\"this.style.display='none'\">
                        <h2 style='color: #2563eb; margin-top: 0;'>New Invoice Available</h2>
                    </div>
                    <p>Hello {$inv['client_name']},</p>
                    <p>A new invoice (<strong>{$inv_num}</strong>) for the amount of <strong>₱{$amount}</strong> has been generated for your account.</p>
                    <p>Please click the secure link below to view your invoice details and payment instructions.</p>
                    <div style='text-align: center; margin: 30px 0;'>
                        <a href='{$invoice_link}' style='background-color: #2563eb; color: white; padding: 12px 24px; text-decoration: none; border-radius: 6px; font-weight: bold; display: inline-block;'>View Invoice & Pay</a>
                    </div>
                </div>";

                $mail->send();
                echo json_encode(['status' => 'success', 'msg' => "Invoice emailed to $email"]);
            } catch (Exception $e) {
                echo json_encode(['status' => 'error', 'msg' => "Mailer Error: {$mail->ErrorInfo}"]);
            }
        } else {
            echo json_encode(['status' => 'success', 'msg' => "SIMULATED: Invoice sent to $email (PHPMailer not loaded). Link: $invoice_link"]);
        }
        exit;
    }

    // --- ACTION: DELETE INVOICE ---
    if ($action === 'delete_invoice') {
        $invoice_id = $_POST['invoice_id'];
        $stmt = $pdo->prepare("DELETE FROM invoices WHERE id=?");
        $stmt->execute([$invoice_id]);
        echo json_encode(['status' => 'success', 'msg' => "Invoice deleted successfully!"]);
        exit;
    }

    // --- ACTION: MARK INVOICE PAID (AND EMAIL RECEIPT) ---
    if ($action === 'mark_invoice_paid') {
        $invoice_id = $_POST['invoice_id'];
        $stmt = $pdo->prepare("UPDATE invoices SET status='Paid' WHERE id=?");
        $stmt->execute([$invoice_id]);

        // Fetch invoice details to email receipt
        $stmt_fetch = $pdo->prepare("SELECT i.*, c.client_email, c.client_name FROM invoices i JOIN contracts c ON i.contract_id = c.id WHERE i.id = ?");
        $stmt_fetch->execute([$invoice_id]);
        $inv = $stmt_fetch->fetch(PDO::FETCH_ASSOC);

        $email_msg = "";

        if ($inv && !empty($inv['client_email'])) {
            $email = $inv['client_email'];
            $inv_num = $inv['invoice_number'];
            $amount = number_format($inv['total_amount'], 2);
            $logo_url = "https://lh3.googleusercontent.com/d/1pBQbSNjdoM6LzrwDE6AZV2SI8qZvJiQY";

            if (class_exists('PHPMailer\PHPMailer\PHPMailer')) {
                $mail = new PHPMailer(true);
                try {
                    $mail->isSMTP();
                    $mail->Host       = $_ENV['SMTP_HOST'] ?? 'smtp.gmail.com'; 
                    $mail->SMTPAuth   = true;
                    $mail->Username   = $_ENV['SMTP_USER'] ?? 'help@reassist.net.au'; 
                    $mail->Password   = $_ENV['SMTP_PASS'] ?? 'yruh xzvn owtr nnae';            
                    $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
                    $mail->Port       = $_ENV['SMTP_PORT'] ?? 587;

                    $mail->setFrom($_ENV['SMTP_USER'] ?? 'help@reassist.net.au', 'OSYS Dental Management');
                    $mail->addAddress($email);

                    $mail->isHTML(true);
                    $mail->Subject = "Payment Received - Invoice {$inv_num}";
                    
                    $mail->Body = "
                    <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 8px;'>
                        <div style='text-align: center; margin-bottom: 20px;'>
                            <img src='{$logo_url}' alt='osys.app' style='height: 60px; margin-bottom: 15px;' onerror=\"this.style.display='none'\">
                            <h2 style='color: #10b981; margin-top: 0;'>Payment Received!</h2>
                        </div>
                        <p>Hello {$inv['client_name']},</p>
                        <p>We have successfully received your payment of <strong>₱{$amount}</strong> for Invoice <strong>{$inv_num}</strong>.</p>
                        <p>Thank you for your prompt payment! If you have any questions, please feel free to contact us.</p>
                        <div style='text-align: center; margin-top: 30px; font-size: 12px; color: #64748b;'>
                            <p>OSYS Dental Management System</p>
                        </div>
                    </div>";

                    $mail->send();
                    $email_msg = " & Receipt emailed";
                } catch (Exception $e) {
                    $email_msg = " (Receipt failed to send)";
                }
            } else {
                $email_msg = " (Receipt simulation)";
            }
        }

        echo json_encode(['status' => 'success', 'msg' => "Invoice marked as Paid{$email_msg}!"]);
        exit;
    }
}


// =====================================================================================
// 3. ROUTING & DATA FETCHING
// =====================================================================================

// Simple ordinal helper for PHP matching JS
function getOrdinalNum($number) {
    $ends = array('th','st','nd','rd','th','th','th','th','th','th');
    if ((($number % 100) >= 11) && (($number%100) <= 13)) return $number. 'th';
    else return $number. $ends[$number % 10];
}

$is_client_view = false;
$is_invoice_view = false;
$client_contract = null;
$client_invoice = null;

// ROUTE 1: CLIENT INVOICE VIEW
if (isset($_GET['invoice_token']) && !empty($_GET['invoice_token'])) {
    $stmt = $pdo->prepare("SELECT i.*, c.client_name, c.client_email FROM invoices i JOIN contracts c ON i.contract_id = c.id WHERE i.token = ? LIMIT 1");
    $stmt->execute([$_GET['invoice_token']]);
    $client_invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($client_invoice) {
        $is_invoice_view = true;
    } else {
        die("Invalid or expired invoice link.");
    }
} 
// ROUTE 2: CLIENT CONTRACT SIGNING VIEW
else if (isset($_GET['token']) && !empty($_GET['token'])) {
    $stmt = $pdo->prepare("SELECT * FROM contracts WHERE token = ? LIMIT 1");
    $stmt->execute([$_GET['token']]);
    $client_contract = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($client_contract) {
        $is_client_view = true;
    } else {
        die("Invalid or expired contract link.");
    }
} 
// ROUTE 3: ADMIN DASHBOARD
else {
    $stmt = $pdo->query("SELECT * FROM contracts ORDER BY created_at DESC");
    $all_contracts = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->query("SELECT * FROM invoices ORDER BY created_at DESC");
    $all_invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>osys.app - System</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        /* Custom print styles to ONLY show the paper */
        @media print {
            html, body { background-color: white !important; height: auto !important; overflow: visible !important; display: block !important; }
            #app-sidebar, #view-dashboard, #view-clients, #form-sidebar, .print-hidden-nav, .print-hidden { display: none !important; }
            #main-layout { flex-direction: column !important; display: block !important; }
            #view-generator, #invoice-container { display: block !important; width: 100% !important; height: auto !important; overflow: visible !important; padding: 0 !important; margin:0 !important; }
            #main-content { width: 100% !important; max-width: 100% !important; height: auto !important; overflow: visible !important; display: block !important; padding: 0 !important; margin: 0 !important; background-color: white !important; }
            #preview-container, #invoice-paper { width: 100% !important; max-width: 100% !important; margin: 0 !important; box-shadow: none !important; min-height: auto !important; padding: 0 !important; border: none !important;}
            .print\:block { display: block !important; }
        }
        .contract-paper { font-family: 'Times New Roman', Times, serif; }
        ::-webkit-scrollbar { width: 6px; height: 6px; }
        ::-webkit-scrollbar-track { background: transparent; }
        ::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        ::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
        
        .toast { transition: opacity 0.3s ease, transform 0.3s ease; transform: translateY(100%); opacity: 0; }
        .toast.show { transform: translateY(0); opacity: 1; }

        /* Prevent zooming and scrolling while signing */
        .touch-pad { touch-action: none; }
    </style>
</head>
<body class="bg-slate-100 h-screen overflow-hidden text-slate-800 font-sans">

<?php if ($is_invoice_view): ?>
    <!-- ===================================================================================== -->
    <!-- CLIENT MOBILE INVOICE VIEW -->
    <!-- ===================================================================================== -->
    <div class="h-full w-full overflow-y-auto bg-slate-50 p-4 pb-12 block" id="invoice-container">
        
        <div class="flex justify-end max-w-2xl mx-auto mb-4 print-hidden">
            <button onclick="window.print()" class="bg-slate-800 hover:bg-slate-900 text-white px-4 py-2 rounded-lg shadow font-medium text-sm transition">
                <i class="bi bi-printer"></i> Print Invoice
            </button>
        </div>

        <div id="invoice-paper" class="w-full max-w-2xl mx-auto bg-white rounded-xl shadow-xl overflow-hidden border border-slate-200">
            
            <!-- Invoice Header -->
            <div class="p-8 border-b border-slate-200 flex justify-between items-center bg-white">
                <div>
                    <img src="https://lh3.googleusercontent.com/d/1pBQbSNjdoM6LzrwDE6AZV2SI8qZvJiQY" alt="osys.app" class="h-12 mb-2" onerror="this.style.display='none'" referrerpolicy="no-referrer">
                    <h2 class="font-bold text-xl text-blue-600">OSYS</h2>
                    <p class="text-sm text-slate-500">Dental Mangement Software</p>
                </div>
                <div class="text-right">
                    <h1 class="text-3xl font-light text-slate-400 mb-1">INVOICE</h1>
                    <p class="font-bold text-slate-800"><?php echo htmlspecialchars($client_invoice['invoice_number']); ?></p>
                </div>
            </div>

            <!-- Invoice Details -->
            <div class="p-8 bg-slate-50 border-b border-slate-200 flex justify-between items-start">
                <div>
                    <p class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-1">Billed To</p>
                    <p class="font-bold text-lg text-slate-800"><?php echo htmlspecialchars($client_invoice['client_name']); ?></p>
                    <p class="text-sm text-slate-600"><?php echo htmlspecialchars($client_invoice['client_email']); ?></p>
                </div>
                <div class="text-right">
                    <div class="mb-2">
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-1">Date Issued</p>
                        <p class="text-sm font-medium text-slate-800"><?php echo date('M d, Y', strtotime($client_invoice['created_at'])); ?></p>
                    </div>
                    <div>
                        <p class="text-xs font-bold text-slate-400 uppercase tracking-wider mb-1">Due Date</p>
                        <p class="text-sm font-bold text-red-600"><?php echo date('M d, Y', strtotime($client_invoice['due_date'])); ?></p>
                    </div>
                </div>
            </div>

            <!-- Line Items -->
            <div class="p-8">
                <table class="w-full text-left">
                    <thead>
                        <tr class="border-b-2 border-slate-800 text-sm">
                            <th class="pb-3 font-bold text-slate-700">Description</th>
                            <th class="pb-3 font-bold text-slate-700 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm border-b border-slate-200">
                        <tr class="border-b border-slate-100">
                            <td class="py-4 text-slate-800 font-medium">Monthly System Subscription</td>
                            <td class="py-4 text-right text-slate-600">₱<?php echo number_format($client_invoice['amount_monthly'], 2); ?></td>
                        </tr>
                        <?php if ($client_invoice['amount_onboarding'] > 0): ?>
                        <tr>
                            <td class="py-4 text-slate-800 font-medium">One-time Onboarding & Setup Fee</td>
                            <td class="py-4 text-right text-slate-600">₱<?php echo number_format($client_invoice['amount_onboarding'], 2); ?></td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td class="pt-6 pb-2 text-right font-bold text-slate-700 uppercase tracking-wider text-sm">Total Due</td>
                            <td class="pt-6 pb-2 text-right font-bold text-2xl text-blue-600">₱<?php echo number_format($client_invoice['total_amount'], 2); ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <!-- Payment Instructions / QR -->
            <div class="bg-slate-800 text-white p-8 print-hidden">
                <div class="flex flex-col md:flex-row items-center gap-8 justify-center">
                    <?php if ($client_invoice['status'] === 'Paid'): ?>
                        <div class="text-center w-full">
                            <div class="w-16 h-16 bg-emerald-500 rounded-full flex items-center justify-center mx-auto mb-4 text-white">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path></svg>
                            </div>
                            <h3 class="text-2xl font-bold text-emerald-400 mb-2">Invoice Paid</h3>
                            <p class="text-slate-300">Thank you for your payment.</p>
                        </div>
                    <?php else: ?>
                        <div class="flex-1 text-center md:text-left">
                            <h3 class="text-xl font-bold mb-2 text-blue-300">Payment Instructions</h3>
                            <p class="text-slate-300 text-sm leading-relaxed mb-4">Please scan the QR code to proceed with payment via your mobile banking app or e-wallet.</p>
                            <span class="inline-block bg-amber-500 text-white text-xs font-bold px-3 py-1 rounded uppercase tracking-wider">Awaiting Payment</span>
                        </div>
                        <div class="bg-white p-3 rounded-xl">
                            <!-- Added referrerpolicy="no-referrer" to fix Google Drive hotlink blocking -->
                            <img src="<?php echo htmlspecialchars($qr_code_url); ?>" alt="Payment QR Code" class="w-40 h-40 object-cover" referrerpolicy="no-referrer">
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

<?php elseif ($is_client_view): ?>
    <!-- ===================================================================================== -->
    <!-- CLIENT MOBILE SIGNING PORTAL -->
    <!-- ===================================================================================== -->
    
    <div class="h-full w-full overflow-y-auto bg-slate-50 p-4 pb-12 block">
        
        <?php if ($client_contract['status'] === 'Completed'): ?>
            <!-- Already Signed State -->
            <div id="success-card" class="w-full max-w-md mx-auto bg-white rounded-2xl shadow-lg p-8 text-center mt-12 border border-slate-200">
                <div class="w-20 h-20 bg-emerald-100 rounded-full flex items-center justify-center mx-auto mb-6 text-emerald-500">
                    <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"></path></svg>
                </div>
                <h2 class="text-2xl font-bold text-slate-800 mb-2">Contract Completed</h2>
                <p class="text-slate-500 mb-6">Thank you, <?php echo htmlspecialchars($client_contract['client_name']); ?>. Your digital signature has been recorded successfully.</p>
                <div class="p-4 bg-slate-50 rounded-lg text-sm text-slate-600 font-mono border border-slate-200 mb-6">
                    ID: <?php echo htmlspecialchars($client_contract['id']); ?>
                </div>

                <button onclick="document.getElementById('success-card').classList.add('hidden'); document.getElementById('signed-document').classList.remove('hidden');" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-3 rounded-xl shadow transition flex justify-center items-center gap-2">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                    View Signed Document
                </button>
            </div>

            <!-- Read-Only Signed Document View -->
            <div id="signed-document" class="w-full max-w-2xl mx-auto bg-white rounded-2xl shadow-xl overflow-hidden mt-4 border border-slate-200 hidden">
                <div class="bg-emerald-600 p-6 md:p-8 text-center text-white print-hidden">
                    <h1 class="text-2xl font-bold uppercase tracking-wider">Service Agreement</h1>
                    <p class="text-emerald-100 text-sm mt-2">OSYS Dental Management - SIGNED</p>
                </div>

                <div class="p-6 md:p-10 text-justify text-sm md:text-base leading-relaxed space-y-6 contract-paper border-b border-slate-200">
                    <p>This Service and Onboarding Agreement is made effective as of <strong class="underline decoration-slate-300"><?php echo date('F j, Y', strtotime($client_contract['contract_date'])); ?></strong>, by and between <strong>OSYS Dental Management System</strong> ("Provider"), and <strong class="underline decoration-slate-300"><?php echo htmlspecialchars($client_contract['client_name']); ?></strong> ("Client").</p>

                    <div>
                        <h2 class="font-bold text-lg mb-2">1. Term of Agreement</h2>
                        <p>This Agreement shall commence on the effective date written above and shall continue for a default period of <strong>One (1) Year</strong>. Unless terminated earlier in accordance with the provisions herein, this Agreement will automatically renew under mutually agreed terms.</p>
                    </div>

                    <div>
                        <h2 class="font-bold text-lg mb-2">2. Financial Terms</h2>
                        <ul class="list-disc pl-6 mt-2 space-y-2">
                            <li><strong>Monthly Subscription:</strong> ₱<span class="font-bold"><?php echo number_format($client_contract['monthly'], 2); ?></span> per month, payable on the <strong><?php echo getOrdinalNum($client_contract['payment_day']); ?></strong> of every month.</li>
                        </ul>
                    </div>

                    <div>
                        <h2 class="font-bold text-lg mb-2">3. Onboarding & Implementation</h2>
                        <p>The Client shall pay a one-time <strong>Onboarding Fee of ₱<span class="font-bold"><?php echo number_format($client_contract['onboarding'], 2); ?></span></strong>. This fee is allocated in a 50-50 structure:</p>
                        <ul class="list-disc pl-6 mt-2 space-y-2">
                            <li><strong>50% (₱<?php echo number_format($client_contract['onboarding']/2, 2); ?>)</strong> - Digital Infrastructure (App/Site).</li>
                            <li><strong>50% (₱<?php echo number_format($client_contract['onboarding']/2, 2); ?>)</strong> - Training & System Integration.</li>
                        </ul>
                    </div>
                </div>

                <div class="p-6 md:p-8 bg-slate-50">
                    <h3 class="font-bold text-slate-800 text-lg mb-4">Digital Signature</h3>
                    <div class="bg-white border border-slate-200 rounded-xl w-full p-4 shadow-sm flex flex-col items-center justify-center">
                        <img src="<?php echo $client_contract['signature_data']; ?>" class="max-h-48 object-contain" alt="Client Signature">
                        <div class="border-t border-slate-200 w-3/4 mt-4 pt-2 text-center text-xs text-slate-500 uppercase tracking-widest font-semibold">
                            <?php echo htmlspecialchars($client_contract['client_name']); ?>
                        </div>
                    </div>
                    <button onclick="window.print()" class="mt-6 w-full bg-slate-800 hover:bg-slate-900 text-white font-bold py-3 rounded-xl transition print-hidden">Print Document</button>
                </div>
            </div>

        <?php else: ?>
            <!-- Signing State -->
            <div class="w-full max-w-2xl mx-auto bg-white rounded-2xl shadow-xl overflow-hidden mt-4 border border-slate-200">
                
                <!-- Mobile Contract Header -->
                <div class="bg-blue-600 p-6 md:p-8 text-center text-white">
                    <img src="https://lh3.googleusercontent.com/d/1pBQbSNjdoM6LzrwDE6AZV2SI8qZvJiQY" alt="osys.app" class="h-10 mx-auto mb-2" onerror="this.style.display='none'" referrerpolicy="no-referrer">
                    <h1 class="text-2xl font-bold uppercase tracking-wider">Service Agreement</h1>
                    <p class="text-blue-100 text-sm mt-2">OSYS Dental Management</p>
                </div>

                <!-- Mobile Contract Content -->
                <div class="p-6 md:p-10 text-justify text-sm md:text-base leading-relaxed space-y-6 contract-paper border-b border-slate-200">
                    <p>This Service and Onboarding Agreement is made effective as of <strong class="underline decoration-slate-300"><?php echo date('F j, Y', strtotime($client_contract['contract_date'])); ?></strong>, by and between <strong>OSYS Dental Management System</strong> ("Provider"), and <strong class="underline decoration-slate-300"><?php echo htmlspecialchars($client_contract['client_name']); ?></strong> ("Client").</p>

                    <div>
                        <h2 class="font-bold text-lg mb-2">1. Term of Agreement</h2>
                        <p>This Agreement shall commence on the effective date written above and shall continue for a default period of <strong>One (1) Year</strong>. Unless terminated earlier in accordance with the provisions herein, this Agreement will automatically renew under mutually agreed terms.</p>
                    </div>

                    <div>
                        <h2 class="font-bold text-lg mb-2">2. Financial Terms</h2>
                        <ul class="list-disc pl-6 mt-2 space-y-2">
                            <li><strong>Monthly Subscription:</strong> ₱<span class="font-bold"><?php echo number_format($client_contract['monthly'], 2); ?></span> per month, payable on the <strong><?php echo getOrdinalNum($client_contract['payment_day']); ?></strong> of every month.</li>
                        </ul>
                    </div>

                    <div>
                        <h2 class="font-bold text-lg mb-2">3. Onboarding & Implementation</h2>
                        <p>The Client shall pay a one-time <strong>Onboarding Fee of ₱<span class="font-bold"><?php echo number_format($client_contract['onboarding'], 2); ?></span></strong>. This fee is allocated in a 50-50 structure:</p>
                        <ul class="list-disc pl-6 mt-2 space-y-2">
                            <li><strong>50% (₱<?php echo number_format($client_contract['onboarding']/2, 2); ?>)</strong> - Digital Infrastructure (App/Site).</li>
                            <li><strong>50% (₱<?php echo number_format($client_contract['onboarding']/2, 2); ?>)</strong> - Training & System Integration.</li>
                        </ul>
                    </div>
                </div>

                <!-- Mobile Signature Area (Redesigned with unbreakable height) -->
                <div class="p-6 md:p-8 bg-slate-50">
                    <h3 class="font-bold text-slate-800 text-lg mb-2">Digital Signature Required</h3>
                    <p class="text-sm text-slate-500 mb-6">By signing below, you agree to the terms outlined in this document. Please use your finger or stylus to sign inside the box below.</p>
                    
                    <!-- Fixed height via Tailwind (h-64 = 256px), absolute canvas inside to prevent squishing -->
                    <div class="bg-white border-2 border-dashed border-blue-400 rounded-xl w-full h-64 relative touch-pad shadow-inner overflow-hidden flex items-center justify-center">
                        <div class="absolute inset-0 pointer-events-none flex flex-col items-center justify-center text-slate-400" id="mob-sig-placeholder">
                            <svg class="w-8 h-8 mb-2 opacity-50" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path></svg>
                            <span class="font-medium text-sm">Draw signature here</span>
                        </div>
                        <canvas id="client-signature-pad" class="w-full h-full relative z-10 cursor-crosshair"></canvas>
                    </div>
                    
                    <div class="flex justify-end mt-3 mb-6">
                        <button onclick="clearClientSignature()" class="text-sm font-semibold text-red-500 hover:text-red-700 bg-red-50 px-4 py-2 rounded-lg transition border border-red-100">
                            Clear Signature
                        </button>
                    </div>

                    <button onclick="submitClientSignature('<?php echo htmlspecialchars($client_contract['token']); ?>')" class="w-full bg-blue-600 hover:bg-blue-700 active:bg-blue-800 text-white font-bold py-4 rounded-xl shadow-lg transition text-lg flex justify-center items-center gap-2">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                        I Agree & Complete Document
                    </button>
                </div>
            </div>

            <script>
                // Client Signature Pad Logic
                const canvas = document.getElementById('client-signature-pad');
                const ctx = canvas.getContext('2d', { willReadFrequently: true });
                let isDrawing = false;

                function resizeCanvas() {
                    const rect = canvas.parentElement.getBoundingClientRect();
                    canvas.width = rect.width;
                    canvas.height = rect.height;
                    ctx.strokeStyle = '#1e3a8a'; // Darker blue ink
                    ctx.lineWidth = 3;
                    ctx.lineCap = 'round';
                    ctx.lineJoin = 'round';
                }
                
                // Need a slight delay on mobile browsers to ensure layout is done before getting dimensions
                setTimeout(resizeCanvas, 100);
                window.addEventListener('resize', resizeCanvas);

                // Touch Events specifically optimized for mobile
                canvas.addEventListener('touchstart', (e) => {
                    e.preventDefault(); 
                    document.getElementById('mob-sig-placeholder').style.display = 'none';
                    isDrawing = true;
                    draw(e.touches[0]);
                }, { passive: false });

                canvas.addEventListener('touchmove', (e) => {
                    e.preventDefault();
                    draw(e.touches[0]);
                }, { passive: false });

                canvas.addEventListener('touchend', () => {
                    isDrawing = false;
                    ctx.beginPath();
                });

                // Mouse fallbacks
                canvas.addEventListener('mousedown', (e) => {
                    document.getElementById('mob-sig-placeholder').style.display = 'none';
                    isDrawing = true;
                    draw(e);
                });
                canvas.addEventListener('mousemove', draw);
                canvas.addEventListener('mouseup', () => { isDrawing = false; ctx.beginPath(); });
                canvas.addEventListener('mouseleave', () => { isDrawing = false; ctx.beginPath(); });

                function draw(e) {
                    if (!isDrawing) return;
                    const rect = canvas.getBoundingClientRect();
                    const scaleX = canvas.width / rect.width;
                    const scaleY = canvas.height / rect.height;
                    const x = (e.clientX - rect.left) * scaleX;
                    const y = (e.clientY - rect.top) * scaleY;
                    ctx.lineTo(x, y);
                    ctx.stroke();
                    ctx.beginPath();
                    ctx.moveTo(x, y);
                }

                function clearClientSignature() {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    document.getElementById('mob-sig-placeholder').style.display = 'flex';
                }

                function isSignatureBlank() {
                    const blank = document.createElement('canvas');
                    blank.width = canvas.width;
                    blank.height = canvas.height;
                    return canvas.toDataURL() === blank.toDataURL();
                }

                function submitClientSignature(token) {
                    if (isSignatureBlank()) {
                        alert("Please draw your signature in the box before submitting.");
                        return;
                    }

                    const signatureData = canvas.toDataURL();
                    const formData = new URLSearchParams();
                    formData.append('action', 'submit_signature');
                    formData.append('token', token);
                    formData.append('signatureData', signatureData);

                    // Provide visual feedback on the button while saving
                    const btn = event.currentTarget;
                    const originalHtml = btn.innerHTML;
                    btn.innerHTML = '<span class="animate-spin mr-2">⟳</span> Saving...';
                    btn.disabled = true;

                    fetch(window.location.href, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: formData.toString()
                    })
                    .then(res => res.json())
                    .then(data => {
                        if(data.status === 'success') {
                            window.location.reload(); // Reloads to show the "Completed" thank you screen
                        } else {
                            alert("Error saving signature. Please try again.");
                            btn.innerHTML = originalHtml;
                            btn.disabled = false;
                        }
                    })
                    .catch(err => {
                        alert("Network error. Please try again.");
                        btn.innerHTML = originalHtml;
                        btn.disabled = false;
                    });
                }
            </script>
        <?php endif; ?>
    </div>

<?php else: ?>
    <!-- ===================================================================================== -->
    <!-- ADMIN DASHBOARD -->
    <!-- ===================================================================================== -->
    <div id="main-layout" class="flex h-full w-full">
        <!-- Global App Sidebar -->
        <nav id="app-sidebar" class="w-20 bg-slate-900 flex flex-col items-center py-6 shadow-2xl z-20 shrink-0">
            <div class="mb-8 w-12 h-12 bg-blue-600 rounded-xl flex items-center justify-center text-white font-bold text-xl shadow-lg">
                O
            </div>
            
            <div class="flex flex-col gap-4 w-full px-3">
                <button onclick="switchView('dashboard')" class="nav-btn active group relative flex justify-center p-3 rounded-xl hover:bg-slate-800 transition text-blue-400" id="nav-dashboard">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"></path></svg>
                    <span class="absolute left-16 bg-slate-800 text-white text-xs px-2 py-1 rounded opacity-0 group-hover:opacity-100 pointer-events-none transition whitespace-nowrap z-50">Contracts</span>
                </button>

                <!-- NEW: Existing Clients Tab -->
                <button onclick="switchView('clients')" class="nav-btn group relative flex justify-center p-3 rounded-xl hover:bg-slate-800 transition text-slate-400" id="nav-clients">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path></svg>
                    <span class="absolute left-16 bg-slate-800 text-white text-xs px-2 py-1 rounded opacity-0 group-hover:opacity-100 pointer-events-none transition whitespace-nowrap z-50">Existing Clients</span>
                </button>
                
                <button onclick="createNewContract()" class="nav-btn group relative flex justify-center p-3 rounded-xl hover:bg-slate-800 transition text-slate-400" id="nav-generator">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    <span class="absolute left-16 bg-slate-800 text-white text-xs px-2 py-1 rounded opacity-0 group-hover:opacity-100 pointer-events-none transition whitespace-nowrap z-50">New Contract</span>
                </button>
            </div>
            <div class="mt-auto">
                <div class="w-10 h-10 rounded-full bg-slate-700 flex items-center justify-center text-slate-300 border border-slate-600">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                </div>
            </div>
        </nav>

        <!-- View 1: Dashboard (Contracts) -->
        <div id="view-dashboard" class="flex-1 flex flex-col h-full overflow-y-auto w-full p-8 hidden">
            <header class="mb-8 flex justify-between items-end">
                <div>
                    <h1 class="text-3xl font-bold text-slate-800">Contracts Dashboard</h1>
                    <p class="text-slate-500 mt-1">Manage and track your OSYS client onboarding agreements.</p>
                </div>
                <button onclick="createNewContract()" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-lg font-medium shadow-md transition flex items-center gap-2">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path></svg>
                    Create Contract
                </button>
            </header>

            <!-- Metrics Cards -->
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                <div class="bg-white p-6 rounded-xl border border-slate-200 shadow-sm">
                    <p class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Total Contracts</p>
                    <h2 class="text-3xl font-bold text-slate-800" id="metric-total">0</h2>
                </div>
                <div class="bg-white p-6 rounded-xl border border-slate-200 shadow-sm">
                    <p class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Total Onboarding Rev.</p>
                    <h2 class="text-3xl font-bold text-emerald-600" id="metric-onboarding">₱0.00</h2>
                </div>
                <div class="bg-white p-6 rounded-xl border border-slate-200 shadow-sm">
                    <p class="text-sm font-semibold text-slate-500 uppercase tracking-wider mb-1">Monthly MRR</p>
                    <h2 class="text-3xl font-bold text-blue-600" id="metric-mrr">₱0.00</h2>
                </div>
            </div>

            <!-- Contracts Table -->
            <div class="bg-white rounded-xl border border-slate-200 shadow-sm flex-1 flex flex-col overflow-hidden">
                <div class="p-5 border-b border-slate-200 flex justify-between items-center bg-slate-50">
                    <h3 class="font-bold text-slate-700">Recent Contracts</h3>
                    <div class="relative">
                        <input type="text" id="searchInput" placeholder="Search clients..." class="pl-9 pr-4 py-2 border border-slate-300 rounded-md text-sm focus:ring-2 focus:ring-blue-500 outline-none w-64" onkeyup="renderTable()">
                        <svg class="w-4 h-4 text-slate-400 absolute left-3 top-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    </div>
                </div>
                <div class="overflow-x-auto flex-1">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wider border-b border-slate-200">
                                <th class="p-4 font-medium">ID</th>
                                <th class="p-4 font-medium">Client / Clinic Name</th>
                                <th class="p-4 font-medium">Date</th>
                                <th class="p-4 font-medium text-right">Onboarding</th>
                                <th class="p-4 font-medium text-right">Monthly</th>
                                <th class="p-4 font-medium">Status</th>
                                <th class="p-4 font-medium text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="contracts-tbody" class="divide-y divide-slate-100 text-sm text-slate-700">
                            <!-- Populated by JS -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- NEW: View 3: Existing Clients -->
        <div id="view-clients" class="flex-1 flex flex-col h-full overflow-y-auto w-full p-8 hidden">
            <header class="mb-8">
                <h1 class="text-3xl font-bold text-slate-800">Existing Clients</h1>
                <p class="text-slate-500 mt-1">Manage billing and invoices for clients with completed contracts.</p>
            </header>

            <div class="bg-white rounded-xl border border-slate-200 shadow-sm flex-1 flex flex-col overflow-hidden">
                <div class="p-5 border-b border-slate-200 bg-slate-50">
                    <h3 class="font-bold text-slate-700">Existing Clients List</h3>
                </div>
                <div class="overflow-x-auto flex-1">
                    <table class="w-full text-left border-collapse">
                        <thead>
                            <tr class="bg-slate-50 text-slate-500 text-xs uppercase tracking-wider border-b border-slate-200">
                                <th class="p-4 font-medium">Contract ID</th>
                                <th class="p-4 font-medium">Client Name</th>
                                <th class="p-4 font-medium">Email</th>
                                <th class="p-4 font-medium text-right">Monthly Due</th>
                                <th class="p-4 font-medium text-center">Pay Day</th>
                                <th class="p-4 font-medium text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody id="clients-tbody" class="divide-y divide-slate-100 text-sm text-slate-700">
                            <!-- Populated by JS (Only shows status: Completed) -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- View 2: Generator/Editor -->
        <div id="view-generator" class="flex-1 flex h-full overflow-hidden w-full relative">
            
            <!-- READ-ONLY ACTION BAR (Hidden by default, shown in view mode) -->
            <div id="readonly-action-bar" class="absolute top-6 right-8 hidden z-50 print-hidden flex gap-3">
                <button onclick="switchView('dashboard')" class="bg-slate-800 hover:bg-slate-900 text-white px-5 py-2.5 rounded-lg shadow-lg font-bold transition flex items-center gap-2 text-sm">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"></path></svg>
                    Back to Dashboard
                </button>
                <button onclick="window.print()" class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2.5 rounded-lg shadow-lg font-bold transition flex items-center gap-2 text-sm">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                    Print PDF
                </button>
            </div>

            <!-- Sidebar / Input Form -->
            <div id="form-sidebar" class="w-[380px] bg-white shadow-[4px_0_24px_rgba(0,0,0,0.05)] z-10 flex flex-col h-full overflow-y-auto border-r border-slate-200 shrink-0 transition-all duration-300">
                <div class="p-5 bg-slate-50 border-b border-slate-200 flex justify-between items-center sticky top-0 z-20">
                    <h2 class="text-lg font-bold text-slate-800" id="editor-title">New Contract</h2>
                    <span id="editor-status" class="px-2 py-1 rounded text-xs font-semibold bg-slate-200 text-slate-600 uppercase tracking-wider">Draft</span>
                </div>

                <div class="p-6 flex-1 space-y-5">
                    <input type="hidden" id="contractId">
                    <input type="hidden" id="isNewRecord" value="true">
                    
                    <div>
                        <label class="block text-sm font-semibold text-slate-700 mb-1">Client / Clinic Name <span class="text-red-500">*</span></label>
                        <input type="text" id="inputName" placeholder="E.G., DR. JANE SMITH DENTAL CLINIC" class="w-full px-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition uppercase text-sm" oninput="this.value = this.value.toUpperCase(); updatePreview()">
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-slate-700 mb-1">Client Email Address <span class="text-red-500">*</span></label>
                        <input type="email" id="inputEmail" placeholder="client@clinic.com" class="w-full px-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition text-sm">
                    </div>
                    
                    <div>
                        <label class="block text-sm font-semibold text-slate-700 mb-1">Provider Signatory</label>
                        <select id="inputProvider" class="w-full px-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition text-sm" onchange="updatePreview()">
                            <option value="Ariel Cernardo">Ariel Cernardo</option>
                            <option value="Remegio Aloda Jr.">Remegio Aloda Jr.</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-sm font-semibold text-slate-700 mb-1">Contract Date</label>
                        <input type="date" id="inputDate" class="w-full px-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition text-sm" oninput="updatePreview()">
                    </div>

                    <div class="border-t border-slate-200 pt-5 mt-2">
                        <h3 class="text-xs font-bold text-blue-600 uppercase tracking-wider mb-4">Financial Terms</h3>
                        
                        <div class="space-y-4">
                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-1">Onboarding Fee (₱)</label>
                                <div class="relative">
                                    <span class="absolute left-3 top-2 text-slate-400">₱</span>
                                    <input type="number" id="inputOnboarding" placeholder="0.00" class="w-full pl-8 pr-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition text-sm" oninput="updatePreview()">
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-1">Monthly Due (₱)</label>
                                <div class="relative">
                                    <span class="absolute left-3 top-2 text-slate-400">₱</span>
                                    <input type="number" id="inputMonthly" placeholder="0.00" class="w-full pl-8 pr-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition text-sm" oninput="updatePreview()">
                                </div>
                            </div>

                            <div>
                                <label class="block text-sm font-semibold text-slate-700 mb-1">Payment Day of Month</label>
                                <input type="number" id="inputPaymentDay" placeholder="e.g. 1" min="1" max="31" value="1" class="w-full px-4 py-2 bg-slate-50 border border-slate-300 rounded-md focus:ring-2 focus:ring-blue-500 focus:bg-white outline-none transition text-sm" oninput="updatePreview()">
                            </div>
                        </div>
                    </div>

                    <!-- Email Sending Section -->
                    <div id="email-section" class="border-t border-slate-200 pt-5 mt-2 hidden">
                        <h3 class="text-xs font-bold text-amber-500 uppercase tracking-wider mb-3">Send to Client for Signature</h3>
                        <div>
                            <button onclick="sendEmailToClient()" id="btnSendEmail" class="w-full bg-amber-500 hover:bg-amber-600 text-white font-semibold py-2 px-4 rounded-md transition flex justify-center items-center gap-2 text-sm shadow-sm">
                                <i class="bi bi-envelope"></i> Send Signing Link
                            </button>
                        </div>
                    </div>
                </div>

                <div class="p-5 bg-white border-t border-slate-200 space-y-3 sticky bottom-0 z-20 shadow-[0_-4px_10px_rgba(0,0,0,0.02)]">
                    <button onclick="saveContract('Completed')" class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-semibold py-2.5 px-4 rounded-md shadow transition flex justify-center items-center gap-2 text-sm">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                        Manual Override: Complete
                    </button>
                    <div class="grid grid-cols-2 gap-3">
                        <button onclick="saveContract('Draft')" class="w-full bg-white border border-slate-300 hover:bg-slate-50 text-slate-700 font-semibold py-2 px-4 rounded-md transition flex justify-center items-center gap-2 text-sm">
                            Save Draft
                        </button>
                        <button onclick="window.print()" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-semibold py-2 px-4 rounded-md transition flex justify-center items-center gap-2 text-sm shadow-sm">
                            Print / PDF
                        </button>
                    </div>
                </div>
            </div>

            <!-- Main Content / Contract Preview -->
            <div id="main-content" class="flex-1 h-full overflow-y-auto p-8 flex justify-center bg-slate-200">
                
                <!-- The Paper -->
                <div id="preview-container" class="bg-white contract-paper text-black w-full max-w-[800px] shadow-xl p-12 min-h-[1056px] relative flex flex-col my-auto border border-slate-300 transition-all duration-300">
                    
                    <div class="text-center mb-8 border-b-2 border-slate-800 pb-6">
                        <img src="https://lh3.googleusercontent.com/d/1pBQbSNjdoM6LzrwDE6AZV2SI8qZvJiQY" alt="osys.app" class="h-24 mx-auto mb-4" onerror="this.style.display='none'" referrerpolicy="no-referrer">
                        <h1 class="text-2xl font-bold uppercase tracking-widest">Service & Onboarding Agreement</h1>
                        <p class="text-xs mt-2 text-slate-600 font-sans tracking-wide">OSYS Dental Management System</p>
                    </div>

                    <div class="text-justify leading-relaxed space-y-6 text-[15px]">
                        <p>This Service and Onboarding Agreement ("Agreement") is made effective as of <strong id="prevDate" class="underline decoration-slate-300">[Date]</strong>, by and between <strong>OSYS Dental Management System</strong> ("Provider"), and <strong id="prevName" class="underline decoration-slate-300">[Client Name]</strong> ("Client").</p>

                        <div>
                            <h2 class="font-bold text-lg mb-1">1. Term of Agreement</h2>
                            <p>This Agreement shall commence on the effective date written above and shall continue for a default period of <strong>One (1) Year</strong>. Unless terminated earlier in accordance with the provisions herein, this Agreement will automatically renew under mutually agreed terms.</p>
                        </div>

                        <div>
                            <h2 class="font-bold text-lg mb-1">2. Financial Terms & Compensation</h2>
                            <p>The Client agrees to compensate the Provider for the software platform and associated services as outlined below:</p>
                            <ul class="list-disc pl-8 mt-2 space-y-1">
                                <li><strong>Monthly Subscription Due:</strong> ₱<span id="prevMonthly" class="font-bold">0.00</span> per month, payable on the <strong id="prevPaymentDay">1st</strong> of every calendar month for continued platform access, maintenance, and support.</li>
                            </ul>
                        </div>

                        <div>
                            <h2 class="font-bold text-lg mb-1">3. Onboarding & Implementation Clause</h2>
                            <p>To ensure successful integration of the OSYS Dental Management System, the Client shall pay a one-time <strong>Onboarding Fee of ₱<span id="prevOnboarding" class="font-bold">0.00</span></strong>. This fee is strictly allocated in a 50-50 structure as follows:</p>
                            <ul class="list-disc pl-8 mt-2 space-y-1">
                                <li><strong>50% (₱<span id="prevHalf1">0.00</span>) - Digital Infrastructure:</strong> Dedicated strictly to the design, development, and deployment of the Client’s customized clinic website and mobile application.</li>
                                <li><strong>50% (₱<span id="prevHalf2">0.00</span>) - Training & Integration:</strong> Dedicated strictly to comprehensive system training for the Client and their staff to ensure mastery of the management platform.</li>
                            </ul>
                        </div>

                        <div>
                            <h2 class="font-bold text-lg mb-1">4. Service Expectations</h2>
                            <p>The Provider agrees to maintain the osys.app software, ensure reasonable uptime, and provide technical support during standard business hours. The Client agrees to provide necessary cooperation and assets for the timely creation of their website and application.</p>
                        </div>
                    </div>

                    <!-- Signatures -->
                    <div class="mt-12 pt-8 border-t border-slate-300 grid grid-cols-2 gap-12 mb-8">
                        
                        <!-- Provider Signature -->
                        <div>
                            <p class="font-bold mb-12">For the Provider:</p>
                            <div class="border-b border-black mb-2 relative h-8"></div>
                            <p class="text-sm mt-1" id="prevProviderName">Ariel Cernardo</p>
                            <p class="text-sm mt-1 text-slate-600">Date: <span class="providerDate">__________</span></p>
                        </div>

                        <!-- Client Signature -->
                        <div>
                            <p class="font-bold mb-4">For the Client:</p>
                            <div class="border border-slate-300 rounded bg-slate-50 mb-2 relative print-hidden h-20 w-full group">
                                <canvas id="signature-pad" class="w-full h-full cursor-crosshair touch-none absolute inset-0"></canvas>
                                <button id="clear-sig-btn" onclick="clearSignature()" class="absolute top-1 right-1 text-[10px] bg-slate-200 hover:bg-slate-300 px-1.5 py-0.5 rounded text-slate-600 transition opacity-0 group-hover:opacity-100 z-10">Clear</button>
                                <div class="absolute inset-0 pointer-events-none flex items-center justify-center text-slate-300 text-xs" id="sig-placeholder">Sign Here</div>
                            </div>
                            <!-- For Printed Page -->
                            <div class="border-b border-black hidden print:block h-8 mb-2"></div>
                            
                            <p class="font-bold uppercase" id="sigName">[CLIENT NAME]</p>
                            <p class="text-sm">Authorized Signatory</p>
                            <p class="text-sm mt-1 text-slate-600">Date: <span class="clientDate">__________</span></p>
                        </div>

                    </div>

                    <!-- Footer -->
                    <div class="mt-auto w-full text-center text-[10px] text-slate-400 font-sans print:text-black">
                        Generated via osys.app Contract System | Document ID: <span id="doc-id-footer">Draft</span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Invoice Management Modal -->
    <div id="invoice-modal" class="fixed inset-0 bg-slate-900 bg-opacity-50 z-50 hidden flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-4xl flex flex-col max-h-[90vh]">
            <div class="p-6 border-b border-slate-200 flex justify-between items-center bg-slate-50 rounded-t-2xl">
                <div>
                    <h2 class="text-xl font-bold text-slate-800">Manage Invoices</h2>
                    <p class="text-sm text-slate-500" id="inv-modal-client-name">Client Name</p>
                </div>
                <button onclick="closeInvoiceModal()" class="text-slate-400 hover:text-slate-600 bg-white border border-slate-200 rounded p-1">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
            
            <div class="flex-1 overflow-y-auto p-6 flex flex-col md:flex-row gap-6">
                <!-- Left: Create New Invoice -->
                <div class="w-full md:w-1/3 bg-slate-50 border border-slate-200 rounded-xl p-5 h-fit">
                    <h3 class="font-bold text-slate-700 mb-4 border-b border-slate-200 pb-2">Generate Invoice</h3>
                    
                    <input type="hidden" id="inv-contract-id">
                    <input type="hidden" id="inv-base-monthly">
                    <input type="hidden" id="inv-base-onboarding">

                    <div class="space-y-4">
                        <div>
                            <label class="block text-sm font-semibold text-slate-700 mb-1">Due Date</label>
                            <input type="date" id="inv-due-date" class="w-full px-3 py-2 border border-slate-300 rounded text-sm">
                        </div>

                        <div class="bg-white p-3 rounded border border-slate-200 space-y-2">
                            <div class="flex justify-between text-sm">
                                <span class="text-slate-600">Monthly Subs.</span>
                                <span class="font-semibold" id="inv-lbl-monthly">₱0.00</span>
                            </div>
                            
                            <div class="flex items-start gap-2 pt-2 border-t border-slate-100">
                                <input type="checkbox" id="inv-inc-onboarding" class="mt-1" onchange="calcInvoiceTotal()">
                                <div>
                                    <label for="inv-inc-onboarding" class="text-sm font-semibold text-slate-700 cursor-pointer">Include Onboarding Fee</label>
                                    <p class="text-xs text-slate-500" id="inv-lbl-onboarding">₱0.00</p>
                                </div>
                            </div>
                        </div>

                        <div class="flex justify-between items-center pt-2">
                            <span class="font-bold text-slate-700">Total Invoice:</span>
                            <span class="font-bold text-lg text-blue-600" id="inv-lbl-total">₱0.00</span>
                        </div>

                        <button onclick="createInvoice()" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-bold py-2 rounded shadow transition text-sm">
                            Generate & Save
                        </button>
                    </div>
                </div>

                <!-- Right: Invoice History -->
                <div class="w-full md:w-2/3">
                    <h3 class="font-bold text-slate-700 mb-4 border-b border-slate-200 pb-2">Invoice History</h3>
                    <div class="overflow-x-auto border border-slate-200 rounded-xl">
                        <table class="w-full text-left text-sm">
                            <thead class="bg-slate-50 border-b border-slate-200 text-slate-600">
                                <tr>
                                    <th class="p-3 font-semibold">Inv #</th>
                                    <th class="p-3 font-semibold">Due Date</th>
                                    <th class="p-3 font-semibold text-right">Amount</th>
                                    <th class="p-3 font-semibold text-center">Status</th>
                                    <th class="p-3 font-semibold text-right">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="invoice-history-tbody" class="divide-y divide-slate-100">
                                <!-- Populated by JS -->
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Toast Notification -->
    <div id="toast" class="toast fixed bottom-4 right-4 bg-slate-800 text-white px-4 py-3 rounded shadow-lg z-50 flex items-center gap-2 pointer-events-none">
        <svg class="w-5 h-5 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
        <span id="toast-msg">Success!</span>
    </div>

    <script>
        // Load initial data from PHP DB
        let contracts = <?php echo json_encode($all_contracts ?? []); ?>;
        let invoices = <?php echo json_encode($all_invoices ?? []); ?>;
        let currentView = 'dashboard';
        let isViewMode = false; // Tracks if we are just "viewing" a completed contract

        // --- Core Application Logic ---
        function switchView(view) {
            currentView = view;
            document.getElementById('view-dashboard').classList.add('hidden');
            document.getElementById('view-generator').classList.add('hidden');
            document.getElementById('view-clients').classList.add('hidden');
            
            document.getElementById('nav-dashboard').classList.remove('text-blue-400', 'bg-slate-800');
            document.getElementById('nav-dashboard').classList.add('text-slate-400');
            document.getElementById('nav-generator').classList.remove('text-blue-400', 'bg-slate-800');
            document.getElementById('nav-generator').classList.add('text-slate-400');
            document.getElementById('nav-clients').classList.remove('text-blue-400', 'bg-slate-800');
            document.getElementById('nav-clients').classList.add('text-slate-400');

            if(view === 'dashboard') {
                isViewMode = false;
                document.getElementById('view-dashboard').classList.remove('hidden');
                document.getElementById('nav-dashboard').classList.add('text-blue-400', 'bg-slate-800');
                document.getElementById('nav-dashboard').classList.remove('text-slate-400');
                renderTable();
                updateMetrics();
            } else if (view === 'clients') {
                isViewMode = false;
                document.getElementById('view-clients').classList.remove('hidden');
                document.getElementById('nav-clients').classList.add('text-blue-400', 'bg-slate-800');
                document.getElementById('nav-clients').classList.remove('text-slate-400');
                renderClientsTable();
            } else {
                document.getElementById('view-generator').classList.remove('hidden');
                document.getElementById('nav-generator').classList.add('text-blue-400', 'bg-slate-800');
                document.getElementById('nav-generator').classList.remove('text-slate-400');
                setTimeout(resizeCanvas, 50); 
            }
        }

        function createNewContract() {
            isViewMode = false;
            document.getElementById('form-sidebar').classList.remove('hidden');
            document.getElementById('signature-pad').style.pointerEvents = 'auto';
            document.getElementById('clear-sig-btn').classList.remove('hidden');
            document.getElementById('readonly-action-bar').classList.add('hidden');

            document.getElementById('contractId').value = '';
            document.getElementById('isNewRecord').value = 'true';
            document.getElementById('inputName').value = '';
            document.getElementById('inputEmail').value = '';
            document.getElementById('inputProvider').value = 'Ariel Cernardo';
            document.getElementById('inputDate').value = new Date().toISOString().split('T')[0];
            document.getElementById('inputOnboarding').value = '';
            document.getElementById('inputMonthly').value = '';
            document.getElementById('inputPaymentDay').value = '1';
            
            document.getElementById('editor-title').innerText = 'New Contract';
            document.getElementById('email-section').classList.add('hidden'); // Hide email section on new
            
            setStatusUI('Draft');
            document.getElementById('doc-id-footer').innerText = 'Draft';

            clearSignature();
            updatePreview();
            switchView('generator');
        }

        function editContract(id) {
            const contract = contracts.find(c => c.id === id);
            if(!contract) return;

            // Ensure editor components are visible if not in view mode
            if (!isViewMode) {
                document.getElementById('form-sidebar').classList.remove('hidden');
                document.getElementById('signature-pad').style.pointerEvents = 'auto';
                document.getElementById('clear-sig-btn').classList.remove('hidden');
                document.getElementById('readonly-action-bar').classList.add('hidden');
            }

            document.getElementById('contractId').value = contract.id;
            document.getElementById('isNewRecord').value = 'false';
            document.getElementById('inputName').value = contract.client_name;
            document.getElementById('inputEmail').value = contract.client_email || '';
            document.getElementById('inputProvider').value = contract.provider;
            document.getElementById('inputDate').value = contract.contract_date;
            document.getElementById('inputOnboarding').value = contract.onboarding;
            document.getElementById('inputMonthly').value = contract.monthly;
            document.getElementById('inputPaymentDay').value = contract.payment_day;
            
            document.getElementById('editor-title').innerText = `Edit: ${contract.id}`;
            document.getElementById('doc-id-footer').innerText = contract.id;

            // Show email section only if it's already saved
            document.getElementById('email-section').classList.remove('hidden');

            setStatusUI(contract.status);

            clearSignature();
            if(contract.signature_data) {
                const img = new Image();
                img.onload = function() {
                    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
                    document.getElementById('sig-placeholder').style.display = 'none';
                };
                img.src = contract.signature_data;
            }

            updatePreview();
            switchView('generator');
        }

        // New function specifically for viewing a completed contract in full-screen mode
        function viewContract(id) {
            isViewMode = true;
            document.getElementById('form-sidebar').classList.add('hidden');
            document.getElementById('signature-pad').style.pointerEvents = 'none';
            document.getElementById('clear-sig-btn').classList.add('hidden');
            document.getElementById('readonly-action-bar').classList.remove('hidden');
            editContract(id);
        }

        function setStatusUI(status) {
            const statusEl = document.getElementById('editor-status');
            statusEl.innerText = status;
            if(status === 'Completed') {
                statusEl.className = 'px-2 py-1 rounded text-xs font-semibold bg-emerald-100 text-emerald-700 uppercase tracking-wider';
            } else if (status === 'Sent') {
                statusEl.className = 'px-2 py-1 rounded text-xs font-semibold bg-amber-100 text-amber-700 uppercase tracking-wider';
            } else {
                statusEl.className = 'px-2 py-1 rounded text-xs font-semibold bg-slate-200 text-slate-600 uppercase tracking-wider';
            }
        }

        function saveContract(statusOverride = null) {
            const nameEl = document.getElementById('inputName');
            const emailEl = document.getElementById('inputEmail');
            
            if(!nameEl.value.trim()) { alert("Client Name is required."); nameEl.focus(); return; }
            if(!emailEl.value.trim()) { alert("Client Email is required."); emailEl.focus(); return; }

            let id = document.getElementById('contractId').value;
            let isNew = document.getElementById('isNewRecord').value === 'true';
            
            if (isNew) {
                id = `OSYS-${Math.floor(1000 + Math.random() * 9000)}`;
                document.getElementById('contractId').value = id;
            }

            const currentStatus = document.getElementById('editor-status').innerText;
            const finalStatus = statusOverride || currentStatus;
            
            const sigData = isSignatureBlank() ? '' : canvas.toDataURL();

            const formData = new URLSearchParams();
            formData.append('action', 'save_contract');
            formData.append('id', id);
            formData.append('is_new', isNew);
            formData.append('clientName', nameEl.value.trim().toUpperCase());
            formData.append('clientEmail', emailEl.value.trim());
            formData.append('provider', document.getElementById('inputProvider').value);
            formData.append('date', document.getElementById('inputDate').value);
            formData.append('onboarding', document.getElementById('inputOnboarding').value || 0);
            formData.append('monthly', document.getElementById('inputMonthly').value || 0);
            formData.append('paymentDay', document.getElementById('inputPaymentDay').value || 1);
            formData.append('status', finalStatus);
            formData.append('signatureData', sigData);

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    showToast(data.msg);
                    setTimeout(() => window.location.reload(), 1000); // Reload to fetch fresh DB data
                }
            });
        }

        function sendEmailToClient() {
            const id = document.getElementById('contractId').value;
            const email = document.getElementById('inputEmail').value;
            
            if (!id) { alert("Please save the contract as a draft first."); return; }
            if (!email) { alert("Please enter the client's email address."); document.getElementById('inputEmail').focus(); return; }

            const btn = document.getElementById('btnSendEmail');
            btn.innerHTML = 'Sending...';
            btn.disabled = true;

            const formData = new URLSearchParams();
            formData.append('action', 'send_email');
            formData.append('id', id);
            formData.append('email', email);

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    showToast("Email sent! Status updated to Sent.");
                    setTimeout(() => window.location.reload(), 1500);
                } else {
                    alert("Failed to send: " + data.msg);
                    btn.innerHTML = 'Send Signing Link';
                    btn.disabled = false;
                }
            });
        }

        // --- CLIENTS & INVOICES LOGIC ---
        
        function renderClientsTable() {
            const tbody = document.getElementById('clients-tbody');
            tbody.innerHTML = '';
            
            // Only show completed contracts (they are now Existing Clients)
            const existingClients = contracts.filter(c => c.status === 'Completed');

            if(existingClients.length === 0) {
                tbody.innerHTML = `<tr><td colspan="6" class="p-8 text-center text-slate-400">No existing clients found. (Complete a contract first)</td></tr>`;
                return;
            }

            existingClients.forEach(c => {
                const tr = document.createElement('tr');
                tr.className = 'hover:bg-slate-50 border-b border-slate-100 transition';
                tr.innerHTML = `
                    <td class="p-4 font-medium text-slate-800">${c.id}</td>
                    <td class="p-4 font-semibold text-slate-700">
                        ${c.client_name}
                        <span class="ml-2 inline-block px-2 py-0.5 bg-emerald-100 text-emerald-700 text-[10px] uppercase tracking-wider rounded-full font-bold align-middle">Existing</span>
                    </td>
                    <td class="p-4">${c.client_email}</td>
                    <td class="p-4 text-right font-medium text-blue-600">₱${formatMoney(c.monthly)}</td>
                    <td class="p-4 text-center">Every ${getOrdinalNumJS(parseInt(c.payment_day))}</td>
                    <td class="p-4 text-right">
                        <button onclick="openInvoiceModal('${c.id}')" class="text-white hover:bg-slate-700 bg-slate-800 font-semibold text-sm px-4 py-1.5 rounded transition">Manage Invoices</button>
                    </td>
                `;
                tbody.appendChild(tr);
            });
        }

        function openInvoiceModal(contractId) {
            const contract = contracts.find(c => c.id === contractId);
            if(!contract) return;

            document.getElementById('inv-modal-client-name').innerText = contract.client_name + ' (' + contract.id + ')';
            document.getElementById('inv-contract-id').value = contract.id;
            
            const monthly = parseFloat(contract.monthly || 0);
            const onboarding = parseFloat(contract.onboarding || 0);
            
            document.getElementById('inv-base-monthly').value = monthly;
            document.getElementById('inv-base-onboarding').value = onboarding;
            
            document.getElementById('inv-lbl-monthly').innerText = '₱' + formatMoney(monthly);
            document.getElementById('inv-lbl-onboarding').innerText = '₱' + formatMoney(onboarding);
            
            // Set default due date to next occurrence of their payment day
            const today = new Date();
            let dueMonth = today.getMonth();
            let dueYear = today.getFullYear();
            if (today.getDate() > contract.payment_day) {
                dueMonth++;
                if (dueMonth > 11) { dueMonth = 0; dueYear++; }
            }
            const d = new Date(dueYear, dueMonth, contract.payment_day);
            document.getElementById('inv-due-date').value = d.toISOString().split('T')[0];
            
            // Uncheck onboarding by default, but disable if it's 0
            const incCb = document.getElementById('inv-inc-onboarding');
            incCb.checked = false;
            incCb.disabled = (onboarding === 0);

            calcInvoiceTotal();
            renderInvoiceHistory(contractId);

            document.getElementById('invoice-modal').classList.remove('hidden');
        }

        function closeInvoiceModal() {
            document.getElementById('invoice-modal').classList.add('hidden');
        }

        function calcInvoiceTotal() {
            const monthly = parseFloat(document.getElementById('inv-base-monthly').value || 0);
            const incOnboarding = document.getElementById('inv-inc-onboarding').checked;
            const onboarding = incOnboarding ? parseFloat(document.getElementById('inv-base-onboarding').value || 0) : 0;
            
            document.getElementById('inv-lbl-total').innerText = '₱' + formatMoney(monthly + onboarding);
        }

        function renderInvoiceHistory(contractId) {
            const tbody = document.getElementById('invoice-history-tbody');
            tbody.innerHTML = '';
            
            const clientInvoices = invoices.filter(i => i.contract_id === contractId);
            
            if(clientInvoices.length === 0) {
                tbody.innerHTML = `<tr><td colspan="5" class="p-4 text-center text-slate-400 text-sm">No invoices generated for this client yet.</td></tr>`;
                return;
            }

            clientInvoices.forEach(inv => {
                const isPaid = inv.status === 'Paid';
                const statusClass = isPaid ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700';
                
                let actions = `<a href="?invoice_token=${inv.token}" target="_blank" class="text-blue-600 hover:underline mr-2">View</a>`;
                
                if (!isPaid) {
                    actions += `
                        <button onclick="sendInvoiceEmail(${inv.id}, this)" class="text-amber-600 hover:underline mr-2">Email</button>
                        <button onclick="markInvoicePaid(${inv.id})" class="text-emerald-600 hover:underline font-bold">Mark Paid</button>
                        <button onclick="deleteInvoice(${inv.id})" class="text-red-500 hover:underline ml-2">Delete</button>
                    `;
                }

                const tr = document.createElement('tr');
                tr.innerHTML = `
                    <td class="p-3 font-medium">${inv.invoice_number}</td>
                    <td class="p-3">${new Date(inv.due_date).toLocaleDateString()}</td>
                    <td class="p-3 text-right font-medium">₱${formatMoney(inv.total_amount)}</td>
                    <td class="p-3 text-center"><span class="px-2 py-0.5 rounded text-xs font-medium ${statusClass}">${inv.status}</span></td>
                    <td class="p-3 text-right">${actions}</td>
                `;
                tbody.appendChild(tr);
            });
        }

        function createInvoice() {
            const contractId = document.getElementById('inv-contract-id').value;
            const dueDate = document.getElementById('inv-due-date').value;
            const monthly = document.getElementById('inv-base-monthly').value;
            const incOnboarding = document.getElementById('inv-inc-onboarding').checked;
            const onboarding = incOnboarding ? document.getElementById('inv-base-onboarding').value : 0;

            if(!dueDate) { alert("Please select a due date."); return; }

            const formData = new URLSearchParams();
            formData.append('action', 'create_invoice');
            formData.append('contract_id', contractId);
            formData.append('due_date', dueDate);
            formData.append('amount_monthly', monthly);
            formData.append('amount_onboarding', onboarding);

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    showToast(data.msg);
                    setTimeout(() => window.location.reload(), 1000);
                }
            });
        }

        function sendInvoiceEmail(invoiceId, btn) {
            btn.innerText = 'Sending...';
            btn.disabled = true;

            const formData = new URLSearchParams();
            formData.append('action', 'send_invoice_email');
            formData.append('invoice_id', invoiceId);

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    showToast("Invoice Email sent!");
                    btn.innerText = 'Sent';
                } else {
                    alert("Failed to send: " + data.msg);
                    btn.innerText = 'Email';
                    btn.disabled = false;
                }
            });
        }

        function markInvoicePaid(invoiceId) {
            if(!confirm("Are you sure you want to mark this invoice as Paid? This will trigger a payment confirmation email.")) return;

            const formData = new URLSearchParams();
            formData.append('action', 'mark_invoice_paid');
            formData.append('invoice_id', invoiceId);

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    showToast(data.msg);
                    setTimeout(() => window.location.reload(), 1500); // Increased timeout to ensure toast is read
                }
            });
        }

        function deleteInvoice(invoiceId) {
            if(!confirm("Are you sure you want to completely delete this invoice? This action cannot be undone.")) return;

            const formData = new URLSearchParams();
            formData.append('action', 'delete_invoice');
            formData.append('invoice_id', invoiceId);

            fetch(window.location.href, {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            })
            .then(res => res.json())
            .then(data => {
                if(data.status === 'success') {
                    showToast(data.msg);
                    setTimeout(() => window.location.reload(), 500);
                }
            });
        }

        function showToast(msg) {
            const toast = document.getElementById('toast');
            document.getElementById('toast-msg').innerText = msg;
            toast.classList.add('show');
            setTimeout(() => toast.classList.remove('show'), 3000);
        }

        // --- Dashboard Render Logic ---
        function renderTable() {
            const tbody = document.getElementById('contracts-tbody');
            const search = document.getElementById('searchInput').value.toLowerCase();
            
            tbody.innerHTML = '';
            
            const filtered = contracts.filter(c => 
                c.client_name.toLowerCase().includes(search) || 
                c.id.toLowerCase().includes(search)
            );

            if(filtered.length === 0) {
                tbody.innerHTML = `<tr><td colspan="7" class="p-8 text-center text-slate-400">No contracts found.</td></tr>`;
                return;
            }

            filtered.forEach(c => {
                let statusClass = 'bg-slate-100 text-slate-700';
                if(c.status === 'Completed') statusClass = 'bg-emerald-100 text-emerald-700';
                if(c.status === 'Sent') statusClass = 'bg-amber-100 text-amber-700';

                // Change "Edit" to "View" if completed
                const actionHtml = c.status === 'Completed' 
                    ? `<button onclick="viewContract('${c.id}')" class="text-emerald-700 hover:bg-emerald-100 bg-emerald-50 border border-emerald-200 font-semibold text-sm px-3 py-1 rounded transition">View Document</button>`
                    : `${c.status === 'Sent' ? `<a href="?token=${c.token}" target="_blank" class="text-amber-600 hover:text-amber-800 font-medium text-sm mr-3" title="Simulate Client View">Simulate</a>` : ''}
                       <button onclick="editContract('${c.id}')" class="text-blue-700 hover:bg-blue-100 bg-blue-50 border border-blue-200 font-semibold text-sm px-4 py-1 rounded transition">Edit</button>`;

                const tr = document.createElement('tr');
                tr.className = 'hover:bg-slate-50 border-b border-slate-100 transition';
                tr.innerHTML = `
                    <td class="p-4 font-medium text-slate-800">${c.id}</td>
                    <td class="p-4 font-semibold text-slate-700 truncate max-w-[200px]">${c.client_name}</td>
                    <td class="p-4">${new Date(c.contract_date).toLocaleDateString()}</td>
                    <td class="p-4 text-right">₱${formatMoney(c.onboarding)}</td>
                    <td class="p-4 text-right">₱${formatMoney(c.monthly)}</td>
                    <td class="p-4"><span class="px-2 py-1 rounded text-xs font-medium ${statusClass}">${c.status}</span></td>
                    <td class="p-4 text-right">
                        ${actionHtml}
                    </td>
                `;
                tbody.appendChild(tr);
            });
        }

        function updateMetrics() {
            const total = contracts.length;
            const onboardingSum = contracts.reduce((sum, c) => sum + parseFloat(c.onboarding || 0), 0);
            const monthlySum = contracts.reduce((sum, c) => sum + parseFloat(c.monthly || 0), 0);

            document.getElementById('metric-total').innerText = total;
            document.getElementById('metric-onboarding').innerText = `₱${formatMoney(onboardingSum)}`;
            document.getElementById('metric-mrr').innerText = `₱${formatMoney(monthlySum)}`;
        }

        // --- Generator Preview Logic ---
        const formatMoney = (amount) => Number(amount).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        // getOrdinalNum is natively defined in PHP for this app, but redefining for JS use
        const getOrdinalNumJS = (n) => { const s = ["th", "st", "nd", "rd"]; const v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]); };

        function updatePreview() {
            const name = document.getElementById('inputName').value || "[CLIENT NAME]";
            const provider = document.getElementById('inputProvider').value;
            const date = document.getElementById('inputDate').value;
            const onboarding = document.getElementById('inputOnboarding').value || 0;
            const monthly = document.getElementById('inputMonthly').value || 0;
            const paymentDay = document.getElementById('inputPaymentDay').value || 1;

            const formattedDate = date ? new Date(date).toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' }) : "[Date]";

            document.getElementById('prevName').innerText = name;
            document.getElementById('sigName').innerText = name;
            document.getElementById('prevProviderName').innerText = provider;
            document.getElementById('prevDate').innerText = formattedDate;
            
            document.querySelectorAll('.providerDate, .clientDate').forEach(el => el.innerText = formattedDate);

            document.getElementById('prevMonthly').innerText = formatMoney(monthly);
            document.getElementById('prevOnboarding').innerText = formatMoney(onboarding);
            document.getElementById('prevPaymentDay').innerText = getOrdinalNumJS(parseInt(paymentDay));

            const half = onboarding / 2;
            document.getElementById('prevHalf1').innerText = formatMoney(half);
            document.getElementById('prevHalf2').innerText = formatMoney(half);
        }

        // --- Signature Pad Logic (Admin Editor) ---
        const canvas = document.getElementById('signature-pad');
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        let isDrawing = false;

        function resizeCanvas() {
            const rect = canvas.parentElement.getBoundingClientRect();
            if(rect.width === 0) return;
            canvas.width = rect.width;
            canvas.height = rect.height;
            ctx.strokeStyle = '#000000';
            ctx.lineWidth = 2;
            ctx.lineCap = 'round';
            ctx.lineJoin = 'round';
        }

        window.addEventListener('resize', () => { if(currentView === 'generator') resizeCanvas(); });
        canvas.addEventListener('mousedown', startPosition);
        canvas.addEventListener('mouseup', endPosition);
        canvas.addEventListener('mouseleave', endPosition);
        canvas.addEventListener('mousemove', draw);

        canvas.addEventListener('touchstart', (e) => { e.preventDefault(); canvas.dispatchEvent(new MouseEvent("mousedown", {clientX: e.touches[0].clientX, clientY: e.touches[0].clientY})); }, { passive: false });
        canvas.addEventListener('touchend', (e) => { e.preventDefault(); canvas.dispatchEvent(new MouseEvent("mouseup", {})); }, { passive: false });
        canvas.addEventListener('touchmove', (e) => { e.preventDefault(); canvas.dispatchEvent(new MouseEvent("mousemove", {clientX: e.touches[0].clientX, clientY: e.touches[0].clientY})); }, { passive: false });

        function startPosition(e) { isDrawing = true; document.getElementById('sig-placeholder').style.display = 'none'; draw(e); }
        function endPosition() { isDrawing = false; ctx.beginPath(); }
        function draw(e) {
            if (!isDrawing) return;
            const rect = canvas.getBoundingClientRect();
            const scaleX = canvas.width / rect.width;
            const scaleY = canvas.height / rect.height;
            const x = (e.clientX - rect.left) * scaleX;
            const y = (e.clientY - rect.top) * scaleY;
            ctx.lineTo(x, y); ctx.stroke(); ctx.beginPath(); ctx.moveTo(x, y);
        }

        function clearSignature() {
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            document.getElementById('sig-placeholder').style.display = 'flex';
        }

        function isSignatureBlank() {
            const blank = document.createElement('canvas');
            blank.width = canvas.width; blank.height = canvas.height;
            return canvas.toDataURL() === blank.toDataURL();
        }

        // --- Initialization ---
        document.getElementById('inputDate').value = new Date().toISOString().split('T')[0];
        switchView('dashboard');
        
        // Background init canvas
        document.getElementById('view-generator').classList.remove('hidden');
        resizeCanvas();
        document.getElementById('view-generator').classList.add('hidden');

    </script>
<?php endif; ?>
</body>
</html>