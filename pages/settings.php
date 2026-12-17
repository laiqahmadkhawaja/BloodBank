<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('settings.view');

$tab = $_GET['tab'] ?? 'general';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    require_perm('settings.edit');
    $action = $_POST['action'] ?? '';

    if ($action === 'save_settings') {
        $grp = $_POST['setting_group'] ?? 'general';
        $posted = $_POST['settings'] ?? [];
        db_begin();
        try {
            $rows = db_fetch_all("SELECT id, setting_key, setting_value, value_type FROM system_settings WHERE setting_group = ? AND is_deleted = 0", [$grp]);
            $changes = [];
            foreach ($rows as $r) {
                $k = $r['setting_key'];
                if ($r['value_type'] === 'bool') {
                    $newVal = isset($posted[$k]) ? '1' : '0';
                } elseif (array_key_exists($k, $posted)) {
                    $newVal = trim((string)$posted[$k]);
                } else {
                    continue;
                }
                if ($newVal !== (string)$r['setting_value']) {
                    db_exec("UPDATE system_settings SET setting_value = ?, updated_by = ? WHERE id = ?", [$newVal, (int)current_user()['id'], (int)$r['id']], 'sii');
                    $changes[$k] = ['old' => $r['setting_value'], 'new' => $newVal];
                }
            }
            if (!empty($changes)) {
                audit_log('SETTINGS_UPDATED', 'settings', null, $grp, null, $changes);
            }
            db_commit();
            load_settings(true);
            set_flash('success', 'Settings saved for group: ' . ucfirst($grp));
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to update settings.');
        }
        redirect('pages/settings.php?tab=' . urlencode($grp));
    } elseif ($action === 'save_components') {
        $comps = $_POST['comp'] ?? [];
        db_begin();
        try {
            foreach ($comps as $cid => $cData) {
                $cid = (int)$cid;
                db_exec(
                    "UPDATE blood_components SET default_shelf_life_days=?, storage_temp_min=?, storage_temp_max=?, default_price=?, low_stock_threshold=?, critical_stock_threshold=?, is_active=? WHERE id=?",
                    [
                        max(1, (int)$cData['shelf_life']),
                        (float)$cData['temp_min'],
                        (float)$cData['temp_max'],
                        (float)$cData['price'],
                        max(0, (int)$cData['low']),
                        max(0, (int)$cData['crit']),
                        isset($cData['active']) ? 1 : 0,
                        $cid,
                    ],
                    'idddiiii'
                );
            }
            audit_log('COMPONENTS_CONFIG_UPDATED', 'settings', null, 'blood_components');
            db_commit();
            set_flash('success', 'Blood component rules updated.');
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Unable to update component rules.');
        }
        redirect('pages/settings.php?tab=components');
    } elseif ($action === 'save_blood_groups') {
        $bgs = $_POST['bg'] ?? [];
        db_begin();
        try {
            foreach ($bgs as $id => $bgData) {
                $row = db_fetch_one("SELECT * FROM dynamic_lookup_items WHERE id = ? AND lookup_group = 'blood_group'", [(int)$id], 'i');
                if ($row) {
                    $meta = json_decode((string)$row['meta_json'], true) ?: [];
                    $meta['low_threshold'] = max(0, (int)$bgData['low']);
                    $meta['critical_threshold'] = max(0, (int)$bgData['crit']);
                    $metaJson = json_encode($meta);
                    $isActive = isset($bgData['active']) ? 1 : 0;
                    db_exec("UPDATE dynamic_lookup_items SET meta_json = ?, is_active = ? WHERE id = ?", [$metaJson, $isActive, (int)$id], 'sii');
                }
            }
            audit_log('BLOOD_GROUP_THRESHOLDS_UPDATED', 'settings', null, 'blood_group');
            db_commit();
            set_flash('success', 'Blood group thresholds updated.');
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to save blood group thresholds.');
        }
        redirect('pages/settings.php?tab=blood_groups');
    } elseif ($action === 'add_lookup') {
        $group = trim((string)($_POST['lookup_group'] ?? ''));
        $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '_', trim((string)($_POST['item_code'] ?? ''))));
        $label = trim((string)($_POST['item_label'] ?? ''));
        $metaRaw = trim((string)($_POST['meta_json'] ?? ''));
        if ($group !== '' && $code !== '' && $label !== '') {
            $metaJson = $metaRaw !== '' ? $metaRaw : null;
            db_insert(
                "INSERT INTO dynamic_lookup_items (lookup_group, item_code, item_label, meta_json, sort_order) VALUES (?, ?, ?, ?, 99) ON DUPLICATE KEY UPDATE item_label=VALUES(item_label), meta_json=VALUES(meta_json), is_deleted=0, is_active=1",
                [$group, $code, $label, $metaJson]
            );
            audit_log('LOOKUP_ADDED', 'settings', null, $group . ':' . $code, null, ['label' => $label]);
            set_flash('success', 'Configuration item added.');
        }
        redirect('pages/settings.php?tab=lookups&group=' . urlencode($group));
    } elseif ($action === 'toggle_lookup') {
        $lid = (int)($_POST['lookup_id'] ?? 0);
        $group = trim((string)($_POST['lookup_group'] ?? 'donation_type'));
        if ($lid > 0) {
            db_exec("UPDATE dynamic_lookup_items SET is_active = 1 - is_active WHERE id = ?", [$lid], 'i');
            audit_log('LOOKUP_TOGGLED', 'settings', $lid, $group);
            set_flash('success', 'Configuration item status updated.');
        }
        redirect('pages/settings.php?tab=lookups&group=' . urlencode($group));
    } elseif ($action === 'save_sequences') {
        $seqs = $_POST['seq'] ?? [];
        db_begin();
        try {
            foreach ($seqs as $sid => $sData) {
                $prefix = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim((string)$sData['prefix'])));
                $pad = max(3, min(10, (int)$sData['pad_length']));
                if ($prefix !== '') {
                    db_exec("UPDATE document_sequences SET prefix = ?, pad_length = ? WHERE id = ?", [$prefix, $pad, (int)$sid], 'sii');
                }
            }
            audit_log('DOCUMENT_PREFIXES_UPDATED', 'settings', null, 'document_sequences');
            db_commit();
            set_flash('success', 'Document numbering prefixes updated.');
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to update prefixes.');
        }
        redirect('pages/settings.php?tab=sequences');
    }
}

