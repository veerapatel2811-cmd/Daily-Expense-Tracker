<?php
/**
 * ============================================================
 * /user/bill-scanner.php
 * Bill Scanner — upload image, OCR via Tesseract.js, auto-fill expense form
 * ============================================================
 * How it works:
 *  1. User uploads or captures a bill image
 *  2. Tesseract.js runs entirely in the browser (no server needed)
 *  3. JS parses the OCR text for amounts and dates
 *  4. Results are pre-filled into the expense form
 *  5. User confirms and saves (POST to expenses.php)
 * ============================================================
 */

require_once __DIR__ . '/../config/config.php';
requireUserLogin();
$userId = getCurrentUserId();

try {
    $db   = Database::getInstance()->getConnection();
    $cats = $db->prepare("SELECT id, category_name FROM categories WHERE user_id=? ORDER BY category_name");
    $cats->execute([$userId]);
    $categories = $cats->fetchAll();
} catch (PDOException $e) {
    $categories = [];
}

$pageTitle = 'Bill Scanner';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="mb-4">
    <h1 class="et-page-title">Bill Scanner</h1>
    <p class="et-page-subtitle">
        Upload a bill or receipt image — we'll extract the amount and date automatically.
    </p>
</div>

<!-- Toast -->
<div id="toastArea" style="position:fixed;top:80px;right:20px;z-index:1100;
     display:flex;flex-direction:column;gap:8px;min-width:260px;"></div>

