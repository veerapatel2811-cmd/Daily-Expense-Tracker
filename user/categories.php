<?php
/**
 * /user/categories.php — Category Management (Full CRUD)
 * Complete rewrite — reliable form-POST AJAX, clean delete
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

// ── AJAX handler — triggered by $_POST['ajax'] = '1' ─────────
if (!empty($_POST['ajax'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-cache');

    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'Security error. Please refresh the page.']);
        exit;
    }

    $action = trim($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);
    $name   = trim($_POST['category_name'] ?? '');

    try {
        $db = Database::getInstance()->getConnection();

        if ($action === 'create') {
            if (strlen($name) < 2) { echo json_encode(['success'=>false,'message'=>'Name must be at least 2 characters.']); exit; }
            if (strlen($name) > 100) { echo json_encode(['success'=>false,'message'=>'Name too long (max 100 chars).']); exit; }
            $dup = $db->prepare("SELECT id FROM categories WHERE user_id=? AND LOWER(category_name)=LOWER(?) LIMIT 1");
            $dup->execute([$userId, $name]);
            if ($dup->fetch()) { echo json_encode(['success'=>false,'message'=>"Category \"{$name}\" already exists."]); exit; }
            $db->prepare("INSERT INTO categories (user_id, category_name) VALUES (?,?)")->execute([$userId, $name]);
            $newId = (int)$db->lastInsertId();
            echo json_encode(['success'=>true,'message'=>'Category created.','id'=>$newId,'name'=>$name,'created'=>date('d M Y')]);

        } elseif ($action === 'update') {
            if ($id <= 0) { echo json_encode(['success'=>false,'message'=>'Invalid category.']); exit; }
            if (strlen($name) < 2) { echo json_encode(['success'=>false,'message'=>'Name must be at least 2 characters.']); exit; }
            $own = $db->prepare("SELECT id FROM categories WHERE id=? AND user_id=? LIMIT 1");
            $own->execute([$id, $userId]);
            if (!$own->fetch()) { echo json_encode(['success'=>false,'message'=>'Category not found.']); exit; }
            $dup = $db->prepare("SELECT id FROM categories WHERE user_id=? AND LOWER(category_name)=LOWER(?) AND id!=? LIMIT 1");
            $dup->execute([$userId, $name, $id]);
            if ($dup->fetch()) { echo json_encode(['success'=>false,'message'=>"Category \"{$name}\" already exists."]); exit; }
            $db->prepare("UPDATE categories SET category_name=? WHERE id=? AND user_id=?")->execute([$name, $id, $userId]);
            echo json_encode(['success'=>true,'message'=>'Category updated.','name'=>$name]);

        } elseif ($action === 'delete') {
            if ($id <= 0) { echo json_encode(['success'=>false,'message'=>'Invalid category.']); exit; }
            $own = $db->prepare("SELECT id FROM categories WHERE id=? AND user_id=? LIMIT 1");
            $own->execute([$id, $userId]);
            if (!$own->fetch()) { echo json_encode(['success'=>false,'message'=>'Category not found.']); exit; }
            $db->prepare("DELETE FROM categories WHERE id=? AND user_id=?")->execute([$id, $userId]);
            echo json_encode(['success'=>true,'message'=>'Category deleted.']);

        } else {
            echo json_encode(['success'=>false,'message'=>'Unknown action.']);
        }

    } catch (PDOException $e) {
        error_log('Categories AJAX: ' . $e->getMessage());
        echo json_encode(['success'=>false,'message'=>'Database error: '.$e->getMessage()]);
    }
    exit;
}

// ── Page data ─────────────────────────────────────────────────
try {
    $db   = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT c.id, c.category_name, c.created_at,
               (SELECT COUNT(*) FROM expenses e WHERE e.category_id=c.id AND e.user_id=c.user_id) AS expense_count,
               (SELECT COUNT(*) FROM budgets  b WHERE b.category_id=c.id AND b.user_id=c.user_id) AS budget_count
        FROM categories c WHERE c.user_id=? ORDER BY c.created_at DESC
    ");
    $stmt->execute([$userId]);
    $categories = $stmt->fetchAll();
} catch (PDOException $e) {
    $categories = [];
}

$pageTitle = 'Categories';
require_once __DIR__ . '/../includes/header.php';

function th(): string { return 'padding:10px 16px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;border-bottom:1px solid #e5e7eb;'; }
function tdStyle(): string { return 'padding:13px 16px;vertical-align:middle;border-bottom:1px solid #f1f5f9;'; }

function buildRow(array $c, int $n): string {
    $id     = (int)$c['id'];
    // Use ENT_QUOTES so both single and double quotes are escaped safely in HTML attributes
    $nm     = htmlspecialchars($c['category_name'], ENT_QUOTES, 'UTF-8');
    $nmJs   = addslashes($c['category_name']); // safe for JS string inside double-quoted onclick
    $dt     = date('d M Y', strtotime($c['created_at']));
    $exp    = (int)($c['expense_count'] ?? 0);
    $bud    = (int)($c['budget_count']  ?? 0);
    $td     = tdStyle();
    $expB = $exp > 0
    ? "<span style='background:#fdecea;color:#d94f3d;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;'>{$exp}</span>"
    : "<span style='color:#94a3b8;font-size:12px;'>0</span>";

$budB = $bud > 0
    ? "<span style='background:#eff6ff;color:#2563eb;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;'>{$bud}</span>"
    : "<span style='color:#94a3b8;font-size:12px;'>0</span>";
    // NOTE: All onclick values use double-quoted attributes so JS integers are safe.
    // The input value uses ENT_QUOTES-escaped $nm so single quotes in names are safe.
    return <<<HTML
<tr id="row{$id}" class="catrow">
    <td style="{$td}color:#94a3b8;font-size:12px;">{$n}</td>
    <td style="{$td}">
        <span id="lbl{$id}" style="font-weight:500;">{$nm}</span>
        <div id="editWrap{$id}" style="display:none;">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                <input type="text" id="editInp{$id}" class="form-control"
                       value="{$nm}" maxlength="100"
                       style="max-width:240px;height:34px;font-size:.875rem;">
                <button onclick="doUpdate({$id})"
                        style="background:#1a7a4a;color:#fff;border:none;border-radius:8px;
                               padding:5px 12px;font-size:12px;font-weight:600;cursor:pointer;">
                    &#10003; Save
                </button>
                <button onclick="cancelEdit({$id})"
                        style="background:none;border:1px solid #e5e7eb;border-radius:8px;
                               padding:5px 10px;font-size:12px;cursor:pointer;color:#64748b;">
                    &#10005; Cancel
                </button>
            </div>
            <div id="editErr{$id}" style="font-size:.775rem;color:#d94f3d;margin-top:4px;display:none;"></div>
        </div>
    </td>
    <td style="{$td}text-align:center;">{$expB}</td>
    <td style="{$td}text-align:center;">{$budB}</td>
    <td style="{$td}font-size:.825rem;color:#64748b;">{$dt}</td>
    <td style="{$td}text-align:right;">
        <div id="acts{$id}" style="display:flex;gap:6px;justify-content:flex-end;">
            <button onclick="startEdit({$id})" title="Edit"
                    style="background:none;border:1px solid #e5e7eb;color:#64748b;
                           border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;">
                <i class="bi bi-pencil"></i>
            </button>
            <button onclick="askDelete({$id}, this)" title="Delete"
                    data-name="{$nm}"
                    style="background:none;border:1px solid #e5e7eb;color:#64748b;
                           border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;">
                <i class="bi bi-trash3"></i>
            </button>
        </div>
    </td>
</tr>
HTML;
}
?>

<div id="toastArea" style="position:fixed;top:80px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:8px;min-width:280px;pointer-events:none;"></div>

<div style="display:flex;align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:24px;">
    <div>
        <h1 class="et-page-title">Categories</h1>
        <p class="et-page-subtitle">Organise your expenses and budgets.</p>
    </div>
    <button onclick="showAddForm()" class="btn-et-primary" style="width:auto;padding:.6rem 1.25rem;">
        <i class="bi bi-plus-lg me-1"></i> Add Category
    </button>
</div>

<!-- Add form -->
<div class="et-card mb-4" id="addCard" style="display:none;">
    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1rem;">
        <h2 style="font-family:var(--font-display);font-size:1.1rem;margin:0;">New Category</h2>
        <button onclick="hideAddForm()" style="background:none;border:none;color:var(--et-muted);font-size:1.25rem;cursor:pointer;">✕</button>
    </div>
    <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
        <div style="flex:1;min-width:200px;">
            <label class="form-label">Category name</label>
            <input type="text" id="addName" class="form-control" placeholder="e.g. Food, Rent, Travel..." maxlength="100" autocomplete="off">
            <div id="addError" style="font-size:.8rem;color:#d94f3d;margin-top:4px;display:none;"></div>
        </div>
        <button onclick="doCreate()" id="addBtn" class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;">
            <i class="bi bi-check-lg me-1"></i> Save
        </button>
    </div>
</div>

<!-- Stats -->
<?php if (!empty($categories)): ?>
<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px;">
    <div class="et-card" style="flex:1;min-width:130px;padding:1rem;text-align:center;">
        <div style="font-size:1.5rem;font-weight:700;color:var(--et-green);" id="totalCount"><?= count($categories) ?></div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;letter-spacing:.05em;margin-top:2px;">Categories</div>
    </div>
    <div class="et-card" style="flex:1;min-width:130px;padding:1rem;text-align:center;">
        <div style="font-size:1.5rem;font-weight:700;color:#d94f3d;"><?= count(array_filter($categories, fn($c)=>$c['expense_count']>0)) ?></div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;letter-spacing:.05em;margin-top:2px;">With Expenses</div>
    </div>
    <div class="et-card" style="flex:1;min-width:130px;padding:1rem;text-align:center;">
        <div style="font-size:1.5rem;font-weight:700;color:#3b82f6;"><?= count(array_filter($categories, fn($c)=>$c['budget_count']>0)) ?></div>
        <div style="font-size:.75rem;color:var(--et-muted);text-transform:uppercase;letter-spacing:.05em;margin-top:2px;">With Budgets</div>
    </div>
</div>
<?php endif; ?>

<!-- Table card -->
<div class="et-card">
    <div style="padding:14px 18px 12px;border-bottom:1px solid var(--et-border);display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
        <span style="font-size:.875rem;font-weight:600;">
            All Categories
            <span id="countBadge" style="font-size:.75rem;font-weight:400;color:var(--et-muted);margin-left:6px;">(<?= count($categories) ?>)</span>
        </span>
        <?php if (!empty($categories)): ?>
        <div style="position:relative;">
            <i class="bi bi-search" style="position:absolute;left:9px;top:50%;transform:translateY(-50%);font-size:13px;color:var(--et-muted);pointer-events:none;"></i>
            <input type="text" id="searchBox" class="form-control" placeholder="Search..." oninput="liveSearch(this.value)"
                   style="padding-left:30px;height:34px;font-size:.825rem;max-width:200px;">
        </div>
        <?php endif; ?>
    </div>

    <?php if (empty($categories)): ?>
    <div style="text-align:center;padding:60px 24px;color:var(--et-muted);">
        <i class="bi bi-tags" style="font-size:3rem;opacity:.2;display:block;margin-bottom:16px;"></i>
        <p style="font-weight:500;color:var(--et-text);margin-bottom:6px;">No categories yet</p>
        <p style="font-size:.85rem;margin-bottom:20px;">Create your first category to start tracking expenses.</p>
        <button onclick="showAddForm()" class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;">
            <i class="bi bi-plus-lg me-1"></i> Add your first category
        </button>
    </div>
    <?php else: ?>
    <div style="overflow-x:auto;">
        <table style="width:100%;border-collapse:collapse;">
            <thead>
                <tr style="background:#f9fafb;">
                    <th style="<?= th() ?>width:48px;">#</th>
                    <th style="<?= th() ?>">Category Name</th>
                    <th style="<?= th() ?>text-align:center;">Expenses</th>
                    <th style="<?= th() ?>text-align:center;">Budgets</th>
                    <th style="<?= th() ?>">Created</th>
                    <th style="<?= th() ?>text-align:right;">Actions</th>
                </tr>
            </thead>
            <tbody id="catBody">
                <?php foreach ($categories as $i => $cat): ?>
                <?= buildRow($cat, $i + 1) ?>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div id="noResults" style="display:none;text-align:center;padding:32px;color:var(--et-muted);font-size:.875rem;">
        No categories match your search.
    </div>
    <?php endif; ?>
</div>

<!-- Delete modal -->
<div class="modal fade" id="delModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 60px rgba(0,0,0,.15);">
            <div class="modal-body" style="padding:28px 24px;text-align:center;">
                <div style="width:56px;height:56px;border-radius:50%;background:#fdecea;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;">
                    <i class="bi bi-trash3" style="font-size:1.5rem;color:#d94f3d;"></i>
                </div>
                <h5 style="font-family:var(--font-display);font-size:1.1rem;margin-bottom:8px;">Delete Category?</h5>
                <p id="delMsg" style="font-size:.85rem;color:var(--et-muted);line-height:1.5;margin-bottom:20px;">This cannot be undone.</p>
                <div style="display:flex;gap:8px;justify-content:center;">
                    <button data-bs-dismiss="modal" class="btn btn-outline-secondary" style="border-radius:10px;font-size:.875rem;">Cancel</button>
                    <button id="delConfirmBtn" style="background:#d94f3d;color:#fff;border:none;border-radius:10px;padding:.5rem 1.25rem;font-size:.875rem;font-weight:600;cursor:pointer;">
                        <i class="bi bi-trash3 me-1"></i> Delete
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<input type="hidden" id="csrf" value="<?= csrfToken() ?>">

<script>
'use strict';
const CSRF     = document.getElementById('csrf').value;
const PAGE_URL = 'categories.php';
// Bootstrap is loaded in footer.php AFTER this script tag.
// We must not call new bootstrap.Modal() here — Bootstrap isn't loaded yet.
// Instead we initialise it lazily inside DOMContentLoaded.
let   delModal   = null;
let   delId      = 0;
let   activeEdit = null;

document.addEventListener('DOMContentLoaded', function() {
    // Bootstrap is now loaded — safe to initialise the modal
    delModal = new bootstrap.Modal(document.getElementById('delModal'));

    // Wire up the Delete confirm button here too
    // (cannot use addEventListener above because delModal wasn't initialised yet)
    document.getElementById('delConfirmBtn').addEventListener('click', async function() {
        if (!delId) return;
        const btn = this;
        btn.disabled    = true;
        btn.textContent = 'Deleting…';
        delModal.hide();
        const d = await ajax({ action:'delete', id:delId });
        if (d.success) {
            const row = document.getElementById('row' + delId);
            if (row) {
                row.style.transition = 'opacity .3s,transform .3s';
                row.style.opacity    = '0';
                row.style.transform  = 'translateX(-12px)';
                setTimeout(() => { row.remove(); reNumber(); updateCount(-1); }, 320);
            }
            toast(d.message);
        } else {
            toast(d.message, false);
        }
        btn.disabled  = false;
        btn.innerHTML = '<i class="bi bi-trash3 me-1"></i> Delete';
        delId = 0;
    });

    // Wire add-name Enter key
    const addNameInput = document.getElementById('addName');
    if (addNameInput) {
        addNameInput.addEventListener('keydown', function(e) {
            if (e.key === 'Enter') { e.preventDefault(); doCreate(); }
        });
    }
});

/* Toast */
function toast(msg, ok=true) {
    const a=document.getElementById('toastArea');
    const el=document.createElement('div');
    el.style.cssText=`pointer-events:auto;display:flex;align-items:center;gap:10px;
        background:${ok?'#1a7a4a':'#d94f3d'};color:#fff;padding:11px 16px;border-radius:12px;
        font-size:13.5px;font-weight:500;box-shadow:0 4px 20px rgba(0,0,0,.18);
        opacity:0;transform:translateX(20px);transition:opacity .25s,transform .25s;`;
    el.innerHTML=`<i class="bi ${ok?'bi-check-circle-fill':'bi-exclamation-circle-fill'}" style="font-size:15px;flex-shrink:0;"></i><span>${msg}</span>`;
    a.appendChild(el);
    requestAnimationFrame(()=>{el.style.opacity='1';el.style.transform='translateX(0)';});
    setTimeout(()=>{el.style.opacity='0';setTimeout(()=>el.remove(),280);},3200);
}

