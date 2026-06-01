<?php
// db_connect.php

$db_host = '';
$db_user = '';
$db_pass = '';
$db_name = '';

// Load variables from .env file
$env_file = __DIR__ . '/.env';

if (file_exists($env_file)) {
    $lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (strpos(trim($line), '#') === 0) continue;
        if (strpos($line, '=') !== false) {
            list($name, $value) = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value);
            $value = trim($value, "\"'");
            if ($name == 'DB_HOST') $db_host = $value;
            if ($name == 'DB_USER') $db_user = $value;
            if ($name == 'DB_PASS') $db_pass = $value;
            if ($name == 'DB_NAME') $db_name = $value;
        }
    }
} else {
    // Fallback defaults
    if (empty($db_host)) { $db_host = 'localhost'; $db_user = 'root'; $db_pass = ''; $db_name = 'kai_dental'; }
}

try {
    $pdo = new PDO("mysql:host=$db_host;dbname=$db_name;charset=utf8", $db_user, $db_pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Auto-setup columns if missing (Self-healing)
    $checkCol = $pdo->query("SHOW COLUMNS FROM appointments LIKE 'appointed_by'");
    if ($checkCol->rowCount() == 0) {
        $pdo->exec("ALTER TABLE appointments ADD COLUMN appointed_by VARCHAR(100) DEFAULT 'System' AFTER status");
    }

} catch (PDOException $e) {
    die("Database Connection Failed: " . $e->getMessage());
}
?>