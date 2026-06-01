<?php
// ==========================================
// CONFIGURATION
// Your Textbee credentials are securely stored here.
// They will be used automatically in the background.
// ==========================================
$apiKey = 'f94dd4a2-0d24-422d-80ff-6c3a54241af9'; 
$deviceId = '6a052c3d9b9db0a6fe619eda';

$statusMessage = '';
$statusColor = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Get form inputs (only recipient and message are needed from the user now)
    $recipient = $_POST['recipient'] ?? '';
    $message = $_POST['message'] ?? '';

    // Validate empty fields
    if (empty($recipient) || empty($message)) {
        $statusMessage = 'Please fill in all fields.';
        $statusColor = 'bg-red-100 text-red-700 border-red-400';
    } else {
        // Textbee API Endpoint Structure
        $url = "https://api.textbee.dev/api/v1/gateway/devices/" . urlencode($deviceId) . "/send-sms";

        // Create JSON payload
        $data = [
            'recipients' => [$recipient],
            'message' => $message
        ];

        // Initialize cURL
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey
        ]);

        // Execute Request
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // Handle Response
        if ($curlError) {
            $statusMessage = "Connection Error: " . htmlspecialchars($curlError);
            $statusColor = 'bg-red-100 text-red-700 border-red-400';
        } else if ($httpCode >= 200 && $httpCode < 300) {
            $statusMessage = "Success! Message added to Textbee queue.";
            $statusColor = 'bg-green-100 text-green-700 border-green-400';
            
            // Optional: Clear message field on success
            $_POST['message'] = ''; 
        } else {
            // Attempt to parse the Textbee error response properly
            $respObj = json_decode($response, true);
            $errText = $respObj['message'] ?? $respObj['error'] ?? $response;
            $statusMessage = "Error ($httpCode): " . htmlspecialchars($errText);
            $statusColor = 'bg-red-100 text-red-700 border-red-400';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Send SMS via Textbee</title>
    <!-- We're using Tailwind CSS for a modern, clean UI -->
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 flex items-center justify-center min-h-screen p-4">
    <div class="bg-white rounded-xl shadow-lg w-full max-w-md p-8 border border-gray-200">
        
        <div class="mb-6 text-center">
            <h1 class="text-2xl font-bold text-gray-800">Send SMS</h1>
            <p class="text-gray-500 text-sm mt-1">Powered by your Textbee Android Gateway</p>
        </div>

        <!-- Notification Banner -->
        <?php if ($statusMessage): ?>
            <div class="mb-6 p-4 rounded-lg border <?php echo $statusColor; ?> text-sm font-medium">
                <?php echo $statusMessage; ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="">
            <div class="space-y-4">
                
                <!-- Recipient Number -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Recipient Number</label>
                    <input type="tel" name="recipient" value="<?php echo htmlspecialchars($_POST['recipient'] ?? ''); ?>" class="w-full px-4 py-2 border rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all" placeholder="+639123456789" required>
                    <p class="text-xs text-gray-500 mt-1">Must include country code (e.g., +1 for US, +63 for PH)</p>
                </div>

                <!-- Message Body -->
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1">Message</label>
                    <textarea name="message" rows="4" class="w-full px-4 py-2 border rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none resize-none transition-all" placeholder="Type your text message here..." required><?php echo htmlspecialchars($_POST['message'] ?? ''); ?></textarea>
                </div>

                <!-- Submit Button -->
                <button type="submit" class="w-full bg-blue-600 hover:bg-blue-700 text-white font-semibold py-3 px-4 rounded-lg transition duration-200 shadow-sm">
                    Send Message
                </button>
            </div>
        </form>
    </div>
</body>
</html>