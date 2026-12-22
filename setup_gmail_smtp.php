<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/config.php';

$db = Database::getInstance()->getConnection();

// Gmail SMTP settings
// Replace with your Gmail email and App Password
$gmailEmail = 'your-email@gmail.com';  // CHANGE THIS
$gmailAppPassword = 'xxxx xxxx xxxx xxxx';  // CHANGE THIS - use 16-char app password

$db->prepare("UPDATE settings SET setting_val = 'smtp.gmail.com' WHERE setting_key = 'smtp_host'")->execute();
$db->prepare("UPDATE settings SET setting_val = '587' WHERE setting_key = 'smtp_port'")->execute();
$db->prepare("UPDATE settings SET setting_val = ? WHERE setting_key = 'smtp_user'")->execute([$gmailEmail]);
$db->prepare("UPDATE settings SET setting_val = ? WHERE setting_key = 'smtp_pass'")->execute([$gmailAppPassword]);
$db->prepare("UPDATE settings SET setting_val = ? WHERE setting_key = 'smtp_from_email'")->execute([$gmailEmail]);

echo "Gmail SMTP settings updated!\n\n";
echo "IMPORTANT: Edit this file and replace with your actual Gmail and App Password before running!\n";
echo "Then run: php setup_gmail_smtp.php\n";

// Show current settings
$stmt = $db->query("SELECT setting_key, setting_val FROM settings WHERE setting_key LIKE 'smtp%'");
while ($row = $stmt->fetch()) {
    echo $row['setting_key'] . ' = ' . $row['setting_val'] . "\n";
}