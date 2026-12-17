<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/updater_lib.php';
require_login();

if (!is_super_admin()) {
    audit_log('ACCESS_DENIED', 'security', null, 'system_update');
    set_flash('danger', 'Only Super Admin can access System Update & Rollback.');
    redirect('pages/dashboard.php');
}

bbms_updater_ensure();
$uid = (int)current_user()['id'];

// Download helper for managed Windows maintenance .bat scripts (Super Admin only)
if (isset($_GET['download_script'])) {
    $scriptMap = [
        'enable_zip' => 'enable_xampp_zip.bat',
        'local_network' => 'setup_local_network.bat',
    ];
    $key = (string)$_GET['download_script'];
    if (isset($scriptMap[$key])) {
        $fileName = $scriptMap[$key];
        $filePath = APP_ROOT . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . $fileName;
        if (is_file($filePath)) {
            audit_log('SCRIPT_DOWNLOADED', 'settings', null, $fileName);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $fileName . '"');
            header('Content-Length: ' . filesize($filePath));
            header('X-Content-Type-Options: nosniff');
            readfile($filePath);
            exit;
        }
    }
    set_flash('danger', 'Requested script file not found.');
    redirect('pages/system_update.php');
}

// Post-update fresh request hook: runs updated PHP code schema/ensure migrations + one-time scripts cleanly
if (isset($_GET['post_sync']) && $_GET['post_sync'] === '1') {
    try {
        $ranHooks = bbms_updater_run_code_schema_sync();
        $onceScripts = bbms_updater_run_one_time_scripts($uid);
        if (isset($_GET['summary'])) {
            $summary = json_decode((string)$_GET['summary'], true);
            if (is_array($summary)) {
                $msg = "System updated successfully via " . strtoupper((string)($summary['mode'] ?? 'update'))
                    . "! Replaced: " . (int)($summary['replaced'] ?? 0)
                    . ", New Added: " . (int)($summary['added'] ?? 0);
                if (!empty($summary['migrations'])) {
                    $msg .= ", SQL Migrations: " . implode(', ', $summary['migrations']);
                }
                if (!empty($onceScripts)) {
                    $msg .= ", One-Time XAMPP Setup Auto-Executed (" . count($onceScripts) . ")";
                }
                $msg .= " | Code Schema Sync: " . count($ranHooks) . " checks passed | Pre-Update Backup: " . (string)($summary['backup_id'] ?? '');
                set_flash('success', $msg);
            }
        }
    } catch (Throwable $e) {
        set_flash('warning', 'Files updated, but post-update schema sync reported: ' . $e->getMessage() . ' — You can use Restore below if needed.');
    }
    redirect('pages/system_update.php');
}

