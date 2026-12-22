<?php
/**
 * ============================================================
 * /admin/settings.php  — Admin Settings Panel
 * ============================================================
 * Tabs: General | Email (SMTP) | Security
 * All settings saved to the `settings` DB table (key-value).
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';
requireAdminLogin();

$myId         = (int)$_SESSION['admin_id'];
$isSuperAdmin = ($_SESSION['admin_role'] === 'superadmin');

// ── Helper: upsert one setting ────────────────────────────────
function saveSetting(PDO $db, string $key, string $value): void {
    $db->prepare("INSERT INTO settings (setting_key, setting_val) VALUES (?,?)
                  ON DUPLICATE KEY UPDATE setting_val = VALUES(setting_val)")
       ->execute([$key, $value]);
}

$success   = '';
$errors    = [];
$activeTab = $_GET['tab'] ?? 'general';

// ============================================================
// AJAX: Test email
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['ajax_test_email'])) {
    header('Content-Type: application/json');
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success'=>false,'message'=>'Security check failed.']); exit;
    }
    $toEmail = trim($_POST['test_to'] ?? '');
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success'=>false,'message'=>'Invalid email address.']); exit;
    }
    $siteName = getSetting('site_name','Expense Tracker');
    $html = buildEmailHtml('SMTP Test Successful! ✅',
        "<p>Hi there,</p>
         <p>This is a <strong>test email</strong> from <strong>{$siteName}</strong> admin panel.</p>
         <p>If you received this, your SMTP settings are working correctly.</p>
         <p style='font-size:13px;color:#64748b;'>Sent: " . date('d M Y H:i:s') . "</p>");
    $sent = sendMail($toEmail, 'Test', 'SMTP Test — '.$siteName, $html);
    echo json_encode([
        'success' => $sent,
        'message' => $sent
            ? "Test email sent to {$toEmail} successfully!"
            : "Failed. Check your SMTP credentials and PHP error log.",
    ]);
    exit;
}

// ============================================================
// FORM SUBMISSIONS
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST['ajax_test_email'])) {

    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'Security check failed. Please refresh and try again.';
    } else {
        $tab       = $_POST['tab'] ?? 'general';
        $activeTab = $tab;

        try {
            $db = Database::getInstance()->getConnection();

            // ── GENERAL ──────────────────────────────────
            if ($tab === 'general') {
                $siteName = trim($_POST['site_name'] ?? '');

                if (strlen($siteName) < 2)    $errors[] = 'Site name must be at least 2 characters.';
                if (strlen($siteName) > 100)  $errors[] = 'Site name cannot exceed 100 characters.';

                if (empty($errors)) {
                    saveSetting($db, 'site_name', $siteName);

                    // Handle logo upload if provided
                    if (!empty($_FILES['site_logo']['name'])) {
                        $uploadErr = validateImageUpload($_FILES['site_logo']);
                        if ($uploadErr) {
                            $errors[] = $uploadErr;
                        } else {
                            $ext       = strtolower(pathinfo($_FILES['site_logo']['name'], PATHINFO_EXTENSION));
                            $filename  = 'logo_' . time() . '.' . $ext;
                            $uploadDir = rtrim(APP_ROOT, '/\\') . DIRECTORY_SEPARATOR
                                       . 'uploads' . DIRECTORY_SEPARATOR . 'logos' . DIRECTORY_SEPARATOR;

                            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

                            $dest = $uploadDir . $filename;
                            if (move_uploaded_file($_FILES['site_logo']['tmp_name'], $dest)) {
                                // Delete old logo
                                $old = getSetting('site_logo', '');
                                if (strpos($old, 'uploads/logos/') !== false) {
                                    $oldPath = rtrim(APP_ROOT,'/\\') . DIRECTORY_SEPARATOR
                                             . str_replace('/', DIRECTORY_SEPARATOR, $old);
                                    if (file_exists($oldPath)) @unlink($oldPath);
                                }
                                saveSetting($db, 'site_logo', 'uploads/logos/' . $filename);
                                $success .= ' Logo uploaded successfully.';
                            } else {
                                $errors[] = 'Failed to save logo file.';
                            }
                        }
                    }

                    if (empty($errors)) {
                        $success = 'General settings saved successfully.' . (isset($success) ? $success : '');
                    }
                }
            }

            // ── EMAIL ─────────────────────────────────────
            elseif ($tab === 'email') {
                if (!$isSuperAdmin) {
                    $errors[] = 'Only superadmins can change email settings.';
                } else {
                    $smtpHost      = trim($_POST['smtp_host']       ?? '');
                    $smtpPort      = trim($_POST['smtp_port']       ?? '587');
                    $smtpUser      = trim($_POST['smtp_user']       ?? '');
                    $smtpPass      =      $_POST['smtp_pass']       ?? '';
                    $smtpFromEmail = trim($_POST['smtp_from_email'] ?? '');
                    $smtpFromName  = trim($_POST['smtp_from_name']  ?? '');

                    if (empty($smtpHost))                                     $errors[] = 'SMTP host is required.';
                    if (!is_numeric($smtpPort) || (int)$smtpPort < 1)        $errors[] = 'Invalid SMTP port.';
                    if (!filter_var($smtpFromEmail, FILTER_VALIDATE_EMAIL))   $errors[] = 'Invalid From Email address.';

                    if (empty($errors)) {
                        saveSetting($db, 'smtp_host',       $smtpHost);
                        saveSetting($db, 'smtp_port',       $smtpPort);
                        saveSetting($db, 'smtp_user',       $smtpUser);
                        if (!empty($smtpPass)) saveSetting($db, 'smtp_pass', $smtpPass);
                        saveSetting($db, 'smtp_from_email', $smtpFromEmail);
                        saveSetting($db, 'smtp_from_name',  $smtpFromName);
                        $success = 'Email settings saved successfully.';
                    }
                }
            }

            // ── SECURITY: Change Password ─────────────────
            elseif ($tab === 'security') {
                $curPw  = $_POST['current_password']  ?? '';
                $newPw  = $_POST['new_password']       ?? '';
                $conPw  = $_POST['confirm_password']   ?? '';

                if (empty($curPw))                      $errors[] = 'Please enter your current password.';
                if (strlen($newPw) < 8)                 $errors[] = 'New password must be at least 8 characters.';
                if (!preg_match('/[A-Z]/', $newPw))     $errors[] = 'New password needs at least one uppercase letter.';
                if (!preg_match('/[0-9]/', $newPw))     $errors[] = 'New password needs at least one number.';
                if ($newPw !== $conPw)                  $errors[] = 'New passwords do not match.';
                if ($curPw === $newPw)                  $errors[] = 'New password must differ from current.';

                if (empty($errors)) {
                    $stmt = $db->prepare("SELECT password FROM admins WHERE id=? LIMIT 1");
                    $stmt->execute([$myId]);
                    $admin = $stmt->fetch();

                    if (!$admin || !password_verify($curPw, $admin['password'])) {
                        $errors[] = 'Current password is incorrect.';
                    } else {
                        $hash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 12]);
                        $db->prepare("UPDATE admins SET password=? WHERE id=?")->execute([$hash, $myId]);
                        session_regenerate_id(true);
                        $success = 'Password changed successfully.';
                    }
                }
            }

        } catch (PDOException $e) {
            error_log('Admin settings save: ' . $e->getMessage());
            $errors[] = 'Database error: ' . $e->getMessage();
        }
    }
}

// ── Load current settings ─────────────────────────────────────
$set = [];
$keys = ['site_name','site_logo',
         'smtp_host','smtp_port','smtp_user','smtp_from_email','smtp_from_name'];
foreach ($keys as $k) $set[$k] = getSetting($k, '');

// Defaults
if (empty($set['site_name'])) $set['site_name'] = 'Expense Tracker';
if (empty($set['smtp_port'])) $set['smtp_port'] = '587';

$logoUrl = !empty($set['site_logo']) && file_exists(APP_ROOT.'/'.$set['site_logo'])
           ? APP_URL . '/' . $set['site_logo'] : null;

$pageTitle = 'Settings';
require_once __DIR__ . '/includes/admin_header.php';
?>

<style>
.set-tabs{display:flex;gap:4px;border-bottom:1px solid var(--adm-border);margin-bottom:24px;flex-wrap:wrap;}
.set-tab{display:flex;align-items:center;gap:7px;padding:10px 18px;font-size:13.5px;font-weight:500;
         color:var(--adm-muted);border:none;border-bottom:2px solid transparent;background:none;
         cursor:pointer;text-decoration:none;transition:color .15s,border-color .15s;margin-bottom:-1px;}
.set-tab:hover{color:var(--adm-text);}
.set-tab.active{color:var(--adm-green);border-bottom-color:var(--adm-green);font-weight:600;}
.set-card{background:var(--adm-card);border:1px solid var(--adm-border);border-radius:var(--adm-radius-lg);
          box-shadow:var(--adm-shadow);margin-bottom:20px;}
.set-hd{padding:16px 22px;border-bottom:1px solid var(--adm-border);display:flex;align-items:center;gap:12px;}
.set-hd-icon{width:36px;height:36px;border-radius:9px;display:flex;align-items:center;
             justify-content:center;font-size:16px;flex-shrink:0;}
.set-hd-title{font-size:14px;font-weight:700;color:var(--adm-text);margin:0;}
.set-hd-sub{font-size:12px;color:var(--adm-muted);margin:0;}
.set-bd{padding:22px;}
.set-row{display:grid;grid-template-columns:200px 1fr;gap:16px;align-items:flex-start;
         padding:16px 0;border-bottom:1px solid #f1f5f9;}
.set-row:last-child{border-bottom:none;padding-bottom:0;}
.set-row:first-child{padding-top:0;}
.set-lbl{font-size:13px;font-weight:600;color:var(--adm-text);display:block;margin-bottom:3px;}
.set-hint{font-size:11.5px;color:var(--adm-muted);line-height:1.5;}
.pw-wrap{position:relative;}
.pw-wrap .adm-form-control{padding-right:40px;}
.pw-eye{position:absolute;right:10px;top:50%;transform:translateY(-50%);
        background:none;border:none;color:var(--adm-muted);cursor:pointer;font-size:15px;padding:0;}
.strength-bar{height:4px;border-radius:2px;background:#e2e8f0;margin-top:6px;overflow:hidden;}
.strength-fill{height:100%;border-radius:2px;width:0%;transition:width .3s,background .3s;}
.upload-zone{border:2px dashed var(--adm-border);border-radius:var(--adm-radius);padding:24px;
             text-align:center;cursor:pointer;transition:all .2s;background:#fafafa;}
.upload-zone:hover,.upload-zone.over{border-color:var(--adm-green);background:var(--adm-green-lt);}
@media(max-width:600px){.set-row{grid-template-columns:1fr;}}
</style>

<!-- Page header -->
<div class="adm-section-header" style="margin-bottom:20px;">
    <div>
        <div class="adm-section-title">Settings</div>
        <div class="adm-section-sub">Configure your application preferences.</div>
    </div>
</div>

<!-- Alerts -->
<?php if ($success): ?>
<div class="alert alert-success" style="display:flex;align-items:center;gap:8px;">
    <i class="bi bi-check-circle-fill"></i> <?= sanitize($success) ?>
</div>
<?php endif; ?>
<?php if (!empty($errors)): ?>
<div class="alert alert-danger">
    <i class="bi bi-exclamation-circle-fill me-1"></i>
    <?= count($errors)===1 ? sanitize($errors[0]) : '<ul class="mb-0 ps-3 mt-1">'.implode('',array_map(fn($e)=>'<li>'.sanitize($e).'</li>',$errors)).'</ul>' ?>
</div>
<?php endif; ?>

<!-- Tabs -->
<div class="set-tabs">
    <?php foreach ([
        ['general',    'bi-sliders',     'General'],
        ['email',      'bi-envelope-at', 'Email (SMTP)'],
        ['security',   'bi-shield-lock', 'Security'],
    ] as [$tid,$icon,$label]): ?>
    <a href="?tab=<?= $tid ?>" class="set-tab <?= $activeTab===$tid?'active':'' ?>">
        <i class="bi <?= $icon ?>"></i> <?= $label ?>
    </a>
    <?php endforeach; ?>
</div>

<!-- ════════════════════════════════════════════════
     GENERAL
     ════════════════════════════════════════════════ -->
<?php if ($activeTab==='general'): ?>
<form method="POST" enctype="multipart/form-data">
    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
    <input type="hidden" name="tab"        value="general">

    <div class="set-card">
        <div class="set-hd">
            <div class="set-hd-icon" style="background:#e8f5ee;color:var(--adm-green);">
                <i class="bi bi-globe"></i>
            </div>
            <div>
                <p class="set-hd-title">Site Information</p>
                <p class="set-hd-sub">Basic details shown across the application.</p>
            </div>
        </div>
        <div class="set-bd">

            <div class="set-row">
                <div>
                    <label class="set-lbl" for="site_name">Site Name</label>
                    <span class="set-hint">Shown in browser tab, emails and navbar.</span>
                </div>
                <input type="text" id="site_name" name="site_name" class="adm-form-control"
                       value="<?= sanitize($set['site_name']) ?>" maxlength="100" required>
            </div>

            <!-- Current logo -->
            <div class="set-row">
                <div><label class="set-lbl">Current Logo</label>
                <span class="set-hint">Shows in navbar and emails.</span></div>
                <div style="display:flex;align-items:center;gap:16px;">
                    <?php if ($logoUrl): ?>
                    <img src="<?= htmlspecialchars($logoUrl) ?>" id="logoPreview"
                         style="height:64px;width:auto;max-width:160px;object-fit:contain;
                                border:1px solid var(--adm-border);border-radius:10px;padding:4px;background:#f9fafb;">
                    <?php else: ?>
                    <div id="logoPlaceholder"
                         style="width:64px;height:64px;border-radius:10px;border:1px dashed var(--adm-border);
                                background:#f9fafb;display:flex;align-items:center;justify-content:center;
                                color:var(--adm-muted);font-size:24px;">
                        <i class="bi bi-image"></i>
                    </div>
                    <img id="logoPreview" src="" style="display:none;height:64px;width:auto;
                         max-width:160px;object-fit:contain;border:1px solid var(--adm-border);
                         border-radius:10px;padding:4px;background:#f9fafb;">
                    <?php endif; ?>
                    <div>
                        <div style="font-size:13px;font-weight:500;margin-bottom:4px;">
                            <?= $logoUrl ? basename($set['site_logo']) : 'No logo uploaded' ?>
                        </div>
                        <div style="font-size:12px;color:var(--adm-muted);">
                            JPG, PNG, WEBP — Max 5 MB<br>
                            Recommended: 200×50 px
                        </div>
                    </div>
                </div>
            </div>

            <!-- Upload new logo -->
            <div class="set-row">
                <div><label class="set-lbl">Upload New Logo</label>
                <span class="set-hint">Replaces the existing logo.</span></div>
                <div>
                    <div class="upload-zone" id="dropZone"
                         onclick="document.getElementById('logoFile').click()"
                         ondragover="event.preventDefault();this.classList.add('over')"
                         ondragleave="this.classList.remove('over')"
                         ondrop="handleDrop(event)">
                        <i class="bi bi-cloud-upload" style="font-size:1.75rem;color:var(--adm-muted);display:block;margin-bottom:8px;"></i>
                        <div style="font-size:13px;font-weight:600;margin-bottom:4px;">Drop file here or click to browse</div>
                        <div id="fileName" style="font-size:12px;color:var(--adm-muted);">No file selected</div>
                    </div>
                    <input type="file" id="logoFile" name="site_logo" accept="image/*"
                           style="display:none;" onchange="previewLogo(this)">
                </div>
            </div>

        </div>
    </div>

    <div style="display:flex;justify-content:flex-end;">
        <button type="submit" class="adm-btn adm-btn-primary" style="padding:10px 28px;">
            <i class="bi bi-check-lg me-1"></i> Save General Settings
        </button>
    </div>
</form>

<!-- ════════════════════════════════════════════════
     EMAIL
     ════════════════════════════════════════════════ -->
<?php elseif ($activeTab==='email'): ?>

<?php if (!$isSuperAdmin): ?>
<div class="set-card"><div class="set-bd" style="text-align:center;padding:50px;">
    <i class="bi bi-lock" style="font-size:2.5rem;opacity:.3;display:block;margin-bottom:12px;"></i>
    <p style="font-weight:600;">Superadmin access only</p>
    <p style="font-size:13px;color:var(--adm-muted);">Only superadmins can change email settings.</p>
</div></div>
<?php else: ?>

<form method="POST">
    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
    <input type="hidden" name="tab"        value="email">

    <div class="set-card" style="margin-bottom:16px;">
        <div class="set-hd">
            <div class="set-hd-icon" style="background:#eff6ff;color:#2563eb;">
                <i class="bi bi-envelope-at"></i>
            </div>
            <div>
                <p class="set-hd-title">SMTP Configuration</p>
                <p class="set-hd-sub">Used for password resets and budget alert emails.</p>
            </div>
        </div>
        <div class="set-bd">

            <div class="set-row">
                <div><label class="set-lbl" for="smtp_host">SMTP Host</label>
                <span class="set-hint">e.g. smtp.mailtrap.io<br>smtp.gmail.com</span></div>
                <input type="text" id="smtp_host" name="smtp_host" class="adm-form-control"
                       value="<?= sanitize($set['smtp_host']) ?>" placeholder="smtp.mailtrap.io">
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="smtp_port">SMTP Port</label>
                <span class="set-hint">587 = STARTTLS (recommended)<br>465 = SSL</span></div>
                <select id="smtp_port" name="smtp_port" class="adm-form-control">
                    <?php foreach (['587'=>'587 — STARTTLS (Recommended)','465'=>'465 — SSL','25'=>'25 — Plain'] as $p=>$l): ?>
                    <option value="<?= $p ?>" <?= $set['smtp_port']===$p?'selected':'' ?>><?= $l ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="smtp_user">SMTP Username</label>
                <span class="set-hint">Your SMTP username or API key.</span></div>
                <input type="text" id="smtp_user" name="smtp_user" class="adm-form-control"
                       value="<?= sanitize($set['smtp_user']) ?>" placeholder="you@email.com"
                       autocomplete="off">
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="smtp_pass">SMTP Password</label>
                <span class="set-hint">Leave blank to keep current password.<br>
                Gmail: use an App Password.</span></div>
                <div class="pw-wrap">
                    <input type="password" id="smtp_pass" name="smtp_pass" class="adm-form-control"
                           placeholder="Leave blank to keep current" autocomplete="new-password">
                    <button type="button" class="pw-eye" onclick="togglePw('smtp_pass','eyeSMTP')">
                        <i class="bi bi-eye" id="eyeSMTP"></i>
                    </button>
                </div>
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="smtp_from_email">From Email</label>
                <span class="set-hint">Address shown in recipient's inbox.</span></div>
                <input type="email" id="smtp_from_email" name="smtp_from_email" class="adm-form-control"
                       value="<?= sanitize($set['smtp_from_email']) ?>" placeholder="noreply@yoursite.com">
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="smtp_from_name">From Name</label>
                <span class="set-hint">Sender name shown in inbox.</span></div>
                <input type="text" id="smtp_from_name" name="smtp_from_name" class="adm-form-control"
                       value="<?= sanitize($set['smtp_from_name']) ?>" placeholder="Expense Tracker">
            </div>

        </div>
    </div>

    <div style="display:flex;justify-content:flex-end;gap:10px;margin-bottom:20px;">
        <button type="submit" class="adm-btn adm-btn-primary" style="padding:10px 28px;">
            <i class="bi bi-check-lg me-1"></i> Save Email Settings
        </button>
    </div>
</form>

<!-- Test email -->
<div class="set-card" style="margin-bottom:20px;">
    <div class="set-hd">
        <div class="set-hd-icon" style="background:#f0fdf4;color:#16a34a;">
            <i class="bi bi-send-check"></i>
        </div>
        <div>
            <p class="set-hd-title">Send Test Email</p>
            <p class="set-hd-sub">Verify your SMTP configuration is working.</p>
        </div>
    </div>
    <div class="set-bd">
        <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <div style="flex:1;min-width:220px;">
                <label class="adm-form-label">Send test to</label>
                <input type="email" id="testAddr" class="adm-form-control" placeholder="your@email.com">
            </div>
            <button type="button" id="testBtn" onclick="sendTest()" class="adm-btn adm-btn-secondary" style="height:38px;">
                <i class="bi bi-send me-1"></i> Send Test
            </button>
        </div>
        <div id="testResult" style="display:none;margin-top:10px;font-size:13px;
             padding:10px 14px;border-radius:10px;"></div>
    </div>
</div>

<!-- Provider guide -->
<div class="set-card">
    <div class="set-hd">
        <div class="set-hd-icon" style="background:#fffbeb;color:#d97706;"><i class="bi bi-info-circle"></i></div>
        <div><p class="set-hd-title">Recommended Free SMTP Providers</p>
        <p class="set-hd-sub">Use one of these to send emails reliably.</p></div>
    </div>
    <div class="set-bd" style="padding:16px 22px;">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;">
        <?php foreach ([
            ['Mailtrap','Best for dev — catches all emails, free forever.','smtp.mailtrap.io','587','https://mailtrap.io','#2563eb'],
            ['Brevo','300 emails/day free, good for production.','smtp-relay.brevo.com','587','https://brevo.com','#1a7a4a'],
            ['Gmail','Use App Password (not real password). Enable 2FA first.','smtp.gmail.com','587','https://myaccount.google.com/apppasswords','#d94f3d'],
        ] as [$nm,$desc,$host,$port,$url,$color]): ?>
        <div style="border:1px solid #e2e8f0;border-radius:10px;padding:14px;border-left:3px solid <?= $color ?>;">
            <div style="font-weight:700;font-size:13px;color:<?= $color ?>;margin-bottom:4px;"><?= $nm ?></div>
            <div style="font-size:12px;color:var(--adm-muted);margin-bottom:8px;line-height:1.5;"><?= $desc ?></div>
            <div style="font-size:11px;font-family:monospace;background:#f9fafb;padding:6px 8px;border-radius:6px;margin-bottom:8px;">
                Host: <?= $host ?><br>Port: <?= $port ?>
            </div>
            <a href="<?= $url ?>" target="_blank" style="font-size:12px;color:<?= $color ?>;text-decoration:none;font-weight:500;">
                Get credentials →
            </a>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
</div>

<?php endif; // end superadmin check for email ?>

<!-- ════════════════════════════════════════════════
     SECURITY
     ════════════════════════════════════════════════ -->
<?php elseif ($activeTab==='security'): ?>

<form method="POST" style="max-width:640px;" onsubmit="return showSuccessAfterSubmit();">
    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
    <input type="hidden" name="tab"        value="security">

    <div class="set-card">
        <div class="set-hd">
            <div class="set-hd-icon" style="background:#fdecea;color:#d94f3d;"><i class="bi bi-shield-lock"></i></div>
            <div>
                <p class="set-hd-title">Change Admin Password</p>
                <p class="set-hd-sub">Verify your identity before setting a new password.</p>
            </div>
        </div>
        <div class="set-bd">

            <div class="set-row">
                <div><label class="set-lbl" for="current_password">Current Password</label>
                <span class="set-hint">Required to verify your identity.</span></div>
                <div class="pw-wrap">
                    <input type="password" id="current_password" name="current_password"
                           class="adm-form-control" placeholder="Enter current password"
                           autocomplete="current-password">
                    <button type="button" class="pw-eye" onclick="togglePw('current_password','eyeA')">
                        <i class="bi bi-eye" id="eyeA"></i>
                    </button>
                </div>
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="new_password">New Password</label>
                <span class="set-hint">Min 8 chars, 1 uppercase, 1 number.</span></div>
                <div>
                    <div class="pw-wrap">
                        <input type="password" id="new_password" name="new_password"
                               class="adm-form-control" placeholder="Min 8 chars, 1 uppercase, 1 number"
                               autocomplete="new-password" oninput="checkStrength(this.value)">
                        <button type="button" class="pw-eye" onclick="togglePw('new_password','eyeB')">
                            <i class="bi bi-eye" id="eyeB"></i>
                        </button>
                    </div>
                    <div class="strength-bar"><div class="strength-fill" id="sFill"></div></div>
                    <small id="sLabel" style="font-size:11.5px;color:var(--adm-muted);"></small>
                </div>
            </div>

            <div class="set-row">
                <div><label class="set-lbl" for="confirm_password">Confirm New Password</label>
                <span class="set-hint">Must match the new password.</span></div>
                <div>
                    <div class="pw-wrap">
                        <input type="password" id="confirm_password" name="confirm_password"
                               class="adm-form-control" placeholder="Re-enter new password"
                               autocomplete="new-password" oninput="checkMatch()">
                        <button type="button" class="pw-eye" onclick="togglePw('confirm_password','eyeC')">
                            <i class="bi bi-eye" id="eyeC"></i>
                        </button>
                    </div>
                    <small id="matchMsg" style="font-size:11.5px;display:block;margin-top:4px;"></small>
                </div>
            </div>

            <!-- Requirements checklist -->
            <div style="padding:12px 16px;background:#f8fafc;border-radius:10px;margin-top:4px;">
                <div style="font-size:12px;font-weight:600;color:var(--adm-text);margin-bottom:8px;">Requirements:</div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:4px;">
                    <?php foreach ([
                        ['rLen','At least 8 characters'],
                        ['rUpper','1 uppercase letter (A-Z)'],
                        ['rNum','1 number (0-9)'],
                        ['rMatch','Passwords match'],
                    ] as [$rid,$rtxt]): ?>
                    <div id="<?= $rid ?>" style="font-size:12px;color:var(--adm-muted);display:flex;align-items:center;gap:5px;">
                        <i class="bi bi-circle" style="font-size:9px;"></i> <?= $rtxt ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>

        </div>
    </div>

    <div style="display:flex;justify-content:flex-end;margin-top:16px;">
        <button type="submit" class="adm-btn adm-btn-primary" style="padding:10px 28px;">
            <i class="bi bi-shield-check me-1"></i> Change Password
        </button>
    </div>
</form>

<!-- Session info -->
<div class="set-card" style="max-width:640px;margin-top:20px;">
    <div class="set-hd">
        <div class="set-hd-icon" style="background:#fffbeb;color:#d97706;"><i class="bi bi-person-badge"></i></div>
        <div><p class="set-hd-title">Current Session</p><p class="set-hd-sub">Your active login details.</p></div>
    </div>
    <div class="set-bd">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:20px;font-size:13px;">
            <div>
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--adm-muted);margin-bottom:4px;">Logged in as</div>
                <div style="font-weight:600;"><?= sanitize($_SESSION['admin_name']??'') ?></div>
                <div style="color:var(--adm-muted);font-size:12px;"><?= sanitize($_SESSION['admin_email']??'') ?></div>
            </div>
            <div>
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--adm-muted);margin-bottom:4px;">Role</div>
                <span class="adm-badge <?= $isSuperAdmin?'adm-badge-purple':'adm-badge-blue' ?>">
                    <?= $isSuperAdmin?'★ Superadmin':'Admin' ?>
                </span>
            </div>
            <div>
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--adm-muted);margin-bottom:4px;">Session started</div>
                <div style="font-weight:500;">
                    <?= isset($_SESSION['admin_login_time'])?date('d M Y, H:i',$_SESSION['admin_login_time']):'—' ?>
                </div>
            </div>
            <div>
                <div style="font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--adm-muted);margin-bottom:4px;">Action</div>
                <a href="<?= APP_URL ?>/admin/logout.php"
                   style="color:#d94f3d;text-decoration:none;font-weight:500;font-size:13px;">
                    <i class="bi bi-box-arrow-left me-1"></i> Logout
                </a>
            </div>
        </div>
    </div>
</div>

<?php endif; // end tab blocks ?>

<!-- ── JavaScript ─────────────────────────────────────────── -->
<script>
'use strict';
const CSRF_TOKEN = '<?= csrfToken() ?>';

/* Password show/hide */
function togglePw(id, iconId) {
    const inp  = document.getElementById(id);
    const icon = document.getElementById(iconId);
    inp.type   = inp.type === 'password' ? 'text' : 'password';
    icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
}

