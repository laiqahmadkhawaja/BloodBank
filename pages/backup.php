<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/backup_lib.php';
require_perm('backup.view');

// Handle Restricted Backup Download BEFORE any output
if (isset($_GET['download'])) {
    require_perm('backup.export');
    $bid = (int)$_GET['download'];
    $rec = db_fetch_one("SELECT * FROM backup_history WHERE id = ?", [$bid], 'i');
    if (!$rec || !is_file($rec['file_path'])) {
        set_flash('danger', 'Backup file not found.');
        redirect('pages/backup.php');
    }
    audit_log('BACKUP_DOWNLOADED', 'backup', $bid, $rec['filename']);
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . basename($rec['filename']) . '"');
    header('Content-Length: ' . filesize($rec['file_path']));
    readfile($rec['file_path']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_backup') {
        require_perm('backup.create');
        $notes = trim((string)($_POST['notes'] ?? ''));
        try {
            $res = bbms_create_backup('Manual', $notes);
            set_flash('success', "Backup {$res['filename']} created (" . round($res['file_size'] / 1024, 1) . " KB).");
        } catch (Throwable $e) {
            db_insert("INSERT INTO backup_history (filename, file_path, backup_type, status, notes, created_by) VALUES ('FAILED', '', 'Manual', 'Failed', ?, ?)", [$e->getMessage(), (int)current_user()['id']]);
            set_flash('danger', 'Backup failed: ' . $e->getMessage());
        }
        redirect('pages/backup.php');
    } elseif ($action === 'verify_backup') {
        require_perm('backup.view');
        $bid = (int)($_POST['backup_id'] ?? 0);
        $v = bbms_verify_backup($bid);
        set_flash($v['ok'] ? 'success' : 'danger', $v['ok'] ? 'Backup SHA-256 integrity verified successfully.' : 'Integrity verification FAILED!');
        redirect('pages/backup.php');
    } elseif ($action === 'restore_backup') {
        require_perm('backup.approve');
        if (!is_super_admin()) {
            set_flash('danger', 'Only Super Admin may execute database restore.');
            redirect('pages/backup.php');
        }
        $bid = (int)($_POST['backup_id'] ?? 0);
        $confirmPhrase = trim((string)($_POST['confirm_phrase'] ?? ''));
        if ($confirmPhrase !== 'RESTORE') {
            set_flash('danger', 'Type RESTORE to confirm database restore.');
            redirect('pages/backup.php');
        }
        try {
            bbms_restore_backup($bid);
            set_flash('success', 'Database restored successfully (pre-restore safety backup created).');
        } catch (Throwable $e) {
            set_flash('danger', 'Restore failed: ' . $e->getMessage());
        }
        redirect('pages/backup.php');
    }
}

$backups = db_fetch_all("SELECT bh.*, u.full_name AS creator_name FROM backup_history bh LEFT JOIN users u ON u.id = bh.created_by ORDER BY bh.id DESC LIMIT 40");
$backupDir = bbms_resolve_backup_dir();

$page_title = 'Database Backup & Disaster Recovery';
$page_subtitle = 'Protected SQL snapshots, SHA-256 integrity verification, and Super Admin restore';
$breadcrumbs = [['label' => 'Administration'], ['label' => 'Backup & Recovery']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <div class="col-lg-4">
        <?php if (has_perm('backup.create')): ?>
        <div class="bbms-card p-3 mb-3">
            <h2 class="h6 fw-bold mb-2">Create Database Backup</h2>
            <p class="small text-muted mb-2">Storage Path: <code><?= e($backupDir) ?></code> (protected by .htaccess)</p>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_backup">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Backup Notes</label>
                    <input type="text" name="notes" class="form-control form-control-sm" placeholder="e.g. Pre-release daily backup">
                </div>
                <button type="submit" class="btn btn-blood w-100"><i class="bi bi-database-down me-1"></i>Run Manual Backup Now</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-2">Documented Recovery Procedure</h2>
            <ol class="small text-muted ps-3 mb-0">
                <li>Verify the target snapshot's SHA-256 checksum using the <strong>Verify</strong> button.</li>
                <li>Download an off-site copy to secure external storage regularly.</li>
                <li>Only a <strong>Super Admin</strong> may initiate restore; the system automatically writes a <em>Pre-Restore Safety</em> snapshot first.</li>
                <li>For CLI recovery: <code>mysql -u root blood_bank_db &lt; backup_file.sql</code>.</li>
            </ol>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Backup History &amp; Integrity Status</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Backup File</th><th>Type / Size</th><th>SHA-256 Checksum</th><th>Status</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php if (empty($backups)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No backups created yet.</td></tr>
                    <?php else: foreach ($backups as $bk): ?>
                        <tr>
                            <td>
                                <strong><?= e($bk['filename']) ?></strong>
                                <div class="text-muted"><?= format_datetime($bk['created_at']) ?> &bull; <?= e($bk['creator_name'] ?: 'CLI') ?></div>
                            </td>
                            <td><?= e($bk['backup_type']) ?><div class="text-muted"><?= round($bk['file_size'] / 1024, 1) ?> KB</div></td>
                            <td><code style="font-size:0.7rem;"><?= e(substr((string)$bk['sha256_hash'], 0, 16)) ?>...</code></td>
                            <td><?= status_badge($bk['status'] === 'Verified' ? 'Confirmed' : ($bk['status'] === 'Failed' ? 'Rejected' : 'Completed')) ?> <?= e($bk['status']) ?></td>
                            <td>
                                <div class="d-flex flex-wrap gap-1">
                                    <form method="post" class="d-inline">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="verify_backup"><input type="hidden" name="backup_id" value="<?= (int)$bk['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Verify</button>
                                    </form>
                                    <?php if (has_perm('backup.export') && $bk['status'] !== 'Failed'): ?>
                                    <a href="<?= e(url('pages/backup.php?download=' . $bk['id'])) ?>" class="btn btn-sm btn-outline-success">Download</a>
                                    <?php endif; ?>
                                    <?php if (is_super_admin() && has_perm('backup.approve') && $bk['status'] !== 'Failed'): ?>
                                    <form method="post" class="d-inline-flex gap-1" onsubmit="return confirm('Restore database to <?= e($bk['filename']) ?>?');">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="restore_backup"><input type="hidden" name="backup_id" value="<?= (int)$bk['id'] ?>">
                                        <input type="text" name="confirm_phrase" class="form-control form-control-sm" style="width:85px;" placeholder="RESTORE" required>
                                        <button type="submit" class="btn btn-sm btn-danger">Restore</button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
