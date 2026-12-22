<?php
/**
 * ============================================================
 * /includes/footer.php
 * Shared footer — closes <main>, loads Bootstrap JS
 * ============================================================
 * Include at the bottom of every page:
 *   require_once __DIR__ . '/../includes/footer.php';
 * ============================================================
 */
$siteName = getSetting('site_name', APP_NAME);
?>
    </div><!-- /.container -->
</main><!-- /.et-main -->

<!-- ── Footer ─────────────────────────────────────────────── -->
<footer class="et-footer">
    <div class="container text-center">
        <small>
            &copy; <?= date('Y') ?>
            <strong><?= sanitize($siteName) ?></strong> —
            Track smart, save more.
        </small>
    </div>
</footer>

<!-- Bootstrap 5.3 JS Bundle (includes Popper) -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>

<!-- Custom JS -->
<script src="<?= APP_URL ?>/assets/js/app.js"></script>

</body>
</html>