/* Strength meter */
function checkStrength(pw) {
    const fill  = document.getElementById('sFill');
    const label = document.getElementById('sLabel');
    if (!fill) return;

    const len   = pw.length >= 8;
    const upper = /[A-Z]/.test(pw);
    const num   = /[0-9]/.test(pw);

    setReq('rLen',   len);
    setReq('rUpper', upper);
    setReq('rNum',   num);
    checkMatch();

    let score = 0;
    if (len)   score++;
    if (upper) score++;
    if (num)   score++;
    if (/[^A-Za-z0-9]/.test(pw)) score++;
    if (pw.length >= 12) score++;

    const lvls = [
        {l:'',            c:'transparent',w:'0%'},
        {l:'Weak',        c:'#d94f3d',    w:'25%'},
        {l:'Fair',        c:'#f59e0b',    w:'50%'},
        {l:'Good',        c:'#2563eb',    w:'75%'},
        {l:'Strong',      c:'#1a7a4a',    w:'90%'},
        {l:'Very strong', c:'#1a7a4a',    w:'100%'},
    ];
    const lv = lvls[Math.min(score,5)];
    fill.style.width      = lv.w;
    fill.style.background = lv.c;
    label.textContent     = lv.l;
    label.style.color     = lv.c;
}

function setReq(id, pass) {
    const el = document.getElementById(id);
    if (!el) return;
    el.style.color      = pass ? '#1a7a4a' : 'var(--adm-muted)';
    el.style.fontWeight = pass ? '600' : '400';
    const icon = el.querySelector('i');
    if (icon) icon.className = pass ? 'bi bi-check-circle-fill' : 'bi bi-circle';
}