$activeTab = in_array($_POST['update_mode'] ?? ($_GET['mode'] ?? 'zip'), ['zip', 'folder', 'file'], true)
    ? (string)($_POST['update_mode'] ?? ($_GET['mode'] ?? 'zip'))
    : 'zip';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_manual_snapshot') {
        $reason = trim((string)($_POST['snapshot_reason'] ?? '')) ?: 'Manual Full System Snapshot';
        try {
            $meta = bbms_create_system_restore_point($reason, $uid);
            set_flash('success', "Full System Backup ({$meta['id']}) created ({$meta['files_count']} files + Database SQL). Last " . BBMS_SYSTEM_BACKUP_LIMIT . " restore points retained.");
        } catch (Throwable $e) {
            set_flash('danger', 'Backup failed: ' . $e->getMessage());
        }
        redirect('pages/system_update.php');
    } elseif ($action === 'restore_snapshot') {
        $subToken = $_POST['sub_token'] ?? '';
        if (!consume_submission_token('sys_restore', $subToken)) {
            set_flash('warning', 'Duplicate restore request blocked.');
            redirect('pages/system_update.php');
        }
        $snapshotId = trim((string)($_POST['snapshot_id'] ?? ''));
        $phrase = trim((string)($_POST['confirm_phrase'] ?? ''));
        if ($phrase !== 'RESTORE') {
            set_flash('danger', 'Type RESTORE in uppercase to confirm system rollback.');
            redirect('pages/system_update.php');
        }
        try {
            $res = bbms_restore_system_point($snapshotId, $uid);
            set_flash('success', "System restored to {$res['snapshot_id']}! Restored {$res['files_restored']} file(s) & full Database (removed {$res['extra_removed']} newer file(s)).");
        } catch (Throwable $e) {
            set_flash('danger', 'Restore failed: ' . $e->getMessage());
        }
        redirect('pages/system_update.php');
    } elseif ($action === 'apply_update') {
        $subToken = $_POST['sub_token'] ?? '';
        if (!consume_submission_token('sys_update', $subToken)) {
            set_flash('warning', 'Duplicate update submission blocked.');
            redirect('pages/system_update.php?mode=' . urlencode($activeTab));
        }

        $stageDir = bbms_updater_storage_dir() . DIRECTORY_SEPARATOR . 'staging' . DIRECTORY_SEPARATOR . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        @mkdir($stageDir, 0750, true);

        try {
            $stagedMap = [];
            $sourceName = '';

            if ($activeTab === 'zip') {
                $f = $_FILES['update_zip'] ?? null;
                if (!$f || (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new RuntimeException('Please choose a valid .zip update package (code error: ' . (int)($f['error'] ?? -1) . ').');
                }
                if (strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION)) !== 'zip') {
                    throw new RuntimeException('Only .zip files are allowed in ZIP Package mode.');
                }
                $sourceName = basename((string)$f['name']);
                $zipTmp = $stageDir . DIRECTORY_SEPARATOR . 'upload.zip';
                if (!@move_uploaded_file($f['tmp_name'], $zipTmp) && !@copy($f['tmp_name'], $zipTmp)) {
                    throw new RuntimeException('Unable to read uploaded ZIP package.');
                }
                $stagedMap = bbms_updater_stage_zip_archive($zipTmp, $stageDir);
            } elseif ($activeTab === 'folder') {
                // Preferred path: browser bundled selected folder into folder_zip to bypass max_file_uploads=20
                if (!empty($_FILES['folder_zip']['tmp_name']) && (int)($_FILES['folder_zip']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
                    $sourceName = trim((string)($_POST['folder_label'] ?? 'Uploaded Folder')) . '.zip';
                    $zipTmp = $stageDir . DIRECTORY_SEPARATOR . 'folder_bundle.zip';
                    if (!@move_uploaded_file($_FILES['folder_zip']['tmp_name'], $zipTmp) && !@copy($_FILES['folder_zip']['tmp_name'], $zipTmp)) {
                        throw new RuntimeException('Unable to read bundled folder upload.');
                    }
                    $stagedMap = bbms_updater_stage_zip_archive($zipTmp, $stageDir);
                } elseif (!empty($_FILES['folder_files']['name'][0])) {
                    $relPaths = $_POST['folder_rel_paths'] ?? [];
                    $sourceName = trim((string)($_POST['folder_label'] ?? 'Uploaded Folder'));
                    $stagedMap = bbms_updater_stage_folder_files($_FILES['folder_files'], is_array($relPaths) ? $relPaths : [], $stageDir);
                } else {
                    throw new RuntimeException('Please choose a folder containing update files.');
                }
            } else {
                // Single / Multiple File Replace Only
                $f = $_FILES['single_files'] ?? [];
                $names = array_values(array_filter(is_array($f['name'] ?? null) ? $f['name'] : [], fn($n) => trim((string)$n) !== ''));
                $sourceName = implode(', ', array_slice($names, 0, 5)) . (count($names) > 5 ? ' +' . (count($names) - 5) . ' more' : '');
                $stagedMap = bbms_updater_stage_single_files($f, $stageDir);
            }

            $res = bbms_execute_system_update($activeTab, $sourceName, $stagedMap, $uid);
            bbms_updater_remove_dir($stageDir);

            $summaryPayload = json_encode([
                'mode' => $activeTab,
                'replaced' => count($res['replaced']),
                'added' => count($res['added']),
                'migrations' => $res['migrations'],
                'backup_id' => $res['backup_id'],
            ]);
            redirect('pages/system_update.php?post_sync=1&summary=' . urlencode((string)$summaryPayload));
        } catch (Throwable $e) {
            bbms_updater_remove_dir($stageDir);
            set_flash('danger', $e->getMessage());
            redirect('pages/system_update.php?mode=' . urlencode($activeTab));
        }
    }
}

