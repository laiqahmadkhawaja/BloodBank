<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('components.view');

$components = db_fetch_all("SELECT * FROM blood_components WHERE is_deleted = 0 AND is_active = 1 AND code != 'WB' ORDER BY id ASC");
$storageLocations = db_fetch_all("SELECT * FROM storage_locations WHERE is_deleted = 0 AND is_active = 1 ORDER BY id ASC");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'process_components') {
        require_perm('components.create');
        $parentUnitId = (int)($_POST['parent_unit_id'] ?? 0);
        $procedureName = trim((string)($_POST['procedure_name'] ?? 'Standard Centrifugation Separation'));
        $equipmentName = trim((string)($_POST['equipment_name'] ?? 'Refrigerated Blood Bank Centrifuge'));
        $notes = trim((string)($_POST['notes'] ?? ''));
        $selectedComps = $_POST['comp'] ?? [];
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('proc_comp', $subToken)) {
            set_flash('warning', 'Duplicate processing submission prevented.');
            redirect('pages/components.php');
        }

        $parent = db_fetch_one(
            "SELECT bu.*, bc.is_separable FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id WHERE bu.id = ? AND bu.is_deleted = 0",
            [$parentUnitId], 'i'
        );
        if (!$parent || !$parent['is_separable'] || $parent['processing_status'] !== 'Unprocessed' || !in_array($parent['inventory_status'], ['Testing Pending', 'Quarantine', 'Available'], true)) {
            set_flash('danger', 'Selected blood unit is not eligible for component separation.');
            redirect('pages/components.php');
        }

        $toCreate = [];
        foreach ($selectedComps as $compId => $cData) {
            if (empty($cData['selected'])) {
                continue;
            }
            $compRow = db_fetch_one("SELECT * FROM blood_components WHERE id = ? AND is_deleted = 0", [(int)$compId], 'i');
            if (!$compRow) continue;
            $vol = max(10, (int)($cData['volume_ml'] ?? 150));
            $locId = (int)($cData['storage_location_id'] ?? $parent['storage_location_id']);
            $toCreate[] = ['comp' => $compRow, 'volume' => $vol, 'loc_id' => $locId];
        }

        if (empty($toCreate)) {
            set_flash('danger', 'Select at least one resulting component to create.');
            redirect('pages/components.php');
        }

        db_begin();
        try {
            $uid = (int)current_user()['id'];
            $procCode = next_document_number('processing');
            $autoApprove = has_perm('components.approve');
            $procStatus = $autoApprove ? 'Approved' : 'Pending Approval';

            $procId = db_insert(
                "INSERT INTO component_processing (process_code, parent_unit_id, processing_date, operator_id, equipment_name, procedure_name, status, submitted_by, approved_by, approved_at, notes)
                 VALUES (?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?)",
                [$procCode, $parentUnitId, $uid, $equipmentName, $procedureName, $procStatus, $uid, ($autoApprove ? $uid : null), ($autoApprove ? date('Y-m-d H:i:s') : null), $notes]
            );

            $parentIsCleared = ($parent['testing_status'] === 'Approved' && $parent['group_status'] === 'Confirmed' && !$parent['excursion_flag']);

            foreach ($toCreate as $item) {
                $c = $item['comp'];
                $childBarcode = $parent['barcode'] . '-' . $c['short_code'];
                // Ensure uniqueness if same short_code repeated
                $dupCheck = db_fetch_one("SELECT id FROM blood_units WHERE barcode = ?", [$childBarcode]);
                if ($dupCheck) {
                    $childBarcode .= '-' . random_int(10, 99);
                }
                $collDate = substr($parent['collection_datetime'], 0, 10);
                $expiryDate = date('Y-m-d', strtotime($collDate . " +{$c['default_shelf_life_days']} days"));

                $childInvStatus = 'Processing';
                $childQuar = 1;
                $childQuarReason = 'Awaiting component processing approval';
                if ($autoApprove) {
                    if ($parentIsCleared) {
                        $childInvStatus = 'Available';
                        $childQuar = 0;
                        $childQuarReason = null;
                    } else {
                        $childInvStatus = $parent['testing_status'] === 'Blocked' ? 'Quarantine' : 'Testing Pending';
                        $childQuar = 1;
                        $childQuarReason = 'Awaiting parent unit lab clearance';
                    }
                }

                $qrData = json_encode(['unit' => $childBarcode, 'parent' => $parent['barcode'], 'comp' => $c['short_code'], 'exp' => $expiryDate]);
                $childUnitId = db_insert(
                    "INSERT INTO blood_units
                     (unit_code, barcode, qr_data, donation_id, donor_id, component_id, parent_unit_id, is_component, collection_datetime, collection_staff_id, bag_type, anticoagulant_type, volume_ml, initial_blood_group, confirmed_blood_group, abo_group, rh_factor, group_status, testing_status, processing_status, inventory_status, storage_location_id, expiry_date, is_quarantined, quarantine_reason, approved_by, approved_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Not Applicable', ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $childBarcode, $childBarcode, $qrData, (int)$parent['donation_id'], (int)$parent['donor_id'],
                        (int)$c['id'], $parentUnitId, $parent['collection_datetime'], $parent['collection_staff_id'],
                        $parent['bag_type'], $parent['anticoagulant_type'], $item['volume'],
                        $parent['initial_blood_group'], $parent['confirmed_blood_group'], $parent['abo_group'], $parent['rh_factor'],
                        $parent['group_status'], $parent['testing_status'], $childInvStatus, $item['loc_id'], $expiryDate,
                        $childQuar, $childQuarReason, ($autoApprove && $parentIsCleared ? $uid : null), ($autoApprove && $parentIsCleared ? date('Y-m-d H:i:s') : null)
                    ]
                );

                db_insert(
                    "INSERT INTO component_units (processing_id, parent_unit_id, child_unit_id, component_id, barcode, volume_ml, expiry_date, storage_location_id, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                    [$procId, $parentUnitId, $childUnitId, (int)$c['id'], $childBarcode, $item['volume'], $expiryDate, $item['loc_id'], $childInvStatus]
                );

                record_inventory_movement([
                    'blood_unit_id' => $childUnitId,
                    'from_status' => null,
                    'to_status' => $childInvStatus,
                    'from_location_id' => $parent['storage_location_id'],
                    'to_location_id' => $item['loc_id'],
                    'transaction_type' => 'Processing',
                    'approved_by' => $autoApprove ? $uid : null,
                    'reference_type' => 'component_processing',
                    'reference_id' => $procId,
                    'reference_code' => $procCode,
                    'reason' => "Separated {$c['name']} from parent unit {$parent['barcode']}",
                ]);
            }

            // Retire parent Whole Blood unit from standalone issuance while preserving traceability
            db_exec("UPDATE blood_units SET processing_status='Separated', inventory_status='Transferred', is_reserved=0 WHERE id=?", [$parentUnitId], 'i');
            record_inventory_movement([
                'blood_unit_id' => $parentUnitId,
                'from_status' => $parent['inventory_status'],
                'to_status' => 'Transferred',
                'from_location_id' => $parent['storage_location_id'],
                'to_location_id' => $parent['storage_location_id'],
                'transaction_type' => 'Processing',
                'approved_by' => $autoApprove ? $uid : null,
                'reference_type' => 'component_processing',
                'reference_id' => $procId,
                'reference_code' => $procCode,
                'reason' => 'Whole blood unit separated into child components',
            ]);

            audit_log('COMPONENTS_PROCESSED', 'components', $procId, $procCode, null, ['parent' => $parent['barcode'], 'children_count' => count($toCreate)]);
            db_commit();
            set_flash('success', "Component processing {$procCode} completed (" . count($toCreate) . " child component bags created).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Processing failed: ' . $e->getMessage());
        }
        redirect('pages/components.php');
    } elseif ($action === 'approve_processing') {
        require_perm('components.approve');
        $procId = (int)($_POST['processing_id'] ?? 0);
        $proc = db_fetch_one(
            "SELECT cp.*, bu.testing_status, bu.group_status, bu.excursion_flag, bu.barcode AS parent_barcode
             FROM component_processing cp
             INNER JOIN blood_units bu ON bu.id = cp.parent_unit_id
             WHERE cp.id = ?",
            [$procId], 'i'
        );
        if ($proc && $proc['status'] === 'Pending Approval') {
            db_begin();
            try {
                $uid = (int)current_user()['id'];
                $parentCleared = ($proc['testing_status'] === 'Approved' && $proc['group_status'] === 'Confirmed' && !$proc['excursion_flag']);
                $newChildStatus = $parentCleared ? 'Available' : ($proc['testing_status'] === 'Blocked' ? 'Quarantine' : 'Testing Pending');

                db_exec("UPDATE component_processing SET status='Approved', approved_by=?, approved_at=NOW() WHERE id=?", [$uid, $procId], 'ii');
                $children = db_fetch_all("SELECT cu.child_unit_id, bu.storage_location_id FROM component_units cu INNER JOIN blood_units bu ON bu.id = cu.child_unit_id WHERE cu.processing_id = ?", [$procId], 'i');
                foreach ($children as $ch) {
                    db_exec(
                        "UPDATE blood_units SET inventory_status=?, is_quarantined=?, quarantine_reason=?, approved_by=?, approved_at=NOW() WHERE id=?",
                        [$newChildStatus, ($parentCleared ? 0 : 1), ($parentCleared ? null : 'Awaiting parent lab clearance'), ($parentCleared ? $uid : null), (int)$ch['child_unit_id']],
                        'sisii'
                    );
                    db_exec("UPDATE component_units SET status=? WHERE child_unit_id=?", [$newChildStatus, (int)$ch['child_unit_id']], 'si');
                    record_inventory_movement([
                        'blood_unit_id' => (int)$ch['child_unit_id'],
                        'from_status' => 'Processing',
                        'to_status' => $newChildStatus,
                        'from_location_id' => $ch['storage_location_id'],
                        'to_location_id' => $ch['storage_location_id'],
                        'transaction_type' => 'Processing',
                        'approved_by' => $uid,
                        'reference_type' => 'component_processing',
                        'reference_id' => $procId,
                        'reference_code' => $proc['process_code'],
                        'reason' => 'Component processing approved',
                    ]);
                }
                audit_log('COMPONENTS_APPROVED', 'components', $procId, $proc['process_code']);
                db_commit();
                set_flash('success', "Processing {$proc['process_code']} approved ({$newChildStatus}).");
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', 'Approval failed.');
            }
        }
        redirect('pages/components.php');
    }
}

