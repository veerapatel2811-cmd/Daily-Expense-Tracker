<?php
/**
 * ============================================================
 * /config/config.php
 * Global application configuration and helper functions
 * ============================================================
 * Include this at the top of every PHP page:
 *
 *   require_once __DIR__ . '/../config/config.php';
 * ============================================================
 */

// Load the database connection
require_once __DIR__ . '/database.php';

// ── Session configuration ─────────────────────────────────────
// Must be called BEFORE session_start()
ini_set('session.cookie_httponly', 1);  // JS cannot access session cookie
ini_set('session.cookie_secure',   0);  // Set to 1 if using HTTPS
ini_set('session.use_strict_mode', 1);  // Prevents session fixation attacks
ini_set('session.gc_maxlifetime',  1800); // Session expires after 30 minutes

// Start the session if not already started
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// ── Timezone ──────────────────────────────────────────────────
date_default_timezone_set('Asia/Kolkata');


// ── Currency ──────────────────────────────────────────────────
define('CURRENCY', '₹');


// ── Upload directories ────────────────────────────────────────
define('UPLOAD_BILLS',  APP_ROOT . '/uploads/bills/');
define('UPLOAD_LOGOS',  APP_ROOT . '/uploads/logos/');
define('MAX_FILE_SIZE', 5 * 1024 * 1024); // 5 MB max upload size


// ============================================================
// HELPER FUNCTIONS
// Used throughout the project for common tasks
// ============================================================

/**
 * Sanitize output — always use this when printing user data to HTML
 * Prevents XSS (Cross-Site Scripting) attacks
 *
 * Example: echo sanitize($user['name']);
 *
 * @param  string $data
 * @return string
 */
function sanitize(string $data): string
{
    return htmlspecialchars(trim($data), ENT_QUOTES, 'UTF-8');
}


/**
 * Redirect to a URL and stop execution
 *
 * Example: redirect('login.php');
 *
 * @param  string $url
 * @return void
 */
function redirect(string $url): void
{
    header('Location: ' . APP_URL . '/' . ltrim($url, '/'));
    exit;
}


/**
 * Check if a user is logged in
 * If not, redirect them to the login page
 *
 * Call this at the top of every protected user page
 *
 * @return void
 */
function requireUserLogin(): void
{
    if (empty($_SESSION['user_id'])) {
        redirect('user/login.php');
    }
}


/**
 * Check if an admin is logged in
 * If not, redirect them to the admin login page
 *
 * Call this at the top of every protected admin page
 *
 * @return void
 */
function requireAdminLogin(): void
{
    if (empty($_SESSION['admin_id'])) {
        redirect('admin/login.php');
    }
}


/**
 * Get the currently logged-in user's ID from the session
 *
 * @return int|null
 */
function getCurrentUserId(): ?int
{
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}


/**
 * Get the currently logged-in admin's ID from the session
 *
 * @return int|null
 */
function getCurrentAdminId(): ?int
{
    return isset($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : null;
}


/**
 * Set a flash message (one-time message shown after redirect)
 *
 * Usage:
 *   setFlash('success', 'Category saved successfully!');
 *   redirect('categories.php');
 *
 * Then in categories.php:
 *   <?php showFlash(); ?>
 *
 * @param  string $type    'success' | 'error' | 'warning' | 'info'
 * @param  string $message
 * @return void
 */
function setFlash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}


/**
 * Display the flash message as a Bootstrap alert and clear it
 *
 * @return void
 */
function showFlash(): void
{
    if (!empty($_SESSION['flash'])) {
        $type    = sanitize($_SESSION['flash']['type']);
        $message = sanitize($_SESSION['flash']['message']);

        // Map our type names to Bootstrap alert classes
        $classes = [
            'success' => 'alert-success',
            'error'   => 'alert-danger',
            'warning' => 'alert-warning',
            'info'    => 'alert-info',
        ];
        $class = $classes[$type] ?? 'alert-info';

        echo "<div class='alert {$class} alert-dismissible fade show' role='alert'>";
        echo "  <strong>" . ucfirst($type) . "!</strong> {$message}";
        echo "  <button type='button' class='btn-close' data-bs-dismiss='alert'></button>";
        echo "</div>";

        // Clear the message so it only shows once
        unset($_SESSION['flash']);
    }
}


/**
 * Generate a CSRF token and store it in the session
 * Use this in every HTML form to prevent CSRF attacks
 *
 * In your form: <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
 *
 * @return string
 */
function csrfToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}


/**
 * Validate the CSRF token submitted in a form
 * Call this at the start of every POST handler
 *
 * @param  string $token The token from $_POST['csrf_token']
 * @return bool
 */
function validateCsrf(string $token): bool
{
    return !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}


/**
 * Format a number as currency
 *
 * Example: formatCurrency(1500) → "₹1,500.00"
 *
 * @param  float  $amount
 * @return string
 */
function formatCurrency(float $amount): string
{
    return CURRENCY . number_format($amount, 2);
}


/**
 * Get the configured currency symbol for inline formatting
 *
 * @return string
 */
function getCurrency(): string
{
    return CURRENCY;
}


/**
 * Format a date string for display
 *
 * Example: formatDate('2025-04-01') → "01 Apr 2025"
 *
 * @param  string $dateStr A date string (Y-m-d format)
 * @return string
 */
function formatDate(string $dateStr): string
{
    return date('d M Y', strtotime($dateStr));
}


/**
 * Get a setting value from the database settings table
 *
 * Example: getSetting('site_name') → 'Expense Tracker'
 *
 * @param  string $key     The setting_key to look up
 * @param  string $default Value to return if key not found
 * @return string
 */
function getSetting(string $key, string $default = ''): string
{
    static $cache = []; // Cache results so we don't hit the DB twice

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    try {
        $db   = Database::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT setting_val FROM settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $row  = $stmt->fetch();

        $cache[$key] = $row ? (string)$row['setting_val'] : $default;
    } catch (PDOException $e) {
        $cache[$key] = $default;
    }

    return $cache[$key];
}


/**
 * Validate an uploaded file (image only)
 * Returns an error message string, or empty string if valid
 *
 * @param  array  $file    The $_FILES['field'] array
 * @return string          Error message or ''
 */
function validateImageUpload(array $file): string
{
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return 'File upload failed. Please try again.';
    }
    if ($file['size'] > MAX_FILE_SIZE) {
        return 'File is too large. Maximum size is 5 MB.';
    }

    // Check MIME type (don't trust the browser's file extension alone)
    $finfo    = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($file['tmp_name']);

    $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    if (!in_array($mimeType, $allowed, true)) {
        return 'Only JPG, PNG, GIF, and WEBP images are allowed.';
    }

    return ''; // No error
}