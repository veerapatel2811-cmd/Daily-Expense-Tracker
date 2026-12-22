<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/config.php';

$db = Database::getInstance()->getConnection();
$stmt = $db->query("SELECT setting_key, setting_val FROM settings WHERE setting_key LIKE 'smtp%'");
while ($row = $stmt->fetch()) {
    echo $row['setting_key'] . ' = ' . $row['setting_val'] . "\n";
}