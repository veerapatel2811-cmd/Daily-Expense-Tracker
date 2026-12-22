<?php
/**
 * ============================================================
 * /admin/manage-admins.php
 * Add / Edit / Delete admin accounts
 * ============================================================
 * Uses form-encoded POST (most reliable on XAMPP/Windows)
 * AJAX detected via $_POST['ajax'] = '1'
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireAdminLogin();

$myId         = (int)$_SESSION['admin_id'];
$isSuperAdmin = ($_SESSION['admin_role'] === 'superadmin');

// ============================================================
// AJAX HANDLER
// ============================================================
if (!empty($_POST['ajax'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');

    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Security check failed. Please refresh the page.']);
        exit;
    }

    $action = trim($_POST['action'] ?? '');
    $id     = (int)($_POST['id']   ?? 0);

    try {
        $db = Database::getInstance()->getConnection();

        // ── CREATE ─────────────────────────────────────────
        if ($action === 'create') {
            if (!$isSuperAdmin) {
                echo json_encode(['success' => false, 'message' => 'Only superadmins can create admin accounts.']);
                exit;
            }

            $name     = trim($_POST['name']     ?? '');
            $email    = strtolower(trim($_POST['email'] ?? ''));
            $password = $_POST['password']      ?? '';
            $role     = in_array($_POST['role'] ?? '', ['admin', 'superadmin'])
                        ? $_POST['role'] : 'admin';

            // Validate
            $errs = [];
            if (strlen($name) < 2)                              $errs[] = 'Name must be at least 2 characters.';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL))     $errs[] = 'Invalid email address.';
            if (strlen($password) < 8)                          $errs[] = 'Password must be at least 8 characters.';
            if (!preg_match('/[A-Z]/', $password))              $errs[] = 'Password needs an uppercase letter (A-Z).';
            if (!preg_match('/[0-9]/', $password))              $errs[] = 'Password needs a number (0-9).';

            if ($errs) {
                echo json_encode(['success' => false, 'message' => implode(' ', $errs)]);
                exit;
            }

            // Check email uniqueness
            $dup = $db->prepare("SELECT id FROM admins WHERE email = ? LIMIT 1");
            $dup->execute([$email]);
            if ($dup->fetch()) {
                echo json_encode(['success' => false, 'message' => 'An admin with this email already exists.']);
                exit;
            }

            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
            $db->prepare("INSERT INTO admins (name, email, password, role) VALUES (?, ?, ?, ?)")
               ->execute([$name, $email, $hash, $role]);

            $newId = (int)$db->lastInsertId();

            echo json_encode([
                'success' => true,
                'message' => 'Admin created successfully.',
                'admin'   => [
                    'id'         => $newId,
                    'name'       => $name,
                    'email'      => $email,
                    'role'       => $role,
                    'is_active'  => 1,
                    'created_at' => date('d M Y'),
                ],
            ]);

        // ── UPDATE ─────────────────────────────────────────
        } elseif ($action === 'update') {
            if ($id <= 0) {
                echo json_encode(['success' => false, 'message' => 'Invalid admin ID.']);
                exit;
            }

            // Non-superadmins can only edit themselves
            if (!$isSuperAdmin && $id !== $myId) {
                echo json_encode(['success' => false, 'message' => 'You can only edit your own account.']);
                exit;
            }

            $name  = trim($_POST['name']  ?? '');
            $email = strtolower(trim($_POST['email'] ?? ''));
            $role  = in_array($_POST['role'] ?? '', ['admin', 'superadmin'])
                     ? $_POST['role'] : 'admin';
            $newPw = $_POST['password'] ?? '';

            $errs = [];
            if (strlen($name) < 2)                          $errs[] = 'Name must be at least 2 characters.';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errs[] = 'Invalid email address.';

            if ($newPw !== '') {
                if (strlen($newPw) < 8)                     $errs[] = 'Password must be at least 8 characters.';
                if (!preg_match('/[A-Z]/', $newPw))         $errs[] = 'Password needs an uppercase letter.';
                if (!preg_match('/[0-9]/', $newPw))         $errs[] = 'Password needs a number.';
            }

            // Prevent last superadmin from demoting themselves
            if ($id === $myId && $isSuperAdmin && $role !== 'superadmin') {
                $countSuper = (int)$db->query(
                    "SELECT COUNT(*) FROM admins WHERE role='superadmin' AND is_active=1"
                )->fetchColumn();
                if ($countSuper <= 1) {
                    echo json_encode(['success' => false, 'message' => 'Cannot demote the last superadmin.']);
                    exit;
                }
            }

            if ($errs) {
                echo json_encode(['success' => false, 'message' => implode(' ', $errs)]);
                exit;
            }

            // Check email uniqueness (exclude self)
            $dup = $db->prepare("SELECT id FROM admins WHERE email = ? AND id != ? LIMIT 1");
            $dup->execute([$email, $id]);
            if ($dup->fetch()) {
                echo json_encode(['success' => false, 'message' => 'Another admin already uses this email.']);
                exit;
            }

            if ($newPw !== '') {
                $hash = password_hash($newPw, PASSWORD_BCRYPT, ['cost' => 12]);
                $db->prepare("UPDATE admins SET name=?, email=?, role=?, password=? WHERE id=?")
                   ->execute([$name, $email, $role, $hash, $id]);
            } else {
                $db->prepare("UPDATE admins SET name=?, email=?, role=? WHERE id=?")
                   ->execute([$name, $email, $role, $id]);
            }

            // Refresh session if editing self
            if ($id === $myId) {
                $_SESSION['admin_name']  = $name;
                $_SESSION['admin_email'] = $email;
                $_SESSION['admin_role']  = $role;
            }

            echo json_encode([
                'success' => true,
                'message' => 'Admin updated successfully.',
                'name'    => $name,
                'email'   => $email,
                'role'    => $role,
            ]);

        // ── DELETE ─────────────────────────────────────────
        } elseif ($action === 'delete') {
            if (!$isSuperAdmin) {
                echo json_encode(['success' => false, 'message' => 'Only superadmins can delete admins.']);
                exit;
            }
            if ($id === $myId) {
                echo json_encode(['success' => false, 'message' => 'You cannot delete your own account.']);
                exit;
            }

            // Prevent deleting last superadmin
            $targetRole = $db->prepare("SELECT role FROM admins WHERE id=? LIMIT 1");
            $targetRole->execute([$id]);
            $target = $targetRole->fetch();
            if ($target && $target['role'] === 'superadmin') {
                $countSuper = (int)$db->query("SELECT COUNT(*) FROM admins WHERE role='superadmin'")->fetchColumn();
                if ($countSuper <= 1) {
                    echo json_encode(['success' => false, 'message' => 'Cannot delete the last superadmin.']);
                    exit;
                }
            }

            $db->prepare("DELETE FROM admins WHERE id=?")->execute([$id]);
            echo json_encode(['success' => true, 'message' => 'Admin deleted.']);

        // ── TOGGLE STATUS ──────────────────────────────────
        } elseif ($action === 'toggle_status') {
            if (!$isSuperAdmin) {
                echo json_encode(['success' => false, 'message' => 'Only superadmins can change admin status.']);
                exit;
            }
            if ($id === $myId) {
                echo json_encode(['success' => false, 'message' => 'You cannot disable your own account.']);
                exit;
            }

            $db->prepare("UPDATE admins SET is_active = 1 - is_active WHERE id=?")->execute([$id]);
            $newStatus = (int)$db->prepare("SELECT is_active FROM admins WHERE id=? LIMIT 1")
                           ->execute([$id]) ? $db->query("SELECT is_active FROM admins WHERE id={$id} LIMIT 1")->fetchColumn() : 0;

            // Safer fetch
            $st = $db->prepare("SELECT is_active FROM admins WHERE id=? LIMIT 1");
            $st->execute([$id]);
            $newActive = (int)$st->fetchColumn();

            echo json_encode([
                'success'   => true,
                'is_active' => $newActive,
                'message'   => $newActive ? 'Admin enabled.' : 'Admin disabled.',
            ]);

        } else {
            echo json_encode(['success' => false, 'message' => 'Unknown action: ' . htmlspecialchars($action)]);
        }

    } catch (PDOException $e) {
        error_log('Manage admins AJAX: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
    exit;
}

// ============================================================
// PAGE RENDER
// ============================================================
$pageTitle = 'Manage Admins';
require_once __DIR__ . '/includes/admin_header.php';

try {
    $db     = Database::getInstance()->getConnection();
    $admins = $db->query("
        SELECT id, name, email, role, is_active, created_at
        FROM admins
        ORDER BY role DESC, created_at ASC
    ")->fetchAll();
} catch (PDOException $e) {
    error_log('Manage admins list: ' . $e->getMessage());
    $admins = [];
}
?>

<!-- Toast container -->
<div id="toastWrap" style="position:fixed;top:20px;right:20px;z-index:9999;
     display:flex;flex-direction:column;gap:8px;min-width:280px;pointer-events:none;"></div>

<!-- Page header -->
<div class="adm-section-header">
    <div>
        <div class="adm-section-title">Manage Admins</div>
        <div class="adm-section-sub">
            <?= count($admins) ?> admin account<?= count($admins) !== 1 ? 's' : '' ?>
        </div>
    </div>
    <?php if ($isSuperAdmin): ?>
    <button class="adm-btn adm-btn-primary" onclick="openCreate()">
        <i class="bi bi-shield-plus me-1"></i> Add Admin
    </button>
    <?php endif; ?>
</div>

<!-- Admins table -->
<div class="adm-card">
    <div class="adm-table-wrap">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Role</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th>Actions</th>
                
                </tr>
            </thead>
            <tbody id="adminsBody">
            <?php if (empty($admins)): ?>
                <tr><td colspan="7" style="text-align:center;padding:40px;color:var(--adm-muted);">
                    No admins found.
                </td></tr>
            <?php else: ?>
                <?php foreach ($admins as $a): ?>
                <?= adminRow($a, $myId, $isSuperAdmin) ?>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add / Edit Modal -->
<div class="modal fade" id="adminModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content"
             style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,0.15);">
            <div class="modal-header" style="border-bottom:1px solid #e2e8f0;padding:18px 24px;">
                <h5 class="modal-title" id="modalTitle"
                    style="font-family:'DM Serif Display',serif;font-size:18px;">
                    Add Admin
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" style="padding:24px;">
                <!-- Error -->
                <div id="modalError" class="alert alert-danger" style="display:none;font-size:13px;"></div>

                <input type="hidden" id="modalId">

                <!-- Name -->
                <div style="margin-bottom:14px;">
                    <label class="adm-form-label">
                        Full Name <span style="color:#dc2626;">*</span>
                    </label>
                    <input type="text" id="modalName" class="adm-form-control"
                           placeholder="e.g. Priya Sharma" maxlength="100">
                </div>

                <!-- Email -->
                <div style="margin-bottom:14px;">
                    <label class="adm-form-label">
                        Email Address <span style="color:#dc2626;">*</span>
                    </label>
                    <input type="email" id="modalEmail" class="adm-form-control"
                           placeholder="admin@example.com" maxlength="150">
                </div>

                <!-- Role -->
                <div style="margin-bottom:14px;" id="roleRow">
                    <label class="adm-form-label">Role <span style="color:#dc2626;">*</span></label>
                    <select id="modalRole" class="adm-form-control">
                        <option value="admin">Admin</option>
                        <option value="superadmin">Superadmin</option>
                    </select>
                    <div style="font-size:11px;color:var(--adm-muted);margin-top:4px;">
                        Superadmins can manage other admin accounts.
                    </div>
                </div>

                <!-- Password -->
                <div style="margin-bottom:4px;">
                    <label class="adm-form-label" id="pwLabel">
                        Password <span style="color:#dc2626;">*</span>
                    </label>
                    <div style="position:relative;">
                        <input type="password" id="modalPassword" class="adm-form-control"
                               placeholder="Min 8 chars, 1 uppercase, 1 number"
                               style="padding-right:40px;">
                        <button type="button" onclick="toggleModalPw()"
                                style="position:absolute;right:10px;top:50%;
                                       transform:translateY(-50%);background:none;
                                       border:none;color:#64748b;cursor:pointer;font-size:15px;">
                            <i class="bi bi-eye" id="modalPwEye"></i>
                        </button>
                    </div>
                    <div id="pwHint" style="font-size:11px;color:var(--adm-muted);margin-top:4px;"></div>
                </div>
            </div>
            <div class="modal-footer"
                 style="border-top:1px solid #e2e8f0;padding:14px 24px;gap:8px;">
                <button type="button" class="adm-btn adm-btn-secondary"
                        data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="adm-btn adm-btn-primary"
                        id="modalSaveBtn" onclick="saveAdmin()">
                    <i class="bi bi-check-lg me-1"></i> Save
                </button>
            </div>
        </div>
    </div>
</div>

<!-- Hidden CSRF -->
<input type="hidden" id="csrf" value="<?= csrfToken() ?>">
<input type="hidden" id="isSuperAdmin" value="<?= $isSuperAdmin ? '1' : '0' ?>">
<input type="hidden" id="myAdminId"    value="<?= $myId ?>">

<?php
// ── PHP helper: render one table row ─────────────────────────
function adminRow(array $a, int $myId, bool $isSuperAdmin): string
{
    $id         = (int)$a['id'];
    $name       = htmlspecialchars($a['name'],  ENT_QUOTES, 'UTF-8');
    $email      = htmlspecialchars($a['email'], ENT_QUOTES, 'UTF-8');
    $role       = $a['role'];
    $isActive   = (int)$a['is_active'];
    $created    = date('d M Y', strtotime($a['created_at']));
    $isMe       = ($id === $myId);

    $roleBadge  = $role === 'superadmin'
        ? "<span class='adm-badge adm-badge-purple' id='role-badge-{$id}'>★ Superadmin</span>"
        : "<span class='adm-badge adm-badge-blue'   id='role-badge-{$id}'>Admin</span>";

    $statusBadge = $isActive
        ? "<span class='adm-badge adm-badge-green' id='status-badge-{$id}'>Active</span>"
        : "<span class='adm-badge adm-badge-red'   id='status-badge-{$id}'>Disabled</span>";

    $meBadge = $isMe
        ? "<span class='adm-badge adm-badge-blue' style='font-size:10px;margin-left:4px;'>You</span>"
        : '';

    // Build data attribute safely for edit button
    $dataAttr = htmlspecialchars(json_encode([
        'id'        => $id,
        'name'      => $a['name'],
        'email'     => $a['email'],
        'role'      => $role,
        'is_active' => $isActive,
    ]), ENT_QUOTES, 'UTF-8');

    // Action buttons
    $editBtn = ($isSuperAdmin || $isMe)
        ? "<button class='adm-btn adm-btn-secondary adm-btn-icon'
                   onclick='openEdit(this)' data-admin='{$dataAttr}'
                   title='Edit admin'>
               <i class='bi bi-pencil'></i>
           </button>"
        : '';

    $toggleBtn = ($isSuperAdmin && !$isMe)
        ? "<button class='adm-btn adm-btn-secondary adm-btn-icon'
                   id='toggle-btn-{$id}'
                   onclick='toggleStatus({$id}, this)'
                   title='" . ($isActive ? 'Disable' : 'Enable') . "'>
               <i class='bi " . ($isActive ? 'bi-pause-circle' : 'bi-play-circle') . "'></i>
           </button>"
        : '';

    $deleteBtn = ($isSuperAdmin && !$isMe)
        ? "<button class='adm-btn adm-btn-danger adm-btn-icon'
                   onclick='deleteAdmin({$id}, \"{$name}\")'
                   title='Delete admin'>
               <i class='bi bi-trash3'></i>
           </button>"
        : '';

    return "
    <tr id='admin-row-{$id}'>
        <td style='color:var(--adm-muted);font-size:12px;'>{$id}</td>
        <td>
            <div style='font-weight:600;' id='admin-name-{$id}'>{$name}</div>
            {$meBadge}
        </td>
        <td style='font-size:13px;' id='admin-email-{$id}'>{$email}</td>
        <td>{$roleBadge}</td>
        <td>{$statusBadge}</td>
        <td style='font-size:12px;color:var(--adm-muted);'>{$created}</td>
        <td>
            <div style='display:flex;gap:6px;'>
                {$editBtn}
                {$toggleBtn}
                {$deleteBtn}
            </div>
        </td>
    </tr>";
}
?>

<!-- Bootstrap JS (loaded early for modal) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<script>
'use strict';

const CSRF        = document.getElementById('csrf').value;
const IS_SUPER    = document.getElementById('isSuperAdmin').value === '1';
const MY_ID       = parseInt(document.getElementById('myAdminId').value);
const PAGE_URL    = 'manage-admins.php';
let   modalMode   = 'create'; // 'create' | 'edit'
const bsModal     = new bootstrap.Modal(document.getElementById('adminModal'));

/* ── Toast ──────────────────────────────────────────────────── */
function showToast(msg, ok = true) {
    const wrap = document.getElementById('toastWrap');
    const el   = document.createElement('div');
    el.style.cssText = `
        pointer-events:auto;display:flex;align-items:center;gap:10px;
        background:${ok ? '#1a7a4a' : '#dc2626'};color:#fff;
        padding:11px 16px;border-radius:12px;font-size:13.5px;font-weight:500;
        box-shadow:0 4px 20px rgba(0,0,0,.18);
        opacity:0;transform:translateX(20px);
        transition:opacity .25s,transform .25s;`;
    el.innerHTML = `<i class="bi ${ok ? 'bi-check-circle-fill' : 'bi-exclamation-circle-fill'}"
                      style="font-size:15px;flex-shrink:0;"></i><span>${esc(msg)}</span>`;
    wrap.appendChild(el);
    requestAnimationFrame(() => { el.style.opacity='1'; el.style.transform='translateX(0)'; });
    setTimeout(() => { el.style.opacity='0'; setTimeout(() => el.remove(), 280); }, 3500);
}