$restorePoints = bbms_list_system_restore_points();
$zipStatus = bbms_get_xampp_zip_status();
$lanInfo = bbms_get_lan_access_info();
$updateLogs = db_fetch_all(
    "SELECT sul.*, u.full_name AS actor_name
     FROM system_update_logs sul
     LEFT JOIN users u ON u.id = sul.created_by
     ORDER BY sul.id DESC LIMIT 20"
);
$pendingMigFiles = [];
$migDir = APP_ROOT . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
if (is_dir($migDir)) {
    $doneMigs = array_fill_keys(array_column(db_fetch_all("SELECT migration_name FROM schema_migrations"), 'migration_name'), true);
    foreach ((glob($migDir . DIRECTORY_SEPARATOR . '*.sql') ?: []) as $sf) {
        $rel = 'database/migrations/' . basename($sf);
        if (!isset($doneMigs[$rel])) {
            $pendingMigFiles[] = $rel;
        }
    }
}

$page_title = 'System Update & Rollback Center';
$page_subtitle = 'سسٹم اپڈیٹ اور رول بیک — Update via ZIP, Folder, or Single File with auto pre-update Full Backup (Last 3 kept) & DB Migrations';
$breadcrumbs = [['label' => 'Administration'], ['label' => 'System Update']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="alert alert-info small d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <i class="bi bi-shield-check me-1 text-primary"></i>
        <strong>Safety Policy:</strong> Every update automatically captures a full snapshot (<strong>All Code Files + Full Database SQL</strong>) before changing anything, runs any DB migrations, and auto-deletes older system backups keeping only the <strong>last <?= BBMS_SYSTEM_BACKUP_LIMIT ?> backups</strong>.
        <?php if (!empty($pendingMigFiles)): ?>
        <span class="badge bg-warning text-dark ms-1"><?= count($pendingMigFiles) ?> Pending SQL Migration(s)</span>
        <?php endif; ?>
    </div>
    <span class="badge bg-dark">Max Upload: <?= e(ini_get('upload_max_filesize')) ?></span>
</div>

<div class="row g-3">
    <!-- LEFT: UPDATE PACKAGE / FOLDER / FILE -->
    <div class="col-lg-6">
        <div class="bbms-card p-3 mb-3">
            <h2 class="h6 fw-bold mb-3"><i class="bi bi-cloud-arrow-up-fill text-danger me-1"></i>Apply System Update</h2>

            <ul class="nav nav-pills nav-fill mb-3 gap-1" id="updModeTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $activeTab === 'zip' ? 'active' : '' ?> py-2 small fw-semibold" data-bs-toggle="pill" data-bs-target="#paneZip" type="button">
                        <i class="bi bi-file-earmark-zip me-1"></i>ZIP Package
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $activeTab === 'folder' ? 'active' : '' ?> py-2 small fw-semibold" data-bs-toggle="pill" data-bs-target="#paneFolder" type="button">
                        <i class="bi bi-folder2-open me-1"></i>Folder Upload
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link <?= $activeTab === 'file' ? 'active' : '' ?> py-2 small fw-semibold" data-bs-toggle="pill" data-bs-target="#paneFile" type="button">
                        <i class="bi bi-file-earmark-code me-1"></i>Single File Replace
                    </button>
                </li>
            </ul>

            <div class="tab-content">
                <!-- TAB 1: ZIP -->
                <div class="tab-pane fade <?= $activeTab === 'zip' ? 'show active' : '' ?>" id="paneZip">
                    <form method="post" enctype="multipart/form-data">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="apply_update">
                        <input type="hidden" name="update_mode" value="zip">
                        <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('sys_update')) ?>">
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Select Update ZIP File (`.zip`) *</label>
                            <input type="file" name="update_zip" accept=".zip,application/zip" class="form-control form-control-sm" required>
                            <div class="form-text">Supports full updates or patches (existing files replaced + new files added + SQL/schema migrations executed automatically). Protected files like <code>config/config.local.php</code> &amp; <code>storage/</code> are never overwritten.</div>
                        </div>
                        <button type="submit" class="btn btn-blood w-100 fw-semibold">
                            <i class="bi bi-shield-lock me-1"></i>Backup System &amp; Install ZIP Update
                        </button>
                    </form>
                </div>

                <!-- TAB 2: FOLDER -->
                <div class="tab-pane fade <?= $activeTab === 'folder' ? 'show active' : '' ?>" id="paneFolder">
                    <form method="post" enctype="multipart/form-data" id="folderUpdateForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="apply_update">
                        <input type="hidden" name="update_mode" value="folder">
                        <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('sys_update')) ?>">
                        <input type="hidden" name="folder_label" id="folderLabelIn" value="Folder">
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Select Update Folder *</label>
                            <input type="file" id="folderPickerInput" name="folder_files[]" webkitdirectory directory multiple class="form-control form-control-sm">
                            <div class="form-text" id="folderPickerStatus">Choose the update folder (full app folder or patch folder). Browser automatically packages all eligible files cleanly into one bundle.</div>
                        </div>
                        <button type="submit" id="btnApplyFolderUpdate" class="btn btn-primary w-100 fw-semibold">
                            <i class="bi bi-folder-check me-1"></i>Backup System &amp; Install Folder Update
                        </button>
                    </form>
                </div>

                <!-- TAB 3: SINGLE FILE -->
                <div class="tab-pane fade <?= $activeTab === 'file' ? 'show active' : '' ?>" id="paneFile">
                    <form method="post" enctype="multipart/form-data">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="apply_update">
                        <input type="hidden" name="update_mode" value="file">
                        <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('sys_update')) ?>">
                        <div class="alert alert-warning py-2 px-3 small mb-2">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            <strong>Existing Files Only:</strong> System automatically locates matching filename(s) in the project and replaces them. Uploading any <strong>new file</strong> that does not already exist will be blocked with an error (use ZIP / Folder or contact Administrator for new files).
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-semibold">Select File(s) to Replace *</label>
                            <input type="file" name="single_files[]" multiple class="form-control form-control-sm" required>
                        </div>
                        <button type="submit" class="btn btn-dark w-100 fw-semibold">
                            <i class="bi bi-arrow-repeat me-1"></i>Backup System &amp; Replace Matching File(s)
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Update History Log -->
        <div class="bbms-card">
            <div class="bbms-card-header"><span><i class="bi bi-clock-history text-primary me-1"></i>Recent Update &amp; Rollback Log</span></div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr><th>Date / Staff</th><th>Mode</th><th>Source / Summary</th><th>Backup Ref</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                    <?php if (empty($updateLogs)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-3">No updates applied yet.</td></tr>
                    <?php else: foreach ($updateLogs as $ul): ?>
                        <tr>
                            <td>
                                <div><?= e(format_datetime($ul['created_at'])) ?></div>
                                <div class="text-muted" style="font-size:0.72rem;"><?= e($ul['actor_name'] ?: 'Super Admin') ?></div>
                            </td>
                            <td><span class="badge bg-light text-dark border text-uppercase"><?= e($ul['update_mode']) ?></span></td>
                            <td>
                                <div class="fw-semibold text-truncate" style="max-width:210px;" title="<?= e($ul['source_name']) ?>"><?= e($ul['source_name']) ?></div>
                                <div class="text-muted" style="font-size:0.72rem;"><?= e($ul['notes']) ?></div>
                            </td>
                            <td><code style="font-size:0.7rem;"><?= e($ul['backup_id'] ?: '—') ?></code></td>
                            <td>
                                <span class="badge <?= $ul['status'] === 'Success' ? 'bg-success' : ($ul['status'] === 'Rolled Back' ? 'bg-warning text-dark' : 'bg-danger') ?>">
                                    <?= e($ul['status']) ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- RIGHT: LAST 3 SYSTEM RESTORE POINTS (CODE + DB ROLLBACK) -->
    <div class="col-lg-6">
        <div class="bbms-card p-3 mb-3">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-arrow-counterclockwise text-success me-1"></i>System Restore Points (Last <?= BBMS_SYSTEM_BACKUP_LIMIT ?> Only)</h2>
                <span class="badge bg-success-subtle text-success border border-success-subtle"><?= count($restorePoints) ?> / <?= BBMS_SYSTEM_BACKUP_LIMIT ?> Stored</span>
            </div>
            <p class="small text-muted mb-2">Each restore point contains both <strong>Code Files (.zip)</strong> and <strong>Database Snapshot (.sql)</strong>. Older backups past the last 3 are automatically deleted.</p>
            <form method="post" class="d-flex gap-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_manual_snapshot">
                <input type="text" name="snapshot_reason" class="form-control form-control-sm" placeholder="Optional snapshot note (e.g. Before patch)">
                <button type="submit" class="btn btn-sm btn-outline-success text-nowrap fw-semibold">
                    <i class="bi bi-plus-circle me-1"></i>Create Backup Now
                </button>
            </form>
        </div>

        <div class="bbms-card">
            <div class="bbms-card-header"><span>Available Rollback Snapshots (Files + Database)</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr><th>Snapshot / Reason</th><th>Files + DB</th><th>Restore System</th></tr>
                    </thead>
                    <tbody>
                    <?php if (empty($restorePoints)): ?>
                        <tr><td colspan="3" class="text-center text-muted py-4">No system restore points yet. One is created automatically before your first update.</td></tr>
                    <?php else: foreach ($restorePoints as $rp):
                        $ready = !empty($rp['files_exists']) && !empty($rp['db_exists']);
                    ?>
                        <tr>
                            <td>
                                <code class="fw-bold"><?= e($rp['id']) ?></code>
                                <div class="text-dark fw-semibold"><?= e($rp['reason'] ?? '') ?></div>
                                <div class="text-muted" style="font-size:0.72rem;"><?= e(format_datetime($rp['created_at'])) ?> &bull; <?= e($rp['created_by_name'] ?? 'System') ?></div>
                            </td>
                            <td>
                                <div><span class="badge bg-light text-dark border"><?= (int)($rp['files_count'] ?? 0) ?> files</span> <?= round(((int)($rp['files_size'] ?? 0)) / 1024, 1) ?> KB</div>
                                <div class="text-muted" style="font-size:0.72rem;">DB SQL: <?= round(((int)($rp['db_size'] ?? 0)) / 1024, 1) ?> KB</div>
                            </td>
                            <td>
                                <?php if ($ready): ?>
                                <form method="post" class="d-flex gap-1 align-items-center" onsubmit="return confirm('Restore BOTH Code Files and Database back to <?= e($rp['id']) ?>? Current unsaved changes after this snapshot will be reverted.');">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="restore_snapshot">
                                    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('sys_restore')) ?>">
                                    <input type="hidden" name="snapshot_id" value="<?= e($rp['id']) ?>">
                                    <input type="text" name="confirm_phrase" class="form-control form-control-sm" style="width:78px;" placeholder="RESTORE" required>
                                    <button type="submit" class="btn btn-sm btn-danger fw-semibold text-nowrap">Restore</button>
                                </form>
                                <?php else: ?>
                                    <span class="badge bg-secondary">Incomplete</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- XAMPP ZIP ENABLER & LOCAL NETWORK (LAN) ACCESS -->