$groups = ['general' => 'General', 'rules' => 'Clinical & Stock Rules', 'finance' => 'Finance & Billing', 'notifications' => 'Notifications', 'security' => 'Security', 'backup' => 'Backup', 'print' => 'Printing'];
$settingsRows = isset($groups[$tab]) ? db_fetch_all("SELECT * FROM system_settings WHERE setting_group = ? AND is_deleted = 0 ORDER BY id ASC", [$tab]) : [];
$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 ORDER BY id ASC");
$bloodGroupLookups = get_lookups('blood_group', false);
$sequences = db_fetch_all("SELECT * FROM document_sequences ORDER BY id ASC");
$lookupGroup = $_GET['group'] ?? 'donation_type';
$lookupGroups = [
    'donation_type' => 'Donation Types',
    'screening_test' => 'Mandatory Screening Tests',
    'deferral_reason' => 'Deferral Reasons',
    'expense_category' => 'Expense Categories',
    'payment_method' => 'Payment Methods',
    'incident_category' => 'Incident Categories',
    'notification_template' => 'Notification Templates',
];
$lookupRows = db_fetch_all("SELECT * FROM dynamic_lookup_items WHERE lookup_group = ? AND is_deleted = 0 ORDER BY sort_order ASC, id ASC", [$lookupGroup]);

$page_title = 'System Settings & Dynamic Configuration';
$page_subtitle = 'Configure blood bank identity, clinical intervals, thresholds, components, and lookups';
$breadcrumbs = [['label' => 'Administration'], ['label' => 'Settings']];
include __DIR__ . '/../includes/layout_start.php';
?>

<ul class="nav nav-tabs mb-3 flex-wrap">
    <?php foreach ($groups as $gKey => $gLabel): ?>
    <li class="nav-item">
        <a class="nav-link <?= $tab === $gKey ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/settings.php?tab=' . $gKey)) ?>"><?= e($gLabel) ?></a>
    </li>
    <?php endforeach; ?>
    <li class="nav-item"><a class="nav-link <?= $tab === 'blood_groups' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/settings.php?tab=blood_groups')) ?>">Blood Groups</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'components' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/settings.php?tab=components')) ?>">Components</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'lookups' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/settings.php?tab=lookups')) ?>">Dynamic Lookups</a></li>
    <li class="nav-item"><a class="nav-link <?= $tab === 'sequences' ? 'active fw-semibold' : '' ?>" href="<?= e(url('pages/settings.php?tab=sequences')) ?>">Prefixes</a></li>
</ul>

