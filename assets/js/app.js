/**
 * ============================================================
 * /assets/js/app.js
 * Global JavaScript — Expense Tracker
 * ============================================================
 * Loaded on every page via footer.php
 * ============================================================
 */

'use strict';

// ── Auto-dismiss flash alerts after 5 seconds ─────────────────
document.addEventListener('DOMContentLoaded', function () {
    const alerts = document.querySelectorAll('.alert.alert-success, .alert.alert-info');
    alerts.forEach(function (alert) {
        setTimeout(function () {
            // Use Bootstrap's dismiss if available
            const bsAlert = bootstrap.Alert.getOrCreateInstance(alert);
            if (bsAlert) bsAlert.close();
        }, 5000);
    });
});


// ── Confirm before delete actions ────────────────────────────
// Usage: <a href="delete.php?id=1" class="et-confirm-delete">Delete</a>
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.et-confirm-delete').forEach(function (el) {
        el.addEventListener('click', function (e) {
            if (!confirm('Are you sure you want to delete this? This action cannot be undone.')) {
                e.preventDefault();
            }
        });
    });
});


// ── AJAX helper — simple fetch wrapper ───────────────────────
/**
 * Send a POST request with JSON body and get JSON back.
 *
 * Usage:
 *   const data = await ajaxPost('categories.php', { action: 'delete', id: 5 });
 *   if (data.success) { ... }
 *
 * @param  {string} url
 * @param  {Object} payload
 * @returns {Promise<Object>}
 */
async function ajaxPost(url, payload) {
    const res = await fetch(url, {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify(payload),
    });
    if (!res.ok) throw new Error('Network error: ' + res.status);
    return res.json();
}


// ── Format currency (client-side display) ────────────────────
/**
 * @param {number} amount
 * @param {string} symbol  default '₹'
 * @returns {string}  e.g. "₹1,234.56"
 */
function formatCurrency(amount, symbol = '₹') {
    return symbol + Number(amount).toLocaleString('en-IN', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}


// ── Debounce — prevent firing a function too frequently ───────
/**
 * Usage: const slowSearch = debounce(searchFn, 300);
 *
 * @param  {Function} fn
 * @param  {number}   delay  milliseconds
 * @returns {Function}
 */
function debounce(fn, delay) {
    let timer;
    return function (...args) {
        clearTimeout(timer);
        timer = setTimeout(() => fn.apply(this, args), delay);
    };
}


// ── Table search filter ───────────────────────────────────────
/**
 * Filters table rows in real-time as the user types.
 *
 * Usage in HTML:
 *   <input type="text" oninput="filterTable(this, 'myTableId')">
 *   <table id="myTableId"> ... </table>
 *
 * @param {HTMLInputElement} inputEl
 * @param {string}           tableId
 */
function filterTable(inputEl, tableId) {
    const query = inputEl.value.toLowerCase().trim();
    const rows  = document.querySelectorAll('#' + tableId + ' tbody tr');

    rows.forEach(function (row) {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(query) ? '' : 'none';
    });
}