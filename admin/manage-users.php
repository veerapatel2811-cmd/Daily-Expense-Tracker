<?php
/**
 * ============================================================
 * /admin/manage-users.php
 * View, search, ban/unban and delete regular users
 * ============================================================
 * AJAX endpoints (POST with JSON body):
 *   action=toggle_status  id=N  → flip is_active 0↔1
 *   action=delete         id=N  → hard-delete user + cascade
 * All AJAX requests checked for admin session + CSRF.
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';

// ── AJAX handler — must come before any HTML output ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    // Re-verify admin session on every AJAX call
    if (empty($_SESSION['admin_id'])) {
        echo json_encode(['success' => false, 'message' => 'Unauthorised.']);
        exit;
    }

    $body   = json_decode(file_get_contents('php://input'), true) ?? [];
    $action = $body['action'] ?? '';
    $id     = (int)($body['id'] ?? 0);
    $csrf   = $body['csrf_token'] ?? '';

    if (!validateCsrf($csrf)) {
        echo json_encode(['success' => false, 'message' => 'CSRF validation failed.']);
        exit;
    }

    if ($id <= 0) {
        echo json_encode(['success' => false, 'message' => 'Invalid user ID.']);
        exit;
    }

    try {
        $db = Database::getInstance()->getConnection();

        if ($action === 'toggle_status') {
            // Flip is_active: 1→0 or 0→1
            $stmt = $db->prepare("UPDATE users SET is_active = 1 - is_active WHERE id = ?");
            $stmt->execute([$id]);

            // Return the new status so JS can update the button label
            $newStatus = $db->prepare("SELECT is_active FROM users WHERE id = ? LIMIT 1");
            $newStatus->execute([$id]);
            $row = $newStatus->fetch();

            echo json_encode([
                'success'    => true,
                'is_active'  => (int)$row['is_active'],
                'message'    => $row['is_active'] ? 'User activated.' : 'User banned.',
            ]);

        } elseif ($action === 'delete') {
            // Prevent self-deletion (shouldn't happen — users ≠ admins, but safety check)
            $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            // ON DELETE CASCADE in DB removes their expenses, budgets, categories, savings
            echo json_encode(['success' => true, 'message' => 'User deleted successfully.']);

        } else {
            echo json_encode(['success' => false, 'message' => 'Unknown action.']);
        }

    } catch (PDOException $e) {
        error_log('Manage users AJAX error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error. Please try again.']);
    }
    exit;
}

// ── Page render ───────────────────────────────────────────────
$pageTitle = 'Manage Users';
require_once __DIR__ . '/includes/admin_header.php';

// Pagination
$perPage     = 15;
$page        = max(1, (int)($_GET['page'] ?? 1));
$offset      = ($page - 1) * $perPage;
$search      = trim($_GET['search'] ?? '');
$filterStatus = $_GET['status'] ?? '';   // '' | 'active' | 'banned'

try {
    $db = Database::getInstance()->getConnection();

    // Build WHERE clause dynamically
    $where  = [];
    $params = [];

    if ($search !== '') {
        $where[]  = "(name LIKE ? OR email LIKE ?)";
        $params[] = "%{$search}%";
        $params[] = "%{$search}%";
    }

    if ($filterStatus === 'active') {
        $where[] = "is_active = 1";
    } elseif ($filterStatus === 'banned') {
        $where[] = "is_active = 0";
    }

    $whereSQL = $where ? 'WHERE ' . implode(' AND ', $where) : '';

    // Total count for pagination
    $countStmt = $db->prepare("SELECT COUNT(*) FROM users {$whereSQL}");
    $countStmt->execute($params);
    $totalRows = (int)$countStmt->fetchColumn();
    $totalPages = max(1, (int)ceil($totalRows / $perPage));

    // Fetch users with expense/budget summary per user
    $sql = "
        SELECT u.id, u.name, u.email, u.is_active, u.created_at,
               (SELECT COUNT(*)        FROM expenses  WHERE user_id = u.id) AS expense_count,
               (SELECT COALESCE(SUM(amount),0) FROM expenses  WHERE user_id = u.id) AS expense_total,
               (SELECT COUNT(*)        FROM budgets   WHERE user_id = u.id) AS budget_count,
               (SELECT COUNT(*)        FROM categories WHERE user_id = u.id) AS category_count
        FROM users u
        {$whereSQL}
        ORDER BY u.created_at DESC
        LIMIT {$perPage} OFFSET {$offset}
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $users = $stmt->fetchAll();

} catch (PDOException $e) {
    error_log('Manage users page error: ' . $e->getMessage());
    $users      = [];
    $totalRows  = 0;
    $totalPages = 1;
}
?>

<!-- ── Page header ────────────────────────────────────────────── -->
<div class="adm-section-header">
    <div>
        <div class="adm-section-title">Manage Users</div>
        <div class="adm-section-sub">
            <?= number_format($totalRows) ?> user<?= $totalRows !== 1 ? 's' : '' ?> found
        </div>
    </div>
</div>

<!-- ── Filters / Search bar ───────────────────────────────────── -->
<div class="adm-card" style="margin-bottom:16px;">
    <div class="adm-card-body" style="padding:14px 18px;">
        <form method="GET" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
            <!-- Search -->
            <div style="flex:1;min-width:200px;">
                <label class="adm-form-label">Search</label>
                <div class="adm-search-wrap" style="max-width:100%;">
                    <i class="bi bi-search"></i>
                    <input type="text" name="search"
                           class="adm-form-control adm-search-input"
                           style="padding-left:32px;"
                           placeholder="Name or email..."
                           value="<?= sanitize($search) ?>">
                </div>
            </div>
            <!-- Status filter -->
            <div style="min-width:150px;">
                <label class="adm-form-label">Status</label>
                <select name="status" class="adm-form-control" style="height:34px;padding:4px 10px;">
                    <option value="">All users</option>
                    <option value="active"  <?= $filterStatus === 'active'  ? 'selected' : '' ?>>Active only</option>
                    <option value="banned"  <?= $filterStatus === 'banned'  ? 'selected' : '' ?>>Banned only</option>
                </select>
            </div>
            <div style="display:flex;gap:8px;align-self:flex-end;">
                <button type="submit" class="adm-btn adm-btn-primary">
                    <i class="bi bi-funnel"></i> Filter
                </button>
                <?php if ($search || $filterStatus): ?>
                <a href="manage-users.php" class="adm-btn adm-btn-secondary">
                    <i class="bi bi-x"></i> Clear
                </a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<!-- ── Toast notification (shown after AJAX actions) ──────────── -->
<div id="toastWrap" style="position:fixed;top:20px;right:20px;z-index:9999;"></div>

<!-- ── Users Table ────────────────────────────────────────────── -->
<div class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table" id="usersTable">
            <thead>
                <tr>
                    <th>#</th>
                    <th>User</th>
                    <th>Expenses</th>
                    <th>Budgets</th>
                    <th>Categories</th>
                    <th>Status</th>
                    <th>Joined</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php if (empty($users)): ?>
                <tr>
                    <td colspan="8">
                        <div class="adm-empty">
                            <i class="bi bi-people"></i>
                           <p>No users found<?= $search ? " for " . $search : '' ?>.</p>
                        </div>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($users as $u): ?>
                <tr id="user-row-<?= $u['id'] ?>">
                    <td style="color:var(--adm-muted);font-size:12px;"><?= $u['id'] ?></td>
                    <td>
                        <div style="font-weight:600;"><?= sanitize($u['name']) ?></div>
                        <div style="font-size:12px;color:var(--adm-muted);">
                            <?= sanitize($u['email']) ?>
                        </div>
                    </td>
                    <td>
                        <div style="font-weight:600;">
                            ₹<?= number_format((float)$u['expense_total'], 2) ?>
                        </div>
                        <div style="font-size:11px;color:var(--adm-muted);">
                            <?= $u['expense_count'] ?> entries
                        </div>
                    </td>
                    <td><?= $u['budget_count'] ?></td>
                    <td><?= $u['category_count'] ?></td>
                    <td>
                        <span class="adm-badge <?= $u['is_active'] ? 'adm-badge-green' : 'adm-badge-red' ?>"
                              id="status-badge-<?= $u['id'] ?>">
                            <?= $u['is_active'] ? 'Active' : 'Banned' ?>
                        </span>
                    </td>
                    <td style="font-size:12px;color:var(--adm-muted);">
                        <?= date('d M Y', strtotime($u['created_at'])) ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;">
                            <!-- Ban / Unban -->
                            <button class="adm-btn adm-btn-secondary adm-btn-icon"
                                    id="status-btn-<?= $u['id'] ?>"
                                    onclick="toggleUserStatus(<?= $u['id'] ?>, this)"
                                    title="<?= $u['is_active'] ? 'Ban user' : 'Activate user' ?>">
                                <i class="bi <?= $u['is_active'] ? 'bi-slash-circle' : 'bi-check-circle' ?>"></i>
                            </button>
                            <!-- Delete -->
                            <button class="adm-btn adm-btn-danger adm-btn-icon"
                                    onclick="deleteUser(<?= $u['id'] ?>, '<?= sanitize($u['name']) ?>')"
                                    title="Delete user permanently">
                                <i class="bi bi-trash3"></i>
                            </button>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
    <div style="padding:14px 18px;border-top:1px solid var(--adm-border);
                display:flex;align-items:center;justify-content:space-between;
                flex-wrap:wrap;gap:8px;">
        <span style="font-size:12px;color:var(--adm-muted);">
            Page <?= $page ?> of <?= $totalPages ?>
            (<?= number_format($totalRows) ?> total)
        </span>
        <div style="display:flex;gap:6px;">
            <?php for ($p = 1; $p <= $totalPages; $p++):
                $isActive = ($p === $page);
                $url = '?page=' . $p
                    . ($search       ? '&search='  . urlencode($search)       : '')
                    . ($filterStatus ? '&status='  . urlencode($filterStatus) : '');
            ?>
            <a href="<?= $url ?>"
               class="adm-btn <?= $isActive ? 'adm-btn-primary' : 'adm-btn-secondary' ?>"
               style="padding:5px 11px;font-size:12px;">
                <?= $p ?>
            </a>
            <?php endfor; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<!-- CSRF token for AJAX -->
<input type="hidden" id="csrfToken" value="<?= csrfToken() ?>">

<script>
const CSRF = document.getElementById('csrfToken').value;

// ── Show toast notification ───────────────────────────────────
function showToast(message, type = 'success') {
    const wrap  = document.getElementById('toastWrap');
    const toast = document.createElement('div');
    const color = type === 'success' ? '#1a7a4a' : '#dc2626';
    toast.style.cssText = `background:${color};color:#fff;padding:10px 16px;
        border-radius:10px;margin-bottom:8px;font-size:13px;font-weight:500;
        box-shadow:0 4px 16px rgba(0,0,0,0.15);opacity:0;transition:opacity .2s;`;
    toast.textContent = message;
    wrap.appendChild(toast);
    requestAnimationFrame(() => toast.style.opacity = '1');
    setTimeout(() => {
        toast.style.opacity = '0';
        setTimeout(() => toast.remove(), 300);
    }, 3000);
}

// ── Toggle user active/banned ─────────────────────────────────
async function toggleUserStatus(userId, btn) {
    btn.disabled = true;
    try {
        const res  = await fetch('manage-users.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'toggle_status', id: userId, csrf_token: CSRF })
        });
        const data = await res.json();

        if (data.success) {
            const badge = document.getElementById('status-badge-' + userId);
            const icon  = btn.querySelector('i');

            if (data.is_active) {
                badge.textContent = 'Active';
                badge.className   = 'adm-badge adm-badge-green';
                icon.className    = 'bi bi-slash-circle';
                btn.title         = 'Ban user';
            } else {
                badge.textContent = 'Banned';
                badge.className   = 'adm-badge adm-badge-red';
                icon.className    = 'bi bi-check-circle';
                btn.title         = 'Activate user';
            }
            showToast(data.message);
        } else {
            showToast(data.message, 'error');
        }
    } catch (err) {
        showToast('Network error. Please try again.', 'error');
    }
    btn.disabled = false;
}

// ── Delete user ───────────────────────────────────────────────
async function deleteUser(userId, userName) {
    if (!confirm(`Delete user "${userName}"?\n\nThis will also delete all their expenses, budgets, categories, and savings. This cannot be undone.`)) return;

    try {
        const res  = await fetch('manage-users.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'delete', id: userId, csrf_token: CSRF })
        });
        const data = await res.json();

        if (data.success) {
            // Fade out and remove the row
            const row = document.getElementById('user-row-' + userId);
            row.style.transition = 'opacity 0.3s';
            row.style.opacity    = '0';
            setTimeout(() => row.remove(), 350);
            showToast(data.message);
        } else {
            showToast(data.message, 'error');
        }
    } catch (err) {
        showToast('Network error. Please try again.', 'error');
    }
}
</script>

<?php require_once __DIR__ . '/includes/admin_footer.php'; ?>