/* AJAX — sends as url-encoded form POST */
async function ajax(data) {
    const body=new URLSearchParams();
    body.append('ajax','1');
    body.append('csrf_token',CSRF);
    for(const [k,v] of Object.entries(data)) body.append(k,String(v));
    const res=await fetch(PAGE_URL,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body.toString()});
    const txt=await res.text();
    try{return JSON.parse(txt);}
    catch(e){console.error('Bad JSON:',txt);return{success:false,message:'Server error — check PHP error log.'};}
}

/* Add form */
function showAddForm(){
    const c=document.getElementById('addCard');
    c.style.display='block';
    c.scrollIntoView({behavior:'smooth',block:'nearest'});
    setTimeout(()=>document.getElementById('addName').focus(),150);
}
function hideAddForm(){
    document.getElementById('addCard').style.display='none';
    document.getElementById('addName').value='';
    document.getElementById('addError').style.display='none';
}
/* addName Enter listener moved to DOMContentLoaded above */

/* CREATE */
async function doCreate(){
    const inp=document.getElementById('addName');
    const err=document.getElementById('addError');
    const btn=document.getElementById('addBtn');
    const nm=inp.value.trim();
    err.style.display='none';
    if(!nm){err.textContent='Please enter a category name.';err.style.display='block';inp.focus();return;}
    btn.disabled=true;btn.textContent='Saving…';
    const d=await ajax({action:'create',category_name:nm});
    if(d.success){hideAddForm();prependRow(d.id,d.name,d.created);updateCount(1);toast(d.message);}
    else{err.textContent=d.message;err.style.display='block';}
    btn.disabled=false;btn.innerHTML='<i class="bi bi-check-lg me-1"></i> Save';
}

