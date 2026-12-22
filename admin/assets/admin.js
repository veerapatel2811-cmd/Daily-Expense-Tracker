/**
 * ============================================================
 * /admin/assets/admin.js
 * Admin Panel — Global JavaScript
 * Loaded on every admin page via admin_footer.php
 * ============================================================
 */

'use strict';

// ── Sidebar mobile toggle ─────────────────────────────────────
function toggleSidebar() {
    document.getElementById('adminSidebar').classList.toggle('open');
}

// Close sidebar when clicking outside on mobile
document.addEventListener('click', function (e) {
    const sidebar = document.getElementById('adminSidebar');
    const toggle  = document.querySelector('.adm-sidebar-toggle');
    if (!sidebar || !toggle) return;

    if (window.innerWidth <= 768
        && sidebar.classList.contains('open')
        && !sidebar.contains(e.target)
        && !toggle.contains(e.target)) {
        sidebar.classList.remove('open');
    }
});

// ── Auto-dismiss success alerts after 4 seconds ───────────────
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.alert-success, .alert-info').forEach(function (el) {
        setTimeout(function () {
            el.style.transition = 'opacity 0.4s';
            el.style.opacity    = '0';
            setTimeout(() => el.remove(), 450);
        }, 4000);
    });
});

// ── Confirm before any element with data-confirm attr ─────────
// Usage: <button data-confirm="Are you sure?">Delete</button>
document.addEventListener('click', function (e) {
    const el = e.target.closest('[data-confirm]');
    if (el && !confirm(el.dataset.confirm)) {
        e.preventDefault();
        e.stopPropagation();
    }
});

// ── Global AJAX POST helper ───────────────────────────────────
/**
 * @param  {string} url
 * @param  {Object} payload
 * @returns {Promise<Object>}
 */
async function adminPost(url, payload) {
    const res = await fetch(url, {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify(payload),
    });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return res.json();
}

// ── Format currency (Indian locale) ──────────────────────────
function fmtCurrency(amount) {
    return '₹' + Number(amount).toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}