<div class="row g-4">

    <!-- ── Left: Upload + Preview ───────────────────────────── -->
    <div class="col-md-5">
        <div class="et-card" style="height:100%;">
            <h2 style="font-family:var(--font-display);font-size:1.1rem;margin-bottom:1rem;">
                Upload Receipt
            </h2>

            <!-- Drop zone -->
            <div id="dropZone"
                 onclick="document.getElementById('billFile').click()"
                 style="border:2px dashed #e5e7eb;border-radius:14px;padding:32px 20px;
                        text-align:center;cursor:pointer;transition:all .2s;background:#f9fafb;"
                 ondragover="event.preventDefault();this.style.borderColor='#1a7a4a';this.style.background='#e8f5ee';"
                 ondragleave="this.style.borderColor='#e5e7eb';this.style.background='#f9fafb';"
                 ondrop="handleDrop(event)">
                <i class="bi bi-cloud-upload"
                   style="font-size:2.5rem;color:#94a3b8;display:block;margin-bottom:12px;"></i>
                <p style="font-weight:600;color:var(--et-text);margin-bottom:4px;">
                    Drop your bill here
                </p>
                <p style="font-size:.825rem;color:var(--et-muted);margin-bottom:12px;">
                    or click to browse
                </p>
                <span style="font-size:.75rem;color:#94a3b8;">
                    JPG, PNG, WEBP — max 5 MB
                </span>
            </div>

            <input type="file" id="billFile" accept="image/*" capture="environment"
                   style="display:none;" onchange="handleFileSelect(this)">

            <!-- Camera button (mobile) -->
            <button onclick="document.getElementById('billFile').click()"
                    class="btn btn-outline-secondary w-100 mt-3"
                    style="border-radius:10px;font-size:.875rem;">
                <i class="bi bi-camera me-1"></i> Take Photo
            </button>

            <!-- Image preview -->
            <div id="previewWrap" style="display:none;margin-top:16px;">
                <img id="billPreview"
                     style="width:100%;border-radius:10px;border:1px solid #e5e7eb;max-height:300px;object-fit:contain;"
                     alt="Bill preview">
                <button onclick="clearBill()"
                        style="margin-top:8px;font-size:.8rem;background:none;border:none;
                               color:#d94f3d;cursor:pointer;">
                    <i class="bi bi-x-circle me-1"></i> Remove image
                </button>
            </div>

            <!-- OCR trigger -->
            <button id="scanBtn"
                    onclick="runOCR()"
                    class="btn-et-primary w-100 mt-3"
                    style="display:none;">
                <i class="bi bi-magic me-1"></i> Scan Bill
            </button>

            <!-- OCR progress -->
            <div id="ocrProgress" style="display:none;margin-top:16px;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;">
                    <div style="width:20px;height:20px;border:3px solid #e5e7eb;
                                border-top-color:#1a7a4a;border-radius:50%;
                                animation:spin .7s linear infinite;flex-shrink:0;"></div>
                    <span id="ocrStatusText" style="font-size:.875rem;color:var(--et-muted);">
                        Initialising OCR engine…
                    </span>
                </div>
                <div style="background:#f1f5f9;border-radius:4px;height:6px;overflow:hidden;">
                    <div id="ocrProgressBar"
                         style="width:0%;height:100%;background:#1a7a4a;
                                border-radius:4px;transition:width .3s;"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Right: OCR Result + Expense Form ─────────────────── -->
    <div class="col-md-7">

        <!-- Raw OCR text (collapsible) -->
        <div class="et-card mb-3" id="ocrResultCard" style="display:none;">
            <div style="display:flex;justify-content:space-between;align-items:center;
                        margin-bottom:10px;">
                <h3 style="font-family:var(--font-display);font-size:1rem;margin:0;">
                    Extracted Text
                </h3>
                <button onclick="toggleOcrText()"
                        style="background:none;border:none;font-size:.8rem;
                               color:var(--et-muted);cursor:pointer;" id="ocrToggleBtn">
                    Show
                </button>
            </div>
            <pre id="ocrRawText"
                 style="display:none;background:#f9fafb;border-radius:8px;
                        padding:12px;font-size:.75rem;max-height:160px;
                        overflow-y:auto;white-space:pre-wrap;color:#374151;
                        border:1px solid #e5e7eb;"></pre>
        </div>

        <!-- Expense form pre-filled from OCR -->
        <div class="et-card" id="expenseFormCard">
            <h2 style="font-family:var(--font-display);font-size:1.1rem;margin-bottom:.75rem;">
                Expense Details
            </h2>
            <p id="ocrHint" style="font-size:.825rem;color:var(--et-muted);margin-bottom:1rem;">
                Scan a bill above, or fill the form manually.
            </p>

            <div id="formError" class="alert alert-danger" style="display:none;font-size:.85rem;"></div>
            <div id="formSuccess" class="alert alert-success" style="display:none;font-size:.85rem;"></div>

            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label">Amount (<?= CURRENCY ?>)
                        <span style="color:#d94f3d">*</span>
                        <span id="amountConfidence" style="font-size:.75rem;color:#1a7a4a;
                                                           display:none;">
                            ✓ OCR detected
                        </span>
                    </label>
                    <input type="number" id="fAmount" class="form-control"
                           placeholder="0.00" min="0.01" step="0.01">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Date
                        <span style="color:#d94f3d">*</span>
                        <span id="dateConfidence" style="font-size:.75rem;color:#1a7a4a;
                                                         display:none;">
                            ✓ OCR detected
                        </span>
                    </label>
                    <input type="date" id="fDate" class="form-control"
                           value="<?= date('Y-m-d') ?>">
                </div>
                <div class="col-md-12">
                    <label class="form-label">Category <span style="color:#d94f3d">*</span></label>
                    <span id="categoryHint" style="font-size:.75rem;color:#1a7a4a;display:none;">
                        ✓ OCR complete - please confirm category
                    </span>
                    <?php if (empty($categories)): ?>
                    <div style="font-size:.85rem;color:#d94f3d;">
                        No categories found.
                        <a href="categories.php">Create categories first →</a>
                    </div>
                    <?php else: ?>
                    <select id="fCatId" class="form-control form-select">
                        <option value="">— Select category —</option>
                        <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>"><?= sanitize($c['category_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php endif; ?>
                </div>
                <div class="col-md-12">
                    <label class="form-label">Description
                        <span style="color:var(--et-muted);font-weight:400;">(optional)</span>
                    </label>
                    <input type="text" id="fDesc" class="form-control"
                           placeholder="e.g. Grocery bill, Restaurant receipt"
                           maxlength="255">
                </div>
            </div>

            <div style="display:flex;gap:10px;margin-top:1.25rem;">
                <button class="btn-et-primary" style="width:auto;padding:.65rem 1.5rem;"
                        id="saveBtn" onclick="saveExpense()"
                        <?= empty($categories) ? 'disabled' : '' ?>>
                    <i class="bi bi-check-lg me-1"></i> Save Expense
                </button>
                <a href="expenses.php"
                   class="btn btn-outline-secondary" style="border-radius:12px;">
                    View All Expenses
                </a>
            </div>
        </div>
    </div>