function prependRow(id,name,created){
    const tbody=document.getElementById('catBody');
    if(!tbody){location.reload();return;}
    tbody.querySelectorAll('tr.catrow').forEach((r,i)=>{const f=r.querySelector('td:first-child');if(f)f.textContent=i+2;});
    const esc=s=>String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    const td='padding:13px 16px;vertical-align:middle;border-bottom:1px solid #f1f5f9;';
    const tr=document.createElement('tr');
    tr.id='row'+id;tr.className='catrow';
    tr.innerHTML=`
        <td style="${td}color:#94a3b8;font-size:12px;">1</td>
        <td style="${td}">
            <span id="lbl${id}" style="font-weight:500;">${esc(name)}</span>
            <div id="editWrap${id}" style="display:none;">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="text" id="editInp${id}" class="form-control" value="${esc(name)}" maxlength="100"
                           style="max-width:240px;height:34px;font-size:.875rem;"
                           onkeydown="if(event.key==='Enter')doUpdate(${id});if(event.key==='Escape')cancelEdit(${id});">
                    <button onclick="doUpdate(${id})" style="background:#1a7a4a;color:#fff;border:none;border-radius:8px;padding:5px 12px;font-size:12px;font-weight:600;cursor:pointer;">✓ Save</button>
                    <button onclick="cancelEdit(${id})" style="background:none;border:1px solid #e5e7eb;border-radius:8px;padding:5px 10px;font-size:12px;cursor:pointer;color:#64748b;">✕ Cancel</button>
                </div>
                <div id="editErr${id}" style="font-size:.775rem;color:#d94f3d;margin-top:4px;display:none;"></div>
            </div>
        </td>
        <td style="${td}text-align:center;"><span style="color:#94a3b8;font-size:12px;">0</span></td>
        <td style="${td}text-align:center;"><span style="color:#94a3b8;font-size:12px;">0</span></td>
        <td style="${td}font-size:.825rem;color:#64748b;">${esc(created)}</td>
        <td style="${td}text-align:right;">
            <div id="acts${id}" style="display:flex;gap:6px;justify-content:flex-end;">
                <button onclick="startEdit(${id})" title="Edit" style="background:none;border:1px solid #e5e7eb;color:#64748b;border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;"><i class="bi bi-pencil"></i></button>
                <button onclick="askDelete(${id}, this)" title="Delete" data-name="${esc(name)}" style="background:none;border:1px solid #e5e7eb;color:#64748b;border-radius:8px;padding:5px 10px;font-size:13px;cursor:pointer;"><i class="bi bi-trash3"></i></button>
            </div>
        </td>`;
    tbody.prepend(tr);
    tr.style.background='#e8f5ee';
    setTimeout(()=>tr.style.background='',1800);
}

