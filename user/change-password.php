<?php
/**
 * ============================================================
 * /user/change-password.php
 * Change password for authenticated (logged-in) users
 * ============================================================
 * This is the full version replacing the Phase 2 placeholder.
 *
 * Security:
 *  - Session auth check via requireUserLogin()
 *  - CSRF token validation
 *  - Current password must be verified before allowing change
 *  - New password must differ from old password
 *  - BCrypt hash with cost factor 12
 *  - Session regenerated after change (prevents session fixation)
 *  - Remember-me token cleared (forces re-login on other devices)
 *  - Confirmation email sent after successful change
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';

// Require login — redirects to login.php if not authenticated
requireUserLogin();

$errors  = [];
$userId  = getCurrentUserId();

// ============================================================
// HANDLE POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. CSRF check
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    }

    if (empty($errors)) {
        $currentPw  = $_POST['current_password']  ?? '';
        $newPw      = $_POST['new_password']      ?? '';
        $confirmPw  = $_POST['confirm_password']  ?? '';

        // ── Field validations ──────────────────────────────
        if (empty($currentPw)) {
            $errors[] = 'Please enter your current password.';
        }

        if (strlen($newPw) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        } elseif (!preg_match('/[A-Z]/', $newPw)) {
            $errors[] = 'New password must include at least one uppercase letter.';
        } elseif (!preg_match('/[0-9]/', $newPw)) {
            $errors[] = 'New password must include at least one number.';
        }

        if ($newPw !== $confirmPw) {
            $errors[] = 'New passwords do not match.';
        }

        // Prevent changing to the same password (would be a no-op)
        // Note: we check this after fetching from DB below for accuracy,
        // but we can do a quick surface check here too
        if (!empty($currentPw) && $currentPw === $newPw) {
            $errors[] = 'New password must be different from your current password.';
        }
    }

    // ── Verify current password against DB hash ────────────
    if (empty($errors)) {
        try {
            $db   = Database::getInstance()->getConnection();
            $stmt = $db->prepare("SELECT name, email, password FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (!$user || !password_verify($currentPw, $user['password'])) {
                $errors[] = 'Your current password is incorrect.';
            }

        } catch (PDOException $e) {
            error_log('Change password fetch error: ' . $e->getMessage());
            $errors[] = 'A system error occurred. Please try again.';
        }
    }

    // ── All good — update the password ─────────────────────
    if (empty($errors)) {
        try {
            $db = Database::getInstance()->getConnection();

            $newHash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 12]);

            // Update password AND clear remember_token (logs out other devices)
            $db->prepare("
                UPDATE users
                SET password = ?,
                    remember_token = NULL,
                    reset_token = NULL,
                    reset_token_expiry = NULL
                WHERE id = ?
            ")->execute([$newHash, $userId]);

            // Regenerate session ID for security
            session_regenerate_id(true);

            // ── Send confirmation email ───────────────────────
            $content = '
                <p>Hi ' . htmlspecialchars($user['name']) . ',</p>
                <p>Your password for <strong>'
                . getSetting('site_name', 'Expense Tracker')
                . '</strong> was successfully changed.</p>
                <p>This change also signed you out of any other devices you were
                remembered on. You may need to sign in again there.</p>
                <p style="background:#fef9c3;border-left:4px solid #f59e0b;
                           padding:12px 16px;border-radius:0 8px 8px 0;
                           font-size:14px;color:#78350f;">
                    <strong>⚠ Didn\'t make this change?</strong><br>
                    Contact support immediately — your account may be compromised.
                </p>
                <p style="text-align:center;margin:28px 0;">
                    <a href="' . APP_URL . '/user/login.php"
                       style="background:#1a7a4a;color:#fff;text-decoration:none;
                              padding:12px 28px;border-radius:10px;font-weight:700;
                              font-size:15px;display:inline-block;">
                        Go to login
                    </a>
                </p>
            ';

            sendMail(
                $user['email'],
                $user['name'],
                'Your password was changed — ' . getSetting('site_name', 'Expense Tracker'),
                buildEmailHtml('Password changed successfully', $content)
            );

            setFlash('success', 'Password updated successfully!');
            redirect('user/settings.php');

        } catch (PDOException $e) {
            error_log('Change password update error: ' . $e->getMessage());
            $errors[] = 'Could not update your password. Please try again.';
        }
    }
}

// ── Render ───────────────────────────────────────────────────
$pageTitle = 'Change Password';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row justify-content-center">
    <div class="col-md-7 col-lg-5">

        <!-- Breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-3">
            <ol class="breadcrumb" style="font-size:0.8rem;">
                <li class="breadcrumb-item">
                    <a href="<?= APP_URL ?>/user/dashboard.php">Dashboard</a>
                </li>
                <li class="breadcrumb-item">
                    <a href="<?= APP_URL ?>/user/settings.php">Settings</a>
                </li>
                <li class="breadcrumb-item active">Change password</li>
            </ol>
        </nav>

        <h1 class="et-page-title">Change password</h1>
        <p class="et-page-subtitle">
            For your security, enter your current password first.
        </p>

        <!-- Errors -->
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

        <div class="et-card">
            <form method="POST" action="" id="changePwForm" novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

                <!-- Current Password -->
                <div class="mb-3">
                    <label for="current_password" class="form-label">
                        Current password
                    </label>
                    <div class="input-group">
                        <input type="password"
                               id="current_password"
                               name="current_password"
                               class="form-control"
                               placeholder="Your existing password"
                               autocomplete="current-password"
                               required>
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="togglePw('current_password', this)">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>

                <hr style="border-color:var(--et-border);margin:1.25rem 0;">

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
                               required>
                        <button type="button" class="btn btn-outline-secondary"
                                onclick="togglePw('new_password', this)">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                    <div class="et-strength-bar mt-1">
                        <div class="et-strength-fill" id="strengthFill"></div>
                    </div>
                    <small id="strengthLabel" class="text-muted"></small>
                </div>

                <!-- Confirm New Password -->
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
                    <small id="matchMsg" class="mt-1 d-block"></small>
                </div>

                <!-- Password requirements hint -->
                <div style="padding:0.85rem 1rem;background:var(--et-surface);
                            border-radius:var(--et-radius);font-size:0.8rem;
                            color:var(--et-muted);margin-bottom:1.25rem;">
                    <strong style="color:var(--et-text);">Requirements:</strong>
                    <span id="req-len"   style="margin-left:8px;">8+ chars</span> ·
                    <span id="req-upper">1 uppercase</span> ·
                    <span id="req-num">1 number</span>
                </div>

                <!-- Actions -->
                <div class="d-flex gap-2 align-items-center">
                    <button type="submit" class="btn-et-primary"
                            style="width:auto;padding:0.65rem 1.5rem;">
                        <i class="bi bi-shield-check me-1"></i> Update password
                    </button>
                    <a href="<?= APP_URL ?>/user/settings.php"
                       class="btn btn-outline-secondary"
                       style="border-radius:var(--et-radius);">
                        Cancel
                    </a>
                </div>

            </form>
        </div>

        <!-- Security tip -->
        <div class="mt-3 d-flex gap-2 align-items-start"
             style="font-size:0.8rem;color:var(--et-muted);">
            <i class="bi bi-info-circle mt-1"></i>
            <span>
                Changing your password will sign you out of all other devices
                where "Remember me" was active.
            </span>
        </div>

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
    const fill     = document.getElementById('strengthFill');
    const label    = document.getElementById('strengthLabel');
    const reqLen   = document.getElementById('req-len');
    const reqUpper = document.getElementById('req-upper');
    const reqNum   = document.getElementById('req-num');

    const passLen   = pw.length >= 8;
    const passUpper = /[A-Z]/.test(pw);
    const passNum   = /[0-9]/.test(pw);

    const style = (el, pass) => {
        el.style.color      = pass ? '#1a7a4a' : '';
        el.style.fontWeight = pass ? '600'     : '';
    };
    style(reqLen,   passLen);
    style(reqUpper, passUpper);
    style(reqNum,   passNum);

    let score = 0;
    if (passLen)                   score++;
    if (passUpper)                 score++;
    if (passNum)                   score++;
    if (/[^A-Za-z0-9]/.test(pw))  score++;
    if (pw.length >= 12)           score++;

    const levels = [
        { label: '',            color: 'transparent', width: '0%'   },
        { label: 'Weak',        color: '#d94f3d',      width: '25%'  },
        { label: 'Fair',        color: '#f59e0b',      width: '50%'  },
        { label: 'Good',        color: '#3b82f6',      width: '75%'  },
        { label: 'Strong',      color: '#1a7a4a',      width: '90%'  },
        { label: 'Very strong', color: '#1a7a4a',      width: '100%' },
    ];
    const lvl          = levels[Math.min(score, 5)];
    fill.style.width   = lvl.width;
    fill.style.background = lvl.color;
    label.textContent  = lvl.label;
    label.style.color  = lvl.color;
}

// Live match indicator
document.getElementById('confirm_password').addEventListener('input', function () {
    const pw  = document.getElementById('new_password').value;
    const msg = document.getElementById('matchMsg');
    if (!this.value) { msg.textContent = ''; return; }
    if (pw === this.value) {
        msg.textContent = '✓ Passwords match';
        msg.style.color = '#1a7a4a';
    } else {
        msg.textContent = '✗ Passwords do not match';
        msg.style.color = '#d94f3d';
    }
});

// Block submit if mismatch
document.getElementById('changePwForm').addEventListener('submit', function (e) {
    const pw = document.getElementById('new_password').value;
    const cf = document.getElementById('confirm_password').value;
    if (pw !== cf) {
        e.preventDefault();
        document.getElementById('confirm_password').focus();
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>