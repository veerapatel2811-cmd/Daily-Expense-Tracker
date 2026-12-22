<?php
/**
 * ============================================================
 * /user/budgets.php
 * Budget Management — Add / Edit / Delete budgets per category per month
 * ============================================================
 * AJAX endpoints (POST JSON):
 *   action=create   — insert new budget
 *   action=update   — edit existing budget
 *   action=delete   — remove budget
 * Each budget is unique per user + category + month + year.
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

// ── AJAX handler ──────────────────────────────────────────────
$ct = $_SERVER['CONTENT_TYPE'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && str_contains($ct, 'application/json')) {
    header('Content-Type: application/json');

    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';

    if (!validateCsrf($body['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Security check failed. Refresh and try again.']);
        exit;
    }

    try {
        $db = Database::getInstance()->getConnection();

        // ── Validate category belongs to this user ─────────
        $validateCategory = function(int $catId) use ($db, $userId): bool {
            $s = $db->prepare("SELECT id FROM categories WHERE id = ? AND user_id = ? LIMIT 1");
            $s->execute([$catId, $userId]);
            return (bool)$s->fetch();
        };

        if ($action === 'create') {
            $catId  = (int)($body['category_id'] ?? 0);
            $amount = (float)($body['amount']     ?? 0);
            $month  = (int)($body['month']        ?? 0);
            $year   = (int)($body['year']         ?? 0);

            $errs = [];
            if ($catId  <= 0)             $errs[] = 'Please select a category.';
            if ($amount <= 0)             $errs[] = 'Amount must be greater than zero.';
            if ($month < 1 || $month > 12) $errs[] = 'Invalid month.';
            if ($year  < 2000)            $errs[] = 'Invalid year.';
            if (!$validateCategory($catId)) $errs[] = 'Invalid category.';

            if ($errs) { echo json_encode(['success' => false, 'message' => implode(' ', $errs)]); exit; }

            // Unique constraint: one budget per user+category+month+year
            $dup = $db->prepare("SELECT id FROM budgets WHERE user_id=? AND category_id=? AND month=? AND year=? LIMIT 1");
            $dup->execute([$userId, $catId, $month, $year]);
            if ($dup->fetch()) {
                echo json_encode(['success' => false, 'message' => 'A budget already exists for this category and month.']);
                exit;
            }

            $db->prepare("INSERT INTO budgets (user_id, category_id, amount, month, year) VALUES (?,?,?,?,?)")
               ->execute([$userId, $catId, $amount, $month, $year]);

            $newId = (int)$db->lastInsertId();

            // Fetch category name for response
            $cn = $db->prepare("SELECT category_name FROM categories WHERE id = ?");
            $cn->execute([$catId]);
            $catName = $cn->fetchColumn();

            $monthName = date('M', mktime(0,0,0,$month,1,$year));

            echo json_encode([
                'success' => true,
                'message' => 'Budget created.',
                'budget'  => [
                    'id'            => $newId,
                    'category_name' => $catName,
                    'amount'        => number_format($amount, 2),
                    'month_label'   => "{$monthName} {$year}",
                    'month'         => $month,
                    'year'          => $year,
                    'spent'         => '0.00',
                    'remaining'     => number_format($amount, 2),
                    'status'        => 'under_budget',
                ],
            ]);

        } elseif ($action === 'update') {
            $id     = (int)($body['id']          ?? 0);
            $catId  = (int)($body['category_id'] ?? 0);
            $amount = (float)($body['amount']     ?? 0);
            $month  = (int)($body['month']        ?? 0);
            $year   = (int)($body['year']         ?? 0);

            $errs = [];
            if ($id     <= 0)              $errs[] = 'Invalid budget.';
            if ($catId  <= 0)              $errs[] = 'Please select a category.';
            if ($amount <= 0)              $errs[] = 'Amount must be greater than zero.';
            if ($month < 1 || $month > 12) $errs[] = 'Invalid month.';
            if ($year  < 2000)             $errs[] = 'Invalid year.';
            if (!$validateCategory($catId)) $errs[] = 'Invalid category.';

            if ($errs) { echo json_encode(['success' => false, 'message' => implode(' ', $errs)]); exit; }

            // Ownership check
            $own = $db->prepare("SELECT id FROM budgets WHERE id=? AND user_id=? LIMIT 1");
            $own->execute([$id, $userId]);
            if (!$own->fetch()) { echo json_encode(['success' => false, 'message' => 'Budget not found.']); exit; }

            // Dup check (exclude self)
            $dup = $db->prepare("SELECT id FROM budgets WHERE user_id=? AND category_id=? AND month=? AND year=? AND id!=? LIMIT 1");
            $dup->execute([$userId, $catId, $month, $year, $id]);
            if ($dup->fetch()) {
                echo json_encode(['success' => false, 'message' => 'A budget already exists for this category and month.']);
                exit;
            }

            $db->prepare("UPDATE budgets SET category_id=?, amount=?, month=?, year=? WHERE id=? AND user_id=?")
               ->execute([$catId, $amount, $month, $year, $id, $userId]);

            echo json_encode(['success' => true, 'message' => 'Budget updated.']);

        } elseif ($action === 'delete') {
            $id = (int)($body['id'] ?? 0);
            if ($id <= 0) { echo json_encode(['success' => false, 'message' => 'Invalid budget.']); exit; }

            $own = $db->prepare("SELECT id FROM budgets WHERE id=? AND user_id=? LIMIT 1");
            $own->execute([$id, $userId]);
            if (!$own->fetch()) { echo json_encode(['success' => false, 'message' => 'Budget not found.']); exit; }

            $db->prepare("DELETE FROM budgets WHERE id=? AND user_id=?")->execute([$id, $userId]);
            echo json_encode(['success' => true, 'message' => 'Budget deleted.']);
        }

    } catch (PDOException $e) {
        error_log('Budgets AJAX: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error. Please try again.']);
    }
    exit;
}

// ── Page data ─────────────────────────────────────────────────
try {
    $db = Database::getInstance()->getConnection();

    // All categories for dropdowns
    $cats = $db->prepare("SELECT id, category_name FROM categories WHERE user_id=? ORDER BY category_name");
    $cats->execute([$userId]);
    $categories = $cats->fetchAll();

    // Budgets with actual spend from expenses table
    $budgets = $db->prepare("
        SELECT b.id, b.category_id, b.amount, b.month, b.year,
               c.category_name,
               COALESCE(SUM(e.amount), 0) AS spent
        FROM budgets b
        JOIN categories c ON c.id = b.category_id
        LEFT JOIN expenses e
               ON e.category_id = b.category_id
              AND e.user_id      = b.user_id
              AND MONTH(e.expense_date) = b.month
              AND YEAR(e.expense_date)  = b.year
        WHERE b.user_id = ?
        GROUP BY b.id
        ORDER BY b.year DESC, b.month DESC, c.category_name
    ");
    $budgets->execute([$userId]);
    $budgets = $budgets->fetchAll();

} catch (PDOException $e) {
    error_log('Budgets page: ' . $e->getMessage());
    $categories = [];
    $budgets    = [];
}

// Year options for form
$currentYear = (int)date('Y');
$years       = range($currentYear - 1, $currentYear + 2);
$months      = [1=>'January',2=>'February',3=>'March',4=>'April',5=>'May',6=>'June',
                7=>'July',8=>'August',9=>'September',10=>'October',11=>'November',12=>'December'];

$pageTitle = 'Budgets';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-flex align-items-start justify-content-between flex-wrap gap-3 mb-4">
    <div>
        <h1 class="et-page-title">Budgets</h1>
        <p class="et-page-subtitle">Set monthly spending limits per category.</p>
    </div>
    <?php if (!empty($categories)): ?>
    <button class="btn-et-primary" style="width:auto;padding:.6rem 1.25rem;"
            onclick="toggleForm()">
        <i class="bi bi-plus-lg me-1"></i> Add Budget
    </button>
    <?php endif; ?>
</div>

<!-- Toast -->
<div id="toastArea" style="position:fixed;top:80px;right:20px;z-index:1100;
     display:flex;flex-direction:column;gap:8px;min-width:260px;"></div>

<?php if (empty($categories)): ?>
<!-- No categories yet -->
<div class="et-card" style="text-align:center;padding:60px 24px;color:var(--et-muted);">
    <i class="bi bi-tags" style="font-size:3rem;opacity:.2;display:block;margin-bottom:16px;"></i>
    <p style="font-size:.95rem;font-weight:500;color:var(--et-text);margin-bottom:6px;">
        Create categories first
    </p>
    <p style="font-size:.85rem;margin-bottom:20px;">
        You need at least one category before setting budgets.
    </p>
    <a href="<?= APP_URL ?>/user/categories.php"
       class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;display:inline-flex;gap:6px;">
        <i class="bi bi-tags"></i> Go to Categories
    </a>
</div>
<?php else: ?>

<!-- ── Add / Edit Form ─────────────────────────────────────────── -->
<div class="et-card mb-4" id="budgetFormCard" style="display:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.25rem;">
        <h2 id="formTitle" style="font-family:var(--font-display);font-size:1.15rem;margin:0;">
            New Budget
        </h2>
        <button onclick="closeForm()"
                style="background:none;border:none;font-size:1.25rem;
                       color:var(--et-muted);cursor:pointer;">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>

    <input type="hidden" id="editBudgetId">
    <div id="formError" class="alert alert-danger" style="display:none;font-size:.85rem;"></div>

    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label">Category <span style="color:#d94f3d">*</span></label>
            <select id="fCatId" class="form-control form-select">
                <option value="">— Select category —</option>
                <?php foreach ($categories as $c): ?>
                <option value="<?= $c['id'] ?>"><?= sanitize($c['category_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label">Month <span style="color:#d94f3d">*</span></label>
            <select id="fMonth" class="form-control form-select">
                <?php foreach ($months as $num => $name): ?>
                <option value="<?= $num ?>"
                    <?= ($num == (int)date('n')) ? 'selected' : '' ?>>
                    <?= $name ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label">Year <span style="color:#d94f3d">*</span></label>
            <select id="fYear" class="form-control form-select">
                <?php foreach ($years as $y): ?>
                <option value="<?= $y ?>" <?= ($y === $currentYear) ? 'selected' : '' ?>>
                    <?= $y ?>
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-3">
            <label class="form-label">Amount (<?= CURRENCY ?>) <span style="color:#d94f3d">*</span></label>
            <input type="number" id="fAmount" class="form-control"
                   placeholder="0.00" min="0.01" step="0.01">
        </div>
    </div>

    <div style="margin-top:1.25rem;display:flex;gap:10px;">
        <button class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;"
                id="formSaveBtn" onclick="saveBudget()">
            <i class="bi bi-check-lg me-1"></i> Save Budget
        </button>
        <button class="btn btn-outline-secondary" style="border-radius:12px;"
                onclick="closeForm()">Cancel</button>
    </div>
</div>

<!-- ── Budget Table ────────────────────────────────────────────── -->
<div class="et-card">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);
                display:flex;align-items:center;justify-content:space-between;">
        <span style="font-size:.875rem;font-weight:600;">
            All Budgets
            <span style="font-size:.75rem;font-weight:400;color:var(--et-muted);margin-left:6px;">
                (<?= count($budgets) ?>)
            </span>
        </span>
    </div>

    <?php if (empty($budgets)): ?>
    <div style="text-align:center;padding:60px 24px;color:var(--et-muted);">
        <i class="bi bi-pie-chart" style="font-size:3rem;opacity:.2;display:block;margin-bottom:16px;"></i>
        <p style="font-size:.95rem;font-weight:500;color:var(--et-text);margin-bottom:6px;">
            No budgets yet
        </p>
        <p style="font-size:.85rem;margin-bottom:20px;">
            Add a budget to start tracking your spending limits.
        </p>
        <button class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;"
                onclick="toggleForm()">
            <i class="bi bi-plus-lg me-1"></i> Add your first budget
        </button>
    </div>
    <?php else: ?>
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;" id="budgetTable">
            <thead>
                <tr style="background:#f9fafb;">
                    <?php
                    $th = 'padding:10px 16px;font-size:11px;font-weight:700;
                           text-transform:uppercase;letter-spacing:.05em;
                           color:#64748b;border-bottom:1px solid #e5e7eb;';
                    ?>
                    <th style="<?= $th ?>">#</th>
                    <th style="<?= $th ?>">Category</th>
                    <th style="<?= $th ?>">Period</th>
                    <th style="<?= $th ?>text-align:right;">Budget</th>
                    <th style="<?= $th ?>text-align:right;">Spent</th>
                    <th style="<?= $th ?>text-align:right;">Remaining</th>
                    <th style="<?= $th ?>">Progress</th>
                    <th style="<?= $th ?>text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody id="budgetTableBody">
            <?php foreach ($budgets as $i => $b):
                $spent     = (float)$b['spent'];
                $budget    = (float)$b['amount'];
                $remaining = $budget - $spent;
                $pct       = $budget > 0 ? min(100, round(($spent / $budget) * 100)) : 0;
                $overBudget = $spent > $budget;
                $barColor  = $pct >= 100 ? '#d94f3d' : ($pct >= 80 ? '#f59e0b' : '#1a7a4a');
                $monthName = date('M', mktime(0,0,0,$b['month'],1));
            ?>
            <tr id="bud-row-<?= $b['id'] ?>" style="border-bottom:1px solid #f1f5f9;">
                <td style="padding:13px 16px;font-size:12px;color:#94a3b8;"><?= $i+1 ?></td>
                <td style="padding:13px 16px;">
                    <span style="font-weight:500;"><?= sanitize($b['category_name']) ?></span>
                </td>
                <td style="padding:13px 16px;font-size:.85rem;color:#64748b;">
                    <?= $monthName ?> <?= $b['year'] ?>
                </td>
                <td style="padding:13px 16px;text-align:right;font-weight:600;">
                    <?= formatCurrency($budget) ?>
                </td>
                <td style="padding:13px 16px;text-align:right;color:#d94f3d;font-weight:500;">
                    <?= formatCurrency($spent) ?>
                </td>
                <td style="padding:13px 16px;text-align:right;
                           color:<?= $overBudget ? '#d94f3d' : '#1a7a4a' ?>;font-weight:600;">
                    <?= $overBudget ? '-' : '' ?><?= formatCurrency(abs($remaining)) ?>
                </td>
                <td style="padding:13px 16px;min-width:120px;">
                    <div style="background:#f1f5f9;border-radius:4px;height:7px;overflow:hidden;">
                        <div style="width:<?= $pct ?>%;height:100%;
                                    background:<?= $barColor ?>;
                                    border-radius:4px;transition:width .4s;"></div>
                    </div>
                    <div style="font-size:11px;color:#64748b;margin-top:3px;">
                        <?= $pct ?>%
                        <?php if ($overBudget): ?>
                            <span style="color:#d94f3d;font-weight:600;">Over budget!</span>
                        <?php endif; ?>
                    </div>
                </td>
                <td style="padding:13px 16px;text-align:right;">
                    <div style="display:flex;gap:6px;justify-content:flex-end;">
                        <button onclick="editBudget(<?= htmlspecialchars(json_encode($b), ENT_QUOTES) ?>)"
                                style="background:none;border:1px solid #e5e7eb;color:#64748b;
                                       border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;"
                                title="Edit">
                            <i class="bi bi-pencil"></i>
                        </button>
                        <button onclick="deleteBudget(<?= $b['id'] ?>)"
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
    const a = document.getElementById('toastArea');
    const t = document.createElement('div');
    const c = type==='success' ? '#1a7a4a' : '#d94f3d';
    const icon = type==='success' ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill';
    t.style.cssText = `display:flex;align-items:center;gap:10px;background:${c};
        color:#fff;padding:11px 16px;border-radius:12px;font-size:13.5px;font-weight:500;
        box-shadow:0 4px 20px rgba(0,0,0,0.18);opacity:0;transform:translateX(20px);
        transition:opacity .25s,transform .25s;`;
    t.innerHTML = `<i class="bi ${icon}" style="font-size:15px;flex-shrink:0;"></i><span>${msg}</span>`;
    a.appendChild(t);
    requestAnimationFrame(() => { t.style.opacity='1'; t.style.transform='translateX(0)'; });
    setTimeout(() => { t.style.opacity='0'; setTimeout(() => t.remove(), 280); }, 3200);
}

function toggleForm() {
    const card = document.getElementById('budgetFormCard');
    card.style.display = card.style.display === 'none' ? 'block' : 'none';
    if (card.style.display === 'block') {
        resetForm();
        card.scrollIntoView({ behavior:'smooth', block:'nearest' });
    }
}

function closeForm() {
    document.getElementById('budgetFormCard').style.display = 'none';
    resetForm();
}

function resetForm() {
    document.getElementById('formTitle').textContent = 'New Budget';
    document.getElementById('editBudgetId').value    = '';
    document.getElementById('fCatId').value          = '';
    document.getElementById('fAmount').value         = '';
    document.getElementById('formError').style.display = 'none';
    isEditing = false;
}

function editBudget(b) {
    isEditing = true;
    document.getElementById('formTitle').textContent = 'Edit Budget';
    document.getElementById('editBudgetId').value    = b.id;
    document.getElementById('fCatId').value          = b.category_id;
    document.getElementById('fMonth').value          = b.month;
    document.getElementById('fYear').value           = b.year;
    document.getElementById('fAmount').value         = b.amount;
    document.getElementById('formError').style.display = 'none';
    document.getElementById('budgetFormCard').style.display = 'block';
    document.getElementById('budgetFormCard').scrollIntoView({ behavior:'smooth', block:'nearest' });
}

async function saveBudget() {
    const errEl = document.getElementById('formError');
    errEl.style.display = 'none';
    const btn = document.getElementById('formSaveBtn');
    btn.disabled = true;

    const id     = document.getElementById('editBudgetId').value;
    const catId  = parseInt(document.getElementById('fCatId').value);
    const month  = parseInt(document.getElementById('fMonth').value);
    const year   = parseInt(document.getElementById('fYear').value);
    const amount = parseFloat(document.getElementById('fAmount').value);

    const payload = { action: isEditing ? 'update' : 'create',
                      category_id: catId, month, year, amount, csrf_token: CSRF };
    if (isEditing) payload.id = parseInt(id);

    try {
        const res  = await fetch('budgets.php', { method:'POST',
            headers:{'Content-Type':'application/json'}, body: JSON.stringify(payload) });
        const data = await res.json();

        if (data.success) {
            showToast(data.message);
            closeForm();
            setTimeout(() => location.reload(), 600);
        } else {
            errEl.textContent   = data.message;
            errEl.style.display = 'block';
        }
    } catch(e) {
        errEl.textContent   = 'Network error. Please try again.';
        errEl.style.display = 'block';
    }
    btn.disabled = false;
}

async function deleteBudget(id) {
    if (!confirm('Delete this budget? This cannot be undone.')) return;
    try {
        const res  = await fetch('budgets.php', { method:'POST',
            headers:{'Content-Type':'application/json'},
            body: JSON.stringify({ action:'delete', id, csrf_token:CSRF }) });
        const data = await res.json();
        if (data.success) {
            const row = document.getElementById('bud-row-' + id);
            row.style.transition = 'opacity .3s';
            row.style.opacity    = '0';
            setTimeout(() => row.remove(), 320);
            showToast(data.message);
        } else {
            showToast(data.message, 'error');
        }
    } catch(e) { showToast('Network error.', 'error'); }
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>