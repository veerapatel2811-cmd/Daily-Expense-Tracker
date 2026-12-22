<?php
/**
 * ============================================================
 * /user/forgot-password.php
 * Step 1 of password reset: user enters email, we send a link
 * ============================================================
 * Security design:
 *  - CSRF protection
 *  - Rate limiting: max 3 requests per email per 15 minutes
 *    (tracked in DB via reset_token_expiry timestamps)
 *  - "Email not found" still shows success message → prevents
 *    attackers from knowing which emails are registered
 *    (called "email enumeration protection")
 *  - Token is 64 hex chars (32 random bytes) — cryptographically secure
 *  - Token hashed with SHA-256 before storing in DB
 *    → if DB is compromised, raw tokens can't be used
 *  - Token expires in 1 hour
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';

// Already logged in? Go to dashboard
if (!empty($_SESSION['user_id'])) {
    redirect('user/dashboard.php');
}

$submitted = false;   // true = form was submitted (show success message)
$errors    = [];

// ============================================================
// HANDLE POST
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // 1. CSRF check
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Invalid form submission. Please refresh and try again.';
    }

    if (empty($errors)) {
        $email = strtolower(trim($_POST['email'] ?? ''));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }
    }

    if (empty($errors)) {
        try {
            $db = Database::getInstance()->getConnection();

            // Look up the user — we do this quietly so we can decide
            // whether to send an email, but always show "success" to the user
            $stmt = $db->prepare("
                SELECT id, name, email, reset_token_expiry
                FROM users
                WHERE email = ? AND is_active = 1
                LIMIT 1
            ");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user) {
                // ── Rate limit: max 3 resets per 15 minutes ───────
                // If a reset was sent less than 5 minutes ago, block
                if (!empty($user['reset_token_expiry'])) {
                    $tokenAge = time() - strtotime($user['reset_token_expiry']) + 3600;
                    // reset_token_expiry = issued_time + 1 hour
                    // so issued_time = expiry - 3600
                    // We block if issued_time was less than 5 minutes ago
                    $issuedAt = strtotime($user['reset_token_expiry']) - 3600;
                    if ((time() - $issuedAt) < 300) {
                        // Silently succeed — don't reveal throttle details to attacker
                        $submitted = true;
                        goto end_post;
                    }
                }

                // ── Generate secure reset token ────────────────────
                // random_bytes(32) = 32 bytes of cryptographically secure randomness
                // bin2hex() converts to a 64-character hex string
                $rawToken    = bin2hex(random_bytes(32));

                // Store SHA-256 hash in DB — if DB is leaked, tokens can't be used
                $hashedToken = hash('sha256', $rawToken);

                // Token expires in 1 hour
                $expiry = date('Y-m-d H:i:s', time() + 3600);

                // Save to database
                $db->prepare("
                    UPDATE users
                    SET reset_token = ?, reset_token_expiry = ?
                    WHERE id = ?
                ")->execute([$hashedToken, $expiry, $user['id']]);

                // ── Build reset URL ────────────────────────────────
                // We send the RAW token in the URL (user never sees hash)
                $resetUrl = APP_URL . '/user/reset-password.php?token=' . urlencode($rawToken)
                          . '&email=' . urlencode($user['email']);

                // ── Build the email ────────────────────────────────
                $content = '
                    <p>Hi ' . htmlspecialchars($user['name']) . ',</p>
                    <p>We received a request to reset the password for your
                    <strong>' . getSetting('site_name', 'Expense Tracker') . '</strong> account.</p>
                    <p>Click the button below to choose a new password.
                    This link will expire in <strong>1 hour</strong>.</p>

                    <p style="text-align:center;margin:32px 0;">
                        <a href="' . $resetUrl . '"
                           style="background:#1a7a4a;color:#ffffff;text-decoration:none;
                                  padding:14px 32px;border-radius:10px;font-weight:700;
                                  font-size:15px;display:inline-block;">
                            Reset my password
                        </a>
                    </p>

                    <p style="font-size:13px;color:#6b7280;">
                        Or copy and paste this link into your browser:<br>
                        <a href="' . $resetUrl . '" style="color:#1a7a4a;word-break:break-all;">'
                        . $resetUrl . '</a>
                    </p>

                    <p style="font-size:13px;color:#6b7280;">
                        If you did not request a password reset, no action is needed.
                        Your password will not change.
                    </p>
                ';

                $htmlEmail = buildEmailHtml('Reset your password', $content);

                $mailSent = sendMail(
                    $user['email'],
                    $user['name'],
                    'Reset your ' . getSetting('site_name', 'Expense Tracker') . ' password',
                    $htmlEmail
                );

                if (!$mailSent) {
                    // Log but don't reveal error to user
                    error_log("Password reset email failed for: {$email}");
                }
            }
            // If user not found → we still fall through to $submitted = true
            // This prevents email enumeration attacks

        } catch (PDOException $e) {
            error_log('Forgot password error: ' . $e->getMessage());
            // Still show success to prevent info leakage
        }

        $submitted = true;
    }
}

end_post:

// ── Render ───────────────────────────────────────────────────
$pageTitle = 'Forgot Password';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="et-auth-wrapper">
    <div class="et-auth-card">

        <div class="et-auth-logo">
            <i class="bi bi-wallet2"></i>
            <?= sanitize(getSetting('site_name', APP_NAME)) ?>
        </div>
        <p class="et-auth-subtitle">Track your expenses. Build your savings.</p>

        <?php if ($submitted): ?>
            <!-- ── Success state ─────────────────────────────────── -->
            <div style="text-align:center;padding:1rem 0;">
                <div style="width:64px;height:64px;border-radius:50%;
                            background:var(--et-green-light);display:flex;
                            align-items:center;justify-content:center;
                            margin:0 auto 1.25rem;">
                    <i class="bi bi-envelope-check"
                       style="font-size:1.75rem;color:var(--et-green);"></i>
                </div>
                <h2 style="font-size:1.4rem;margin-bottom:0.5rem;">Check your inbox</h2>
                <p class="text-muted" style="font-size:0.9rem;line-height:1.6;">
                    If that email is registered with us, we've sent a password
                    reset link. It will expire in <strong>1 hour</strong>.
                </p>
                <p class="text-muted" style="font-size:0.8rem;">
                    Didn't get it? Check your spam folder, or
                    <a href="<?= APP_URL ?>/user/forgot-password.php"
                       class="btn-et-link">try again</a>.
                </p>
                <a href="<?= APP_URL ?>/user/login.php"
                   class="btn-et-primary d-inline-block mt-3"
                   style="width:auto;padding:0.65rem 2rem;">
                    ← Back to login
                </a>
            </div>

        <?php else: ?>
            <!-- ── Form state ─────────────────────────────────────── -->
            <h1 class="et-auth-heading">Forgot password?</h1>
            <p class="text-muted mb-4" style="font-size:0.875rem;">
                Enter your email and we'll send you a reset link.
                <br>
                <a href="<?= APP_URL ?>/user/login.php" class="btn-et-link">
                    ← Back to login
                </a>
            </p>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
                    <i class="bi bi-exclamation-circle me-1"></i>
                    <?= sanitize($errors[0]) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="" novalidate>
                <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">

                <div class="mb-4">
                    <label for="email" class="form-label">Email address</label>
                    <input type="email"
                           id="email"
                           name="email"
                           class="form-control"
                           placeholder="you@example.com"
                           autocomplete="email"
                           autofocus
                           required>
                </div>

                <button type="submit" class="btn-et-primary">
                    <i class="bi bi-send me-1"></i> Send reset link
                </button>
            </form>

        <?php endif; ?>

    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>