</div>

<style>
@keyframes spin { to { transform: rotate(360deg); } }
</style>

<!-- Tesseract.js from CDN (runs entirely in the browser) -->
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>
<input type="hidden" id="csrfToken" value="<?= csrfToken() ?>">

<script>
'use strict';
const CSRF = document.getElementById('csrfToken').value;
let currentFile = null;

// ── Toast ─────────────────────────────────────────────────────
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
    setTimeout(()=>{t.style.opacity='0';setTimeout(()=>t.remove(),280);},3500);
}

// ── File handling ─────────────────────────────────────────────
function handleFileSelect(input) {
    if (input.files && input.files[0]) loadFile(input.files[0]);
}

function handleDrop(e) {
    e.preventDefault();
    document.getElementById('dropZone').style.borderColor = '#e5e7eb';
    document.getElementById('dropZone').style.background  = '#f9fafb';
    const file = e.dataTransfer.files[0];
    if (file && file.type.startsWith('image/')) loadFile(file);
    else showToast('Please drop an image file.', 'error');
}

function loadFile(file) {
    if (file.size > 5 * 1024 * 1024) {
        showToast('File too large. Maximum size is 5 MB.', 'error'); return;
    }
    currentFile = file;
    const reader = new FileReader();
    reader.onload = e => {
        document.getElementById('billPreview').src = e.target.result;
        document.getElementById('previewWrap').style.display = 'block';
        document.getElementById('scanBtn').style.display     = 'block';
        document.getElementById('dropZone').style.display    = 'none';
    };
    reader.readAsDataURL(file);
}

function clearBill() {
    currentFile = null;
    document.getElementById('billFile').value   = '';
    document.getElementById('previewWrap').style.display = 'none';
    document.getElementById('scanBtn').style.display     = 'none';
    document.getElementById('dropZone').style.display    = 'block';
    document.getElementById('ocrResultCard').style.display = 'none';
    document.getElementById('ocrProgress').style.display   = 'none';
    document.getElementById('ocrHint').style.display       = '';
    document.getElementById('amountConfidence').style.display = 'none';
    document.getElementById('dateConfidence').style.display   = 'none';
    document.getElementById('categoryHint').style.display     = 'none';
}

function toggleOcrText() {
    const pre = document.getElementById('ocrRawText');
    const btn = document.getElementById('ocrToggleBtn');
    if (pre.style.display === 'none') {
        pre.style.display = 'block'; btn.textContent = 'Hide';
    } else {
        pre.style.display = 'none';  btn.textContent = 'Show';
    }
}

