<?php
/**
 * ============================================================
 * /includes/header.php
 * Shared HTML <head> + navigation bar
 * ============================================================
 * Usage: require_once __DIR__ . '/../includes/header.php';
 *
 * Optional: set $pageTitle before including this file
 *   $pageTitle = "My Page";
 *   require_once __DIR__ . '/../includes/header.php';
 * ============================================================
 */

// Load config if not already loaded
if (!function_exists('sanitize')) {
    require_once __DIR__ . '/../config/config.php';
}

$pageTitle   = $pageTitle   ?? APP_NAME;
$siteName    = getSetting('site_name', APP_NAME);
$siteLogo    = getSetting('site_logo', 'assets/images/logo.png');
$isLoggedIn  = !empty($_SESSION['user_id']);
$adminLogged = !empty($_SESSION['admin_id']);

// Determine active page for nav highlighting
$currentPage = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= sanitize($pageTitle) ?> — <?= sanitize($siteName) ?></title>

    <!-- Bootstrap 5.3 CSS -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css">

    <!-- Bootstrap Icons -->
    <link rel="stylesheet"
          href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <!-- Google Fonts: DM Sans + DM Serif Display -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600&family=DM+Serif+Display&display=swap"
          rel="stylesheet">

    <!-- Custom CSS -->
    <link rel="stylesheet" href="<?= APP_URL ?>/assets/css/style.css">
</head>
<body>

<!-- ── Navigation Bar ─────────────────────────────────────── -->
<nav class="navbar navbar-expand-lg et-navbar">
    <div class="container">

        <!-- Brand / Logo -->
        <a class="navbar-brand et-brand" href="<?= APP_URL ?>/user/dashboard.php">
            <?php if (!empty($siteLogo) && $siteLogo !== 'assets/images/logo.png' && file_exists(APP_ROOT . '/' . $siteLogo)): ?>
                <img src="<?= APP_URL . '/' . htmlspecialchars($siteLogo) ?>"
                     alt="<?= sanitize($siteName) ?>"
                     style="height:36px;width:auto;max-width:160px;object-fit:contain;">
            <?php else: ?>
                <i class="bi bi-wallet2"></i>
                <?= sanitize($siteName) ?>
            <?php endif; ?>
        </a>

        <!-- Mobile toggle -->
        <button class="navbar-toggler" type="button"
                data-bs-toggle="collapse" data-bs-target="#mainNav">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="mainNav">
            <?php if ($isLoggedIn): ?>
                <!-- Links for logged-in users -->
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'dashboard.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/dashboard.php">
                            <i class="bi bi-grid"></i> Dashboard
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'expenses.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/expenses.php">
                            <i class="bi bi-receipt"></i> Expenses
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'budgets.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/budgets.php">
                            <i class="bi bi-pie-chart"></i> Budgets
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'categories.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/categories.php">
                            <i class="bi bi-tags"></i> Categories
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'reports.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/reports.php">
                            <i class="bi bi-bar-chart"></i> Reports
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'prediction.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/prediction.php">
                            <i class="bi bi-graph-up-arrow"></i> Prediction
                        </a>
                    </li>
                </ul>

                <!-- User dropdown -->
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle et-user-menu" href="#"
                           data-bs-toggle="dropdown">
                            <i class="bi bi-person-circle"></i>
                            <?= sanitize($_SESSION['user_name'] ?? 'Account') ?>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li>
                                <a class="dropdown-item" href="<?= APP_URL ?>/user/settings.php">
                                    <i class="bi bi-gear"></i> Settings
                                </a>
                            </li>
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <a class="dropdown-item text-danger"
                                   href="<?= APP_URL ?>/user/logout.php">
                                    <i class="bi bi-box-arrow-right"></i> Logout
                                </a>
                            </li>
                        </ul>
                    </li>
                </ul>

            <?php else: ?>
                <!-- Links for guests -->
                <ul class="navbar-nav ms-auto">
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'login.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/login.php">
                            <i class="bi bi-box-arrow-in-right"></i> Login
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?= $currentPage === 'register.php' ? 'active' : '' ?>"
                           href="<?= APP_URL ?>/user/register.php">
                            <i class="bi bi-person-plus"></i> Register
                        </a>
                    </li>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</nav>

<!-- ── Page Content Wrapper ───────────────────────────────── -->
<main class="et-main">
    <div class="container">
        <?php showFlash(); ?>