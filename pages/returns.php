<?php
require_once __DIR__ . '/../includes/init.php';
require_perm('returns.view');

$quarantineLoc = db_fetch_one("SELECT id FROM storage_locations WHERE storage_type LIKE '%Quarantine%' AND is_deleted = 0 LIMIT 1");

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'receive_return') {
        require_perm('returns.create');
        $issueItemId = (int)($_POST['issue_item_id'] ?? 0);
        $reason = trim((string)($_POST['reason'] ?? ''));
        $transport = trim((string)($_POST['transport_conditions'] ?? ''));
        $returnTemp = $_POST['return_temp_c'] !== '' ? (float)$_POST['return_temp_c'] : null;
        $returnedBy = trim((string)($_POST['returned_by'] ?? ''));

        $item = db_fetch_one(
            "SELECT bii.*, bi.patient_id, bi.hospital_id, bi.issue_code, bu.inventory_status, bu.storage_location_id, bu.barcode
             FROM blood_issue_items bii
             INNER JOIN blood_issues bi ON bi.id = bii.issue_id
             INNER JOIN blood_units bu ON bu.id = bii.blood_unit_id
             WHERE bii.id = ?",
            [$issueItemId], 'i'
        );
        if (!$item || $item['inventory_status'] !== 'Issued' || $reason === '' || $returnedBy === '') {
            set_flash('danger', 'Select an Issued blood unit and enter return reason and bearer name.');
            redirect('pages/returns.php');
        }

        db_begin();
        try {
            $retCode = next_document_number('return');
            $uid = (int)current_user()['id'];
            $targetLoc = $quarantineLoc ? (int)$quarantineLoc['id'] : $item['storage_location_id'];

            $retId = db_insert(
                "INSERT INTO blood_returns (return_code, issue_id, blood_unit_id, patient_id, hospital_id, return_datetime, reason, transport_conditions, return_temp_c, returned_by, received_by, inspection_status, status)
                 VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, 'Pending', 'Quarantined')",
                [$retCode, (int)$item['issue_id'], (int)$item['blood_unit_id'], (int)$item['patient_id'], (int)$item['hospital_id'], $reason, $transport, $returnTemp, $returnedBy, $uid]
            );

            // Mandatory quarantine on return — NEVER automatically restore to Available!
            db_exec(
                "UPDATE blood_units SET inventory_status = 'Returned Pending Inspection', is_quarantined = 1, quarantine_reason = ?, storage_location_id = ? WHERE id = ?",
                ["Returned ({$retCode}): {$reason}", $targetLoc, (int)$item['blood_unit_id']],
                'sii'
            );

            record_inventory_movement([
                'blood_unit_id' => (int)$item['blood_unit_id'],
                'from_status' => 'Issued',
                'to_status' => 'Returned Pending Inspection',
                'from_location_id' => null,
                'to_location_id' => $targetLoc,
                'transaction_type' => 'Return',
                'reference_type' => 'blood_return',
                'reference_id' => $retId,
                'reference_code' => $retCode,
                'reason' => $reason,
            ]);
            audit_log('BLOOD_RETURN_RECEIVED', 'returns', $retId, $retCode, null, ['unit' => $item['barcode'], 'reason' => $reason]);
            db_commit();
            set_flash('warning', "Return {$retCode} recorded. Unit {$item['barcode']} placed in Quarantine pending inspection & medical approval.");
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', 'Return failed: ' . $e->getMessage());
        }
        redirect('pages/returns.php');
    } elseif ($action === 'decide_return') {
        require_perm('returns.approve');
        $retId = (int)($_POST['return_id'] ?? 0);
        $decision = $_POST['decision'] ?? 'Rejected';
        $inspStatus = $_POST['inspection_status'] ?? 'Compromised';
        $notes = trim((string)($_POST['inspection_notes'] ?? ''));
        $subToken = $_POST['sub_token'] ?? '';

        if (!consume_submission_token('ret_dec_' . $retId, $subToken)) {
            set_flash('warning', 'Duplicate return decision prevented.');
            redirect('pages/returns.php');
        }

        $ret = db_fetch_one(
            "SELECT br.*, bu.barcode, bu.expiry_date, bu.testing_status, bu.group_status, bu.storage_location_id, bu.inventory_status
             FROM blood_returns br INNER JOIN blood_units bu ON bu.id = br.blood_unit_id
             WHERE br.id = ?",
            [$retId], 'i'
        );
        if (!$ret || in_array($ret['status'], ['Approved for Re-entry', 'Rejected', 'Discarded'], true)) {
            set_flash('danger', 'Return record not pending decision.');
            redirect('pages/returns.php');
        }

        db_begin();
        try {
            $uid = (int)current_user()['id'];
            if ($decision === 'Approved for Re-entry') {
                if ($inspStatus !== 'Acceptable' || $ret['expiry_date'] < date('Y-m-d') || $ret['testing_status'] !== 'Approved' || $ret['group_status'] !== 'Confirmed') {
                    throw new RuntimeException('Cannot approve re-entry: unit must be Acceptable on inspection, non-expired, and lab approved.');
                }
                db_exec(
                    "UPDATE blood_returns SET inspection_status='Acceptable', status='Approved for Re-entry', medical_approved_by=?, medical_approved_at=NOW(), inspection_notes=? WHERE id=?",
                    [$uid, $notes, $retId], 'isi'
                );
                db_exec(
                    "UPDATE blood_units SET inventory_status='Available', is_quarantined=0, quarantine_reason=NULL WHERE id=?",
                    [(int)$ret['blood_unit_id']], 'i'
                );
                record_inventory_movement([
                    'blood_unit_id' => (int)$ret['blood_unit_id'],
                    'from_status' => $ret['inventory_status'],
                    'to_status' => 'Available',
                    'from_location_id' => $ret['storage_location_id'],
                    'to_location_id' => $ret['storage_location_id'],
                    'transaction_type' => 'Return',
                    'approved_by' => $uid,
                    'reference_type' => 'return_reentry',
                    'reference_id' => $retId,
                    'reference_code' => $ret['return_code'],
                    'reason' => 'Medical/QA approved re-entry: ' . $notes,
                ]);
                audit_log('RETURN_APPROVED_REENTRY', 'returns', $retId, $ret['return_code'], null, ['unit' => $ret['barcode']], $notes);
                set_flash('success', "Return {$ret['return_code']} approved for re-entry to Available stock.");
            } else {
                db_exec(
                    "UPDATE blood_returns SET inspection_status=?, status='Rejected', medical_approved_by=?, medical_approved_at=NOW(), inspection_notes=? WHERE id=?",
                    [$inspStatus, $uid, $notes, $retId], 'sisi'
                );
                db_exec(
                    "UPDATE blood_units SET inventory_status='Discard Pending', is_quarantined=1, quarantine_reason=? WHERE id=?",
                    ['Rejected Return: ' . $notes, (int)$ret['blood_unit_id']], 'si'
                );
                record_inventory_movement([
                    'blood_unit_id' => (int)$ret['blood_unit_id'],
                    'from_status' => $ret['inventory_status'],
                    'to_status' => 'Discard Pending',
                    'from_location_id' => $ret['storage_location_id'],
                    'to_location_id' => $ret['storage_location_id'],
                    'transaction_type' => 'Return',
                    'approved_by' => $uid,
                    'reference_type' => 'return_rejected',
                    'reference_id' => $retId,
                    'reference_code' => $ret['return_code'],
                    'reason' => 'Return rejected for re-entry; moved to Discard Pending: ' . $notes,
                ]);
                audit_log('RETURN_REJECTED', 'returns', $retId, $ret['return_code'], null, ['unit' => $ret['barcode']], $notes);
                set_flash('warning', "Return {$ret['return_code']} rejected and routed to Discard Pending.");
            }
            db_commit();
        } catch (Throwable $e) {
            db_rollback();
            set_flash('danger', $e->getMessage());
        }
        redirect('pages/returns.php');
    }
}

