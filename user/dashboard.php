<?php
/**
 * /user/dashboard.php — Full version (replaces Phase 2 placeholder)
 */
require_once __DIR__ . '/../config/config.php';
requireUserLogin();

$userId   = getCurrentUserId();
$userName = sanitize($_SESSION['user_name'] ?? 'User');

try {
    $db = Database::getInstance()->getConnection();
    $cm = (int)date('n');
    $cy = (int)date('Y');

    $row = $db->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN MONTH(expense_date)=? AND YEAR(expense_date)=? THEN amount END),0) AS spent_this_month,
            COALESCE(SUM(amount),0) AS spent_total,
            COUNT(*) AS total_count
        FROM expenses WHERE user_id=?
    ");
    $row->execute([$cm, $cy, $userId]);
    $exp = $row->fetch();

    $bud = $db->prepare("SELECT COALESCE(SUM(amount),0) FROM budgets WHERE user_id=? AND month=? AND year=?");
    $bud->execute([$userId, $cm, $cy]);
    $budgetThisMonth = (float)$bud->fetchColumn();

    $sav = $db->prepare("SELECT COALESCE(SUM(saved_amount),0) FROM savings WHERE user_id=?");
    $sav->execute([$userId]);
    $totalSavings = (float)$sav->fetchColumn();

    $catCount = $db->prepare("SELECT COUNT(*) FROM categories WHERE user_id=?");
    $catCount->execute([$userId]);
    $totalCategories = (int)$catCount->fetchColumn();

    $recent = $db->prepare("
        SELECT e.amount, e.expense_date, e.description, c.category_name
        FROM expenses e JOIN categories c ON c.id=e.category_id
        WHERE e.user_id=? ORDER BY e.expense_date DESC, e.id DESC LIMIT 5
    ");
    $recent->execute([$userId]);
    $recentExpenses = $recent->fetchAll();

    $monthly = $db->prepare("
        SELECT DATE_FORMAT(expense_date,'%b') AS lbl, SUM(amount) AS total
        FROM expenses WHERE user_id=?
          AND expense_date >= DATE_SUB(CURDATE(), INTERVAL 6 MONTH)
        GROUP BY YEAR(expense_date), MONTH(expense_date)
        ORDER BY YEAR(expense_date), MONTH(expense_date)
    ");
    $monthly->execute([$userId]);
    $monthlyData = $monthly->fetchAll();

    $budVsAct = $db->prepare("
        SELECT c.category_name, b.amount AS budget,
               COALESCE(SUM(e.amount),0) AS spent
        FROM budgets b
        JOIN categories c ON c.id=b.category_id
        LEFT JOIN expenses e ON e.category_id=b.category_id AND e.user_id=b.user_id
                            AND MONTH(e.expense_date)=b.month AND YEAR(e.expense_date)=b.year
        WHERE b.user_id=? AND b.month=? AND b.year=?
        GROUP BY b.id, c.category_name, b.amount ORDER BY c.category_name LIMIT 6
    ");
    $budVsAct->execute([$userId, $cm, $cy]);
    $budgetProgress = $budVsAct->fetchAll();

    $topCats = $db->prepare("
        SELECT c.category_name, SUM(e.amount) AS total
        FROM expenses e JOIN categories c ON c.id=e.category_id
        WHERE e.user_id=? AND MONTH(e.expense_date)=? AND YEAR(e.expense_date)=?
        GROUP BY e.category_id ORDER BY total DESC LIMIT 5
    ");
    $topCats->execute([$userId, $cm, $cy]);
    $topCategories = $topCats->fetchAll();

} catch (PDOException $e) {
    error_log('Dashboard: ' . $e->getMessage());
    $exp = ['spent_this_month'=>0,'spent_total'=>0,'total_count'=>0];
    $budgetThisMonth = $totalSavings = $totalCategories = 0;
    $recentExpenses  = $monthlyData = $budgetProgress = $topCategories = [];
}

$remaining   = $budgetThisMonth - (float)$exp['spent_this_month'];
$chartLabels = json_encode(array_column($monthlyData, 'lbl'));
$chartValues = json_encode(array_column($monthlyData, 'total'));
$greeting    = date('H') < 12 ? 'Good morning' : (date('H') < 17 ? 'Good afternoon' : 'Good evening');
$pageTitle   = 'Dashboard';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="mb-4">
    <h1 class="et-page-title"><?= $greeting ?>, <?= $userName ?>! 👋</h1>
    <p class="et-page-subtitle">Here's your financial overview for <?= date('F Y') ?>.</p>
</div>

<!-- Stat cards -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:14px;margin-bottom:24px;">
<?php
$cards = [
    ['icon'=>'bi-receipt-cutoff','label'=>'Spent This Month','val'=>formatCurrency($exp['spent_this_month']),'color'=>'#d94f3d','bg'=>'#fdecea'],
    ['icon'=>'bi-pie-chart-fill','label'=>'Budget This Month','val'=>formatCurrency($budgetThisMonth),'color'=>'#2563eb','bg'=>'#eff6ff'],
    ['icon'=>'bi-arrow-left-right','label'=>'Remaining','val'=>formatCurrency(max(0,$remaining)),'color'=>$remaining>=0?'#1a7a4a':'#d94f3d','bg'=>$remaining>=0?'#e8f5ee':'#fdecea'],
    ['icon'=>'bi-piggy-bank-fill','label'=>'Total Savings','val'=>formatCurrency($totalSavings),'color'=>'#9333ea','bg'=>'#f5f3ff'],
    ['icon'=>'bi-receipt','label'=>'Transactions','val'=>number_format($exp['total_count']),'color'=>'#d97706','bg'=>'#fffbeb'],
    ['icon'=>'bi-tags-fill','label'=>'Categories','val'=>$totalCategories,'color'=>'#0891b2','bg'=>'#ecfeff'],
];
foreach ($cards as $c): ?>
<div class="et-card" style="padding:1.1rem 1.25rem;display:flex;align-items:flex-start;gap:12px;">
    <div style="width:40px;height:40px;border-radius:10px;background:<?= $c['bg'] ?>;
                display:flex;align-items:center;justify-content:center;flex-shrink:0;">
        <i class="bi <?= $c['icon'] ?>" style="font-size:1.1rem;color:<?= $c['color'] ?>;"></i>
    </div>
    <div>
        <div style="font-size:1.25rem;font-weight:700;color:<?= $c['color'] ?>;line-height:1.1;">
            <?= $c['val'] ?>
        </div>
        <div style="font-size:.72rem;color:var(--et-muted);text-transform:uppercase;letter-spacing:.04em;margin-top:3px;">
            <?= $c['label'] ?>
        </div>
    </div>
</div>
<?php endforeach; ?>
</div>

<!-- Charts row -->
<div style="display:grid;grid-template-columns:1.5fr 1fr;gap:16px;margin-bottom:20px;">
    <div class="et-card">
        <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);font-weight:600;font-size:.875rem;">
            Spending Trend — Last 6 Months
        </div>
        <div style="padding:16px 18px;">
            <?php if (empty($monthlyData)): ?>
            <div style="text-align:center;padding:40px;color:var(--et-muted);font-size:.85rem;">
                <i class="bi bi-bar-chart" style="font-size:2rem;opacity:.25;display:block;margin-bottom:8px;"></i>
                No expense data yet.
            </div>
            <?php else: ?>
            <canvas id="trendChart" height="200"></canvas>
            <?php endif; ?>
        </div>
    </div>

    <div class="et-card">
        <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);font-weight:600;font-size:.875rem;">
            Budget Progress — <?= date('M Y') ?>
        </div>
        <div style="padding:16px 18px;">
            <?php if (empty($budgetProgress)): ?>
            <div style="text-align:center;padding:20px;color:var(--et-muted);font-size:.825rem;">
                <i class="bi bi-pie-chart" style="font-size:1.75rem;opacity:.25;display:block;margin-bottom:8px;"></i>
                No budgets set.
                <a href="<?= APP_URL ?>/user/budgets.php" style="color:var(--et-green);display:block;margin-top:6px;">Set budgets →</a>
            </div>
            <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:14px;">
                <?php foreach ($budgetProgress as $b):
                    $pct   = $b['budget'] > 0 ? min(100, round(($b['spent']/$b['budget'])*100)) : 0;
                    $color = $pct >= 100 ? '#d94f3d' : ($pct >= 80 ? '#f59e0b' : '#1a7a4a');
                ?>
                <div>
                    <div style="display:flex;justify-content:space-between;font-size:.8rem;margin-bottom:4px;">
                        <span style="font-weight:500;"><?= sanitize($b['category_name']) ?></span>
                        <span style="color:<?= $color ?>;font-weight:600;"><?= $pct ?>%</span>
                    </div>
                    <div style="background:#f1f5f9;border-radius:4px;height:7px;overflow:hidden;">
                        <div style="width:<?= $pct ?>%;height:100%;background:<?= $color ?>;border-radius:4px;"></div>
                    </div>
                    <div style="display:flex;justify-content:space-between;font-size:.72rem;color:var(--et-muted);margin-top:2px;">
                        <span><?= formatCurrency($b['spent']) ?> spent</span>
                        <span><?= formatCurrency($b['budget']) ?> budget</span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Recent + Top categories -->
<div style="display:grid;grid-template-columns:1.5fr 1fr;gap:16px;">
    <div class="et-card">
        <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);
                    display:flex;justify-content:space-between;align-items:center;">
            <span style="font-weight:600;font-size:.875rem;">Recent Expenses</span>
            <a href="<?= APP_URL ?>/user/expenses.php" style="font-size:.8rem;color:var(--et-green);text-decoration:none;font-weight:500;">View all →</a>
        </div>
        <?php if (empty($recentExpenses)): ?>
        <div style="text-align:center;padding:40px;color:var(--et-muted);font-size:.85rem;">
            No expenses yet. <a href="<?= APP_URL ?>/user/expenses.php" style="color:var(--et-green);display:block;margin-top:6px;">Add your first →</a>
        </div>
        <?php else: ?>
        <?php foreach ($recentExpenses as $ex): ?>
        <div style="padding:11px 18px;border-bottom:1px solid #f1f5f9;display:flex;justify-content:space-between;align-items:center;">
            <div>
                <div style="font-size:.875rem;font-weight:500;">
                    <?= $ex['description'] ? sanitize($ex['description']) : sanitize($ex['category_name']) ?>
                </div>
                <div style="font-size:.775rem;color:var(--et-muted);margin-top:1px;">
                    <?= sanitize($ex['category_name']) ?> · <?= formatDate($ex['expense_date']) ?>
                </div>
            </div>
            <div style="font-weight:700;color:#d94f3d;font-size:.9rem;"><?= formatCurrency($ex['amount']) ?></div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="et-card">
        <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);font-weight:600;font-size:.875rem;">
            Top Categories — <?= date('M') ?>
        </div>
        <?php if (empty($topCategories)): ?>
        <div style="text-align:center;padding:40px;color:var(--et-muted);font-size:.825rem;">No data this month.</div>
        <?php else: ?>
        <?php
        $catMax    = max(array_column($topCategories, 'total')) ?: 1;
        $catColors = ['#1a7a4a','#2563eb','#d97706','#9333ea','#d94f3d'];
        ?>
        <div style="padding:16px 18px;display:flex;flex-direction:column;gap:12px;">
            <?php foreach ($topCategories as $i => $cat):
                $pct   = round(($cat['total'] / $catMax) * 100);
                $color = $catColors[$i % count($catColors)];
            ?>
            <div>
                <div style="display:flex;justify-content:space-between;font-size:.8rem;margin-bottom:4px;">
                    <span style="font-weight:500;"><?= sanitize($cat['category_name']) ?></span>
                    <span style="color:<?= $color ?>;font-weight:600;"><?= formatCurrency($cat['total']) ?></span>
                </div>
                <div style="background:#f1f5f9;border-radius:4px;height:6px;overflow:hidden;">
                    <div style="width:<?= $pct ?>%;height:100%;background:<?= $color ?>;border-radius:4px;"></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Prediction teaser card -->