/* EDIT */
function startEdit(id){
    if(activeEdit!==null&&activeEdit!==id)cancelEdit(activeEdit);
    activeEdit=id;
    document.getElementById('lbl'+id).style.display='none';
    document.getElementById('editWrap'+id).style.display='block';
    document.getElementById('acts'+id).style.display='none';
    const inp=document.getElementById('editInp'+id);
    // Remove old listeners then add fresh ones (prevents duplicate firing)
    const newInp = inp.cloneNode(true);
    inp.parentNode.replaceChild(newInp, inp);
    newInp.addEventListener('keydown', e=>{
        if(e.key==='Enter'){ e.preventDefault(); doUpdate(id); }
        if(e.key==='Escape'){ cancelEdit(id); }
    });
    newInp.focus();
    newInp.setSelectionRange(newInp.value.length, newInp.value.length);
}
function cancelEdit(id){
    document.getElementById('lbl'+id).style.display='';
    document.getElementById('editWrap'+id).style.display='none';
    document.getElementById('acts'+id).style.display='';
    const e=document.getElementById('editErr'+id);if(e){e.style.display='none';e.textContent='';}
    activeEdit=null;
}
async function doUpdate(id){
    // cloneNode() in startEdit preserves the element ID, so getElementById still works
    const inp = document.getElementById('editInp'+id);
    const err = document.getElementById('editErr'+id);
    if(!inp){ toast('Input not found. Please refresh.', false); return; }
    const nm  = inp.value.trim();
    err.style.display='none';
    if(!nm){ err.textContent='Name cannot be empty.'; err.style.display='block'; inp.focus(); return; }
    inp.disabled = true;
    const d = await ajax({ action:'update', id, category_name:nm });
    inp.disabled = false;
    if(d.success){
        document.getElementById('lbl'+id).textContent = d.name;
        cancelEdit(id);
        toast(d.message);
    } else {
        err.textContent   = d.message;
        err.style.display = 'block';
    }
}

