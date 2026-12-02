<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('cold_chain.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_location') {
        require_perm('cold_chain.edit');
        $code = strtoupper(trim((string)($_POST['location_code'] ?? '')));
        $name = trim((string)($_POST['location_name'] ?? ''));
        $type = trim((string)($_POST['storage_type'] ?? 'Blood Refrigerator'));
        $tMin = (float)($_POST['temp_min'] ?? 2.0);
        $tMax = (float)($_POST['temp_max'] ?? 6.0);
        $cap = max(1, (int)($_POST['capacity'] ?? 100));
        $notes = trim((string)($_POST['notes'] ?? ''));
        if ($code !== '' && $name !== '') {
            db_insert(
                "INSERT INTO storage_locations (location_code, location_name, storage_type, temp_min, temp_max, capacity, notes) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE location_name=VALUES(location_name), temp_min=VALUES(temp_min), temp_max=VALUES(temp_max), capacity=VALUES(capacity)",
                [$code, $name, $type, $tMin, $tMax, $cap, $notes]
            );
            audit_log('STORAGE_LOCATION_SAVED', 'cold_chain', null, $code, null, ['name' => $name, 'range' => "{$tMin}..{$tMax}"]);
            set_flash('success', "Storage location {$code} saved.");
        }
        redirect('pages/storage_locations.php');
    } elseif ($action === 'log_temperature') {
        require_perm('cold_chain.create');
        $locId = (int)($_POST['storage_location_id'] ?? 0);
        $equipId = (int)($_POST['equipment_id'] ?? 0) ?: null;
        $tempC = (float)($_POST['temperature_c'] ?? 0);
        $recDate = trim((string)($_POST['recorded_date'] ?? date('Y-m-d')));
        $recTime = trim((string)($_POST['recorded_time'] ?? date('H:i:s')));
        $remarks = trim((string)($_POST['remarks'] ?? ''));

        $loc = db_fetch_one("SELECT * FROM storage_locations WHERE id = ? AND is_deleted = 0", [$locId], 'i');
        if (!$loc) {
            set_flash('danger', 'Storage location not found.');
            redirect('pages/storage_locations.php');
        }

        $outOfRange = ($tempC < (float)$loc['temp_min'] || $tempC > (float)$loc['temp_max']);
        $logStatus = $outOfRange ? 'Excursion' : 'Normal';

        db_begin();
        try {
            $logId = db_insert(
                "INSERT INTO temperature_logs (equipment_id, storage_location_id, refrigerator_code, temperature_c, recorded_date, recorded_time, recorded_by, status, remarks)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$equipId, $locId, $loc['location_code'], $tempC, $recDate, $recTime, (int)current_user()['id'], $logStatus, $remarks]
            );

            if ($outOfRange) {
                $altCode = next_document_number('temp_alert');
                $msg = "Temperature {$tempC}C out of validated range ({$loc['temp_min']}C to {$loc['temp_max']}C) in {$loc['location_name']}.";
                db_insert(
                    "INSERT INTO temperature_alerts (alert_code, temperature_log_id, equipment_id, storage_location_id, alert_type, severity, temperature_c, message, status)
                     VALUES (?, ?, ?, ?, 'Temperature excursion', 'Critical', ?, ?, 'Corrective Action Pending')",
                    [$altCode, $logId, $equipId, $locId, $tempC, $msg]
                );

                // Flag and quarantine active inventory in affected storage location (Never auto-release!)
                $affected = db_fetch_all(
                    "SELECT id, inventory_status FROM blood_units WHERE storage_location_id = ? AND is_deleted = 0 AND inventory_status IN ('Available','Reserved')",
                    [$locId], 'i'
                );
                foreach ($affected as $au) {
                    db_exec(
                        "UPDATE blood_units SET excursion_flag = 1, inventory_status = 'Quarantine', is_quarantined = 1, quarantine_reason = ? WHERE id = ?",
                        ["Temperature excursion ({$altCode}): {$tempC}C", (int)$au['id']],
                        'si'
                    );
                    record_inventory_movement([
                        'blood_unit_id' => (int)$au['id'],
                        'from_status' => $au['inventory_status'],
                        'to_status' => 'Quarantine',
                        'from_location_id' => $locId,
                        'to_location_id' => $locId,
                        'transaction_type' => 'Authorized correction',
                        'reference_type' => 'temperature_alert',
                        'reference_code' => $altCode,
                        'reason' => "Auto-quarantined due to temperature excursion ({$tempC}C)",
                    ]);
                }
                audit_log('TEMPERATURE_EXCURSION_ALERT', 'cold_chain', $logId, $altCode, null, ['temp' => $tempC, 'affected_units' => count($affected)]);
                set_flash('danger', "EXCURSION ALERT {$altCode}: {$msg} " . count($affected) . " active unit(s) flagged & quarantined pending QA review.");
            } else {
                set_flash('success', "Temperature {$tempC}C recorded for {$loc['location_code']} (Normal).");
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Failed to record temperature: ' . $e->getMessage());
        }
        redirect('pages/storage_locations.php');
    } elseif ($action === 'record_corrective_action') {
        require_perm('cold_chain.edit');
        $alertId = (int)($_POST['alert_id'] ?? 0);
        $corr = trim((string)($_POST['corrective_action'] ?? ''));
        if ($alertId > 0 && $corr !== '') {
            db_exec(
                "UPDATE temperature_alerts SET corrective_action=?, action_by=?, action_at=NOW(), status='QA Review Pending' WHERE id=?",
                [$corr, (int)current_user()['id'], $alertId],
                'sii'
            );
            audit_log('EXCURSION_CORRECTIVE_ACTION', 'cold_chain', $alertId, null, null, ['action' => $corr]);
            set_flash('success', 'Corrective action recorded; awaiting Medical / QA approval.');
        }
        redirect('pages/storage_locations.php');
    } elseif ($action === 'qa_approve_excursion') {
        require_perm('cold_chain.approve');
        $alertId = (int)($_POST['alert_id'] ?? 0);
        $decision = $_POST['qa_decision'] ?? 'Quarantine Affected Inventory';
        $remarks = trim((string)($_POST['qa_remarks'] ?? ''));
        $alert = db_fetch_one("SELECT * FROM temperature_alerts WHERE id = ?", [$alertId], 'i');
        if ($alert) {
            db_begin();
            try {
                $uid = (int)current_user()['id'];
                db_exec(
                    "UPDATE temperature_alerts SET qa_decision=?, qa_remarks=?, qa_approved_by=?, qa_approved_at=NOW(), status='Resolved' WHERE id=?",
                    [$decision, $remarks, $uid, $alertId],
                    'ssii'
                );

                $flagged = db_fetch_all(
                    "SELECT id, inventory_status, testing_status, group_status, expiry_date FROM blood_units WHERE storage_location_id = ? AND excursion_flag = 1 AND is_deleted = 0",
                    [(int)$alert['storage_location_id']], 'i'
                );
                foreach ($flagged as $fu) {
                    if ($decision === 'Release Affected Inventory' && $fu['testing_status'] === 'Approved' && $fu['group_status'] === 'Confirmed' && $fu['expiry_date'] >= date('Y-m-d')) {
                        db_exec("UPDATE blood_units SET excursion_flag = 0, inventory_status = 'Available', is_quarantined = 0, quarantine_reason = NULL WHERE id = ?", [(int)$fu['id']], 'i');
                        record_inventory_movement([
                            'blood_unit_id' => (int)$fu['id'],
                            'from_status' => $fu['inventory_status'],
                            'to_status' => 'Available',
                            'from_location_id' => (int)$alert['storage_location_id'],
                            'to_location_id' => (int)$alert['storage_location_id'],
                            'transaction_type' => 'Authorized correction',
                            'approved_by' => $uid,
                            'reference_type' => 'qa_excursion_release',
                            'reference_code' => $alert['alert_code'],
                            'reason' => 'QA approved release after excursion review: ' . $remarks,
                        ]);
                    } else {
                        db_exec("UPDATE blood_units SET inventory_status = 'Discard Pending', quarantine_reason = ? WHERE id = ?", ['Excursion QA Hold: ' . $remarks, (int)$fu['id']], 'si');
                    }
                }
                audit_log('EXCURSION_QA_RESOLVED', 'cold_chain', $alertId, $alert['alert_code'], null, ['decision' => $decision], $remarks);
                db_commit();
                set_flash('success', "Alert {$alert['alert_code']} resolved ({$decision}).");
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', 'Failed to resolve alert.');
            }
        }
        redirect('pages/storage_locations.php');
    }
}