$issuedUnits = db_fetch_all(
    "SELECT bii.id AS issue_item_id, bi.issue_code, bii.unit_barcode, bii.blood_group, bc.short_code, h.hospital_name, p.full_name AS patient_name
     FROM blood_issue_items bii
     INNER JOIN blood_issues bi ON bi.id = bii.issue_id
     INNER JOIN blood_units bu ON bu.id = bii.blood_unit_id
     INNER JOIN blood_components bc ON bc.id = bii.component_id
     INNER JOIN hospitals h ON h.id = bi.hospital_id
     INNER JOIN patients p ON p.id = bi.patient_id
     WHERE bu.inventory_status = 'Issued'
     ORDER BY bi.id DESC LIMIT 100"
);

$returns = db_fetch_all(
    "SELECT br.*, bu.barcode, bu.confirmed_blood_group, h.hospital_name, p.full_name AS patient_name
     FROM blood_returns br
     INNER JOIN blood_units bu ON bu.id = br.blood_unit_id
     INNER JOIN hospitals h ON h.id = br.hospital_id
     INNER JOIN patients p ON p.id = br.patient_id
     ORDER BY br.id DESC LIMIT 50"
);

$page_title = 'Blood Return Management';
$page_subtitle = 'Quarantine-first inspection workflow for returned blood components';
$breadcrumbs = [['label' => 'Quality & Compliance'], ['label' => 'Returns']];
include __DIR__ . '/../includes/layout_start.php';
?>