$eligibleParents = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.initial_blood_group, bu.confirmed_blood_group, bu.volume_ml, bu.collection_datetime, bu.testing_status, bu.inventory_status
     FROM blood_units bu
     INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.is_component = 0 AND bc.is_separable = 1
       AND bu.processing_status = 'Unprocessed'
       AND bu.inventory_status IN ('Testing Pending','Quarantine','Available')
       AND bu.expiry_date >= CURDATE()
     ORDER BY bu.id DESC"
);

$recentProcessings = db_fetch_all(
    "SELECT cp.*, bu.barcode AS parent_barcode, bu.confirmed_blood_group, bu.initial_blood_group, u.full_name AS operator_name
     FROM component_processing cp
     INNER JOIN blood_units bu ON bu.id = cp.parent_unit_id
     LEFT JOIN users u ON u.id = cp.operator_id
     ORDER BY cp.id DESC LIMIT 30"
);

$page_title = 'Blood Component Processing';
$page_subtitle = 'Separate whole blood bags into PRBC, FFP, Plasma, Platelets, and Cryoprecipitate with full parent-child traceability';
$breadcrumbs = [['label' => 'Laboratory'], ['label' => 'Component Processing']];
$page_actions = '<a href="' . e(url('pages/separation_only.php')) . '" class="btn btn-sm btn-outline-danger"><i class="bi bi-layers-half me-1"></i>Separation Only (Hospital Service)</a>';
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_perm('components.create')): ?>
    <div class="col-lg-5">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Separate Whole Blood Unit</h2>
            <?php if (empty($eligibleParents)): ?>
                <div class="alert alert-info small mb-0">No unprocessed Whole Blood units are currently available for component separation.</div>
            <?php else: ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="process_components">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Select Eligible Whole Blood Unit *</label>
                    <select name="parent_unit_id" id="procParentSelect" class="form-select form-select-sm" required>
                        <?php foreach ($eligibleParents as $ep): ?>
                        <option value="<?= (int)$ep['id'] ?>">
                            <?= e($ep['barcode']) ?> (<?= e($ep['confirmed_blood_group'] ?: $ep['initial_blood_group']) ?>, <?= (int)$ep['volume_ml'] ?> mL) [Lab: <?= e($ep['testing_status']) ?>]
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('proc_comp')) ?>" id="procSubToken">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Procedure</label>
                        <input type="text" name="procedure_name" class="form-control form-control-sm" value="Standard Centrifugation Separation">
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Equipment</label>
                        <input type="text" name="equipment_name" class="form-control form-control-sm" value="Refrigerated Blood Bank Centrifuge">
                    </div>
                </div>

                <div class="small fw-semibold mb-2">Resulting Child Components</div>
                <div class="border rounded p-2 bg-light mb-3">
                    <?php foreach ($components as $c):
                        $defVol = match ($c['code']) { 'PRBC' => 280, 'FFP', 'PLS' => 200, 'PLT' => 60, 'CRYO' => 25, default => 150 };
                    ?>
                    <div class="border-bottom py-2">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <div class="form-check mb-0">
                                <input class="form-check-input" type="checkbox" name="comp[<?= (int)$c['id'] ?>][selected]" value="1" id="compChk_<?= (int)$c['id'] ?>" <?= in_array($c['code'], ['PRBC', 'FFP'], true) ? 'checked' : '' ?>>
                                <label class="form-check-label small fw-semibold" for="compChk_<?= (int)$c['id'] ?>">
                                    <?= e($c['name']) ?> (<code>-<?= e($c['short_code']) ?></code>)
                                </label>
                            </div>
                            <span class="badge bg-secondary-subtle text-secondary">Shelf: <?= (int)$c['default_shelf_life_days'] ?>d</span>
                        </div>
                        <div class="row g-1 ps-4">
                            <div class="col-4">
                                <input type="number" name="comp[<?= (int)$c['id'] ?>][volume_ml]" class="form-control form-control-sm" value="<?= $defVol ?>" min="10" max="600" title="Volume (mL)">
                            </div>
                            <div class="col-8">
                                <select name="comp[<?= (int)$c['id'] ?>][storage_location_id]" class="form-select form-select-sm">
                                    <?php foreach ($storageLocations as $sl): ?>
                                    <option value="<?= (int)$sl['id'] ?>" <?= strcasecmp($sl['storage_type'], $c['default_storage_type']) === 0 ? 'selected' : '' ?>>
                                        <?= e($sl['location_code']) ?> — <?= e($sl['location_name']) ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Processing Notes</label>
                    <input type="text" name="notes" class="form-control form-control-sm">
                </div>
                <button type="submit" class="btn btn-blood w-100"><i class="bi bi-layers me-1"></i>Create Component Bags</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('components.create') ? '7' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Component Processing Batches &amp; Traceability</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Process #</th><th>Parent Unit</th><th>Child Components Created</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($recentProcessings)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No component processing records yet.</td></tr>
                    <?php else: foreach ($recentProcessings as $pr):
                        $children = db_fetch_all(
                            "SELECT cu.barcode, cu.volume_ml, cu.expiry_date, cu.child_unit_id, bc.short_code, bu.inventory_status
                             FROM component_units cu
                             INNER JOIN blood_components bc ON bc.id = cu.component_id
                             INNER JOIN blood_units bu ON bu.id = cu.child_unit_id
                             WHERE cu.processing_id = ?",
                            [(int)$pr['id']], 'i'
                        );
                    ?>
                        <tr>
                            <td>
                                <div class="fw-bold"><?= e($pr['process_code']) ?></div>
                                <div class="text-muted"><?= format_datetime($pr['processing_date']) ?></div>
                            </td>
                            <td>
                                <a href="<?= e(url('pages/inventory.php?view=' . $pr['parent_unit_id'])) ?>"><code><?= e($pr['parent_barcode']) ?></code></a>
                                <?= blood_group_badge($pr['confirmed_blood_group'] ?: $pr['initial_blood_group']) ?>
                            </td>
                            <td>
                                <?php foreach ($children as $ch): ?>
                                    <div class="mb-1">
                                        <a href="<?= e(url('pages/inventory.php?view=' . $ch['child_unit_id'])) ?>"><code><?= e($ch['barcode']) ?></code></a>
                                        (<?= (int)$ch['volume_ml'] ?> mL, Exp <?= format_date($ch['expiry_date']) ?>)
                                        <?= status_badge($ch['inventory_status']) ?>
                                    </div>
                                <?php endforeach; ?>
                            </td>
                            <td><?= status_badge($pr['status']) ?></td>
                            <td>
                                <?php if ($pr['status'] === 'Pending Approval' && has_perm('components.approve')): ?>
                                <form method="post">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="approve_processing">
                                    <input type="hidden" name="processing_id" value="<?= (int)$pr['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                </form>
                                <?php else: ?>
                                    <span class="text-muted"><?= e($pr['operator_name']) ?></span>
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

<?php
$extra_scripts = '<script>
document.addEventListener("DOMContentLoaded", function(){
    const sel = document.getElementById("procParentSelect");
    const tok = document.getElementById("procSubToken");
    // Ensure fresh token if user switches parent unit before submit is handled cleanly via server or matching default
    if (sel && tok) {
        // Keep page deterministic: reload with ?parent_id if changed or issue per-form token
    }
});
</script>';
include __DIR__ . '/../includes/layout_end.php';
?>
