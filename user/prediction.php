<?php
/**
 * ============================================================
 * /user/prediction.php
 * Future Budget Prediction + Smart Budget Recommendations
 * ============================================================
 *
 * ALGORITHMS USED:
 * ─────────────────
 * 1. WEIGHTED MOVING AVERAGE (WMA)
 *    Recent months are given more weight than older months.
 *    Formula: Predicted = (M1×1 + M2×2 + M3×3) / (1+2+3)
 *    where M1=oldest, M3=most recent month
 *    More accurate than simple average because spending trends
 *    matter more than old historical data.
 *
 * 2. TREND ANALYSIS
 *    Compares average of last 3 months vs average of 3 months
 *    before that to detect if spending is rising or falling.
 *    Shows trend direction with percentage change.
 *
 * 3. SMART BUDGET RECOMMENDATION
 *    Takes the WMA prediction and adds a 10% safety buffer.
 *    If user has been consistently under budget → suggests
 *    reducing budget to free up savings.
 *    If user has been over budget → suggests increasing budget
 *    and warns about overspending pattern.
 *
 * 4. SAVINGS POTENTIAL CALCULATION
 *    Based on predicted spend vs recommended budget,
 *    calculates how much the user could save next month
 *    if they follow the recommendation.
 *
 * 5. CONFIDENCE SCORE
 *    Based on how many months of data are available.
 *    < 2 months  → Low confidence
 *    2-4 months  → Medium confidence
 *    5+ months   → High confidence
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

// ── Fetch next month/year for prediction target ───────────────
$nextMonth     = (int)date('n') === 12 ? 1         : (int)date('n') + 1;
$nextYear      = (int)date('n') === 12 ? (int)date('Y') + 1 : (int)date('Y');
$currentMonth  = (int)date('n');
$currentYear   = (int)date('Y');

$monthNames = [
    1=>'January',2=>'February',3=>'March',4=>'April',
    5=>'May',6=>'June',7=>'July',8=>'August',
    9=>'September',10=>'October',11=>'November',12=>'December',
];

// ============================================================
// MAIN DATA FETCH + PREDICTION ENGINE
// ============================================================
try {
    $db = Database::getInstance()->getConnection();

    // ── 1. Get all user categories ────────────────────────────
    $catStmt = $db->prepare("
        SELECT id, category_name
        FROM categories
        WHERE user_id = ?
        ORDER BY category_name
    ");
    $catStmt->execute([$userId]);
    $categories = $catStmt->fetchAll();

    // ── 2. Get last 6 months expense per category ─────────────
    // We use 6 months of history for accurate prediction
    $historyStmt = $db->prepare("
        SELECT
            c.id                          AS category_id,
            c.category_name,
            MONTH(e.expense_date)         AS month,
            YEAR(e.expense_date)          AS year,
            COALESCE(SUM(e.amount), 0)    AS total_spent
        FROM categories c
        LEFT JOIN expenses e
               ON e.category_id = c.id
              AND e.user_id      = c.user_id
              AND e.expense_date >= DATE_SUB(LAST_DAY(CURDATE()), INTERVAL 6 MONTH)
        WHERE c.user_id = ?
        GROUP BY c.id, c.category_name, YEAR(e.expense_date), MONTH(e.expense_date)
        ORDER BY c.category_name, year ASC, month ASC
    ");
    $historyStmt->execute([$userId]);
    $historyRows = $historyStmt->fetchAll();

    // ── 3. Get existing budgets for current and next month ─────
    $budgetStmt = $db->prepare("
        SELECT id, category_id, amount, month, year
        FROM budgets
        WHERE user_id = ?
          AND ((month = ? AND year = ?) OR (month = ? AND year = ?))
    ");
    $budgetStmt->execute([$userId, $currentMonth, $currentYear, $nextMonth, $nextYear]);
    $budgetRows = $budgetStmt->fetchAll();

    // Index budgets by category+month+year and keep the budget id for update actions
    $budgets = [];
    $budgetIds = [];
    foreach ($budgetRows as $b) {
        $catId = (int)$b['category_id'];
        $year  = (int)$b['year'];
        $month = (int)$b['month'];
        $budgets[$catId][$year][$month] = (float)$b['amount'];
        $budgetIds[$catId][$year][$month] = (int)$b['id'];
    }

    // ── 4. Build spending history per category ─────────────────
    // Structure: $spendHistory[category_id][YYYY-MM] = amount
    $spendHistory = [];
    foreach ($historyRows as $row) {
        if (empty($row['month'])) continue; // skip null months (no expenses)
        $key = $row['category_id'];
        $period = sprintf('%04d-%02d', $row['year'], $row['month']);
        $spendHistory[$key][$period] = (float)$row['total_spent'];
    }

    // ── 5. Build ordered list of last 6 months ─────────────────
    $last6Months = [];
    for ($i = 5; $i >= 0; $i--) {
        $ts  = strtotime("-{$i} month", strtotime(date('Y-m-01')));
        $last6Months[] = date('Y-m', $ts);
    }

    // ── 6. Run prediction algorithm per category ───────────────
    $predictions = [];

    foreach ($categories as $cat) {
        $catId   = (int)$cat['id'];
        $catName = $cat['category_name'];

        // Build ordered monthly amounts for this category
        $monthlyAmounts = [];
        foreach ($last6Months as $period) {
            $monthlyAmounts[] = $spendHistory[$catId][$period] ?? 0;
        }

        // Count months with actual spending data
        $dataMonths = array_filter($monthlyAmounts, fn($v) => $v > 0);
        $dataCount  = count($dataMonths);

        if ($dataCount === 0) {
            // No history — skip prediction
            continue;
        }

        // ── Weighted Moving Average ────────────────────────────
        // Most recent 3 months: weights 1, 2, 3 (newest = 3)
        // If fewer than 3 months, use what we have
        $recentMonths = array_slice($monthlyAmounts, -min(6, count($monthlyAmounts)));
        $n            = count($recentMonths);
        $weightedSum  = 0;
        $totalWeight  = 0;
        foreach ($recentMonths as $idx => $amount) {
            $weight       = $idx + 1;  // weight increases for newer months
            $weightedSum += $amount * $weight;
            $totalWeight += $weight;
        }
        $wmaPredict = $totalWeight > 0 ? round($weightedSum / $totalWeight, 2) : 0;

        // ── Simple average (for comparison) ───────────────────
        $simpleAvg = $dataCount > 0 ? round(array_sum($dataMonths) / $dataCount, 2) : 0;

        // ── Trend Analysis ─────────────────────────────────────
        // Compare last 3 months vs previous 3 months
        $recent3  = array_slice($monthlyAmounts, -3);
        $older3   = array_slice($monthlyAmounts, -6, 3);

        $recent3Avg = array_sum($recent3) / max(1, count(array_filter($recent3, fn($v) => $v > 0)));
        $older3Avg  = array_sum($older3)  / max(1, count(array_filter($older3,  fn($v) => $v > 0)));

        if ($older3Avg > 0) {
            $trendPct = round((($recent3Avg - $older3Avg) / $older3Avg) * 100, 1);
        } else {
            $trendPct = 0;
        }

        $trendDir = $trendPct > 5  ? 'rising'
                 : ($trendPct < -5 ? 'falling'
                 :                   'stable');

        // ── Smart Budget Recommendation ────────────────────────
        // Base: WMA prediction
        // Add safety buffer based on trend
        if ($trendDir === 'rising') {
            // Spending is going up — add 15% buffer
            $recommendedBudget = round($wmaPredict * 1.15, 0);
            $bufferNote        = 'includes 15% buffer for rising trend';
        } elseif ($trendDir === 'stable') {
            // Stable — add 10% safety buffer
            $recommendedBudget = round($wmaPredict * 1.10, 0);
            $bufferNote        = 'includes 10% safety buffer';
        } else {
            // Falling — minimal buffer, encourage savings
            $recommendedBudget = round($wmaPredict * 1.05, 0);
            $bufferNote        = 'includes 5% buffer (spending is falling — great!)';
        }

        // ── Current budget (this month) ────────────────────────
        $currentBudget = $budgets[$catId][$currentYear][$currentMonth] ?? null;
        $nextBudget    = $budgets[$catId][$nextYear][$nextMonth]       ?? null;
        $nextBudgetId  = $budgetIds[$catId][$nextYear][$nextMonth]      ?? null;

        // ── Budget vs Prediction gap ───────────────────────────
        $budgetGap = $currentBudget !== null
            ? round($currentBudget - $wmaPredict, 2)
            : null;

        // ── Savings potential ──────────────────────────────────
        $savingsPotential = $recommendedBudget > 0
            ? max(0, round($recommendedBudget - $wmaPredict, 2))
            : 0;

        // ── Confidence score ───────────────────────────────────
        if ($dataCount >= 5)     $confidence = 'High';
        elseif ($dataCount >= 2) $confidence = 'Medium';
        else                     $confidence  = 'Low';

        // ── Smart recommendation message ───────────────────────
        if ($trendDir === 'rising' && $currentBudget !== null && $wmaPredict > $currentBudget) {
            $advice = "⚠️ Your spending in this category is rising and already exceeds your current budget. Consider increasing your budget to {$recommendedBudget} and find ways to cut costs.";
            $adviceType = 'warning';
        } elseif ($trendDir === 'rising') {
            $advice = "📈 Spending trend is rising. Set a budget of " . getCurrency() . number_format($recommendedBudget, 2) . " to stay safe next month.";
            $adviceType = 'warning';
        } elseif ($trendDir === 'falling') {
            $advice = "📉 Great news! Your spending is falling. A budget of " . getCurrency() . number_format($recommendedBudget, 2) . " gives room to save " . getCurrency() . number_format($savingsPotential, 2) . " next month.";
            $adviceType = 'success';
        } else {
            $advice = "📊 Spending is stable. A budget of " . getCurrency() . number_format($recommendedBudget, 2) . " is recommended with a 10% safety buffer.";
            $adviceType = 'info';
        }

        $predictions[$catId] = [
            'category_name'     => $catName,
            'monthly_amounts'   => $monthlyAmounts,
            'wma_predict'       => $wmaPredict,
            'simple_avg'        => $simpleAvg,
            'trend_pct'         => $trendPct,
            'trend_dir'         => $trendDir,
            'recommended_budget'=> $recommendedBudget,
            'buffer_note'       => $bufferNote,
            'current_budget'    => $currentBudget,
            'next_budget'       => $nextBudget,
            'next_budget_id'    => $nextBudgetId,
            'budget_gap'        => $budgetGap,
            'savings_potential' => $savingsPotential,
            'confidence'        => $confidence,
            'data_months'       => $dataCount,
            'advice'            => $advice,
            'advice_type'       => $adviceType,
        ];
    }

    // ── 7. Overall summary stats ───────────────────────────────
    $totalPredicted    = array_sum(array_column($predictions, 'wma_predict'));
    $totalRecommended  = array_sum(array_column($predictions, 'recommended_budget'));
    $totalSavingsPot   = array_sum(array_column($predictions, 'savings_potential'));

    // ── 8. Category with highest predicted spend ───────────────
    $topSpendCat = '';
    if (!empty($predictions)) {
        $maxPred    = max(array_column($predictions, 'wma_predict'));
        foreach ($predictions as $p) {
            if ($p['wma_predict'] === $maxPred) {
                $topSpendCat = $p['category_name'];
                break;
            }
        }
    }

    // Chart data for JS
    $chartLabels  = array_map(fn($p) => date('M', strtotime($p . '-01')), $last6Months);
    $chartLabels[] = $monthNames[$nextMonth] . ' (Pred.)';

} catch (PDOException $e) {
    error_log('Prediction page: ' . $e->getMessage());
    $predictions      = [];
    $totalPredicted   = 0;
    $totalRecommended = 0;
    $totalSavingsPot  = 0;
    $topSpendCat      = '';
    $chartLabels      = [];
}

$pageTitle = 'Budget Prediction';
require_once __DIR__ . '/../includes/header.php';
?>

<style>
/* ── Page-specific styles ──────────────────────────────────── */
.pred-hero {
    background: linear-gradient(135deg, #1a7a4a 0%, #145c38 100%);
    border-radius: 16px;
    padding: 28px 32px;
    color: #fff;
    margin-bottom: 24px;
    position: relative;
    overflow: hidden;
}
.pred-hero::after {
    content: '🔮';
    position: absolute;
    right: 28px;
    top: 50%;
    transform: translateY(-50%);
    font-size: 4rem;
    opacity: .15;
}
.pred-hero-title {
    font-family: var(--font-display);
    font-size: 1.75rem;
    margin: 0 0 6px;
    font-weight: 400;
}
.pred-hero-sub {
    font-size: .9rem;
    opacity: .85;
    margin: 0;
}

/* Summary cards */
.pred-cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 14px;
    margin-bottom: 24px;
}
.pred-card {
    background: #fff;
    border: 1px solid var(--et-border);
    border-radius: 14px;
    padding: 1.1rem 1.25rem;
    box-shadow: var(--et-shadow);
    display: flex;
    align-items: flex-start;
    gap: 12px;
}
.pred-card-icon {
    width: 42px;
    height: 42px;
    border-radius: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.1rem;
    flex-shrink: 0;
}
.pred-card-val {
    font-size: 1.25rem;
    font-weight: 700;
    line-height: 1.1;
    margin-bottom: 3px;
}
.pred-card-lbl {
    font-size: .72rem;
    color: var(--et-muted);
    text-transform: uppercase;
    letter-spacing: .04em;
}