<?php if (isset($groups[$tab])): ?>
<div class="bbms-card p-4">
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_settings">
        <input type="hidden" name="setting_group" value="<?= e($tab) ?>">
        <div class="row g-3">
            <?php foreach ($settingsRows as $st): ?>
            <div class="col-md-6">
                <label class="form-label fw-semibold small"><?= e($st['label']) ?></label>
                <?php if ($st['value_type'] === 'bool'): ?>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="settings[<?= e($st['setting_key']) ?>]" value="1" <?= $st['setting_value'] === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label small text-muted"><?= e($st['description']) ?></label>
                    </div>
                <?php elseif ($st['value_type'] === 'text'): ?>
                    <textarea name="settings[<?= e($st['setting_key']) ?>]" class="form-control form-control-sm" rows="3"><?= e($st['setting_value']) ?></textarea>
                    <div class="form-text small"><?= e($st['description']) ?></div>
                <?php else: ?>
                    <input type="<?= in_array($st['value_type'], ['int', 'float'], true) ? 'number' : 'text' ?>"
                           step="<?= $st['value_type'] === 'float' ? '0.01' : '1' ?>"
                           name="settings[<?= e($st['setting_key']) ?>]"
                           class="form-control form-control-sm"
                           value="<?= e($st['setting_value']) ?>">
                    <div class="form-text small"><?= e($st['description']) ?></div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <?php if (has_perm('settings.edit')): ?>
        <div class="mt-4"><button type="submit" class="btn btn-blood"><i class="bi bi-save me-1"></i>Save <?= e($groups[$tab]) ?> Settings</button></div>
        <?php endif; ?>
    </form>
</div>
<?php if (in_array($tab, ['general', 'backup'], true) && is_super_admin()): ?>
<div class="bbms-card p-3 mt-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <div class="fw-bold small"><i class="bi bi-hdd-network me-1 text-primary"></i>System Update, XAMPP ZIP Enabler &amp; Local Network (LAN) Access</div>
        <div class="text-muted small">Install ZIP/Folder updates with automatic pre-update backups, download the XAMPP ZIP `.bat`, or share the office LAN Wi-Fi link &amp; QR code.</div>
    </div>
    <a href="<?= e(url('pages/system_update.php')) ?>" class="btn btn-sm btn-outline-primary fw-semibold">
        <i class="bi bi-arrow-right-circle me-1"></i>Open Update &amp; LAN Center
    </a>
</div>
<?php endif; ?>

<?php elseif ($tab === 'blood_groups'): ?>
<div class="bbms-card p-4">
    <h2 class="h6 fw-bold mb-3">Blood Group Thresholds &amp; Availability Rules</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_blood_groups">
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Blood Group</th><th>Low Stock Threshold</th><th>Critical Threshold</th><th>Compatible Donor Groups (Policy Ref)</th><th>Active</th></tr></thead>
                <tbody>
                <?php foreach ($bloodGroupLookups as $bg): ?>
                    <tr>
                        <td><?= blood_group_badge($bg['item_code']) ?></td>
                        <td><input type="number" name="bg[<?= (int)$bg['id'] ?>][low]" class="form-control form-control-sm" style="max-width:110px;" value="<?= (int)($bg['meta']['low_threshold'] ?? 5) ?>"></td>
                        <td><input type="number" name="bg[<?= (int)$bg['id'] ?>][crit]" class="form-control form-control-sm" style="max-width:110px;" value="<?= (int)($bg['meta']['critical_threshold'] ?? 2) ?>"></td>
                        <td class="small text-muted"><?= e(implode(', ', $bg['meta']['compatible_donor_groups'] ?? [])) ?></td>
                        <td><input type="checkbox" class="form-check-input" name="bg[<?= (int)$bg['id'] ?>][active]" value="1" <?= $bg['is_active'] ? 'checked' : '' ?>></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (has_perm('settings.edit')): ?>
        <button type="submit" class="btn btn-blood">Save Blood Group Rules</button>
        <?php endif; ?>
    </form>
</div>

<?php elseif ($tab === 'components'): ?>
<div class="bbms-card p-4">
    <h2 class="h6 fw-bold mb-3">Blood Component Product Rules &amp; Pricing</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_components">
        <div class="table-responsive">
            <table class="table table-sm align-middle">
                <thead><tr><th>Code</th><th>Component Name</th><th>Shelf Life (Days)</th><th>Min Temp (C)</th><th>Max Temp (C)</th><th>Default Price</th><th>Low / Crit</th><th>Active</th></tr></thead>
                <tbody>
                <?php foreach ($components as $c): ?>
                    <tr>
                        <td><code><?= e($c['code']) ?></code></td>
                        <td class="fw-semibold"><?= e($c['name']) ?></td>
                        <td><input type="number" name="comp[<?= (int)$c['id'] ?>][shelf_life]" class="form-control form-control-sm" style="width:90px;" value="<?= (int)$c['default_shelf_life_days'] ?>"></td>
                        <td><input type="number" step="0.1" name="comp[<?= (int)$c['id'] ?>][temp_min]" class="form-control form-control-sm" style="width:85px;" value="<?= e($c['storage_temp_min']) ?>"></td>
                        <td><input type="number" step="0.1" name="comp[<?= (int)$c['id'] ?>][temp_max]" class="form-control form-control-sm" style="width:85px;" value="<?= e($c['storage_temp_max']) ?>"></td>
                        <td><input type="number" step="0.01" name="comp[<?= (int)$c['id'] ?>][price]" class="form-control form-control-sm" style="width:110px;" value="<?= e($c['default_price']) ?>"></td>
                        <td>
                            <div class="d-flex gap-1">
                                <input type="number" name="comp[<?= (int)$c['id'] ?>][low]" class="form-control form-control-sm" style="width:65px;" value="<?= (int)$c['low_stock_threshold'] ?>">
                                <input type="number" name="comp[<?= (int)$c['id'] ?>][crit]" class="form-control form-control-sm" style="width:65px;" value="<?= (int)$c['critical_stock_threshold'] ?>">
                            </div>
                        </td>
                        <td><input type="checkbox" class="form-check-input" name="comp[<?= (int)$c['id'] ?>][active]" value="1" <?= $c['is_active'] ? 'checked' : '' ?>></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (has_perm('settings.edit')): ?>
        <button type="submit" class="btn btn-blood">Save Component Configuration</button>
        <?php endif; ?>
    </form>