$locations = db_fetch_all(
    "SELECT sl.*,
        (SELECT COUNT(*) FROM blood_units bu WHERE bu.storage_location_id = sl.id AND bu.is_deleted = 0 AND bu.inventory_status NOT IN ('Issued','Discarded','Transferred')) AS current_units,
        (SELECT temperature_c FROM temperature_logs tl WHERE tl.storage_location_id = sl.id ORDER BY tl.id DESC LIMIT 1) AS latest_temp
     FROM storage_locations sl WHERE sl.is_deleted = 0 ORDER BY sl.id ASC"
);
$equipments = db_fetch_all("SELECT id, equipment_code, name, storage_location_id FROM equipment WHERE is_deleted = 0 ORDER BY id ASC");
$alerts = db_fetch_all(
    "SELECT ta.*, sl.location_code, sl.location_name
     FROM temperature_alerts ta
     INNER JOIN storage_locations sl ON sl.id = ta.storage_location_id
     ORDER BY FIELD(ta.status,'Open','Corrective Action Pending','QA Review Pending','Resolved'), ta.id DESC LIMIT 20"
);
$tempLogs = db_fetch_all(
    "SELECT tl.*, sl.location_name, u.full_name AS recorder_name
     FROM temperature_logs tl
     INNER JOIN storage_locations sl ON sl.id = tl.storage_location_id
     LEFT JOIN users u ON u.id = tl.recorded_by
     ORDER BY tl.id DESC LIMIT 25"
);