/* ── AJAX helper ─────────────────────────────────────────────── */
async function ajax(data) {
    const body = new URLSearchParams();
    body.append('ajax',       '1');
    body.append('csrf_token', CSRF);
    for (const [k, v] of Object.entries(data)) body.append(k, String(v ?? ''));

    const res = await fetch(PAGE_URL, {
        method:  'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body:    body.toString(),
    });

    const txt = await res.text();
    try {
        return JSON.parse(txt);
    } catch(e) {
        console.error('Non-JSON response:', txt);
        return { success: false, message: 'Server error — check PHP error log.' };
    }
}

/* ── Modal helpers ───────────────────────────────────────────── */
function showModalError(msg) {
    const el = document.getElementById('modalError');
    el.textContent   = msg;
    el.style.display = 'block';
}

function clearModalError() {
    document.getElementById('modalError').style.display = 'none';
}

function toggleModalPw() {
    const inp  = document.getElementById('modalPassword');
    const icon = document.getElementById('modalPwEye');
    inp.type   = inp.type === 'password' ? 'text' : 'password';
    icon.className = inp.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
}

/* ── Open CREATE modal ───────────────────────────────────────── */
function openCreate() {
    modalMode = 'create';
    document.getElementById('modalTitle').textContent    = 'Add Admin';
    document.getElementById('modalId').value             = '';
    document.getElementById('modalName').value           = '';
    document.getElementById('modalEmail').value          = '';
    document.getElementById('modalRole').value           = 'admin';
    document.getElementById('modalPassword').value       = '';
    document.getElementById('pwLabel').innerHTML         =
        'Password <span style="color:#dc2626;">*</span>';
    document.getElementById('pwHint').textContent        =
        'Min 8 characters, 1 uppercase letter, 1 number.';
    clearModalError();
    bsModal.show();
    // Focus name field after modal animates in
    document.getElementById('adminModal').addEventListener(
        'shown.bs.modal',
        () => document.getElementById('modalName').focus(),
        { once: true }
    );
}

