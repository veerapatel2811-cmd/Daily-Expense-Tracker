<?php
/**
 * ============================================================
 * /user/expenses.php
 * Expense Management — CRUD + smart budget alerts + savings
 * ============================================================
 * Smart features:
 *  - After every expense save/update:
 *    • Recalculate total spent vs budget for that category/month
 *    • If total > budget → send email alert, log to email_notifications
 *    • If total < budget → upsert savings record
 *  - Bill image upload (preview only — OCR is in Phase 8)
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/mailer.php';
requireUserLogin();
$userId = getCurrentUserId();

// ── Smart budget check + alert helper ────────────────────────
/**
 * After an expense is added/updated, check budget vs actual spend.
 * Sends email if over budget, updates savings if under budget.
 */
function processBudgetCheck(PDO $db, int $userId, int $catId, int $month, int $year): void
{
    // Get budget for this category/month/year
    $bStmt = $db->prepare("
        SELECT b.id, b.amount, u.name, u.email
        FROM budgets b
        JOIN users u ON u.id = b.user_id
        WHERE b.user_id=? AND b.category_id=? AND b.month=? AND b.year=?
        LIMIT 1
    ");
    $bStmt->execute([$userId, $catId, $month, $year]);
    $budget = $bStmt->fetch();

    if (!$budget) return; // No budget set — nothing to check

    // Total spent this category/month/year
    $sStmt = $db->prepare("
        SELECT COALESCE(SUM(amount),0)
        FROM expenses
        WHERE user_id=? AND category_id=?
          AND MONTH(expense_date)=? AND YEAR(expense_date)=?
    ");
    $sStmt->execute([$userId, $catId, $month, $year]);
    $totalSpent = (float)$sStmt->fetchColumn();

    $budgetAmount = (float)$budget['amount'];

    if ($totalSpent > $budgetAmount) {
        // ── OVER BUDGET → send email alert ────────────────
        $overBy  = $totalSpent - $budgetAmount;
        $catName = $db->prepare("SELECT category_name FROM categories WHERE id=? LIMIT 1");
        $catName->execute([$catId]);
        $catLabel = $catName->fetchColumn();

        $content = "
            <p>Hi <strong>" . htmlspecialchars($budget['name']) . "</strong>,</p>
            <p>You have <strong>exceeded your budget</strong> for 
            <strong>" . htmlspecialchars($catLabel) . "</strong> 
            in " . date('F Y', mktime(0,0,0,$month,1,$year)) . ".</p>
            <table style='width:100%;border-collapse:collapse;margin:16px 0;font-size:14px;'>
                <tr style='background:#f9fafb;'>
                    <td style='padding:10px 14px;border:1px solid #e5e7eb;font-weight:600;'>Budget</td>
                    <td style='padding:10px 14px;border:1px solid #e5e7eb;text-align:right;'>
                        " . CURRENCY . number_format($budgetAmount, 2) . "
                    </td>
                </tr>
                <tr>
                    <td style='padding:10px 14px;border:1px solid #e5e7eb;font-weight:600;'>Spent</td>
                    <td style='padding:10px 14px;border:1px solid #e5e7eb;text-align:right;color:#d94f3d;'>
                        " . CURRENCY . number_format($totalSpent, 2) . "
                    </td>
                </tr>
                <tr style='background:#fdecea;'>
                    <td style='padding:10px 14px;border:1px solid #e5e7eb;font-weight:700;'>Over by</td>
                    <td style='padding:10px 14px;border:1px solid #e5e7eb;text-align:right;
                               color:#d94f3d;font-weight:700;'>
                        " . CURRENCY . number_format($overBy, 2) . "
                    </td>
                </tr>
            </table>
            <p>Consider reviewing your spending in this category.</p>
            <p style='text-align:center;margin:24px 0;'>
                <a href='" . APP_URL . "/user/expenses.php'
                   style='background:#d94f3d;color:#fff;text-decoration:none;
                          padding:12px 28px;border-radius:10px;font-weight:700;
                          font-size:15px;display:inline-block;'>
                    View My Expenses
                </a>
            </p>
        ";

        $sent = sendMail(
            $budget['email'], $budget['name'],
            '⚠️ Over Budget Alert — ' . getSetting('site_name', 'Expense Tracker'),
            buildEmailHtml('You\'ve exceeded your budget!', $content)
        );

        // Log notification
        $db->prepare("
            INSERT INTO email_notifications (user_id, subject, body, status)
            VALUES (?, ?, ?, ?)
        ")->execute([
            $userId,
            'Over Budget Alert — ' . $catLabel,
            "Spent: {$totalSpent}, Budget: {$budgetAmount}",
            $sent ? 'sent' : 'failed',
        ]);

    } else {
        // ── UNDER BUDGET → upsert savings record ──────────
        $savedAmount = $budgetAmount - $totalSpent;

        $db->prepare("
            INSERT INTO savings (user_id, category_id, budget_amount, spent_amount, saved_amount, month, year)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                budget_amount = VALUES(budget_amount),
                spent_amount  = VALUES(spent_amount),
                saved_amount  = VALUES(saved_amount)
        ")->execute([$userId, $catId, $budgetAmount, $totalSpent, $savedAmount, $month, $year]);
    }
}


// ── AJAX handler ──────────────────────────────────────────────
$ct = $_SERVER['CONTENT_TYPE'] ?? '';

// Also check for JSON payload in raw input
$rawInput = file_get_contents('php://input');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (str_contains($ct, 'application/json') || !empty($rawInput))) {
    header('Content-Type: application/json');

    $body   = json_decode($rawInput, true) ?? [];
    $action = $body['action'] ?? '';

    if (!validateCsrf($body['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Security check failed.']);
        exit;
    }

    try {
        $db = Database::getInstance()->getConnection();

        if ($action === 'create' || $action === 'update') {
            $catId   = (int)($body['category_id']   ?? 0);
            $amount  = (float)($body['amount']       ?? 0);
            $date    = trim($body['expense_date']     ?? '');
            $desc    = trim($body['description']      ?? '');

            $errs = [];
            if ($catId  <= 0) $errs[] = 'Please select a category.';
            if ($amount <= 0) $errs[] = 'Amount must be greater than zero.';
            if (!$date || !strtotime($date)) $errs[] = 'Please enter a valid date.';
            if (strlen($desc) > 255) $errs[] = 'Description too long (max 255 chars).';

            // Category ownership
            if ($catId > 0) {
                $own = $db->prepare("SELECT id FROM categories WHERE id=? AND user_id=? LIMIT 1");
                $own->execute([$catId, $userId]);
                if (!$own->fetch()) $errs[] = 'Invalid category.';
            }

            if ($errs) { echo json_encode(['success' => false, 'message' => implode(' ', $errs)]); exit; }

            if ($action === 'create') {
                $db->prepare("
                    INSERT INTO expenses (user_id, category_id, amount, description, expense_date)
                    VALUES (?,?,?,?,?)
                ")->execute([$userId, $catId, $amount, $desc ?: null, $date]);
            } else {
                $id = (int)($body['id'] ?? 0);
                $own = $db->prepare("SELECT id FROM expenses WHERE id=? AND user_id=? LIMIT 1");
                $own->execute([$id, $userId]);
                if (!$own->fetch()) { echo json_encode(['success'=>false,'message'=>'Expense not found.']); exit; }

                $db->prepare("
                    UPDATE expenses SET category_id=?, amount=?, description=?, expense_date=?
                    WHERE id=? AND user_id=?
                ")->execute([$catId, $amount, $desc ?: null, $date, $id, $userId]);
            }

            // Smart budget check (non-fatal — don't fail save if email fails)
            $expMonth = (int)date('n', strtotime($date));
            $expYear  = (int)date('Y', strtotime($date));
            try {
                processBudgetCheck($db, $userId, $catId, $expMonth, $expYear);
            } catch (Exception $e) {
                error_log('Budget check error: ' . $e->getMessage());
            }

            echo json_encode(['success' => true, 'message' => 'Expense ' . ($action === 'create' ? 'added' : 'updated') . '.']);

        } elseif ($action === 'delete') {
            $id = (int)($body['id'] ?? 0);
            $own = $db->prepare("SELECT category_id, expense_date FROM expenses WHERE id=? AND user_id=? LIMIT 1");
            $own->execute([$id, $userId]);
            $exp = $own->fetch();
            if (!$exp) { echo json_encode(['success'=>false,'message'=>'Expense not found.']); exit; }

            $db->prepare("DELETE FROM expenses WHERE id=? AND user_id=?")->execute([$id, $userId]);

            // Recalculate savings after deletion
            $expMonth = (int)date('n', strtotime($exp['expense_date']));
            $expYear  = (int)date('Y', strtotime($exp['expense_date']));
            try {
                processBudgetCheck($db, $userId, (int)$exp['category_id'], $expMonth, $expYear);
            } catch (Exception $e) {
                error_log('Budget check after delete: ' . $e->getMessage());
            }

            echo json_encode(['success' => true, 'message' => 'Expense deleted.']);
        }

    } catch (PDOException $e) {
        error_log('Expenses AJAX error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error.']);
    }
    exit;
}

// ── Page data ─────────────────────────────────────────────────
try {
    $db = Database::getInstance()->getConnection();

    $cats = $db->prepare("SELECT id, category_name FROM categories WHERE user_id=? ORDER BY category_name");
    $cats->execute([$userId]);
    $categories = $cats->fetchAll();

    // Filter by month/year
    $filterMonth = (int)($_GET['month'] ?? date('n'));
    $filterYear  = (int)($_GET['year']  ?? date('Y'));

    $expenses = $db->prepare("
        SELECT e.id, e.category_id, e.amount, e.description,
               e.expense_date, e.bill_image,
               c.category_name,
               b.amount AS budget_amount
        FROM expenses e
        JOIN categories c ON c.id = e.category_id
        LEFT JOIN budgets b ON b.category_id = e.category_id
                           AND b.user_id = e.user_id
                           AND b.month = ? AND b.year = ?
        WHERE e.user_id = ?
          AND MONTH(e.expense_date) = ? AND YEAR(e.expense_date) = ?
        ORDER BY e.expense_date DESC, e.id DESC
    ");
    $expenses->execute([$filterMonth, $filterYear, $userId, $filterMonth, $filterYear]);
    $expenses = $expenses->fetchAll();

    // Summary stats
    $totalSpent  = array_sum(array_column($expenses, 'amount'));

    // Savings this month
    $savStmt = $db->prepare("
        SELECT COALESCE(SUM(saved_amount),0)
        FROM savings WHERE user_id=? AND month=? AND year=?
    ");
    $savStmt->execute([$userId, $filterMonth, $filterYear]);
    $totalSavings = (float)$savStmt->fetchColumn();

} catch (PDOException $e) {
    error_log('Expenses page: ' . $e->getMessage());
    $categories   = [];
    $expenses     = [];
    $totalSpent   = 0;
    $totalSavings = 0;
}

$currentYear  = (int)date('Y');
$years        = range($currentYear - 2, $currentYear + 1);
$months       = [1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',
                 7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'];
$pageTitle    = 'Expenses';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4">
    <div>
        <h1 class="et-page-title">Expenses</h1>
        <p class="et-page-subtitle">
            Showing <?= $months[$filterMonth] ?> <?= $filterYear ?>.
        </p>
    </div>
    <?php if (!empty($categories)): ?>
    <button class="btn-et-primary" style="width:auto;padding:.6rem 1.25rem;"
            onclick="toggleForm()">
        <i class="bi bi-plus-lg me-1"></i> Add Expense
    </button>
    <?php endif; ?>
</div>

<!-- Toast -->
<div id="toastArea" style="position:fixed;top:80px;right:20px;z-index:1100;
     display:flex;flex-direction:column;gap:8px;min-width:260px;"></div>

<!-- ── Month filter ────────────────────────────────────────────── -->
<form method="GET" class="et-card mb-4"
      style="padding:14px 18px;display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
    <div>
        <label class="form-label">Month</label>
        <select name="month" class="form-control form-select" style="height:36px;font-size:.875rem;">
            <?php foreach ($months as $n => $mn): ?>
            <option value="<?= $n ?>" <?= $n === $filterMonth ? 'selected' : '' ?>><?= $mn ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div>
        <label class="form-label">Year</label>
        <select name="year" class="form-control form-select" style="height:36px;font-size:.875rem;">
            <?php foreach ($years as $y): ?>
            <option value="<?= $y ?>" <?= $y === $filterYear ? 'selected' : '' ?>><?= $y ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="btn-et-primary" style="width:auto;padding:.5rem 1.25rem;height:36px;">
        <i class="bi bi-funnel me-1"></i> Filter
    </button>
</form>

<!-- ── Stats strip ────────────────────────────────────────────── -->
<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px;">
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.4rem;font-weight:700;color:#d94f3d;">
            <?= formatCurrency($totalSpent) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Total Spent</div>
    </div>
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.4rem;font-weight:700;color:#1a7a4a;">
            <?= formatCurrency($totalSavings) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Saved This Month</div>
    </div>
    <div class="et-card" style="padding:1rem;text-align:center;">
        <div style="font-size:1.4rem;font-weight:700;color:#3b82f6;">
            <?= count($expenses) ?>
        </div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;
                    letter-spacing:.05em;margin-top:2px;">Transactions</div>
    </div>
</div>

<?php if (empty($categories)): ?>
<div class="et-card" style="text-align:center;padding:60px 24px;color:var(--et-muted);">
    <i class="bi bi-tags" style="font-size:3rem;opacity:.2;display:block;margin-bottom:16px;"></i>
    <p style="font-weight:500;color:var(--et-text);margin-bottom:6px;">Create categories first</p>
    <a href="<?= APP_URL ?>/user/categories.php"
       class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;display:inline-flex;gap:6px;">
        <i class="bi bi-tags"></i> Go to Categories
    </a>
</div>
<?php else: ?>

<!-- ── Add / Edit Form ─────────────────────────────────────────── -->
<div class="et-card mb-4" id="expenseFormCard" style="display:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.25rem;">
        <h2 id="formTitle" style="font-family:var(--font-display);font-size:1.15rem;margin:0;">
            New Expense
        </h2>
        <button onclick="closeForm()" style="background:none;border:none;font-size:1.25rem;
                       color:var(--et-muted);cursor:pointer;">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>
    <input type="hidden" id="editExpenseId">
    <div id="formError" class="alert alert-danger" style="display:none;font-size:.85rem;"></div>

    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label">Category <span style="color:#d94f3d">*</span></label>
            <select id="fCatId" class="form-control form-select">
                <option value="">— Select —</option>
                <?php foreach ($categories as $c): ?>
                <option value="<?= $c['id'] ?>"><?= sanitize($c['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label">Amount (<?= CURRENCY ?>) <span style="color:#d94f3d">*</span></label>
            <input type="number" id="fAmount" class="form-control"
                   placeholder="0.00" min="0.01" step="0.01">
        </div>
        <div class="col-md-3">
            <label class="form-label">Date <span style="color:#d94f3d">*</span></label>
            <input type="date" id="fDate" class="form-control"
                   value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>">
        </div>
        <div class="col-md-12">
            <label class="form-label">Description
                <span style="color:var(--et-muted);font-weight:400;">(optional)</span>
            </label>
            <input type="text" id="fDesc" class="form-control"
                   placeholder="e.g. Lunch at restaurant" maxlength="255">
        </div>
    </div>

    <div style="margin-top:1rem;padding:.75rem 1rem;background:#e8f5ee;
                border-radius:10px;font-size:.825rem;color:#145c38;">
        <i class="bi bi-info-circle me-1"></i>
        If this expense exceeds your budget for the selected category and month,
        you'll receive an email alert automatically.
    </div>

    <div style="margin-top:1.25rem;display:flex;gap:10px;">
        <button class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;"
                id="formSaveBtn" onclick="saveExpense()">
            <i class="bi bi-check-lg me-1"></i> Save Expense
        </button>
        <a href="<?= APP_URL ?>/user/bill-scanner.php"
           class="btn btn-outline-secondary" style="border-radius:12px;font-size:.875rem;">
            <i class="bi bi-camera me-1"></i> Scan Bill
        </a>
        <button class="btn btn-outline-secondary" style="border-radius:12px;"
                onclick="closeForm()">Cancel</button>
    </div>
</div>

<!-- ── Expenses table ──────────────────────────────────────────── -->
<div class="et-card">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);
                display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <span style="font-size:.875rem;font-weight:600;">
            Expense Records
            <span style="font-size:.75rem;font-weight:400;color:var(--et-muted);margin-left:6px;">
                (<?= count($expenses) ?>)
            </span>
        </span>
        <?php if (!empty($expenses)): ?>
        <div style="position:relative;">
            <i class="bi bi-search" style="position:absolute;left:10px;top:50%;
               transform:translateY(-50%);font-size:13px;color:var(--et-muted);pointer-events:none;"></i>
            <input type="text" class="form-control" placeholder="Search..."
                   oninput="filterTable(this,'expTable')"
                   style="padding-left:32px;height:34px;font-size:.825rem;max-width:200px;">
        </div>
        <?php endif; ?>
    </div>

    <?php if (empty($expenses)): ?>
    <div style="text-align:center;padding:60px 24px;color:var(--et-muted);">
        <i class="bi bi-receipt" style="font-size:3rem;opacity:.2;display:block;margin-bottom:16px;"></i>
        <p style="font-weight:500;color:var(--et-text);margin-bottom:6px;">
            No expenses in <?= $months[$filterMonth] ?> <?= $filterYear ?>
        </p>
        <button class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;"
                onclick="toggleForm()">
            <i class="bi bi-plus-lg me-1"></i> Add First Expense
        </button>
    </div>
    <?php else: ?>
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;" id="expTable">
            <thead>
                <tr style="background:#f9fafb;">
                    <?php $th='padding:10px 16px;font-size:11px;font-weight:700;
                               text-transform:uppercase;letter-spacing:.05em;
                               color:#64748b;border-bottom:1px solid #e5e7eb;'; ?>
                    <th style="<?= $th ?>">#</th>
                    <th style="<?= $th ?>">Category</th>
                    <th style="<?= $th ?>">Description</th>
                    <th style="<?= $th ?>text-align:right;">Amount</th>
                    <th style="<?= $th ?>">Date</th>
                    <th style="<?= $th ?>text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($expenses as $i => $ex): ?>
            <tr id="exp-row-<?= $ex['id'] ?>" style="border-bottom:1px solid #f1f5f9;
                transition:background .15s;"
                onmouseenter="this.style.background='#f8fafc'"
                onmouseleave="this.style.background=''">
                <td style="padding:13px 16px;font-size:12px;color:#94a3b8;"><?= $i+1 ?></td>
                <td style="padding:13px 16px;">
                    <span style="font-size:.8rem;padding:2px 8px;border-radius:20px;
                                 background:#f1f5f9;color:#64748b;font-weight:500;">
                        <?= sanitize($ex['category_name']) ?>
                    </span>
                </td>
                <td style="padding:13px 16px;font-size:.875rem;color:#64748b;">
                    <?= $ex['description'] ? sanitize($ex['description']) : '—' ?>
                </td>
                <td style="padding:13px 16px;text-align:right;font-weight:700;color:#d94f3d;">
                    <?= formatCurrency($ex['amount']) ?>
                </td>
                <td style="padding:13px 16px;font-size:.825rem;color:#64748b;">
                    <?= formatDate($ex['expense_date']) ?>
                </td>
                <td style="padding:13px 16px;text-align:right;">
                    <div style="display:flex;gap:6px;justify-content:flex-end;">
                        <button onclick="editExpense(<?= htmlspecialchars(json_encode($ex), ENT_QUOTES) ?>)"
                                style="background:none;border:1px solid #e5e7eb;color:#64748b;
                                       border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;"
                                title="Edit">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <button onclick="deleteExpense(<?= $ex['id'] ?>)"
                                style="background:none;border:1px solid #e5e7eb;color:#64748b;
                                       border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;"
                                title="Delete">
                            <i class="bi bi-trash3"></i>
                        </button>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<input type="hidden" id="csrfToken" value="<?= csrfToken() ?>">

<script>
'use strict';
const CSRF = document.getElementById('csrfToken').value;
let isEditing = false;

function showToast(msg, type='success') {
    const a=document.getElementById('toastArea');
    const t=document.createElement('div');
    const c=type==='success'?'#1a7a4a':'#d94f3d';
    const icon=type==='success'?'bi-check-circle-fill':'bi-exclamation-circle-fill';
    t.style.cssText=`display:flex;align-items:center;gap:10px;background:${c};
        color:#fff;padding:11px 16px;border-radius:12px;font-size:13.5px;font-weight:500;
        box-shadow:0 4px 20px rgba(0,0,0,0.18);opacity:0;transform:translateX(20px);
        transition:opacity .25s,transform .25s;`;
    t.innerHTML=`<i class="bi ${icon}" style="font-size:15px;flex-shrink:0;"></i><span>${msg}</span>`;
    a.appendChild(t);
    requestAnimationFrame(()=>{t.style.opacity='1';t.style.transform='translateX(0)';});
    setTimeout(()=>{t.style.opacity='0';setTimeout(()=>t.remove(),280);},3200);
}

function toggleForm() {
    const card=document.getElementById('expenseFormCard');
    if(card.style.display==='none'){resetForm();card.style.display='block';
    card.scrollIntoView({behavior:'smooth',block:'nearest'});}
    else{card.style.display='none';}
}

function closeForm() {
    document.getElementById('expenseFormCard').style.display='none';
    resetForm();
}

function resetForm() {
    document.getElementById('formTitle').textContent='New Expense';
    document.getElementById('editExpenseId').value='';
    document.getElementById('fCatId').value='';
    document.getElementById('fAmount').value='';
    document.getElementById('fDate').value=new Date().toISOString().slice(0,10);
    document.getElementById('fDesc').value='';
    document.getElementById('formError').style.display='none';
    isEditing=false;
}

function editExpense(ex) {
    isEditing=true;
    document.getElementById('formTitle').textContent='Edit Expense';
    document.getElementById('editExpenseId').value=ex.id;
    document.getElementById('fCatId').value=ex.category_id;
    document.getElementById('fAmount').value=ex.amount;
    document.getElementById('fDate').value=ex.expense_date;
    document.getElementById('fDesc').value=ex.description||'';
    document.getElementById('formError').style.display='none';
    document.getElementById('expenseFormCard').style.display='block';
    document.getElementById('expenseFormCard').scrollIntoView({behavior:'smooth',block:'nearest'});
}

async function saveExpense() {
    const errEl=document.getElementById('formError');
    errEl.style.display='none';
    const btn=document.getElementById('formSaveBtn');
    btn.disabled=true;

    const id    =document.getElementById('editExpenseId').value;
    const catId =parseInt(document.getElementById('fCatId').value);
    const amount=parseFloat(document.getElementById('fAmount').value);
    const date  =document.getElementById('fDate').value;
    const desc  =document.getElementById('fDesc').value.trim();

    const payload={action:isEditing?'update':'create',
                   category_id:catId,amount,expense_date:date,description:desc,csrf_token:CSRF};
    if(isEditing) payload.id=parseInt(id);

    try {
        const res=await fetch('expenses.php',{method:'POST',
            headers:{'Content-Type':'application/json'},body:JSON.stringify(payload)});
        const data=await res.json();
        if(data.success){
            showToast(data.message);
            closeForm();
            setTimeout(()=>location.reload(),700);
        } else {
            errEl.textContent=data.message;errEl.style.display='block';
        }
    } catch(e){errEl.textContent='Network error.';errEl.style.display='block';}
    btn.disabled=false;
}

async function deleteExpense(id) {
    if(!confirm('Delete this expense? This cannot be undone.')) return;
    try {
        const res=await fetch('expenses.php',{method:'POST',
            headers:{'Content-Type':'application/json'},
            body:JSON.stringify({action:'delete',id,csrf_token:CSRF})});
        const data=await res.json();
        if(data.success){
            const row=document.getElementById('exp-row-'+id);
            row.style.transition='opacity .3s';row.style.opacity='0';
            setTimeout(()=>{row.remove();},320);
            showToast(data.message);
        } else {showToast(data.message,'error');}
    } catch(e){showToast('Network error.','error');}
}

// Live table search (shared utility from app.js)
function filterTable(input, tableId) {
    const q=input.value.toLowerCase();
    document.querySelectorAll('#'+tableId+' tbody tr').forEach(row=>{
        row.style.display=row.textContent.toLowerCase().includes(q)?'':'none';
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>