<div class="et-card mt-4 mb-4" style="background:linear-gradient(135deg,#1a7a4a 0%,#145c38 100%);
     border:none;color:#fff;padding:1.5rem 1.75rem;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">
        <div>
            <div style="font-family:var(--font-display);font-size:1.15rem;margin-bottom:4px;">
                🔮 Smart Budget Prediction
            </div>
            <div style="font-size:.85rem;opacity:.85;max-width:480px;">
                See AI-powered predictions for next month's spending and get
                smart budget recommendations based on your history.
            </div>
        </div>
        <a href="<?= APP_URL ?>/user/prediction.php"
           style="background:rgba(255,255,255,0.18);color:#fff;border:1.5px solid rgba(255,255,255,0.4);
                  border-radius:10px;padding:.6rem 1.25rem;font-size:.875rem;font-weight:600;
                  text-decoration:none;white-space:nowrap;display:flex;align-items:center;gap:6px;
                  transition:background .15s;"
           onmouseover="this.style.background='rgba(255,255,255,0.28)'"
           onmouseout="this.style.background='rgba(255,255,255,0.18)'">
            <i class="bi bi-graph-up-arrow"></i> View Predictions
        </a>
    </div>
</div>

<!-- Quick actions -->
<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:20px;">
<?php
$actions = [
    ['href'=>'expenses.php',    'icon'=>'bi-plus-circle', 'label'=>'Add Expense'],
    ['href'=>'budgets.php',     'icon'=>'bi-pie-chart',   'label'=>'Set Budget'],
    ['href'=>'bill-scanner.php','icon'=>'bi-camera',      'label'=>'Scan Bill'],
    ['href'=>'reports.php',     'icon'=>'bi-bar-chart',   'label'=>'View Reports'],
    ['href'=>'savings.php',     'icon'=>'bi-piggy-bank',  'label'=>'My Savings'],
];
foreach ($actions as $a): ?>
<a href="<?= APP_URL ?>/user/<?= $a['href'] ?>"
   class="btn btn-outline-secondary"
   style="border-radius:10px;font-size:.85rem;padding:.5rem 1rem;
          display:flex;align-items:center;gap:6px;text-decoration:none;
          color:var(--et-text);border-color:var(--et-border);">
    <i class="bi <?= $a['icon'] ?>" style="color:var(--et-green);"></i>
    <?= $a['label'] ?>
</a>
<?php endforeach; ?>
</div>

<?php if (!empty($monthlyData)): ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('trendChart'), {
    type: 'line',
    data: {
        labels: <?= $chartLabels ?>,
        datasets: [{
            label: 'Expenses',
            data: <?= $chartValues ?>,
            borderColor: '#1a7a4a',
            backgroundColor: 'rgba(26,122,74,0.08)',
            borderWidth: 2.5,
            pointBackgroundColor: '#1a7a4a',
            pointRadius: 4,
            tension: 0.4,
            fill: true,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display:false } },
        scales: {
            y: { beginAtZero:true, grid:{color:'#f1f5f9'},
                 ticks:{ font:{size:11}, callback: v=>'<?= getCurrency() ?>'+Number(v).toLocaleString('en-IN') }},
            x: { grid:{display:false}, ticks:{ font:{size:11} }}
        }
    }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>