/* ── Open EDIT modal ─────────────────────────────────────────── */
function openEdit(btn) {
    const admin = JSON.parse(btn.getAttribute('data-admin'));
    modalMode = 'edit';

    document.getElementById('modalTitle').textContent    = 'Edit Admin';
    document.getElementById('modalId').value             = admin.id;
    document.getElementById('modalName').value           = admin.name;
    document.getElementById('modalEmail').value          = admin.email;
    document.getElementById('modalRole').value           = admin.role;
    document.getElementById('modalPassword').value       = '';
    document.getElementById('pwLabel').innerHTML         =
        'New Password <span style="color:var(--adm-muted);font-weight:400;">(leave blank to keep current)</span>';
    document.getElementById('pwHint').textContent        =
        'Only fill this if you want to change the password.';
    clearModalError();
    bsModal.show();
}

/* ── SAVE (create or update) ─────────────────────────────────── */
async function saveAdmin() {
    clearModalError();
    const btn      = document.getElementById('modalSaveBtn');
    btn.disabled   = true;
    btn.innerHTML  = '<i class="bi bi-hourglass-split me-1"></i> Saving…';

    const id       = document.getElementById('modalId').value;
    const name     = document.getElementById('modalName').value.trim();
    const email    = document.getElementById('modalEmail').value.trim();
    const role     = document.getElementById('modalRole').value;
    const password = document.getElementById('modalPassword').value;

    // Basic client-side check
    if (!name)  { showModalError('Please enter a name.');          btn.disabled=false; btn.innerHTML='<i class="bi bi-check-lg me-1"></i> Save'; return; }
    if (!email) { showModalError('Please enter an email address.'); btn.disabled=false; btn.innerHTML='<i class="bi bi-check-lg me-1"></i> Save'; return; }
    if (modalMode === 'create' && !password) {
        showModalError('Please enter a password.');
        btn.disabled=false; btn.innerHTML='<i class="bi bi-check-lg me-1"></i> Save'; return;
    }

    const payload = { action: modalMode === 'create' ? 'create' : 'update',
                      name, email, role, password };
    if (modalMode === 'edit') payload.id = id;

    try {
        const data = await ajax(payload);

        if (data.success) {
            bsModal.hide();
            showToast(data.message);

            if (modalMode === 'create' && data.admin) {
                appendAdminRow(data.admin);
            } else if (modalMode === 'edit') {
                // Update name, email, role in table row
                const nameEl  = document.getElementById('admin-name-'   + id);
                const emailEl = document.getElementById('admin-email-'  + id);
                const roleEl  = document.getElementById('role-badge-'   + id);
                if (nameEl)  nameEl.textContent  = data.name;
                if (emailEl) emailEl.textContent = data.email;
                if (roleEl) {
                    const sup = data.role === 'superadmin';
                    roleEl.textContent = sup ? '★ Superadmin' : 'Admin';
                    roleEl.className   = 'adm-badge ' + (sup ? 'adm-badge-purple' : 'adm-badge-blue');
                }
                // Update data-admin attribute on Edit button so re-opening shows fresh data
                const editBtn = document.querySelector(`#admin-row-${id} [data-admin]`);
                if (editBtn) {
                    const updated = JSON.parse(editBtn.getAttribute('data-admin'));
                    updated.name  = data.name;
                    updated.email = data.email;
                    updated.role  = data.role;
                    editBtn.setAttribute('data-admin', JSON.stringify(updated));
                }
            }
        } else {
            showModalError(data.message);
        }
    } catch(err) {
        showModalError('Network error. Please try again.');
        console.error(err);
    }

    btn.disabled  = false;
    btn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Save';
}