// ── Run Tesseract.js OCR ──────────────────────────────────────
async function runOCR() {
    if (!currentFile) { showToast('Please select an image first.', 'error'); return; }

    document.getElementById('ocrProgress').style.display = 'block';
    document.getElementById('scanBtn').disabled = true;

    const progressBar  = document.getElementById('ocrProgressBar');
    const statusText   = document.getElementById('ocrStatusText');

    try {
        // Tesseract.js v5 API
        const worker = await Tesseract.createWorker('eng', 1, {
            logger: m => {
                if (m.status === 'recognizing text') {
                    const pct = Math.round((m.progress || 0) * 100);
                    progressBar.style.width = pct + '%';
                    statusText.textContent  = `Recognising text… ${pct}%`;
                } else {
                    statusText.textContent = m.status;
                }
            }
        });

        const { data: { text } } = await worker.recognize(currentFile);
        await worker.terminate();

        document.getElementById('ocrProgress').style.display   = 'none';
        document.getElementById('ocrResultCard').style.display = 'block';
        document.getElementById('ocrRawText').textContent       = text;
        document.getElementById('ocrHint').style.display        = 'none';
        document.getElementById('scanBtn').disabled = false;

        // Parse OCR text for amount + date
        parseOcrText(text);

    } catch(err) {
        console.error('OCR error:', err);
        document.getElementById('ocrProgress').style.display = 'none';
        document.getElementById('scanBtn').disabled = false;
        showToast('OCR failed. Try a clearer image.', 'error');
    }
}

// ── Parse extracted OCR text ──────────────────────────────────
function parseOcrText(text) {
    let amountFound = false;
    let dateFound = false;

    // Clean up OCR text first
    const cleanedText = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n');

    // Get all lines for better parsing
    const lines = cleanedText.split('\n').map(l => l.trim()).filter(l => l);

    // ── TOTAL AMOUNT DETECTION ─────────────────────────────────
    let totalAmount = null;
let allAmounts = [];

// Extract all amounts
const matches = [...cleanedText.matchAll(/\d+(?:[\.,]\d{2})/g)];
for (const m of matches) {
    const val = parseFloat(m[0].replace(',', ''));
    if (!isNaN(val) && val > 0) {
        allAmounts.push(val);
    }
}

// Step 1: Try to find TOTAL from bottom
for (let i = lines.length - 1; i >= 0; i--) {
    const line = lines[i];
    if (/(grand\s*total|final\s*amount|amount\s*payable|net\s*payable|balance\s*due)\b/i.test(line)) {
        const m = line.match(/\d+(?:[\.,]\d{2})/);
        if (m) {
            totalAmount = parseFloat(m[0].replace(',', '')).toFixed(2);
            break;
        }
    }
}

// Step 2: fallback → largest value
if (!totalAmount && allAmounts.length) {
    totalAmount = Math.max(...allAmounts).toFixed(2);
}

// Set value
if (totalAmount) {
    document.getElementById('fAmount').value = totalAmount;
}
    // ── DATE DETECTION ─────────────────────────────────────────
    const dateFormats = [
        { rx: /(\d{4})[-\/](\d{2})[-\/](\d{2})/, fmt: m => `${m[1]}-${m[2]}-${m[3]}` },
        { rx: /(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})/, fmt: m => `${m[3]}-${m[2].padStart(2,'0')}-${m[1].padStart(2,'0')}` },
        { rx: /(\d{1,2})[-\/](\d{1,2})[-\/](\d{2})/, fmt: m => {
            const year = parseInt(m[3]) > 50 ? '19' + m[3] : '20' + m[3];
            return `${year}-${m[1].padStart(2,'0')}-${m[2].padStart(2,'0')}`;
        }},
    ];

    for (const fmt of dateFormats) {
        const match = cleanedText.match(fmt.rx);
        if (match) {
            try {
                const formatted = fmt.fmt(match);
                const d = new Date(formatted);
                if (!isNaN(d.getTime())) {
                    document.getElementById('fDate').value = formatted;
                    document.getElementById('dateConfidence').style.display = 'inline';
                    dateFound = true;
                    break;
                }
            } catch (e) {
                console.error('Date parsing error:', e);
            }
        }
    }

    if (!dateFound) {
        console.warn('No valid date found in OCR text.');
    }

    if (!amountFound) {
        console.warn('No valid amount found in OCR text.');
    }

    if (amountFound || dateFound) {
        const detected = [amountFound && 'amount', dateFound && 'date'].filter(Boolean).join(' and ');
        showToast(`OCR detected ${detected}. Please select a category and click Save.`);
        // Show hint that user needs to select category
        document.getElementById('categoryHint').style.display = 'inline';
    } else {
        showToast('Could not detect amount/date. Please fill manually.', 'warning');
    }
}