<div class="row g-3">
    <?php if (has_perm('returns.create')): ?>
    <div class="col-lg-4">
        <div class="bbms-card p-3">
            <h2 class="h6 fw-bold mb-3">Receive Returned Blood Unit</h2>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="receive_return">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Select Issued Unit *</label>
                    <select name="issue_item_id" class="form-select form-select-sm" required>
                        <option value="">-- Select Issued Unit --</option>
                        <?php foreach ($issuedUnits as $iu): ?>
                        <option value="<?= (int)$iu['issue_item_id'] ?>">
                            <?= e($iu['unit_barcode']) ?> (<?= e($iu['blood_group']) ?> <?= e($iu['short_code']) ?>) &mdash; <?= e($iu['hospital_name']) ?> / <?= e($iu['patient_name']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Return Reason *</label>
                    <input type="text" name="reason" class="form-control form-control-sm" required placeholder="e.g. Surgery postponed / Patient discharged">
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-7">
                        <label class="form-label small fw-semibold">Transport Conditions</label>
                        <input type="text" name="transport_conditions" class="form-control form-control-sm" placeholder="Sealed cold box">
                    </div>
                    <div class="col-5">
                        <label class="form-label small fw-semibold">Return Temp (°C)</label>
                        <input type="number" step="0.1" name="return_temp_c" class="form-control form-control-sm" placeholder="e.g. 4.5">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Returned By (Person) *</label>
                    <input type="text" name="returned_by" class="form-control form-control-sm" required>
                </div>
                <button type="submit" class="btn btn-sm btn-warning w-100 fw-semibold">Receive into Quarantine</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <div class="col-lg-<?= has_perm('returns.create') ? '8' : '12' ?>">
        <div class="bbms-card">
            <div class="bbms-card-header"><span>Returned Units &amp; Inspection Queue</span></div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead><tr><th>Return #</th><th>Unit &amp; Source</th><th>Condition / Reason</th><th>Status</th><th>Medical Evaluation</th></tr></thead>
                    <tbody>
                    <?php if (empty($returns)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No blood returns recorded.</td></tr>
                    <?php else: foreach ($returns as $rt): ?>
                        <tr>
                            <td><code><?= e($rt['return_code']) ?></code><div class="text-muted"><?= format_datetime($rt['return_datetime']) ?></div></td>
                            <td><code><?= e($rt['barcode']) ?></code> <?= blood_group_badge($rt['confirmed_blood_group']) ?><div class="text-muted"><?= e($rt['hospital_name']) ?></div></td>
                            <td>
                                <div><?= e($rt['reason']) ?></div>
                                <div class="text-muted"><?= e($rt['transport_conditions']) ?> <?= $rt['return_temp_c'] !== null ? '(' . e($rt['return_temp_c']) . '°C)' : '' ?></div>
                            </td>
                            <td><?= status_badge($rt['status']) ?></td>
                            <td>
                                <?php if (in_array($rt['status'], ['Quarantined', 'Received for Inspection'], true) && has_perm('returns.approve')): ?>
                                <form method="post" class="border rounded p-2 bg-light">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="decide_return">
                                    <input type="hidden" name="return_id" value="<?= (int)$rt['id'] ?>">
                                    <input type="hidden" name="sub_token" value="<?= e(issue_submission_token('ret_dec_' . $rt['id'])) ?>">
                                    <select name="inspection_status" class="form-select form-select-sm mb-1">
                                        <option value="Acceptable">Inspection: Acceptable</option>
                                        <option value="Compromised">Inspection: Compromised</option>
                                    </select>
                                    <select name="decision" class="form-select form-select-sm mb-1">
                                        <option value="Approved for Re-entry">Approve Re-entry to Available Stock</option>
                                        <option value="Rejected">Reject &amp; Route to Discard Pending</option>
                                    </select>
                                    <input type="text" name="inspection_notes" class="form-control form-control-sm mb-1" required placeholder="Evaluation notes">
                                    <button type="submit" class="btn btn-sm btn-dark w-100">Confirm Evaluation</button>
                                </form>
                                <?php else: ?>
                                    <div class="text-muted"><?= e($rt['inspection_notes'] ?: $rt['inspection_status']) ?></div>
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
