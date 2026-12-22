<?php
/**
 * ============================================================
 * /admin/includes/admin_header.php
 * Admin panel shared header + sidebar navigation
 * ============================================================
 * Usage at top of every admin page:
 *   $pageTitle = 'Dashboard';
 *   require_once __DIR__ . '/includes/admin_header.php';
 * ============================================================
 */

if (!function_exists('sanitize')) {
    require_once __DIR__ . '/../../config/config.php';
}

// Must be admin to see any admin page
requireAdminLogin();

$pageTitle   = $pageTitle ?? 'Admin Panel';
$siteName    = getSetting('site_name', APP_NAME);
$siteLogo    = getSetting('site_logo', '');
$adminName   = sanitize($_SESSION['admin_name']  ?? 'Admin');
$adminRole   = sanitize($_SESSION['admin_role']  ?? 'admin');
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($pageTitle) ?> — <?= sanitize($siteName) ?> Admin</title>

    <!-- Bootstrap 5.3 -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600&family=DM+Serif+Display&display=swap"
          rel="stylesheet">
    <!-- Chart.js (for dashboard) -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
    <!-- Admin CSS -->
    <link rel="stylesheet" href="<?= APP_URL ?>/admin/assets/admin.css">
</head>
<body>

<!-- ── Sidebar ───────────────────────────────────────────────── -->
<aside class="adm-sidebar" id="adminSidebar">

    <!-- Brand -->
    <div class="adm-sidebar-brand">
        <?php if (!empty($siteLogo) && file_exists(APP_ROOT . '/' . $siteLogo)): ?>
            <img src="<?= APP_URL ?>/<?= htmlspecialchars($siteLogo) ?>" 
                 alt="<?= sanitize($siteName) ?>" 
                 style="height:34px; width:auto; max-width:120px; object-fit:contain; margin-right:10px;">
            <span class="adm-brand-text" style="font-size:14px;"><?= sanitize($siteName) ?></span>
        <?php else: ?>
            <span class="adm-brand-icon"><i class="bi bi-wallet2"></i></span>
            <span class="adm-brand-text"><?= sanitize($siteName) ?></span>
        <?php endif; ?>
    </div>

    <!-- Nav label -->
    <div class="adm-nav-label">MAIN MENU</div>

    <nav class="adm-nav">
        <a href="<?= APP_URL ?>/admin/dashboard.php"
           class="adm-nav-link <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>">
            <i class="bi bi-grid-1x2"></i>
            <span>Dashboard</span>
        </a>
        <a href="<?= APP_URL ?>/admin/manage-users.php"
           class="adm-nav-link <?= $currentPage === 'manage-users.php' ? 'active' : '' ?>">
            <i class="bi bi-people"></i>
            <span>Users</span>
        </a>
        <a href="<?= APP_URL ?>/admin/manage-admins.php"
           class="adm-nav-link <?= $currentPage === 'manage-admins.php' ? 'active' : '' ?>">
            <i class="bi bi-shield-check"></i>
            <span>Admins</span>
        </a>
    </nav>

    <div class="adm-nav-label mt-3">SYSTEM</div>
    <nav class="adm-nav">
        <a href="<?= APP_URL ?>/admin/settings.php"
           class="adm-nav-link <?= $currentPage === 'settings.php' ? 'active' : '' ?>">
            <i class="bi bi-gear"></i>
            <span>Settings</span>
        </a>
        <a href="<?= APP_URL ?>/admin/logout.php" class="adm-nav-link adm-nav-logout">
            <i class="bi bi-box-arrow-left"></i>
            <span>Logout</span>
        </a>
    </nav>

    <!-- Admin info at bottom of sidebar -->
    <div class="adm-sidebar-footer">
        <div class="adm-admin-avatar">
            <?= strtoupper(substr($_SESSION['admin_name'] ?? 'A', 0, 1)) ?>
        </div>
        <div class="adm-admin-info">
            <div class="adm-admin-name"><?= $adminName ?></div>
            <div class="adm-admin-role"><?= ucfirst($adminRole) ?></div>
        </div>
    </div>
</aside>

<!-- ── Main content area ─────────────────────────────────────── -->
<div class="adm-layout">

    <!-- Top bar -->
    <header class="adm-topbar">
        <button class="adm-sidebar-toggle" onclick="toggleSidebar()" title="Toggle menu">
            <i class="bi bi-list"></i>
        </button>
        <h1 class="adm-topbar-title"><?= sanitize($pageTitle) ?></h1>
        <div class="adm-topbar-right">
            <span class="adm-badge-role"><?= ucfirst($adminRole) ?></span>
            <a href="<?= APP_URL ?>/admin/logout.php"
               class="adm-topbar-logout" title="Logout">
                <i class="bi bi-box-arrow-right"></i>
            </a>
        </div>
    </header>

    <!-- Flash messages -->
    <div class="adm-content">
        <?php showFlash(); ?>