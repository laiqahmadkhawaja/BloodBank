    </main>
    <footer class="px-4 py-2 border-top bg-white text-muted small d-flex justify-content-between flex-wrap gap-2 bbms-no-print">
        <span><?= e(setting('blood_bank_name', 'Blood Bank Management System')) ?> &bull; License: <?= e(setting('license_no', '')) ?></span>
        <span>Operational Record System &mdash; Clinical decisions remain the responsibility of qualified transfusion staff.</span>
    </footer>
</div><!-- /.bbms-main -->
</div><!-- /.bbms-shell -->
<script src="<?= e(url('assets/vendor/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/qrcode.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/html2canvas.min.js')) ?>?v=<?= @filemtime(__DIR__ . '/../assets/vendor/html2canvas.min.js') ?: '1' ?>"></script>
<script src="<?= e(url('assets/vendor/jspdf.umd.min.js')) ?>?v=<?= @filemtime(__DIR__ . '/../assets/vendor/jspdf.umd.min.js') ?: '1' ?>"></script>
<script src="<?= e(url('assets/js/app.js')) ?>?v=<?= @filemtime(__DIR__ . '/../assets/js/app.js') ?: '1' ?>"></script>
<?php if (!empty($extra_scripts)): ?>
    <?= $extra_scripts ?>
<?php endif; ?>
</body>
</html>