/* ── Append newly created admin row ──────────────────────────── */
function appendAdminRow(a) {
    const tbody = document.getElementById('adminsBody');
    const tr    = document.createElement('tr');
    tr.id = 'admin-row-' + a.id;

    const sup      = a.role === 'superadmin';
    const roleText = sup ? '★ Superadmin' : 'Admin';
    const roleClass= sup ? 'adm-badge-purple' : 'adm-badge-blue';

    const dataAttr = esc(JSON.stringify({
        id: a.id, name: a.name, email: a.email, role: a.role, is_active: 1
    }));

    tr.innerHTML = `
        <td style="color:var(--adm-muted);font-size:12px;">${a.id}</td>
        <td><div style="font-weight:600;" id="admin-name-${a.id}">${esc(a.name)}</div></td>
        <td style="font-size:13px;" id="admin-email-${a.id}">${esc(a.email)}</td>
        <td><span class="adm-badge ${roleClass}" id="role-badge-${a.id}">${roleText}</span></td>
        <td><span class="adm-badge adm-badge-green" id="status-badge-${a.id}">Active</span></td>
        <td style="font-size:12px;color:var(--adm-muted);">${esc(a.created_at)}</td>
        <td>
            <div style="display:flex;gap:6px;">
                <button class="adm-btn adm-btn-secondary adm-btn-icon"
                        onclick="openEdit(this)" data-admin="${dataAttr}"
                        title="Edit"><i class="bi bi-pencil"></i></button>
                <button class="adm-btn adm-btn-secondary adm-btn-icon"
                        id="toggle-btn-${a.id}"
                        onclick="toggleStatus(${a.id}, this)"
                        title="Disable"><i class="bi bi-pause-circle"></i></button>
                <button class="adm-btn adm-btn-danger adm-btn-icon"
                        onclick="deleteAdmin(${a.id}, '${esc(a.name)}')"
                        title="Delete"><i class="bi bi-trash3"></i></button>
            </div>
        </td>`;
    tbody.appendChild(tr);
}