/* Category prediction cards */
.pred-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}
.pred-cat-card {
    background: #fff;
    border: 1px solid var(--et-border);
    border-radius: 14px;
    box-shadow: var(--et-shadow);
    overflow: hidden;
    transition: box-shadow .15s;
}
.pred-cat-card:hover { box-shadow: var(--et-shadow-lg); }

.pred-cat-header {
    padding: 14px 18px 12px;
    border-bottom: 1px solid var(--et-border);
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}
.pred-cat-name {
    font-weight: 700;
    font-size: .95rem;
    color: var(--et-text);
}
.pred-cat-body { padding: 16px 18px; }

/* Confidence badge */
.conf-badge {
    font-size: 11px;
    font-weight: 700;
    padding: 2px 9px;
    border-radius: 20px;
}
.conf-high   { background: #e8f5ee; color: #1a7a4a; }
.conf-medium { background: #fffbeb; color: #d97706; }
.conf-low    { background: #fdecea; color: #d94f3d; }

/* Trend badge */
.trend-rising  { color: #d94f3d; }
.trend-falling { color: #1a7a4a; }
.trend-stable  { color: #3b82f6; }

/* Prediction vs recommended row */
.pred-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 8px 0;
    border-bottom: 1px solid #f1f5f9;
    font-size: .875rem;
}
.pred-row:last-of-type { border-bottom: none; }
.pred-row-label { color: var(--et-muted); font-size: .8rem; }
.pred-row-value { font-weight: 700; }

/* Advice banner */
.pred-advice {
    padding: 10px 14px;
    border-radius: 10px;
    font-size: .8rem;
    line-height: 1.5;
    margin-top: 12px;
    border-left: 3px solid;
}
.pred-advice.success { background: #e8f5ee; color: #145c38; border-color: #1a7a4a; }
.pred-advice.warning { background: #fef9c3; color: #713f12; border-color: #f59e0b; }
.pred-advice.info    { background: #eff6ff; color: #1e3a5f; border-color: #2563eb; }

/* Mini sparkline bars */
.sparkline {
    display: flex;
    align-items: flex-end;
    gap: 3px;
    height: 32px;
    margin: 10px 0 4px;
}
.spark-bar {
    flex: 1;
    border-radius: 3px 3px 0 0;
    min-height: 3px;
    transition: height .3s;
}
.spark-labels {
    display: flex;
    gap: 3px;
    font-size: 9px;
    color: var(--et-muted);
}
.spark-labels span { flex: 1; text-align: center; }

/* Algorithm explanation box */
.algo-box {
    background: #f8fafc;
    border: 1px solid var(--et-border);
    border-radius: 12px;
    padding: 18px 20px;
    margin-bottom: 24px;
}
.algo-box h3 {
    font-size: .9rem;
    font-weight: 700;
    color: var(--et-text);
    margin-bottom: 10px;
}
.algo-item {
    display: flex;
    gap: 10px;
    padding: 6px 0;
    border-bottom: 1px solid #f1f5f9;
    font-size: .825rem;
}
.algo-item:last-child { border-bottom: none; }
.algo-item-icon {
    width: 24px;
    height: 24px;
    border-radius: 6px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    flex-shrink: 0;
}
.algo-item-text { color: var(--et-muted); line-height: 1.5; }
.algo-item-text strong { color: var(--et-text); }
</style>

<!-- ── Hero section ─────────────────────────────────────────── -->
<div class="pred-hero">
    <h1 class="pred-hero-title">
        Smart Budget Prediction
    </h1>
    <p class="pred-hero-sub">
        AI-powered forecast for <strong><?= $monthNames[$nextMonth] ?> <?= $nextYear ?></strong>
        based on your spending history &nbsp;·&nbsp;
        Weighted Moving Average algorithm
    </p>
</div>

<?php if (empty($predictions)): ?>
<!-- Empty state -->
<div class="et-card" style="text-align:center;padding:60px 24px;">
    <i class="bi bi-graph-up" style="font-size:3rem;opacity:.2;color:var(--et-text);display:block;margin-bottom:16px;"></i>
    <p style="font-size:1rem;font-weight:600;color:var(--et-text);margin-bottom:6px;">
        Not enough data yet
    </p>
    <p style="font-size:.875rem;color:var(--et-muted);margin-bottom:20px;">
        Add at least 2 months of expenses to get predictions and recommendations.
    </p>
    <div style="display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
        <a href="expenses.php" class="btn-et-primary"
           style="width:auto;padding:.65rem 1.5rem;display:inline-flex;gap:6px;">
            <i class="bi bi-plus-lg"></i> Add Expenses
        </a>
        <a href="budgets.php" class="btn btn-outline-secondary"
           style="border-radius:10px;">
            Set Budgets
        </a>
    </div>
</div>
<?php else: ?>

<!-- ── Summary stat cards ────────────────────────────────────── -->
<div class="pred-cards">
    <div class="pred-card">
        <div class="pred-card-icon" style="background:#fdecea;color:#d94f3d;">
            <i class="bi bi-receipt-cutoff"></i>
        </div>
        <div>
            <div class="pred-card-val" style="color:#d94f3d;">
                <?= formatCurrency($totalPredicted) ?>
            </div>
            <div class="pred-card-lbl">Predicted Spend</div>
            <div style="font-size:.72rem;color:var(--et-muted);margin-top:2px;">
                <?= $monthNames[$nextMonth] ?> <?= $nextYear ?>
            </div>
        </div>
    </div>

    <div class="pred-card">
        <div class="pred-card-icon" style="background:#eff6ff;color:#2563eb;">
            <i class="bi bi-pie-chart-fill"></i>
        </div>
        <div>
            <div class="pred-card-val" style="color:#2563eb;">
                <?= formatCurrency($totalRecommended) ?>
            </div>
            <div class="pred-card-lbl">Recommended Budget</div>
            <div style="font-size:.72rem;color:var(--et-muted);margin-top:2px;">
                with safety buffer
            </div>
        </div>
    </div>

    <div class="pred-card">
        <div class="pred-card-icon" style="background:#e8f5ee;color:#1a7a4a;">
            <i class="bi bi-piggy-bank-fill"></i>
        </div>
        <div>
            <div class="pred-card-val" style="color:#1a7a4a;">
                <?= formatCurrency($totalSavingsPot) ?>
            </div>
            <div class="pred-card-lbl">Savings Potential</div>
            <div style="font-size:.72rem;color:var(--et-muted);margin-top:2px;">
                if you follow recommendations
            </div>
        </div>
    </div>

    <div class="pred-card">
        <div class="pred-card-icon" style="background:#fdf4ff;color:#9333ea;">
            <i class="bi bi-tags-fill"></i>
        </div>
        <div>
            <div class="pred-card-val" style="color:#9333ea;font-size:1rem;">
                <?= sanitize($topSpendCat ?: '—') ?>
            </div>
            <div class="pred-card-lbl">Highest Predicted</div>
            <div style="font-size:.72rem;color:var(--et-muted);margin-top:2px;">
                category next month
            </div>
        </div>
    </div>
</div>

<!-- ── How it works ──────────────────────────────────────────── -->
<div class="algo-box">
    <h3><i class="bi bi-cpu me-2" style="color:var(--et-green);"></i>How Predictions Are Calculated</h3>
    <div class="algo-item">
        <div class="algo-item-icon" style="background:#e8f5ee;color:#1a7a4a;">1</div>
        <div class="algo-item-text">
            <strong>Weighted Moving Average (WMA)</strong> —
            Your last 6 months of spending are analysed. Recent months carry more weight than older ones,
            so the prediction reflects your latest habits rather than old patterns.
        </div>
    </div>
    <div class="algo-item">
        <div class="algo-item-icon" style="background:#eff6ff;color:#2563eb;">2</div>
        <div class="algo-item-text">
            <strong>Trend Detection</strong> —
            Compares your last 3 months vs the 3 months before that.
            If spending is rising, a larger safety buffer is added. If falling, a smaller buffer is used.
        </div>
    </div>
    <div class="algo-item">
        <div class="algo-item-icon" style="background:#fdf4ff;color:#9333ea;">3</div>
        <div class="algo-item-text">
            <strong>Smart Recommendation</strong> —
            Adds a 5–15% safety buffer on top of the predicted amount based on trend direction,
            giving you a realistic budget that prevents overspending.
        </div>
    </div>
    <div class="algo-item">
        <div class="algo-item-icon" style="background:#fef9c3;color:#d97706;">4</div>
        <div class="algo-item-text">
            <strong>Confidence Score</strong> —
            Based on months of data available.
            <span style="color:#1a7a4a;font-weight:600;">High</span> = 5+ months,
            <span style="color:#d97706;font-weight:600;">Medium</span> = 2–4 months,
            <span style="color:#d94f3d;font-weight:600;">Low</span> = 1 month.
        </div>
    </div>
</div>

<!-- ── Overall trend chart ──────────────────────────────────── -->
<div class="et-card mb-4">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);
                display:flex;align-items:center;justify-content:space-between;">
        <div>
            <div style="font-weight:700;font-size:.9rem;">Total Spending Trend + Prediction</div>
            <div style="font-size:.775rem;color:var(--et-muted);">
                Last 6 months actual vs <?= $monthNames[$nextMonth] ?> prediction
            </div>
        </div>
    </div>
    <div style="padding:16px 20px;">
        <canvas id="overallChart" height="180"></canvas>
    </div>
</div>

<!-- ── Per-category prediction cards ────────────────────────── -->
<div style="display:flex;align-items:center;justify-content:space-between;
            margin-bottom:14px;flex-wrap:wrap;gap:8px;">
    <h2 style="font-family:var(--font-display);font-size:1.25rem;margin:0;">
        Category-wise Predictions
    </h2>
    <span style="font-size:.8rem;color:var(--et-muted);">
        <?= count($predictions) ?> categor<?= count($predictions) === 1 ? 'y' : 'ies' ?> analysed
    </span>
</div>

<div class="pred-grid">
<?php foreach ($predictions as $catId => $p):
    $trendIcon  = $p['trend_dir'] === 'rising'  ? 'bi-arrow-up-right'
               : ($p['trend_dir'] === 'falling' ? 'bi-arrow-down-right'
               :                                   'bi-arrow-right');
    $trendClass = 'trend-' . $p['trend_dir'];
    $confClass  = 'conf-'  . strtolower($p['confidence']);

    // Sparkline: calculate bar heights relative to max
    $maxAmount  = max(array_merge($p['monthly_amounts'], [0.01]));
    $barColors  = ['#e5e7eb','#e5e7eb','#e5e7eb','#94a3b8','#3b82f6','#1a7a4a'];
    $predColor  = $p['trend_dir'] === 'rising' ? '#f59e0b'
               : ($p['trend_dir'] === 'falling' ? '#1a7a4a' : '#2563eb');
?>
<div class="pred-cat-card">
    <!-- Card header -->
    <div class="pred-cat-header">
        <div class="pred-cat-name">
            <i class="bi bi-tag me-1" style="color:var(--et-green);font-size:.8rem;"></i>
            <?= sanitize($p['category_name']) ?>
        </div>
        <div style="display:flex;align-items:center;gap:6px;">
            <!-- Confidence badge -->
            <span class="conf-badge <?= $confClass ?>">
                <?= $p['confidence'] ?> confidence
            </span>
            <!-- Trend indicator -->
            <span class="<?= $trendClass ?>" style="font-size:.8rem;font-weight:600;">
                <i class="bi <?= $trendIcon ?>"></i>
                <?= abs($p['trend_pct']) ?>%
            </span>
        </div>
    </div>

    <!-- Card body -->
    <div class="pred-cat-body">

        <!-- Sparkline chart -->
        <div style="font-size:.72rem;color:var(--et-muted);margin-bottom:4px;">
            Last 6 months spending
        </div>
        <div class="sparkline">
            <?php foreach ($p['monthly_amounts'] as $idx => $amt):
                $pct    = $maxAmount > 0 ? max(5, round(($amt / $maxAmount) * 100)) : 5;
                $color  = $barColors[$idx] ?? '#e5e7eb';
                $isLast = ($idx === count($p['monthly_amounts']) - 1);
                if ($isLast) $color = '#1a7a4a';
            ?>
            <div class="spark-bar"
                 style="height:<?= $pct ?>%;background:<?= $color ?>;
                        opacity:<?= $isLast ? 1 : 0.7 ?>;"
                 title="<?= getCurrency() ?><?= number_format($amt, 2) ?>">
            </div>
            <?php endforeach; ?>
            <!-- Prediction bar (dashed) -->
            <?php $predPct = $maxAmount > 0 ? max(5, round(($p['wma_predict'] / $maxAmount) * 100)) : 5; ?>
            <div style="flex:1;height:<?= $predPct ?>%;background:none;
                        border:2px dashed <?= $predColor ?>;border-bottom:none;
                        border-radius:3px 3px 0 0;min-height:3px;"
                 title="Predicted: <?= getCurrency() ?><?= number_format($p['wma_predict'], 2) ?>">
            </div>
        </div>
        <!-- Month labels -->
        <div class="spark-labels">
            <?php foreach ($chartLabels as $lbl): ?>
            <span><?= $lbl ?></span>
            <?php endforeach; ?>
        </div>

        <!-- Key numbers -->
        <div style="margin-top:12px;">
            <div class="pred-row">
                <span class="pred-row-label">
                    <i class="bi bi-bullseye me-1"></i> Predicted spend
                </span>
                <span class="pred-row-value" style="color:#d94f3d;">
                    <?= formatCurrency($p['wma_predict']) ?>
                </span>
            </div>
            <div class="pred-row">
                <span class="pred-row-label">
                    <i class="bi bi-check-circle me-1" style="color:#1a7a4a;"></i>
                    Recommended budget
                </span>
                <span class="pred-row-value" style="color:#1a7a4a;">
                    <?= formatCurrency($p['recommended_budget']) ?>
                    <span style="font-size:.7rem;font-weight:400;color:var(--et-muted);margin-left:4px;">
                        (<?= $p['buffer_note'] ?>)
                    </span>
                </span>
            </div>
            <?php if ($p['current_budget'] !== null): ?>
            <div class="pred-row">
                <span class="pred-row-label">
                    <i class="bi bi-calendar me-1"></i> Current budget (<?= date('M') ?>)
                </span>
                <span class="pred-row-value" style="color:#3b82f6;">
                    <?= formatCurrency($p['current_budget']) ?>
                </span>
            </div>
            <?php endif; ?>
            <div class="pred-row">
                <span class="pred-row-label">
                    <i class="bi bi-piggy-bank me-1"></i> Savings potential
                </span>
                <span class="pred-row-value" style="color:#9333ea;">
                    <?= formatCurrency($p['savings_potential']) ?>
                </span>
            </div>
            <div class="pred-row">
                <span class="pred-row-label">
                    <i class="bi bi-database me-1"></i> Data available
                </span>
                <span style="font-size:.8rem;color:var(--et-muted);">
                    <?= $p['data_months'] ?> month<?= $p['data_months'] !== 1 ? 's' : '' ?>
                </span>
            </div>
        </div>

        <!-- Advice banner -->
        <div class="pred-advice <?= $p['advice_type'] ?>">
            <?= sanitize($p['advice']) ?>
        </div>

        <!-- Apply to budget button -->
        <div style="margin-top:12px;">
            <button type="button"
                    class="btn btn-outline-secondary apply-budget-btn"
                    data-category-id="<?= (int)$catId ?>"
                    data-month="<?= (int)$nextMonth ?>"
                    data-year="<?= (int)$nextYear ?>"
                    data-amount="<?= number_format((float)$p['recommended_budget'], 2, '.', '') ?>"
                    data-budget-id="<?= $p['next_budget_id'] ?? '' ?>"
                    data-label="<?= getCurrency() ?><?= number_format((float)$p['recommended_budget'], 2) ?>"
                    style="border-radius:9px;font-size:.8rem;padding:5px 14px;display:inline-flex;align-items:center;gap:5px;">
                <i class="bi bi-plus-circle"></i>
                Apply <?= getCurrency() ?><?= number_format((float)$p['recommended_budget'], 2) ?> as next month's budget
            </button>
        </div>

    </div>
</div>
<?php endforeach; ?>
</div>

<!-- ── Category comparison chart ─────────────────────────────── -->
<div class="et-card mb-4">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);">
        <div style="font-weight:700;font-size:.9rem;">
            Predicted vs Recommended — All Categories
        </div>
        <div style="font-size:.775rem;color:var(--et-muted);">
            <?= $monthNames[$nextMonth] ?> <?= $nextYear ?>
        </div>
    </div>
    <div style="padding:16px 20px;">
        <canvas id="comparisonChart" height="<?= max(200, count($predictions) * 45) ?>"></canvas>
    </div>
</div>

<?php endif; ?>

<div id="predictionToast" style="position:fixed;top:80px;right:20px;z-index:1100;display:flex;flex-direction:column;gap:8px;min-width:260px;"></div>
<input type="hidden" id="predictionCsrf" value="<?= csrfToken() ?>">

<!-- ── Chart.js ─────────────────────────────────────────────── -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>

<?php if (!empty($predictions)): ?>
<script>
'use strict';

function showPredictionToast(msg, type='success') {
    const container = document.getElementById('predictionToast');
    if (!container) return;

    const t = document.createElement('div');
    const c = type === 'success' ? '#1a7a4a' : '#d94f3d';
    const icon = type === 'success' ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill';
    t.style.cssText = `display:flex;align-items:center;gap:10px;background:${c};color:#fff;padding:11px 16px;border-radius:12px;font-size:13.5px;font-weight:500;box-shadow:0 4px 20px rgba(0,0,0,0.18);opacity:0;transform:translateX(20px);transition:opacity .25s,transform .25s;`;
    t.innerHTML = `<i class="bi ${icon}" style="font-size:15px;flex-shrink:0;"></i><span>${msg}</span>`;
    container.appendChild(t);
    requestAnimationFrame(() => { t.style.opacity='1'; t.style.transform='translateX(0)'; });
    setTimeout(() => { t.style.opacity='0'; setTimeout(() => t.remove(), 280); }, 3200);
}

async function applyNextMonthBudget(button) {
    const csrf = document.getElementById('predictionCsrf')?.value || '';
    const payload = {
        action: button.dataset.budgetId ? 'update' : 'create',
        category_id: Number(button.dataset.categoryId),
        month: Number(button.dataset.month),
        year: Number(button.dataset.year),
        amount: Number(button.dataset.amount),
        csrf_token: csrf
    };

    if (button.dataset.budgetId) payload.id = Number(button.dataset.budgetId);

    button.disabled = true;
    button.innerHTML = '<i class="bi bi-hourglass-split"></i> Applying...';

    try {
        const res = await fetch('budgets.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        const data = await res.json();

        if (data.success) {
            showPredictionToast(data.message || 'Next month budget applied.', 'success');
            setTimeout(() => window.location.href = 'budgets.php', 700);
            return;
        }

        showPredictionToast(data.message || 'Could not apply budget.', 'error');
    } catch (error) {
        showPredictionToast('Network error while applying budget.', 'error');
    } finally {
        button.disabled = false;
        button.innerHTML = '<i class="bi bi-plus-circle"></i> Apply ' + button.dataset.label;
    }
}

document.addEventListener('click', function (event) {
    const btn = event.target.closest('.apply-budget-btn');
    if (!btn) return;
    event.preventDefault();
    applyNextMonthBudget(btn);
});

// ── Overall trend chart ───────────────────────────────────────
(function() {
    // Build total spending per month across all categories
    const months   = <?= json_encode(array_values($chartLabels)) ?>;
    const last6    = months.slice(0, 6);

    // Sum all category monthly amounts per month index
    const catData  = <?= json_encode(array_values(array_map(fn($p) => $p['monthly_amounts'], $predictions))) ?>;
    const totals   = Array(6).fill(0);
    catData.forEach(cat => {
        cat.forEach((amt, i) => { totals[i] += amt; });
    });

    const totalPred = <?= round($totalPredicted, 2) ?>;

    const ctx = document.getElementById('overallChart')?.getContext('2d');
    if (!ctx) return;

    new Chart(ctx, {
        type: 'line',
        data: {
            labels: months,
            datasets: [
                {
                    label:           'Actual Spending',
                    data:            [...totals, null],
                    borderColor:     '#1a7a4a',
                    backgroundColor: 'rgba(26,122,74,0.08)',
                    borderWidth:     2.5,
                    pointRadius:     4,
                    pointBackgroundColor: '#1a7a4a',
                    tension:         0.4,
                    fill:            true,
                },
                {
                    label:           'Predicted',
                    data:            [...Array(6).fill(null), totalPred],
                    borderColor:     '#f59e0b',
                    backgroundColor: 'rgba(245,158,11,0.1)',
                    borderWidth:     2.5,
                    borderDash:      [6, 4],
                    pointRadius:     6,
                    pointBackgroundColor: '#f59e0b',
                    pointStyle:      'rectRot',
                    tension:         0.4,
                },
                {
                    label:           'Recommended Budget',
                    data:            [...Array(6).fill(null), <?= round($totalRecommended, 2) ?>],
                    borderColor:     '#2563eb',
                    backgroundColor: 'rgba(37,99,235,0.07)',
                    borderWidth:     2,
                    borderDash:      [4, 4],
                    pointRadius:     5,
                    pointBackgroundColor: '#2563eb',
                    tension:         0.4,
                },
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'bottom',
                    labels:   { font: { size: 11 }, padding: 16, boxWidth: 14 }
                },
                tooltip: {
                    callbacks: {
                        label: ctx => ' ' + ctx.dataset.label + ': <?= getCurrency() ?>'
                               + Number(ctx.raw || 0).toLocaleString('en-IN', {minimumFractionDigits:2})
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    grid:        { color: '#f1f5f9' },
                    ticks: {
                        font:     { size: 11 },
                        callback: v => '<?= getCurrency() ?>' + Number(v).toLocaleString('en-IN')
                    }
                },
                x: { grid: { display: false }, ticks: { font: { size: 11 } } }
            }
        }
    });
})();

// ── Category comparison horizontal bar chart ──────────────────
(function() {
    const cats    = <?= json_encode(array_column(array_values($predictions), 'category_name')) ?>;
    const pred    = <?= json_encode(array_column(array_values($predictions), 'wma_predict')) ?>;
    const rec     = <?= json_encode(array_column(array_values($predictions), 'recommended_budget')) ?>;

    const ctx2 = document.getElementById('comparisonChart')?.getContext('2d');
    if (!ctx2) return;

    new Chart(ctx2, {
        type: 'bar',
        data: {
            labels: cats,
            datasets: [
                {
                    label:           'Predicted Spend',
                    data:            pred,
                    backgroundColor: 'rgba(217,79,61,0.75)',
                    borderColor:     '#d94f3d',
                    borderWidth:     1.5,
                    borderRadius:    5,
                },
                {
                    label:           'Recommended Budget',
                    data:            rec,
                    backgroundColor: 'rgba(26,122,74,0.2)',
                    borderColor:     '#1a7a4a',
                    borderWidth:     1.5,
                    borderRadius:    5,
                    borderDash:      [4, 4],
                },
            ]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: {
                    position: 'bottom',
                    labels:   { font: { size: 11 }, padding: 14, boxWidth: 14 }
                },
                tooltip: {
                    callbacks: {
                        label: ctx => ' ' + ctx.dataset.label + ': <?= getCurrency() ?>'
                               + Number(ctx.raw || 0).toLocaleString('en-IN', {minimumFractionDigits:2})
                    }
                }
            },
            scales: {
                x: {
                    beginAtZero: true,
                    grid:  { color: '#f1f5f9' },
                    ticks: {
                        font:     { size: 11 },
                        callback: v => '<?= getCurrency() ?>' + Number(v).toLocaleString('en-IN')
                    }
                },
                y: { ticks: { font: { size: 12 } }, grid: { display: false } }
            }
        }
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>