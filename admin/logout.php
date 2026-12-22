<?php
/**
 * /admin/logout.php — Destroys admin session completely
 */
require_once __DIR__ . '/../config/config.php';

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}

session_destroy();
session_start();
setFlash('success', 'You have been logged out of the admin panel.');

header('Location: ' . APP_URL . '/admin/login.php');
exit;