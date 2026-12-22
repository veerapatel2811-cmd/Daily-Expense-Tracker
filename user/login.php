<?php
/**
 * ============================================================
 * /user/login.php
 * User Login
 * ============================================================
 * Security features:
 *  - CSRF token validation
 *  - Password verification with password_verify() (timing-safe)
 *  - Brute-force protection (5 attempts → 15 min lockout)
 *  - Session regeneration on login (prevents session fixation)
 *  - "Remember me" via secure cookie (30 days)
 *  - Constant-time DB lookup (prevents email enumeration)
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';

// ── Redirect if already logged in ───────────────────────────
if (!empty($_SESSION['user_id'])) {
    redirect('user/dashboard.php');
}

// ── Brute-force lockout tracking (in session) ────────────────
if (!isset($_SESSION['login_attempts'])) {
    $_SESSION['login_attempts']    = 0;
    $_SESSION['login_lockout_time'] = 0;
}

$isLockedOut  = false;
$lockoutSecs  = 900; // 15 minutes

if ($_SESSION['login_attempts'] >= 5) {
    $elapsed = time() - $_SESSION['login_lockout_time'];
    if ($elapsed < $lockoutSecs) {
        $isLockedOut    = true;
        $remainingMins  = ceil(($lockoutSecs - $elapsed) / 60);
    } else {
        // Lockout period over — reset counters
        $_SESSION['login_attempts']    = 0;
        $_SESSION['login_lockout_time'] = 0;
    }
}

// ── "Remember me" auto-login ─────────────────────────────────
// If user has a valid remember-me cookie, log them in automatically
if (empty($_SESSION['user_id']) && isset($_COOKIE['remember_token'])) {
    try {
        $db   = Database::getInstance()->getConnection();
        // NOTE: remember_token is stored in the users table (Phase 3 adds column)
        // For now, this is the skeleton — Phase 3 completes this feature
        $stmt = $db->prepare("
            SELECT id, name, email FROM users
            WHERE remember_token = ? AND is_active = 1 LIMIT 1
        ");
        $stmt->execute([hash('sha256', $_COOKIE['remember_token'])]);
        $user = $stmt->fetch();

        if ($user) {
            session_regenerate_id(true);
            $_SESSION['user_id']    = $user['id'];
            $_SESSION['user_name']  = $user['name'];
            $_SESSION['user_email'] = $user['email'];
            $_SESSION['login_time'] = time();
            redirect('user/dashboard.php');
        }
    } catch (PDOException $e) {
        // Cookie auto-login failed silently — user continues to login page
        error_log('Remember me error: ' . $e->getMessage());
    }
}

// ── Variables ────────────────────────────────────────────────
$email  = '';
$errors = [];

// ============================================================
// HANDLE POST — Login form submission
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. CSRF check
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    }

    // 2. Lockout check
    if ($isLockedOut) {
        $errors[] = "Too many failed attempts. Please wait {$remainingMins} minute(s).";
    }

    if (empty($errors)) {
        $email      = trim($_POST['email']    ?? '');
        $password   = trim($_POST['password'] ?? '');
        $rememberMe = !empty($_POST['remember_me']);

        // Basic validation
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }

        if (empty($password)) {
            $errors[] = 'Please enter your password.';
        }
    }

    if (empty($errors)) {
        try {
            $db = Database::getInstance()->getConnection();

            // Fetch user by email — we always fetch first, then verify password
            // This prevents "timing attacks" that could reveal whether
            // an email exists (both code paths take similar time to run)
            $stmt = $db->prepare("
                SELECT id, name, email, password, is_active
                FROM users
                WHERE email = ? LIMIT 1
            ");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            // password_verify() is timing-safe and works with bcrypt
            // Even if user not found, we still call password_verify with
            // a dummy hash to prevent timing-based email enumeration
            $dummyHash    = '$2y$12$invalidhashfordummycompare00000000000000000000000000000';
            $storedHash   = $user ? $user['password'] : $dummyHash;
            $passwordValid = password_verify($password, $storedHash);

            if (!$user || !$passwordValid) {
                // Generic message — don't reveal whether email exists
                $errors[] = 'Invalid email or password.';
                $_SESSION['login_attempts']++;
                $_SESSION['login_lockout_time'] = time();

            } elseif (!$user['is_active']) {
                $errors[] = 'Your account has been disabled. Contact support.';

            } else {
                // ── Successful login ──────────────────────
                // Regenerate session ID — prevents session fixation attacks
                session_regenerate_id(true);

                $_SESSION['user_id']    = (int)$user['id'];
                $_SESSION['user_name']  = $user['name'];
                $_SESSION['user_email'] = $user['email'];
                $_SESSION['login_time'] = time();

                // Reset brute-force counter
                $_SESSION['login_attempts']     = 0;
                $_SESSION['login_lockout_time'] = 0;

                // ── "Remember me" cookie ──────────────────
                if ($rememberMe) {
                    // Generate a cryptographically secure random token
                    $token = bin2hex(random_bytes(32));

                    // Store hashed version in DB (never store raw token)
                    $hashedToken = hash('sha256', $token);
                    $db->prepare("
                        UPDATE users SET remember_token = ? WHERE id = ?
                    ")->execute([$hashedToken, $user['id']]);

                    // Set secure cookie for 30 days
                    setcookie(
                        'remember_token',
                        $token,
                        [
                            'expires'  => time() + (30 * 24 * 3600),
                            'path'     => '/',
                            'secure'   => false,   // Set true when using HTTPS
                            'httponly' => true,    // Not accessible to JavaScript
                            'samesite' => 'Lax',  // Prevents CSRF via cross-site
                        ]
                    );
                }

                // ── Rehash if needed ──────────────────────
                // If PHP updates bcrypt defaults, old hashes are upgraded
                // automatically on next login — no user action required
                if (password_needs_rehash($user['password'], PASSWORD_BCRYPT, ['cost' => 12])) {
                    $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
                    $db->prepare("UPDATE users SET password = ? WHERE id = ?")
                       ->execute([$newHash, $user['id']]);
                }

                setFlash('success', 'Welcome back, ' . $user['name'] . '!');
                redirect('user/dashboard.php');
            }

        } catch (PDOException $e) {
            error_log('Login error: ' . $e->getMessage());
            $errors[] = 'A system error occurred. Please try again.';
        }
    }
}

// ── Render ───────────────────────────────────────────────────
$pageTitle = 'Sign In';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="et-auth-wrapper">
    <div class="et-auth-card">

        <div class="et-auth-logo">
            <i class="bi bi-wallet2"></i>
            <?= sanitize(getSetting('site_name', APP_NAME)) ?>
        </div>
        <p class="et-auth-subtitle">Track your expenses. Build your savings.</p>

        <h1 class="et-auth-heading">Sign in</h1>
        <p class="text-muted mb-4" style="font-size:0.875rem;">
            New here?
            <a href="<?= APP_URL ?>/user/register.php" class="btn-et-link">Create a free account →</a>
        </p>

        <!-- Lockout warning -->
        <?php if ($isLockedOut): ?>
            <div class="alert alert-danger">
                <i class="bi bi-lock me-1"></i>
                Account temporarily locked due to too many failed attempts.
                Please wait <strong><?= $remainingMins ?> minute(s)</strong>.
            </div>
        <?php endif; ?>

        <!-- Error messages -->
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-circle me-1"></i>
                <?= sanitize($errors[0]) ?>
            </div>
        <?php endif; ?>

        <!-- Attempts warning -->
        <?php if ($_SESSION['login_attempts'] > 0 && $_SESSION['login_attempts'] < 5): ?>
            <div class="alert alert-warning" style="font-size:0.8rem;">
                <i class="bi bi-exclamation-triangle me-1"></i>
                <?= 5 - $_SESSION['login_attempts'] ?> attempt(s) remaining before lockout.
            </div>
        <?php endif; ?>

        <!-- ── Login Form ──────────────────────────────────── -->
        <form method="POST" action="" id="loginForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

            <!-- Email -->
            <div class="mb-3">
                <label for="email" class="form-label">Email address</label>
                <input type="email"
                       id="email"
                       name="email"
                       class="form-control"
                       value="<?= sanitize($email) ?>"
                       placeholder="you@example.com"
                       autocomplete="email"
                       <?= $isLockedOut ? 'disabled' : '' ?>
                       required>
            </div>

            <!-- Password -->
            <div class="mb-3">
                <div class="d-flex justify-content-between align-items-center mb-1">
                    <label for="password" class="form-label mb-0">Password</label>
                    <a href="<?= APP_URL ?>/user/forgot-password.php"
                       class="btn-et-link" style="font-size:0.8rem;">
                        Forgot password?
                    </a>
                </div>
                <div class="input-group">
                    <input type="password"
                           id="password"
                           name="password"
                           class="form-control"
                           placeholder="Your password"
                           autocomplete="current-password"
                           <?= $isLockedOut ? 'disabled' : '' ?>
                           required>
                    <button type="button" class="btn btn-outline-secondary"
                            onclick="togglePassword('password', this)">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>

            <!-- Remember me -->
            <div class="mb-4 d-flex align-items-center gap-2">
                <input type="checkbox"
                       id="remember_me"
                       name="remember_me"
                       class="form-check-input"
                       style="width:16px;height:16px;cursor:pointer;"
                       <?= $isLockedOut ? 'disabled' : '' ?>>
                <label for="remember_me"
                       class="form-label mb-0"
                       style="font-size:0.875rem;cursor:pointer;">
                    Keep me signed in for 30 days
                </label>
            </div>

            <!-- Submit -->
            <button type="submit"
                    class="btn-et-primary"
                    <?= $isLockedOut ? 'disabled' : '' ?>>
                <i class="bi bi-box-arrow-in-right me-1"></i> Sign in
            </button>

        </form>

        <!-- Admin login link -->
        <div class="et-divider">or</div>
        <p class="text-center" style="font-size:0.8rem; color:var(--et-muted);">
            Admin?
            <a href="<?= APP_URL ?>/admin/login.php" class="btn-et-link">
                Go to admin panel →
            </a>
        </p>

    </div>
</div>

<script>
function togglePassword(fieldId, btn) {
    const input = document.getElementById(fieldId);
    const icon  = btn.querySelector('i');
    input.type  = input.type === 'password' ? 'text' : 'password';
    icon.className = input.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>