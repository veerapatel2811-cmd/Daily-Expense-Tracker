<?php
/**
 * ============================================================
 * /user/logout.php
 * Secure Logout — destroys session completely
 * ============================================================
 * Security steps:
 *  1. Unset all session variables
 *  2. Delete the session cookie from the browser
 *  3. Destroy the session on the server
 *  4. Clear the "remember me" cookie
 *  5. Redirect to login
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';

// Only process logout if the user is actually logged in
if (!empty($_SESSION['user_id'])) {

    // ── Clear "remember me" from the database ────────────────
    // So the cookie can't be reused even if stolen
    try {
        $db   = Database::getInstance()->getConnection();
        $stmt = $db->prepare("UPDATE users SET remember_token = NULL WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
    } catch (PDOException $e) {
        error_log('Logout DB error: ' . $e->getMessage());
        // Continue with logout even if DB update fails
    }

    // ── Clear "remember me" cookie from the browser ──────────
    // Setting expiry to the past deletes the cookie
    if (isset($_COOKIE['remember_token'])) {
        setcookie('remember_token', '', [
            'expires'  => time() - 3600, // Past time = delete cookie
            'path'     => '/',
            'secure'   => false,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}

// ── Destroy the session completely ───────────────────────────

// Step 1: Clear all session variables from memory
$_SESSION = [];

// Step 2: Delete the session ID cookie from the browser
// (Without this, the browser still sends the old session ID)
if (ini_get('session.use_cookies')) {
    $cookieParams = session_get_cookie_params();
    setcookie(
        session_name(),             // e.g. "PHPSESSID"
        '',                         // empty value
        time() - 3600,             // expiry in the past
        $cookieParams['path'],
        $cookieParams['domain'],
        $cookieParams['secure'],
        $cookieParams['httponly']
    );
}

// Step 3: Destroy session data on the server
session_destroy();

// ── Redirect to login page ────────────────────────────────────
// Use a fresh session for the flash message
session_start();
setFlash('success', 'You have been logged out successfully.');

header('Location: ' . APP_URL . '/user/login.php');
exit;