<div class="row g-3 mt-1">
    <div class="col-lg-6">
        <div class="bbms-card p-3 h-100">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-file-earmark-zip-fill text-primary me-1"></i>XAMPP ZIP Upload Enabler</h2>
                <span class="badge <?= $zipStatus['ready'] ? 'bg-success' : 'bg-warning text-dark' ?>">
                    <?= $zipStatus['ready'] ? 'Ready for Large ZIP Updates' : 'Needs Configuration' ?>
                </span>
            </div>
            <p class="small text-muted mb-2">
                Enables PHP <code>ZipArchive</code> and raises XAMPP upload limits (<code>128M</code> / <code>500 files</code>).
                <code>scripts/enable_xampp_zip.bat</code> runs <strong>automatically once</strong> when installing the next update, and skips all future updates.
            </p>
            <div class="row g-2 small mb-3">
                <div class="col-6">
                    <div class="p-2 rounded border bg-light">
                        <div class="text-muted">ZIP Extension</div>
                        <div class="fw-bold <?= $zipStatus['zip_enabled'] ? 'text-success' : 'text-danger' ?>">
                            <?= $zipStatus['zip_enabled'] ? 'Enabled (ZipArchive)' : 'Disabled' ?>
                        </div>
                    </div>
                </div>
                <div class="col-6">
                    <div class="p-2 rounded border bg-light">
                        <div class="text-muted">Max Upload / Post</div>
                        <div class="fw-bold"><?= e($zipStatus['upload_max_filesize']) ?> / <?= e($zipStatus['post_max_size']) ?></div>
                    </div>
                </div>
                <div class="col-6">
                    <div class="p-2 rounded border bg-light">
                        <div class="text-muted">Max Files / Request</div>
                        <div class="fw-bold"><?= (int)$zipStatus['max_file_uploads'] ?> files</div>
                    </div>
                </div>
                <div class="col-6">
                    <div class="p-2 rounded border bg-light">
                        <div class="text-muted">One-Time Auto-Run</div>
                        <div class="fw-bold <?= $zipStatus['once_autorun_done'] ? 'text-success' : 'text-primary' ?>">
                            <?= $zipStatus['once_autorun_done'] ? 'Completed (1x Done)' : 'Queued for Next Update' ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <span class="text-muted" style="font-size:0.74rem;"><code>scripts/enable_xampp_zip.bat</code></span>
                <a href="<?= e(url('pages/system_update.php?download_script=enable_zip')) ?>" class="btn btn-sm btn-outline-primary fw-semibold">
                    <i class="bi bi-download me-1"></i>Download enable_xampp_zip.bat
                </a>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="bbms-card p-3 h-100">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-router-fill text-success me-1"></i>Local Network (LAN / Office Wi-Fi) Access</h2>
                <span class="badge <?= ($lanInfo['firewall_rule_active'] && !$lanInfo['apache_loopback_only']) ? 'bg-success' : 'bg-secondary' ?>">
                    <?= $lanInfo['firewall_rule_active'] ? 'LAN Firewall Active (Port ' . (int)$lanInfo['port'] . ')' : 'Port ' . (int)$lanInfo['port'] . ' (Run Script as Admin)' ?>
                </span>
            </div>
            <p class="small text-muted mb-2">
                Open Blood Bank on any PC, laptop, or tablet on the same office Wi-Fi/LAN without installing XAMPP on client PCs.
                Run <code>scripts/setup_local_network.bat</code> once as Administrator on this host PC.
            </p>
            <div class="d-flex gap-3 align-items-start flex-wrap flex-sm-nowrap mb-2">
                <div class="flex-grow-1 min-w-0">
                    <div class="small fw-semibold mb-1">Shareable Office Network URLs:</div>
                    <?php if (empty($lanInfo['urls'])): ?>
                        <div class="small text-muted mb-1">No active LAN IPv4 detected (use PC Name URL below).</div>
                    <?php else: foreach ($lanInfo['urls'] as $u): ?>
                        <div class="input-group input-group-sm mb-1">
                            <input type="text" class="form-control font-monospace bg-light" value="<?= e($u) ?>" readonly>
                            <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard && navigator.clipboard.writeText(this.previousElementSibling.value); this.textContent='Copied!'; setTimeout(()=>this.textContent='Copy',1200);">Copy</button>
                        </div>
                    <?php endforeach; endif; ?>
                    <div class="input-group input-group-sm mb-1">
                        <input type="text" class="form-control font-monospace bg-light" value="<?= e($lanInfo['hostname_url']) ?>" readonly title="Computer Hostname URL">
                        <button type="button" class="btn btn-outline-secondary" onclick="navigator.clipboard && navigator.clipboard.writeText(this.previousElementSibling.value); this.textContent='Copied!'; setTimeout(()=>this.textContent='Copy',1200);">Copy</button>
                    </div>
                    <div class="text-muted" style="font-size:0.72rem;">
                        Tip: Reserve a static LAN IP for <strong><?= e($lanInfo['hostname']) ?></strong> in your Wi-Fi router DHCP settings.
                    </div>
                </div>
                <div class="text-center border rounded p-2 bg-white flex-shrink-0">
                    <div data-qrcode="<?= e($lanInfo['primary_url']) ?>" data-qr-cell="3"></div>
                    <div class="text-muted mt-1" style="font-size:0.68rem;">Scan on Wi-Fi</div>
                </div>
            </div>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2">
                <span class="text-muted" style="font-size:0.74rem;"><code>scripts/setup_local_network.bat</code></span>
                <a href="<?= e(url('pages/system_update.php?download_script=local_network')) ?>" class="btn btn-sm btn-outline-success fw-semibold">
                    <i class="bi bi-download me-1"></i>Download setup_local_network.bat
                </a>
            </div>
        </div>
    </div>