</div>

<?php elseif ($tab === 'lookups'): ?>
<div class="row g-3">
    <div class="col-lg-3">
        <div class="bbms-card p-2">
            <div class="list-group list-group-flush">
                <?php foreach ($lookupGroups as $gk => $gl): ?>
                <a href="<?= e(url('pages/settings.php?tab=lookups&group=' . $gk)) ?>" class="list-group-item list-group-item-action small <?= $lookupGroup === $gk ? 'active fw-semibold' : '' ?>"><?= e($gl) ?></a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-9">
        <div class="bbms-card p-3 mb-3">
            <h2 class="h6 fw-bold mb-3"><?= e($lookupGroups[$lookupGroup] ?? $lookupGroup) ?></h2>
            <div class="table-responsive">
                <table class="table table-sm align-middle small">
                    <thead><tr><th>Code</th><th>Label</th><th>Metadata (JSON)</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php foreach ($lookupRows as $lr): ?>
                        <tr>
                            <td><code><?= e($lr['item_code']) ?></code></td>
                            <td class="fw-semibold"><?= e($lr['item_label']) ?></td>
                            <td><code class="small"><?= e($lr['meta_json'] ?: '—') ?></code></td>
                            <td><?= $lr['is_active'] ? status_badge('Active') : status_badge('Inactive') ?></td>
                            <td>
                                <?php if (has_perm('settings.edit')): ?>
                                <form method="post" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle_lookup">
                                    <input type="hidden" name="lookup_id" value="<?= (int)$lr['id'] ?>">
                                    <input type="hidden" name="lookup_group" value="<?= e($lookupGroup) ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-secondary"><?= $lr['is_active'] ? 'Disable' : 'Enable' ?></button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (has_perm('settings.edit')): ?>
            <hr>
            <form method="post" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_lookup">
                <input type="hidden" name="lookup_group" value="<?= e($lookupGroup) ?>">
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Code *</label>
                    <input type="text" name="item_code" class="form-control form-control-sm" required placeholder="e.g. NAT_TEST">
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold">Label *</label>
                    <input type="text" name="item_label" class="form-control form-control-sm" required placeholder="Display name">
                </div>
                <div class="col-md-3">
                    <label class="form-label small fw-semibold">Optional JSON Meta</label>
                    <input type="text" name="meta_json" class="form-control form-control-sm" placeholder='{"mandatory":true}'>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-sm btn-blood w-100">Add / Update</button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php elseif ($tab === 'sequences'): ?>
<div class="bbms-card p-4">
    <h2 class="h6 fw-bold mb-3">Document Numbering &amp; Barcode Prefixes</h2>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_sequences">
        <div class="table-responsive">
            <table class="table table-sm align-middle small">
                <thead><tr><th>Document Type</th><th>Prefix</th><th>Year Format</th><th>Current Year</th><th>Last Sequence</th><th>Zero-Pad Length</th></tr></thead>
                <tbody>
                <?php foreach ($sequences as $sq): ?>
                    <tr>
                        <td class="fw-semibold text-capitalize"><?= e(str_replace('_', ' ', $sq['doc_type'])) ?></td>
                        <td><input type="text" name="seq[<?= (int)$sq['id'] ?>][prefix]" class="form-control form-control-sm" style="width:100px;" value="<?= e($sq['prefix']) ?>"></td>
                        <td><code><?= e($sq['year_format']) ?></code></td>
                        <td><?= e($sq['current_year']) ?></td>
                        <td><strong><?= (int)$sq['last_seq'] ?></strong></td>
                        <td><input type="number" name="seq[<?= (int)$sq['id'] ?>][pad_length]" class="form-control form-control-sm" style="width:90px;" min="3" max="10" value="<?= (int)$sq['pad_length'] ?>"></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if (has_perm('settings.edit')): ?>
        <button type="submit" class="btn btn-blood">Save Prefixes</button>
        <?php endif; ?>
    </form>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
