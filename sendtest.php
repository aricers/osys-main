<?php
const SMSMOBILE_API_KEY = '6f54d2408f5788863c1f72e7f79c68c28ec2582715378a2f';
const SMSMOBILE_ENDPOINT = 'https://api.smsmobileapi.com/sendsms/';

$status     = null;   // 'success' | 'error' | null
$statusMsg  = '';
$lastNumber = '';
$lastMessage = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $lastNumber  = isset($_POST['number'])  ? trim($_POST['number'])  : '';
    $lastMessage = isset($_POST['message']) ? trim($_POST['message']) : '';

    $cleanNumber = preg_replace('/[^0-9+]/', '', $lastNumber);

    if ($cleanNumber === '' || $lastMessage === '') {
        $status = 'error';
        $statusMsg = 'Please enter both a mobile number and a message.';
    } else {
        $payload = [
            'apikey'     => SMSMOBILE_API_KEY,
            'recipients' => $cleanNumber,
            'message'    => $lastMessage,
        ];

        $ch = curl_init(SMSMOBILE_ENDPOINT);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $rawResponse = curl_exec($ch);
        $curlError   = curl_error($ch);
        $httpCode    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($rawResponse === false) {
            $status = 'error';
            $statusMsg = 'Network error: ' . htmlspecialchars($curlError);
        } else {
            $decoded = json_decode($rawResponse, true);
            $resultBlock = isset($decoded['result']) ? $decoded['result'] : $decoded;

            $apiError = isset($resultBlock['error']) ? (string)$resultBlock['error'] : '1';
            $apiSent  = isset($resultBlock['sent'])  ? (string)$resultBlock['sent']  : '0';

            if ($apiError === '0' && $apiSent === '1') {
                $status = 'success';
                $msgId  = isset($resultBlock['message_id']) ? $resultBlock['message_id'] : '';
                $statusMsg = 'SMS sent successfully' . ($msgId ? ' (ID: ' . htmlspecialchars($msgId) . ')' : '') . '.';
                $lastNumber = '';
                $lastMessage = '';
            } else {
                $status = 'error';
                $statusMsg = 'API responded with HTTP ' . $httpCode . ': ' . htmlspecialchars($rawResponse);
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Send SMS</title>
<style>
    body { font-family: Arial, sans-serif; background: #f4f6f9; margin: 0; padding: 20px; }
    .card { max-width: 460px; margin: 40px auto; background: #fff; padding: 24px; border-radius: 10px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
    h2 { margin-top: 0; color: #333; }
    label { display: block; margin: 14px 0 6px; font-weight: 600; color: #555; }
    input[type="tel"], textarea { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 6px; font-size: 15px; box-sizing: border-box; }
    textarea { resize: vertical; min-height: 110px; }
    button { margin-top: 18px; width: 100%; padding: 12px; background: #007bff; color: #fff; border: none; border-radius: 6px; font-size: 16px; font-weight: 600; cursor: pointer; }
    button:hover { background: #0069d9; }
    button:disabled { background: #8bb7e6; cursor: not-allowed; }
    .hint { font-size: 12px; color: #888; margin-top: 6px; }
    .alert { padding: 12px; border-radius: 6px; margin-bottom: 16px; font-size: 14px; word-break: break-word; }
    .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
    .alert-error   { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }
</style>
</head>
<body>
    <div class="card">
        <h2>Send SMS</h2>

        <?php if ($status === 'success'): ?>
            <div class="alert alert-success"><?= $statusMsg ?></div>
        <?php elseif ($status === 'error'): ?>
            <div class="alert alert-error"><?= $statusMsg ?></div>
        <?php endif; ?>

        <form method="post" action="" autocomplete="off" onsubmit="document.getElementById('sendBtn').disabled=true;document.getElementById('sendBtn').textContent='Sending...';">
            <label for="number">Mobile Number</label>
            <input type="tel" id="number" name="number" placeholder="+61400000000" value="<?= htmlspecialchars($lastNumber) ?>" required>
            <div class="hint">Include country code, e.g. +61 for Australia.</div>

            <label for="message">Message</label>
            <textarea id="message" name="message" placeholder="Type your message here..." required><?= htmlspecialchars($lastMessage) ?></textarea>

            <button id="sendBtn" type="submit">Send via SMSMobileAPI</button>
        </form>
    </div>
</body>
</html>
