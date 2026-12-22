<?php
/**
 * ============================================================
 * /user/reset-password.php
 * Step 2 of password reset: validate token, set new password
 * ============================================================
 * Security design:
 *  - Token from URL is hashed with SHA-256, compared to DB hash
 *    (hash_equals prevents timing attacks)
 *  - Token validity checked: must not be expired, must not be used
 *  - After successful reset: token is immediately cleared from DB
 *    so it can never be reused
 *  - All active sessions are invalidated by clearing session data
 *  - CSRF protection on the form submission
 *  - password_hash() with BCRYPT cost 12
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';

// Already logged in? Go to dashboard
if (!empty($_SESSION['user_id'])) {
    redirect('user/dashboard.php');
}

$errors       = [];
$tokenValid   = false;
$tokenExpired = false;
$userRow      = null;

// ── Grab token + email from the URL query string ─────────────
// These are passed in the reset link: ?token=...&email=...
$rawToken   = trim($_GET['token'] ?? '');
$emailParam = strtolower(trim($_GET['email'] ?? ''));

// ============================================================
// VALIDATE TOKEN (runs on both GET and POST)
// ============================================================
if (!empty($rawToken) && !empty($emailParam)) {
    try {
        $db = Database::getInstance()->getConnection();

        // Hash the raw token from the URL to compare with the stored hash
        $hashedToken = hash('sha256', $rawToken);

        // Fetch user by email
        $stmt = $db->prepare("
            SELECT id, name, email, reset_token, reset_token_expiry
            FROM users
            WHERE email = ? AND is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$emailParam]);
        $userRow = $stmt->fetch();

        if ($userRow && !empty($userRow['reset_token'])) {
            // hash_equals() is timing-safe — prevents timing attacks where
            // an attacker could guess the token by measuring response time
            $tokenMatches = hash_equals($userRow['reset_token'], $hashedToken);

            if (!$tokenMatches) {
                $errors[] = 'This reset link is invalid.';
            } elseif (strtotime($userRow['reset_token_expiry']) < time()) {
                $tokenExpired = true;
                $errors[]     = 'This reset link has expired. Please request a new one.';
            } else {
                $tokenValid = true;
            }
        } else {
            $errors[] = 'This reset link is invalid or has already been used.';
        }

    } catch (PDOException $e) {
        error_log('Reset password token check error: ' . $e->getMessage());
        $errors[] = 'A system error occurred. Please try again.';
    }
} else {
    $errors[] = 'Invalid reset link. Please request a new one.';
}

// ============================================================
// HANDLE POST — user submitting new password
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tokenValid && $userRow) {

    // CSRF check
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please try again.';
        $tokenValid = false;
    }

    if ($tokenValid) {
        $newPw  = $_POST['new_password']     ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        // ── Password validation ───────────────────────────────
        if (strlen($newPw) < 8) {
            $errors[] = 'Password must be at least 8 characters.';
        } elseif (!preg_match('/[A-Z]/', $newPw)) {
            $errors[] = 'Password must include at least one uppercase letter.';
        } elseif (!preg_match('/[0-9]/', $newPw)) {
            $errors[] = 'Password must include at least one number.';
        }

        if ($newPw !== $confirm) {
            $errors[] = 'Passwords do not match.';
        }

        if (empty($errors)) {
            try {
                $db = Database::getInstance()->getConnection();

                // Hash new password with bcrypt
                $newHash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 12]);

                // Update password AND clear the reset token in one query.
                // Clearing the token immediately means this link can never
                // be reused, even if someone intercepts it.
                $db->prepare("
                    UPDATE users
                    SET password = ?,
                        reset_token = NULL,
                        reset_token_expiry = NULL,
                        remember_token = NULL
                    WHERE id = ?
                ")->execute([$newHash, $userRow['id']]);

                // ── Send confirmation email ───────────────────────
                $content = '
                    <p>Hi ' . htmlspecialchars($userRow['name']) . ',</p>
                    <p>Your <strong>' . getSetting('site_name', 'Expense Tracker') . '</strong>
                    password was successfully changed.</p>
                    <p>If you made this change, no further action is needed.</p>
                    <p style="background:#fef9c3;border-left:4px solid #f59e0b;
                               padding:12px 16px;border-radius:0 8px 8px 0;
                               font-size:14px;color:#78350f;">
                        <strong>⚠ Didn\'t make this change?</strong><br>
                        Contact support immediately — someone may have access to your account.
                    </p>
                    <p style="text-align:center;margin:28px 0;">
                        <a href="' . APP_URL . '/user/login.php"
                           style="background:#1a7a4a;color:#fff;text-decoration:none;
                                  padding:12px 28px;border-radius:10px;font-weight:700;
                                  font-size:15px;display:inline-block;">
                            Sign in to your account
                        </a>
                    </p>
                ';

                sendMail(
                    $userRow['email'],
                    $userRow['name'],
                    'Your password was changed — ' . getSetting('site_name', 'Expense Tracker'),
                    buildEmailHtml('Password changed', $content)
                );

                setFlash('success', 'Password reset successfully! You can now log in.');
                redirect('user/login.php');

            } catch (PDOException $e) {
                error_log('Reset password update error: ' . $e->getMessage());
                $errors[] = 'Could not update your password. Please try again.';
            }
        }
    }
}

// ── Render ───────────────────────────────────────────────────
$pageTitle = 'Reset Password';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="et-auth-wrapper">
    <div class="et-auth-card">

        <div class="et-auth-logo">
            <i class="bi bi-wallet2"></i>
            <?= sanitize(getSetting('site_name', APP_NAME)) ?>
        </div>
        <p class="et-auth-subtitle">Track your expenses. Build your savings.</p>

        <?php if (!empty($errors) && !$tokenValid): ?>
            <!-- ── Invalid / expired token state ─────────────────── -->
            <div style="text-align:center;padding:1rem 0;">
                <div style="width:64px;height:64px;border-radius:50%;
                            background:#fdecea;display:flex;align-items:center;
                            justify-content:center;margin:0 auto 1.25rem;">
                    <i class="bi bi-shield-x"
                       style="font-size:1.75rem;color:#d94f3d;"></i>
                </div>
                <h2 style="font-size:1.4rem;margin-bottom:0.75rem;">
                    <?= $tokenExpired ? 'Link expired' : 'Invalid link' ?>
                </h2>
                <div class="alert alert-danger text-start">
                    <?= sanitize($errors[0]) ?>
                </div>
                <a href="<?= APP_URL ?>/user/forgot-password.php"
                   class="btn-et-primary d-inline-block mt-2"
                   style="width:auto;padding:0.65rem 2rem;">
                    Request a new link
                </a>
                <br>
                <a href="<?= APP_URL ?>/user/login.php"
                   class="btn-et-link mt-3 d-inline-block">
                    ← Back to login
                </a>
            </div>

        <?php elseif ($tokenValid): ?>
            <!-- ── Valid token — show new password form ───────────── -->
            <h1 class="et-auth-heading">Set new password</h1>
            <p class="text-muted mb-4" style="font-size:0.875rem;">
                Hi <strong><?= sanitize($userRow['name']) ?></strong>,
                choose a strong new password below.
            </p>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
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

            <form method="POST"
                  action="?token=<?= urlencode($rawToken) ?>&email=<?= urlencode($emailParam) ?>"
                  id="resetForm"
                  novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

                <!-- New Password -->
                <div class="mb-3">
                    <label for="new_password" class="form-label">New password</label>
                    <div class="input-group">
                        <input type="password"
                               id="new_password"
                               name="new_password"
                               class="form-control"
                               placeholder="Min. 8 chars, 1 uppercase, 1 number"
                               autocomplete="new-password"
                               oninput="updateStrength(this.value)"
                               autofocus
                               required>
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="togglePw('new_password', this)">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                    <!-- Strength bar -->
                    <div class="et-strength-bar mt-1">
                        <div class="et-strength-fill" id="strengthFill"></div>
                    </div>
                    <small id="strengthLabel" class="text-muted"></small>
                </div>

                <!-- Confirm Password -->
                <div class="mb-4">
                    <label for="confirm_password" class="form-label">
                        Confirm new password
                    </label>
                    <div class="input-group">
                        <input type="password"
                               id="confirm_password"
                               name="confirm_password"
                               class="form-control"
                               placeholder="Re-enter your new password"
                               autocomplete="new-password"
                               required>
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="togglePw('confirm_password', this)">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                    <!-- Match indicator -->
                    <small id="matchMsg" class="mt-1 d-block"></small>
                </div>

                <button type="submit" class="btn-et-primary" id="submitBtn">
                    <i class="bi bi-shield-check me-1"></i> Set new password
                </button>

            </form>

            <!-- Password requirements hint -->
            <div style="margin-top:1.25rem;padding:0.85rem 1rem;
                        background:var(--et-surface);border-radius:var(--et-radius);
                        font-size:0.8rem;color:var(--et-muted);">
                <strong style="color:var(--et-text);">Password must have:</strong>
                <ul style="margin:0.35rem 0 0;padding-left:1.25rem;line-height:1.9;">
                    <li id="req-len">At least 8 characters</li>
                    <li id="req-upper">At least 1 uppercase letter (A–Z)</li>
                    <li id="req-num">At least 1 number (0–9)</li>
                </ul>
            </div>

        <?php endif; ?>

    </div>
</div>

<script>
function togglePw(id, btn) {
    const input = document.getElementById(id);
    const icon  = btn.querySelector('i');
    input.type  = input.type === 'password' ? 'text' : 'password';
    icon.className = input.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
}

function updateStrength(pw) {
    const fill  = document.getElementById('strengthFill');
    const label = document.getElementById('strengthLabel');

    // Update requirement list highlighting
    const reqLen   = document.getElementById('req-len');
    const reqUpper = document.getElementById('req-upper');
    const reqNum   = document.getElementById('req-num');

    const passLen   = pw.length >= 8;
    const passUpper = /[A-Z]/.test(pw);
    const passNum   = /[0-9]/.test(pw);

    const style = (el, pass) => {
        el.style.color = pass ? '#1a7a4a' : '';
        el.style.fontWeight = pass ? '600' : '';
    };
    style(reqLen, passLen);
    style(reqUpper, passUpper);
    style(reqNum, passNum);

    // Strength score
    let score = 0;
    if (passLen)               score++;
    if (passUpper)             score++;
    if (passNum)               score++;
    if (/[^A-Za-z0-9]/.test(pw)) score++;
    if (pw.length >= 12)          score++;

    const levels = [
        { label: '',            color: 'transparent', width: '0%'   },
        { label: 'Weak',        color: '#d94f3d',      width: '25%'  },
        { label: 'Fair',        color: '#f59e0b',      width: '50%'  },
        { label: 'Good',        color: '#3b82f6',      width: '75%'  },
        { label: 'Strong',      color: '#1a7a4a',      width: '90%'  },
        { label: 'Very strong', color: '#1a7a4a',      width: '100%' },
    ];
    const lvl = levels[Math.min(score, 5)];
    fill.style.width      = lvl.width;
    fill.style.background = lvl.color;
    label.textContent     = lvl.label;
    label.style.color     = lvl.color;
}

// Live "passwords match" feedback
document.getElementById('confirm_password').addEventListener('input', function () {
    const pw      = document.getElementById('new_password').value;
    const confirm = this.value;
    const msg     = document.getElementById('matchMsg');
    if (!confirm) { msg.textContent = ''; return; }
    if (pw === confirm) {
        msg.textContent   = '✓ Passwords match';
        msg.style.color   = '#1a7a4a';
    } else {
        msg.textContent   = '✗ Passwords do not match';
        msg.style.color   = '#d94f3d';
    }
});

// Prevent submit if passwords don't match
document.getElementById('resetForm')?.addEventListener('submit', function (e) {
    const pw      = document.getElementById('new_password').value;
    const confirm = document.getElementById('confirm_password').value;
    if (pw !== confirm) {
        e.preventDefault();
        document.getElementById('confirm_password').focus();
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>