// ── Save expense via AJAX ─────────────────────────────────────
async function saveExpense() {
    const errEl = document.getElementById('formError');
    const sucEl = document.getElementById('formSuccess');
    
    // Hide any existing messages
    if (errEl) errEl.style.display = 'none';
    if (sucEl) sucEl.style.display = 'none';

    const catId  = parseInt(document.getElementById('fCatId')?.value  || '0');
    const amount = parseFloat(document.getElementById('fAmount').value);
    const date   = document.getElementById('fDate').value;
    const desc   = document.getElementById('fDesc').value.trim();

    // Validation
    if (!catId) {
        if (errEl) { errEl.textContent = 'Please select a category.'; errEl.style.display = 'block'; }
        showToast('Please select a category', 'error');
        return;
    }
    if (!amount || amount <= 0) {
        if (errEl) { errEl.textContent = 'Please enter a valid amount.'; errEl.style.display = 'block'; }
        showToast('Please enter a valid amount', 'error');
        return;
    }
    if (!date) {
        if (errEl) { errEl.textContent = 'Please select a date.'; errEl.style.display = 'block'; }
        showToast('Please select a date', 'error');
        return;
    }

    const saveBtn = document.getElementById('saveBtn');
    saveBtn.disabled = true;
    saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Saving...';

    // Debug logging
    console.log('Saving expense:', { catId, amount, date, desc, csrf: CSRF });

    try {
        const payload = {
            action: 'create',
            category_id: catId,
            amount: amount,
            expense_date: date,
            description: desc,
            csrf_token: CSRF
        };
        console.log('Payload:', JSON.stringify(payload));

        const res  = await fetch('./expenses.php', {
            method:'POST',
            headers:{'Content-Type':'application/json'},
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        console.log('Response:', data);

        if (data.success) {
            if (sucEl) { 
                sucEl.innerHTML = '✓ Expense saved! <a href="expenses.php">View all expenses →</a>'; 
                sucEl.style.display = 'block'; 
            }
            showToast('Expense saved successfully!');
            // Clear form
            document.getElementById('fAmount').value = '';
            document.getElementById('fDesc').value   = '';
            document.getElementById('fDate').value   = new Date().toISOString().slice(0,10);
            document.getElementById('fCatId').value   = '';
            document.getElementById('amountConfidence').style.display = 'none';
            document.getElementById('dateConfidence').style.display   = 'none';
            document.getElementById('categoryHint').style.display     = 'none';
            clearBill();
        } else {
            if (errEl) { errEl.textContent = data.message; errEl.style.display = 'block'; }
            showToast(data.message || 'Error saving expense', 'error');
        }
    } catch(e) {
        console.error('Save expense error:', e);
        if (errEl) { errEl.textContent = 'Network error: ' + e.message + '. Please try again.'; errEl.style.display = 'block'; }
        showToast('Network error: ' + e.message, 'error');
    }
    saveBtn.disabled = false;
    saveBtn.innerHTML = '<i class="bi bi-check-lg me-1"></i> Save Expense';
}

// ── Auto-save when category is selected ───────────────────────
// NOTE: Disabled auto-save as it causes issues with OCR scanning
// User should manually click "Save Expense" after reviewing all fields
/*
document.getElementById('fCatId')?.addEventListener('change', function() {
    const catId = parseInt(this.value);
    const amount = parseFloat(document.getElementById('fAmount').value);
    const date = document.getElementById('fDate').value;
    
    if (catId && amount && amount > 0 && date) {
        // Auto-save the expense
        saveExpense();
    }
});
*/
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>