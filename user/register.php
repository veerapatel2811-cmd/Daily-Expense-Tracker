<?php
/**
 * ============================================================
 * /user/register.php
 * User Registration
 * ============================================================
 * Security features:
 *  - CSRF token validation
 *  - Server-side input validation
 *  - Password hashing with PASSWORD_BCRYPT
 *  - Email uniqueness check
 *  - Rate limiting (max 5 attempts per IP per 10 min via session)
 *  - Prepared statements (PDO) — no SQL injection possible
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';

// ── Redirect if already logged in ───────────────────────────
if (!empty($_SESSION['user_id'])) {
    redirect('user/dashboard.php');
}

// ── Rate limiting — max 5 registration attempts per 10 minutes ──
// We track attempts in the session using a counter + timestamp.
if (!isset($_SESSION['reg_attempts'])) {
    $_SESSION['reg_attempts']     = 0;
    $_SESSION['reg_attempt_time'] = time();
}

// Reset counter if 10 minutes have passed
if (time() - $_SESSION['reg_attempt_time'] > 600) {
    $_SESSION['reg_attempts']     = 0;
    $_SESSION['reg_attempt_time'] = time();
}

// ── Variables to repopulate form after error ─────────────────
$name        = '';
$email       = '';
$errors      = [];

// ============================================================
// HANDLE POST — Form Submission
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. CSRF validation — verify the hidden token matches the session
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please try again.';
    }

    // 2. Rate limit check
    if ($_SESSION['reg_attempts'] >= 5) {
        $errors[] = 'Too many registration attempts. Please wait 10 minutes.';
    }

    if (empty($errors)) {
        // 3. Collect and sanitize raw inputs
        //    trim() removes accidental whitespace
        //    We do NOT sanitize for DB here — PDO prepared statements handle that
        $name     = trim($_POST['name']     ?? '');
        $email    = trim($_POST['email']    ?? '');
        $password = trim($_POST['password'] ?? '');
        $confirm  = trim($_POST['confirm']  ?? '');

        // ── Field validations ──────────────────────────────
        if (strlen($name) < 2 || strlen($name) > 100) {
            $errors[] = 'Name must be between 2 and 100 characters.';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }

        // Password rules: min 8 chars, at least 1 uppercase, 1 number
        if (strlen($password) < 8) {
            $errors[] = 'Password must be at least 8 characters long.';
        } elseif (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must contain at least one uppercase letter.';
        } elseif (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'Password must contain at least one number.';
        }

        if ($password !== $confirm) {
            $errors[] = 'Passwords do not match.';
        }

        // ── Check if email already exists ─────────────────
        if (empty($errors)) {
            try {
                $db   = Database::getInstance()->getConnection();
                $stmt = $db->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
                $stmt->execute([$email]);

                if ($stmt->fetch()) {
                    $errors[] = 'An account with this email already exists.';
                }

            } catch (PDOException $e) {
                error_log('Register DB check error: ' . $e->getMessage());
                $errors[] = 'A system error occurred. Please try again.';
            }
        }

        // ── All good — create the user ────────────────────
        if (empty($errors)) {
            try {
                // PASSWORD_BCRYPT automatically salts the hash.
                // Cost factor 12 = good balance of security vs speed.
                // NEVER store plain-text passwords!
                $hashedPassword = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

                $stmt = $db->prepare("
                    INSERT INTO users (name, email, password)
                    VALUES (:name, :email, :password)
                ");

                $stmt->execute([
                    ':name'     => $name,
                    ':email'    => $email,
                    ':password' => $hashedPassword,
                ]);

                // Get the new user's ID
                $newUserId = (int)$db->lastInsertId();

                // ── Regenerate session ID after privilege change ──
                // This prevents "session fixation" attacks
                session_regenerate_id(true);

                // Log the user in immediately after registration
                $_SESSION['user_id']   = $newUserId;
                $_SESSION['user_name'] = $name;
                $_SESSION['user_email'] = $email;
                $_SESSION['login_time'] = time();

                // Reset rate limit counter on success
                $_SESSION['reg_attempts'] = 0;

                setFlash('success', 'Welcome! Your account has been created.');
                redirect('user/dashboard.php');

            } catch (PDOException $e) {
                error_log('Register insert error: ' . $e->getMessage());
                $errors[] = 'Could not create account. Please try again.';
            }
        }
    }

    // Increment rate limit counter on any failed attempt
    if (!empty($errors)) {
        $_SESSION['reg_attempts']++;
    }
}

// ── Render the page ──────────────────────────────────────────
$pageTitle = 'Create Account';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="et-auth-wrapper">
    <div class="et-auth-card">

        <!-- Logo / Brand -->
        <div class="et-auth-logo">
            <i class="bi bi-wallet2"></i>
            <?= sanitize(getSetting('site_name', APP_NAME)) ?>
        </div>
        <p class="et-auth-subtitle">Track your expenses. Build your savings.</p>

        <!-- Page heading -->
        <h1 class="et-auth-heading">Create account</h1>
        <p class="text-muted mb-4" style="font-size:0.875rem;">
            Already have an account?
            <a href="<?= APP_URL ?>/user/login.php" class="btn-et-link">Sign in →</a>
        </p>

        <!-- ── Error list ──────────────────────────────────── -->
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger mb-3">
                <i class="bi bi-exclamation-circle me-1"></i>
                <?php if (count($errors) === 1): ?>
                    <?= sanitize($errors[0]) ?>
                <?php else: ?>
                    <ul class="mb-0 ps-3 mt-1">
                        <?php foreach ($errors as $err): ?>
                            <li><?= sanitize($err) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- ── Registration Form ──────────────────────────── -->
        <form method="POST" action="" id="registerForm" novalidate>

            <!-- CSRF token — hidden security field, required on every form -->
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

            <!-- Full Name -->
            <div class="mb-3">
                <label for="name" class="form-label">Full name</label>
                <input type="text"
                       id="name"
                       name="name"
                       class="form-control <?= !empty($errors) && strlen($name) < 2 ? 'is-invalid' : '' ?>"
                       value="<?= sanitize($name) ?>"
                       placeholder="e.g. Priya Sharma"
                       maxlength="100"
                       autocomplete="name"
                       required>
            </div>

            <!-- Email -->
            <div class="mb-3">
                <label for="email" class="form-label">Email address</label>
                <input type="email"
                       id="email"
                       name="email"
                       class="form-control"
                       value="<?= sanitize($email) ?>"
                       placeholder="you@example.com"
                       maxlength="150"
                       autocomplete="email"
                       required>
            </div>

            <!-- Password with show/hide toggle and strength meter -->
            <div class="mb-3">
                <label for="password" class="form-label">Password</label>
                <div class="input-group">
                    <input type="password"
                           id="password"
                           name="password"
                           class="form-control"
                           placeholder="Min. 8 chars, 1 uppercase, 1 number"
                           maxlength="128"
                           autocomplete="new-password"
                           required
                           oninput="updateStrength(this.value)">
                    <button type="button" class="btn btn-outline-secondary"
                            onclick="togglePassword('password', this)"
                            title="Show/hide password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <!-- Strength indicator bar -->
                <div class="et-strength-bar mt-1">
                    <div class="et-strength-fill" id="strengthFill"></div>
                </div>
                <small class="text-muted" id="strengthLabel"></small>
            </div>

            <!-- Confirm Password -->
            <div class="mb-4">
                <label for="confirm" class="form-label">Confirm password</label>
                <div class="input-group">
                    <input type="password"
                           id="confirm"
                           name="confirm"
                           class="form-control"
                           placeholder="Re-enter your password"
                           maxlength="128"
                           autocomplete="new-password"
                           required>
                    <button type="button" class="btn btn-outline-secondary"
                            onclick="togglePassword('confirm', this)"
                            title="Show/hide password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>

            <!-- Submit -->
            <button type="submit" class="btn-et-primary" id="submitBtn">
                <i class="bi bi-person-plus me-1"></i> Create account
            </button>

        </form>

        <!-- Terms notice -->
        <p class="text-center mt-3" style="font-size:0.75rem; color: var(--et-muted);">
            By registering you agree to our terms of use.
        </p>

    </div><!-- /.et-auth-card -->
</div>

<script>
// ── Password show / hide toggle ──────────────────────────────
function togglePassword(fieldId, btn) {
    const input = document.getElementById(fieldId);
    const icon  = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'bi bi-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'bi bi-eye';
    }
}

// ── Password strength meter ───────────────────────────────────
function updateStrength(pw) {
    const fill   = document.getElementById('strengthFill');
    const label  = document.getElementById('strengthLabel');
    let score    = 0;

    if (pw.length >= 8)           score++;
    if (/[A-Z]/.test(pw))         score++;
    if (/[0-9]/.test(pw))         score++;
    if (/[^A-Za-z0-9]/.test(pw))  score++; // special char = bonus
    if (pw.length >= 12)           score++;

    const levels = [
        { label: '',         color: 'transparent', width: '0%'  },
        { label: 'Weak',     color: '#d94f3d',      width: '25%' },
        { label: 'Fair',     color: '#f59e0b',      width: '50%' },
        { label: 'Good',     color: '#3b82f6',      width: '75%' },
        { label: 'Strong',   color: '#1a7a4a',      width: '90%' },
        { label: 'Very strong', color: '#1a7a4a',   width: '100%'},
    ];

    const lvl          = levels[Math.min(score, 5)];
    fill.style.width   = lvl.width;
    fill.style.background = lvl.color;
    label.textContent  = lvl.label;
    label.style.color  = lvl.color;
}

// ── Client-side validation before submit ─────────────────────
// Server also validates — this just improves UX
document.getElementById('registerForm').addEventListener('submit', function(e) {
    const pw      = document.getElementById('password').value;
    const confirm = document.getElementById('confirm').value;
    if (pw !== confirm) {
        e.preventDefault();
        alert('Passwords do not match.');
        document.getElementById('confirm').focus();
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>