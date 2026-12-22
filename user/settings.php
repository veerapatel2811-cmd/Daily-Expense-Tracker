<?php
/**
 * ============================================================
 * /user/settings.php
 * User Settings — Change Password + Profile
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

try {
    $db   = Database::getInstance()->getConnection();
    $stmt = $db->prepare("SELECT name, email FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
} catch (PDOException $e) {
    $user = ['name' => '', 'email' => ''];
}

$pageTitle = 'Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="mb-4">
    <h1 class="et-page-title">Settings</h1>
    <p class="et-page-subtitle">Manage your account preferences.</p>
</div>

<div class="row g-4">

    <!-- ── Account info card ────────────────────────────── -->
    <div class="col-md-4">
        <div class="et-card" style="text-align:center;padding:2rem 1.5rem;">
            <div style="width:72px;height:72px;border-radius:50%;
                        background:var(--et-green-light);display:flex;
                        align-items:center;justify-content:center;
                        margin:0 auto 1rem;font-size:1.75rem;
                        font-weight:700;color:var(--et-green);">
                <?= strtoupper(substr($user['name'], 0, 1)) ?>
            </div>
            <div style="font-weight:600;font-size:1rem;margin-bottom:4px;">
                <?= sanitize($user['name']) ?>
            </div>
            <div style="font-size:.85rem;color:var(--et-muted);">
                <?= sanitize($user['email']) ?>
            </div>

            <hr style="border-color:var(--et-border);margin:1.25rem 0;">

            <nav style="display:flex;flex-direction:column;gap:4px;text-align:left;">
                <?php $navLink = 'display:flex;align-items:center;gap:8px;padding:9px 12px;
                    border-radius:10px;text-decoration:none;font-size:.875rem;
                    font-weight:500;color:var(--et-muted);transition:all .15s;'; ?>
                <a href="#security" style="<?= $navLink ?>"
                   onmouseenter="this.style.background='var(--et-green-light)';this.style.color='var(--et-green)'"
                   onmouseleave="this.style.background='';this.style.color='var(--et-muted)'">
                    <i class="bi bi-shield-lock"></i> Security
                </a>
                <a href="<?= APP_URL ?>/user/reports.php" style="<?= $navLink ?>"
                   onmouseenter="this.style.background='var(--et-green-light)';this.style.color='var(--et-green)'"
                   onmouseleave="this.style.background='';this.style.color='var(--et-muted)'">
                    <i class="bi bi-bar-chart"></i> Reports
                </a>
                <a href="<?= APP_URL ?>/user/savings.php" style="<?= $navLink ?>"
                   onmouseenter="this.style.background='var(--et-green-light)';this.style.color='var(--et-green)'"
                   onmouseleave="this.style.background='';this.style.color='var(--et-muted)'">
                    <i class="bi bi-piggy-bank"></i> Savings
                </a>
                <a href="<?= APP_URL ?>/user/logout.php"
                   style="<?= $navLink ?>color:#d94f3d;"
                   onmouseenter="this.style.background='#fdecea'"
                   onmouseleave="this.style.background=''">
                    <i class="bi bi-box-arrow-right"></i> Sign Out
                </a>
            </nav>
        </div>
    </div>

    <!-- ── Right column ─────────────────────────────────── -->
    <div class="col-md-8">

        <!-- Security -->
        <div class="et-card mb-4" id="security">
            <div style="padding-bottom:1rem;margin-bottom:1rem;
                        border-bottom:1px solid var(--et-border);">
                <h2 style="font-family:var(--font-display);font-size:1.15rem;margin:0;">
                    <i class="bi bi-shield-lock me-2" style="color:var(--et-green);"></i>
                    Security
                </h2>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;
                        flex-wrap:wrap;gap:12px;padding:.75rem 0;
                        border-bottom:1px solid #f1f5f9;">
                <div>
                    <div style="font-weight:500;font-size:.9rem;">Password</div>
                    <div style="font-size:.8rem;color:var(--et-muted);">
                        Last changed: use a strong, unique password.
                    </div>
                </div>
                <a href="<?= APP_URL ?>/user/change-password.php"
                   class="btn btn-outline-secondary"
                   style="border-radius:10px;font-size:.825rem;padding:.45rem 1rem;">
                    <i class="bi bi-key me-1"></i> Change Password
                </a>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;
                        flex-wrap:wrap;gap:12px;padding:.75rem 0;">
                <div>
                    <div style="font-weight:500;font-size:.9rem;">Account</div>
                    <div style="font-size:.8rem;color:var(--et-muted);">
                        Registered: <?= sanitize($user['email']) ?>
                    </div>
                </div>
                <span style="font-size:.8rem;padding:3px 10px;border-radius:20px;
                             background:#e8f5ee;color:#1a7a4a;font-weight:600;">
                    Active
                </span>
            </div>
        </div>

        <!-- Quick links -->
        <div class="et-card">
            <div style="padding-bottom:1rem;margin-bottom:1rem;
                        border-bottom:1px solid var(--et-border);">
                <h2 style="font-family:var(--font-display);font-size:1.15rem;margin:0;">
                    <i class="bi bi-grid me-2" style="color:var(--et-green);"></i>
                    Quick Access
                </h2>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                <?php
                $quickLinks = [
                    ['categories.php',  'bi-tags',        'Categories',    'Manage your spending categories'],
                    ['budgets.php',     'bi-pie-chart',   'Budgets',       'Set monthly spending limits'],
                    ['expenses.php',    'bi-receipt',     'Expenses',      'Log and track expenses'],
                    ['savings.php',     'bi-piggy-bank',  'Savings',       'View your savings history'],
                    ['reports.php',     'bi-bar-chart',   'Reports',       'Charts and financial reports'],
                    ['bill-scanner.php','bi-camera',      'Bill Scanner',  'Scan receipts automatically'],
                ];
                foreach ($quickLinks as [$href, $icon, $label, $desc]):
                ?>
                <a href="<?= APP_URL ?>/user/<?= $href ?>"
                   style="display:flex;align-items:flex-start;gap:10px;padding:.875rem;
                          border-radius:10px;border:1px solid var(--et-border);
                          text-decoration:none;color:var(--et-text);transition:all .15s;"
                   onmouseenter="this.style.borderColor='var(--et-green)';this.style.background='var(--et-green-light)'"
                   onmouseleave="this.style.borderColor='var(--et-border)';this.style.background=''">
                    <i class="bi <?= $icon ?>"
                       style="font-size:1.1rem;color:var(--et-green);margin-top:1px;flex-shrink:0;"></i>
                    <div>
                        <div style="font-weight:600;font-size:.85rem;"><?= $label ?></div>
                        <div style="font-size:.75rem;color:var(--et-muted);margin-top:1px;"><?= $desc ?></div>
                    </div>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>