function checkMatch() {
    const pw  = document.getElementById('new_password')?.value     || '';
    const cf  = document.getElementById('confirm_password')?.value || '';
    const msg = document.getElementById('matchMsg');
    if (!msg) return;
    setReq('rMatch', pw && pw === cf);
    if (!cf) { msg.textContent=''; return; }
    if (pw === cf) { msg.textContent='✓ Passwords match'; msg.style.color='#1a7a4a'; }
    else           { msg.textContent='✗ Passwords do not match'; msg.style.color='#d94f3d'; }
}

/* Show success message after password change */
function showSuccessAfterSubmit() {
    // Check if we're on the security tab and form is being submitted
    const currentTab = new URLSearchParams(window.location.search).get('tab') || 'general';
    if (currentTab === 'security') {
        // Store success message in sessionStorage to display after reload
        sessionStorage.setItem('passwordChanged', 'true');
    }
    return true;
}

/* Check for stored success message on page load */
document.addEventListener('DOMContentLoaded', function() {
    if (sessionStorage.getItem('passwordChanged')) {
        sessionStorage.removeItem('passwordChanged');
        // Show success alert
        const alertHtml = '<div class="alert alert-success" style="display:flex;align-items:center;gap:8px;"><i class="bi bi-check-circle-fill"></i> Password changed successfully.</div>';
        const tabsDiv = document.querySelector('.set-tabs');
        if (tabsDiv && tabsDiv.nextElementSibling) {
            tabsDiv.nextElementSibling.insertAdjacentHTML('beforebegin', alertHtml);
        }
    }
});
}