/* DELETE */
function askDelete(id, btn){
    delId = id;
    const name = btn.getAttribute('data-name') || 'this category';
    document.getElementById('delMsg').innerHTML =
        `Delete "<strong>${name}</strong>"?<br>
         <span style="font-size:.8rem;color:#d94f3d;">
             All linked expenses, budgets and savings will also be removed.
         </span>`;
    if (delModal) {
        delModal.show();
    } else {
        // Fallback: Bootstrap not ready yet (shouldn't happen on click)
        delModal = new bootstrap.Modal(document.getElementById('delModal'));
        delModal.show();
    }
}

/* delConfirmBtn listener moved to DOMContentLoaded above */

/* Search */
function liveSearch(q){
    q=q.toLowerCase().trim();
    let vis=0;
    document.querySelectorAll('#catBody tr.catrow').forEach(row=>{
        const lbl=row.querySelector('[id^="lbl"]');
        const show=!q||(lbl&&lbl.textContent.toLowerCase().includes(q));
        row.style.display=show?'':'none';
        if(show)vis++;
    });
    const nr=document.getElementById('noResults');
    if(nr)nr.style.display=(!vis&&q)?'block':'none';
}

function reNumber(){
    document.querySelectorAll('#catBody tr.catrow').forEach((r,i)=>{
        const f=r.querySelector('td:first-child');if(f)f.textContent=i+1;
    });
}
function updateCount(delta){
    const b=document.getElementById('countBadge');
    const t=document.getElementById('totalCount');
    const cur=parseInt(b?.textContent?.match(/\d+/)?.[0]||'0');
    const next=Math.max(0,cur+delta);
    if(b)b.textContent=`(${next})`;
    if(t)t.textContent=next;
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>