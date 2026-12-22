<?php
/**
 * ============================================================
 * /user/reports.php
 * Reports — monthly/yearly charts + print/PDF export
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

$filterYear  = (int)($_GET['year']  ?? date('Y'));
$filterMonth = $_GET['month'] ?? 'all'; // 'all' or 1-12

try {
    $db = Database::getInstance()->getConnection();

    // Monthly expense totals for selected year (bar chart)
    $monthlyData = $db->prepare("
        SELECT MONTH(expense_date) AS month, SUM(amount) AS total
        FROM expenses
        WHERE user_id=? AND YEAR(expense_date)=?
        GROUP BY MONTH(expense_date)
        ORDER BY MONTH(expense_date)
    ");
    $monthlyData->execute([$userId, $filterYear]);
    $monthlyRaw = $monthlyData->fetchAll();

    // Build full 12-month array (0 for months with no data)
    $monthlyTotals = array_fill(1, 12, 0);
    foreach ($monthlyRaw as $r) $monthlyTotals[(int)$r['month']] = (float)$r['total'];

    // Expense by category (doughnut)
    $whereMonth = $filterMonth !== 'all' ? "AND MONTH(expense_date)=?" : "";
    $catParams  = $filterMonth !== 'all'
        ? [$userId, $filterYear, (int)$filterMonth]
        : [$userId, $filterYear];

    $catData = $db->prepare("
        SELECT c.category_name, SUM(e.amount) AS total
        FROM expenses e
        JOIN categories c ON c.id = e.category_id
        WHERE e.user_id=? AND YEAR(e.expense_date)=? {$whereMonth}
        GROUP BY e.category_id, c.category_name
        ORDER BY total DESC
    ");
    $catData->execute($catParams);
    $categoryData = $catData->fetchAll();

    // Budget vs actual (horizontal bar)
    $budgetVsActual = $db->prepare("
        SELECT c.category_name,
               b.amount AS budget,
               COALESCE(SUM(e.amount),0) AS spent
        FROM budgets b
        JOIN categories c ON c.id = b.category_id
        LEFT JOIN expenses e ON e.category_id = b.category_id
                             AND e.user_id = b.user_id
                             AND MONTH(e.expense_date)=b.month
                             AND YEAR(e.expense_date)=b.year
        WHERE b.user_id=? AND b.year=?
        GROUP BY b.id, c.category_name, b.amount
        ORDER BY c.category_name
    ");
    $budgetVsActual->execute([$userId, $filterYear]);
    $bvData = $budgetVsActual->fetchAll();

    // Detailed expense list for table
    $expWhere = $filterMonth !== 'all' ? "AND MONTH(e.expense_date)=?" : "";
    $expParams = $filterMonth !== 'all'
        ? [$userId, $filterYear, (int)$filterMonth]
        : [$userId, $filterYear];

    $expList = $db->prepare("
        SELECT e.expense_date, e.amount, e.description, c.category_name
        FROM expenses e
        JOIN categories c ON c.id = e.category_id
        WHERE e.user_id=? AND YEAR(e.expense_date)=? {$expWhere}
        ORDER BY e.expense_date DESC
    ");
    $expList->execute($expParams);
    $expenseList = $expList->fetchAll();

    // Summary totals
    $totalSpent   = array_sum(array_column($expenseList, 'amount'));
    $totalSavings = $db->prepare("
        SELECT COALESCE(SUM(saved_amount),0) FROM savings
        WHERE user_id=? AND year=?
    ");
    $totalSavings->execute([$userId, $filterYear]);
    $totalSavings = (float)$totalSavings->fetchColumn();

    // Available years
    $yearList = $db->prepare("
        SELECT DISTINCT YEAR(expense_date) AS yr FROM expenses
        WHERE user_id=? ORDER BY yr DESC
    ");
    $yearList->execute([$userId]);
    $availYears = $yearList->fetchAll(PDO::FETCH_COLUMN);
    if (empty($availYears)) $availYears = [(int)date('Y')];

} catch (PDOException $e) {
    error_log('Reports: ' . $e->getMessage());
    $monthlyTotals = array_fill(1,12,0);
    $categoryData  = [];
    $bvData        = [];
    $expenseList   = [];
    $totalSpent    = $totalSavings = 0;
    $availYears    = [(int)date('Y')];
}

$monthNames  = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
$palette     = ['#1a7a4a','#2563eb','#d97706','#9333ea','#dc2626','#0891b2','#65a30d','#ea580c'];

// Chart data as JSON
$chartMonthLabels  = json_encode($monthNames);
$chartMonthData    = json_encode(array_values($monthlyTotals));
$chartCatLabels    = json_encode(array_column($categoryData, 'category_name'));
$chartCatData      = json_encode(array_column($categoryData, 'total'));
$chartBvLabels     = json_encode(array_column($bvData, 'category_name'));
$chartBvBudget     = json_encode(array_column($bvData, 'budget'));
$chartBvSpent      = json_encode(array_column($bvData, 'spent'));

$months = [1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',
           7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'];

$pageTitle = 'Reports';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4"
     id="reportHeader">
    <div>
        <h1 class="et-page-title">Reports</h1>
        <p class="et-page-subtitle">
            <?= $filterMonth === 'all' ? "Full year" : $months[(int)$filterMonth] ?>
            <?= $filterYear ?> — financial overview.
        </p>
    </div>
    <div style="display:flex;gap:8px;" class="no-print">
        <button onclick="window.print()"
                class="btn btn-outline-secondary" style="border-radius:10px;font-size:.875rem;">
            <i class="bi bi-printer me-1"></i> Print / Save PDF
        </button>
    </div>
</div>

<!-- ── Filters ──────────────────────────────────────────────── -->
<form method="GET" class="et-card mb-4 no-print"
      style="padding:14px 18px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
    <div>
        <label class="form-label">Year</label>
        <select name="year" class="form-control form-select" style="height:36px;font-size:.875rem;">
            <?php foreach ($availYears as $y): ?>
            <option value="<?= $y ?>" <?= $y === $filterYear ? 'selected' : '' ?>><?= $y ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label class="form-label">Month</label>
        <select name="month" class="form-control form-select" style="height:36px;font-size:.875rem;">
            <option value="all" <?= $filterMonth === 'all' ? 'selected' : '' ?>>Full Year</option>
            <?php foreach ($months as $n => $mn): ?>
            <option value="<?= $n ?>" <?= (string)$n === $filterMonth ? 'selected' : '' ?>>
                <?= $mn ?>
            </option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="btn-et-primary" style="width:auto;padding:.5rem 1.25rem;height:36px;">
        <i class="bi bi-funnel me-1"></i> Filter
    </button>
</form>

<!-- ── Summary Stats ────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));
            gap:12px;margin-bottom:20px;">
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.35rem;font-weight:700;color:#d94f3d;">
            <?= formatCurrency($totalSpent) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Total Spent</div>
    </div>
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.35rem;font-weight:700;color:#1a7a4a;">
            <?= formatCurrency($totalSavings) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Total Saved</div>
    </div>
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.35rem;font-weight:700;color:#3b82f6;">
            <?= count($expenseList) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Transactions</div>
    </div>
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.35rem;font-weight:700;color:#9333ea;">
            <?= count($categoryData) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Categories Used</div>
    </div>
</div>

<!-- ── Charts Row ───────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px;"
     class="charts-grid">

    <!-- Monthly Bar Chart -->
    <div class="et-card">
        <div style="padding:14px 18px 0;border-bottom:1px solid var(--et-border);
                    padding-bottom:12px;margin-bottom:16px;">
            <div style="font-weight:600;font-size:.875rem;">Monthly Expenses <?= $filterYear ?></div>
        </div>
        <div style="padding:4px 18px 18px;">
            <canvas id="monthlyChart" height="220"></canvas>
        </div>
    </div>

    <!-- Category Doughnut -->
    <div class="et-card">
        <div style="padding:14px 18px 0;border-bottom:1px solid var(--et-border);
                    padding-bottom:12px;margin-bottom:16px;">
            <div style="font-weight:600;font-size:.875rem;">Expenses by Category</div>
        </div>
        <div style="padding:4px 18px 18px;">
            <?php if (empty($categoryData)): ?>
            <div style="text-align:center;padding:40px;color:var(--et-muted);font-size:.875rem;">
                No data for this period.
            </div>
            <?php else: ?>
            <canvas id="categoryChart" height="220"></canvas>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Budget vs Actual -->
<?php if (!empty($bvData)): ?>
<div class="et-card mb-4">
    <div style="padding:14px 18px 0;border-bottom:1px solid var(--et-border);
                padding-bottom:12px;margin-bottom:16px;">
        <div style="font-weight:600;font-size:.875rem;">Budget vs Actual (<?= $filterYear ?>)</div>
    </div>
    <div style="padding:4px 18px 18px;">
        <canvas id="budgetChart" height="<?= min(300, count($bvData) * 50 + 60) ?>"></canvas>
    </div>
</div>
<?php endif; ?>

<!-- ── Expense Detail Table ──────────────────────────────────── -->
<div class="et-card">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);
                display:flex;justify-content:space-between;align-items:center;">
        <span style="font-weight:600;font-size:.875rem;">
            Transaction Detail (<?= count($expenseList) ?> entries)
        </span>
    </div>
    <?php if (empty($expenseList)): ?>
    <div style="text-align:center;padding:40px;color:var(--et-muted);font-size:.875rem;">
        No expenses for this period.
    </div>
    <?php else: ?>
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;" id="reportTable">
            <thead>
                <tr style="background:#f9fafb;">
                    <?php $th='padding:10px 16px;font-size:11px;font-weight:700;
                               text-transform:uppercase;letter-spacing:.05em;
                               color:#64748b;border-bottom:1px solid #e5e7eb;'; ?>
                    <th style="<?= $th ?>">Date</th>
                    <th style="<?= $th ?>">Category</th>
                    <th style="<?= $th ?>">Description</th>
                    <th style="<?= $th ?>text-align:right;">Amount</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($expenseList as $ex): ?>
            <tr style="border-bottom:1px solid #f1f5f9;">
                <td style="padding:11px 16px;font-size:.825rem;color:#64748b;">
                    <?= formatDate($ex['expense_date']) ?>
                </td>
                <td style="padding:11px 16px;">
                    <span style="font-size:.8rem;padding:2px 8px;border-radius:20px;
                                 background:#f1f5f9;color:#64748b;font-weight:500;">
                        <?= sanitize($ex['category_name']) ?>
                    </span>
                </td>
                <td style="padding:11px 16px;font-size:.875rem;color:#64748b;">
                    <?= $ex['description'] ? sanitize($ex['description']) : '—' ?>
                </td>
                <td style="padding:11px 16px;text-align:right;font-weight:700;color:#d94f3d;">
                    <?= formatCurrency($ex['amount']) ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr style="background:#f9fafb;border-top:2px solid #e5e7eb;">
                    <td colspan="3" style="padding:11px 16px;font-weight:700;font-size:.875rem;">
                        Total
                    </td>
                    <td style="padding:11px 16px;text-align:right;font-weight:700;
                               font-size:1rem;color:#d94f3d;">
                        <?= formatCurrency($totalSpent) ?>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
    <?php endif; ?>
</div>

<!-- Chart.js -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<script>
const palette = <?= json_encode($palette) ?>;

// Monthly bar
new Chart(document.getElementById('monthlyChart'), {
    type: 'bar',
    data: {
        labels: <?= $chartMonthLabels ?>,
        datasets: [{
            label: 'Expenses (<?= CURRENCY ?>)',
            data: <?= $chartMonthData ?>,
            backgroundColor: 'rgba(26,122,74,0.15)',
            borderColor: '#1a7a4a',
            borderWidth: 2,
            borderRadius: 6,
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: {
            y: { beginAtZero:true, grid:{ color:'#f1f5f9' },
                 ticks:{ font:{size:11}, callback: v=>'<?= CURRENCY ?>'+Number(v).toLocaleString('en-IN') }},
            x: { grid:{ display:false }, ticks:{ font:{size:11} }}
        }
    }
});

<?php if (!empty($categoryData)): ?>
// Category doughnut
new Chart(document.getElementById('categoryChart'), {
    type: 'doughnut',
    data: {
        labels: <?= $chartCatLabels ?>,
        datasets: [{ data: <?= $chartCatData ?>, backgroundColor: palette,
                     borderWidth:2, borderColor:'#fff', hoverOffset:6 }]
    },
    options: {
        responsive:true, maintainAspectRatio:false, cutout:'60%',
        plugins: { legend:{ position:'bottom', labels:{ font:{size:11}, padding:12, boxWidth:12 }}}
    }
});
<?php endif; ?>

<?php if (!empty($bvData)): ?>
// Budget vs Actual horizontal bar
new Chart(document.getElementById('budgetChart'), {
    type: 'bar',
    data: {
        labels: <?= $chartBvLabels ?>,
        datasets: [
            { label:'Budget',  data: <?= $chartBvBudget ?>, backgroundColor:'rgba(37,99,235,0.2)', borderColor:'#2563eb', borderWidth:2, borderRadius:4 },
            { label:'Spent',   data: <?= $chartBvSpent  ?>, backgroundColor:'rgba(220,38,38,0.2)', borderColor:'#dc2626', borderWidth:2, borderRadius:4 },
        ]
    },
    options: {
        indexAxis:'y', responsive:true, maintainAspectRatio:false,
        plugins:{ legend:{ position:'bottom', labels:{ font:{size:11} }}},
        scales: {
            x:{ beginAtZero:true, ticks:{ callback: v=>'<?= CURRENCY ?>'+Number(v).toLocaleString('en-IN'), font:{size:11} }},
            y:{ ticks:{ font:{size:11} }}
        }
    }
});
<?php endif; ?>
</script>

<!-- Print styles -->
<style>
@media print {
    .no-print, nav, .et-navbar, .et-footer { display:none !important; }
    .et-main { padding:0 !important; }
    .et-card { box-shadow:none !important; border:1px solid #e5e7eb !important; }
    .charts-grid { grid-template-columns:1fr 1fr !important; }
    body { font-size:12px; }
}
</style>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>