/* Logo preview */
function previewLogo(input) {
    if (!input.files?.[0]) return;
    document.getElementById('fileName').textContent = input.files[0].name;
    const reader = new FileReader();
    reader.onload = e => {
        const prev = document.getElementById('logoPreview');
        const ph   = document.getElementById('logoPlaceholder');
        if (prev) { prev.src = e.target.result; prev.style.display='block'; }
        if (ph)   ph.style.display = 'none';
    };
    reader.readAsDataURL(input.files[0]);
}

function handleDrop(e) {
    e.preventDefault();
    document.getElementById('dropZone').classList.remove('over');
    const file = e.dataTransfer.files[0];
    if (!file?.type.startsWith('image/')) { alert('Please drop an image file.'); return; }
    const dt  = new DataTransfer(); dt.items.add(file);
    const inp = document.getElementById('logoFile');
    inp.files = dt.files;
    previewLogo(inp);
}

/* SMTP test email */
async function sendTest() {
    const btn    = document.getElementById('testBtn');
    const addr   = document.getElementById('testAddr').value.trim();
    const result = document.getElementById('testResult');
    if (!addr) { document.getElementById('testAddr').focus(); return; }
    btn.disabled = true;
    btn.innerHTML = '<i class="bi bi-hourglass-split me-1"></i> Sending…';
    result.style.display = 'none';

    const body = new URLSearchParams();
    body.append('ajax_test_email', '1');
    body.append('test_to',         addr);
    body.append('csrf_token',      CSRF_TOKEN);

    try {
        const res  = await fetch('settings.php', {
            method: 'POST',
            headers: {'Content-Type':'application/x-www-form-urlencoded'},
            body: body.toString(),
        });
        const data = await res.json();
        result.style.display    = 'block';
        result.style.background = data.success ? '#e8f5ee' : '#fdecea';
        result.style.color      = data.success ? '#145c38' : '#7f1d1d';
        result.innerHTML = `<i class="bi ${data.success?'bi-check-circle-fill':'bi-exclamation-circle-fill'} me-1"></i>${data.message}`;
    } catch(e) {
        result.style.display='block'; result.style.background='#fdecea';
        result.style.color='#7f1d1d'; result.textContent='Network error. Try again.';
    }
    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-send me-1"></i> Send Test';
}
</script>

<?php require_once __DIR__ . '/includes/admin_footer.php'; ?>