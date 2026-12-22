<?php
/**
 * ============================================================
 * /admin/dashboard.php
 * Admin Dashboard — live stats, charts, recent activity
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';

$pageTitle = 'Dashboard';
require_once __DIR__ . '/includes/admin_header.php';

// ── Fetch all dashboard stats in one go ───────────────────────
try {
    $db = Database::getInstance()->getConnection();

    // Total counts
    $stats = $db->query("
        SELECT
            (SELECT COUNT(*) FROM users)                                AS total_users,
            (SELECT COUNT(*) FROM users WHERE is_active = 1)           AS active_users,
            (SELECT COUNT(*) FROM admins)                              AS total_admins,
            (SELECT COUNT(*) FROM expenses)                            AS total_expenses,
            (SELECT COALESCE(SUM(amount),0) FROM expenses)             AS total_exp_amount,
            (SELECT COALESCE(SUM(amount),0) FROM budgets)              AS total_budget_amount,
            (SELECT COALESCE(SUM(saved_amount),0) FROM savings)        AS total_savings,
            (SELECT COUNT(*) FROM categories)                          AS total_categories,
            (SELECT COUNT(*) FROM users WHERE DATE(created_at) = CURDATE()) AS new_users_today,
            (SELECT COUNT(*) FROM expenses WHERE DATE(created_at) = CURDATE()) AS expenses_today
    ")->fetch();

    // Monthly expense totals for the past 6 months (for bar chart)
    $monthlyExpenses = $db->query("
        SELECT
            DATE_FORMAT(expense_date, '%b %Y') AS month_label,
            SUM(amount) AS total
        FROM expenses
        WHERE expense_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
        GROUP BY YEAR(expense_date), MONTH(expense_date)
        ORDER BY YEAR(expense_date), MONTH(expense_date)
    ")->fetchAll();

    // Expense breakdown by category (top 6, for doughnut chart)
    $categoryBreakdown = $db->query("
        SELECT c.category_name, SUM(e.amount) AS total
        FROM expenses e
        JOIN categories c ON c.id = e.category_id
        GROUP BY e.category_id, c.category_name
        ORDER BY total DESC
        LIMIT 6
    ")->fetchAll();

    // Recent user registrations
    $recentUsers = $db->query("
        SELECT id, name, email, is_active, created_at
        FROM users
        ORDER BY created_at DESC
        LIMIT 8
    ")->fetchAll();

    // Recent expenses across all users
    $recentExpenses = $db->query("
        SELECT e.amount, e.expense_date, e.description,
               u.name AS user_name, c.category_name
        FROM expenses e
        JOIN users u ON u.id = e.user_id
        JOIN categories c ON c.id = e.category_id
        ORDER BY e.created_at DESC
        LIMIT 8
    ")->fetchAll();

} catch (PDOException $e) {
    error_log('Admin dashboard error: ' . $e->getMessage());
    $stats = [];
}

// Helper: format currency
$fmt = fn($v) => '₹' . number_format((float)$v, 2);

// Chart data as JSON
$chartMonths   = json_encode(array_column($monthlyExpenses,    'month_label'));
$chartExpenses = json_encode(array_column($monthlyExpenses,    'total'));
$chartCatNames = json_encode(array_column($categoryBreakdown,  'category_name'));
$chartCatVals  = json_encode(array_column($categoryBreakdown,  'total'));
?>

<!-- ── Stat Cards ─────────────────────────────────────────── -->
<div class="adm-stats-grid">

    <div class="adm-stat-card">
        <div class="adm-stat-icon" style="background:#eff6ff;color:#2563eb;">
            <i class="bi bi-people-fill"></i>
        </div>
        <div class="adm-stat-body">
            <div class="adm-stat-value"><?= number_format((int)($stats['total_users'] ?? 0)) ?></div>
            <div class="adm-stat-label">Total Users</div>
            <div class="adm-stat-change" style="color:#2563eb;">
                <i class="bi bi-person-plus"></i>
                <?= (int)($stats['new_users_today'] ?? 0) ?> new today
            </div>
        </div>
    </div>

    <div class="adm-stat-card">
        <div class="adm-stat-icon" style="background:#fef2f2;color:#dc2626;">
            <i class="bi bi-receipt-cutoff"></i>
        </div>
        <div class="adm-stat-body">
            <div class="adm-stat-value"><?= $fmt($stats['total_exp_amount'] ?? 0) ?></div>
            <div class="adm-stat-label">Total Expenses</div>
            <div class="adm-stat-change" style="color:#dc2626;">
                <i class="bi bi-receipt"></i>
                <?= (int)($stats['total_expenses'] ?? 0) ?> records
            </div>
        </div>
    </div>

    <div class="adm-stat-card">
        <div class="adm-stat-icon" style="background:#f0fdf4;color:#16a34a;">
            <i class="bi bi-pie-chart-fill"></i>
        </div>
        <div class="adm-stat-body">
            <div class="adm-stat-value"><?= $fmt($stats['total_budget_amount'] ?? 0) ?></div>
            <div class="adm-stat-label">Total Budgets Set</div>
            <div class="adm-stat-change" style="color:#16a34a;">
                <i class="bi bi-check-circle"></i>
                across all users
            </div>
        </div>
    </div>

    <div class="adm-stat-card">
        <div class="adm-stat-icon" style="background:#fdf4ff;color:#9333ea;">
            <i class="bi bi-piggy-bank-fill"></i>
        </div>
        <div class="adm-stat-body">
            <div class="adm-stat-value"><?= $fmt($stats['total_savings'] ?? 0) ?></div>
            <div class="adm-stat-label">Total Savings</div>
            <div class="adm-stat-change" style="color:#9333ea;">
                <i class="bi bi-graph-up-arrow"></i>
                all users combined
            </div>
        </div>
    </div>

    <div class="adm-stat-card">
        <div class="adm-stat-icon" style="background:#fffbeb;color:#d97706;">
            <i class="bi bi-tags-fill"></i>
        </div>
        <div class="adm-stat-body">
            <div class="adm-stat-value"><?= (int)($stats['total_categories'] ?? 0) ?></div>
            <div class="adm-stat-label">Categories</div>
        </div>
    </div>

    <div class="adm-stat-card">
        <div class="adm-stat-icon" style="background:#f0fdf4;color:#1a7a4a;">
            <i class="bi bi-shield-fill-check"></i>
        </div>
        <div class="adm-stat-body">
            <div class="adm-stat-value"><?= (int)($stats['total_admins'] ?? 0) ?></div>
            <div class="adm-stat-label">Admin Accounts</div>
            <div class="adm-stat-change" style="color:#1a7a4a;">
                <i class="bi bi-person-fill-check"></i>
                <?= (int)($stats['active_users'] ?? 0) ?> active users
            </div>
        </div>
    </div>

</div>

<!-- ── Charts Row ────────────────────────────────────────────── -->
<div class="adm-charts-grid">

    <!-- Monthly Expenses Bar Chart -->
    <div class="adm-card">
        <div class="adm-card-header">
            <div>
                <div class="adm-card-title">Monthly Expenses</div>
                <div style="font-size:12px;color:var(--adm-muted);">Last 6 months — all users</div>
            </div>
        </div>
        <div class="adm-card-body" style="padding:16px 20px;">
            <?php if (empty($monthlyExpenses)): ?>
                <div class="adm-empty">
                    <i class="bi bi-bar-chart"></i>
                    <p>No expense data yet.</p>
                </div>
            <?php else: ?>
                <canvas id="monthlyChart" height="220"></canvas>
            <?php endif; ?>
        </div>
    </div>

    <!-- Category Doughnut Chart -->
    <div class="adm-card">
        <div class="adm-card-header">
            <div>
                <div class="adm-card-title">Expenses by Category</div>
                <div style="font-size:12px;color:var(--adm-muted);">Top 6 categories</div>
            </div>
        </div>
        <div class="adm-card-body" style="padding:16px 20px;">
            <?php if (empty($categoryBreakdown)): ?>
                <div class="adm-empty">
                    <i class="bi bi-pie-chart"></i>
                    <p>No category data yet.</p>
                </div>
            <?php else: ?>
                <canvas id="categoryChart" height="220"></canvas>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- ── Recent Activity Tables ────────────────────────────────── -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;">

    <!-- Recent Users -->
    <div class="adm-card">
        <div class="adm-card-header">
            <div class="adm-card-title">Recent Registrations</div>
            <a href="<?= APP_URL ?>/admin/manage-users.php"
               class="adm-btn adm-btn-secondary" style="font-size:12px;padding:5px 10px;">
                View all
            </a>
        </div>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead>
                    <tr>
                        <th>User</th>
                        <th>Status</th>
                        <th>Joined</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($recentUsers)): ?>
                    <tr><td colspan="3" class="adm-empty" style="padding:24px;">
                        No users yet.
                    </td></tr>
                <?php else: ?>
                    <?php foreach ($recentUsers as $u): ?>
                    <tr>
                        <td>
                            <div style="font-weight:600;font-size:13px;">
                                <?= sanitize($u['name']) ?>
                            </div>
                            <div style="font-size:11px;color:var(--adm-muted);">
                                <?= sanitize($u['email']) ?>
                            </div>
                        </td>
                        <td>
                            <?php if ($u['is_active']): ?>
                                <span class="adm-badge adm-badge-green">Active</span>
                            <?php else: ?>
                                <span class="adm-badge adm-badge-red">Banned</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:12px;color:var(--adm-muted);">
                            <?= date('d M Y', strtotime($u['created_at'])) ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Recent Expenses -->
    <div class="adm-card">
        <div class="adm-card-header">
            <div class="adm-card-title">Recent Expenses</div>
        </div>
        <div class="adm-table-wrap">
            <table class="adm-table">
                <thead>
                    <tr>
                        <th>User / Category</th>
                        <th>Amount</th>
                        <th>Date</th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($recentExpenses)): ?>
                    <tr><td colspan="3" class="adm-empty" style="padding:24px;">
                        No expenses yet.
                    </td></tr>
                <?php else: ?>
                    <?php foreach ($recentExpenses as $ex): ?>
                    <tr>
                        <td>
                            <div style="font-weight:600;font-size:13px;">
                                <?= sanitize($ex['user_name']) ?>
                            </div>
                            <div style="font-size:11px;color:var(--adm-muted);">
                                <?= sanitize($ex['category_name']) ?>
                                <?php if ($ex['description']): ?>
                                    · <?= sanitize(mb_substr($ex['description'], 0, 28)) ?>
                                <?php endif; ?>
                            </div>
                        </td>
                        <td style="font-weight:600;color:var(--adm-red);">
                            <?= $fmt($ex['amount']) ?>
                        </td>
                        <td style="font-size:12px;color:var(--adm-muted);">
                            <?= date('d M Y', strtotime($ex['expense_date'])) ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- ── Chart.js initialization ───────────────────────────────── -->
<script>
const palette = ['#1a7a4a','#2563eb','#d97706','#9333ea','#dc2626','#0891b2'];

// Monthly bar chart
<?php if (!empty($monthlyExpenses)): ?>
new Chart(document.getElementById('monthlyChart'), {
    type: 'bar',
    data: {
        labels: <?= $chartMonths ?>,
        datasets: [{
            label: 'Total Expenses (₹)',
            data: <?= $chartExpenses ?>,
            backgroundColor: 'rgba(26,122,74,0.15)',
            borderColor: '#1a7a4a',
            borderWidth: 2,
            borderRadius: 6,
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
            y: {
                beginAtZero: true,
                grid: { color: '#f1f5f9' },
                ticks: {
                    font: { size: 11 },
                    callback: v => '₹' + Number(v).toLocaleString('en-IN')
                }
            },
            x: { grid: { display: false }, ticks: { font: { size: 11 } } }
        }
    }
});
<?php endif; ?>

// Category doughnut chart
<?php if (!empty($categoryBreakdown)): ?>
new Chart(document.getElementById('categoryChart'), {
    type: 'doughnut',
    data: {
        labels: <?= $chartCatNames ?>,
        datasets: [{
            data: <?= $chartCatVals ?>,
            backgroundColor: palette,
            borderWidth: 2,
            borderColor: '#fff',
            hoverOffset: 6,
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            legend: {
                position: 'bottom',
                labels: { font: { size: 11 }, padding: 12, boxWidth: 12 }
            }
        },
        cutout: '60%'
    }
});
<?php endif; ?>
</script>

<?php require_once __DIR__ . '/includes/admin_footer.php'; ?>