/* ── Toggle admin status ─────────────────────────────────────── */
async function toggleStatus(adminId, btn) {
    btn.disabled = true;
    try {
        const data = await ajax({ action: 'toggle_status', id: adminId });
        if (data.success) {
            const badge = document.getElementById('status-badge-' + adminId);
            const icon  = btn.querySelector('i');
            if (data.is_active) {
                badge.textContent = 'Active';
                badge.className   = 'adm-badge adm-badge-green';
                icon.className    = 'bi bi-pause-circle';
                btn.title         = 'Disable';
            } else {
                badge.textContent = 'Disabled';
                badge.className   = 'adm-badge adm-badge-red';
                icon.className    = 'bi bi-play-circle';
                btn.title         = 'Enable';
            }
            showToast(data.message);
        } else {
            showToast(data.message, false);
        }
    } catch(e) {
        showToast('Network error.', false);
    }
    btn.disabled = false;
}

/* ── Delete admin ────────────────────────────────────────────── */
async function deleteAdmin(adminId, name) {
    if (!confirm(`Delete admin "${name}"?\n\nThis cannot be undone.`)) return;
    try {
        const data = await ajax({ action: 'delete', id: adminId });
        if (data.success) {
            const row = document.getElementById('admin-row-' + adminId);
            if (row) {
                row.style.transition = 'opacity .3s,transform .3s';
                row.style.opacity    = '0';
                row.style.transform  = 'translateX(-12px)';
                setTimeout(() => row.remove(), 320);
            }
            showToast(data.message);
        } else {
            showToast(data.message, false);
        }
    } catch(e) {
        showToast('Network error.', false);
    }
}

/* ── XSS-safe HTML escape ────────────────────────────────────── */
function esc(str) {
    return String(str)
        .replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;')
        .replace(/'/g,'&#39;');
}

/* ── Allow Enter key to submit modal form ────────────────────── */
document.getElementById('adminModal').addEventListener('keydown', e => {
    if (e.key === 'Enter' && !e.shiftKey) {
        const active = document.activeElement;
        // Don't intercept Enter on select dropdowns
        if (active && active.tagName !== 'SELECT') {
            e.preventDefault();
            saveAdmin();
        }
    }
});
</script>

<?php require_once __DIR__ . '/includes/admin_footer.php'; ?>