<?php
/**
 * ============================================================
 * /admin/login.php
 * Admin Login — separate from user login
 * ============================================================
 * Security:
 *  - CSRF protection
 *  - Brute-force lockout (5 attempts → 15 min)
 *  - Timing-safe password check (dummy hash fallback)
 *  - Session regeneration on success
 *  - Checks is_active flag on admin record
 * ============================================================
 */

// Email: admin@expensetracker.com
// Password: Admin@1234

require_once __DIR__ . '/../config/config.php';

// Already logged in as admin? Go to dashboard
if (!empty($_SESSION['admin_id'])) {
    redirect('admin/dashboard.php');
}

// ── Brute-force tracking ──────────────────────────────────────
if (!isset($_SESSION['admin_login_attempts'])) {
    $_SESSION['admin_login_attempts']     = 0;
    $_SESSION['admin_login_lockout_time'] = 0;
}

$lockoutSecs = 900; // 15 minutes
$isLockedOut = false;
$remainingMins = 0;

if ($_SESSION['admin_login_attempts'] >= 5) {
    $elapsed = time() - $_SESSION['admin_login_lockout_time'];
    if ($elapsed < $lockoutSecs) {
        $isLockedOut   = true;
        $remainingMins = ceil(($lockoutSecs - $elapsed) / 60);
    } else {
        $_SESSION['admin_login_attempts']     = 0;
        $_SESSION['admin_login_lockout_time'] = 0;
    }
}

$errors = [];
$email  = '';

// ============================================================
// HANDLE POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    }

    if ($isLockedOut) {
        $errors[] = "Too many failed attempts. Please wait {$remainingMins} minute(s).";
    }

    if (empty($errors)) {
        $email    = trim($_POST['email']    ?? '');
        $password = trim($_POST['password'] ?? '');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }
        if (empty($password)) {
            $errors[] = 'Please enter your password.';
        }
    }

    if (empty($errors)) {
        try {
            $db   = Database::getInstance()->getConnection();
            $stmt = $db->prepare("
                SELECT id, name, email, password, role, is_active
                FROM admins
                WHERE email = ?
                LIMIT 1
            ");
            $stmt->execute([$email]);
            $admin = $stmt->fetch();

            // Timing-safe: always run password_verify even if admin not found
            $dummy      = '$2y$12$invalidhashfordummycompare00000000000000000000000000000';
            $hash       = $admin ? $admin['password'] : $dummy;
            $pwValid    = password_verify($password, $hash);

            if (!$admin || !$pwValid) {
                $errors[] = 'Invalid email or password.';
                $_SESSION['admin_login_attempts']++;
                $_SESSION['admin_login_lockout_time'] = time();

            } elseif (!$admin['is_active']) {
                $errors[] = 'This admin account has been disabled.';

            } else {
                // ── Successful login ──────────────────────────
                session_regenerate_id(true);

                $_SESSION['admin_id']    = (int)$admin['id'];
                $_SESSION['admin_name']  = $admin['name'];
                $_SESSION['admin_email'] = $admin['email'];
                $_SESSION['admin_role']  = $admin['role'];
                $_SESSION['admin_login_time'] = time();

                // Reset brute-force counter
                $_SESSION['admin_login_attempts']     = 0;
                $_SESSION['admin_login_lockout_time'] = 0;

                // Auto-rehash if cost factor changed
                if (password_needs_rehash($admin['password'], PASSWORD_BCRYPT, ['cost' => 12])) {
                    $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                    $db->prepare("UPDATE admins SET password = ? WHERE id = ?")
                       ->execute([$newHash, $admin['id']]);
                }

                setFlash('success', 'Welcome back, ' . $admin['name'] . '!');
                redirect('admin/dashboard.php');
            }

        } catch (PDOException $e) {
            error_log('Admin login error: ' . $e->getMessage());
            $errors[] = 'A system error occurred. Please try again.';
        }
    }
}

