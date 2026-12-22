<?php
/**
 * ============================================================
 * /user/savings.php
 * Savings Summary — shows how much was saved per category per month
 * Savings are auto-calculated when expense < budget
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

try {
    $db = Database::getInstance()->getConnection();

    $filterYear = (int)($_GET['year'] ?? date('Y'));
    $years      = $db->prepare("SELECT DISTINCT year FROM savings WHERE user_id=? ORDER BY year DESC");
    $years->execute([$userId]);
    $availYears = $years->fetchAll(PDO::FETCH_COLUMN);
    if (empty($availYears)) $availYears = [(int)date('Y')];

    // Monthly savings breakdown
    $savings = $db->prepare("
        SELECT s.month, s.year, s.budget_amount, s.spent_amount, s.saved_amount,
               c.category_name
        FROM savings s
        JOIN categories c ON c.id = s.category_id
        WHERE s.user_id=? AND s.year=?
        ORDER BY s.month DESC, c.category_name
    ");
    $savings->execute([$userId, $filterYear]);
    $savings = $savings->fetchAll();

    // Totals
    $totalSaved  = array_sum(array_column($savings, 'saved_amount'));
    $totalBudget = array_sum(array_column($savings, 'budget_amount'));
    $totalSpent  = array_sum(array_column($savings, 'spent_amount'));

    // Group by month for display
    $byMonth = [];
    foreach ($savings as $s) {
        $byMonth[$s['month']][] = $s;
    }

} catch (PDOException $e) {
    error_log('Savings page: ' . $e->getMessage());
    $savings = []; $byMonth = []; $totalSaved = $totalBudget = $totalSpent = 0;
    $availYears = [(int)date('Y')];
}

$months = [1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',
           7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'];

$pageTitle = 'Savings Summary';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4">
    <div>
        <h1 class="et-page-title">Savings Summary</h1>
        <p class="et-page-subtitle">
            Money saved by spending less than your budget.
        </p>
    </div>
    <form method="GET" style="display:flex;gap:8px;align-items:flex-end;">
        <div>
            <label class="form-label">Year</label>
            <select name="year" class="form-control form-select" style="height:36px;font-size:.875rem;">
                <?php foreach ($availYears as $y): ?>
                <option value="<?= $y ?>" <?= $y === $filterYear ? 'selected' : '' ?>><?= $y ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn-et-primary" style="width:auto;padding:.5rem 1rem;height:36px;">
            <i class="bi bi-funnel"></i> Filter
        </button>
    </form>
</div>

<!-- Totals -->
<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:24px;">
    <div class="et-card" style="padding:1rem 1.25rem;border-left:3px solid #1a7a4a;">
        <div style="font-size:1.5rem;font-weight:700;color:#1a7a4a;"><?= formatCurrency($totalSaved) ?></div>
        <div style="font-size:.75rem;text-transform:uppercase;letter-spacing:.05em;
                    color:var(--et-muted);margin-top:2px;">Total Saved in <?= $filterYear ?></div>
    </div>
    <div class="et-card" style="padding:1rem 1.25rem;border-left:3px solid #3b82f6;">
        <div style="font-size:1.5rem;font-weight:700;color:#3b82f6;"><?= formatCurrency($totalBudget) ?></div>
        <div style="font-size:.75rem;text-transform:uppercase;letter-spacing:.05em;
                    color:var(--et-muted);margin-top:2px;">Total Budgeted</div>
    </div>
    <div class="et-card" style="padding:1rem 1.25rem;border-left:3px solid #d94f3d;">
        <div style="font-size:1.5rem;font-weight:700;color:#d94f3d;"><?= formatCurrency($totalSpent) ?></div>
        <div style="font-size:.75rem;text-transform:uppercase;letter-spacing:.05em;
                    color:var(--et-muted);margin-top:2px;">Total Spent</div>
    </div>
</div>

<?php if (empty($byMonth)): ?>
<div class="et-card" style="text-align:center;padding:60px 24px;color:var(--et-muted);">
    <i class="bi bi-piggy-bank" style="font-size:3rem;opacity:.2;display:block;margin-bottom:16px;"></i>
    <p style="font-weight:500;color:var(--et-text);margin-bottom:6px;">No savings data for <?= $filterYear ?></p>
    <p style="font-size:.85rem;">Savings appear when your expenses are less than your set budget for a category.</p>
    <div style="display:flex;gap:10px;justify-content:center;margin-top:20px;">
        <a href="budgets.php" class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;">
            Set Budgets
        </a>
    </div>
</div>
<?php else: ?>

<?php foreach ($byMonth as $month => $rows): ?>
<div class="et-card mb-3">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);
                display:flex;justify-content:space-between;align-items:center;">
        <span style="font-weight:600;font-size:.9rem;">
            <?= $months[$month] ?> <?= $filterYear ?>
        </span>
        <span style="font-size:.875rem;color:#1a7a4a;font-weight:700;">
            Saved: <?= formatCurrency(array_sum(array_column($rows, 'saved_amount'))) ?>
        </span>
    </div>
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:#f9fafb;">
                    <?php $th='padding:9px 16px;font-size:11px;font-weight:700;
                               text-transform:uppercase;letter-spacing:.05em;color:#64748b;
                               border-bottom:1px solid #e5e7eb;'; ?>
                    <th style="<?= $th ?>">Category</th>
                    <th style="<?= $th ?>text-align:right;">Budget</th>
                    <th style="<?= $th ?>text-align:right;">Spent</th>
                    <th style="<?= $th ?>text-align:right;">Saved</th>
                    <th style="<?= $th ?>">Progress</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r): 
                $pct = $r['budget_amount'] > 0 ? min(100, round(($r['spent_amount']/$r['budget_amount'])*100)) : 0;
                $barColor = $pct >= 100 ? '#d94f3d' : ($pct >= 80 ? '#f59e0b' : '#1a7a4a');
            ?>
            <tr style="border-bottom:1px solid #f1f5f9;">
                <td style="padding:12px 16px;font-weight:500;"><?= sanitize($r['category_name']) ?></td>
                <td style="padding:12px 16px;text-align:right;"><?= formatCurrency($r['budget_amount']) ?></td>
                <td style="padding:12px 16px;text-align:right;color:#d94f3d;"><?= formatCurrency($r['spent_amount']) ?></td>
                <td style="padding:12px 16px;text-align:right;font-weight:700;color:#1a7a4a;">
                    <?= formatCurrency($r['saved_amount']) ?>
                </td>
                <td style="padding:12px 16px;min-width:120px;">
                    <div style="background:#f1f5f9;border-radius:4px;height:6px;overflow:hidden;">
                        <div style="width:<?= $pct ?>%;height:100%;background:<?= $barColor ?>;border-radius:4px;"></div>
                    </div>
                    <div style="font-size:11px;color:#64748b;margin-top:2px;"><?= $pct ?>% used</div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endforeach; ?>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>