</div>

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const picker = document.getElementById("folderPickerInput");
    const form = document.getElementById("folderUpdateForm");
    const statusEl = document.getElementById("folderPickerStatus");
    const labelIn = document.getElementById("folderLabelIn");
    const submitBtn = document.getElementById("btnApplyFolderUpdate");
    if (!picker || !form) return;

    function isExcludedClientRel(rel) {
        const p = rel.replace(/\\\\/g, "/").replace(/^\\/+/, "");
        const lower = p.toLowerCase();
        if (!lower) return true;
        if (lower.startsWith(".git/") || lower.includes("/.git/")) return true;
        if (lower.startsWith("storage/") || lower.includes("/storage/")) return true;
        if (lower.startsWith("tests/") || lower.includes("/tests/")) return true;
        if (lower.startsWith("node_modules/") || lower.includes("/node_modules/")) return true;
        if (lower.includes("/assets/uploads/") || lower.startsWith("assets/uploads/")) return true;
        if (lower.endsWith("/config/config.local.php") || lower === "config/config.local.php") return true;
        if (lower.endsWith("/.ds_store") || lower.endsWith("/thumbs.db")) return true;
        return false;
    }

    function getEligibleFiles() {
        return Array.from(picker.files || []).filter(function(f){
            const rel = f.webkitRelativePath || f.name;
            return !isExcludedClientRel(rel);
        });
    }

    picker.addEventListener("change", function(){
        const all = Array.from(picker.files || []);
        const eligible = getEligibleFiles();
        if (all.length > 0) {
            const firstRel = (all[0].webkitRelativePath || all[0].name).replace(/\\\\/g, "/");
            if (labelIn) labelIn.value = firstRel.split("/")[0] || "Folder";
        }
        if (statusEl) {
            statusEl.innerHTML = eligible.length > 0
                ? "<strong class=\\"text-primary\\">" + eligible.length + " updatable file(s)</strong> ready (" + all.length + " total scanned, protected folders skipped)."
                : "<span class=\\"text-danger\\">No eligible files found in selected folder.</span>";
        }
    });

    // Minimal pure-JS uncompressed STORE ZIP builder so large folders upload in 1 request bypassing max_file_uploads=20
    const crcTable = (function(){
        const t = new Uint32Array(256);
        for (let n = 0; n < 256; n++) {
            let c = n;
            for (let k = 0; k < 8; k++) c = (c & 1) ? (0xedb88320 ^ (c >>> 1)) : (c >>> 1);
            t[n] = c >>> 0;
        }
        return t;
    })();
    function crc32(bytes) {
        let c = 0xffffffff;
        for (let i = 0; i < bytes.length; i++) c = crcTable[(c ^ bytes[i]) & 0xff] ^ (c >>> 8);
        return (c ^ 0xffffffff) >>> 0;
    }
    async function buildStoreZipBlob(files) {
        const enc = new TextEncoder();
        const localChunks = [];
        const centralChunks = [];
        let offset = 0;
        for (const f of files) {
            const rel = (f.webkitRelativePath || f.name).replace(/\\\\/g, "/");
            const nameBytes = enc.encode(rel);
            const data = new Uint8Array(await f.arrayBuffer());
            const crc = crc32(data);
            const lfh = new DataView(new ArrayBuffer(30));
            lfh.setUint32(0, 0x04034b50, true);
            lfh.setUint16(4, 20, true);
            lfh.setUint16(6, 0x0800, true);
            lfh.setUint16(8, 0, true);
            lfh.setUint32(14, crc, true);
            lfh.setUint32(18, data.length, true);
            lfh.setUint32(22, data.length, true);
            lfh.setUint16(26, nameBytes.length, true);
            localChunks.push(new Uint8Array(lfh.buffer), nameBytes, data);

            const cdh = new DataView(new ArrayBuffer(46));
            cdh.setUint32(0, 0x02014b50, true);
            cdh.setUint16(4, 20, true);
            cdh.setUint16(6, 20, true);
            cdh.setUint16(8, 0x0800, true);
            cdh.setUint32(16, crc, true);
            cdh.setUint32(20, data.length, true);
            cdh.setUint32(24, data.length, true);
            cdh.setUint16(28, nameBytes.length, true);
            cdh.setUint32(42, offset, true);
            centralChunks.push(new Uint8Array(cdh.buffer), nameBytes);

            offset += 30 + nameBytes.length + data.length;
        }
        let cdSize = 0;
        centralChunks.forEach(c => { cdSize += c.length; });
        const eocd = new DataView(new ArrayBuffer(22));
        eocd.setUint32(0, 0x06054b50, true);
        eocd.setUint16(8, files.length, true);
        eocd.setUint16(10, files.length, true);
        eocd.setUint32(12, cdSize, true);
        eocd.setUint32(16, offset, true);
        return new Blob([...localChunks, ...centralChunks, new Uint8Array(eocd.buffer)], { type: "application/zip" });
    }

    form.addEventListener("submit", async function(e){
        e.preventDefault();
        const eligible = getEligibleFiles();
        if (!eligible.length) {
            alert("Please choose a folder with eligible update files first.");
            return;
        }
        const origHtml = submitBtn.innerHTML;
        submitBtn.disabled = true;
        submitBtn.innerHTML = "<span class=\\"spinner-border spinner-border-sm me-1\\"></span>Packaging & Updating...";
        try {
            const zipBlob = await buildStoreZipBlob(eligible);
            const fd = new FormData();
            ["csrf_token", "action", "update_mode", "sub_token", "folder_label"].forEach(function(n){
                const inp = form.querySelector("input[name=\\"" + n + "\\"]");
                if (inp) fd.append(n, inp.value);
            });
            fd.append("folder_zip", zipBlob, (labelIn ? labelIn.value : "folder") + ".zip");
            const resp = await fetch(window.location.href, { method: "POST", body: fd });
            if (resp.redirected) {
                window.location.href = resp.url;
            } else {
                const html = await resp.text();
                document.open();
                document.write(html);
                document.close();
            }
        } catch (err) {
            alert("Folder upload failed: " + (err.message || err));
            submitBtn.disabled = false;
            submitBtn.innerHTML = origHtml;
        }
    });
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