$siteName = getSetting('site_name', APP_NAME);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login — <?= sanitize($siteName) ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600&family=DM+Serif+Display&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?= APP_URL ?>/admin/assets/admin.css">
</head>
<body>

<div class="adm-auth-wrap">
    <div class="adm-auth-card">

        <!-- Logo -->
        <div class="adm-auth-logo mb-1">
            <div class="adm-auth-logo-icon"><i class="bi bi-wallet2"></i></div>
            <span class="adm-auth-logo-text"><?= sanitize($siteName) ?></span>
        </div>
        <p style="font-size:12px;color:#64748b;margin-bottom:28px;">
            Admin Control Panel
        </p>

        <h2 style="font-family:'DM Serif Display',serif;font-size:22px;
                   margin-bottom:6px;color:#1e293b;">Sign in</h2>
        <p style="font-size:13px;color:#64748b;margin-bottom:24px;">
            For admin accounts only.
            <a href="<?= APP_URL ?>/user/login.php"
               style="color:#1a7a4a;text-decoration:none;font-weight:500;">
                User login →
            </a>
        </p>

        <!-- Lockout warning -->
        <?php if ($isLockedOut): ?>
        <div class="alert alert-danger">
            <i class="bi bi-lock me-1"></i>
            Locked for <?= $remainingMins ?> more minute(s) due to failed attempts.
        </div>
        <?php endif; ?>

        <!-- Errors -->
        <?php if (!empty($errors)): ?>
        <div class="alert alert-danger">
            <i class="bi bi-exclamation-circle me-1"></i>
            <?= sanitize($errors[0]) ?>
        </div>
        <?php endif; ?>

        <!-- Attempts warning -->
        <?php if ($_SESSION['admin_login_attempts'] > 0 && !$isLockedOut): ?>
        <div class="alert alert-warning" style="font-size:12px;">
            <i class="bi bi-exclamation-triangle me-1"></i>
            <?= 5 - $_SESSION['admin_login_attempts'] ?> attempt(s) left before lockout.
        </div>
        <?php endif; ?>

        <!-- Form -->
        <form method="POST" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

            <div style="margin-bottom:14px;">
                <label class="adm-form-label">Email address</label>
                <input type="email" name="email"
                       class="adm-form-control"
                       value="<?= sanitize($email) ?>"
                       placeholder="admin@example.com"
                       autocomplete="email"
                       <?= $isLockedOut ? 'disabled' : '' ?>
                       autofocus>
            </div>

            <div style="margin-bottom:22px;">
                <label class="adm-form-label">Password</label>
                <div style="position:relative;">
                    <input type="password" name="password" id="adminPw"
                           class="adm-form-control"
                           placeholder="Admin password"
                           autocomplete="current-password"
                           <?= $isLockedOut ? 'disabled' : '' ?>
                           style="padding-right:40px;">
                    <button type="button"
                            onclick="toggleAdminPw()"
                            style="position:absolute;right:10px;top:50%;transform:translateY(-50%);
                                   background:none;border:none;color:#64748b;cursor:pointer;
                                   font-size:15px;padding:0;">
                        <i class="bi bi-eye" id="eyeIcon"></i>
                    </button>
                </div>
            </div>

            <button type="submit"
                    class="adm-btn adm-btn-primary"
                    style="width:100%;justify-content:center;padding:10px;"
                    <?= $isLockedOut ? 'disabled' : '' ?>>
                <i class="bi bi-box-arrow-in-right"></i>
                Sign in to Admin Panel
            </button>
        </form>

        <p style="text-align:center;font-size:11px;color:#94a3b8;margin-top:20px;">
            <i class="bi bi-shield-lock me-1"></i>
            Admin access only. Unauthorised access is prohibited.
        </p>
    </div>
</div>

<script>
function toggleAdminPw() {
    const input = document.getElementById('adminPw');
    const icon  = document.getElementById('eyeIcon');
    input.type  = input.type === 'password' ? 'text' : 'password';
    icon.className = input.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
}
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>