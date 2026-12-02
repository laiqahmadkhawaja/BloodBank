<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('discards.view');

$discardReasons = [
    'Expired', 'Failed screening', 'Contaminated', 'Damaged bag', 'Temperature excursion',
    'Collection failure', 'Processing failure', 'Incompatible / unsuitable status', 'Quality control failure', 'Other'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'initiate_discard') {
        require_perm('discards.create');
        $unitId = (int)($_POST['blood_unit_id'] ?? 0);
        $reasonCat = trim((string)($_POST['reason_category'] ?? ''));
        $reasonDet = trim((string)($_POST['reason_details'] ?? ''));
        $witness = trim((string)($_POST['witness_name'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('init_discard', $subToken)) {
            set_flash('warning', 'Duplicate discard submission prevented.');
            redirect('pages/discards.php');
        }
        $unit = db_fetch_one("SELECT * FROM blood_units WHERE id = ? AND is_deleted = 0", [$unitId], 'i');
        if (!$unit || in_array($unit['inventory_status'], ['Issued', 'Discarded', 'Transferred'], true) || !in_array($reasonCat, $discardReasons, true) || $reasonDet === '') {
            set_flash('danger', 'Invalid unit or missing mandatory discard reason/details.');
            redirect('pages/discards.php');
        }

        db_begin();
        try {
            $uid = (int)current_user()['id'];
            $dscCode = next_document_number('discard');
            $autoApprove = has_perm('discards.approve') && !empty($_POST['approve_now']);
            $status = $autoApprove ? 'Approved' : 'Pending Approval';

            $dscId = db_insert(
                "INSERT INTO blood_discards (discard_code, blood_unit_id, component_id, blood_group, quantity, reason_category, reason_details, discard_datetime, initiated_by, approved_by, approved_at, witness_name, status)
                 VALUES (?, ?, ?, ?, 1, ?, ?, NOW(), ?, ?, ?, ?, ?)",
                [
                    $dscCode, $unitId, (int)$unit['component_id'], ($unit['confirmed_blood_group'] ?: $unit['initial_blood_group']),
                    $reasonCat, $reasonDet, $uid, ($autoApprove ? $uid : null), ($autoApprove ? date('Y-m-d H:i:s') : null), $witness, $status
                ]
            );

            $newUnitStatus = $autoApprove ? 'Discarded' : 'Discard Pending';
            db_exec(
                "UPDATE blood_units SET inventory_status = ?, is_reserved = 0, reserved_for_request_id = NULL, is_quarantined = 1, quarantine_reason = ? WHERE id = ?",
                [$newUnitStatus, "Discard ({$dscCode}): {$reasonCat}", $unitId],
                'ssi'
            );

            record_inventory_movement([
                'blood_unit_id' => $unitId,
                'from_status' => $unit['inventory_status'],
                'to_status' => $newUnitStatus,
                'from_location_id' => $unit['storage_location_id'],
                'to_location_id' => $unit['storage_location_id'],
                'transaction_type' => 'Discard',
                'approved_by' => $autoApprove ? $uid : null,
                'reference_type' => 'blood_discard',
                'reference_id' => $dscId,
                'reference_code' => $dscCode,
                'reason' => "{$reasonCat}: {$reasonDet}",
            ]);

            audit_log('BLOOD_DISCARD_' . ($autoApprove ? 'APPROVED' : 'INITIATED'), 'discards', $dscId, $dscCode, ['unit' => $unit['barcode']], ['status' => $status, 'reason' => $reasonCat], $reasonDet);
            db_commit();
            set_flash('success', "Discard record {$dscCode} saved ({$status}).");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Discard failed: ' . $e->getMessage());
        }
        redirect('pages/discards.php');
    } elseif ($action === 'approve_discard') {
        require_perm('discards.approve');
        $dscId = (int)($_POST['discard_id'] ?? 0);
        $decision = $_POST['decision'] ?? 'Approved';
        $dsc = db_fetch_one("SELECT bd.*, bu.barcode, bu.inventory_status, bu.storage_location_id FROM blood_discards bd INNER JOIN blood_units bu ON bu.id = bd.blood_unit_id WHERE bd.id = ?", [$dscId], 'i');
        if ($dsc && $dsc['status'] === 'Pending Approval') {
            db_begin();
            try {
                $uid = (int)current_user()['id'];
                if ($decision === 'Approved') {
                    db_exec("UPDATE blood_discards SET status='Approved', approved_by=?, approved_at=NOW() WHERE id=?", [$uid, $dscId], 'ii');
                    db_exec("UPDATE blood_units SET inventory_status='Discarded', is_reserved=0, is_quarantined=1 WHERE id=?", [(int)$dsc['blood_unit_id']], 'i');
                    record_inventory_movement([
                        'blood_unit_id' => (int)$dsc['blood_unit_id'],
                        'from_status' => $dsc['inventory_status'],
                        'to_status' => 'Discarded',
                        'from_location_id' => $dsc['storage_location_id'],
                        'to_location_id' => $dsc['storage_location_id'],
                        'transaction_type' => 'Discard',
                        'approved_by' => $uid,
                        'reference_type' => 'blood_discard',
                        'reference_id' => $dscId,
                        'reference_code' => $dsc['discard_code'],
                        'reason' => 'Discard approved: ' . $dsc['reason_category'],
                    ]);
                    audit_log('BLOOD_DISCARD_APPROVED', 'discards', $dscId, $dsc['discard_code']);
                    set_flash('success', "Discard {$dsc['discard_code']} approved; unit {$dsc['barcode']} permanently discarded.");
                } else {
                    db_exec("UPDATE blood_discards SET status='Rejected', approved_by=?, approved_at=NOW() WHERE id=?", [$uid, $dscId], 'ii');
                    db_exec("UPDATE blood_units SET inventory_status='Quarantine' WHERE id=?", [(int)$dsc['blood_unit_id']], 'i');
                    audit_log('BLOOD_DISCARD_REJECTED', 'discards', $dscId, $dsc['discard_code']);
                    set_flash('info', "Discard {$dsc['discard_code']} rejected; unit returned to Quarantine.");
                }
                db_commit();
            } catch (Throwable $e) {
                db_rollback();
                set_flash('danger', 'Failed to update discard record.');
            }
        }
        redirect('pages/discards.php');
    }
}

$preUnitId = (int)($_GET['unit_id'] ?? 0);
$discardableUnits = db_fetch_all(
    "SELECT bu.id, bu.barcode, bu.confirmed_blood_group, bu.initial_blood_group, bu.inventory_status, bu.expiry_date, bc.short_code
     FROM blood_units bu INNER JOIN blood_components bc ON bc.id = bu.component_id
     WHERE bu.is_deleted = 0 AND bu.inventory_status NOT IN ('Issued','Discarded','Transferred')
     ORDER BY FIELD(bu.inventory_status,'Discard Pending','Expired','Quarantine','Testing Pending','Available','Reserved'), bu.expiry_date ASC LIMIT 200"
);

$discards = db_fetch_all(
    "SELECT bd.*, bu.barcode, bc.short_code, u.full_name AS init_name, ap.full_name AS approver_name
     FROM blood_discards bd
     INNER JOIN blood_units bu ON bu.id = bd.blood_unit_id
     INNER JOIN blood_components bc ON bc.id = bd.component_id
     LEFT JOIN users u ON u.id = bd.initiated_by
     LEFT JOIN users ap ON ap.id = bd.approved_by
     ORDER BY bd.id DESC LIMIT 50"
);

$page_title = 'Blood Discard & Wastage Management';
$page_subtitle = 'Controlled disposal workflow with mandatory reason, witness, approval gate, and ledger audit';
$breadcrumbs = [['label' => 'Quality & Compliance'], ['label' => 'Discards']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_perm('discards.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3 bbms-confirm-banner">
            <h2 class="h6 fw-bold text-danger mb-3">Initiate Blood Unit Discard</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="initiate_discard">
                <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('init_discard')) ?>">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Select Unit *</label>
                    <input type="text" class="form-control form-control-sm mb-1" placeholder="Filter barcode..." data-filter-select="dscUnitSelect">
                    <select name="blood_unit_id" id="dscUnitSelect" class="form-select form-select-sm" required>
                        <option value="">-- Choose Unit --</option>
                        <?php foreach ($discardableUnits as $du): ?>
                        <option value="<?= (int)$du['id'] ?>" <?= (int)$du['id'] === $preUnitId ? 'selected' : '' ?>>
                            <?= e($du['barcode']) ?> [<?= e($du['confirmed_blood_group'] ?: $du['initial_blood_group']) ?> <?= e($du['short_code']) ?>] (<?= e($du['inventory_status']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Discard Reason Category *</label>
                    <select name="reason_category" class="form-select form-select-sm" required>
                        <?php foreach ($discardReasons as $dr): ?>
                        <option value="<?= e($dr) ?>"><?= e($dr) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Detailed Reason / Biohazard Notes *</label>
                    <textarea name="reason_details" class="form-control form-control-sm" rows="2" required placeholder="Mandatory explanation for audit trail..."></textarea>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Witness Name</label>
                    <input type="text" name="witness_name" class="form-control form-control-sm" placeholder="Optional / Per SOP">
                </div>
                <?php if (has_perm('discards.approve')): ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="approve_now" id="dscApproveNow" value="1">
                    <label class="form-check-label small fw-semibold" for="dscApproveNow">Approve &amp; finalize discard immediately</label>
                </div>
                <?php endif; ?>
                <button type="submit" class="btn btn-sm btn-danger w-100">Confirm Discard Submission</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('discards.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Discard &amp; Wastage Register</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Discard #</th><th>Unit</th><th>Reason</th><th>Status</th><th>Action</th></tr></thead>
                    <tbody>
                    <?php if (empty($discards)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No discard records found.</td></tr>
                    <?php else: foreach ($discards as $ds): ?>
                        <tr>
                            <td><code><?= e($ds['discard_code']) ?></code><div class="text-muted"><?= format_datetime($ds['discard_datetime']) ?></div></td>
                            <td><code><?= e($ds['barcode']) ?></code> <?= blood_group_badge($ds['blood_group']) ?> <?= e($ds['short_code']) ?></td>
                            <td><strong><?= e($ds['reason_category']) ?></strong><div class="text-muted"><?= e($ds['reason_details']) ?></div></td>
                            <td><?= status_badge($ds['status']) ?></td>
                            <td>
                                <?php if ($ds['status'] === 'Pending Approval' && has_perm('discards.approve')): ?>
                                <div class="d-flex gap-1">
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="approve_discard">
                                        <input type="hidden" name="discard_id" value="<?= (int)$ds['id'] ?>">
                                        <input type="hidden" name="decision" value="Approved">
                                        <button type="submit" class="btn btn-sm btn-danger">Approve Discard</button>
                                    </form>
                                    <form method="post">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="approve_discard">
                                        <input type="hidden" name="discard_id" value="<?= (int)$ds['id'] ?>">
                                        <input type="hidden" name="decision" value="Rejected">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">Reject</button>
                                    </form>
                                </div>
                                <?php else: ?>
                                    <span class="text-muted"><?= e($ds['approver_name'] ?: $ds['init_name']) ?></span>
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

<?php include __DIR__ . '/../includes/layout_end.php'; ?>