$page_title = 'Storage Locations & Cold Chain Monitoring';
$page_subtitle = 'Validated storage equipment, temperature logging, and excursion quarantine workflow';
$breadcrumbs = [['label' => 'Inventory'], ['label' => 'Cold Chain']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3 mb-3">
    <?php foreach ($locations as $loc):
        $tempOut = ($loc['latest_temp'] !== null && ((float)$loc['latest_temp'] < (float)$loc['temp_min'] || (float)$loc['latest_temp'] > (float)$loc['temp_max']));
    ?>
    <div class="col-md-4 col-xl">
        <div class="bbms-stat-card <?= $tempOut ? 'border-danger bg-danger-subtle' : '' ?>">
            <div class="d-flex justify-content-between">
                <code><?= e($loc['location_code']) ?></code>
                <span class="badge <?= $tempOut ? 'bg-danger' : 'bg-success-subtle text-success' ?>">
                    <?= $loc['latest_temp'] !== null ? e($loc['latest_temp']) . '°C' : 'No Log' ?>
                </span>
            </div>
            <div class="fw-bold small mt-1"><?= e($loc['location_name']) ?></div>
            <div class="text-muted" style="font-size:0.75rem;">Range: <?= e($loc['temp_min']) ?>°C to <?= e($loc['temp_max']) ?>°C</div>
            <div class="small mt-2">Units: <strong><?= (int)$loc['current_units'] ?></strong> / <?= (int)$loc['capacity'] ?></div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php if (!empty($alerts)): ?>
<div class="bbms-card mb-3">
    <div class="bbms-card-header text-danger"><span><i class="bi bi-exclamation-triangle me-2"></i>Temperature Excursion &amp; Cold Chain Alerts</span></div>
    <div class="p-3">
        <?php foreach ($alerts as $al): ?>
        <div class="border rounded p-3 mb-2 <?= $al['status'] === 'Resolved' ? 'bg-light' : 'border-danger bg-danger-subtle' ?>">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <strong><?= e($al['alert_code']) ?></strong> &bull; <?= e($al['location_name']) ?> (<?= e($al['temperature_c']) ?>°C)
                    <div class="small"><?= e($al['message']) ?></div>
                    <?php if ($al['corrective_action']): ?><div class="small mt-1"><strong>Corrective Action:</strong> <?= e($al['corrective_action']) ?></div><?php endif; ?>
                </div>
                <?= status_badge($al['status']) ?>
            </div>
            <?php if ($al['status'] === 'Corrective Action Pending' && has_perm('cold_chain.edit')): ?>
            <form method="post" class="row g-2 mt-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="record_corrective_action">
                <input type="hidden" name="alert_id" value="<?= (int)$al['id'] ?>">
                <div class="col-md-9"><input type="text" name="corrective_action" class="form-control form-control-sm" required placeholder="Describe corrective action taken (e.g. units moved to backup fridge REF-02)..."></div>
                <div class="col-md-3"><button type="submit" class="btn btn-sm btn-dark w-100">Submit Corrective Action</button></div>
            </form>
            <?php elseif ($al['status'] === 'QA Review Pending' && has_perm('cold_chain.approve')): ?>
            <form method="post" class="row g-2 mt-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="qa_approve_excursion">
                <input type="hidden" name="alert_id" value="<?= (int)$al['id'] ?>">
                <div class="col-md-4">
                    <select name="qa_decision" class="form-select form-select-sm">
                        <option value="Quarantine Affected Inventory">Keep Quarantined / Discard Pending</option>
                        <option value="Release Affected Inventory">Approve &amp; Release Affected Inventory</option>
                    </select>
                </div>
                <div class="col-md-5"><input type="text" name="qa_remarks" class="form-control form-control-sm" required placeholder="Medical / QA evaluation remarks"></div>
                <div class="col-md-3"><button type="submit" class="btn btn-sm btn-danger w-100">Finalize QA Review</button></div>
            </form>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-5">
        <?php if (has_perm('cold_chain.create')): ?>
        <div class="bbms-card p-3 mb-3">
            <h2 class="h6 fw-bold mb-3">Record Temperature Reading</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="log_temperature">
                <div class="row g-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Storage Location *</label>
                        <select name="storage_location_id" class="form-select form-select-sm" required>
                            <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int)$loc['id'] ?>"><?= e($loc['location_code']) ?> — <?= e($loc['location_name']) ?> (<?= e($loc['temp_min']) ?>..<?= e($loc['temp_max']) ?>C)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Equipment</label>
                        <select name="equipment_id" class="form-select form-select-sm">
                            <option value="">-- Optional --</option>
                            <?php foreach ($equipments as $eq): ?>
                            <option value="<?= (int)$eq['id'] ?>"><?= e($eq['equipment_code']) ?> — <?= e($eq['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Temperature (°C) *</label>
                        <input type="number" step="0.1" name="temperature_c" class="form-control form-control-sm" required placeholder="e.g. 4.0">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Date *</label>
                        <input type="date" name="recorded_date" class="form-control form-control-sm" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Time *</label>
                        <input type="time" name="recorded_time" class="form-control form-control-sm" value="<?= date('H:i') ?>" required>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Remarks</label>
                        <input type="text" name="remarks" class="form-control form-control-sm">
                    </div>
                    <div class="col-12 mt-2">
                        <button type="submit" class="btn btn-sm btn-blood w-100">Save Temperature Log</button>
                    </div>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <?php if (has_perm('cold_chain.edit')): ?>
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Add / Update Storage Location</h2>
            <form method="post" class="row g-2">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_location">
                <div class="col-4"><input type="text" name="location_code" class="form-control form-control-sm" required placeholder="Code (REF-03)"></div>
                <div class="col-8"><input type="text" name="location_name" class="form-control form-control-sm" required placeholder="Location Name"></div>
                <div class="col-4"><input type="text" name="storage_type" class="form-control form-control-sm" value="Blood Refrigerator"></div>
                <div class="col-3"><input type="number" step="0.1" name="temp_min" class="form-control form-control-sm" value="2.0" placeholder="Min C"></div>
                <div class="col-3"><input type="number" step="0.1" name="temp_max" class="form-control form-control-sm" value="6.0" placeholder="Max C"></div>
                <div class="col-2"><input type="number" name="capacity" class="form-control form-control-sm" value="100" title="Capacity"></div>
                <div class="col-12"><button type="submit" class="btn btn-sm btn-outline-dark w-100">Save Location</button></div>
            </form>
        </div>
        <?php endif; ?>
    </div>

    <div class="col-lg-7">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Recent Temperature Monitoring Log</span></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small">
                    <thead><tr><th>Date &amp; Time</th><th>Storage Location</th><th>Temp (°C)</th><th>Status</th><th>Recorded By</th></tr></thead>
                    <tbody>
                    <?php if (empty($tempLogs)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No temperature logs recorded yet.</td></tr>
                    <?php else: foreach ($tempLogs as $tl): ?>
                        <tr>
                            <td><?= format_date($tl['recorded_date']) ?> <?= e(substr($tl['recorded_time'], 0, 5)) ?></td>
                            <td><strong><?= e($tl['refrigerator_code']) ?></strong> &mdash; <?= e($tl['location_name']) ?></td>
                            <td class="fw-bold"><?= e($tl['temperature_c']) ?> °C</td>
                            <td><?= status_badge($tl['status']) ?></td>
                            <td><?= e($tl['recorder_name']) ?></td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
